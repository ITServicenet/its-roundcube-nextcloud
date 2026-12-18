<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_mbox — test della logica pura.
 *
 *   php plugins/its_nextcloud_mbox/tests/run.php
 *
 * Nessuna dipendenza: né PHPUnit né Roundcube né rete (il DNS è finto). Copre le parti che
 * sbagliare costa caro: quali host si possono contattare (SSRF), l'archivio con le password
 * cifrate e i suoi limiti, il limite delle prove e la pulizia dei messaggi di errore.
 *
 * Le classi che richiedono Roundcube (RcmailCipher, RcubePrefsStore, RcubeProbe e il plugin)
 * si provano con `tests/live/`.
 */

declare(strict_types=1);

foreach (['Config', 'HostPolicy', 'TlsPolicy', 'Cipher', 'PrefsStore', 'AccountStore', 'ProbeLimiter', 'Scrub', 'ActiveMailbox', 'Overrides', 'SieveReply', 'SenderPolicy', 'IdentityStore', 'IdentitySync'] as $class) {
    require_once __DIR__ . '/../lib/' . $class . '.php';
}

use ITS\Mbox\AccountStore;
use ITS\Mbox\ActiveMailbox;
use ITS\Mbox\Overrides;
use ITS\Mbox\Cipher;
use ITS\Mbox\Config;
use ITS\Mbox\HostPolicy;
use ITS\Mbox\PrefsStore;
use ITS\Mbox\ProbeLimiter;
use ITS\Mbox\IdentityStore;
use ITS\Mbox\IdentitySync;
use ITS\Mbox\Scrub;
use ITS\Mbox\SenderPolicy;
use ITS\Mbox\SieveReply;
use ITS\Mbox\TlsPolicy;

// -----------------------------------------------------------------------------
// Micro-harness
// -----------------------------------------------------------------------------

final class T
{
    public static int $passed = 0;
    public static int $failed = 0;

    public static function group(string $name): void
    {
        echo "\n\033[1m$name\033[0m\n";
    }

    public static function is($actual, $expected, string $what): void
    {
        if ($actual === $expected) {
            self::$passed++;
            echo "  \033[32m✓\033[0m $what\n";

            return;
        }

        self::$failed++;
        echo "  \033[31m✗\033[0m $what\n      atteso " . self::dump($expected) . ', ottenuto ' . self::dump($actual) . "\n";
    }

    public static function true($actual, string $what): void
    {
        self::is($actual === true, true, $what);
    }

    public static function false($actual, string $what): void
    {
        self::is($actual === false, true, $what);
    }

    public static function notContains(string $haystack, string $needle, string $what): void
    {
        self::is(strpos($haystack, $needle) === false, true, $what);
    }

