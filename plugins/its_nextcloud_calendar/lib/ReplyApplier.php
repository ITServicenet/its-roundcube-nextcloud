<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — applicazione di una risposta ricevuta (`METHOD:REPLY`).
 *
 * Quando un invitato ESTERNO (Gmail, Microsoft 365…) risponde dal proprio client,
 * all'organizzatore arriva una mail con la sua risposta. Nextcloud la applicherebbe
 * con l'app Mail; senza, lo stato dell'invitato nell'evento resta «in attesa».
 * Qui la risposta si applica all'evento dell'organizzatore.
 *
 * Quattro regole, tutte volute:
 *
 *   1. **Il mittente deve coincidere con l'invitato che risponde.** Una mail si
 *      falsifica: senza il confronto chiunque potrebbe cambiare lo stato di
 *      qualcun altro. Il controllo sta fuori da questa classe (senderMatches()),
 *      ma è obbligatorio per chi la chiama.
 *   2. **Si cerca l'evento per UID in tutti i calendari scrivibili**, non solo nel
 *      predefinito: l'evento può stare in uno condiviso (come nella #18).
 *   3. **Si cambia solo la PARTSTAT dell'invitato che risponde.** Le altre
 *      proprietà dell'evento, e gli altri invitati, restano intatti.
 *   4. **Una risposta a una versione superata non si applica** (SEQUENCE minore di
 *      quella dell'evento): riaprire una vecchia mail non deve riportare indietro
 *      lo stato.
 *   6. **Una risposta più vecchia di una già applicata non vale.** A parità di
 *      SEQUENCE decide il DTSTAMP (RFC 5546 §2.1.5): se un invitato prima accetta e
 *      poi rifiuta, riaprire (o rileggere in un recupero) la mail dell'«accetto» non
 *      deve riportare indietro lo stato. Il DTSTAMP dell'ultima risposta applicata
 *      sta sull'ATTENDEE, nel parametro `X-ITS-REPLY-DTSTAMP`.
 *   5. **L'organizzatore si verifica sull'evento archiviato**, non sul messaggio.
 *      Il messaggio può non portare ORGANIZER (la RFC 5546 §3.2.3 lo richiede, ma
 *      Exchange/Outlook è segnalato come uno che lo toglie): la fonte attendibile è
 *      l'evento che l'utente ha già in calendario, e solo se ne è l'organizzatore
 *      la risposta si applica.
 *
 * Provato in locale: il `PUT` dell'organizzatore che cambia soltanto la PARTSTAT di
 * un invitato non fa partire nuove mail di invito agli altri.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Calendar;

use ITS\Nextcloud\CalDavClient;
use ITS\Nextcloud\Calendar as NcCalendar;
use ITS\Nextcloud\NcConflictException;

final class ReplyApplier
{
    public const UPDATED     = 'updated';
    public const UNCHANGED   = 'unchanged';
    public const STALE       = 'stale';
    public const NO_ATTENDEE = 'no_attendee';
    public const OCCURRENCE  = 'occurrence';
    public const NOT_FOUND   = 'not_found';
    public const UNREADABLE  = 'unreadable';
    public const NOT_ORGANIZER = 'not_organizer';
    public const OUTDATED    = 'outdated';

    /**
     * Parametro con cui si ricorda, sull'ATTENDEE, il DTSTAMP dell'ultima risposta
     * applicata. Un parametro `X-` è ammesso dalla RFC 5545 (§3.2) e un client che
     * non lo conosce lo ignora; se un client dell'organizzatore lo perde nel
     * riscrivere l'evento, si torna al caso «nessun DTSTAMP noto» e si applica.
     */
    public const STAMP_PARAM = 'X-ITS-REPLY-DTSTAMP';

    /** Le sole risposte che hanno senso come stato di un invitato. */
    private const ANSWERS = [
        ItipEvent::PARTSTAT_ACCEPTED,
        ItipEvent::PARTSTAT_DECLINED,
        ItipEvent::PARTSTAT_TENTATIVE,
    ];

    /**
     * L'invitato che sta rispondendo.
     *
     * Una `REPLY` ne contiene uno solo, ed è lui. Se ce ne fossero di più (client
     * non conformi) si accetta solo quello che coincide con il mittente: indovinare
     * significherebbe applicare la risposta a chi non l'ha data.
     *
     * @return array{email:string,name:string,partstat:string,role:string,rsvp:bool,cutype:string}|null
     */
    public static function replyingAttendee(ItipEvent $reply, string $senderEmail): ?array
    {
        $all = $reply->attendees();

        if (count($all) === 1) {
            return $all[0];
        }

        $sender = ItipParser::normalizeEmail($senderEmail);

        if ($sender === '') {
            return null;
        }

        foreach ($all as $attendee) {
            if ($attendee['email'] === $sender) {
                return $attendee;
            }
        }

        return null;
    }

    /**
     * Il mittente del messaggio è l'invitato che risponde?
     *
     * Confronto sugli indirizzi normalizzati (minuscole, senza `mailto:`). Un
     * delegato che risponde per un altro NON passa: l'organizzatore deve poterlo
     * decidere da sé.
     */
    public static function senderMatches(string $senderEmail, string $attendeeEmail): bool
    {
        $sender   = ItipParser::normalizeEmail($senderEmail);
        $attendee = ItipParser::normalizeEmail($attendeeEmail);

        return $sender !== '' && $sender === $attendee;
    }

    /**
     * Applica la risposta all'ICS archiviato.
     *
     * Funzione pura: nessuna rete, provata con ICS di esempio.
     *
     * @param string[]|null $organizerEmails indirizzi dell'utente, normalizzati: se
     *                                       indicati, l'ORGANIZER dell'evento archiviato
     *                                       deve essere uno di questi
     *
     * @return array{status:string,ics:?string} `ics` valorizzato solo se `status` è UPDATED
     */
    public static function applyToIcs(string $storedIcs, ItipEvent $reply, string $attendeeEmail, string $partstat, ?array $organizerEmails = null): array
    {
        $partstat = strtoupper(trim($partstat));
        $wanted   = ItipParser::normalizeEmail($attendeeEmail);

        if ($wanted === '' || !in_array($partstat, self::ANSWERS, true)) {
            return ['status' => self::NO_ATTENDEE, 'ics' => null];
        }

        $calendar = ItipParser::read($storedIcs);

        if ($calendar === null || !isset($calendar->VEVENT)) {
            return ['status' => self::UNREADABLE, 'ics' => null];
        }

        // Chi organizza lo dice l'evento che abbiamo, non la mail: un evento senza
        // ORGANIZER, o organizzato da un altro, non riceve risposte da noi.
        if ($organizerEmails !== null && !in_array(self::storedOrganizer($calendar), $organizerEmails, true)) {
            return ['status' => self::NOT_ORGANIZER, 'ics' => null];
        }

        // Una risposta a una versione più vecchia dell'appuntamento non vale: lo
        // stato che descrive potrebbe riferirsi a un orario che non c'è più.
        if ($reply->sequence() < self::masterSequence($calendar)) {
            return ['status' => self::STALE, 'ics' => null];
        }

        $recurrenceId = $reply->recurrenceId();

        $targets = [];

        foreach ($calendar->VEVENT as $vevent) {
            $isOverride = isset($vevent->{'RECURRENCE-ID'});

            if ($recurrenceId === '') {
                // Nessuna occorrenza indicata: la risposta vale per tutta la serie,
                // quindi per il master e per ogni eccezione.
                $targets[] = $vevent;
            } elseif ($isOverride && trim((string) $vevent->{'RECURRENCE-ID'}) === $recurrenceId) {
                $targets[] = $vevent;
            }
        }

        if ($targets === []) {
            // Risposta a una singola occorrenza che nell'evento non ha un'eccezione
            // propria: crearla è un'altra operazione e non si fa di nascosto.
            return ['status' => self::OCCURRENCE, 'ics' => null];
        }

        $found    = false;
        $changed  = false;
        $outdated = false;
        $stamp    = $reply->dtstamp();

        foreach ($targets as $vevent) {
            if (!isset($vevent->ATTENDEE)) {
                continue;
            }

            foreach ($vevent->ATTENDEE as $attendee) {
                if (ItipParser::normalizeEmail((string) $attendee->getValue()) !== $wanted) {
                    continue;
                }

                $found = true;

                // Una risposta più vecchia dell'ultima applicata non si applica: quale
                // sia l'ultima lo dice il parametro che l'applicazione precedente ha
                // lasciato sull'ATTENDEE.
                $applied = isset($attendee[self::STAMP_PARAM]) ? (string) $attendee[self::STAMP_PARAM] : '';

                if (self::isOlder($stamp, $applied)) {
                    $outdated = true;

                    continue;
                }

                $current = isset($attendee['PARTSTAT']) ? strtoupper((string) $attendee['PARTSTAT']) : ItipEvent::PARTSTAT_NEEDSACTION;

                if ($current !== $partstat) {
                    $attendee['PARTSTAT'] = $partstat;

                    if ($stamp !== '') {
                        $attendee[self::STAMP_PARAM] = $stamp;
                    }

                    $changed = true;
                }
            }
        }

        if (!$found) {
            return ['status' => self::NO_ATTENDEE, 'ics' => null];
        }

        if (!$changed) {
            return ['status' => $outdated ? self::OUTDATED : self::UNCHANGED, 'ics' => null];
        }

        return ['status' => self::UPDATED, 'ics' => $calendar->serialize()];
    }

    /**
     * `$stamp` è strettamente più vecchio di `$applied`?
     *
     * Se uno dei due manca o non si legge, NO: senza un termine di confronto non si
     * blocca una risposta, perché perderla costerebbe più che applicarla.
     * Stesso DTSTAMP non è «più vecchio»: è la stessa risposta riletta.
     */
    public static function isOlder(string $stamp, string $applied): bool
    {
        if ($stamp === '' || $applied === '') {
            return false;
        }

        $utc  = new \DateTimeZone('UTC');
        $a    = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $stamp, $utc);
        $b    = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $applied, $utc);

        if ($a === false || $b === false) {
            return false;
        }

        return $a < $b;
    }

    /** Indirizzo (normalizzato) dell'ORGANIZER del primo VEVENT che ne ha uno, '' se manca. */
    private static function storedOrganizer(\Sabre\VObject\Component\VCalendar $calendar): string
    {
        foreach ($calendar->VEVENT as $vevent) {
            if (isset($vevent->ORGANIZER)) {
                return ItipParser::normalizeEmail((string) $vevent->ORGANIZER->getValue());
            }
        }

        return '';
    }

    /** SEQUENCE del primo VEVENT senza RECURRENCE-ID, 0 se assente. */
    private static function masterSequence(\Sabre\VObject\Component\VCalendar $calendar): int
    {
        foreach ($calendar->VEVENT as $vevent) {
            if (isset($vevent->{'RECURRENCE-ID'})) {
                continue;
            }

            return isset($vevent->SEQUENCE) ? (int) (string) $vevent->SEQUENCE : 0;
        }

        return 0;
    }

    private CalDavClient $caldav;

    public function __construct(CalDavClient $caldav)
    {
        $this->caldav = $caldav;
    }

    /**
     * Cerca l'evento dell'organizzatore e gli applica la risposta.
     *
     * @param NcCalendar[]  $calendars       calendari dell'utente (propri e condivisi)
     * @param string[]|null $organizerEmails indirizzi dell'utente: l'evento trovato deve essere suo
     *
     * @return array{status:string,calendar:string} `calendar` è il nome di dove sta l'evento
     * @throws \ITS\Nextcloud\NcException
     */
    public function apply(array $calendars, ItipEvent $reply, string $attendeeEmail, string $partstat, ?array $organizerEmails = null): array
    {
        foreach ($calendars as $calendar) {
            if (!$calendar->isWritable()) {
                continue;
            }

            $found = $this->caldav->findByUid($calendar->href(), $reply->uid());

            if ($found === null) {
                continue;
            }

            $result = self::applyToIcs($found['ics'], $reply, $attendeeEmail, $partstat, $organizerEmails);

            if ($result['status'] !== self::UPDATED) {
                return ['status' => $result['status'], 'calendar' => $calendar->label()];
            }

            try {
                $this->caldav->update($found['href'], (string) $result['ics'], $found['etag']);
            } catch (NcConflictException $e) {
                // Etag obsoleto: l'evento è cambiato fra la lettura e la scrittura.
                // Si rilegge e si riprova UNA volta, come in EventWriter.
                $fresh = $this->caldav->findByUid($calendar->href(), $reply->uid());

                if ($fresh === null) {
                    throw $e;
                }

                $again = self::applyToIcs($fresh['ics'], $reply, $attendeeEmail, $partstat, $organizerEmails);

                if ($again['status'] !== self::UPDATED) {
                    return ['status' => $again['status'], 'calendar' => $calendar->label()];
                }

                $this->caldav->update($fresh['href'], (string) $again['ics'], $fresh['etag']);
            }

            return ['status' => self::UPDATED, 'calendar' => $calendar->label()];
        }

        return ['status' => self::NOT_FOUND, 'calendar' => ''];
    }
}
