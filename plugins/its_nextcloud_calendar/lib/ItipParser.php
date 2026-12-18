<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — interpretazione dei messaggi iTip (RFC 5546).
 *
 * Trasforma un `text/calendar` ricevuto in un ItipEvent. Sta in una classe
 * separata, con metodi statici e senza dipendenze da Roundcube, perché è la
 * parte che decide se un invito viene riconosciuto: va verificata senza rete e
 * senza mailbox, su ICS reali.
 *
 * Il parsing usa sabre/vobject, già presente in Roundcube: scrivere un parser
 * iCalendar a mano significa sbagliare le date, il folding e le ricorrenze.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Calendar;

use ITS\Nextcloud\Text;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

final class ItipParser
{
    /**
     * Interpreta un ICS.
     *
     * @param string[]           $myEmails   indirizzi dell'utente corrente (tutte le identità)
     * @param \DateTimeZone|null $floatingTz fuso in cui leggere gli orari "floating",
     *                                       cioè senza TZID né Z: la RFC 5545 (§3.3.5)
     *                                       li definisce come ora locale di chi li
     *                                       guarda, quindi è il fuso dell'utente. Null =
     *                                       fuso di default di PHP (UTC nel container).
     *
     * @return ItipEvent|null null se il contenuto non è un calendario con un VEVENT
     */
    public static function parse(string $ics, array $myEmails = [], ?\DateTimeZone $floatingTz = null): ?ItipEvent
    {
        $calendar = self::read($ics);

        if ($calendar === null) {
            return null;
        }

        $vevent = self::firstVevent($calendar);

        if ($vevent === null) {
            // VTODO e VJOURNAL sono fuori dal perimetro dichiarato: si ignorano
            // invece di mostrare un pannello che non saprebbe cosa fare.
            return null;
        }

        $myEmails = self::normalizeEmails($myEmails);
        $attendees = self::attendees($vevent);

        // METHOD assente: la RFC lo richiede sui messaggi iTip, ma un .ics
        // allegato "per conoscenza" ne è spesso privo. Vale PUBLISH, cioè
        // archiviabile ma senza RSVP.
        $method = isset($calendar->METHOD)
            ? strtoupper(trim((string) $calendar->METHOD))
            : ItipEvent::METHOD_PUBLISH;

        $start = self::dateOf($vevent, 'DTSTART', $floatingTz);

        return new ItipEvent([
            'method'        => $method,
            'uid'           => isset($vevent->UID) ? trim((string) $vevent->UID) : '',
            'sequence'      => isset($vevent->SEQUENCE) ? (int) (string) $vevent->SEQUENCE : 0,
            'recurrence_id' => isset($vevent->{'RECURRENCE-ID'})
                ? trim((string) $vevent->{'RECURRENCE-ID'})
                : '',
            'dtstamp'       => isset($vevent->DTSTAMP) ? trim((string) $vevent->DTSTAMP) : '',
            // SUMMARY e LOCATION passano da singleLine(): finiscono nell'oggetto
            // della mail di risposta, dove un ritorno a capo inietterebbe un
            // header.
            'summary'       => isset($vevent->SUMMARY) ? Text::singleLine((string) $vevent->SUMMARY) : '',
            'location'      => isset($vevent->LOCATION) ? Text::singleLine((string) $vevent->LOCATION) : '',
            'start'         => $start,
            'end'           => self::endOf($vevent, $start, $floatingTz),
            'all_day'       => self::isAllDay($vevent),
            'organizer'     => self::person($vevent, 'ORGANIZER'),
            'attendees'     => $attendees,
            'raw_ics'       => $ics,
            'my_index'      => self::indexOfMe($attendees, $myEmails),
        ]);
    }

    /**
     * Legge un ICS senza propagare le eccezioni di parsing.
     *
     * Un allegato malformato non deve impedire la visualizzazione del messaggio:
     * il pannello semplicemente non compare.
     */
    public static function read(string $ics): ?VCalendar
    {
        if (trim($ics) === '' || stripos($ics, 'BEGIN:VCALENDAR') === false) {
            return null;
        }

        try {
            // FORGIVING: gli invii di Outlook contengono spesso righe non
            // conformi; rifiutare l'intero invito per questo sarebbe sbagliato,
            // perché il contenuto che ci serve è comunque leggibile.
            $document = Reader::read($ics, Reader::OPTION_FORGIVING);
        } catch (\Throwable $e) {
            return null;
        }

        return $document instanceof VCalendar ? $document : null;
    }

    /**
     * Primo VEVENT "principale".
     *
     * Su un evento ricorrente il messaggio contiene il master più eventuali
     * override con RECURRENCE-ID. Il master è quello SENZA RECURRENCE-ID e va
     * preferito; se ci sono solo override (invito a una singola occorrenza) si
     * prende il primo.
     */
    private static function firstVevent(VCalendar $calendar)
    {
        if (!isset($calendar->VEVENT)) {
            return null;
        }

        $first = null;

        foreach ($calendar->VEVENT as $vevent) {
            if ($first === null) {
                $first = $vevent;
            }

            if (!isset($vevent->{'RECURRENCE-ID'})) {
                return $vevent;
            }
        }

        return $first;
    }

