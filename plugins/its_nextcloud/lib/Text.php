<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — normalizzazione di testo proveniente dall'esterno.
 *
 * Sta nel core perché serve identica ai plugin calendario e contatti, che
 * ricevono entrambi testo da messaggi e vCard di terzi. Era duplicata in
 * ItipParser e ContactCard: due copie della stessa regola di sicurezza sono due
 * posti dove correggerla.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Text
{
    /**
     * Riduce un valore a una riga sola, senza caratteri di controllo.
     *
     * Si applica ai campi che finiscono in contesti a riga singola: l'oggetto di
     * una mail (dove un `\n` inietta un header), il nome di un destinatario, una
     * voce di elenco.
     *
     * Attenzione al perché non è un vezzo estetico: in iCalendar e vCard il
     * ritorno a capo dentro un valore si scrive `\n` **escapato**, e sabre/vobject
     * lo restituisce come vero ritorno a capo. Non serve quindi un file
     * malformato per ottenerlo: basta un invito o un contatto conformi.
     *
     * I caratteri di controllo diventano spazi invece di sparire: due parole
     * separate da un a-capo non devono fondersi in una.
     */
    public static function singleLine(string $value): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s{2,}/u', ' ', $clean) ?? $clean);
    }
}
