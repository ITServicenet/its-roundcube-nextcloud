<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Dove si conserva l'elenco delle caselle aggiunte.
 *
 * Interfaccia, per provare l'archivio senza Roundcube. In esercizio: le preferenze dell'utente
 * (RcubePrefsStore), quindi per utente Roundcube e senza tabelle né migrazioni.
 */
interface PrefsStore
{
    /** @return array<string,array<string,mixed>> record grezzi, per identificativo */
    public function load(): array;

    /** @param array<string,array<string,mixed>> $accounts */
    public function save(array $accounts): void;
}
