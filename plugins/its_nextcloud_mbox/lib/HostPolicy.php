<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Quali server si possono contattare.
 *
 * Una casella aggiunta dall'utente fa collegare il SERVER a un indirizzo scelto da lui:
 * senza controlli è un modo per farsi fare da Roundcube richieste verso la rete interna
 * (SSRF). Regole:
 *
 *   - solo connessioni cifrate: `ssl://` (TLS implicito) o `tls://` (STARTTLS), mai in chiaro;
 *   - nessun utente, percorso o parametro nell'indirizzo;
 *   - se l'amministratore ha dato un ELENCO consentito, solo quegli host (anche privati);
 *   - altrimenti solo host PUBBLICI: il nome si risolve e TUTTI gli indirizzi devono essere
 *     pubblici (basta uno privato per rifiutare); un indirizzo IP scritto direttamente si
 *     controlla così com'è;
 *   - se l'amministratore ha abilitato `allow_private`, oltre ai pubblici si ammettono gli
 *     indirizzi di una rete PRIVATA (10/8, 172.16/12, 192.168/16, fc00::/7), ma mai loopback,
 *     link-local (metadati del cloud compresi), multicast e riservati, e solo sulle porte della
 *     posta (`MAIL_PORTS`): un server su rete privata non deve diventare un modo per sondare
 *     altri servizi interni.
 *
 * Il controllo si rifà a OGNI connessione, non solo quando si salva la casella: un nome può
 * cambiare indirizzo dopo la convalida (DNS rebinding).
 */
final class HostPolicy
{
    public const KIND_IMAP = 'imap';
    public const KIND_SMTP = 'smtp';
    /** ManageSieve (i filtri): la porta è la 4190 sia con STARTTLS sia con TLS implicito. */
    public const KIND_SIEVE = 'sieve';

    private const DEFAULT_PORTS = [
        self::KIND_IMAP  => ['ssl' => 993, 'tls' => 143],
        self::KIND_SMTP  => ['ssl' => 465, 'tls' => 587],
        self::KIND_SIEVE => ['ssl' => 4190, 'tls' => 4190],
    ];

    /**
     * Le sole porte ammesse per un server su rete PRIVATA (con `allow_private`): quelle della posta.
     * Un host pubblico non ha questo limite.
     */
    public const MAIL_PORTS = [
        self::KIND_IMAP  => [143, 993],
        self::KIND_SMTP  => [25, 465, 587],
        self::KIND_SIEVE => [4190],
    ];

    private Config $config;

    /** @var callable(string):string[] */
    private $resolver;

    /**
     * @param callable(string):string[]|null $resolver risolve un nome in indirizzi IP;
     *                                                 iniettabile perché i test non usano la rete
     */
    public function __construct(Config $config, ?callable $resolver = null)
    {
        $this->config   = $config;
        $this->resolver = $resolver ?? [self::class, 'resolve'];
    }

    /**
     * Legge un indirizzo del tipo `ssl://host:porta`.
     *
     * Pura e senza rete. In caso di errore restituisce il motivo: `scheme`, `format`,
     * `host` o `port`.
     *
     * @return array{ok:true,scheme:string,host:string,port:int,is_ip:bool,uri:string}|array{ok:false,code:string}
     */
    public static function parse(string $uri, string $kind): array
    {
        $uri = trim($uri);

        if (!preg_match('~^([a-z][a-z0-9+.\-]*)://(.*)$~i', $uri, $m)) {
            return ['ok' => false, 'code' => 'scheme'];
        }

        $scheme = strtolower($m[1]);
        $rest   = $m[2];

        if ($scheme !== 'ssl' && $scheme !== 'tls') {
            return ['ok' => false, 'code' => 'scheme'];
        }

        if ($rest === '' || preg_match('~[\s/?#@\\\\]~', $rest)) {
            return ['ok' => false, 'code' => 'format'];
        }

        if ($rest[0] === '[') {
            if (!preg_match('~^\[([0-9a-f:.]+)\](?::(\d+))?$~i', $rest, $h)) {
                return ['ok' => false, 'code' => 'format'];
            }

            $host = strtolower($h[1]);
            $port = $h[2] ?? '';

            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return ['ok' => false, 'code' => 'host'];
            }

            $isIp = true;
        } else {
            if (!preg_match('~^([^:]+)(?::(\d+))?$~', $rest, $h)) {
                return ['ok' => false, 'code' => 'format'];
            }

            $host = strtolower($h[1]);
            $port = $h[2] ?? '';

            if (preg_match('~[^\x20-\x7e]~', $host)) {
                $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host) : false;

                if (!is_string($ascii) || $ascii === '') {
                    return ['ok' => false, 'code' => 'host'];
                }

                $host = strtolower($ascii);
            }

