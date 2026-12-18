<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Da quale indirizzo si può inviare, a seconda della casella in uso.
 *
 * Le identità sono tutte dell'utente principale (Roundcube le tiene per l'utente nel database):
 * con una casella aggiunta in uso l'elenco dei mittenti mostra comunque anche quelle della
 * principale. Il server SMTP della casella aggiunta può accettare un mittente non suo (nelle prove
 * è successo), e un server vero lo rifiuterebbe o, peggio, lo accetterebbe: quindi il
 * controllo si fa qui, prima dell'invio.
 *
 * Regole:
 *   - nessuna casella aggiunta: nessuna restrizione, il comportamento di Roundcube non cambia;
 *   - casella aggiunta in uso: il mittente è l'indirizzo di quella casella e nessun altro;
 *   - principale in uso: va bene qualunque mittente TRANNE gli indirizzi delle caselle aggiunte
 *     (che si usano passando a quella casella, con il suo SMTP).
 *
 * Pura e senza Roundcube: gli indirizzi si passano già estratti.
 */
final class SenderPolicy
{
    /** Il mittente non è l'indirizzo della casella in uso. */
    public const NOT_ACTIVE = 'sender_not_active';

    /** Il mittente è l'indirizzo di una casella aggiunta, ma è in uso la principale. */
    public const OF_OTHER = 'sender_of_other';

    /** L'indirizzo in forma confrontabile: senza nome, in minuscolo. */
    public static function normalize(string $address): string
    {
        $address = trim($address);

        if (preg_match('/<([^<>]+)>\s*$/', $address, $m) === 1) {
            $address = $m[1];
        }

        return strtolower(trim($address, " \t\"'"));
    }

    /**
     * @param string|null $activeEmail   indirizzo della casella aggiunta in uso, null se è la principale
     * @param string[]    $extraEmails   indirizzi di TUTTE le caselle aggiunte
     * @param string      $envelopeFrom  mittente della busta (quello che l'SMTP vede)
     * @param string|null $headerFrom    indirizzo nell'intestazione From, se si è riusciti a leggerlo
     *
     * @return string|null null se si può inviare, altrimenti il codice del motivo
     */
    public static function check(?string $activeEmail, array $extraEmails, string $envelopeFrom, ?string $headerFrom): ?string
    {
        $extra = array_map([self::class, 'normalize'], $extraEmails);

        if ($extra === []) {
            return null;
        }

        // Una busta senza mittente (per esempio una ricevuta di lettura) non ha nulla da controllare.
        $seen = [];

        foreach ([$envelopeFrom, (string) $headerFrom] as $address) {
            if (trim($address) !== '') {
                $seen[] = self::normalize($address);
            }
        }

        if ($seen === []) {
            return null;
        }

        if ($activeEmail !== null) {
            $active = self::normalize($activeEmail);

            foreach ($seen as $address) {
                if ($address !== $active) {
                    return self::NOT_ACTIVE;
                }
            }

            return null;
        }

        foreach ($seen as $address) {
            if (in_array($address, $extra, true)) {
                return self::OF_OTHER;
            }
        }

        return null;
    }

    /**
     * Quale identità proporre quando si compone (gancio `identity_select`).
     *
     * Con una casella aggiunta in uso si propone la sua identità, anche se Roundcube ne aveva scelta
     * un'altra (per esempio perché il messaggio a cui si risponde era indirizzato alla principale).
     * Con la principale in uso, un'identità di una casella aggiunta non si propone: si torna a quella
     * predefinita.
     *
     * @param array<int,array<string,mixed>> $identities elenco di Roundcube (ognuna con `email`)
     * @param int|null                       $selected   indice scelto da Roundcube
     * @param string|null                    $activeEmail
     * @param string[]                       $extraEmails
     *
     * @return int|null indice da usare, null = la predefinita
     */
    public static function selectIdentity(array $identities, ?int $selected, ?string $activeEmail, array $extraEmails): ?int
    {
        $extra = array_map([self::class, 'normalize'], $extraEmails);

        if ($extra === []) {
            return $selected;
        }

        if ($activeEmail !== null) {
            $active = self::normalize($activeEmail);

            foreach ($identities as $index => $identity) {
                if (self::normalize((string) ($identity['email'] ?? '')) === $active) {
                    return (int) $index;
                }
            }

            return $selected;
        }

        if ($selected !== null && isset($identities[$selected])
            && in_array(self::normalize((string) ($identities[$selected]['email'] ?? '')), $extra, true)
        ) {
            return null;
        }

        return $selected;
    }
}
