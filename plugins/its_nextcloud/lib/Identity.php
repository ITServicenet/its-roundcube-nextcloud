<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — identità con cui si parla a Nextcloud.
 *
 * Coppia username + segreto. Oggetto di trasporto, deliberatamente povero: non
 * sa come è stato ottenuto il segreto né come conservarlo.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Identity
{
    private string $username;
    private string $secret;

    public function __construct(string $username, string $secret)
    {
        if ($username === '' || $secret === '') {
            throw new NcAuthException('Identità Nextcloud incompleta.');
        }

        $this->username = $username;
        $this->secret   = $secret;
    }

    public function username(): string
    {
        return $this->username;
    }

    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * Rappresentazione per il debug, senza il segreto.
     *
     * __toString e non var_dump: un `echo $identity` accidentale in un log non
     * deve poter stampare la credenziale. Per lo stesso motivo la classe non
     * espone __debugInfo con il segreto.
     */
    public function __toString(): string
    {
        return $this->username;
    }

    /** Nasconde il segreto anche a var_dump()/print_r() sull'oggetto. */
    public function __debugInfo(): array
    {
        return [
            'username' => $this->username,
            'secret'   => '<redatto>',
        ];
    }
}
