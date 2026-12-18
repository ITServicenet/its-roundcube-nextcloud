<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — quali messaggi guardare quando arriva posta nuova.
 *
 * Una risposta ricevuta (`METHOD:REPLY`) si applica già quando il messaggio viene
 * aperto (ReplyApplier, §6.5). Qui sta la parte senza rete e senza Roundcube della
 * scansione che la applica all'arrivo della posta, mentre Roundcube è aperto:
 * sceglie gli UID da leggere. Le chiamate IMAP stanno nel plugin.
 *
 * Due casi, perché la sessione non sa nulla della posta arrivata prima:
 *
 *   - **recupero**, il primo passaggio dopo il login: i messaggi non letti degli ultimi
 *     giorni, perché una risposta arrivata a Roundcube chiuso aspetta lì;
 *   - **incrementale**, poi: gli UID oltre l'ultimo già visto.
 *
 * In entrambi i casi il numero è limitato: una casella con centinaia di non letti non
 * deve trasformare un refresh in una lettura dell'intera casella.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Calendar;

final class ReplyScanner
{
    /**
     * Gli UID da leggere, dal più vecchio al più nuovo.
     *
     * `UID n:*` risponde SEMPRE con almeno l'ultimo messaggio, anche se il suo UID è
     * minore di `n` (RFC 3501 §6.4.8): senza il filtro si rileggerebbe a ogni
     * refresh l'ultimo messaggio della casella.
     *
     * Se sono più del massimo si tengono i più recenti: sono quelli che l'utente si
     * aspetta di vedere aggiornati.
     *
     * @param array<int|string> $found UID restituiti dal server
     * @return int[]
     */
    public static function pickUids(array $found, int $last, int $max): array
    {
        $uids = [];

        foreach ($found as $uid) {
            $uid = (int) $uid;

            if ($uid > $last) {
                $uids[$uid] = $uid;
            }
        }

        $uids = array_values($uids);
        sort($uids);

        if ($max > 0 && count($uids) > $max) {
            $uids = array_slice($uids, -$max);
        }

        return $uids;
    }

    /**
     * Criterio IMAP del recupero: non letti degli ultimi `$days` giorni.
     *
     * `SINCE` ragiona sulla data di consegna, senza ora e senza fuso (RFC 3501
     * §6.4.4), e vuole il mese in inglese: `date('M')` lo dà sempre in inglese, a
     * prescindere dalla lingua dell'utente.
     */
    public static function sinceCriteria(int $days, \DateTimeInterface $now): string
    {
        $days = max(1, $days);
        $from = \DateTimeImmutable::createFromInterface($now)->modify('-' . $days . ' days');

        return 'UNSEEN SINCE ' . $from->format('j-M-Y');
    }

    /**
     * È passato abbastanza tempo dall'ultima scansione?
     *
     * Serve alle richieste che non hanno nulla a che fare con la posta nuova (il
     * caricamento della lista messaggi): ognuna darebbe una scansione, e cambiare
     * pagina o ordinamento dieci volte in un minuto non deve fare dieci letture
     * della casella. Un orologio che torna indietro vale «sì»: meglio una lettura in
     * più di una scansione che non scatta mai.
     */
    public static function due(int $last, int $now, int $everySeconds): bool
    {
        return $last <= 0 || $now < $last || ($now - $last) >= max(1, $everySeconds);
    }

    /**
     * Il criterio per gli UID nuovi: tutto ciò che sta dopo l'ultimo già visto.
     */
    public static function afterCriteria(int $last): string
    {
        return 'UID ' . ($last + 1) . ':*';
    }

    /**
     * Lo stato della sessione è ancora valido per questa casella?
     *
     * Se UIDVALIDITY è cambiata (casella ricreata, migrata) gli UID di prima non
     * significano più nulla: si rifà il recupero invece di fidarsi dell'ultimo UID.
     *
     * @param mixed $state contenuto della sessione
     */
    public static function stateIsValid($state, int $validity): bool
    {
        return is_array($state)
            && isset($state['validity'], $state['last'])
            && (int) $state['validity'] === $validity
            && $validity > 0
            && (int) $state['last'] >= 0;
    }
}
