<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — costruzione del METHOD:REPLY (RFC 5546 §3.2.3).
 *
 * Logica pura: produce l'ICS della risposta, senza spedirla. Il messaggio di
 * posta che lo trasporta lo compone ReplyMessage, l'invio è del plugin. La
 * costruzione sta qui perché è la parte che l'organizzatore deve poter
 * interpretare e va verificata senza SMTP.
 *
 * Serve per gli organizzatori ESTERNI all'istanza Nextcloud: per quelli interni
 * la risposta la consegna lo scheduling di Nextcloud. Il perché, e il limite sui
 * cambi di risposta, sono documentati in
 * `its_nextcloud_calendar::shouldReplyBySmtp()`, dove sta la decisione.
 *
 * ## Cosa contiene la risposta
 *
 * Solo il partecipante che risponde. La RFC è esplicita: una REPLY con l'elenco
 * completo dei partecipanti verrebbe interpretata dall'organizzatore come un
 * tentativo di modificarlo.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Calendar;

use Sabre\VObject\Component\VCalendar;

final class ReplyBuilder
{
    /** PRODID della risposta: identifica l'origine nei log dell'organizzatore. */
    public const PRODID = '-//ITS//its_nextcloud_calendar//IT';

    /**
     * Costruisce l'ICS della risposta.
     *
     * @param string $myEmail identità con cui l'utente partecipa
     * @param string $myName  nome da mettere in CN, opzionale
     *
     * @return string ICS con METHOD:REPLY
     */
    public static function build(ItipEvent $event, string $myEmail, string $partstat, string $myName = ''): string
    {
        $source = ItipParser::read($event->rawIcs());

        $reply = new VCalendar();
        $reply->VERSION = '2.0';
        $reply->PRODID  = self::PRODID;
        $reply->METHOD  = ItipEvent::METHOD_REPLY;

        // Il fuso dell'invito va riportato: senza il VTIMEZONE a cui i TZID
        // fanno riferimento, un client rigoroso non sa collocare le date.
        if ($source !== null && isset($source->VTIMEZONE)) {
            foreach ($source->VTIMEZONE as $vtimezone) {
                $reply->add(clone $vtimezone);
            }
        }

        $vevent = $reply->add('VEVENT', [
            'UID'      => $event->uid(),
            'DTSTAMP'  => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            'SEQUENCE' => $event->sequence(),
        ]);

        // RECURRENCE-ID identifica l'occorrenza a cui si risponde: senza,
        // l'organizzatore applicherebbe la risposta a tutta la serie.
        if ($event->recurrenceId() !== '') {
            $vevent->add('RECURRENCE-ID', $event->recurrenceId());
        }

        // SUMMARY non è richiesto ma rende leggibile la notifica che
        // l'organizzatore riceve.
        if ($event->summary() !== '') {
            $vevent->add('SUMMARY', $event->summary());
        }

        self::copyDates($source, $vevent);

        $organizer = $event->organizer();

        if ($organizer['email'] !== '') {
            $parameters = $organizer['name'] !== '' ? ['CN' => $organizer['name']] : [];
            $vevent->add('ORGANIZER', 'mailto:' . $organizer['email'], $parameters);
        }

        $attendeeParams = ['PARTSTAT' => strtoupper($partstat)];

        if ($myName !== '') {
            $attendeeParams['CN'] = $myName;
        }

        $vevent->add('ATTENDEE', 'mailto:' . ItipParser::normalizeEmail($myEmail), $attendeeParams);

        // REQUEST-STATUS dichiara che la richiesta è stata elaborata: alcuni
        // organizzatori lo usano per distinguere una risposta da un errore di
        // consegna (RFC 5546 §3.6).
        //
        // Il valore va passato come ARRAY: è strutturato (`statcode;statdesc`) e
        // il `;` è un separatore, non testo. Passando la stringa "2.0;Success"
        // vobject lo escaperebbe in `2.0\;Success`, che l'organizzatore
        // leggerebbe come un unico codice privo di significato.
        $vevent->add('REQUEST-STATUS', ['2.0', 'Success']);

        return $reply->serialize();
    }

    /**
     * Riporta DTSTART/DTEND dall'invito, con i parametri originali.
     *
     * La RFC non li richiede nella REPLY, ma diversi organizzatori li usano per
     * riconoscere l'occorrenza; copiare la proprietà invece di riformattare la
     * data preserva TZID e VALUE=DATE, che sono la parte che si sbaglia.
     */
    private static function copyDates(?VCalendar $source, $target): void
    {
        if ($source === null || !isset($source->VEVENT)) {
            return;
        }

        $vevent = null;

        foreach ($source->VEVENT as $candidate) {
            if ($vevent === null) {
                $vevent = $candidate;
            }

            if (!isset($candidate->{'RECURRENCE-ID'})) {
                $vevent = $candidate;
                break;
            }
        }

        if ($vevent === null) {
            return;
        }

        foreach (['DTSTART', 'DTEND', 'DURATION'] as $property) {
            if (isset($vevent->{$property})) {
                $target->add(clone $vevent->{$property});
            }
        }
    }

    /**
     * Oggetto della mail di risposta.
     *
     * Il prefisso dice subito l'esito, perché molti organizzatori lo leggono
     * senza aprire il messaggio.
     */
    public static function subjectFor(string $partstat, string $summary, array $labels): string
    {
        $key = [
            ItipEvent::PARTSTAT_ACCEPTED  => 'accepted',
            ItipEvent::PARTSTAT_DECLINED  => 'declined',
            ItipEvent::PARTSTAT_TENTATIVE => 'tentative',
        ][strtoupper($partstat)] ?? 'accepted';

        $prefix = (string) ($labels[$key] ?? $key);

        return $summary !== '' ? sprintf('%s: %s', $prefix, $summary) : $prefix;
    }
}
