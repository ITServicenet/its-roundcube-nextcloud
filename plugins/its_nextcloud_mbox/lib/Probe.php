<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Prova di connessione a un server: collegamento, TLS, accesso. Non legge né invia posta.
 *
 * Esito: `ok` (bool), `code` (`ok`, `connect`, `tls`, `auth`, `error`) e `detail`, il testo del
 * server già ripulito dalle credenziali. Interfaccia, per provare il resto senza rete.
 */
interface Probe
{
    /**
     * @param array{scheme:string,host:string,port:int} $target
     * @param array<string,mixed>                       $tls    opzioni delle socket (TlsPolicy)
     *
     * @return array{ok:bool,code:string,detail:string}
     */
    public function imap(array $target, string $user, string $pass, array $tls, int $timeout): array;

    /**
     * @param array{scheme:string,host:string,port:int} $target
     * @param array<string,mixed>                       $tls
     *
     * @return array{ok:bool,code:string,detail:string}
     */
    public function smtp(array $target, string $user, string $pass, array $tls, int $timeout): array;

    /**
     * I filtri (ManageSieve): collegamento, TLS e accesso. Non legge né modifica nessuno script.
     *
     * @param array{scheme:string,host:string,port:int} $target
     * @param array<string,mixed>                       $tls
     *
     * @return array{ok:bool,code:string,detail:string}
     */
    public function sieve(array $target, string $user, string $pass, array $tls, int $timeout): array;
}
