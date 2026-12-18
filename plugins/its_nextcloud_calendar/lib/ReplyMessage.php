<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — messaggio di posta che trasporta la REPLY (RFC 6047).
 *
 * Separato da ReplyBuilder: quello produce l'ICS, questo lo impacchetta in una
 * mail che il server dell'organizzatore riconosca come risposta. Sta in una
 * classe a sé, senza dipendenze dalla sessione di Roundcube, perché è la parte
 * che deve funzionare con Google, Microsoft 365 e Nextcloud e va verificata
 * senza SMTP: la prima versione chiamava un metodo inesistente di Mail_mime e la
 * risposta non partiva mai, senza che nessun test potesse accorgersene.
 *
 * ## Struttura
 *
 *     multipart/alternative
 *       text/plain                              testo per chi legge
 *       text/calendar; method=REPLY             la risposta vera e propria
 *
 * È la forma che usa Outlook. La parte di calendario sta come ALTERNATIVA del
 * testo, non come allegato: è così che Exchange e Gmail la trattano come
 * risposta a un invito invece che come file da scaricare.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Calendar;

use ITS\Nextcloud\Text;

final class ReplyMessage
{
    /**
     * Compone il messaggio.
     *
     * @param array{
     *     from:string,
     *     from_name?:string,
     *     to:string,
     *     subject:string,
     *     text:string,
     *     ics:string,
     *     message_id?:string,
     *     date?:string
     * } $parts
     *
     * @throws \InvalidArgumentException se mittente o destinatario non sono validi
     */
    public static function compose(array $parts): \Mail_mime
    {
        // Difesa in profondità sui valori che finiscono negli header: arrivano
        // in parte dall'invito, cioè da chiunque. Mail_mime NON protegge da sé —
        // verificato: un Subject con CRLF grezzo esce dai suoi headers() intatto
        // e diventa un header aggiuntivo nel messaggio consegnato.
        $from = ItipParser::normalizeEmail($parts['from']);
        $to   = ItipParser::normalizeEmail($parts['to']);

        if ($from === '' || $to === '') {
            throw new \InvalidArgumentException('Mittente o destinatario della REPLY non validi.');
        }

        $name    = Text::singleLine((string) ($parts['from_name'] ?? ''));
        $subject = Text::singleLine($parts['subject']);

        // UTF-8 dichiarato ovunque: il default di Mail_mime è ISO-8859-1, e un
        // nome come "Niccolò" arriverebbe all'organizzatore illeggibile.
        $mail = new \Mail_mime([
            'eol'           => "\r\n",
            'head_charset'  => 'UTF-8',
            'head_encoding' => 'quoted-printable',
            'text_charset'  => 'UTF-8',
            'text_encoding' => 'quoted-printable',
        ]);

        $mail->setFrom(self::address($from, $name));
        $mail->addTo($to);
        $mail->setSubject($subject);
        $mail->setTXTBody($parts['text']);

        // Il method va in MAIUSCOLO: è il valore di METHOD nell'ICS, e alcuni
        // server confrontano i due senza normalizzare.
        $mail->setCalendarBody($parts['ics'], false, false, ItipEvent::METHOD_REPLY, 'UTF-8', 'quoted-printable');

        $headers = [];

        if (($parts['date'] ?? '') !== '') {
            $headers['Date'] = Text::singleLine($parts['date']);
        }

        // Senza Message-ID diversi server di posta penalizzano il messaggio, e
        // una risposta finita nello spam è una risposta che non aggiorna nulla.
        if (($parts['message_id'] ?? '') !== '') {
            $headers['Message-ID'] = Text::singleLine($parts['message_id']);
        }

        $mail->headers($headers);

        return $mail;
    }

    /**
     * Mittente in forma `"Nome" <indirizzo>`.
     *
     * Il nome va fra virgolette: una virgola nel CN ("Rossi, Mario") senza
     * virgolette farebbe leggere l'header come due indirizzi.
     */
    private static function address(string $email, string $name): string
    {
        if ($name === '') {
            return $email;
        }

        return '"' . addcslashes($name, '"\\') . '" <' . $email . '>';
    }
}
