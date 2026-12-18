<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Cosa si modifica nelle connessioni di Roundcube quando è attiva una casella aggiunta.
 *
 * Funzioni pure, usate dai ganci `storage_connect` e `smtp_connect`: ricevono gli argomenti del
 * gancio e restituiscono quelli corretti.
 *
 * IMAP: il certificato si verifica secondo TlsPolicy (anche se la configurazione globale di
 * Roundcube è più permissiva) e le operazioni hanno un tempo massimo finito, mentre il default di
 * Roundcube è «nessun limite».
 *
 * SMTP: server, utente e password si impostano ESPLICITAMENTE. Non si può contare su `%u` e `%p`:
 * nell'invio `%u` diventa il nome dell'utente nel database (la principale) e `%p` la password di
 * sessione, quindi con la sessione scambiata avrebbero utente e password di caselle diverse
 * (provato con server veri).
 */
final class Overrides
{
    /** Dove va una connessione ai filtri che NON si deve fare: una porta chiusa in locale. */
    public const SIEVE_REFUSED = 'tls://127.0.0.1:1';

    /**
     * Argomenti del gancio `storage_connect`.
     *
     * Si applicano SOLO alla connessione verso il server della casella attiva: il gancio gira per
     * ogni connessione, e una verso un altro server non va toccata.
     *
     * @param array<string,mixed> $args
     * @param array<string,mixed> $account record della casella (con `imap_uri`)
     *
     * @return array<string,mixed>
     */
    public static function imap(array $args, array $account, TlsPolicy $tls, int $timeout): array
    {
        $target = HostPolicy::parse((string) ($account['imap_uri'] ?? ''), HostPolicy::KIND_IMAP);

        if (!$target['ok'] || (string) ($args['host'] ?? '') !== $target['host']) {
            return $args;
        }

        $args['socket_options'] = $tls->socketOptions($target['host']);
        $args['timeout']        = $timeout;

        return $args;
    }

    /**
     * Argomenti del gancio `smtp_connect`.
     *
     * @param array<string,mixed>  $args
     * @param array<string,mixed>  $account record della casella (con `smtp_uri`)
     * @param array<string,string> $secrets credenziali in chiaro (`smtp_user`, `smtp_pass`)
     *
     * @return array<string,mixed>
     */
    public static function smtp(array $args, array $account, array $secrets, TlsPolicy $tls, int $timeout): array
    {
        $target = HostPolicy::parse((string) ($account['smtp_uri'] ?? ''), HostPolicy::KIND_SMTP);

        if (!$target['ok']) {
            return $args;
        }

        $args['smtp_host']         = $target['uri'];
        $args['smtp_user']         = $secrets['smtp_user'];
        $args['smtp_pass']         = $secrets['smtp_pass'];
        $args['smtp_conn_options'] = $tls->socketOptions($target['host']);
        $args['smtp_timeout']      = $timeout;

        // Nessuna autenticazione «per conto di»: quella della principale non vale per questa casella.
        $args['smtp_auth_cid'] = null;
        $args['smtp_auth_pw']  = null;

        return $args;
    }

    /**
     * Il server dei filtri (ManageSieve) di una casella, o null se non si deve contattare.
     *
     * - `sieve_off` acceso: null (i filtri sono disattivati per questa casella);
     * - `sieve_uri` indicato: quello;
     * - altrimenti lo stesso server dell'IMAP, con STARTTLS sulla 4190.
     *
     * Non controlla se l'host è ammesso: lo fa HostPolicy, a ogni connessione.
     *
     * @param array<string,mixed> $account record della casella
     *
     * @return array{ok:true,scheme:string,host:string,port:int,is_ip:bool,uri:string}|null
     */
    public static function sieveTarget(array $account): ?array
    {
        if (!empty($account['sieve_off'])) {
            return null;
        }

        $uri = trim((string) ($account['sieve_uri'] ?? ''));

        if ($uri === '') {
            $imap = HostPolicy::parse((string) ($account['imap_uri'] ?? ''), HostPolicy::KIND_IMAP);

            if (!$imap['ok']) {
                return null;
            }

            $host = $imap['is_ip'] && strpos($imap['host'], ':') !== false ? '[' . $imap['host'] . ']' : $imap['host'];
            $uri  = 'tls://' . $host;
        }

        $target = HostPolicy::parse($uri, HostPolicy::KIND_SIEVE);

        return $target['ok'] ? $target : null;
    }

    /**
     * Argomenti del gancio `managesieve_connect`.
     *
     * Con una casella aggiunta attiva i filtri si collegano al SUO server, con le SUE credenziali
     * e con la politica TLS del plugin: mai al server dei filtri della principale (sarebbe un
     * server sbagliato con una password che non è sua). Se il server non si può contattare
     * (disattivato, non ammesso) la connessione va a una porta chiusa in locale: l'utente vede
     * l'errore di connessione dei filtri e nessuna credenziale esce.
     *
     * @param array<string,mixed>      $args
     * @param array<string,string>     $secrets credenziali in chiaro della casella (`imap_user`, `imap_pass`)
     * @param array<string,mixed>|null $target  server ammesso (da sieveTarget + HostPolicy), null = non contattare
     *
     * @return array<string,mixed>
     */
    public static function sieve(array $args, array $secrets, ?array $target, TlsPolicy $tls): array
    {
        // Comunque vada, l'autenticazione «per conto di» della principale non vale qui.
        $args['auth_cid'] = null;
        $args['auth_pw']  = null;

        if ($target === null) {
            $args['host'] = self::SIEVE_REFUSED;

            return $args;
        }

        $args['host']           = $target['uri'];
        $args['user']           = $secrets['imap_user'];
        $args['password']       = $secrets['imap_pass'];
        $args['socket_options'] = $tls->socketOptions($target['host']);

        return $args;
    }
}