            $isIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

            if (!$isIp && !self::validHostname($host)) {
                return ['ok' => false, 'code' => 'host'];
            }
        }

        if ($port === '') {
            $portNumber = self::DEFAULT_PORTS[$kind][$scheme];
        } else {
            $portNumber = (int) $port;

            if ($portNumber < 1 || $portNumber > 65535) {
                return ['ok' => false, 'code' => 'port'];
            }
        }

        $shown = $isIp && strpos($host, ':') !== false ? '[' . $host . ']' : $host;

        return [
            'ok'     => true,
            'scheme' => $scheme,
            'host'   => $host,
            'port'   => $portNumber,
            'is_ip'  => $isIp,
            'uri'    => $scheme . '://' . $shown . ':' . $portNumber,
        ];
    }

    /**
     * Controlla se si può contattare l'indirizzo.
     *
     * @return array{ok:true,target:array}|array{ok:false,code:string}
     *         motivi: `scheme`, `format`, `host`, `port`, `not_allowed`, `private`, `port_private`,
     *         `unresolvable`
     */
    public function check(string $uri, string $kind): array
    {
        $parsed = self::parse($uri, $kind);

        if ($parsed['ok'] === false) {
            return $parsed;
        }

        $host    = $parsed['host'];
        $allowed = $this->config->allowedHosts();

        // Elenco dell'amministratore: se c'è, decide da solo. Un host nell'elenco è
        // ammesso anche su rete privata, uno fuori è rifiutato anche se pubblico.
        if ($allowed !== []) {
            return in_array($host, $allowed, true)
                ? ['ok' => true, 'target' => $parsed]
                : ['ok' => false, 'code' => 'not_allowed'];
        }

        if ($parsed['is_ip']) {
            return $this->checkAddresses([$host], $parsed, $kind);
        }

        if ($host === 'localhost' || substr($host, -10) === '.localhost') {
            return ['ok' => false, 'code' => 'private'];
        }

        $addresses = array_values(array_filter((array) ($this->resolver)($host), 'is_string'));

        if ($addresses === []) {
            return ['ok' => false, 'code' => 'unresolvable'];
        }

        return $this->checkAddresses($addresses, $parsed, $kind);
    }

    /**
     * Tutti gli indirizzi devono essere ammessi: pubblici, oppure (con `allow_private`) di una rete
     * privata. Se ce n'è uno privato, vale il limite delle porte della posta.
     *
     * @param string[] $addresses
     * @param array    $parsed    risultato di parse()
     *
     * @return array{ok:true,target:array}|array{ok:false,code:string}
     */
    private function checkAddresses(array $addresses, array $parsed, string $kind): array
    {
        $onPrivate = false;

        foreach ($addresses as $address) {
            if (self::isPublicAddress($address)) {
                continue;
            }

            if ($this->config->allowPrivate() && self::isPrivateNetworkAddress($address)) {
                $onPrivate = true;
                continue;
            }

            return ['ok' => false, 'code' => 'private'];
        }

        if ($onPrivate && !in_array($parsed['port'], self::MAIL_PORTS[$kind] ?? [], true)) {
            return ['ok' => false, 'code' => 'port_private'];
        }

        return ['ok' => true, 'target' => $parsed];
    }

    /**
     * Un indirizzo di una rete PRIVATA vera e propria: 10/8, 172.16/12, 192.168/16 e unique-local IPv6
     * (fc00::/7). Un IPv4 mappato in IPv6 (`::ffff:10.1.2.3`) vale come l'IPv4 incorporato; NAT64 e
     * 6to4 no. Loopback, link-local, CGNAT, multicast e riservati NON sono qui: restano rifiutati.
     */
    public static function isPrivateNetworkAddress(string $ip): bool
    {
        $bin = @inet_pton($ip);

        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
            $bin = substr($bin, 12);
        }

        if (strlen($bin) === 4) {
            $o = array_values(unpack('C4', $bin));

            return $o[0] === 10
                || ($o[0] === 172 && ($o[1] & 0xF0) === 16)
                || ($o[0] === 192 && $o[1] === 168);
        }

        return (ord($bin[0]) & 0xFE) === 0xFC;
    }

    /**
     * Un indirizzo IP è pubblico, cioè raggiungibile da Internet e non riservato?
     *
     * Rifiuta: indirizzi privati, di loopback, link-local, CGNAT (100.64/10), di
     * documentazione e di prova, multicast e riservati; in IPv6 anche unique-local
     * (fc00::/7), link-local, multicast, documentazione, Teredo; e gli indirizzi che
     * ne CONTENGONO uno IPv4 (mappati `::ffff:a.b.c.d`, 6to4, NAT64): si controlla
     * quello incorporato, altrimenti `::ffff:127.0.0.1` passerebbe.
     */
    public static function isPublicAddress(string $ip): bool
    {
        $bin = @inet_pton($ip);

        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            return self::publicV4($bin);
        }

        // IPv4-mappato (::ffff:0:0/96): vale l'indirizzo IPv4 incorporato.
        if (strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
            return self::publicV4(substr($bin, 12));
        }

        // NAT64 (64:ff9b::/96): vale l'indirizzo IPv4 incorporato.
        if (strncmp($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8), 12) === 0) {
            return self::publicV4(substr($bin, 12));
        }

        // 6to4 (2002::/16): l'IPv4 sta nei byte 2-5.
        if (strncmp($bin, "\x20\x02", 2) === 0) {
            return self::publicV4(substr($bin, 2, 4));
        }

        $first = ord($bin[0]);

        // ::/8 (non specificato, loopback, compatibili IPv4, riservati).
        if ($first === 0) {
            return false;
        }

        // fc00::/7 unique-local; fe00::/8 (link-local fe80::/10, site-local fec0::/10 e il resto
        // riservato); ff00::/8 multicast.
        if (($first & 0xFE) === 0xFC || $first === 0xFE || $first === 0xFF) {
            return false;
        }

        // 2001:db8::/32 documentazione; 2001::/32 Teredo.
        if (strncmp($bin, "\x20\x01\x0d\xb8", 4) === 0 || strncmp($bin, "\x20\x01\x00\x00", 4) === 0) {
            return false;
        }

        return true;
    }

    private static function publicV4(string $bin): bool
    {
        $o = array_values(unpack('C4', $bin));
        [$a, $b, $c] = [$o[0], $o[1], $o[2]];

        return !(
            $a === 0 || $a === 10 || $a === 127
            || ($a === 100 && ($b & 0xC0) === 64)              // 100.64.0.0/10 (CGNAT)
            || ($a === 169 && $b === 254)                      // link-local
            || ($a === 172 && ($b & 0xF0) === 16)              // 172.16.0.0/12
            || ($a === 192 && $b === 168)
            || ($a === 192 && $b === 0 && $c === 0)            // 192.0.0.0/24
            || ($a === 192 && $b === 0 && $c === 2)            // TEST-NET-1
            || ($a === 192 && $b === 88 && $c === 99)          // 6to4 relay
            || ($a === 198 && ($b === 18 || $b === 19))        // prove di banda
            || ($a === 198 && $b === 51 && $c === 100)         // TEST-NET-2
            || ($a === 203 && $b === 0 && $c === 113)          // TEST-NET-3
            || $a >= 224                                       // multicast, riservati, broadcast
        );
    }

    private static function validHostname(string $host): bool
    {
        return strlen($host) <= 253
            && preg_match('~^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)*$~', $host) === 1;
    }

    /**
     * Risoluzione predefinita: tutti gli indirizzi A e AAAA del nome.
     *
     * @return string[]
     */
    public static function resolve(string $host): array
    {
        $out     = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        foreach (is_array($records) ? $records : [] as $record) {
            if (!empty($record['ip'])) {
                $out[] = (string) $record['ip'];
            }

            if (!empty($record['ipv6'])) {
                $out[] = (string) $record['ipv6'];
            }
        }

        if ($out === []) {
            $v4 = @gethostbynamel($host);
            $out = is_array($v4) ? $v4 : [];
        }

        return $out;
    }
}
