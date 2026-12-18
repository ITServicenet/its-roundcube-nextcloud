<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — un invito iTip già interpretato.
 *
 * Value object immutabile: rappresenta il VEVENT principale di un messaggio
 * iTip (RFC 5546) più il contesto che serve a decidere cosa mostrare e cosa
 * scrivere. Costruirlo è compito di ItipParser.
 *
 * Un vincolo governa tutta la classe: **l'ICS originale non si riscrive**.
 * `rawIcs()` restituisce il testo ricevuto tale e quale, perché è quello che
 * verrà archiviato su CalDAV dopo la sola rimozione di METHOD e l'aggiornamento
 * del PARTSTAT. Ricostruire l'evento dai campi interpretati farebbe perdere
 * VTIMEZONE, X-property e ricorrenze, ed è l'errore che rende gli inviti
 * inutilizzabili sui client altrui.
 *
 * Contiene solo i campi che qualcuno legge: il pannello (titolo, date, luogo,
 * persone), l'archiviazione (UID, SEQUENCE, ICS) e la risposta (RECURRENCE-ID,
 * organizzatore, partecipante). Un campo in più è un campo da tenere allineato
 * al parser senza che nessuno se ne accorga se si rompe.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Calendar;

final class ItipEvent
{
    public const METHOD_REQUEST = 'REQUEST';
    public const METHOD_REPLY   = 'REPLY';
    public const METHOD_CANCEL  = 'CANCEL';
    public const METHOD_PUBLISH = 'PUBLISH';

    public const PARTSTAT_ACCEPTED    = 'ACCEPTED';
    public const PARTSTAT_DECLINED    = 'DECLINED';
    public const PARTSTAT_TENTATIVE   = 'TENTATIVE';
    public const PARTSTAT_NEEDSACTION = 'NEEDS-ACTION';

    private string $method;
    private string $uid;
    private int $sequence;
    private string $recurrenceId;

    /** DTSTAMP del messaggio, come scritto nell'ICS (UTC, `20261027T123000Z`), o ''. */
    private string $dtstamp;

    private string $summary;
    private string $location;
    private ?\DateTimeInterface $start;
    private ?\DateTimeInterface $end;
    private bool $allDay;

    /** @var array{email:string,name:string} */
    private array $organizer;

    /** @var array<int,array{email:string,name:string,partstat:string,role:string,rsvp:bool,cutype:string}> */
    private array $attendees;

    private string $rawIcs;

    /** Indice in $attendees dell'utente corrente, -1 se non è fra i partecipanti. */
    private int $myIndex;

    public function __construct(array $data)
    {
        $this->method       = strtoupper((string) ($data['method'] ?? ''));
        $this->uid          = (string) ($data['uid'] ?? '');
        $this->sequence     = (int) ($data['sequence'] ?? 0);
        $this->recurrenceId = (string) ($data['recurrence_id'] ?? '');
        $this->dtstamp      = (string) ($data['dtstamp'] ?? '');
        $this->summary      =(string) ($data['summary'] ?? '');
        $this->location     = (string) ($data['location'] ?? '');
        $this->start        = $data['start'] ?? null;
        $this->end          = $data['end'] ?? null;
        $this->allDay       = (bool) ($data['all_day'] ?? false);
        $this->organizer    = $data['organizer'] ?? ['email' => '', 'name' => ''];
        $this->attendees    = $data['attendees'] ?? [];
        $this->rawIcs       = (string) ($data['raw_ics'] ?? '');
        $this->myIndex      = (int) ($data['my_index'] ?? -1);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function uid(): string
    {
        return $this->uid;
    }

    public function sequence(): int
    {
        return $this->sequence;
    }

    public function recurrenceId(): string
    {
        return $this->recurrenceId;
    }

    /**
     * Quando il mittente ha prodotto il messaggio.
     *
     * Per una risposta ricevuta serve a non applicare una risposta più vecchia di
     * una già applicata (RFC 5546 §2.1.5).
     */
    public function dtstamp(): string
    {
        return $this->dtstamp;
    }

    public function summary(): string
    {
        return $this->summary;
    }

    public function location(): string
    {
        return $this->location;
    }

    public function start(): ?\DateTimeInterface
    {
        return $this->start;
    }

    public function end(): ?\DateTimeInterface
    {
        return $this->end;
    }

    public function isAllDay(): bool
    {
        return $this->allDay;
    }

    /** @return array{email:string,name:string} */
    public function organizer(): array
    {
        return $this->organizer;
    }

    /** @return array<int,array{email:string,name:string,partstat:string,role:string,rsvp:bool,cutype:string}> */
    public function attendees(): array
    {
        return $this->attendees;
    }

    public function rawIcs(): string
    {
        return $this->rawIcs;
    }

    public function isRequest(): bool
    {
        return $this->method === self::METHOD_REQUEST;
    }

    public function isReply(): bool
    {
        return $this->method === self::METHOD_REPLY;
    }

    public function isCancel(): bool
    {
        return $this->method === self::METHOD_CANCEL;
    }

    /**
     * L'utente corrente è fra i partecipanti?
     *
     * Se non lo è, l'invito riguarda altri: si può archiviare l'evento ma non
     * rispondere, perché una risposta a nome di qualcun altro non ha senso e
     * l'organizzatore la scarterebbe.
     */
    public function isAddressedToMe(): bool
    {
        return $this->myIndex >= 0;
    }

    /** @return array{email:string,name:string,partstat:string,role:string,rsvp:bool,cutype:string}|null */
    public function me(): ?array
    {
        return $this->attendees[$this->myIndex] ?? null;
    }

    /**
     * L'organizzatore è l'utente stesso?
     *
     * Serve a non proporre l'RSVP sulla copia che l'organizzatore riceve dei
     * propri inviti: risponderebbe a se stesso.
     *
     * @param string[] $myEmails indirizzi dell'utente, già normalizzati
     */
    public function isOrganizedByMe(array $myEmails): bool
    {
        if ($this->organizer['email'] === '') {
            return false;
        }

        return in_array($this->organizer['email'], $myEmails, true);
    }

    /**
     * Etichetta dell'organizzatore per la UI.
     *
     * Nome e indirizzo insieme quando entrambi ci sono: il solo nome non
     * permetterebbe di riconoscere un mittente sospetto.
     */
    public function organizerLabel(): string
    {
        return self::personLabel($this->organizer);
    }

    /** @param array{email:string,name:string} $person */
    public static function personLabel(array $person): string
    {
        $email = $person['email'] ?? '';
        $name  = $person['name'] ?? '';

        if ($name === '') {
            return $email;
        }

        if ($email === '' || strcasecmp($name, $email) === 0) {
            return $name;
        }

        return sprintf('%s <%s>', $name, $email);
    }
}
