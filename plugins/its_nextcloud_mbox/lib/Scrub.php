<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Pulizia dei testi di errore prima di mostrarli o scriverli nel log.
 *
 * I messaggi dei server possono ripetere ciò che si è inviato. Una password non deve mai
 * comparire in un messaggio all'utente né in un log: si sostituiscono le credenziali in uso
 * con `***`, si tolgono i caratteri di controllo e si limita la lunghezza.
 */
final class Scrub
{
    private const MAX_LENGTH = 200;

    /**
     * @param string[] $secrets valori da nascondere (le password, e anche i nomi utente se si vuole)
     */
    public static function text(string $text, array $secrets): string
    {
        // I valori più lunghi per primi: se una password ne contiene un'altra più corta, si
        // nasconde tutta e non resta una coda leggibile.
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }

        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        $text = trim($text);

        return mb_strlen($text) > self::MAX_LENGTH ? mb_substr($text, 0, self::MAX_LENGTH) . '…' : $text;
    }
}
