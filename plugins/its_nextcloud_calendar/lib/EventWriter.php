<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — scrittura di un invito su CalDAV.
 *
 * Tre regole, tutte verificate su istanza reale:
 *
 *   1. **L'UID non si riscrive mai.** È la chiave con cui organizzatore e
 *      partecipanti riferiscono lo stesso appuntamento: cambiarlo crea un
 *      doppione che l'organizzatore non collega alla propria richiesta.
 *   2. **Si cerca per UID, non per nome file.** Per gli organizzatori interni
 *      Nextcloud crea da sé la copia del partecipante, con un nome generato dal
 *      server: dedurlo è impossibile.
 *   3. **Si parte sempre dall'ICS esistente, quando c'è.** La copia archiviata è
 *      quella autorevole e può contenere modifiche del server (SCHEDULE-STATUS,
 *      override di ricorrenza). Sovrascriverla con l'ICS del messaggio farebbe
 *      perdere quelle informazioni.
 *   4. **Una sola copia per appuntamento, nel calendario scelto.** Per un
 *      organizzatore interno Nextcloud consegna la sua copia (`sabredav-….ics`)
 *      nel calendario PREDEFINITO dell'invitato, subito, prima ancora che apra la
 *      mail. Se l'utente sceglie un altro calendario, cercare l'UID solo lì
 *      troverebbe niente e ne creerebbe una seconda: due eventi identici, uno dei
 *      quali resta in attesa e non segue più le modifiche (provato in locale,
 *      #18). Prima di creare si cerca quindi anche negli altri calendari propri,
 *      e la copia trovata si sposta (placementFor()).
 *
 * Non serve nessun POST all'outbox: un PUT con il PARTSTAT aggiornato propaga la
 * risposta all'organizzatore interno (RFC 6638, `SCHEDULE-STATUS=2.0`).
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Calendar;

use ITS\Nextcloud\CalDavClient;
use ITS\Nextcloud\Calendar as NcCalendar;
use ITS\Nextcloud\NcConflictException;
use ITS\Nextcloud\NcForbiddenException;
use ITS\Nextcloud\Path;
use Sabre\VObject\Component\VCalendar;

final class EventWriter
{
    public const ACTION_CREATED = 'created';
    public const ACTION_UPDATED = 'updated';
    public const ACTION_DELETED = 'deleted';
    public const ACTION_STALE   = 'stale';
    public const ACTION_SKIPPED = 'skipped';

    /** Dove va l'invito rispetto alle copie già presenti: vedi placementFor(). */
    public const PLACE_HERE    = 'here';
    public const PLACE_CREATE  = 'create';
    public const PLACE_MOVE    = 'move';
    public const PLACE_REPLACE = 'replace';
    public const PLACE_ANSWER  = 'answer';

    /** Cosa è stato fatto della copia trovata in un altro calendario. */
    public const ADOPT_MOVED    = 'moved';
    public const ADOPT_REPLACED = 'replaced';
    public const ADOPT_KEPT     = 'kept';

    private CalDavClient $caldav;

    public function __construct(CalDavClient $caldav)
    {
        $this->caldav = $caldav;
    }

    /**
     * Archivia l'invito nel calendario indicato, con il PARTSTAT dell'utente.
     *
     * @param string       $myEmail         identità con cui l'utente partecipa
     * @param string       $partstat        vuoto per archiviare senza rispondere
     * @param bool         $serverSchedules false se la REPLY all'organizzatore la
     *                                      manda il chiamante: il server non deve
     *                                      mandarne una sua (CalDavClient::schedulingHeaders)
     * @param NcCalendar[] $ownCalendars    gli ALTRI calendari propri dell'utente,
     *                                      scrivibili: ci può stare la copia che
     *                                      Nextcloud ha consegnato da sé
     *
     * @return array{action:string,href:string,etag:string,adopted:?array{label:string,how:string}}
     *         `adopted` dice che l'invito era già in un altro calendario e cosa se
     *         n'è fatto; null se non c'era nessuna copia altrove
     *
     * @throws NcForbiddenException se il calendario non è scrivibile
     * @throws \ITS\Nextcloud\NcException
     */
    public function store(
        NcCalendar $calendar,
        ItipEvent $event,
        string $myEmail = '',
        string $partstat = '',
        bool $serverSchedules = true,
        array $ownCalendars = []
    ): array {
        // Controllo prima della richiesta: un 403 di Nextcloud arriverebbe
        // comunque, ma con un messaggio che non spiega all'utente che il
        // problema è il calendario scelto.
        if (!$calendar->isWritable()) {
            throw new NcForbiddenException(sprintf(
                'Il calendario "%s" è in sola lettura.',
                $calendar->displayName()
            ));
        }

        if ($event->uid() === '') {
            throw new NcConflictException('L\'invito non contiene un UID: non è archiviabile.');
        }

        $existing = $this->caldav->findByUid($calendar->href(), $event->uid());

        if ($existing !== null) {
            return $this->withoutAdoption(
                $this->update($calendar, $existing, $event, $myEmail, $partstat, $serverSchedules)
            );
        }

        $delivered = $this->findDelivered($ownCalendars, $calendar, $event->uid());

        $placement = self::placementFor(false, $delivered !== null, $calendar->isShared(), $partstat);

        if ($placement === self::PLACE_MOVE) {
            return $this->moveDelivered($calendar, $delivered, $event, $myEmail, $partstat, $serverSchedules);
        }

        if ($placement === self::PLACE_REPLACE) {
            return $this->replaceDelivered($calendar, $delivered, $event, $myEmail, $partstat, $serverSchedules);
        }

        if ($placement === self::PLACE_ANSWER) {
            // Rifiuto di un invito che Nextcloud ha già messo in un calendario:
            // si aggiorna LÌ, così l'organizzatore riceve la risposta e la copia
            // non resta "in attesa" per sempre. Non si crea nulla nel calendario
            // scelto, che con un rifiuto sarebbe solo un segnaposto.
            $result = $this->update($delivered['calendar'], $delivered, $event, $myEmail, $partstat, $serverSchedules);

            return $this->adopted($result, $delivered, self::ADOPT_KEPT);
        }

        // Rifiutare un invito che non si era mai accettato non deve creare
        // nulla: l'appuntamento non riguarda più l'utente, e riempirgli il
        // calendario di eventi rifiutati è esattamente ciò che l'utente non
        // vuole. L'organizzatore riceve comunque la risposta.
        if (strtoupper($partstat) === ItipEvent::PARTSTAT_DECLINED) {
            return $this->withoutAdoption(['action' => self::ACTION_SKIPPED, 'href' => '', 'etag' => '']);
        }

        return $this->withoutAdoption(
            $this->create($calendar, $event, $myEmail, $partstat, $serverSchedules)
        );
    }

    /**
     * Dove va l'invito, date le copie già presenti. Funzione pura, provata.
     *
     * @param bool   $inChosen           la copia è già nel calendario scelto
     * @param bool   $deliveredElsewhere Nextcloud ha una copia in un altro calendario proprio
     * @param bool   $targetIsShared     il calendario scelto appartiene a un altro utente
     * @param string $partstat           risposta dell'utente, vuota se solo archivia
     *
     * @return string una delle PLACE_*
     *   - HERE:    c'è già nel calendario scelto, si aggiorna lì;
     *   - CREATE:  non c'è da nessuna parte, si crea;
     *   - MOVE:    c'è altrove e la destinazione è un calendario proprio: si sposta;
     *   - REPLACE: c'è altrove e la destinazione è condivisa da un altro utente
     *              (il server non sposta fra utenti diversi): si risponde sulla
     *              copia, si crea nella destinazione e si toglie l'originale;
     *   - ANSWER:  è un rifiuto e c'è altrove: si risponde sulla copia, senza spostarla.
     */
    public static function placementFor(
        bool $inChosen,
        bool $deliveredElsewhere,
        bool $targetIsShared,
        string $partstat
    ): string {
        if ($inChosen) {
            return self::PLACE_HERE;
        }

        if (!$deliveredElsewhere) {
            return self::PLACE_CREATE;
        }

        if (strtoupper($partstat) === ItipEvent::PARTSTAT_DECLINED) {
            return self::PLACE_ANSWER;
        }

        return $targetIsShared ? self::PLACE_REPLACE : self::PLACE_MOVE;
    }

    /**
     * Cerca la copia consegnata da Nextcloud negli altri calendari propri.
     *
     * Una richiesta per calendario, e solo quando nel calendario scelto non c'è
     * niente: il caso comune (accettare nel predefinito, o un invito esterno) non
     * paga nulla in più.
     *
     * @param NcCalendar[] $ownCalendars
     * @return array{href:string,etag:string,ics:string,calendar:NcCalendar}|null
     */
    private function findDelivered(array $ownCalendars, NcCalendar $chosen, string $uid): ?array
    {
        foreach ($ownCalendars as $other) {
            if ($other->href() === $chosen->href() || $other->isShared() || !$other->isWritable()) {
                continue;
            }

            $found = $this->caldav->findByUid($other->href(), $uid);

            if ($found !== null) {
                return $found + ['calendar' => $other];
            }
        }

        return null;
    }

    /**
     * Sposta la copia consegnata nel calendario scelto, poi la aggiorna.
     *
     * Se il server non accetta lo spostamento si aggiorna la copia dov'è: meglio
     * un'unica copia nel calendario "sbagliato", e dirlo, che due copie.
     *
     * @param array{href:string,etag:string,ics:string,calendar:NcCalendar} $delivered
     */
    private function moveDelivered(
        NcCalendar $calendar,
        array $delivered,
        ItipEvent $event,
        string $myEmail,
        string $partstat,
        bool $serverSchedules
    ): array {
        try {
            $this->caldav->move($delivered['href'], $calendar->href());
        } catch (\ITS\Nextcloud\NcException $e) {
            $result = $this->update($delivered['calendar'], $delivered, $event, $myEmail, $partstat, $serverSchedules);

            return $this->adopted($result, $delivered, self::ADOPT_KEPT);
        }

        $moved = $this->caldav->findByUid($calendar->href(), $event->uid());

        if ($moved === null) {
            // Spostato ma non più rileggibile: non si inventa uno stato.
            throw new NcConflictException('La copia spostata non è più leggibile nel calendario scelto.');
        }

        $result = $this->update($calendar, $moved, $event, $myEmail, $partstat, $serverSchedules);

        return $this->adopted($result, $delivered, self::ADOPT_MOVED);
    }

    /**
     * Destinazione condivisa da un altro utente: una sola copia comunque.
     *
     * L'ordine conta. Prima si risponde sulla copia consegnata (un PUT che
     * AGGIORNA fa partire lo scheduling, e l'organizzatore vede la risposta; un
     * PUT che CREA no). Poi si crea la copia nella destinazione, zittendo il
     * server, e solo a creazione riuscita si toglie l'originale, sempre zittendo
     * il server: la DELETE di un partecipante produrrebbe un "rifiutato".
     *
     * @param array{href:string,etag:string,ics:string,calendar:NcCalendar} $delivered
     */
    private function replaceDelivered(
        NcCalendar $calendar,
        array $delivered,
        ItipEvent $event,
        string $myEmail,
        string $partstat,
        bool $serverSchedules
    ): array {
        $base = self::mergeBase($delivered['ics'], $event);

        if ($base === null) {
            return $this->adopted(
                ['action' => self::ACTION_STALE, 'href' => $delivered['href'], 'etag' => $delivered['etag']],
                $delivered,
                self::ADOPT_KEPT
            );
        }

        $etag = $delivered['etag'];

        if ($partstat !== '') {
            $answered = $this->update($delivered['calendar'], $delivered, $event, $myEmail, $partstat, $serverSchedules);

            if ($answered['action'] === self::ACTION_STALE) {
                return $this->adopted($answered, $delivered, self::ADOPT_KEPT);
            }

            $etag = $answered['etag'];
        }

        $ics = self::prepareForStorage($base, $myEmail, $partstat);

        try {
            $newEtag = $this->caldav->create($calendar->href(), self::filenameFor($event->uid()), $ics, false);
        } catch (NcConflictException $e) {
            // Nel frattempo la copia è comparsa nella destinazione: ci si
            // allinea a quella, e si toglie comunque l'originale.
            $there = $this->caldav->findByUid($calendar->href(), $event->uid());

            if ($there === null) {
                throw $e;
            }

            $newEtag = $this->caldav->update($there['href'], $ics, $there['etag'], false);
        }

        try {
            $this->caldav->delete($delivered['href'], $etag, false);
        } catch (\ITS\Nextcloud\NcException $e) {
            return $this->adopted(
                ['action' => self::ACTION_CREATED, 'href' => '', 'etag' => $newEtag],
                $delivered,
                self::ADOPT_KEPT
            );
        }

        return $this->adopted(
            ['action' => self::ACTION_CREATED, 'href' => '', 'etag' => $newEtag],
            $delivered,
            self::ADOPT_REPLACED
        );
    }

    /**
     * @param array{action:string,href:string,etag:string} $result
     * @return array{action:string,href:string,etag:string,adopted:null}
     */
    private function withoutAdoption(array $result): array
    {
        return $result + ['adopted' => null];
    }

    /**
     * @param array{action:string,href:string,etag:string} $result
     * @param array{calendar:NcCalendar}                   $delivered
     * @return array{action:string,href:string,etag:string,adopted:array{label:string,how:string}}
     */
    private function adopted(array $result, array $delivered, string $how): array
    {
        return $result + ['adopted' => ['label' => $delivered['calendar']->label(), 'how' => $how]];
    }

    /**
     * Rimuove l'evento cancellato dall'organizzatore.
     *
     * Si elimina invece di marcare STATUS:CANCELLED: l'utente si aspetta che un
     * appuntamento annullato sparisca dal calendario, e la mail resta come
     * traccia dell'annullamento.
     *
     * `$serverSchedules = false` di proposito: su una DELETE fatta da un
     * partecipante il server manderebbe all'organizzatore una risposta
     * "DECLINED". Qui l'appuntamento l'ha annullato l'organizzatore stesso, e
     * ricevere un rifiuto per una riunione che ha disdetto lui è solo rumore —
     * il partecipante non sta rifiutando niente, sta facendo pulizia.
     *
     * @return array{action:string,href:string,etag:string}
     * @throws \ITS\Nextcloud\NcException
     */
    public function cancel(NcCalendar $calendar, ItipEvent $event, bool $serverSchedules = false): array
    {
        if (!$calendar->isWritable()) {
            throw new NcForbiddenException(sprintf(
                'Il calendario "%s" è in sola lettura.',
                $calendar->displayName()
            ));
        }

        $existing = $this->caldav->findByUid($calendar->href(), $event->uid());

        if ($existing === null) {
            // Niente da cancellare: il risultato voluto c'è già.
            return ['action' => self::ACTION_DELETED, 'href' => '', 'etag' => ''];
        }

        $this->caldav->delete($existing['href'], $existing['etag'], $serverSchedules);

        return ['action' => self::ACTION_DELETED, 'href' => $existing['href'], 'etag' => ''];
    }

    /** @return array{action:string,href:string,etag:string} */
    private function create(
        NcCalendar $calendar,
        ItipEvent $event,
        string $myEmail,
        string $partstat,
        bool $serverSchedules = true
    ): array {
        $ics = self::prepareForStorage($event->rawIcs(), $myEmail, $partstat);

        try {
            $etag = $this->caldav->create(
                $calendar->href(),
                self::filenameFor($event->uid()),
                $ics,
                $serverSchedules
            );

            return ['action' => self::ACTION_CREATED, 'href' => '', 'etag' => $etag];
        } catch (NcConflictException $e) {
            // Il nome era già occupato, oppure la copia è comparsa nel
            // frattempo: per gli organizzatori interni Nextcloud la crea da sé,
            // e fra la ricerca e la scrittura può passare abbastanza tempo.
            $existing = $this->caldav->findByUid($calendar->href(), $event->uid());

            if ($existing === null) {
                throw $e;
            }

            return $this->update($calendar, $existing, $event, $myEmail, $partstat, $serverSchedules);
        }
    }

    /**
     * Aggiorna la copia esistente.
     *
     * @param array{href:string,etag:string,ics:string} $existing
     * @return array{action:string,href:string,etag:string}
     */
    private function update(
        NcCalendar $calendar,
        array $existing,
        ItipEvent $event,
        string $myEmail,
        string $partstat,
        bool $serverSchedules = true
    ): array {
        $base = self::mergeBase($existing['ics'], $event);

        if ($base === null) {
            return ['action' => self::ACTION_STALE, 'href' => $existing['href'], 'etag' => $existing['etag']];
        }

        $ics = self::prepareForStorage($base, $myEmail, $partstat);

        try {
            $etag = $this->caldav->update($existing['href'], $ics, $existing['etag'], $serverSchedules);
        } catch (NcConflictException $e) {
            // Etag obsoleto: qualcuno ha toccato l'evento fra la lettura e la
            // scrittura. Si rilegge e si riprova UNA volta; insistere oltre
            // significherebbe competere con l'altro scrittore all'infinito.
            $fresh = $this->caldav->findByUid($calendar->href(), $event->uid());

            if ($fresh === null) {
                throw $e;
            }

            $base = self::mergeBase($fresh['ics'], $event);

            if ($base === null) {
                return ['action' => self::ACTION_STALE, 'href' => $fresh['href'], 'etag' => $fresh['etag']];
            }

            $etag = $this->caldav->update(
                $fresh['href'],
                self::prepareForStorage($base, $myEmail, $partstat),
                $fresh['etag'],
                $serverSchedules
            );

            $existing = $fresh;
        }

        return ['action' => self::ACTION_UPDATED, 'href' => $existing['href'], 'etag' => $etag];
    }

    /**
     * Sceglie quale ICS usare come base fra quello archiviato e quello ricevuto.
     *
     * Il SEQUENCE dice quale versione dell'appuntamento è più recente (RFC 5545
     * §3.8.7.4). Tre casi:
     *
     *   - invito più recente  -> si adotta l'invito, l'organizzatore ha
     *                            modificato l'appuntamento;
     *   - stessa versione     -> si tiene l'archiviato, così non si perdono le
     *                            informazioni aggiunte dal server;
     *   - invito più vecchio  -> null: è un messaggio superato, riaprirlo non
     *                            deve riportare indietro il calendario.
     *
     * @return string|null null se l'invito è obsoleto
     */
    public static function mergeBase(string $storedIcs, ItipEvent $event): ?string
    {
        $stored = ItipParser::read($storedIcs);

        if ($stored === null) {
            return $event->rawIcs();
        }

        $storedSequence = self::sequenceOf($stored);

        if ($event->sequence() > $storedSequence) {
            return $event->rawIcs();
        }

        if ($event->sequence() < $storedSequence) {
            return null;
        }

        return $storedIcs;
    }

    /** SEQUENCE del primo VEVENT senza RECURRENCE-ID, 0 se assente. */
    private static function sequenceOf(VCalendar $calendar): int
    {
        if (!isset($calendar->VEVENT)) {
            return 0;
        }

        foreach ($calendar->VEVENT as $vevent) {
            if (isset($vevent->{'RECURRENCE-ID'})) {
                continue;
            }

            return isset($vevent->SEQUENCE) ? (int) (string) $vevent->SEQUENCE : 0;
        }

        return 0;
    }

    /**
     * Prepara un ICS per l'archiviazione su CalDAV.
     *
     * Due sole trasformazioni, entrambe necessarie:
     *
     *   - **METHOD va rimosso**: è una proprietà del messaggio di scheduling, non
     *     dell'oggetto di calendario. Un oggetto CalDAV che la contiene viene
     *     rifiutato o interpretato come nuovo messaggio iTip.
     *   - **il PARTSTAT dell'utente va aggiornato**, su tutte le occorrenze:
     *     su un evento ricorrente il master e gli override sono VEVENT distinti,
     *     e aggiornarne uno solo lascia il calendario incoerente.
     *
     * Tutto il resto — VTIMEZONE, X-property, allegati, ricorrenze — resta
     * intatto.
     */
    public static function prepareForStorage(string $ics, string $myEmail, string $partstat): string
    {
        $calendar = ItipParser::read($ics);

        if ($calendar === null) {
            return $ics;
        }

        unset($calendar->METHOD);

        if ($partstat !== '' && $myEmail !== '') {
            self::applyPartstat($calendar, $myEmail, $partstat);
        }

        return $calendar->serialize();
    }

    /**
     * Imposta il PARTSTAT dell'utente su tutti i VEVENT del documento.
     *
     * @return bool true se almeno un partecipante è stato aggiornato
     */
    public static function applyPartstat(VCalendar $calendar, string $myEmail, string $partstat): bool
    {
        $wanted  = ItipParser::normalizeEmail($myEmail);
        $touched = false;

        if ($wanted === '' || !isset($calendar->VEVENT)) {
            return false;
        }

        foreach ($calendar->VEVENT as $vevent) {
            if (!isset($vevent->ATTENDEE)) {
                continue;
            }

            foreach ($vevent->ATTENDEE as $attendee) {
                if (ItipParser::normalizeEmail((string) $attendee->getValue()) !== $wanted) {
                    continue;
                }

                $attendee['PARTSTAT'] = $partstat;

                // RSVP indica una risposta ATTESA: una volta data, lasciarlo a
                // TRUE farebbe risollecitare l'utente dai client.
                unset($attendee['RSVP']);

                $touched = true;
            }
        }

        return $touched;
    }

    /**
     * Nome file per un nuovo oggetto.
     *
     * L'UID arriva dal messaggio, finisce in un URL e può contenere qualunque
     * carattere, separatori di percorso compresi: la ripulitura è quella comune
     * del core (`Path::slugForFilename`), la stessa usata per i contatti.
     */
    public static function filenameFor(string $uid): string
    {
        return Path::slugForFilename($uid) . '.ics';
    }
}
