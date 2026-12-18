<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Lettura delle risposte di ManageSieve (RFC 5804), per la prova di connessione ai filtri.
 *
 * Una risposta è un elenco di righe — le capacità del server, come `"STARTTLS"` o
 * `"SASL" "PLAIN LOGIN"` — che finisce con una riga `OK`, `NO` o `BYE` seguita, se c'è, da un
 * testo. Pura e senza rete.
 */
final class SieveReply
{
    /** La riga che chiude una risposta. */
    public static function isFinal(string $line): bool
    {
        return preg_match('/^(OK|NO|BYE)(\s|$)/i', $line) === 1;
    }

    /**
     * @return array{status:string,message:string} `status` è OK, NO, BYE oppure vuoto se la
     *         risposta non è completa; `message` è il testo dopo lo stato, senza virgolette
     */
    public static function status(string $text): array
    {
        $lines = preg_split('/\r\n|\n|\r/', rtrim($text)) ?: [];
        $last  = (string) end($lines);

        if (!self::isFinal($last)) {
            return ['status' => '', 'message' => ''];
        }

        $parts   = preg_split('/\s+/', trim($last), 2) ?: [];
        $message = trim((string) ($parts[1] ?? ''));

        if (preg_match('/^"(.*)"$/s', $message, $m)) {
            $message = $m[1];
        }

        return ['status' => strtoupper((string) $parts[0]), 'message' => $message];
    }

    /** Il server offre STARTTLS? */
    public static function offersStartTls(string $text): bool
    {
        return preg_match('/^"STARTTLS"\s*$/mi', $text) === 1;
    }

    /** Il server offre questo meccanismo di autenticazione (riga `"SASL" "PLAIN LOGIN ..."`)? */
    public static function offersSasl(string $text, string $mechanism): bool
    {
        if (preg_match('/^"SASL"\s+"([^"]*)"/mi', $text, $m) !== 1) {
            return false;
        }

        return in_array(strtoupper($mechanism), preg_split('/\s+/', strtoupper(trim($m[1]))) ?: [], true);
    }

    /** Il comando AUTHENTICATE PLAIN con utente e password (RFC 4616: \0utente\0password in base64). */
    public static function authenticatePlain(string $user, string $pass): string
    {
        return 'AUTHENTICATE "PLAIN" "' . base64_encode("\0" . $user . "\0" . $pass) . '"';
    }
}
