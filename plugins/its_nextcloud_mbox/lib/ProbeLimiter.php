<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Limite di frequenza delle prove di connessione.
 *
 * Una prova fa collegare il server a un host scelto dall'utente: senza un limite sarebbe un
 * modo comodo per esplorare porte e server altrui da un indirizzo del nostro. Si consente un
 * numero fisso di prove in una finestra scorrevole. L'elenco degli istanti sta in sessione:
 * il limite frena un uso insistente, non pretende di fermare chi apre sessioni nuove (per
 * quello valgono l'elenco degli host e il blocco degli indirizzi privati).
 */
final class ProbeLimiter
{
    private int $limit;
    private int $window;

    /** @var callable():int */
    private $now;

    public function __construct(int $limit, int $window, ?callable $now = null)
    {
        $this->limit  = $limit;
        $this->window = $window;
        $this->now    = $now ?? 'time';
    }

    /**
     * Registra una prova se il limite lo consente.
     *
     * @param int[] $log istanti delle prove recenti, aggiornato
     *
     * @return bool true: la prova è consentita (e registrata); false: limite raggiunto
     */
    public function allow(array &$log): bool
    {
        $now = ($this->now)();

        $log = array_values(array_filter(
            $log,
            fn ($at): bool => is_int($at) && $at > $now - $this->window
        ));

        if (count($log) >= $this->limit) {
            return false;
        }

        $log[] = $now;

        return true;
    }

    /** Secondi da attendere prima di poter riprovare (0 se si può già). */
    public function retryAfter(array $log): int
    {
        if (count($log) < $this->limit) {
            return 0;
        }

        sort($log);
        $oldestRelevant = $log[count($log) - $this->limit];

        return max(0, $oldestRelevant + $this->window - ($this->now)());
    }
}