    /**
     * Normalizza un indirizzo di calendario in un'email confrontabile.
     *
     * I CAL-ADDRESS sono `mailto:` per definizione, ma capita di trovare
     * indirizzi nudi, maiuscole e spazi. Il confronto fra partecipanti si fa su
     * questa forma: sbagliarlo significa non riconoscere l'utente nel proprio
     * invito.
     *
     * ## Perché qui si VALIDA e non solo si normalizza
     *
     * Questo valore arriva da un messaggio ricevuto — cioè da chiunque — e
     * finisce nel campo `To` e nella lista dei destinatari SMTP della risposta
     * iTip. Un indirizzo come
     *
     *     mailto:bob@example.org\r\nBcc: vittima@example.net
     *
     * senza controlli passerebbe intatto: è **iniezione di header** e di
     * destinatari. Allo stesso modo una virgola trasformerebbe un destinatario
     * in due.
     *
     * Un indirizzo che non supera i controlli diventa stringa vuota: chi chiama
     * lo tratta come "nessun indirizzo", quindi al massimo non si riconosce un
     * partecipante o non si invia una risposta. È molto meglio di spedire a
     * destinatari scelti dal mittente dell'invito.
     */
    public static function normalizeEmail(string $address): string
    {
        $address = trim($address);

        if (stripos($address, 'mailto:') === 0) {
            $address = substr($address, 7);
        }

        // Alcuni client inviano `mailto:Nome <a@b>`: conta solo la parte fra
        // parentesi angolari. Va fatto PRIMA dei controlli, altrimenti la forma
        // legittima verrebbe scartata per via degli angolari stessi.
        if (preg_match('/<([^>]+)>/', $address, $m) === 1) {
            $address = $m[1];
        }

        $address = strtolower(trim($address));

        if ($address === '') {
            return '';
        }

        // Caratteri di controllo (CR, LF, NUL, tab...): nessun indirizzo valido
        // li contiene, e sono esattamente quelli che spezzano un header.
        if (preg_match('/[\x00-\x1F\x7F]/', $address) === 1) {
            return '';
        }

        // Separatori di lista e delimitatori di header: una virgola o un
        // punto e virgola trasformerebbero un destinatario in molti.
        if (preg_match('/[\s,;:<>"\'\\\\()\[\]]/u', $address) === 1) {
            return '';
        }

        // Esattamente una chiocciola, con qualcosa da entrambe le parti.
        if (substr_count($address, '@') !== 1) {
            return '';
        }

        [$local, $domain] = explode('@', $address, 2);

        if ($local === '' || $domain === '' || strpos($domain, '.') === false) {
            return '';
        }

        return $address;
    }

    /**
     * Pattern dei link di risposta inseriti nel corpo del messaggio dal
     * groupware dell'ORGANIZZATORE.
     *
     * Nextcloud verificato su istanza reale: il route è
     * `/apps/dav/invitation/{accept|decline|moreOptions}/{token}`, generato in
     * URL assoluto verso l'istanza dell'organizzatore.
     *
     * L'elenco è estendibile da configurazione perché ogni groupware usa i propri
     * indirizzi e non è possibile enumerarli tutti: quelli non riconosciuti non
     * producono l'avviso, che è un mancato aiuto e non un danno.
     */
    public const SCHEDULING_LINK_PATTERNS = [
        '#/apps/dav/invitation/(accept|decline|moreOptions)/#i',
    ];

