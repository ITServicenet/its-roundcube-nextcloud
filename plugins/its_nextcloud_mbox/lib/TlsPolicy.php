<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Verifica del certificato TLS dei server delle caselle aggiunte.
 *
 * Per default si VERIFICA sempre: catena del certificato e nome dell'host. La verifica si
 * disattiva solo per gli host che l'amministratore elenca in `unverified_tls_hosts` (per
 * esempio un mail server interno con un certificato autofirmato), e vale per tutti gli
 * utenti: un utente non può disattivarla da sé.
 */
final class TlsPolicy
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /** Il certificato di questo host si verifica? Sì, salvo scelta esplicita dell'amministratore. */
    public function verifies(string $host): bool
    {
        return !in_array(strtolower($host), $this->config->unverifiedTlsHosts(), true);
    }

    /**
     * Opzioni delle socket nella forma che Roundcube e Net_SMTP si aspettano.
     *
     * @return array{ssl:array<string,mixed>}
     */
    public function socketOptions(string $host): array
    {
        if ($this->verifies($host)) {
            return ['ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'peer_name'        => $host,
            ]];
        }

        return ['ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
        ]];
    }
}
