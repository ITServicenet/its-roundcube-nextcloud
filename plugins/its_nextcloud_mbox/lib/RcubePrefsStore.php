<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Elenco delle caselle nelle preferenze dell'utente Roundcube (chiave `its_mbox_accounts`).
 *
 * L'utente Roundcube è la coppia (nome utente, server): un altro login ha il SUO elenco.
 */
final class RcubePrefsStore implements PrefsStore
{
    public const PREF = 'its_mbox_accounts';

    private \rcmail $rc;

    public function __construct(\rcmail $rc)
    {
        $this->rc = $rc;
    }

    public function load(): array
    {
        $stored = $this->rc->config->get(self::PREF, []);

        return is_array($stored) ? $stored : [];
    }

    public function save(array $accounts): void
    {
        $prefs = $this->rc->user->get_prefs();

        // Un elenco vuoto toglie la chiave: false è il valore con cui Roundcube cancella una preferenza.
        $prefs[self::PREF] = $accounts === [] ? false : $accounts;

        $this->rc->user->save_prefs($prefs);

        // save_prefs non aggiorna la configurazione in uso nella richiesta corrente: senza,
        // una lettura successiva vedrebbe l'elenco vecchio.
        $this->rc->config->set_user_prefs($prefs);
    }
}