    /**
     * Il corpo del messaggio contiene pulsanti di risposta dell'organizzatore?
     *
     * Serve a un avviso, non a una decisione: quei link puntano al server
     * dell'organizzatore e aggiornano SOLO la sua copia dell'evento. Chi li usa
     * crede di aver accettato, e nel proprio calendario non trova nulla.
     *
     * @param string[] $extraPatterns pattern aggiuntivi dalla configurazione
     */
    public static function hasSchedulingLinks(string $body, array $extraPatterns = []): bool
    {
        if ($body === '') {
            return false;
        }

        foreach (array_merge(self::SCHEDULING_LINK_PATTERNS, $extraPatterns) as $pattern) {
            // Un pattern sbagliato in configurazione non deve far fallire la
            // visualizzazione del messaggio: preg_match emette un warning e
            // restituisce false, che qui si tratta come "non trovato".
            if (@preg_match($pattern, $body) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $emails
     * @return string[] normalizzati, senza vuoti né duplicati
     */
    public static function normalizeEmails(array $emails): array
    {
        $out = [];

        foreach ($emails as $email) {
            $normalized = self::normalizeEmail((string) $email);

            if ($normalized !== '' && !in_array($normalized, $out, true)) {
                $out[] = $normalized;
            }
        }

        return $out;
    }

    /**
     * Indice del partecipante che corrisponde all'utente.
     *
     * Si confrontano TUTTE le identità: un invito arriva spesso a un alias, e
     * cercare solo l'identità predefinita è il motivo per cui l'RSVP non
     * comparirebbe proprio quando serve.
     *
     * @param array<int,array{email:string}> $attendees
     * @param string[]                       $myEmails già normalizzati
     */
    public static function indexOfMe(array $attendees, array $myEmails): int
    {
        if ($myEmails === []) {
            return -1;
        }

        foreach ($attendees as $index => $attendee) {
            if (in_array($attendee['email'], $myEmails, true)) {
                return $index;
            }
        }

        return -1;
    }

    /**
     * Partecipanti del VEVENT.
     *
     * @return array<int,array{email:string,name:string,partstat:string,role:string,rsvp:bool,cutype:string}>
     */
    private static function attendees($vevent): array
    {
        if (!isset($vevent->ATTENDEE)) {
            return [];
        }

        $out = [];

        foreach ($vevent->ATTENDEE as $attendee) {
            $email = self::normalizeEmail((string) $attendee->getValue());

            // Alcuni client (Outlook) mettono un CAL-ADDRESS non-mailto e
            // l'indirizzo vero nel parametro EMAIL: senza questo l'utente non
            // si riconosce nel proprio invito.
            if ($email === '' || strpos($email, '@') === false) {
                $fallback = $attendee['EMAIL'];

                if ($fallback !== null) {
                    $email = self::normalizeEmail((string) $fallback);
                }
            }

            if ($email === '') {
                continue;
            }

            $out[] = [
                'email'    => $email,
                'name'     => self::paramString($attendee, 'CN'),
                'partstat' => strtoupper(self::paramString($attendee, 'PARTSTAT')),
                'role'     => strtoupper(self::paramString($attendee, 'ROLE')),
                'rsvp'     => strcasecmp(self::paramString($attendee, 'RSVP'), 'TRUE') === 0,
                'cutype'   => strtoupper(self::paramString($attendee, 'CUTYPE')),
            ];
        }

        return $out;
    }

    /**
     * ORGANIZER o simile, come coppia email/nome.
     *
     * @return array{email:string,name:string}
     */
    private static function person($vevent, string $property): array
    {
        if (!isset($vevent->{$property})) {
            return ['email' => '', 'name' => ''];
        }

        $node = $vevent->{$property};

        return [
            'email' => self::normalizeEmail((string) $node->getValue()),
            'name'  => self::paramString($node, 'CN'),
        ];
    }

    /**
     * Parametro di proprietà come stringa, vuota se assente.
     *
     * Ridotto a riga singola: il `CN` finisce nel nome visualizzato del
     * destinatario della risposta, quindi in un header, e il suo contenuto lo
     * decide chi manda l'invito.
     */
    private static function paramString($node, string $parameter): string
    {
        $value = $node[$parameter];

        return $value === null ? '' : Text::singleLine((string) $value);
    }

    /** Un evento è "tutto il giorno" quando DTSTART è una DATE senza ora. */
    private static function isAllDay($vevent): bool
    {
        if (!isset($vevent->DTSTART)) {
            return false;
        }

        $dtstart = $vevent->DTSTART;

        return method_exists($dtstart, 'hasTime') && !$dtstart->hasTime();
    }

    /**
     * Data di una proprietà DTSTART/DTEND.
     *
     * Tre forme, tre regole (RFC 5545 §3.3.5):
     *
     *   - con TZID o in UTC (`Z`): il fuso è nel dato, `$floatingTz` è ignorato;
     *   - floating (senza fuso): è l'ora locale di chi guarda, quindi si legge
     *     in `$floatingTz`. Letta in UTC, un invito per le 12:00 comparirebbe
     *     alle 14:00 a Roma;
     *   - DATE senza ora (tutto il giorno): sempre mezzanotte UTC, qualunque sia
     *     il fuso di PHP. Il pannello la formatta senza conversione, e una
     *     mezzanotte in un altro fuso la farebbe slittare al giorno prima.
     */
    private static function dateOf($vevent, string $property, ?\DateTimeZone $floatingTz = null): ?\DateTimeInterface
    {
        if (!isset($vevent->{$property})) {
            return null;
        }

        $node = $vevent->{$property};

        try {
            $timezone = method_exists($node, 'hasTime') && !$node->hasTime()
                ? new \DateTimeZone('UTC')
                : $floatingTz;

            return $node->getDateTime($timezone);
        } catch (\Throwable $e) {
            // Una data non interpretabile non deve far sparire l'invito: il
            // pannello mostrerà l'evento senza l'orario.
            return null;
        }
    }

    /**
     * Fine dell'evento.
     *
     * DTEND è opzionale: con DURATION si calcola, altrimenti la fine coincide
     * con l'inizio (RFC 5545 §3.6.1).
     */
    private static function endOf($vevent, ?\DateTimeInterface $start, ?\DateTimeZone $floatingTz): ?\DateTimeInterface
    {
        $end = self::dateOf($vevent, 'DTEND', $floatingTz);

        if ($end !== null) {
            return $end;
        }

        if ($start === null || !isset($vevent->DURATION)) {
            return $start;
        }

        try {
            $duration = $vevent->DURATION->getDateInterval();

            return (new \DateTimeImmutable('@' . $start->getTimestamp()))
                ->setTimezone($start->getTimezone())
                ->add($duration);
        } catch (\Throwable $e) {
            return $start;
        }
    }
}
