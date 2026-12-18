<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Cifratura di Roundcube (`rcmail::encrypt()` / `decrypt()`), con la chiave `des_key`.
 *
 * Ruotare la chiave rende illeggibili le password salvate: `decrypt()` lo segnala con null e
 * chi chiama deve chiedere all'utente di reinserirle, non riprovare in silenzio.
 */
final class RcmailCipher implements Cipher
{
    private \rcmail $rc;

    public function __construct(\rcmail $rc)
    {
        $this->rc = $rc;
    }

    public function encrypt(string $plain): string
    {
        $encrypted = $this->rc->encrypt($plain);

        return is_string($encrypted) ? $encrypted : '';
    }

    public function decrypt(string $encrypted): ?string
    {
        if ($encrypted === '') {
            return null;
        }

        $plain = $this->rc->decrypt($encrypted);

        return is_string($plain) && $plain !== '' ? $plain : null;
    }
}