    private static function dump($value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

/** Cifratura finta e reversibile; `broken` simula la chiave ruotata. */
final class FakeCipher implements Cipher
{
    public bool $broken = false;

    public function encrypt(string $plain): string
    {
        return 'enc:' . strrev(base64_encode($plain));
    }

    public function decrypt(string $encrypted): ?string
    {
        if ($this->broken || strncmp($encrypted, 'enc:', 4) !== 0) {
            return null;
        }

        $plain = base64_decode(strrev(substr($encrypted, 4)), true);

        return $plain === false ? null : $plain;
    }
}

final class MemStore implements PrefsStore
{
    /** @var array<string,array<string,mixed>> */
    public array $data = [];
    public int $saves  = 0;

    public function load(): array
    {
        return $this->data;
    }

    public function save(array $accounts): void
    {
        $this->data = $accounts;
        $this->saves++;
    }
}

/** Identità finte: tiene l'elenco in memoria, come farebbe la tabella di Roundcube. */
final class FakeIdentities implements IdentityStore
{
    /** @var array<int,array{name:string,email:string}> */
    public array $rows = [];
    public int $next   = 100;
    public bool $failCreate = false;

    public function create(string $name, string $email): ?int
    {
        if ($this->failCreate) {
            return null;
        }

        $this->rows[++$this->next] = ['name' => $name, 'email' => $email];

        return $this->next;
    }

    public function update(int $id, string $name, string $email): bool
    {
        if (!isset($this->rows[$id])) {
            return false;
        }

        $this->rows[$id] = ['name' => $name, 'email' => $email];

        return true;
    }

    public function delete(int $id): bool
    {
        if (!isset($this->rows[$id]) || count($this->rows) <= 1) {
            return false;
        }

        unset($this->rows[$id]);

        return true;
    }
}

/** DNS finto: nome => indirizzi. */
function dns(array $map): callable
{
    return static fn (string $host): array => $map[$host] ?? [];
}

// -----------------------------------------------------------------------------
T::group('Config — valori e limiti');

$c = new Config();
T::is($c->maxAccounts(), 10, 'default: 10 caselle');
T::is($c->timeout(), 10, 'default: timeout 10 s');
T::is($c->allowedHosts(), [], 'default: nessun elenco consentito');
T::is($c->unverifiedTlsHosts(), [], 'default: il certificato si verifica sempre');

$c = new Config(['max_accounts' => 1000, 'timeout' => 0, 'probe_limit' => 0, 'probe_window' => 1]);
T::is($c->maxAccounts(), 25, 'caselle: tetto a 25');
T::is($c->timeout(), 3, 'timeout: mai zero (= nessun limite), minimo 3 s');
T::is($c->probeLimit(), 1, 'prove: minimo 1');
T::is($c->probeWindow(), 60, 'finestra: minimo 60 s');

$c = new Config(['max_accounts' => 'abc', 'timeout' => -5, 'probe_limit' => null]);
T::is($c->maxAccounts(), 10, 'valore non numerico: default');
T::is($c->timeout(), 3, 'valore negativo: portato al minimo, come lo zero');
T::is($c->probeLimit(), 10, 'null: default');

T::is(Config::hostList('Mail.Example.org, pec.example.org;  10.0.0.5 mail.example.org'), ['mail.example.org', 'pec.example.org', '10.0.0.5'],
    'elenco da stringa: minuscolo, senza doppioni');
T::is(Config::hostList(['a.test', 'bad host', '../x', '', 'b.test']), ['a.test', 'b.test'],
    'elenco da array: scarta ciò che non è un host');
T::is(Config::hostList(42), [], 'tipo inatteso: elenco vuoto');

// -----------------------------------------------------------------------------
T::group('HostPolicy::parse — forma dell\'indirizzo');

$p = HostPolicy::parse('ssl://mail.example.org:993', HostPolicy::KIND_IMAP);
T::is($p['ok'] ? [$p['scheme'], $p['host'], $p['port'], $p['uri']] : null, ['ssl', 'mail.example.org', 993, 'ssl://mail.example.org:993'], 'ssl con porta');

$cases = [
    ['ssl://mail.example.org', HostPolicy::KIND_IMAP, 993],
    ['tls://mail.example.org', HostPolicy::KIND_IMAP, 143],
    ['ssl://smtp.example.org', HostPolicy::KIND_SMTP, 465],
    ['tls://smtp.example.org', HostPolicy::KIND_SMTP, 587],
];

foreach ($cases as [$uri, $kind, $port]) {
    $p = HostPolicy::parse($uri, $kind);
    T::is($p['ok'] ? $p['port'] : null, $port, "porta predefinita di $uri ($kind)");
}

$p = HostPolicy::parse('  SSL://Mail.Example.ORG:993  ', HostPolicy::KIND_IMAP);
T::is($p['ok'] ? $p['uri'] : null, 'ssl://mail.example.org:993', 'maiuscole e spazi normalizzati');

$p = HostPolicy::parse('ssl://[2001:4860:4860::8888]:993', HostPolicy::KIND_IMAP);
T::is($p['ok'] ? [$p['host'], $p['is_ip']] : null, ['2001:4860:4860::8888', true], 'IPv6 tra parentesi');

$p = HostPolicy::parse('ssl://8.8.8.8:993', HostPolicy::KIND_IMAP);
T::is($p['ok'] ? $p['is_ip'] : null, true, 'IPv4 scritto direttamente');

if (function_exists('idn_to_ascii')) {
    $p = HostPolicy::parse('ssl://bücher.example', HostPolicy::KIND_IMAP);
    T::is($p['ok'] ? $p['host'] : null, 'xn--bcher-kva.example', 'nome internazionale convertito');
}

$errors = [
    ['imap://mail.example.org', 'scheme', 'schema diverso da ssl/tls'],
    ['http://mail.example.org', 'scheme', 'http non ammesso'],
    ['mail.example.org:993', 'scheme', 'senza schema: la connessione in chiaro non è ammessa'],
    ['ssl://', 'format', 'indirizzo vuoto'],
    ['ssl://host/percorso', 'format', 'percorso nell\'indirizzo'],
    ['ssl://utente@host', 'format', 'utente nell\'indirizzo'],
    ['ssl://host?x=1', 'format', 'parametri nell\'indirizzo'],
    ['ssl://ho st', 'format', 'spazio nel nome'],
    ['ssl://[::1', 'format', 'parentesi non chiusa'],
    ['ssl://host:0', 'port', 'porta zero'],
    ['ssl://host:70000', 'port', 'porta oltre 65535'],
    ['ssl://-errato-.org', 'host', 'nome con trattino iniziale'],
    ['ssl://ex_ample.org', 'host', 'carattere non valido nel nome'],
    ['ssl://[gggg::1]', 'format', 'indirizzo IPv6 non valido'],
];

foreach ($errors as [$uri, $code, $what]) {
    $p = HostPolicy::parse($uri, HostPolicy::KIND_IMAP);
    T::is($p['ok'] ? 'ok' : $p['code'], $code, "rifiutato ($what)");
}

// -----------------------------------------------------------------------------
T::group('HostPolicy::isPublicAddress — indirizzi pubblici e non');

$public = ['8.8.8.8', '1.1.1.1', '93.57.20.156', '2001:4860:4860::8888', '2606:4700:4700::1111', '172.15.0.1', '172.32.0.1', '100.63.0.1', '100.128.0.1'];
$non    = [
    '10.0.0.1', '10.255.255.255', '127.0.0.1', '127.1.2.3', '0.0.0.0', '169.254.169.254', '172.16.0.1', '172.31.255.255',
    '192.168.1.1', '100.64.0.1', '100.127.255.255', '192.0.2.5', '198.51.100.7', '203.0.113.9', '198.18.0.1', '224.0.0.1',
    '255.255.255.255', '240.0.0.1', '192.88.99.1',
    '::', '::1', 'fc00::1', 'fd12:3456::1', 'fe80::1', 'febf::1', 'fec0::1', 'ff02::1', '2001:db8::1', '2001:0::1',
    // IPv4 incorporato: si controlla quello.
    '::ffff:127.0.0.1', '::ffff:10.1.2.3', '::ffff:192.168.0.1', '2002:7f00:0001::1', '2002:c0a8:0101::1', '64:ff9b::7f00:1',
    'non un indirizzo', '',
];

foreach ($public as $ip) {
    T::true(HostPolicy::isPublicAddress($ip), "pubblico: $ip");
}

foreach ($non as $ip) {
    T::false(HostPolicy::isPublicAddress($ip), "non pubblico: " . ($ip === '' ? '(vuoto)' : $ip));
}

T::true(HostPolicy::isPublicAddress('::ffff:8.8.8.8'), 'IPv4 pubblico mappato in IPv6: pubblico');
T::true(HostPolicy::isPublicAddress('64:ff9b::808:808'), 'NAT64 verso un IPv4 pubblico: pubblico');

// -----------------------------------------------------------------------------
T::group('HostPolicy::check — senza elenco: solo host pubblici');

$policy = new HostPolicy(new Config(), dns([
    'mail.example.org'  => ['93.57.20.156'],
    'pec.example.org'   => ['93.57.20.156', '2606:4700:4700::1111'],
    'interno.example'   => ['10.0.0.5'],
    'misto.example'     => ['93.57.20.156', '192.168.1.10'],
    'rebind.example'    => ['127.0.0.1'],
    'v6privato.example' => ['fd00::5'],
    'mappato.example'   => ['::ffff:10.0.0.1'],
]));

$ok = $policy->check('ssl://mail.example.org', HostPolicy::KIND_IMAP);
T::is($ok['ok'], true, 'host pubblico: ammesso');
T::is($ok['ok'] ? $ok['target']['uri'] : null, 'ssl://mail.example.org:993', 'e restituisce l\'indirizzo normalizzato');
T::is($policy->check('ssl://pec.example.org', HostPolicy::KIND_IMAP)['ok'], true, 'host con A e AAAA pubblici: ammesso');

foreach ([
    ['ssl://interno.example', 'private', 'nome che punta a una rete privata'],
    ['ssl://misto.example', 'private', 'basta UN indirizzo privato fra quelli risolti'],
    ['ssl://rebind.example', 'private', 'nome che punta al loopback'],
    ['ssl://v6privato.example', 'private', 'IPv6 unique-local'],
    ['ssl://mappato.example', 'private', 'IPv4 privato mappato in IPv6'],
    ['ssl://10.0.0.5', 'private', 'IPv4 privato scritto direttamente'],
    ['ssl://127.0.0.1:993', 'private', 'loopback scritto direttamente'],
    ['ssl://169.254.169.254', 'private', 'indirizzo dei metadati del cloud'],
    ['ssl://[::1]', 'private', 'IPv6 loopback scritto direttamente'],
    ['ssl://localhost', 'private', 'localhost'],
    ['ssl://mail.localhost', 'private', 'sottodominio di localhost'],
    ['ssl://inesistente.example', 'unresolvable', 'nome che non si risolve'],
    ['imap://mail.example.org', 'scheme', 'schema non ammesso'],
] as [$uri, $code, $what]) {
    $r = $policy->check($uri, HostPolicy::KIND_IMAP);
    T::is($r['ok'] ? 'ok' : $r['code'], $code, "rifiutato: $what");
}

T::is($policy->check('ssl://8.8.8.8', HostPolicy::KIND_IMAP)['ok'], true, 'IPv4 pubblico scritto direttamente: ammesso');

// -----------------------------------------------------------------------------
T::group('HostPolicy::check — con l\'elenco dell\'amministratore');

$policy = new HostPolicy(new Config(['allowed_hosts' => ['mail.interno.example', 'pec.example.org']]), dns([
    'mail.interno.example' => ['10.0.0.5'],
    'pec.example.org'      => ['93.57.20.156'],
    'altro.example.org'    => ['93.57.20.157'],
]));

T::is($policy->check('ssl://mail.interno.example', HostPolicy::KIND_IMAP)['ok'], true, 'in elenco e su rete privata: ammesso (scelta dell\'amministratore)');
T::is($policy->check('SSL://Mail.Interno.Example:993', HostPolicy::KIND_IMAP)['ok'], true, 'il confronto non distingue le maiuscole');
T::is($policy->check('ssl://pec.example.org', HostPolicy::KIND_SMTP)['ok'], true, 'in elenco e pubblico: ammesso');

$r = $policy->check('ssl://altro.example.org', HostPolicy::KIND_IMAP);
T::is($r['ok'] ? 'ok' : $r['code'], 'not_allowed', 'pubblico ma fuori elenco: rifiutato');

$r = $policy->check('ssl://10.0.0.5', HostPolicy::KIND_IMAP);
T::is($r['ok'] ? 'ok' : $r['code'], 'not_allowed', 'IP privato non in elenco: rifiutato');

$r = $policy->check('ssl://pec.example.org.evil.example', HostPolicy::KIND_IMAP);
T::is($r['ok'] ? 'ok' : $r['code'], 'not_allowed', 'nome che CONTIENE un host dell\'elenco: rifiutato');

$r = $policy->check('imap://pec.example.org', HostPolicy::KIND_IMAP);
T::is($r['ok'] ? 'ok' : $r['code'], 'scheme', 'anche in elenco, lo schema deve essere ssl o tls');

// -----------------------------------------------------------------------------
T::group('Config::allowPrivate — reti private, spento di default');

T::false((new Config())->allowPrivate(), 'default: spento');
T::false((new Config(['allow_private' => false]))->allowPrivate(), 'false: spento');
T::false((new Config(['allow_private' => 'abc']))->allowPrivate(), 'un valore che non è un booleano: spento');
T::false((new Config(['allow_private' => '0']))->allowPrivate(), '«0»: spento');
T::false((new Config(['allow_private' => '']))->allowPrivate(), 'vuoto: spento');
T::true((new Config(['allow_private' => true]))->allowPrivate(), 'true: acceso');
T::true((new Config(['allow_private' => '1']))->allowPrivate(), '«1»: acceso');
T::true((new Config(['allow_private' => 'true']))->allowPrivate(), '«true»: acceso');

// -----------------------------------------------------------------------------
T::group('HostPolicy::isPrivateNetworkAddress — solo le reti private vere');

foreach (['10.0.0.1', '10.255.255.255', '172.16.0.1', '172.31.255.255', '192.168.0.1', '192.168.255.254', 'fc00::1', 'fd12:3456::1', '::ffff:10.1.2.3', '::ffff:192.168.0.1'] as $ip) {
    T::true(HostPolicy::isPrivateNetworkAddress($ip), "rete privata: $ip");
}

foreach (['8.8.8.8', '172.15.255.255', '172.32.0.1', '192.167.0.1', '127.0.0.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', '::', 'fe80::1', 'ff02::1', '2001:db8::1',
    '2606:4700:4700::1111', '::ffff:127.0.0.1', '::ffff:8.8.8.8', '64:ff9b::a00:1', '2002:0a00:0001::1', 'non un indirizzo', ''] as $ip) {
    T::false(HostPolicy::isPrivateNetworkAddress($ip), 'non è una rete privata: ' . ($ip === '' ? '(vuoto)' : $ip));
}

// -----------------------------------------------------------------------------
T::group('HostPolicy::check — con le reti private abilitate (allow_private)');

$policy = new HostPolicy(new Config(['allow_private' => true]), dns([
    'mail.example.org'  => ['93.57.20.156'],
    'interno.example'   => ['192.168.32.57'],
    'dieci.example'     => ['10.0.0.5'],
    'misto.example'     => ['93.57.20.156', '192.168.1.10'],
    'v6privato.example' => ['fd00::5'],
    'mappato.example'   => ['::ffff:10.0.0.1'],
    'rebind.example'    => ['127.0.0.1'],
    'metadati.example'  => ['169.254.169.254'],
    'cgnat.example'     => ['100.64.0.9'],
    'misto-loop.example' => ['192.168.1.10', '127.0.0.1'],
    'linklocal6.example' => ['fe80::1'],
]));

foreach ([
    ['ssl://interno.example', HostPolicy::KIND_IMAP, 'rete privata, porta IMAP di default (993)'],
    ['tls://interno.example', HostPolicy::KIND_IMAP, 'rete privata, STARTTLS (143)'],
    ['ssl://interno.example:465', HostPolicy::KIND_SMTP, 'rete privata, SMTPS (465)'],
    ['tls://interno.example:587', HostPolicy::KIND_SMTP, 'rete privata, submission (587)'],
    ['tls://interno.example:25', HostPolicy::KIND_SMTP, 'rete privata, SMTP 25'],
    ['tls://interno.example', HostPolicy::KIND_SIEVE, 'rete privata, ManageSieve (4190)'],
    ['ssl://dieci.example', HostPolicy::KIND_IMAP, '10.0.0.0/8'],
    ['ssl://misto.example', HostPolicy::KIND_IMAP, 'un indirizzo pubblico e uno privato'],
    ['ssl://v6privato.example', HostPolicy::KIND_IMAP, 'IPv6 unique-local'],
    ['ssl://mappato.example', HostPolicy::KIND_IMAP, 'IPv4 privato mappato in IPv6'],
    ['ssl://10.0.0.5', HostPolicy::KIND_IMAP, 'IPv4 privato scritto direttamente'],
    ['ssl://192.168.32.57:993', HostPolicy::KIND_IMAP, 'IPv4 privato con la porta'],
    ['ssl://[fd00::5]', HostPolicy::KIND_IMAP, 'IPv6 unique-local scritto direttamente'],
    ['ssl://mail.example.org', HostPolicy::KIND_IMAP, 'host pubblico: ammesso come prima'],
    ['ssl://mail.example.org:6379', HostPolicy::KIND_IMAP, 'host pubblico su una porta qualunque: nessun limite (come prima)'],
    ['ssl://8.8.8.8', HostPolicy::KIND_IMAP, 'IPv4 pubblico scritto direttamente'],
] as [$uri, $kind, $what]) {
    $r = $policy->check($uri, $kind);
    T::is($r['ok'] ? 'ok' : $r['code'], 'ok', "ammesso: $what");
}

foreach ([
    ['ssl://rebind.example', HostPolicy::KIND_IMAP, 'private', 'nome che punta al loopback'],
    ['ssl://metadati.example', HostPolicy::KIND_IMAP, 'private', 'nome che punta ai metadati del cloud'],
    ['ssl://cgnat.example', HostPolicy::KIND_IMAP, 'private', 'CGNAT 100.64/10: non è una rete privata ammessa'],
    ['ssl://misto-loop.example', HostPolicy::KIND_IMAP, 'private', 'un indirizzo privato e uno di loopback: basta il loopback per rifiutare'],
    ['ssl://linklocal6.example', HostPolicy::KIND_IMAP, 'private', 'IPv6 link-local'],
    ['ssl://127.0.0.1:993', HostPolicy::KIND_IMAP, 'private', 'loopback scritto direttamente'],
    ['ssl://169.254.169.254', HostPolicy::KIND_IMAP, 'private', 'indirizzo dei metadati scritto direttamente'],
    ['ssl://[::1]', HostPolicy::KIND_IMAP, 'private', 'IPv6 loopback'],
    ['ssl://localhost', HostPolicy::KIND_IMAP, 'private', 'localhost'],
    ['ssl://mail.localhost', HostPolicy::KIND_IMAP, 'private', 'sottodominio di localhost'],
    ['ssl://interno.example:6379', HostPolicy::KIND_IMAP, 'port_private', 'rete privata su una porta che non è di posta (Redis)'],
    ['ssl://interno.example:80', HostPolicy::KIND_IMAP, 'port_private', 'rete privata, porta 80'],
    ['ssl://10.0.0.5:3306', HostPolicy::KIND_IMAP, 'port_private', 'IP privato, porta di MariaDB'],
    ['ssl://interno.example:465', HostPolicy::KIND_IMAP, 'port_private', 'una porta SMTP non vale per l\'IMAP'],
    ['ssl://interno.example:993', HostPolicy::KIND_SMTP, 'port_private', 'una porta IMAP non vale per l\'SMTP'],
    ['ssl://interno.example:993', HostPolicy::KIND_SIEVE, 'port_private', 'una porta IMAP non vale per i filtri'],
    ['ssl://misto.example:8080', HostPolicy::KIND_IMAP, 'port_private', 'con un indirizzo privato fra quelli risolti vale il limite delle porte'],
    ['ssl://inesistente.example', HostPolicy::KIND_IMAP, 'unresolvable', 'nome che non si risolve'],
    ['imap://interno.example', HostPolicy::KIND_IMAP, 'scheme', 'lo schema deve essere ssl o tls'],
] as [$uri, $kind, $code, $what]) {
    $r = $policy->check($uri, $kind);
    T::is($r['ok'] ? 'ok' : $r['code'], $code, "rifiutato: $what");
}

// Con un elenco dell'amministratore decide l'elenco, anche se le reti private sono abilitate.
$policy = new HostPolicy(new Config(['allow_private' => true, 'allowed_hosts' => ['interno.example']]), dns([
    'interno.example' => ['192.168.32.57'],
    'altro.example'   => ['192.168.32.58'],
    'pubblico.example' => ['93.57.20.156'],
]));
T::is($policy->check('ssl://interno.example', HostPolicy::KIND_IMAP)['ok'], true, 'elenco + reti private: un host dell\'elenco è ammesso');
T::is($policy->check('ssl://interno.example:6379', HostPolicy::KIND_IMAP)['ok'], true, 'un host dell\'elenco non ha il limite delle porte (scelta esplicita dell\'amministratore)');
$r = $policy->check('ssl://altro.example', HostPolicy::KIND_IMAP);
T::is($r['ok'] ? 'ok' : $r['code'], 'not_allowed', 'elenco + reti private: un host privato fuori elenco è rifiutato');
$r = $policy->check('ssl://pubblico.example', HostPolicy::KIND_IMAP);
T::is($r['ok'] ? 'ok' : $r['code'], 'not_allowed', 'elenco + reti private: anche un host pubblico fuori elenco è rifiutato');

// Spento (default), le regole di prima non cambiano.
$policy = new HostPolicy(new Config(['allow_private' => false]), dns(['interno.example' => ['192.168.32.57']]));
$r = $policy->check('ssl://interno.example', HostPolicy::KIND_IMAP);
T::is($r['ok'] ? 'ok' : $r['code'], 'private', 'allow_private spento: la rete privata è rifiutata come prima');

// -----------------------------------------------------------------------------
T::group('Testi del plugin — le chiavi nuove esistono nelle due lingue');

foreach (['it_IT', 'en_US'] as $lang) {
    $labels = [];
    $messages = [];
    require __DIR__ . '/../localization/' . $lang . '.inc';

    $need = ['section_title'];
    $needMessages = ['intro_lead', 'intro_switch', 'intro_send', 'intro_secure', 'intro_tls', 'intro_vendor',
        'hint_imap_uri', 'hint_smtp_uri', 'err_private', 'err_port_private'];

    T::is(array_values(array_filter($need, static fn (string $k): bool => empty($labels[$k]))), [], "etichette in $lang");
    T::is(array_values(array_filter($needMessages, static fn (string $k): bool => empty($messages[$k]))), [], "messaggi in $lang");
    T::true(strpos((string) $labels['section_title'], 'ITS') === 0, "$lang: il titolo della sezione comincia con ITS");
    T::true(strpos((string) $messages['hint_imap_uri'], 'ssl://') !== false && strpos((string) $messages['hint_smtp_uri'], 'ssl://') !== false, "$lang: i suggerimenti indicano ssl:// come scelta");
    T::true(strpos((string) $messages['intro_tls'], 'ssl://') !== false && strpos((string) $messages['intro_tls'], 'STARTTLS') !== false, "$lang: la descrizione spiega ssl:// e STARTTLS");
    T::false(array_key_exists('intro', $messages), "$lang: il vecchio testo unico «intro» non c'è più");
}

// -----------------------------------------------------------------------------
T::group('TlsPolicy — il certificato si verifica, salvo scelta dell\'amministratore');

$tls = new TlsPolicy(new Config(['unverified_tls_hosts' => ['Mail.Interno.Example']]));

T::true($tls->verifies('mail.esterno.example'), 'host qualunque: verificato');
T::false($tls->verifies('mail.interno.example'), 'host dell\'elenco: non verificato (maiuscole ignorate)');
T::is($tls->socketOptions('mail.esterno.example')['ssl']['verify_peer'], true, 'opzioni: verifica della catena');
T::is($tls->socketOptions('mail.esterno.example')['ssl']['verify_peer_name'], true, 'opzioni: verifica del nome');
T::is($tls->socketOptions('mail.esterno.example')['ssl']['peer_name'], 'mail.esterno.example', 'opzioni: nome atteso');
T::is($tls->socketOptions('mail.interno.example')['ssl']['verify_peer'], false, 'host dell\'elenco: catena non verificata');
T::is($tls->socketOptions('mail.interno.example')['ssl']['allow_self_signed'], true, 'host dell\'elenco: autofirmato ammesso');
T::true((new TlsPolicy(new Config()))->verifies('qualunque.example'), 'default: verifica sempre, per tutti');

// -----------------------------------------------------------------------------
T::group('Scrub — nessuna password nei messaggi');

T::is(Scrub::text('Login failed for utente password=Segreto123', ['Segreto123']), 'Login failed for utente password=***', 'password sostituita');
T::is(Scrub::text('x abc y abcdef z', ['abc', 'abcdef']), 'x *** y *** z', 'la password più lunga per prima: nessuna coda leggibile');
T::is(Scrub::text("riga1\r\nriga2\x00", []), 'riga1 riga2', 'caratteri di controllo tolti');
T::is(Scrub::text('niente da nascondere', ['']), 'niente da nascondere', 'segreto vuoto ignorato');
T::is(mb_strlen(Scrub::text(str_repeat('a', 500), [])), 201, 'testo lungo limitato a 200 caratteri più il segno di taglio');

// -----------------------------------------------------------------------------
T::group('ProbeLimiter — limite di prove');

$now = 1000;
$lim = new ProbeLimiter(3, 60, static function () use (&$now): int {
    return $now;
});

$log = [];
T::true($lim->allow($log), 'prima prova consentita');
$now = 1010;
T::true($lim->allow($log), 'seconda');
$now = 1020;
T::true($lim->allow($log), 'terza');
T::is($lim->retryAfter($log), 40, 'attesa fino alla scadenza della più vecchia');
$now = 1030;
T::false($lim->allow($log), 'quarta nella finestra: negata');
T::is(count($log), 3, 'una prova negata non si registra');
$now = 1061;
T::true($lim->allow($log), 'passata la finestra della prima: consentita di nuovo');
T::is($lim->retryAfter([]), 0, 'senza prove recenti non si attende');

$log = ['x', 5.5, null, 1000];
$now = 1001;
$lim->allow($log);
T::is($log, [1000, 1001], 'voci non valide nell\'elenco ignorate');

// -----------------------------------------------------------------------------
T::group('AccountStore — archivio, cifratura e limiti');

$hosts = ['imap.one.test', 'smtp.one.test', 'imap.two.test', 'smtp.two.test'];
$make  = static function (array $cfg = []) use ($hosts): array {
    $store  = new MemStore();
    $cipher = new FakeCipher();
    $config = new Config($cfg + ['allowed_hosts' => $hosts]);

    return [new AccountStore($store, $cipher, $config, new HostPolicy($config, dns([]))), $store, $cipher];
};

$valid = [
    'label'     => 'PEC studio',
    'name'      => 'Studio Rossi',
    'email'     => 'studio@pec.example.org',
    'imap_uri'  => 'ssl://imap.one.test:993',
    'imap_user' => 'studio@pec.example.org',
    'imap_pass' => 'Segreto-IMAP-1',
    'smtp_uri'  => 'ssl://smtp.one.test:465',
    'smtp_same' => true,
];

[$accounts, $mem, $cipher] = $make();

$r = $accounts->add($valid);
T::true($r['ok'], 'una casella valida si aggiunge');
T::true(is_string($r['id']) && preg_match('/^[a-f0-9]{16}$/', $r['id']) === 1, 'identificativo casuale di 16 cifre esadecimali');
$id = (string) $r['id'];

$stored = serialize($mem->data);
T::notContains($stored, 'Segreto-IMAP-1', 'la password NON è in chiaro nelle preferenze');
T::true(strpos($stored, 'enc:') !== false, 'la password è cifrata');

$public = $accounts->publicList();
T::is(count($public), 1, 'l\'elenco per l\'interfaccia ha una casella');

$json = (string) json_encode($public);
T::notContains($json, 'Segreto-IMAP-1', 'la vista pubblica non ha la password');
T::notContains($json, 'enc:', 'e nemmeno la password cifrata');
T::is($public[0]['has_imap_pass'], true, 'dice SE la password c\'è');
T::is($public[0]['smtp_same'], true, 'e che l\'SMTP usa le stesse credenziali');
T::is($public[0]['imap_uri'], 'ssl://imap.one.test:993', 'indirizzo normalizzato');

$s = $accounts->secrets($id);
T::is($s, [
    'imap_user' => 'studio@pec.example.org', 'imap_pass' => 'Segreto-IMAP-1',
    'smtp_user' => 'studio@pec.example.org', 'smtp_pass' => 'Segreto-IMAP-1',
], 'secrets(): credenziali in chiaro, SMTP con quelle dell\'IMAP');

T::is($accounts->secrets('0000000000000000'), null, 'secrets() di una casella che non esiste: null');

// SMTP con credenziali proprie
$r = $accounts->add(['label' => 'Altra', 'email' => 'altra@example.org', 'imap_uri' => 'ssl://imap.two.test', 'imap_user' => 'altra',
    'imap_pass' => 'pw-imap-2', 'smtp_uri' => 'tls://smtp.two.test', 'smtp_same' => false, 'smtp_user' => 'altra-smtp', 'smtp_pass' => 'pw-smtp-2']);
T::true($r['ok'], 'casella con credenziali SMTP proprie');
T::is($accounts->secrets((string) $r['id']), [
    'imap_user' => 'altra', 'imap_pass' => 'pw-imap-2', 'smtp_user' => 'altra-smtp', 'smtp_pass' => 'pw-smtp-2',
], 'credenziali separate');
T::notContains(serialize($mem->data), 'pw-smtp-2', 'anche la password SMTP è cifrata');
T::is($accounts->publicList()[1]['has_smtp_pass'], true, 'la vista dice che la password SMTP c\'è');
$altraId = (string) $r['id'];

// --- errori di convalida
$expect = static function (array $override, array $remove, string $field, string $code, string $what) use ($make, $valid): void {
    [$a] = $make();
    $input = array_diff_key($override + $valid, array_flip($remove));
    $r = $a->add($input);
    T::is($r['ok'] ? 'ok' : ($r['errors'][$field] ?? '(nessuno: ' . json_encode($r['errors']) . ')'), $code, $what);
};

$expect(['label' => ''], [], 'label', 'required', 'nome obbligatorio');
$expect(['label' => str_repeat('x', 41)], [], 'label', 'too_long', 'nome oltre 40 caratteri');
$expect(['label' => "a\nb"], [], 'label', 'invalid', 'nome con un a capo');
$expect(['name' => str_repeat('x', 81)], [], 'name', 'too_long', 'nome del mittente troppo lungo');
$expect(['name' => "x\x07"], [], 'name', 'invalid', 'nome del mittente con carattere di controllo');
$expect(['email' => ''], [], 'email', 'required', 'indirizzo obbligatorio');
$expect(['email' => 'non-un-indirizzo'], [], 'email', 'invalid', 'indirizzo non valido');
$expect(['imap_uri' => 'imap://imap.one.test'], [], 'imap_uri', 'scheme', 'IMAP in chiaro rifiutato');
$expect(['imap_uri' => 'ssl://sconosciuto.example'], [], 'imap_uri', 'not_allowed', 'IMAP fuori elenco rifiutato');
$expect(['smtp_uri' => 'smtp://smtp.one.test'], [], 'smtp_uri', 'scheme', 'SMTP in chiaro rifiutato');
$expect(['imap_user' => ''], [], 'imap_user', 'required', 'utente IMAP obbligatorio');
$expect([], ['imap_pass'], 'imap_pass', 'required', 'password IMAP obbligatoria per una nuova casella');
$expect(['imap_pass' => str_repeat('p', 513)], [], 'imap_pass', 'too_long', 'password oltre 512 caratteri');
$expect(['smtp_same' => false], ['smtp_user'], 'smtp_user', 'required', 'senza «stesse credenziali», l\'utente SMTP è obbligatorio');
$expect(['smtp_same' => false, 'smtp_user' => 'u'], ['smtp_pass'], 'smtp_pass', 'required', 'e la password SMTP anche');

// --- elenco consentito assente: i nomi privati si rifiutano
$cfg    = new Config();
$strict = new AccountStore(new MemStore(), new FakeCipher(), $cfg, new HostPolicy($cfg, dns(['mail.example.org' => ['10.1.1.1']])));
$r      = $strict->add(['imap_uri' => 'ssl://mail.example.org'] + $valid);
T::is($r['errors']['imap_uri'] ?? null, 'private', 'senza elenco: un nome che punta alla rete privata è rifiutato anche al salvataggio');

// --- duplicati
[$a2] = $make();
$a2->add($valid);
$r = $a2->add(['label' => 'Nome diverso'] + $valid);
T::is($r['errors']['imap_user'] ?? null, 'duplicate', 'stesso server e stesso utente IMAP: rifiutata');
$r = $a2->add(['label' => 'pec STUDIO', 'imap_user' => 'altro@example.org'] + $valid);
T::is($r['errors']['label'] ?? null, 'duplicate', 'nome uguale a un altro (senza distinguere le maiuscole): rifiutato');

// --- limite di caselle
[$a3] = $make(['max_accounts' => 2]);
$a3->add($valid);
$a3->add(['label' => 'Seconda', 'imap_user' => 'u2'] + $valid);
$r = $a3->add(['label' => 'Terza', 'imap_user' => 'u3'] + $valid);
T::is($r['errors']['_'] ?? null, 'limit', 'oltre il numero massimo di caselle: rifiutata');
T::is(count($a3->all()), 2, 'e non se ne salva una in più');

// --- modifica
$saves = $mem->saves;
$r = $accounts->update($id, ['label' => 'PEC rinominata', 'imap_pass' => ''] + $valid);
T::true($r['ok'], 'modifica con password vuota');
T::is($accounts->find($id)['label'], 'PEC rinominata', 'il nome è cambiato');
T::is($accounts->secrets($id)['imap_pass'], 'Segreto-IMAP-1', 'password vuota: si tiene quella salvata');

$r = $accounts->update($id, ['imap_pass' => 'Nuova-password-9'] + $valid);
T::true($r['ok'], 'modifica con password nuova');
T::is($accounts->secrets($id)['imap_pass'], 'Nuova-password-9', 'la password nuova sostituisce la vecchia');
T::notContains(serialize($mem->data), 'Nuova-password-9', 'e anche questa è cifrata');

$r = $accounts->update($id, ['label' => 'PEC studio', 'imap_pass' => ''] + $valid);
T::true($r['ok'], 'si può tenere il proprio nome (non è un doppione di sé stesso)');
T::is($accounts->secrets($id)['imap_pass'], 'Nuova-password-9', 'e la password, lasciata vuota, resta quella nuova');

$r = $accounts->update($id, ['smtp_same' => false, 'smtp_user' => 'u-smtp', 'smtp_pass' => ''] + $valid);
T::is($r['errors']['smtp_pass'] ?? null, 'required', 'da «stesse credenziali» a credenziali proprie senza password SMTP: obbligatoria');

$r = $accounts->update('ffffffffffffffff', $valid);
T::is($r['errors']['_'] ?? null, 'unknown', 'modifica di una casella che non esiste');

// --- prove: prepare() non salva
$saves = $mem->saves;
$p = $accounts->prepare(['imap_pass' => ''] + $valid, $id);
T::is($p['errors'], [], 'prepare(): modulo valido');
T::is($p['secrets']['imap_pass'], 'Nuova-password-9', 'prepare(): password vuota → quella salvata, per provare');
T::is($p['targets']['imap']['port'], 993, 'prepare(): indirizzo normalizzato');
T::is($mem->saves, $saves, 'prepare() non scrive nulla');

$p = $accounts->prepare(['imap_pass' => 'digitata'] + $valid, $id);
T::is($p['secrets']['imap_pass'], 'digitata', 'prepare(): la password digitata vale per la prova');

// --- chiave ruotata
$cipher->broken = true;
T::is($accounts->secrets($id), null, 'chiave ruotata: secrets() restituisce null');
$p = $accounts->prepare(['imap_pass' => ''] + $valid, $id);
T::is($p['errors']['imap_pass'] ?? null, 'unreadable', 'chiave ruotata: la password va reinserita');
$p = $accounts->prepare(['imap_pass' => 'reinserita'] + $valid, $id);
T::is($p['errors'], [], 'ma digitandone una nuova si può salvare');
$cipher->broken = false;

// --- eliminazione
T::true($accounts->delete($altraId), 'eliminazione di una casella');
T::is($accounts->find($altraId), null, 'la casella non c\'è più');
T::notContains(serialize($mem->data), 'pw-smtp-2', 'con le sue credenziali');
T::false($accounts->delete($altraId), 'eliminare di nuovo: false');

// --- record non validi nelle preferenze
$mem->data['non-valido'] = 'stringa';
$mem->data['senza-nome'] = ['id' => 'x'];
T::is(count($accounts->all()), 1, 'record malformati nelle preferenze ignorati');

// -----------------------------------------------------------------------------
T::group('Config — tempo delle operazioni sulla casella attiva');

T::is((new Config())->sessionTimeout(), 30, 'default: 30 s');
T::is((new Config(['session_timeout' => 0]))->sessionTimeout(), 5, 'mai zero (= nessun limite): minimo 5 s');
T::is((new Config(['session_timeout' => 9999]))->sessionTimeout(), 120, 'tetto a 120 s');
T::is((new Config(['session_timeout' => 'x']))->sessionTimeout(), 30, 'valore non numerico: default');

// -----------------------------------------------------------------------------
T::group('ActiveMailbox — cambio di casella, copia della principale, ritorno');

/** Una sessione finta come quella di Roundcube dopo l'accesso, e le due funzioni che servono. */
$newSession = static function (): array {
    return [
        'storage_host' => 'mail.principale.example', 'storage_port' => 993, 'storage_ssl' => 'ssl',
        'username' => 'principale@example.org', 'password' => 'CIFRATA-PRINCIPALE',
        'user_id' => 7, 'language' => 'it_IT',
        'mbox' => 'Cartella-della-principale', 'page' => 4, 'search' => ['x' => 1], 'search_request' => 'abc',
        'unseen_count' => ['INBOX' => 3], 'folders' => ['a'], 'imap_namespace' => ['x'], 'imap_delimiter' => '/',
        'compose_data_aaa' => ['id' => 'aaa'], 'compose_data_bbb' => ['id' => 'bbb'],
    ];
};
$removed = [];
$enc     = static fn (string $p): string => 'CIFRATA(' . $p . ')';

$mailbox = static function (array &$session) use ($enc, &$removed): ActiveMailbox {
    // La rimozione è quella vera di Roundcube: toglie la chiave. Qui si registra anche cosa si è tolto.
    return new ActiveMailbox($session, $enc, static function (string $key) use (&$session, &$removed): void {
        $removed[] = $key;
        unset($session[$key]);
    });
};

$s = $newSession();
$m = $mailbox($s);
T::is($m->activeId(), null, 'all\'inizio è attiva la principale');
T::is($m->composeCount(), 2, 'due composizioni aperte contate');

$m->activate('abcd0123abcd0123', 'imap.pec.example', 993, 'ssl', 'studio@pec.example.org', 'Segreta-PEC');

T::is([$s['storage_host'], $s['storage_port'], $s['storage_ssl'], $s['username']], ['imap.pec.example', 993, 'ssl', 'studio@pec.example.org'],
    'i valori di connessione sono quelli della casella');
T::is($s['password'], 'CIFRATA(Segreta-PEC)', 'la password nuova è cifrata come fa Roundcube');
T::is($m->activeId(), 'abcd0123abcd0123', 'la casella attiva è riconosciuta');
T::is($s[ActiveMailbox::KEY_MAIN], [
    'storage_host' => 'mail.principale.example', 'storage_port' => 993, 'storage_ssl' => 'ssl',
    'username' => 'principale@example.org', 'password' => 'CIFRATA-PRINCIPALE',
], 'la copia della principale ha i cinque valori, con la password già cifrata');
T::is([$s['user_id'], $s['language']], [7, 'it_IT'], 'utente Roundcube e lingua non si toccano (identità Nextcloud invariata)');

T::is([$s['mbox'], $s['page']], ['INBOX', 1], 'cartella corrente e pagina ripartono da capo');

foreach (['search', 'search_request', 'unseen_count', 'folders', 'imap_namespace'] as $key) {
    T::true(!array_key_exists($key, $s), "lo stato «{$key}» è azzerato");
}

T::is($m->composeCount(), 0, 'le composizioni aperte sono eliminate');
T::true(in_array('search', $removed, true) && in_array('compose_data_aaa', $removed, true),
    'eliminate con remove(), non con unset diretto: è una regola');
T::true(!in_array('mbox', $removed, true) && !in_array('page', $removed, true),
    'cartella e pagina si ASSEGNANO (le assegnazioni persistono), non si eliminano');

// da una casella aggiunta a un'altra: la copia della principale NON si sovrascrive
$m->activate('eeee0000eeee0000', 'imap.altro.example', 143, 'tls', 'altra@example.org', 'Altra-pw');
T::is($s[ActiveMailbox::KEY_MAIN]['username'], 'principale@example.org', 'passando fra due caselle aggiunte la copia resta quella della PRINCIPALE');
T::is([$s['storage_host'], $s['storage_ssl'], $s['username']], ['imap.altro.example', 'tls', 'altra@example.org'], 'e la sessione punta alla seconda');

// ritorno
$m->restoreMain();
T::is([$s['storage_host'], $s['storage_port'], $s['storage_ssl'], $s['username'], $s['password']],
    ['mail.principale.example', 993, 'ssl', 'principale@example.org', 'CIFRATA-PRINCIPALE'], 'il ritorno ripristina i cinque valori');
T::is($m->activeId(), null, 'dopo il ritorno è attiva la principale');
T::true(!array_key_exists(ActiveMailbox::KEY_MAIN, $s) && !array_key_exists(ActiveMailbox::KEY_ACTIVE, $s), 'copia e indicatore eliminati con remove()');
T::is([$s['mbox'], $s['page']], ['INBOX', 1], 'anche al ritorno la cartella ricomincia da INBOX');

// ritorno senza essere mai usciti dalla principale
$s2 = $newSession();
$m2 = $mailbox($s2);
$m2->restoreMain();
T::is([$s2['storage_host'], $s2['username'], $s2['password']], ['mail.principale.example', 'principale@example.org', 'CIFRATA-PRINCIPALE'],
    'ritorno quando si è già sulla principale: i valori restano intatti');

// il valore dell'indicatore deve essere una stringa non vuota
$s3 = $newSession();
$s3[ActiveMailbox::KEY_ACTIVE] = '';
T::is($mailbox($s3)->activeId(), null, 'indicatore vuoto: principale');
$s3[ActiveMailbox::KEY_ACTIVE] = 42;
T::is($mailbox($s3)->activeId(), null, 'indicatore non stringa: principale');

// -----------------------------------------------------------------------------
T::group('Overrides — ganci storage_connect e smtp_connect');

$tlsPolicy = new TlsPolicy(new Config(['unverified_tls_hosts' => ['imap.interno.example']]));
$account   = ['imap_uri' => 'ssl://imap.pec.example:993', 'smtp_uri' => 'tls://smtp.pec.example:587'];

$a = Overrides::imap(['host' => 'imap.pec.example', 'user' => 'u', 'timeout' => 0], $account, $tlsPolicy, 30);
T::is($a['timeout'], 30, 'IMAP: tempo massimo finito (il default di Roundcube è nessun limite)');
T::is($a['socket_options']['ssl']['verify_peer'], true, 'IMAP: il certificato si verifica');
T::is($a['socket_options']['ssl']['peer_name'], 'imap.pec.example', 'IMAP: nome atteso nel certificato');
T::is($a['user'], 'u', 'IMAP: gli altri argomenti restano');

$a = Overrides::imap(['host' => 'imap.interno.example'], ['imap_uri' => 'ssl://imap.interno.example'], $tlsPolicy, 30);
T::is($a['socket_options']['ssl']['verify_peer'], false, 'IMAP: host dell\'elenco dell\'amministratore, certificato non verificato');

$other = ['host' => 'mail.principale.example', 'timeout' => 0];
T::is(Overrides::imap($other, $account, $tlsPolicy, 30), $other, 'IMAP: una connessione verso un ALTRO server non si tocca');
T::is(Overrides::imap(['host' => 'x'], ['imap_uri' => 'rotto'], $tlsPolicy, 30), ['host' => 'x'], 'IMAP: record con indirizzo non valido: nessuna modifica');

$secrets = ['smtp_user' => 'studio@pec.example.org', 'smtp_pass' => 'Segreta-PEC'];
$a       = Overrides::smtp(['smtp_host' => 'mail.principale.example:587', 'smtp_user' => '%u', 'smtp_pass' => '%p',
    'smtp_auth_cid' => 'cid', 'smtp_auth_pw' => 'pw', 'smtp_timeout' => 0, 'altro' => 'resta'], $account, $secrets, $tlsPolicy, 30);
T::is($a['smtp_host'], 'tls://smtp.pec.example:587', 'SMTP: server della casella, con schema e porta');
T::is([$a['smtp_user'], $a['smtp_pass']], ['studio@pec.example.org', 'Segreta-PEC'], 'SMTP: utente e password ESPLICITI, non %u e %p');
T::is($a['smtp_conn_options']['ssl']['verify_peer'], true, 'SMTP: il certificato si verifica');
T::is($a['smtp_timeout'], 30, 'SMTP: tempo massimo finito');
T::is([$a['smtp_auth_cid'], $a['smtp_auth_pw']], [null, null], 'SMTP: nessuna autenticazione «per conto di» della principale');
T::is($a['altro'], 'resta', 'SMTP: gli altri argomenti restano');

$a = Overrides::smtp(['smtp_host' => 'originale:587'], ['smtp_uri' => 'rotto'], $secrets, $tlsPolicy, 30);
T::is($a['smtp_host'], 'originale:587', 'SMTP: record con indirizzo non valido: nessuna modifica');

// -----------------------------------------------------------------------------
T::group('HostPolicy — filtri (ManageSieve)');

$p = HostPolicy::parse('tls://sieve.esempio.it', HostPolicy::KIND_SIEVE);
T::is([$p['ok'], $p['port'], $p['uri']], [true, 4190, 'tls://sieve.esempio.it:4190'], 'STARTTLS senza porta: 4190');
$p = HostPolicy::parse('ssl://sieve.esempio.it', HostPolicy::KIND_SIEVE);
T::is($p['port'], 4190, 'TLS implicito senza porta: 4190 (non 993)');
$p = HostPolicy::parse('tls://sieve.esempio.it:2000', HostPolicy::KIND_SIEVE);
T::is($p['port'], 2000, 'porta indicata');
T::is(HostPolicy::parse('sieve.esempio.it', HostPolicy::KIND_SIEVE)['code'], 'scheme', 'senza schema: rifiutato (mai in chiaro)');
T::is(HostPolicy::parse('tcp://sieve.esempio.it', HostPolicy::KIND_SIEVE)['code'], 'scheme', 'tcp:// rifiutato');

$config = new Config(['allowed_hosts' => ['sieve.one.test']]);
$policy = new HostPolicy($config, dns([]));
T::true($policy->check('tls://sieve.one.test', HostPolicy::KIND_SIEVE)['ok'], 'con l\'elenco: un host elencato è ammesso');
T::is($policy->check('tls://altro.example', HostPolicy::KIND_SIEVE)['code'], 'not_allowed', 'con l\'elenco: uno fuori è rifiutato');
$policy = new HostPolicy(new Config([]), dns(['sieve.pubblico.example' => ['93.184.216.34'], 'sieve.interno.example' => ['10.0.0.5']]));
T::true($policy->check('tls://sieve.pubblico.example', HostPolicy::KIND_SIEVE)['ok'], 'senza elenco: host pubblico ammesso');
T::is($policy->check('tls://sieve.interno.example', HostPolicy::KIND_SIEVE)['code'], 'private', 'senza elenco: host su rete privata rifiutato (SSRF)');

// -----------------------------------------------------------------------------
T::group('AccountStore — server dei filtri e interruttore');

$sieveCfg = ['allowed_hosts' => array_merge($hosts, ['sieve.one.test'])];
[$accounts, $mem] = $make($sieveCfg);

$r = $accounts->add($valid);
T::true($r['ok'], 'senza server dei filtri la casella si aggiunge come prima');
$rec = $accounts->find((string) $r['id']);
T::is([$rec['sieve_uri'], $rec['sieve_off']], ['', false], 'default: nessun server indicato, filtri attivi');
$view = $accounts->publicList()[0];
T::is([$view['sieve_uri'], $view['sieve_off']], ['', false], 'la vista pubblica dice lo stesso');

$r = $accounts->add(['label' => 'Con filtri', 'imap_user' => 'c@y.it', 'sieve_uri' => 'tls://sieve.one.test'] + $valid);
T::true($r['ok'], 'server dei filtri valido');
T::is($accounts->find((string) $r['id'])['sieve_uri'], 'tls://sieve.one.test:4190', 'indirizzo normalizzato con la porta');

$r = $accounts->add(['label' => 'Rifiutata', 'imap_user' => 'x@y.it', 'sieve_uri' => 'sieve.one.test'] + $valid);
T::is($r['errors']['sieve_uri'] ?? null, 'scheme', 'server dei filtri senza schema: errore sul campo');
$r = $accounts->add(['label' => 'Rifiutata2', 'imap_user' => 'z@y.it', 'sieve_uri' => 'tls://non-ammesso.example'] + $valid);
T::is($r['errors']['sieve_uri'] ?? null, 'not_allowed', 'server dei filtri non ammesso: errore sul campo');

$r = $accounts->add(['label' => 'Senza filtri', 'imap_user' => 'w@y.it', 'sieve_off' => true, 'sieve_uri' => 'indirizzo-rotto'] + $valid);
T::true($r['ok'], 'con l\'interruttore acceso il server dei filtri non si convalida (non verrà mai contattato)');
$rec = $accounts->find((string) $r['id']);
T::is([$rec['sieve_off'], $rec['sieve_uri']], [true, ''], 'interruttore salvato, indirizzo scartato');
T::is($accounts->publicView($rec)['sieve_off'], true, 'e la vista pubblica lo riporta');

$upd = $accounts->update((string) $r['id'], ['label' => 'Senza filtri', 'imap_user' => 'w@y.it', 'sieve_off' => false, 'sieve_uri' => 'tls://sieve.one.test'] + $valid);
T::true($upd['ok'], 'si può riattivare i filtri indicando il server');
T::is($accounts->find((string) $r['id'])['sieve_uri'], 'tls://sieve.one.test:4190', 'server salvato');

// Una casella salvata prima dei filtri per casella non ha i due campi: valgono i default.
[$accounts, $mem] = $make($sieveCfg);
$old = ['id' => 'aaaaaaaaaaaaaaaa', 'label' => 'Vecchia', 'imap_uri' => 'ssl://imap.one.test:993', 'imap_user' => 'v', 'imap_pass' => 'x'];
$mem->save(['aaaaaaaaaaaaaaaa' => $old]);
$view = $accounts->publicList()[0];
T::is([$view['sieve_uri'], $view['sieve_off']], ['', false], 'una casella senza i due campi (salvata prima): default');

// -----------------------------------------------------------------------------
T::group('Overrides — filtri (managesieve_connect)');

$acc = ['imap_uri' => 'ssl://imap.pec.example:993', 'imap_user' => 'u'];
$t   = Overrides::sieveTarget($acc);
T::is($t['uri'] ?? null, 'tls://imap.pec.example:4190', 'senza server indicato: lo stesso dell\'IMAP, STARTTLS, 4190');
T::is(Overrides::sieveTarget(['imap_uri' => 'tls://imap.pec.example:143'])['uri'] ?? null, 'tls://imap.pec.example:4190', 'anche con l\'IMAP in STARTTLS');
T::is(Overrides::sieveTarget(['imap_uri' => 'ssl://[2001:db8::1]:993'])['uri'] ?? null, 'tls://[2001:db8::1]:4190', 'indirizzo IPv6: tra parentesi quadre');
T::is(Overrides::sieveTarget($acc + ['sieve_uri' => 'ssl://sieve.pec.example:4191'])['uri'] ?? null, 'ssl://sieve.pec.example:4191', 'server indicato: quello, con schema e porta');
T::is(Overrides::sieveTarget($acc + ['sieve_off' => true, 'sieve_uri' => 'tls://sieve.pec.example']), null, 'interruttore acceso: nessun server da contattare');
T::is(Overrides::sieveTarget(['imap_uri' => 'rotto']), null, 'IMAP non valido e nessun server indicato: null');
T::is(Overrides::sieveTarget($acc + ['sieve_uri' => 'rotto']), null, 'server dei filtri non valido: null');

$secrets = ['imap_user' => 'studio@pec.example.org', 'imap_pass' => 'Segreta-PEC'];
$base    = ['user' => 'principale', 'password' => 'pw-principale', 'host' => 'tls://sieve.principale.example',
    'auth_cid' => 'cid', 'auth_pw' => 'pw', 'socket_options' => null, 'auth_type' => 'PLAIN', 'altro' => 'resta'];
$a       = Overrides::sieve($base, $secrets, $t, $tlsPolicy);
T::is($a['host'], 'tls://imap.pec.example:4190', 'filtri: il server della casella, NON quello della principale');
T::is([$a['user'], $a['password']], ['studio@pec.example.org', 'Segreta-PEC'], 'filtri: utente e password della casella');
T::is($a['socket_options']['ssl']['verify_peer'], true, 'filtri: il certificato si verifica');
T::is([$a['auth_cid'], $a['auth_pw']], [null, null], 'filtri: nessuna autenticazione «per conto di» della principale');
T::is([$a['auth_type'], $a['altro']], ['PLAIN', 'resta'], 'filtri: gli altri argomenti restano');

$tlsOpen = new TlsPolicy(new Config(['unverified_tls_hosts' => ['imap.pec.example']]));
T::is(Overrides::sieve($base, $secrets, $t, $tlsOpen)['socket_options']['ssl']['verify_peer'], false, 'filtri: host dell\'elenco dell\'amministratore, certificato non verificato');

$a = Overrides::sieve($base, $secrets, null, $tlsPolicy);
T::is($a['host'], Overrides::SIEVE_REFUSED, 'nessun server ammesso: connessione a una porta chiusa in locale');
T::is([$a['user'], $a['password']], ['principale', 'pw-principale'], 'e le credenziali della casella NON vengono messe in una richiesta che non parte');
T::is([$a['auth_cid'], $a['auth_pw']], [null, null], 'e l\'autenticazione della principale è comunque tolta');

// -----------------------------------------------------------------------------
T::group('SieveReply — risposte di ManageSieve');

$banner = "\"IMPLEMENTATION\" \"Dovecot Pigeonhole\"\r\n\"SIEVE\" \"fileinto vacation\"\r\n\"SASL\" \"PLAIN LOGIN\"\r\n\"STARTTLS\"\r\n\"VERSION\" \"1.0\"\r\nOK \"Dovecot ready.\"\r\n";
T::is(SieveReply::status($banner), ['status' => 'OK', 'message' => 'Dovecot ready.'], 'banner completo: OK e testo senza virgolette');
T::is(SieveReply::status("\"SIEVE\" \"x\"\r\n")['status'], '', 'risposta incompleta: nessuno stato');
T::is(SieveReply::status('NO "Authentication failed."')['status'], 'NO', 'NO');
T::is(SieveReply::status('NO "Authentication failed."')['message'], 'Authentication failed.', 'NO con il motivo');
T::is(SieveReply::status("BYE \"Too many errors\"\r\n")['status'], 'BYE', 'BYE');
T::is(SieveReply::status('ok')['status'], 'OK', 'stato in minuscolo: normalizzato');
T::true(SieveReply::isFinal('OK'), 'OK da solo chiude la risposta');
T::false(SieveReply::isFinal('"SIEVE" "OK"'), 'una capacità che contiene «OK» non chiude la risposta');
T::false(SieveReply::isFinal('OKAY'), '«OKAY» non è OK');
T::true(SieveReply::offersStartTls($banner), 'STARTTLS offerto');
T::false(SieveReply::offersStartTls("\"SASL\" \"PLAIN\"\r\nOK\r\n"), 'STARTTLS non offerto');
T::true(SieveReply::offersSasl($banner, 'PLAIN'), 'PLAIN offerto');
T::true(SieveReply::offersSasl($banner, 'login'), 'meccanismo cercato senza badare alle maiuscole');
T::false(SieveReply::offersSasl($banner, 'GSSAPI'), 'meccanismo non offerto');
T::false(SieveReply::offersSasl("OK\r\n", 'PLAIN'), 'nessuna riga SASL: non offerto');
T::is(SieveReply::authenticatePlain('u', 'p'), 'AUTHENTICATE "PLAIN" "' . base64_encode("\0u\0p") . '"', 'AUTHENTICATE PLAIN: \\0utente\\0password in base64');

// -----------------------------------------------------------------------------
T::group('SenderPolicy — da quale indirizzo si può inviare');

$main  = 'principale@one.test';
$pec   = 'studio@pec.example.org';
$altra = 'altra@example.org';
$extra = [$pec, $altra];

T::is(SenderPolicy::normalize('  "Studio Rossi" <Studio@PEC.example.org> '), $pec, 'normalize: toglie il nome e porta in minuscolo');
T::is(SenderPolicy::normalize('Studio@PEC.example.org'), $pec, 'normalize: indirizzo semplice');

T::is(SenderPolicy::check(null, [], 'chiunque@x.test', null), null, 'nessuna casella aggiunta: nessuna restrizione');
T::is(SenderPolicy::check($pec, [], 'chiunque@x.test', null), null, 'nessuna casella aggiunta (anche se «attiva»): nessuna restrizione');

// casella aggiunta in uso
T::is(SenderPolicy::check($pec, $extra, $pec, $pec), null, 'casella aggiunta in uso: il suo indirizzo va bene');
T::is(SenderPolicy::check($pec, $extra, 'STUDIO@pec.example.org', 'Studio <Studio@pec.example.org>'), null, 'maiuscole e nome nell\'intestazione non contano');
T::is(SenderPolicy::check($pec, $extra, $main, $main), SenderPolicy::NOT_ACTIVE, 'casella aggiunta in uso: l\'indirizzo della principale è rifiutato');
T::is(SenderPolicy::check($pec, $extra, $altra, $altra), SenderPolicy::NOT_ACTIVE, 'casella aggiunta in uso: l\'indirizzo di un\'altra casella aggiunta è rifiutato');
T::is(SenderPolicy::check($pec, $extra, $pec, $main), SenderPolicy::NOT_ACTIVE, 'busta giusta ma intestazione From di un altro: rifiutato');
T::is(SenderPolicy::check($pec, $extra, $main, $pec), SenderPolicy::NOT_ACTIVE, 'intestazione giusta ma busta di un altro: rifiutato');
T::is(SenderPolicy::check($pec, $extra, $pec, null), null, 'intestazione illeggibile: si guarda la busta');
T::is(SenderPolicy::check($pec, $extra, '', ''), null, 'busta senza mittente e nessuna intestazione (una ricevuta): non c\'è nulla da controllare');
T::is(SenderPolicy::check($pec, $extra, '', $main), SenderPolicy::NOT_ACTIVE, 'busta vuota ma intestazione di un altro: rifiutato');

// principale in uso
T::is(SenderPolicy::check(null, $extra, $main, $main), null, 'principale in uso: il suo indirizzo va bene');
T::is(SenderPolicy::check(null, $extra, 'alias@one.test', 'alias@one.test'), null, 'principale in uso: un suo alias (altra identità dell\'utente) va bene');
T::is(SenderPolicy::check(null, $extra, $pec, $pec), SenderPolicy::OF_OTHER, 'principale in uso: l\'indirizzo di una casella aggiunta è rifiutato');
T::is(SenderPolicy::check(null, $extra, $main, 'Studio <STUDIO@pec.example.org>'), SenderPolicy::OF_OTHER, 'anche solo nell\'intestazione');

// identità proposta
$ids = [
    0 => ['email' => $main],
    1 => ['email' => 'alias@one.test'],
    2 => ['email' => $pec],
    3 => ['email' => $altra],
];

T::is(SenderPolicy::selectIdentity($ids, 0, $pec, $extra), 2, 'casella aggiunta in uso: si propone la sua identità');
T::is(SenderPolicy::selectIdentity($ids, 1, $altra, $extra), 3, '…anche se Roundcube ne aveva scelta un\'altra');
T::is(SenderPolicy::selectIdentity($ids, null, $pec, $extra), 2, '…e se non ne aveva scelta nessuna');
T::is(SenderPolicy::selectIdentity($ids, 1, 'senza-identita@x.test', $extra + [9 => 'senza-identita@x.test']), 1, 'casella senza identità (l\'utente l\'ha eliminata): resta la scelta di Roundcube');
T::is(SenderPolicy::selectIdentity($ids, 2, null, $extra), null, 'principale in uso: un\'identità di una casella aggiunta non si propone (si torna alla predefinita)');
T::is(SenderPolicy::selectIdentity($ids, 1, null, $extra), 1, 'principale in uso: un suo alias resta scelto');
T::is(SenderPolicy::selectIdentity($ids, null, null, $extra), null, 'principale in uso, nessuna scelta: la predefinita');
T::is(SenderPolicy::selectIdentity($ids, 3, $pec, []), 3, 'nessuna casella aggiunta: la scelta di Roundcube non cambia');

// -----------------------------------------------------------------------------
T::group('IdentitySync — le identità delle caselle aggiunte');

$sieveCfg2 = ['allowed_hosts' => $hosts];
[$accounts, $mem] = $make($sieveCfg2);
$ident = new FakeIdentities();
$ident->rows[1] = ['name' => 'Principale', 'email' => $main];   // l'identità dell'utente: non si tocca mai
$sync = new IdentitySync($accounts, $ident);

$r = $accounts->add($valid);
$accId = (string) $r['id'];
T::is(count($ident->rows), 1, 'aggiungere la casella non crea ancora l\'identità: lo fa chi chiama sync()');

$created = $sync->sync($accId);
T::true(is_int($created) && isset($ident->rows[$created]), 'sync(): l\'identità viene creata');
T::is($ident->rows[$created], ['name' => 'Studio Rossi', 'email' => 'studio@pec.example.org'], 'con il nome del mittente e l\'indirizzo della casella');
T::is($accounts->find($accId)['identity_id'], $created, 'l\'identificativo è salvato nella casella');
T::is(count($ident->rows), 2, 'l\'identità dell\'utente c\'è ancora');

T::is($sync->sync($accId), $created, 'una seconda sync() non ne crea un\'altra');
T::is(count($ident->rows), 2, 'ancora due identità');

$accounts->update($accId, ['label' => 'PEC studio', 'name' => 'Nuovo Nome', 'email' => 'nuova@pec.example.org'] + $valid);
T::is($accounts->find($accId)['identity_id'], $created, 'modificare la casella non perde l\'identificativo');
$sync->sync($accId);
T::is($ident->rows[$created], ['name' => 'Nuovo Nome', 'email' => 'nuova@pec.example.org'], 'modificando la casella l\'identità si aggiorna');
T::is($accounts->emails(), ['nuova@pec.example.org'], 'emails(): gli indirizzi delle caselle aggiunte');

// senza nome del mittente: si usa l'etichetta
$r2 = $accounts->add(['label' => 'Altra casella', 'name' => '', 'email' => 'altra@example.org', 'imap_uri' => 'ssl://imap.two.test', 'imap_user' => 'altra',
    'imap_pass' => 'pw', 'smtp_uri' => 'ssl://smtp.two.test', 'smtp_same' => true]);
$id2 = (string) $r2['id'];
$sync->sync($id2);
T::is($ident->rows[(int) $accounts->find($id2)['identity_id']]['name'], 'Altra casella', 'senza nome del mittente l\'identità porta l\'etichetta della casella');

// l'utente elimina a mano l'identità: la prossima sync() la ricrea
unset($ident->rows[$created]);
$again = $sync->sync($accId);
T::true($again !== null && $again !== $created && isset($ident->rows[$again]), 'identità eliminata a mano: sync() la ricrea');
T::is($accounts->find($accId)['identity_id'], $again, 'e salva il nuovo identificativo');

// eliminazione
$sync->remove($accId);
T::true(!isset($ident->rows[$again]), 'remove(): si elimina l\'identità della casella');
T::is(isset($ident->rows[1]), true, 'e solo quella: l\'identità dell\'utente resta');
$sync->remove('0000000000000000');
$sync->remove($id2);
T::is(array_keys($ident->rows), [1], 'remove() di una casella sconosciuta non fa nulla; le altre identità delle caselle se ne vanno');

// creazione che fallisce
$ident->failCreate = true;
$r3 = $accounts->add(['label' => 'Fallita', 'email' => 'f@example.org', 'imap_uri' => 'ssl://imap.two.test', 'imap_user' => 'f', 'imap_pass' => 'pw', 'smtp_uri' => 'ssl://smtp.two.test', 'smtp_same' => true]);
T::is($sync->sync((string) $r3['id']), null, 'creazione non riuscita: sync() restituisce null');
T::true($accounts->find((string) $r3['id']) !== null, 'e la casella resta salvata');
T::is($sync->sync('0000000000000000'), null, 'sync() di una casella sconosciuta: null');

// -----------------------------------------------------------------------------
T::group('Accordo con il plugin del calendario — il gancio che vieta la scansione');

// I due plugin non si conoscono: si parlano solo attraverso il nome di un gancio. Se uno lo cambia e
// l'altro no, nessun errore: il calendario tornerebbe a scansionare le caselle aggiunte. Per questo il
// nome si controlla nel sorgente di tutti e due.
$calendar = (string) @file_get_contents(__DIR__ . '/../../its_nextcloud_calendar/its_nextcloud_calendar.php');
$mbox     = (string) file_get_contents(__DIR__ . '/../its_nextcloud_mbox.php');

preg_match("/const SCAN_HOOK = '([^']+)'/", $calendar, $c);
preg_match("/const CALENDAR_SCAN_HOOK = '([^']+)'/", $mbox, $m);

T::true($calendar !== '', 'il sorgente del plugin del calendario si legge (stesso repo)');
T::true(isset($c[1], $m[1]) && $c[1] === $m[1], 'i due plugin usano lo stesso nome di gancio', [$c[1] ?? null, $m[1] ?? null]);
T::true(strpos($calendar, 'exec_hook(self::SCAN_HOOK') !== false, 'il calendario chiama il gancio prima di scansionare');
T::true(strpos($mbox, 'add_hook(self::CALENDAR_SCAN_HOOK') !== false, 'its_nextcloud_mbox risponde a quel gancio');
T::true(strpos($calendar, 'allowed') !== false && strpos($mbox, "['allowed'] = false") !== false, 'e la risposta è `allowed = false`');

// Il gancio va chiesto PRIMA di toccare la sessione o la posta: dopo l'impostazione di SCAN_LAST la scansione
// risulterebbe «fatta» anche se non lo è.
$posHook = strpos($calendar, 'exec_hook(self::SCAN_HOOK');
$posLast = strpos($calendar, '$_SESSION[self::SCAN_LAST] = time();');
T::true($posHook !== false && $posLast !== false && $posHook < $posLast, 'il gancio è chiesto prima di segnare la scansione come fatta');

echo "\n";

if (T::$failed === 0) {
    echo "\033[32m" . T::$passed . " test superati.\033[0m\n";
    exit(0);
}

echo "\033[31m" . T::$failed . " test falliti\033[0m, " . T::$passed . " superati.\n";
exit(1);
