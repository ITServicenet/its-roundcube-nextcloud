<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — client CalDAV.
 *
 * Copre quello che serve al perimetro: scoprire i calendari (personali e
 * condivisi), trovare un evento per UID, scriverlo, cancellarlo.
 *
 * Due vincoli guidano l'implementazione:
 *
 *   - **l'UID non si riscrive mai**: è la chiave con cui organizzatore e
 *     partecipanti riferiscono lo stesso appuntamento;
 *   - **il lookup per UID è obbligatorio**: per gli utenti interni Nextcloud
 *     crea da sé la copia del partecipante con un nome file generato dal server
 *     (`sabredav-<uuid>.ics`), quindi il nome non è prevedibile.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class CalDavClient
{
    private Config $config;
    private HttpClient $http;

    public function __construct(Config $config, HttpClient $http)
    {
        $this->config = $config;
        $this->http   = $http;
    }

    /**
     * Principal dell'utente corrente.
     *
     * Si scopre invece di comporlo dallo username: il path dei principal cambia
     * fra versioni e configurazioni, e sbagliarlo produce 404 inspiegabili.
     *
     * @throws NcException
     */
    public function principalHref(): string
    {
        $body = '<?xml version="1.0"?>'
            . '<d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>';

        $response = $this->http->request('PROPFIND', $this->config->davRoot(), [
            'headers' => ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        $href = DavAcl::hrefFromProperty(
            $response->multiStatus(),
            DavAcl::NS_DAV,
            'current-user-principal'
        );

        if ($href === '') {
            throw new NcProtocolException('current-user-principal non trovato nella risposta CalDAV.');
        }

        return $href;
    }

    /**
     * Calendar-home dell'utente.
     *
     * @throws NcException
     */
    public function calendarHomeHref(string $principalHref): string
    {
        $body = '<?xml version="1.0"?>'
            . '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:prop><c:calendar-home-set/></d:prop></d:propfind>';

        $response = $this->http->request('PROPFIND', $this->config->resolveHref($principalHref), [
            'headers' => ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        $href = DavAcl::hrefFromProperty(
            $response->multiStatus(),
            Calendar::NS_CALDAV,
            'calendar-home-set'
        );

        if ($href === '') {
            throw new NcProtocolException('calendar-home-set non trovato nella risposta CalDAV.');
        }

        return $href;
    }

    /**
     * Elenca i calendari della calendar-home.
     *
     * I condivisi compaiono qui insieme ai personali: Nextcloud li espone dentro
     * la calendar-home del destinatario, quindi un solo PROPFIND li raccoglie
     * tutti e non serve interrogare i principal degli altri utenti.
     *
     * @return Calendar[]
     * @throws NcException
     */
    public function calendars(?string $principalHref = null, ?string $homeHref = null): array
    {
        $principalHref = $principalHref ?? $this->principalHref();
        $homeHref      = $homeHref ?? $this->calendarHomeHref($principalHref);

        // Le proprietà richieste sono quelle che Nextcloud espone davvero:
        // `current-user-privileges` risponderebbe 404, la scrivibilità si ricava
        // da `d:acl`.
        $body = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"
            xmlns:cs="http://calendarserver.org/ns/"
            xmlns:nco="http://nextcloud.org/ns" xmlns:ncc="http://nextcloud.com/ns">
  <d:prop>
    <d:resourcetype/>
    <d:displayname/>
    <d:owner/>
    <d:acl/>
    <cs:getctag/>
    <c:supported-calendar-component-set/>
    <nco:owner-displayname/>
    <ncc:owner-displayname/>
  </d:prop>
</d:propfind>
XML;

        $response = $this->http->request('PROPFIND', $this->config->resolveHref($homeHref), [
            'headers' => ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        $calendars = [];

        foreach ($response->multiStatus() as $item) {
            // La collection radice compare insieme ai figli: non è un calendario
            // e fromMultiStatusItem la scarta da sé (nessun resourcetype
            // calendar), ma il confronto esplicito rende l'intento leggibile.
            if (Path::hrefMatches($item['href'], $homeHref)) {
                continue;
            }

            $calendar = Calendar::fromMultiStatusItem($item, $principalHref);

            if ($calendar !== null) {
                $calendars[] = $calendar;
            }
        }

        usort($calendars, static function (Calendar $a, Calendar $b): int {
            // I propri prima dei condivisi, poi per nome: l'utente cerca il suo
            // calendario personale, non quello di un collega.
            if ($a->isShared() !== $b->isShared()) {
                return $a->isShared() ? 1 : -1;
            }

            return strcasecmp($a->displayName(), $b->displayName());
        });

        return $calendars;
    }

    /**
     * Cerca un evento per UID in una collection.
     *
     * È l'unica via affidabile: il nome del file non è prevedibile, perché per
     * gli utenti interni lo genera Nextcloud.
     *
     * @return array{href:string,etag:string,ics:string}|null
     * @throws NcException
     */
    public function findByUid(string $collectionHref, string $uid): ?array
    {
        // collation i;octet = confronto byte-esatto: gli UID sono
        // case-sensitive, e un confronto case-insensitive potrebbe agganciare
        // l'evento sbagliato.
        $body = sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:prop><d:getetag/><c:calendar-data/></d:prop>'
            . '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
            . '<c:prop-filter name="UID"><c:text-match collation="i;octet">%s</c:text-match>'
            . '</c:prop-filter></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>',
            htmlspecialchars($uid, ENT_XML1 | ENT_QUOTES, 'UTF-8')
        );

        $response = $this->http->request('REPORT', $this->config->resolveHref($collectionHref), [
            'headers' => ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        foreach ($response->multiStatus() as $item) {
            $etag = '';
            $ics  = '';

            foreach ($item['props'] as $prop) {
                $dav    = $prop->children(Calendar::NS_DAV);
                $caldav = $prop->children(Calendar::NS_CALDAV);

                if (isset($dav->getetag)) {
                    $etag = trim((string) $dav->getetag, "\" \t\n\r");
                }

                if (isset($caldav->{'calendar-data'})) {
                    $ics = (string) $caldav->{'calendar-data'};
                }
            }

            if ($ics !== '') {
                return ['href' => (string) $item['href'], 'etag' => $etag, 'ics' => $ics];
            }
        }

        return null;
    }

    /**
     * Header che dice al server di NON fare scheduling per questa richiesta.
     *
     * `Schedule-Reply: F` è il meccanismo della RFC 6638 §8.1: su un `PUT` o un
     * `DELETE` fatti da un partecipante, il server genererebbe e spedirebbe da
     * sé la `REPLY` all'organizzatore. Quando la mandiamo noi, la sua è un
     * duplicato — e l'organizzatore riceve due mail per la stessa risposta.
     *
     * Vale **solo per la richiesta** in cui compare: non lascia tracce
     * nell'oggetto salvato, quindi una risposta data in seguito dall'app
     * Calendario di Nextcloud continua a essere spedita dal server come sempre.
     * È la differenza con `SCHEDULE-AGENT=CLIENT`, che è una proprietà
     * dell'oggetto e spegnerebbe lo scheduling per sempre.
     *
     * Verificato su Nextcloud 33: sia `sabre/dav`
     * (`CalDAV\Schedule\Plugin::scheduleReply()`) sia l'override di Nextcloud
     * controllano l'header prima di qualunque invio.
     *
     * @return array<string,string> header da aggiungere, vuoto se il server deve fare il suo lavoro
     */
    public static function schedulingHeaders(bool $serverSchedules): array
    {
        return $serverSchedules ? [] : ['Schedule-Reply' => 'F'];
    }

    /**
     * Crea un oggetto calendario.
     *
     * `If-None-Match: *` trasforma un conflitto in un 412 gestibile invece di
     * una sovrascrittura silenziosa.
     *
     * @param bool $serverSchedules false se la REPLY all'organizzatore la
     *                              mandiamo noi (vedi schedulingHeaders())
     *
     * @return string etag del nuovo oggetto, se il server lo restituisce
     * @throws NcConflictException se l'oggetto esiste già
     * @throws NcException
     */
    public function create(string $collectionHref, string $filename, string $ics, bool $serverSchedules = true): string
    {
        $url = rtrim($this->config->resolveHref($collectionHref), '/') . '/' . rawurlencode($filename);

        $response = $this->http->request('PUT', $url, [
            'headers' => self::schedulingHeaders($serverSchedules) + [
                'Content-Type'  => 'text/calendar; charset=utf-8',
                'If-None-Match' => '*',
            ],
            'body'   => $ics,
            'expect' => [201, 204],
        ]);

        return (string) $response->etag();
    }

    /**
     * Aggiorna un oggetto esistente.
     *
     * `If-Match` con l'etag letto: se qualcun altro ha modificato l'evento nel
     * frattempo si ottiene un 412 e si rilegge, invece di sovrascrivere il suo
     * lavoro.
     *
     * @throws NcConflictException su etag obsoleto
     * @throws NcException
     */
    public function update(string $href, string $ics, string $etag = '', bool $serverSchedules = true): string
    {
        $headers = self::schedulingHeaders($serverSchedules)
            + ['Content-Type' => 'text/calendar; charset=utf-8'];

        if ($etag !== '') {
            $headers['If-Match'] = '"' . $etag . '"';
        }

        $response = $this->http->request('PUT', $this->config->resolveHref($href), [
            'headers' => $headers,
            'body'    => $ics,
            'expect'  => [200, 201, 204],
        ]);

        return (string) $response->etag();
    }

    /**
     * Sposta un oggetto in un altro calendario dello stesso utente.
     *
     * È lo spostamento del server (`MOVE`), non un copia-e-cancella: l'oggetto
     * resta lo stesso, con il suo stato di scheduling, e il server non manda nulla
     * all'organizzatore. Funziona fra calendari propri; verso un calendario
     * condiviso da un altro utente il server lo rifiuta, ed è il chiamante a
     * decidere cosa fare.
     *
     * `Overwrite: F`: se nella destinazione c'è già un oggetto con quel nome non
     * lo si sovrascrive.
     *
     * @return string href dell'oggetto nella nuova collection
     * @throws NcException se il server non accetta lo spostamento
     */
    public function move(string $href, string $targetCollectionHref): string
    {
        $name        = basename(rtrim($href, '/'));
        $destination = rtrim($this->config->resolveHref($targetCollectionHref), '/') . '/' . $name;

        $this->http->request('MOVE', $this->config->resolveHref($href), [
            'headers' => ['Destination' => $destination, 'Overwrite' => 'F'],
            'expect'  => [201, 204],
        ]);

        return rtrim($targetCollectionHref, '/') . '/' . $name;
    }

    /**
     * Elimina un oggetto calendario.
     *
     * Usato alla ricezione di un `METHOD:CANCEL`.
     *
     * @throws NcException
     */
    public function delete(string $href, string $etag = '', bool $serverSchedules = true): void
    {
        $headers = self::schedulingHeaders($serverSchedules);

        if ($etag !== '') {
            $headers['If-Match'] = '"' . $etag . '"';
        }

        // 404 accettato: se l'oggetto non c'è più, il risultato voluto è già
        // raggiunto e segnalarlo come errore confonderebbe l'utente.
        $this->http->request('DELETE', $this->config->resolveHref($href), [
            'headers' => $headers,
            'expect'  => [204, 200, 404],
        ]);
    }

}
