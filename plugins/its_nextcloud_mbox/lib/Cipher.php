<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Cifratura delle password delle caselle aggiunte.
 *
 * Interfaccia, perché i test non hanno Roundcube; in esercizio c'è RcmailCipher, che usa la
 * chiave `des_key` dell'istanza.
 */
interface Cipher
{
    public function encrypt(string $plain): string;

    /** @return string|null null se non si riesce a decifrare (tipicamente la chiave è stata ruotata) */
    public function decrypt(string $encrypted): ?string;
}
