<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — client CardDAV: scoperta delle rubriche e lettura/scrittura dei
 * contatti.
 *
 * La discovery è la stessa di CalDAV con un altro namespace:
 *
 *     PROPFIND /remote.php/dav/            -> current-user-principal
 *     PROPFIND <principal>                 -> addressbook-home-set  (CardDAV)
 *     PROPFIND <home> Depth: 1             -> le rubriche
 *
 * Non è una sincronizzazione: non c'è sync-token né stato incrementale. La
 * lettura è un `addressbook-query` che porta tutte le vCard con i loro etag, e la
 * scrittura è un PUT o un DELETE su un singolo oggetto, condizionati dall'etag
 * così che una modifica concorrente diventi un 412 invece di una sovrascrittura.
 * A tenere una copia locale per la ricerca pensa ContactStore.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class CardDavClient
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
            throw new NcProtocolException('current-user-principal non trovato nella risposta CardDAV.');
        }

        return $href;
    }

    /**
     * Home delle rubriche dell'utente.
     *
     * `addressbook-home-set` è nel namespace CardDAV ma contiene un `<d:href>`:
     * il cambio di namespace lo gestisce DavAcl::hrefFromProperty, ed è
     * obbligatorio — senza, la proprietà risulta assente senza alcun errore.
     *
     * @throws NcException
     */
    public function addressBookHomeHref(string $principalHref): string
    {
        $body = '<?xml version="1.0"?>'
            . '<d:propfind xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav">'
            . '<d:prop><card:addressbook-home-set/></d:prop></d:propfind>';

        $response = $this->http->request('PROPFIND', $this->config->resolveHref($principalHref), [
            'headers' => ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        $href = DavAcl::hrefFromProperty(
            $response->multiStatus(),
            AddressBook::NS_CARDDAV,
            'addressbook-home-set'
        );

        if ($href === '') {
            throw new NcProtocolException('addressbook-home-set non trovato nella risposta CardDAV.');
        }

        return $href;
    }

    /**
     * Elenca le rubriche dell'utente, comprese quelle condivise con lui.
     *
     * Come per i calendari, Nextcloud espone le rubriche condivise dentro la home
     * del destinatario: un solo PROPFIND le raccoglie tutte.
     *
     * @return AddressBook[]
     * @throws NcException
     */
    public function addressBooks(?string $principalHref = null, ?string $homeHref = null): array
    {
        $principalHref = $principalHref ?? $this->principalHref();
        $homeHref      = $homeHref ?? $this->addressBookHomeHref($principalHref);

        // Le proprietà richieste sono quelle che Nextcloud espone davvero:
        // `current-user-privileges` risponderebbe 404. Il nome del proprietario
        // si chiede in entrambi i namespace Nextcloud, perché risponde solo uno
        // dei due e quale non è documentato.
        $body = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<d:propfind xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav"
            xmlns:cs="http://calendarserver.org/ns/"
            xmlns:nco="http://nextcloud.org/ns" xmlns:ncc="http://nextcloud.com/ns">
  <d:prop>
    <d:resourcetype/>
    <d:displayname/>
    <d:owner/>
    <d:acl/>
    <cs:getctag/>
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

        $books = [];

        foreach ($response->multiStatus() as $item) {
            // La home compare insieme ai figli: non è una rubrica e
            // fromMultiStatusItem la scarta da sé, ma il confronto esplicito
            // rende l'intento leggibile.
            if (Path::hrefMatches($item['href'], $homeHref)) {
                continue;
            }

            $book = AddressBook::fromMultiStatusItem($item, $principalHref);

            if ($book !== null) {
                $books[] = $book;
            }
        }

        usort($books, static function (AddressBook $a, AddressBook $b): int {
            // Le proprie prima delle condivise, poi per nome: l'utente cerca la
            // sua rubrica, non quella di un collega.
            if ($a->isShared() !== $b->isShared()) {
                return $a->isShared() ? 1 : -1;
            }

            return strcasecmp($a->displayName(), $b->displayName());
        });

        return $books;
    }

    /**
     * `getctag` di una rubrica: cambia a ogni modifica del contenuto.
     *
     * È il perno della sincronizzazione: una sola richiesta leggera dice se
     * qualcosa è cambiato, evitando di riscaricare le vCard a ogni ricerca.
     *
     * @return string stringa vuota se il server non lo espone
     * @throws NcException
     */
    public function ctag(string $bookHref): string
    {
        $body = '<?xml version="1.0"?>'
            . '<d:propfind xmlns:d="DAV:" xmlns:cs="http://calendarserver.org/ns/">'
            . '<d:prop><cs:getctag/></d:prop></d:propfind>';

        $response = $this->http->request('PROPFIND', $this->config->resolveHref($bookHref), [
            'headers' => ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        foreach ($response->multiStatus() as $item) {
            foreach ($item['props'] as $prop) {
                $cs = $prop->children('http://calendarserver.org/ns/');

                if (isset($cs->getctag)) {
                    return trim((string) $cs->getctag);
                }
            }
        }

        return '';
    }

    /**
     * Scarica tutte le vCard di una rubrica.
     *
     * Si usa `addressbook-query` senza filtri invece di un PROPFIND seguito da
     * `addressbook-multiget`: una richiesta invece di due, e il contenuto arriva
     * già insieme agli etag.
     *
     * Il numero di contatti è limitato: una rubrica enorme riempirebbe la cache e
     * la memoria del processo PHP, e il completamento dei destinatari resterebbe
     * comunque inutilizzabile. Oltre il limite si tronca e lo si dichiara al
     * chiamante, invece di far esaurire la memoria a metà richiesta.
     *
     * @return array{contacts:array<int,array{href:string,etag:string,vcard:string}>,truncated:bool}
     * @throws NcException
     */
    public function contacts(string $bookHref, int $limit = 5000): array
    {
        $body = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<card:addressbook-query xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav">'
            . '<d:prop><d:getetag/><card:address-data/></d:prop>'
            . '</card:addressbook-query>';

        $response = $this->http->request('REPORT', $this->config->resolveHref($bookHref), [
            'headers' => ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        $contacts  = [];
        $truncated = false;

        foreach ($response->multiStatus() as $item) {
            if (count($contacts) >= $limit) {
                $truncated = true;
                break;
            }

            $etag  = '';
            $vcard = '';

            foreach ($item['props'] as $prop) {
                $dav  = $prop->children(DavAcl::NS_DAV);
                $card = $prop->children(AddressBook::NS_CARDDAV);

                if (isset($dav->getetag)) {
                    $etag = trim((string) $dav->getetag, "\" \t\n\r");
                }

                if (isset($card->{'address-data'})) {
                    $vcard = (string) $card->{'address-data'};
                }
            }

            if ($vcard === '') {
                continue;
            }

            $contacts[] = [
                'href'  => (string) $item['href'],
                'etag'  => $etag,
                'vcard' => $vcard,
            ];
        }

        return ['contacts' => $contacts, 'truncated' => $truncated];
    }

    /**
     * Legge una singola vCard con il suo etag.
     *
     * Serve prima di un aggiornamento: la modifica si applica alla vCard che sta
     * sul server ADESSO, non alla copia in cache. Senza questo passaggio un
     * campo aggiunto su Nextcloud dopo l'ultima sincronizzazione verrebbe
     * cancellato dalla prima modifica fatta da Roundcube.
     *
     * @return array{href:string,etag:string,vcard:string}
     * @throws NcException
     */
    public function contact(string $href): array
    {
        $response = $this->http->request('GET', $this->config->resolveHref($href), [
            'headers' => ['Accept' => 'text/vcard, text/directory, */*'],
            'expect'  => [200],
        ]);

        return [
            'href'  => $href,
            'etag'  => (string) $response->etag(),
            'vcard' => $response->body(),
        ];
    }

    /**
     * Crea un contatto nella rubrica indicata.
     *
     * `If-None-Match: *` trasforma una collisione di nome file in un 412
     * gestibile invece di una sovrascrittura silenziosa di un altro contatto.
     *
     * @return array{href:string,etag:string}
     * @throws NcConflictException se un oggetto con quel nome esiste già
     * @throws NcException
     */
    public function createContact(string $bookHref, string $filename, string $vcard): array
    {
        $href = rtrim($bookHref, '/') . '/' . rawurlencode($filename);

        $response = $this->http->request('PUT', $this->config->resolveHref($href), [
            'headers' => [
                'Content-Type'  => 'text/vcard; charset=utf-8',
                'If-None-Match' => '*',
            ],
            'body'   => $vcard,
            'expect' => [201, 204],
        ]);

        return ['href' => $href, 'etag' => (string) $response->etag()];
    }

    /**
     * Aggiorna un contatto esistente.
     *
     * Con `If-Match` una modifica concorrente produce un 412 invece di
     * sovrascrivere il lavoro di qualcun altro: il chiamante rilegge e riapplica.
     *
     * @return string etag nuovo, se il server lo restituisce
     * @throws NcConflictException su etag obsoleto
     * @throws NcException
     */
    public function updateContact(string $href, string $vcard, string $etag = ''): string
    {
        $headers = ['Content-Type' => 'text/vcard; charset=utf-8'];

        if ($etag !== '') {
            $headers['If-Match'] = '"' . $etag . '"';
        }

        $response = $this->http->request('PUT', $this->config->resolveHref($href), [
            'headers' => $headers,
            'body'    => $vcard,
            'expect'  => [200, 201, 204],
        ]);

        return (string) $response->etag();
    }

    /**
     * Sposta un contatto in un'altra rubrica (metodo WebDAV `MOVE`).
     *
     * L'UID della vCard non cambia — resta lo stesso oggetto, solo in una
     * collection diversa — ma l'`href` sì, perché la collection fa parte del
     * percorso: chi derivava un id dall'href (`ContactCard::idFor`) vede quindi
     * un id nuovo dopo lo spostamento.
     *
     * `Overwrite: F` evita di sovrascrivere un oggetto che a destinazione avesse
     * già lo stesso nome file: un 412 diventa `NcConflictException` invece di
     * perdere in silenzio il contatto che stava lì. `If-Match`, quando c'è un
     * etag, condiziona lo spostamento allo stato letto l'ultima volta — stesso
     * principio di `updateContact` e `deleteContact`.
     *
     * Verificato dal vivo contro Nextcloud 33.0.9, con un utente di
     * prova e due rubriche create per l'occasione: lo spostamento riesce (201),
     * l'oggetto sparisce dalla rubrica di partenza e compare in quella di
     * arrivo con lo stesso UID, non duplica, è ripetibile nei due sensi, e
     * `Overwrite: F` rifiuta (412) senza toccare nulla se a destinazione c'è
     * già un file con quel nome. La risposta a un MOVE riuscito non porta un
     * etag nuovo: va riletto chi ne ha bisogno.
     *
     * @throws NcConflictException su etag obsoleto, o se l'oggetto di
     *                              destinazione esiste già
     * @throws NcException
     */
    public function moveContact(string $href, string $destinationHref, string $etag = ''): void
    {
        $headers = [
            'Destination' => $this->config->resolveHref($destinationHref),
            'Overwrite'   => 'F',
        ];

        if ($etag !== '') {
            $headers['If-Match'] = '"' . $etag . '"';
        }

        $this->http->request('MOVE', $this->config->resolveHref($href), [
            'headers' => $headers,
            'expect'  => [201, 204],
        ]);
    }

    /**
     * Elimina un contatto.
     *
     * 404 accettato: se il contatto non c'è più il risultato voluto è già
     * raggiunto, e segnalarlo come errore confonderebbe l'utente.
     *
     * @throws NcConflictException su etag obsoleto
     * @throws NcException
     */
    public function deleteContact(string $href, string $etag = ''): void
    {
        $headers = [];

        if ($etag !== '') {
            $headers['If-Match'] = '"' . $etag . '"';
        }

        $this->http->request('DELETE', $this->config->resolveHref($href), [
            'headers' => $headers,
            'expect'  => [204, 200, 404],
        ]);
    }
}
