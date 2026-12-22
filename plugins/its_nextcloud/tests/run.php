<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — test della logica pura.
 *
 *   php plugins/its_nextcloud/tests/run.php
 *   docker run --rm -v "$PWD:/src:ro" -w /src php:8.2-cli php plugins/its_nextcloud/tests/run.php
 *
 * Nessuna dipendenza: né PHPUnit né Roundcube né rete (solo un Nextcloud finto
 * su 127.0.0.1, con il server di PHP). Copre le parti che sbagliare costa caro e
 * che non richiedono un server vero: codifica dei percorsi,
 * parsing delle risposte, riuso dei link di condivisione, riscrittura degli URL,
 * redazione dei segreti.
 *
 * Diversi casi sono test di non-regressione di difetti già
 * trovati: servono a garantire che non tornino.
 *
 * Le classi che richiedono Roundcube (Credentials, Client, il plugin) sono
 * coperte dal collaudo funzionale.
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/Exceptions.php';

foreach ([
    'Path', 'Config', 'Response', 'Identity', 'HttpClient', 'OcsClient', 'WebDavClient',
    'DavAcl', 'Text', 'DavCollection', 'Calendar', 'AddressBook', 'Theme',
] as $class) {
    require_once __DIR__ . '/../lib/' . $class . '.php';
}

use ITS\Nextcloud\Calendar;
use ITS\Nextcloud\DavAcl;
use ITS\Nextcloud\Config;
use ITS\Nextcloud\HttpClient;
use ITS\Nextcloud\Identity;
use ITS\Nextcloud\NcConfigException;
use ITS\Nextcloud\NcInvalidPathException;
use ITS\Nextcloud\NcProtocolException;
use ITS\Nextcloud\NcServerMessageException;
use ITS\Nextcloud\OcsClient;
use ITS\Nextcloud\Path;
use ITS\Nextcloud\Response;
use ITS\Nextcloud\Theme;
use ITS\Nextcloud\WebDavClient;

// -----------------------------------------------------------------------------
// Micro-harness
// -----------------------------------------------------------------------------

final class T
{
    public static int $passed = 0;
    public static int $failed = 0;
    private static string $group = '';

    public static function group(string $name): void
    {
        self::$group = $name;
        echo "\n\033[1m$name\033[0m\n";
    }

    public static function is($actual, $expected, string $what): void
    {
        if ($actual === $expected) {
            self::ok($what);

            return;
        }

        self::fail($what, sprintf('atteso %s, ottenuto %s', self::dump($expected), self::dump($actual)));
    }

    public static function true($actual, string $what): void
    {
        self::is($actual === true, true, $what);
    }

    public static function false($actual, string $what): void
    {
        self::is($actual === false, true, $what);
    }

    /**
     * Verifica che $haystack contenga $needle.
     *
     * Su testi generati (XML di una richiesta, corpo di una risposta) il
     * confronto per uguaglianza fallirebbe per ogni spazio o attributo in più,
     * senza che nulla sia davvero rotto: si asserisce la parte che conta.
     */
    public static function contains(string $haystack, string $needle, string $what): void
    {
        if (strpos($haystack, $needle) !== false) {
            self::ok($what);

            return;
        }

        self::fail($what, sprintf('%s non presente', self::dump($needle)));
    }

    public static function notContains(string $haystack, string $needle, string $what): void
    {
        if (strpos($haystack, $needle) === false) {
            self::ok($what);

            return;
        }

        self::fail($what, sprintf('%s presente ma non atteso', self::dump($needle)));
    }

    /** Verifica che $fn sollevi $exceptionClass. */
    public static function throws(callable $fn, string $exceptionClass, string $what): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $exceptionClass) {
                self::ok($what);

                return;
            }

            self::fail($what, sprintf('attesa %s, ottenuta %s: %s', $exceptionClass, get_class($e), $e->getMessage()));

            return;
        }

        self::fail($what, 'nessuna eccezione sollevata');
    }

    private static function ok(string $what): void
    {
        self::$passed++;
        echo "  \033[32m✓\033[0m $what\n";
    }

    private static function fail(string $what, string $detail): void
    {
        self::$failed++;
        echo "  \033[31m✗\033[0m $what\n      $detail\n";
    }

    private static function dump($v): string
    {
        return is_string($v) ? "'$v'" : var_export($v, true);
    }
}

/** Config valida per i test, con http consentito. */
function testConfig(array $overrides = []): Config
{
    return new Config($overrides + [
        'base_url'   => 'http://nextcloud.internal',
        'public_url' => 'http://cloud.example.org',
        'allow_http' => true,
    ]);
}

// -----------------------------------------------------------------------------
T::group('Path — normalizzazione e traversal');

T::is(Path::normalize('Documenti/report.pdf'), 'Documenti/report.pdf', 'percorso semplice invariato');
T::is(Path::normalize('/Documenti//report.pdf/'), 'Documenti/report.pdf', 'slash ridondanti rimossi');
T::is(Path::normalize('./Documenti/./x'), 'Documenti/x', 'segmenti "." ignorati');
T::is(Path::normalize(''), '', 'radice = stringa vuota');

T::throws(static fn () => Path::normalize('../../etc/passwd'), NcInvalidPathException::class,
    'traversal rifiutata, non ripulita');
T::throws(static fn () => Path::normalize('a/../../b'), NcInvalidPathException::class,
    'traversal in mezzo al percorso rifiutata');
T::throws(static fn () => Path::normalize("a\0b"), NcInvalidPathException::class,
    'byte nullo rifiutato');
T::throws(static fn () => Path::normalize('C:\\Users\\x'), NcInvalidPathException::class,
    'percorso Windows rifiutato');

// -----------------------------------------------------------------------------
T::group('Path — codifica per URL (nomi difficili)');

T::is(Path::encode('Documenti/report finale.pdf'), 'Documenti/report%20finale.pdf',
    'spazio come %20 e non "+"');
T::is(Path::encode('a/report (v2) #finale.pdf'), 'a/report%20%28v2%29%20%23finale.pdf',
    'parentesi e cancelletto codificati');
T::is(Path::encode('a/c++.txt'), 'a/c%2B%2B.txt',
    'il "+" letterale resta un "+" codificato');
T::is(Path::encode('Cartella/àèìòù.txt'), 'Cartella/%C3%A0%C3%A8%C3%AC%C3%B2%C3%B9.txt',
    'accenti in UTF-8');
T::is(Path::encode('文件/测试.txt'), '%E6%96%87%E4%BB%B6/%E6%B5%8B%E8%AF%95.txt',
    'caratteri CJK');
T::is(Path::encode('a/b?c&d=e.txt'), 'a/b%3Fc%26d%3De.txt',
    'caratteri riservati di query codificati');
T::is(substr_count(Path::encode('a/b/c'), '/'), 2, 'gli slash non vengono codificati');

// -----------------------------------------------------------------------------
T::group('Path — href e nomi');

T::is(Path::basenameFromHref('/remote.php/dav/files/u/Doc/report%20finale.pdf'), 'report finale.pdf',
    'nome decodificato dall\'href');
T::is(Path::basenameFromHref('/remote.php/dav/files/u/Cartella/'), 'Cartella',
    'slash finale ignorato per le collection');
T::is(Path::basenameFromHref('http://h/remote.php/dav/files/u/a%2Bb.txt'), 'a+b.txt',
    '"%2B" torna "+" (simmetrico a encode)');

T::true(Path::hrefMatches('/dav/files/u/Doc/', '/dav/files/u/Doc'),
    'href uguali a meno dello slash finale');
T::true(Path::hrefMatches('http://h/dav/files/u/Do%20c', '/dav/files/u/Do c'),
    'href uguali a meno di host e codifica');
T::false(Path::hrefMatches('/dav/files/u/Doc', '/dav/files/u/Doc2'),
    'href diversi non collidono');

T::is(Path::parent('a/b/c.txt'), 'a/b', 'cartella contenitrice');
T::is(Path::parent('c.txt'), '', 'file in radice non ha contenitore');
T::is(Path::join('a/', '/b', '', 'c'), 'a/b/c', 'join normalizza gli slash');

// -----------------------------------------------------------------------------
T::group('Path — slug per nome file (l\'UID non si tocca)');

$uid = 'abc-123@example.org';
T::is(Path::slugForFilename($uid), 'abc-123-example.org', 'caratteri non sicuri sostituiti');
T::is(Path::slugForFilename('a/../../b'), 'a-.-.-b', 'sequenze di punti ridotte: nessun ".." nel nome');
T::is(Path::slugForFilename('..'), 'item', 'solo punti: nome di ripiego');
T::is(strlen(Path::slugForFilename(str_repeat('x', 400))) <= 120, true, 'slug troncato');
T::is(
    Path::slugForFilename(str_repeat('a', 400)) === Path::slugForFilename(str_repeat('b', 400)),
    false,
    'due UID lunghi diversi producono slug diversi (hash di coda)'
);

// -----------------------------------------------------------------------------
T::group('Config — validazione');

T::throws(static fn () => new Config([]), NcConfigException::class, 'base_url obbligatoria');
T::throws(
    static fn () => new Config(['base_url' => 'http://nc.example.org']),
    NcConfigException::class,
    'http rifiutato senza allow_http'
);
T::throws(
    static fn () => new Config(['base_url' => 'nextcloud.example.org']),
    NcConfigException::class,
    'URL senza schema rifiutato'
);
// `prefs` e' stata rimossa: si comportava come `as_is`, perche' lo username
// scelto dall'utente vince in ogni modalita'. Un'istanza che la dichiara ancora
// non deve rompersi all'avvio.
$c = testConfig(['username_mapping' => 'prefs']);
T::is($c->usernameMapping(), Config::MAPPING_AS_IS, 'username_mapping=prefs accettata e letta come as_is');

T::throws(
    static fn () => testConfig(['username_mapping' => 'fantasia']),
    NcConfigException::class,
    'username_mapping sconosciuto rifiutato'
);

// `auth_provider` non esiste più. Una configurazione che lo dichiara ancora —
// con qualunque valore — non deve impedire l'avvio: la chiave viene ignorata.
$c = testConfig(['auth_provider' => 'session']);
T::true($c instanceof Config, 'auth_provider residuo ignorato, non rifiutato');
T::throws(
    static fn () => testConfig(['username_mapping' => 'nope']),
    NcConfigException::class,
    'username_mapping sconosciuto rifiutato'
);

$c = new Config(['base_url' => 'https://nc.example.org/', 'public_url' => '']);
T::is($c->baseUrl(), 'https://nc.example.org', 'slash finale rimosso');
T::is($c->publicUrl(), 'https://nc.example.org', 'public_url vuota = base_url');

$c = testConfig();
T::is($c->baseOrigin(), 'http://nextcloud.internal', 'origin di base');
T::is($c->publicOrigin(), 'http://cloud.example.org', 'origin pubblico');
T::is(Config::originOf('https://h.example.org:8443/x/y'), 'https://h.example.org:8443',
    'origin include la porta');
T::is(
    $c->webdavRoot('mario rossi'),
    'http://nextcloud.internal/remote.php/dav/files/mario%20rossi',
    'username codificato nella radice WebDAV'
);

// La credenziale è la app-password e basta. La password della posta non può
// funzionare dove i due sistemi hanno credenziali diverse — il caso normale, e
// l'unico possibile con la 2FA — e provarla costava un login rifiutato per ogni
// utente più un marcatore permanente. Deciso il 2026-10-09, i due provider
// alternativi rimossi il 2026-10-14.

// -----------------------------------------------------------------------------

/**
 * Copia verificabile di its_nextcloud::brandLink().
 *
 * La classe del plugin estende rcube_plugin e non si carica senza Roundcube;
 * la regola pero' e' piccola e va provata. Se cambia di la', cambia qui: i due
 * elenchi di chiavi devono restare identici.
 */
function its_nextcloud_brand_link(array $skinLogo): string
{
    foreach (['elastic:[link]', '*:[link]', '[link]'] as $key) {
        if (!empty($skinLogo[$key]) && is_string($skinLogo[$key])) {
            return $skinLogo[$key];
        }
    }

    return '';
}

// -----------------------------------------------------------------------------
T::group('Branding — collegamento al sito dalla configurazione del logo');

// Il collegamento sotto il modulo di accesso e quello del logo sono la stessa
// cosa: averne due configurabili separatamente vuol dire vederli divergere.
T::is(its_nextcloud_brand_link(['[link]' => 'https://esempio.org/']), 'https://esempio.org/',
    'chiave generica');
T::is(its_nextcloud_brand_link(['elastic:[link]' => 'https://skin.example/', '[link]' => 'https://generica.example/']),
    'https://skin.example/', 'la chiave piu specifica vince, come fa Roundcube');
T::is(its_nextcloud_brand_link([]), '', 'niente logo configurato: nessun collegamento');
T::is(its_nextcloud_brand_link(['[link]' => '']), '', 'valore vuoto: nessun collegamento');

T::group('Config — cartella d\'archivio');

// Senza configurazione vale il default del plugin: è la cartella in cui finisce
// tutto quello che si salva senza scegliere, quindi non può essere vuota — la
// radice della home non è un archivio.
$c = new Config(['base_url' => 'https://nc.example.org']);
T::is($c->uploadDir(), Config::DEFAULT_UPLOAD_DIR, 'default usato quando upload_dir manca');
T::is($c->uploadDir() !== '', true, 'il default non è la radice');

// Più livelli: li crea chi ci scrive, e devono sopravvivere alla
// normalizzazione invece di essere appiattiti.
$c = new Config(['base_url' => 'https://nc.example.org', 'upload_dir' => 'Email/Allegati']);
T::is($c->uploadDir(), 'Email/Allegati', 'percorso a più livelli conservato');

// Gli slash ai bordi sono rumore di configurazione, non parte del percorso.
$c = new Config(['base_url' => 'https://nc.example.org', 'upload_dir' => '/Email/Allegati/']);
T::is($c->uploadDir(), 'Email/Allegati', 'slash ai bordi rimossi');

// -----------------------------------------------------------------------------
T::group('Config — riscrittura URL');

$c = testConfig();
T::is(
    $c->toPublicUrl('http://nextcloud.internal/s/AbCd123'),
    'http://cloud.example.org/s/AbCd123',
    'link con origin interno riscritto su public_url'
);
T::is(
    $c->toPublicUrl('http://cloud.example.org/s/AbCd123'),
    'http://cloud.example.org/s/AbCd123',
    'link già pubblico invariato'
);
T::is(
    $c->toPublicUrl('http://terzo.example.net/s/x'),
    'http://terzo.example.net/s/x',
    'origin sconosciuto NON riscritto alla cieca'
);
T::false($c->isKnownOrigin('http://terzo.example.net/s/x'),
    'origin sconosciuto segnalato al chiamante');
T::true($c->isKnownOrigin('http://nextcloud.internal/s/x'), 'origin interno riconosciuto');

// Con base e public coincidenti la riscrittura è un no-op.
$same = new Config(['base_url' => 'https://nc.example.org', 'public_url' => 'https://nc.example.org']);
T::is($same->toPublicUrl('https://nc.example.org/s/x'), 'https://nc.example.org/s/x',
    'nessuna riscrittura quando i due URL coincidono');

// -----------------------------------------------------------------------------
T::group('HttpClient — redazione dei segreti');

T::is(
    HttpClient::redactUrl('https://mario:segretissimo@nc.example.org/remote.php/dav'),
    'https://<redatto>@nc.example.org/remote.php/dav',
    'credenziali nell\'URL redatte'
);
T::is(
    HttpClient::redactUrl('https://nc.example.org/ocs/v2.php/cloud/user'),
    'https://nc.example.org/ocs/v2.php/cloud/user',
    'URL senza credenziali invariato'
);

$identity = new Identity('mario', 'segretissimo');
T::is((string) $identity, 'mario', '__toString non contiene il segreto');
T::is($identity->__debugInfo()['secret'], '<redatto>', 'var_dump non espone il segreto');
T::false(strpos(print_r($identity->__debugInfo(), true), 'segretissimo') !== false,
    'print_r su __debugInfo non contiene il segreto');

// L'origin viene verificato prima di inviare: nessuna credenziale verso host terzi.
$http = new HttpClient(testConfig(), $identity);
T::throws(
    static fn () => $http->request('GET', 'http://malevolo.example.net/steal'),
    \ITS\Nextcloud\NcException::class,
    'richiesta fuori origin rifiutata prima di partire'
);

// -----------------------------------------------------------------------------
T::group('HttpClient — costanti cURL usate');

// In un file con namespace una costante inesistente NON è un warning: PHP la
// cerca nel namespace corrente e solleva un Error fatale. Verificarle qui costa
// niente ed evita di scoprirlo solo quando quel ramo di codice viene eseguito
// (è già capitato con CURLOPT_INFILESIZE_LARGE, che libcurl ha e PHP no).
foreach ([
    'CURLOPT_URL', 'CURLOPT_CUSTOMREQUEST', 'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_TIMEOUT',
    'CURLOPT_FOLLOWLOCATION', 'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST',
    'CURLOPT_HTTP_VERSION', 'CURL_HTTP_VERSION_1_1', 'CURLOPT_HTTPAUTH', 'CURLAUTH_BASIC',
    'CURLOPT_USERPWD', 'CURLOPT_FILE', 'CURLOPT_RETURNTRANSFER', 'CURLOPT_HEADERFUNCTION',
    'CURLOPT_UPLOAD', 'CURLOPT_INFILE', 'CURLOPT_INFILESIZE', 'CURLOPT_POSTFIELDS',
    'CURLOPT_HTTPHEADER', 'CURLINFO_RESPONSE_CODE',
] as $constant) {
    T::true(defined($constant), "$constant definita");
}

T::false(defined('CURLOPT_INFILESIZE_LARGE'), 'CURLOPT_INFILESIZE_LARGE non esiste in PHP: non usarla');

// -----------------------------------------------------------------------------
T::group('Response — OCS');

$ok = new Response(200, [], json_encode([
    'ocs' => [
        'meta' => ['status' => 'ok', 'statuscode' => 200, 'message' => 'OK'],
        'data' => ['id' => '142', 'url' => 'http://nextcloud.internal/s/AbCd123', 'token' => 'AbCd123'],
    ],
]));
T::is($ok->ocsData()['id'], '142', 'statuscode 200 accettato (OCS v2)');

$okV1 = new Response(200, [], json_encode([
    'ocs' => ['meta' => ['statuscode' => 100], 'data' => ['id' => '7']],
]));
T::is($okV1->ocsData()['id'], '7', 'statuscode 100 accettato (OCS v1)');

$policy = new Response(200, [], json_encode([
    'ocs' => ['meta' => ['statuscode' => 403, 'message' => 'Password richiesta per i link pubblici'], 'data' => []],
]));
T::throws(static fn () => $policy->ocsData(), NcServerMessageException::class,
    'errore di policy solleva NcServerMessageException');

try {
    $policy->ocsData();
} catch (NcServerMessageException $e) {
    T::is($e->getServerMessage(), 'Password richiesta per i link pubblici',
        'il messaggio di Nextcloud viene propagato tale e quale');
}

T::throws(
    static fn () => (new Response(200, [], '<?xml version="1.0"?><ocs/>'))->ocsData(),
    NcProtocolException::class,
    'risposta XML dove serviva JSON segnalata (manca format=json)'
);

// -----------------------------------------------------------------------------
T::group('Response — Multi-Status 207');

$propfind = <<<'XML'
<?xml version="1.0"?>
<d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
  <d:response>
    <d:href>/remote.php/dav/files/u/Doc/</d:href>
    <d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop>
      <d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>
  <d:response>
    <d:href>/remote.php/dav/files/u/Doc/report%20finale.pdf</d:href>
    <d:propstat><d:prop>
        <d:getcontentlength>1234</d:getcontentlength>
        <d:getcontenttype>application/pdf</d:getcontenttype>
        <d:getetag>"abc"</d:getetag>
        <oc:permissions>RGDNVW</oc:permissions>
      </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
    <d:propstat><d:prop><d:quota-used-bytes/></d:prop>
      <d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>
  </d:response>
</d:multistatus>
XML;

$ms = (new Response(207, [], $propfind))->multiStatus();
T::is(count($ms), 2, 'due elementi <d:response>');
T::is($ms[0]['href'], '/remote.php/dav/files/u/Doc/', 'href della collection');
T::is(count($ms[1]['props']), 1, 'i propstat 404 sono ignorati, non sono errori');

$dav = $ms[1]['props'][0]->children('DAV:');
T::is((string) $dav->getcontentlength, '1234', 'dimensione letta');
T::is((string) $dav->getcontenttype, 'application/pdf', 'mime letto');

// La collection stessa va scartata confrontando l'href, non per posizione.
T::true(Path::hrefMatches($ms[0]['href'], '/remote.php/dav/files/u/Doc'),
    'la collection richiesta è riconoscibile dall\'href');

// Un multistatus vuoto è una risposta valida senza risultati, non un errore:
// vedi il gruppo dedicato più sotto. Questo test asseriva il contrario e la
// verifica su Nextcloud reale lo ha smentito.
T::is(
    (new Response(207, [], '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"/>'))->multiStatus(),
    [],
    'multistatus senza response: nessun risultato, non un errore'
);

$etag = new Response(201, ['etag' => 'W/"xyz"'], '');
T::is($etag->etag(), 'xyz', 'ETag weak normalizzato');

$sabre = new Response(403, [], '<?xml version="1.0"?><d:error xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns">'
    . '<s:message>Permission denied</s:message></d:error>');
T::is($sabre->sabreMessage(), 'Permission denied', 'messaggio SabreDAV estratto');

// -----------------------------------------------------------------------------
T::group('OcsClient — riuso dei link (no duplicati)');

$ocs = new OcsClient(testConfig(), new HttpClient(testConfig(), $identity));

$existing = [
    'id'           => '142',
    'permissions'  => 1,
    'has_password' => false,
    'expiration'   => '2026-09-30',
];

T::is($ocs->changesFor($existing, ['permissions' => 1, 'expireDate' => '2026-09-30']), [],
    'parametri identici: nessuna modifica, si riusa il link');

T::is(
    array_keys($ocs->changesFor($existing, ['permissions' => 3, 'expireDate' => '2026-09-30'])),
    ['permissions'],
    'permessi diversi: si aggiorna solo quel campo');

// NR: Nextcloud restituisce i link pubblici con il bit PERM_SHARE (16) aggiunto
// da sé. Confrontando i valori grezzi, ogni chiamata sembrerebbe una modifica e
// il riuso non avverrebbe mai.
$withShareBit = ['id' => '1', 'permissions' => 17, 'has_password' => false, 'expiration' => '2026-09-30'];

T::is(
    $ocs->changesFor($withShareBit, ['permissions' => 1, 'expireDate' => '2026-09-30']),
    [],
    'permissions 1 contro 17 restituito dal server: nessuna modifica'
);
T::is(
    array_keys($ocs->changesFor($withShareBit, ['permissions' => 3, 'expireDate' => '2026-09-30'])),
    ['permissions'],
    'una differenza reale viene comunque rilevata anche con il bit share'
);
T::is(OcsClient::comparablePermissions(17), 1, 'il bit share viene ignorato nel confronto');
T::is(OcsClient::comparablePermissions(31), 15, 'gli altri bit restano');

T::is(
    array_keys($ocs->changesFor($existing, ['expireDate' => '2026-12-31'])),
    ['expireDate'],
    'scadenza diversa: si aggiorna solo quel campo');

T::is(
    array_keys($ocs->changesFor($existing, ['password' => 'nuova', 'expireDate' => '2026-09-30'])),
    ['password'],
    'password fornita: si imposta');

T::is($ocs->changesFor($existing, ['password' => '', 'expireDate' => '2026-09-30']), [],
    'password vuota su link senza password: nessuna modifica inutile');

T::is(
    array_keys($ocs->changesFor(['id' => '1', 'permissions' => 1, 'has_password' => true, 'expiration' => null],
        ['password' => '', 'expireDate' => ''])),
    ['password'],
    'password vuota su link protetto: la rimuove');

// -----------------------------------------------------------------------------
T::group('OcsClient::parsePublicLinks — un file può avere più di un link');

// Risposta OCS letterale (ridotta ai campi che contano): due link pubblici
// sullo stesso file — il caso che prima di questa correzione si perdeva, più
// un condiviso con un utente (share_type 0) che non deve comparire.
$multiShareResponse = [
    [
        'id' => '10', 'share_type' => 3, 'path' => '/Templates credits.md',
        'permissions' => 1, 'url' => 'http://nextcloud.internal/s/aaa',
        'share_with' => null, 'expiration' => null, 'item_type' => 'file',
    ],
    [
        'id' => '11', 'share_type' => 3, 'path' => '/Templates credits.md',
        'permissions' => 17, 'url' => 'http://nextcloud.internal/s/bbb',
        'share_with' => 'x', 'expiration' => '2026-12-31 00:00:00', 'item_type' => 'file',
    ],
    [
        'id' => '12', 'share_type' => 0, 'path' => '/Templates credits.md',
        'permissions' => 31, 'share_with' => 'alice', 'item_type' => 'file',
    ],
];

$parsed = $ocs->parsePublicLinks($multiShareResponse);

T::is(count($parsed), 2, 'due link pubblici estratti, il condiviso con un utente escluso');
T::is($parsed[0]['id'], '10', 'primo link nell\'ordine di risposta del server');
T::is($parsed[1]['id'], '11', 'secondo link, non scartato');
T::false($parsed[0]['has_password'], 'primo link: senza password (share_with vuoto)');
T::true($parsed[1]['has_password'], 'secondo link: protetto (share_with valorizzato)');
T::is($parsed[1]['expiration'], '2026-12-31', 'scadenza del secondo link letta correttamente');

T::is($ocs->parsePublicLinks([]), [], 'risposta vuota: nessun link, non un errore');

$oneShareOnly = $ocs->parsePublicLinks([['share_type' => 3]]);
T::is(count($oneShareOnly), 1, 'uno share con solo share_type non fa fallire il parsing');
T::is($oneShareOnly[0]['id'], '', 'id mancante normalizzato a stringa vuota, non a un errore');
T::is($oneShareOnly[0]['url'], '', 'url mancante normalizzato a stringa vuota');

// findPublicLink()/publicLinks() fanno la chiamata HTTP e restano fuori dalla
// portata dei test unitari (OcsClient e HttpClient sono `final`, senza un
// punto di iniezione per una risposta finta): li copre la suite live. Qui si
// verifica solo che l'implementazione dichiarata — "il primo elemento di
// parsePublicLinks()" — sia coerente con quanto appena provato sopra.
T::is($parsed[0], $ocs->parsePublicLinks($multiShareResponse)[0],
    'parsePublicLinks() è deterministica: stessa risposta, stesso primo elemento');

// -----------------------------------------------------------------------------
T::group('OcsClient::pickShare — quale link riusare, quando l\'utente ne sceglie uno');

T::is(OcsClient::pickShare($parsed, '11')['id'], '11', 'id indicato e presente: quello scelto');
T::is(OcsClient::pickShare($parsed, '10')['id'], '10', 'anche il primo, se è quello scelto esplicitamente');
T::is(OcsClient::pickShare($parsed, null)['id'], '10', 'nessuna preferenza: il primo, comportamento di sempre');
T::is(OcsClient::pickShare($parsed, '')['id'], '10', 'preferenza vuota: equivale a nessuna preferenza');
T::is(OcsClient::pickShare($parsed, '999')['id'], '10',
    'id non fra i link attuali (eliminato nel frattempo, altrove): si ricade sul primo, non un errore');
T::is(OcsClient::pickShare([], '10'), null, 'nessun link: null qualunque sia la preferenza');
T::is(OcsClient::pickShare([], null), null, 'nessun link, nessuna preferenza: null');

// -----------------------------------------------------------------------------
T::group('OcsClient::pickReusable — un link protetto non si riusa senza password nuova (#17)');

// La password di un link non è leggibile: riusarlo senza impostarne una nuova
// mette nel messaggio un URL che il destinatario non può aprire.
$open1 = ['id' => '1', 'has_password' => false];
$prot1 = ['id' => '2', 'has_password' => true];
$open3 = ['id' => '3', 'has_password' => false];

$r = OcsClient::pickReusable([$open1], null, false);
T::is([$r['share']['id'], $r['skippedProtected']], ['1', false], 'link aperto, nessuna password: si riusa, come prima');

$r = OcsClient::pickReusable([$prot1], null, false);
T::is([$r['share'], $r['skippedProtected']], [null, true],
    'unico link protetto, nessuna password: non si riusa (si creerà un link nuovo)');

$r = OcsClient::pickReusable([$prot1], null, true);
T::is([$r['share']['id'], $r['skippedProtected']], ['2', false],
    'unico link protetto, password nuova fornita: si riusa e gli si imposta la password');

$r = OcsClient::pickReusable([$prot1, $open3], null, false);
T::is([$r['share']['id'], $r['skippedProtected']], ['3', true],
    'il primo è protetto ma ce n\'è uno aperto: si riusa quello aperto');

$r = OcsClient::pickReusable([$prot1, $open3], '2', false);
T::is([$r['share']['id'], $r['skippedProtected']], ['3', true],
    'scelto esplicitamente un link protetto senza password: ricade su quello aperto');

$r = OcsClient::pickReusable([$prot1, $open3], '2', true);
T::is($r['share']['id'], '2', 'scelto un link protetto, con password nuova: quello scelto');

$r = OcsClient::pickReusable([$open1, $prot1], '3', false);
T::is($r['share']['id'], '1', 'id non più presente: il primo riusabile, come pickShare');

T::is(OcsClient::pickReusable([], null, false), ['share' => null, 'skippedProtected' => false],
    'nessun link: nulla da riusare e nulla di scartato');

// -----------------------------------------------------------------------------
T::group('SharePolicy — lettura delle capabilities');

require_once __DIR__ . '/../lib/SharePolicy.php';

use ITS\Nextcloud\SharePolicy;

/** Capabilities nella forma restituita da /ocs/v2.php/cloud/capabilities. */
$caps = static function (array $public = [], array $extra = []): array {
    return array_merge([
        'files_sharing' => ['api_enabled' => true, 'public' => $public],
    ], $extra);
};

// Istanza permissiva, come quella di sviluppo misurata sul campo.
$p = new SharePolicy($caps([
    'enabled'        => true,
    'upload'         => true,
    'multiple_links' => true,
    'password'       => ['enforced' => false, 'askForOptionalPassword' => false],
    'expire_date'    => ['enabled' => false, 'days' => null, 'enforced' => null],
], ['password_policy' => ['minLength' => 10]]));

T::true($p->linksEnabled(), 'link pubblici abilitati');
T::false($p->passwordEnforced(), 'password non obbligatoria');
T::false($p->expireEnabled(), 'nessuna scadenza predefinita');
T::is($p->expireDays(), null, 'days null normalizzato a null');
T::false($p->expireEnforced(), 'enforced senza days non è applicabile');
T::is($p->passwordMinLength(), 10, 'minLength letto da password_policy');
T::is($p->validate(null, null), [], 'nessun vincolo: qualunque scelta va bene');
T::is($p->validate('corta', null), ['password_too_short'], 'password sotto minLength rifiutata');

// API di condivisione spenta: nessun link, qualunque cosa dica public.enabled.
$p = new SharePolicy(['files_sharing' => ['api_enabled' => false, 'public' => ['enabled' => true]]]);
T::false($p->linksEnabled(), 'api_enabled false vince su public.enabled');
T::is($p->validate(null, null), ['links_disabled'], 'validate segnala subito i link disabilitati');

// Password obbligatoria.
$p = new SharePolicy($caps(['enabled' => true, 'password' => ['enforced' => true]]));
T::true($p->passwordEnforced(), 'password obbligatoria rilevata');
T::is($p->validate(null, null), ['password_required'], 'password mancante rifiutata');
T::is($p->validate('', null), ['password_required'], 'password vuota equivale a mancante');
T::is($p->validate('abbastanza-lunga', null), [], 'password fornita: accettata');

// Scadenza imposta a 7 giorni.
$p = new SharePolicy($caps([
    'enabled'     => true,
    'expire_date' => ['enabled' => true, 'days' => 7, 'enforced' => true],
]));
T::true($p->expireEnabled(), 'scadenza abilitata');
T::true($p->expireEnforced(), 'scadenza imposta');
T::is($p->expireDays(), 7, 'giorni letti');
T::is($p->maxExpireDays(), 7, 'massimo = giorni imposti');
T::is($p->validate(null, null), ['expire_required'], 'scadenza obbligatoria: mancante rifiutata');
T::is($p->validate(null, 30), ['expire_too_far'], 'scadenza oltre il massimo rifiutata');
T::is($p->validate(null, 3), [], 'scadenza entro il massimo accettata');

// La policy del server ha la precedenza sul default locale.
T::is($p->suggestedExpireDays(30), 7, 'default locale 30 ridotto al massimo imposto 7');
T::is($p->suggestedExpireDays(3), 3, 'default locale più stretto del massimo: si mantiene');
T::is($p->suggestedExpireDays(0), 7, 'senza default locale si usa quello del server');

// Scadenza predefinita ma non imposta: si propone, non si obbliga.
$p = new SharePolicy($caps([
    'enabled'     => true,
    'expire_date' => ['enabled' => true, 'days' => 14, 'enforced' => false],
]));
T::is($p->suggestedExpireDays(30), 14, 'predefinita del server preferita al default locale');
T::is($p->maxExpireDays(), null, 'senza enforced non c\'è massimo');
T::is($p->validate(null, 365), [], 'senza enforced una scadenza lunga è ammessa');

// Nessuna policy sulla scadenza: vale il default locale.
$p = new SharePolicy($caps(['enabled' => true]));
T::is($p->suggestedExpireDays(30), 30, 'senza policy si usa il default locale');
T::is($p->suggestedExpireDays(0), null, 'default locale 0 = nessuna scadenza proposta');

// Flag in forma di stringa: "false" non deve diventare true.
$p = new SharePolicy($caps(['enabled' => '1', 'password' => ['enforced' => 'false']]));
T::true($p->linksEnabled(), 'stringa "1" letta come true');
T::false($p->passwordEnforced(), 'stringa "false" letta come false, non come true');

$p = new SharePolicy($caps(['enabled' => 0]));
T::false($p->linksEnabled(), 'intero 0 letto come false');

// days come stringa, e 0 equivalente ad assente.
$p = new SharePolicy($caps(['enabled' => true, 'expire_date' => ['enabled' => true, 'days' => '5']]));
T::is($p->expireDays(), 5, 'days come stringa normalizzato a int');

$p = new SharePolicy($caps(['enabled' => true, 'expire_date' => ['enabled' => true, 'days' => 0]]));
T::is($p->expireDays(), null, 'days 0 trattato come non specificato');

// Capabilities vuote o malformate non devono far esplodere nulla.
$p = new SharePolicy([]);
T::false($p->linksEnabled(), 'capabilities vuote: nessun link');
$p = new SharePolicy(['files_sharing' => ['public' => 'non-un-array']]);
T::false($p->linksEnabled(), 'public non-array: nessun link, nessun errore');

T::true(SharePolicy::permissive()->linksEnabled(), 'policy permissiva consente i link');

// array_key_exists e non isset: `expire_max_days` è legittimamente null quando
// il server non impone un massimo, e isset() su null è false.
$array = (new SharePolicy($caps(['enabled' => true])))->toArray();

foreach (['links_enabled', 'password_enforced', 'password_min', 'expire_enabled',
          'expire_days', 'expire_enforced', 'expire_max_days', 'upload_allowed',
          'multiple_links'] as $key) {
    T::true(array_key_exists($key, $array), "toArray espone '$key'");
}

T::is($array['expire_max_days'], null, 'expire_max_days è null quando non c\'è massimo');

// -----------------------------------------------------------------------------
T::group('SharePolicy — regole della password, dal contesto giusto');

// Forma reale delle capabilities di password_policy 5.0.0 (Nextcloud 33),
// misurata sull'istanza: `policies` per contesto, le chiavi in cima deprecate,
// e `api` con gli URL degli endpoint.
$policy = static function (array $blocco): array {
    return ['files_sharing' => ['api_enabled' => true, 'public' => ['enabled' => true]],
            'password_policy' => $blocco];
};

$regoleAccount = [
    'minLength'                => 10,
    'enforceHaveIBeenPwned'    => true,
    'enforceNonCommonPassword' => true,
    'enforceNumericCharacters' => false,
    'enforceSpecialCharacters' => false,
    'enforceUpperLowerCase'    => false,
];

$regoleSharing = [
    'minLength'                => 14,
    'enforceHaveIBeenPwned'    => false,
    'enforceNonCommonPassword' => false,
    'enforceNumericCharacters' => true,
    'enforceSpecialCharacters' => true,
    'enforceUpperLowerCase'    => true,
];

// 1. Con entrambi i contesti vince `sharing`: è quello con cui il server valida
//    la password di un LINK. Prendere `account` mostrerebbe un vincolo diverso
//    da quello applicato.
$p = new SharePolicy($policy([
    'policies'  => ['account' => $regoleAccount, 'sharing' => $regoleSharing],
    'minLength' => 10,
]));
T::is($p->passwordMinLength(), 14, 'minLength dal contesto sharing, non da account');
T::is($p->passwordPolicySource(), 'sharing', 'sorgente dichiarata: sharing');
T::is($p->passwordRules(), ['upper_lower', 'numeric', 'special'], 'regole del contesto sharing, nell\'ordine di presentazione');

// 2. `policies.sharing` assente: è il caso dell'istanza di prova, dove il
//    server valida comunque i link. Ripiego su `account`, non sulle chiavi
//    deprecate.
$p = new SharePolicy($policy([
    'policies'  => ['account' => $regoleAccount],
    'minLength' => 10,
]));
T::is($p->passwordPolicySource(), 'account', 'senza sharing si usa account');
T::is($p->passwordMinLength(), 10, 'minLength di account');
T::is($p->passwordRules(), ['non_common', 'breached'], 'enforceHaveIBeenPwned rilevata: esiste solo dentro policies');

// 3. Istanza con password_policy anteriore alla 31: solo le chiavi in cima.
$p = new SharePolicy($policy([
    'minLength'                => 8,
    'enforceNonCommonPassword' => true,
    'enforceNumericCharacters' => true,
]));
T::is($p->passwordPolicySource(), 'legacy', 'senza policies si leggono le chiavi in cima');
T::is($p->passwordMinLength(), 8, 'minLength dalle chiavi in cima');
T::is($p->passwordRules(), ['numeric', 'non_common'], 'regole dalle chiavi in cima');

// 4. App assente: nessun vincolo e nessun errore.
$p = new SharePolicy(['files_sharing' => ['api_enabled' => true, 'public' => ['enabled' => true]]]);
T::is($p->passwordPolicySource(), 'none', 'senza password_policy la sorgente è none');
T::is($p->passwordMinLength(), 0, 'nessun minimo');
T::is($p->passwordRules(), [], 'nessuna regola');
T::false($p->passwordApiAvailable(), 'nessun endpoint da offrire');

// 5. Il bottone "Genera" si offre solo con ENTRAMBI gli endpoint dichiarati:
//    con uno solo, metà della funzione non funzionerebbe.
$p = new SharePolicy($policy(['api' => ['generate' => 'https://nc/g', 'validate' => 'https://nc/v']]));
T::true($p->passwordApiAvailable(), 'api dichiarata: generazione disponibile');

$p = new SharePolicy($policy(['api' => ['generate' => 'https://nc/g']]));
T::false($p->passwordApiAvailable(), 'un solo endpoint: non si offre la generazione');

// 6. Flag come stringhe, che alcune versioni restituiscono.
$p = new SharePolicy($policy(['policies' => ['sharing' => [
    'minLength'                => '12',
    'enforceNumericCharacters' => 'true',
    'enforceSpecialCharacters' => 'false',
]]]));
T::is($p->passwordMinLength(), 12, 'minLength come stringa normalizzato');
T::is($p->passwordRules(), ['numeric'], 'stringa "false" non diventa una regola attiva');

// 7. `policies` malformato non deve far esplodere nulla.
$p = new SharePolicy($policy(['policies' => 'non-un-array', 'minLength' => 9]));
T::is($p->passwordPolicySource(), 'legacy', 'policies non-array: si ripiega sulle chiavi in cima');
T::is($p->passwordMinLength(), 9, 'minLength letto comunque');

// 8. La lunghezza si misura in BYTE, come fa il server: `LengthValidator`
//    dell'app password_policy usa strlen() mentre il suo messaggio dice
//    "characters". Provato sull'istanza: `àèìòù`, cinque caratteri e dieci
//    byte, passa con un minimo di dieci. Misurare in caratteri qui
//    rifiuterebbe una password che Nextcloud accetta.
$p = new SharePolicy($policy(['policies' => ['sharing' => ['minLength' => 10]]]));
T::is($p->validate('àèìòù', null), [],
    'cinque caratteri accentati = dieci byte: accettati, come li conta il server');
T::is($p->validate('àèìò', null), ['password_too_short'],
    'quattro caratteri accentati = otto byte: sotto il minimo');
T::is($p->validate('novebyte1', null), ['password_too_short'],
    'nove byte ASCII: sotto il minimo');

// 9. La UI riceve le regole e la disponibilità del generatore.
$array = (new SharePolicy($policy([
    'policies' => ['sharing' => $regoleSharing],
    'api'      => ['generate' => 'https://nc/g', 'validate' => 'https://nc/v'],
])))->toArray();
T::is($array['password_rules'], ['upper_lower', 'numeric', 'special'], 'toArray espone le regole attive');
T::true($array['password_generate'], 'toArray espone la disponibilità del generatore');
T::is($array['password_min'], 14, 'toArray espone il minimo del contesto giusto');

// -----------------------------------------------------------------------------
T::group('Credentials — derivazione dello username');

// Finto rcmail: preferenze coerenti fra config->get e user->save_prefs, e una
// "cifratura" reversibile che permette di verificare il round-trip senza
// dipendere da des_key.
final class FakeRcmailUser
{
    public array $prefs = [];

    public function get_prefs(): array
    {
        return $this->prefs;
    }

    public function save_prefs(array $prefs): void
    {
        $this->prefs = $prefs;
    }
}

final class FakeRcmailConfig
{
    private FakeRcmailUser $user;

    public function __construct(FakeRcmailUser $user)
    {
        $this->user = $user;
    }

    public function get(string $key, $default = null)
    {
        $value = $this->user->prefs[$key] ?? null;

        return ($value === null || $value === false) ? $default : $value;
    }

    public function set_user_prefs(array $prefs): void
    {
        $this->user->prefs = $prefs;
    }
}

final class FakeRcmail
{
    public FakeRcmailUser $user;
    public FakeRcmailConfig $config;
    private string $username;
    private ?string $sessionPassword;

    public function __construct(string $username, ?string $sessionPassword = null)
    {
        $this->user            = new FakeRcmailUser();
        $this->config          = new FakeRcmailConfig($this->user);
        $this->username        = $username;
        $this->sessionPassword = $sessionPassword;
    }

    public function get_user_name(): string
    {
        return $this->username;
    }

    public function get_user_password()
    {
        return $this->sessionPassword;
    }

    /** Non è cifratura: è una trasformazione reversibile per i test. */
    public function encrypt(string $clear): string
    {
        return 'enc:' . base64_encode($clear);
    }

    public function decrypt(string $cipher)
    {
        if (strncmp($cipher, 'enc:', 4) !== 0) {
            return false;   // come rcube su valore non decifrabile
        }

        return base64_decode(substr($cipher, 4));
    }
}

require_once __DIR__ . '/../lib/Credentials.php';

use ITS\Nextcloud\Credentials;

$mk = static function (string $login, array $cfg = [], ?string $sessionPw = null): array {
    $rcmail = new FakeRcmail($login, $sessionPw);
    $config = new Config($cfg + [
        'base_url'   => 'http://nextcloud.internal',
        'allow_http' => true,
    ]);

    return [new Credentials($config, $rcmail), $rcmail];
};

[$cred] = $mk('mario.rossi@example.org', ['username_mapping' => 'strip_domain']);
T::is($cred->derivedUsername(), 'mario.rossi', 'strip_domain: local-part');

[$cred] = $mk('mario.rossi', ['username_mapping' => 'strip_domain']);
T::is($cred->derivedUsername(), 'mario.rossi', 'strip_domain senza @: invariato');

[$cred] = $mk('mario.rossi@example.org', ['username_mapping' => 'as_is']);
T::is($cred->derivedUsername(), 'mario.rossi@example.org', 'as_is: invariato');

// L'override vale in TUTTE le modalità: la derivazione è un default, non una
// regola da far rispettare.
foreach (['strip_domain', 'as_is'] as $mapping) {
    [$cred] = $mk('mario.rossi@example.org', ['username_mapping' => $mapping]);
    T::false($cred->hasUsernameOverride(), "$mapping: nessun override all'inizio");

    $cred->storeUsername('m.rossi');
    T::is($cred->ncUsername(), 'm.rossi', "$mapping: l'override ha la precedenza");
    T::true($cred->hasUsernameOverride(), "$mapping: override segnalato");

    $cred->storeUsername('');
    T::is($cred->ncUsername(), $cred->derivedUsername(), "$mapping: override vuoto torna al derivato");
}

// -----------------------------------------------------------------------------
T::group('Credentials — ciclo di vita della app-password');

// Senza app-password non c'è credenziale: la password della posta NON viene
// più usata, nemmeno quando c'è in sessione.
[$cred] = $mk('u@example.org', [], 'pw-di-sessione');
T::false($cred->isConfigured(), 'la password della posta non vale come credenziale Nextcloud');
T::throws(static fn () => $cred->resolve(), \ITS\Nextcloud\NcAuthException::class,
    'senza app-password: solleva NcAuthException');

// Round-trip di salvataggio e cancellazione.
[$cred, $rcmail] = $mk('u@example.org');
T::false($cred->hasStoredSecret(), 'nessun segreto salvato all\'inizio');
$cred->store('abc-def-ghi');
T::true($cred->hasStoredSecret(), 'segreto salvato');
T::is($cred->resolve()->secret(), 'abc-def-ghi', 'segreto recuperato correttamente');
T::is($cred->resolve()->username(), 'u', 'username derivato dall\'indirizzo');
T::false(
    strpos(json_encode($rcmail->user->prefs), 'abc-def-ghi') !== false,
    'il segreto NON è in chiaro nelle preferenze'
);
$cred->forget();
T::false($cred->hasStoredSecret(), 'forget() cancella il segreto');

T::throws(static fn () => $cred->store('   '), \ITS\Nextcloud\NcAuthException::class,
    'app-password vuota rifiutata');

// des_key ruotata: il segreto non è più decifrabile e va rimosso, non riproposto.
[$cred, $rcmail] = $mk('u@example.org');
$rcmail->user->prefs['its_nextcloud_secret'] = 'valore-non-decifrabile';
T::false($cred->hasStoredSecret(), 'segreto non decifrabile trattato come assente');
T::false(
    isset($rcmail->user->prefs['its_nextcloud_secret'])
        && $rcmail->user->prefs['its_nextcloud_secret'] !== false,
    'segreto non decifrabile rimosso, così l\'utente può reinserirlo'
);

// -----------------------------------------------------------------------------
T::group('Credentials — nome di accesso e uid sono due valori');

// Il nome con cui si entra può non coincidere con l'uid (posta, alias, LDAP con
// uid interni): serve solo a dirlo, l'uid non sostituisce mai il nome.
T::true(Credentials::isAlias('g.verdi@example.org', 'Giovanni'), 'indirizzo di posta diverso dall\'uid');
T::false(Credentials::isAlias('giovanni', 'Giovanni'), 'solo maiuscole diverse: stesso accesso');
T::false(Credentials::isAlias('mario', ''), 'Nextcloud non ha restituito l\'uid: niente da dire');
T::false(Credentials::isAlias('  mario  ', 'mario'), 'spazi ai bordi ignorati');

[$cred] = $mk('j.doe@example.org');
$cred->storeUsername('jdoe');
T::is($cred->uid(), null, 'uid non ancora noto');
$cred->storeUid('00000000-1111-2222-3333-444444444444');
T::is($cred->uid(), '00000000-1111-2222-3333-444444444444', 'uid conservato a parte');
T::is($cred->ncUsername(), 'jdoe', 'il nome di accesso non cambia');
$cred->storeUsername('altro');
T::is($cred->uid(), null, 'l\'uid di un altro nome di accesso non vale');
$cred->storeUsername('jdoe');
$cred->store('nuova-app-password');
T::is($cred->uid(), null, 'una app-password nuova non eredita l\'uid');
$cred->useTransient('incollata', 'jdoe');
$cred->storeUid('00000000-1111-2222-3333-444444444444');
T::is($cred->uid(), null, 'con una credenziale incollata l\'uid non si conserva');

// Stato lasciato dalle versioni fino alla 1.0.2: l'uid scritto nel campo utente.
$legacy = static function (string $saved, ?string $rejected) use ($mk): array {
    [$cred, $rcmail] = $mk('j.doe@example.org');
    $rcmail->user->prefs['its_nextcloud_username'] = $saved;

    if ($rejected !== null) {
        $rcmail->user->prefs['its_nextcloud_rejected'] = ['at' => 1, 'login' => $rejected];
    }

    return [$cred, $rcmail];
};

foreach (['00000000-1111-2222-3333-444444444444', '00000000-11112222-33334444-55556666'] as $uuid) {
    [$cred] = $legacy($uuid, $uuid);
    T::is($cred->ncUsername(), 'j.doe', "uid adottato e rifiutato: si torna al nome derivato ($uuid)");
    T::false($cred->isRejected(), 'e lo stato «rifiutata» è azzerato');
    T::false($cred->hasUsernameOverride(), 'il campo utente torna vuoto');
}

[$cred] = $legacy('00000000-1111-2222-3333-444444444444', null);
T::is($cred->ncUsername(), '00000000-1111-2222-3333-444444444444', 'non rifiutato: non si tocca');
$cred->storeUsername('00000000-1111-2222-3333-444444444444'); // il modulo rimandato com'era
$cred->invalidate();
T::is($cred->ncUsername(), 'j.doe', 'rimandare il modulo senza modifiche non lo rende «scritto dall\'utente»');

[$cred] = $legacy('jsmith', 'jsmith');
T::is($cred->ncUsername(), 'jsmith', 'un nome che non è un UUID resta, anche se rifiutato');

[$cred] = $mk('j.doe@example.org');
$cred->storeUsername('00000000-1111-2222-3333-444444444444');
$cred->invalidate();
T::is($cred->ncUsername(), '00000000-1111-2222-3333-444444444444', 'un UUID scritto dall\'utente resta');

T::group('Testo d\'aiuto del campo «Utente Nextcloud»: istruzioni generali, senza nomi');

// Il testo spiega come funziona il campo; non deve contenere lo username ricavato
// (una variabile) né esempi con nomi di persona.
foreach (['it_IT', 'en_US'] as $lang) {
    $labels = [];
    $messages = [];
    include __DIR__ . '/../localization/' . $lang . '.inc';
    $help = (string) ($labels['nc_username_help'] ?? '');

    T::true($help !== '', "$lang: testo d'aiuto presente");
    T::true(strpos($help, '$') === false, "$lang: nessuna variabile nel testo (niente username ricavato)");
    T::true(!preg_match('/Giovanni|verdi|mario|rossi|alice|bob/i', $help), "$lang: nessun nome di persona d'esempio");
}

// -----------------------------------------------------------------------------
T::group('Credentials — credenziale assente vs rifiutata (difetto trovato sulla VM)');

// Nessuna credenziale disponibile: l'eccezione deve essere distinguibile da un
// rifiuto di Nextcloud. Sulla VM il messaggio mostrato era "Nextcloud ha
// rifiutato la credenziale" mentre nei log di Nextcloud non c'era alcun
// tentativo di accesso, perché non era partita nessuna richiesta: la diagnosi
// era stata mandata sulla strada sbagliata.
[$cred] = $mk('u@example.org');
T::throws(static fn () => $cred->resolve(), \ITS\Nextcloud\NcCredentialMissingException::class,
    'nessuna credenziale: solleva NcCredentialMissingException, non un generico 401');

// Deve restare catturabile come NcAuthException: tutti i punti che gestiscono il
// 401 non sono stati modificati e devono continuare a funzionare.
T::true(
    is_subclass_of(\ITS\Nextcloud\NcCredentialMissingException::class, \ITS\Nextcloud\NcAuthException::class),
    'e resta una NcAuthException: i gestori del 401 esistenti continuano a valere'
);

$missing = new \ITS\Nextcloud\NcCredentialMissingException('x');
$rejected = new \ITS\Nextcloud\NcAuthException('x');
T::false($missing->getLabelKey() === $rejected->getLabelKey(),
    'le due condizioni usano etichette diverse: all\'utente va detta una cosa diversa');

// Credenziale incollata e non salvata: la verifica deve poterla usare, altrimenti
// il flusso naturale (incolla, premi il pulsante che hai sotto) non funziona.
[$cred, $rcmail] = $mk('u@example.org');
$identity = $cred->useTransient('app-pw-incollata');
T::is($identity->secret(), 'app-pw-incollata', 'useTransient: usa il valore incollato');
T::is($identity->username(), 'u', 'useTransient: username derivato');
T::false($cred->hasStoredSecret(), 'useTransient NON salva: "Verifica" non scrive nelle preferenze');
T::false(
    strpos(json_encode($rcmail->user->prefs), 'app-pw-incollata') !== false,
    'e il valore incollato non finisce nelle preferenze in nessuna forma'
);

// Con anche lo username compilato ma non salvato, la prova deve riguardare
// quell'account: verificarne un altro darebbe un esito che non c'entra.
[$cred] = $mk('u@example.org', ['username_mapping' => 'strip_domain']);
T::is($cred->useTransient('app-pw', 'altro-utente')->username(), 'altro-utente',
    'useTransient: usa lo username compilato nel modulo');

T::throws(static fn () => $cred->useTransient('   '), \ITS\Nextcloud\NcCredentialMissingException::class,
    'useTransient con valore vuoto: nessuna verifica da fare');

// -----------------------------------------------------------------------------
T::group('Credentials — reazione al 401');

// Un 401 non prova che la app-password sia sbagliata: lo può essere lo username, o
// il 401 può essere transitorio. Cancellarla faceva perdere all'utente
// una credenziale valida. Si segna come rifiutata e non si riprova, per non
// arrivare al blocco per tentativi falliti di Nextcloud.
[$cred] = $mk('u@example.org');
$cred->store('app-pw');
$cred->invalidate();
T::true($cred->hasStoredSecret(), '401: la app-password NON viene cancellata');
T::true($cred->isRejected(), '401: risulta rifiutata');
T::true($cred->rejectedAt() !== null, '401: si sa quando');

// E l'identità già risolta non resta in giro per la richiesta corrente: il rifiuto
// si ferma subito, senza altre richieste verso Nextcloud.
[$cred] = $mk('u@example.org');
$cred->store('app-pw');
$cred->resolve();
$cred->invalidate();
T::throws(static fn () => $cred->resolve(), \ITS\Nextcloud\NcCredentialRejectedException::class,
    '401: dopo il rifiuto non si riprova con la stessa coppia');
T::throws(static fn () => $cred->resolve(), \ITS\Nextcloud\NcAuthException::class,
    'il rifiuto è anche un NcAuthException: chi gestisce il 401 non cambia');

// La causa più probabile: lo username sbagliato. Correggerlo basta, senza
// reinserire la app-password.
[$cred] = $mk('g.verdi@example.org', ['username_mapping' => 'strip_domain']);
$cred->store('app-pw');
$cred->invalidate();
T::true($cred->isRejected(), 'username derivato rifiutato');
$cred->storeUsername('Giovanni');
T::false($cred->isRejected(), 'cambiato lo username: si riprova da sé');
T::is($cred->resolve()->username(), 'Giovanni', 'la app-password salvata si usa con il nuovo username');

// Solo le maiuscole non sono un username diverso.
[$cred] = $mk('u@example.org');
$cred->store('app-pw');
$cred->storeUsername('Giovanni');
$cred->invalidate();
$cred->storeUsername('giovanni');
T::true($cred->isRejected(), 'stesso username a meno delle maiuscole: resta rifiutata');

// Una app-password nuova non eredita il rifiuto della vecchia.
[$cred] = $mk('u@example.org');
$cred->store('vecchia');
$cred->invalidate();
$cred->store('nuova');
T::false($cred->isRejected(), 'app-password nuova: rifiuto azzerato');
T::is($cred->resolve()->secret(), 'nuova', 'e si usa subito');

// «Dimentica» azzera tutto.
[$cred] = $mk('u@example.org');
$cred->store('app-pw');
$cred->invalidate();
$cred->forget();
T::false($cred->isRejected(), 'dimenticata: nessun rifiuto residuo');
T::false($cred->hasStoredSecret(), 'dimenticata: nessun segreto');

// «Verifica connessione» è il nuovo tentativo esplicito dell'utente.
[$cred] = $mk('u@example.org');
$cred->store('app-pw');
$cred->invalidate();
$cred->retryAfterRejection();
T::false($cred->isRejected(), 'verifica: si riprova con la credenziale salvata');
T::is($cred->resolve()->secret(), 'app-pw', 'verifica: è la stessa credenziale, non cancellata');

// Un 401 su una credenziale incollata e non salvata riguarda quel valore: non
// deve segnare come rifiutata quella in archivio.
[$cred] = $mk('u@example.org');
$cred->store('salvata-buona');
$cred->useTransient('incollata-sbagliata');
$cred->invalidate();
T::false($cred->isRejected(), 'credenziale incollata rifiutata: quella salvata non c\'entra');
T::true($cred->hasStoredSecret(), 'e non viene toccata');
$cred->retryAfterRejection();
T::false($cred->isRejected(), 'e il nuovo tentativo non altera la salvata');

// Senza app-password salvata resta il caso "mancante", non "rifiutata".
[$cred] = $mk('u@example.org');
$cred->invalidate();
T::throws(static fn () => $cred->resolve(), \ITS\Nextcloud\NcCredentialMissingException::class,
    'nessun segreto: «Serve una app-password», non «rifiutata»');

// -----------------------------------------------------------------------------
T::group('SharePolicy — la configurazione dell\'istanza vince');

/** Capabilities minime con la sezione public valorizzata. */
function caps(array $public, array $extra = []): array
{
    return ['files_sharing' => ['api_enabled' => true, 'public' => ['enabled' => true] + $public]] + $extra;
}

// Un solo link per oggetto: la scelta "crea nuovo" non va nemmeno offerta.
$single = new SharePolicy(caps(['multiple_links' => false]));
T::false($single->multipleLinks(), 'multiple_links=false rilevato');

$many = new SharePolicy(caps(['multiple_links' => true]));
T::true($many->multipleLinks(), 'multiple_links=true rilevato');

// Assente = consentito: è il default storico di Nextcloud, e negarlo
// toglierebbe una funzione dove è invece disponibile.
T::true((new SharePolicy(caps([])))->multipleLinks(), 'multiple_links assente: consentito');

// Il flag arriva anche come stringa.
T::false((new SharePolicy(caps(['multiple_links' => 'false'])))->multipleLinks(),
    'NR: "false" stringa non vale true');
T::false((new SharePolicy(caps(['multiple_links' => '0'])))->multipleLinks(), '"0" stringa vale false');

// Scrittura sui link pubblici: gate della casella "consenti modifica".
T::false((new SharePolicy(caps([])))->uploadAllowed(), 'upload assente: NON consentito');
T::true((new SharePolicy(caps(['upload' => true])))->uploadAllowed(), 'upload=true rilevato');
T::false((new SharePolicy(caps(['upload' => 'false'])))->uploadAllowed(), '"false" stringa non vale true');

// Scadenza imposta: deve risultare obbligatoria anche nella nostra UI.
$enforced = new SharePolicy(caps([
    'expire_date' => ['enabled' => true, 'days' => 7, 'enforced' => true],
]));

T::true($enforced->expireEnforced(), 'scadenza imposta rilevata');
T::is($enforced->maxExpireDays(), 7, 'massimo esposto alla UI');
T::is($enforced->validate(null, null), ['expire_required'],
    'senza scadenza la validazione fallisce, come farebbe il server');
T::is($enforced->validate(null, 30), ['expire_too_far'], 'oltre il massimo: rifiutata');
T::is($enforced->validate(null, 7), [], 'esattamente il massimo: accettata');
T::is($enforced->validate(null, 3), [], 'meno del massimo: accettata');

// `enforced` senza un numero di giorni non è applicabile: imporre una scadenza
// senza dire quale bloccherebbe l'utente senza via d'uscita.
$noDays = new SharePolicy(caps([
    'expire_date' => ['enabled' => true, 'enforced' => true],
]));

T::false($noDays->expireEnforced(), 'enforced senza days: non applicabile');
T::is($noDays->validate(null, null), [], 'e quindi non blocca');

// Password imposta dall'istanza.
$pw = new SharePolicy(caps(['password' => ['enforced' => true]], ['password_policy' => ['minLength' => 10]]));
T::true($pw->passwordEnforced(), 'password obbligatoria rilevata');
T::is($pw->passwordMinLength(), 10, 'lunghezza minima da password_policy');
T::is($pw->validate(null, null), ['password_required'], 'senza password: rifiutata');
T::is($pw->validate('corta', null), ['password_too_short'], 'password troppo corta: rifiutata');
T::is($pw->validate('abbastanza-lunga', null), [], 'password conforme: accettata');

// API di condivisione spenta: nessun link, qualunque cosa dica public.enabled.
$off = new SharePolicy(['files_sharing' => ['api_enabled' => false, 'public' => ['enabled' => true]]]);
T::false($off->linksEnabled(), 'api_enabled=false disabilita i link');
T::is($off->validate(null, null), ['links_disabled'], 'e la validazione lo dice');

// -----------------------------------------------------------------------------
T::group('Calendar — parsing PROPFIND (fixture dal corpo reale di Nextcloud)');

/**
 * I fixture di questa sezione sono la risposta LETTERALE di Nextcloud 32,
 * catturata su istanza reale e ripulita solo negli identificativi (alice =
 * utente corrente, bob = proprietario del condiviso).
 *
 * Non sono ricostruzioni: i difetti che questi test coprono passavano
 * inosservati proprio perché l'XML scritto a mano non riproduceva la struttura
 * reale — in particolare i namespace annidati e il prefisso `x1` generato dal
 * server per `owner-displayname`.
 */
function calendarFixture(string $collection, string $displayName, string $ownerUser, array $aces, string $comp = 'VEVENT'): string
{
    $aceXml = '';

    foreach ($aces as [$principal, $privilege]) {
        $aceXml .= '<d:ace><d:principal><d:href>/remote.php/dav/principals/users/'
            . $principal . '/</d:href></d:principal>'
            . '<d:grant><d:privilege><d:' . $privilege . '/></d:privilege></d:grant>'
            . '<d:protected/></d:ace>';
    }

    return '<?xml version="1.0"?>'
        . '<d:multistatus xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns"'
        . ' xmlns:cal="urn:ietf:params:xml:ns:caldav" xmlns:cs="http://calendarserver.org/ns/"'
        . ' xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">'
        . '<d:response>'
        . '<d:href>/remote.php/dav/calendars/alice/' . $collection . '/</d:href>'
        . '<d:propstat><d:prop>'
        . '<d:resourcetype><d:collection/><cal:calendar/></d:resourcetype>'
        . '<d:displayname>' . $displayName . '</d:displayname>'
        . '<d:owner><d:href>/remote.php/dav/principals/users/' . $ownerUser . '/</d:href></d:owner>'
        . '<d:acl>' . $aceXml . '</d:acl>'
        . '<cs:getctag>http://sabre.io/ns/sync/6</cs:getctag>'
        . '<cal:supported-calendar-component-set><cal:comp name="' . $comp . '"/></cal:supported-calendar-component-set>'
        // Il server serializza con un prefisso generato, non con quello richiesto.
        . '<x1:owner-displayname xmlns:x1="http://nextcloud.com/ns">' . $ownerUser . '</x1:owner-displayname>'
        . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>'
        // Le proprietà non disponibili tornano in un propstat 404 separato: è
        // normale e non va trattato come errore.
        . '<d:propstat><d:prop><nc:owner-displayname/></d:prop>'
        . '<d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>'
        . '</d:response></d:multistatus>';
}

$alicePrincipal = '/remote.php/dav/principals/users/alice/';

/** Primo (e unico) Calendar del fixture, o null. */
function parseFixture(string $body, string $principal = '/remote.php/dav/principals/users/alice/'): ?Calendar
{
    $items = (new Response(207, [], $body))->multiStatus();

    return Calendar::fromMultiStatusItem($items[0], $principal);
}

// Calendario personale: alice ha read + write.
$personal = parseFixture(calendarFixture('personal', 'Personale', 'alice', [
    ['alice', 'read'],
    ['alice/calendar-proxy-write', 'read'],
    ['alice/calendar-proxy-read', 'read'],
    ['alice', 'write'],
    ['alice/calendar-proxy-write', 'write'],
    ['alice/calendar-proxy-read', 'write-properties'],
]));

T::true($personal !== null, 'il calendario personale è riconosciuto');
T::is($personal->displayName(), 'Personale', 'displayname letto');
T::true($personal->isWritable(), 'personale: scrivibile (grant write per il principal)');
T::false($personal->isShared(), 'personale: non condiviso (owner == principal)');
T::is($personal->ctag(), 'http://sabre.io/ns/sync/6', 'getctag letto');
T::is($personal->ownerName(), 'alice', 'owner-displayname letto dal namespace .com (prefisso x1)');

// Condiviso in sola lettura: bob è proprietario, ad alice resta write-properties.
$sharedRo = parseFixture(calendarFixture('cond-ro_shared_by_bob', 'Progetti (bob)', 'bob', [
    ['bob', 'read'],
    ['bob', 'write'],
    ['bob/calendar-proxy-write', 'write'],
    ['alice', 'read'],
    ['alice', 'write-properties'],
]));

T::true($sharedRo !== null, 'il condiviso in sola lettura è riconosciuto');
T::true($sharedRo->isShared(), 'condiviso: rilevato dal confronto owner/principal');
T::is($sharedRo->ownerName(), 'bob', 'condiviso: nome del proprietario');
T::false($sharedRo->isWritable(), 'condiviso ro: NON scrivibile, write-properties non è scrittura');
T::is($sharedRo->label(), 'Progetti (bob)', 'etichetta: il proprietario non viene duplicato');

// Condiviso in scrittura.
$sharedRw = parseFixture(calendarFixture('cond-rw_shared_by_bob', 'Team', 'bob', [
    ['bob', 'read'],
    ['bob', 'write'],
    ['alice', 'read'],
    ['alice', 'write'],
]));

T::true($sharedRw->isWritable(), 'condiviso rw: scrivibile');
T::is($sharedRw->label(), 'Team (bob)', 'etichetta: proprietario aggiunto se assente dal nome');

// NR: l'ACE di un proxy del PROPRIETARIO non deve rendere scrivibile il
// calendario. Senza il confronto esatto sull'href, ogni condiviso in sola
// lettura risulterebbe scrivibile, perché un `grant write` per il proxy del
// proprietario è sempre presente.
$proxyOnly = parseFixture(calendarFixture('cond-proxy_shared_by_bob', 'Solo proxy', 'bob', [
    ['bob', 'write'],
    ['bob/calendar-proxy-write', 'write'],
    ['alice/calendar-proxy-write', 'write'],
    ['alice', 'read'],
]));

T::false($proxyOnly->isWritable(), 'NR: il grant write a un principal proxy non conta come scrittura');

// NR: l'attributo `name` di <cal:comp> è SENZA namespace, mentre il contesto
// ereditato da children() è CalDAV. Leggendolo con $comp['name'] si ottiene una
// stringa vuota — senza errore — e OGNI calendario viene scartato.
$vtodoOnly = parseFixture(calendarFixture('attivita', 'Attività', 'alice', [
    ['alice', 'write'],
], 'VTODO'));

T::true($vtodoOnly === null, 'un calendario che accetta solo VTODO viene scartato');
T::true($personal !== null, 'NR: un calendario che accetta VEVENT NON viene scartato');

// -----------------------------------------------------------------------------
T::group('AddressBook — parsing PROPFIND CardDAV');

use ITS\Nextcloud\AddressBook;

/** Risposta PROPFIND di una rubrica, modellata su quella reale di Nextcloud. */
function addressBookFixture(string $collection, string $displayName, string $ownerUser, array $aces): string
{
    $aceXml = '';

    foreach ($aces as [$principal, $privilege]) {
        $aceXml .= '<d:ace><d:principal><d:href>/remote.php/dav/principals/users/'
            . $principal . '/</d:href></d:principal>'
            . '<d:grant><d:privilege><d:' . $privilege . '/></d:privilege></d:grant>'
            . '<d:protected/></d:ace>';
    }

    return '<?xml version="1.0"?>'
        . '<d:multistatus xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav"'
        . ' xmlns:cs="http://calendarserver.org/ns/" xmlns:nc="http://nextcloud.org/ns">'
        . '<d:response>'
        . '<d:href>/remote.php/dav/addressbooks/users/alice/' . $collection . '/</d:href>'
        . '<d:propstat><d:prop>'
        . '<d:resourcetype><d:collection/><card:addressbook/></d:resourcetype>'
        . '<d:displayname>' . $displayName . '</d:displayname>'
        . '<d:owner><d:href>/remote.php/dav/principals/users/' . $ownerUser . '/</d:href></d:owner>'
        . '<d:acl>' . $aceXml . '</d:acl>'
        . '<cs:getctag>http://sabre.io/ns/sync/3</cs:getctag>'
        . '<x1:owner-displayname xmlns:x1="http://nextcloud.com/ns">' . $ownerUser . '</x1:owner-displayname>'
        . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>'
        . '</d:response></d:multistatus>';
}

/** Primo AddressBook del fixture, o null. */
function parseBook(string $body): ?AddressBook
{
    $items = (new Response(207, [], $body))->multiStatus();

    return AddressBook::fromMultiStatusItem($items[0], '/remote.php/dav/principals/users/alice/');
}

$contacts = parseBook(addressBookFixture('contacts', 'Contatti', 'alice', [
    ['alice', 'read'],
    ['alice', 'write'],
]));

T::true($contacts !== null, 'la rubrica è riconosciuta');
T::is($contacts->displayName(), 'Contatti', 'displayname letto');
T::true($contacts->isWritable(), 'propria rubrica: scrivibile');
T::false($contacts->isShared(), 'propria rubrica: non condivisa');
T::is($contacts->ctag(), 'http://sabre.io/ns/sync/3', 'getctag letto');
T::is($contacts->ownerName(), 'alice', 'owner-displayname dal namespace .com');

// La rubrica di sistema è condivisa e in sola lettura: `write-properties` non è
// scrittura di contenuto, esattamente come per i calendari.
$system = parseBook(addressBookFixture('z-server-generated--system', 'Account', 'bob', [
    ['bob', 'write'],
    ['alice', 'read'],
    ['alice', 'write-properties'],
]));

T::true($system->isShared(), 'rubrica di sistema: condivisa');
T::false($system->isWritable(), 'rubrica di sistema: NON scrivibile');
T::is($system->label(), 'Account (bob)', 'etichetta con il proprietario');

// Una collection che non è una rubrica va scartata: nella home compaiono anche
// altre collection, e trattarle come rubriche le offrirebbe nella select.
$notBook = str_replace('<card:addressbook/>', '', addressBookFixture('altro', 'Altro', 'alice', [
    ['alice', 'write'],
]));

T::true(parseBook($notBook) === null, 'collection senza resourcetype addressbook: scartata');

// NR: `addressbook-home-set` è CardDAV e contiene un <d:href>. È la stessa
// trappola di namespace che aveva fatto fallire la discovery dei calendari.
$homeBody = '<?xml version="1.0"?>'
    . '<d:multistatus xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav">'
    . '<d:response><d:href>/remote.php/dav/principals/users/alice/</d:href>'
    . '<d:propstat><d:prop>'
    . '<card:addressbook-home-set><d:href>/remote.php/dav/addressbooks/users/alice/</d:href>'
    . '</card:addressbook-home-set>'
    . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>'
    . '</d:response></d:multistatus>';

T::is(
    DavAcl::hrefFromProperty(
        (new Response(207, [], $homeBody))->multiStatus(),
        AddressBook::NS_CARDDAV,
        'addressbook-home-set'
    ),
    '/remote.php/dav/addressbooks/users/alice/',
    'NR: addressbook-home-set — <d:href> dentro una proprietà CardDAV'
);

// -----------------------------------------------------------------------------
T::group('Calendar — discovery e href annidati fra namespace diversi');

// NR: <cal:calendar-home-set> contiene un <d:href>. Cercare `->href` restando
// nel contesto CalDAV non trova nulla e non solleva errori: era la causa del
// "calendar-home-set non trovato" su una risposta perfettamente valida.
$homeBody = '<?xml version="1.0"?>'
    . '<d:multistatus xmlns:d="DAV:" xmlns:cal="urn:ietf:params:xml:ns:caldav">'
    . '<d:response><d:href>/remote.php/dav/principals/users/alice/</d:href>'
    . '<d:propstat><d:prop>'
    . '<cal:calendar-home-set><d:href>/remote.php/dav/calendars/alice/</d:href></cal:calendar-home-set>'
    . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>'
    . '</d:response></d:multistatus>';

$homeItems = (new Response(207, [], $homeBody))->multiStatus();

T::is(
    DavAcl::hrefFromProperty($homeItems, Calendar::NS_CALDAV, 'calendar-home-set'),
    '/remote.php/dav/calendars/alice/',
    'NR: calendar-home-set — <d:href> dentro una proprietà CalDAV'
);

// Stessa funzione con proprietà e figlio entrambi in DAV:.
$principalBody = '<?xml version="1.0"?>'
    . '<d:multistatus xmlns:d="DAV:">'
    . '<d:response><d:href>/remote.php/dav/</d:href>'
    . '<d:propstat><d:prop>'
    . '<d:current-user-principal><d:href>/remote.php/dav/principals/users/alice/</d:href></d:current-user-principal>'
    . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>'
    . '</d:response></d:multistatus>';

$principalItems = (new Response(207, [], $principalBody))->multiStatus();

T::is(
    DavAcl::hrefFromProperty($principalItems, Calendar::NS_DAV, 'current-user-principal'),
    '/remote.php/dav/principals/users/alice/',
    'current-user-principal — href nello stesso namespace'
);

T::is(
    DavAcl::hrefFromProperty($principalItems, Calendar::NS_CALDAV, 'calendar-home-set'),
    '',
    'proprietà assente: stringa vuota, non eccezione'
);

// -----------------------------------------------------------------------------
T::group('WebDavClient::search — corpo della richiesta (RFC 5323)');

// Lo scope deve essere un URL COMPLETO. Nextcloud risolve l'href con
// calculateUri() solo se contiene "://": con il solo percorso lo usa alla
// lettera come percorso DAV e cerca una cartella "remote.php" nella radice,
// rispondendo 404 ("File not found: remote.php in 'root'"). Difetto trovato in
// collaudo il 2026-10-08 e coperto qui.
$scope  = 'https://nextcloud.internal/remote.php/dav/files/alice';
$search = WebDavClient::searchBody($scope, 'relazione', false, 100);

T::contains($search, '<d:basicsearch>', 'è una basicsearch');
T::contains($search, '<d:href>' . $scope . '</d:href>', 'lo scope è la home dell\'utente, come URL completo');
T::contains($search, '://', 'NR: lo scope contiene schema e host, altrimenti il server lo legge come percorso DAV');
T::contains($search, '<d:depth>infinity</d:depth>', 'si cerca anche nelle sottocartelle');
T::contains($search, '<d:prop><d:displayname/></d:prop><d:literal>%relazione%</d:literal>',
    'confronto "contiene" sul nome');
T::contains($search, '<d:nresults>100</d:nresults>', 'limite dei risultati dichiarato');
T::contains($search, '<oc:permissions/>', 'si richiedono le stesse proprietà dell\'elenco');
T::notContains($search, '<d:is-collection/>', 'senza il filtro, anche i file');

// Modalità "salva": la destinazione può essere solo una cartella.
$onlyDirs = WebDavClient::searchBody($scope, 'fatture', true, 50);
T::contains($onlyDirs, '<d:is-collection/>', 'con il filtro, solo cartelle');
T::contains($onlyDirs, '<d:and>', 'le due condizioni sono in AND');
T::contains($onlyDirs, '<d:nresults>50</d:nresults>', 'limite richiesto rispettato');

// Il limite arriva da una richiesta: va tenuto entro un tetto.
T::contains(WebDavClient::searchBody($scope, 'x', false, 99999), '<d:nresults>500</d:nresults>',
    'limite spropositato ridotto al tetto');
T::contains(WebDavClient::searchBody($scope, 'x', false, 0), '<d:nresults>1</d:nresults>',
    'limite nullo portato a 1');

// Il termine finisce in XML: un apice o una angolare non devono spezzarlo.
$hostile = WebDavClient::searchBody($scope, 'a<b>&"c"', false, 10);
T::contains($hostile, '&lt;b&gt;', 'angolari nel termine: codificate');
T::contains($hostile, '&amp;', 'e commerciale: codificata');
T::notContains($hostile, '<b>', 'nessun elemento iniettato dal termine');

// -----------------------------------------------------------------------------
T::group('WebDavClient::likePattern — caratteri jolly nel termine');

T::is(WebDavClient::likePattern('nota'), '%nota%', 'termine semplice: contiene');
T::is(WebDavClient::likePattern('100%'), '%100\\%%', 'il % del nome non diventa un jolly');
T::is(WebDavClient::likePattern('a_b'), '%a\\_b%', 'il _ del nome non diventa un jolly');
T::is(WebDavClient::likePattern('c:\\temp'), '%c:\\\\temp%', 'la barra rovesciata viene protetta');

// -----------------------------------------------------------------------------
T::group('WebDavClient::relativePath — percorso di un risultato');

$root = '/remote.php/dav/files/alice';

T::is(WebDavClient::relativePath('/remote.php/dav/files/alice/Documenti/nota.txt', $root),
    'Documenti/nota.txt', 'percorso relativo alla home');
T::is(WebDavClient::relativePath('/remote.php/dav/files/alice/nota.txt', $root),
    'nota.txt', 'file in radice');
T::is(WebDavClient::relativePath('/remote.php/dav/files/alice/Documenti/', $root),
    'Documenti', 'cartella: niente slash finale');
T::is(WebDavClient::relativePath('/remote.php/dav/files/alice', $root),
    '', 'la home stessa');

// Il server codifica gli href, il client no: il confronto va fatto sul
// percorso decodificato, altrimenti un nome con spazi o accenti sparisce.
T::is(WebDavClient::relativePath('/remote.php/dav/files/alice/Mie%20cose/relazione%20Q1.pdf', $root),
    'Mie cose/relazione Q1.pdf', 'href codificato: nome con spazi riconosciuto');
T::is(WebDavClient::relativePath('/remote.php/dav/files/alice/Citt%C3%A0/nota.txt', $root),
    'Città/nota.txt', 'href codificato: accenti');
T::is(WebDavClient::relativePath('https://nc.example.org/remote.php/dav/files/alice/x.txt', $root),
    'x.txt', 'href assoluto');

// Fuori dalla home non c'è nulla di utilizzabile: si scarta invece di
// comporre un percorso che il resto del codice userebbe come se fosse valido.
T::is(WebDavClient::relativePath('/remote.php/dav/files/bob/segreto.txt', $root), null,
    'home di un altro utente: scartata');
T::is(WebDavClient::relativePath('/remote.php/dav/files/alicia/x.txt', $root), null,
    'username che inizia allo stesso modo: scartato');
T::is(WebDavClient::relativePath('/altro/percorso.txt', $root), null,
    'percorso estraneo: scartato');

// Il login può avere maiuscole diverse dall'uid di Nextcloud
// ("Giovanni" contro "giovanni"). Per l'elenco delle cartelle non conta,
// perché Nextcloud ripete nella risposta l'URL richiesto; la RICERCA invece
// restituisce gli href con l'uid canonico. Confrontando distinguendo le maiuscole
// ogni risultato veniva scartato e la ricerca non trovava mai nulla.
$rootMaiuscola = '/remote.php/dav/files/Giovanni';

T::is(WebDavClient::relativePath('/remote.php/dav/files/giovanni/tmp/Archivio/2026-report.zip', $rootMaiuscola),
    'tmp/Archivio/2026-report.zip', 'radice con la maiuscola, href con l\'uid minuscolo: riconosciuto');
T::is(WebDavClient::relativePath('/remote.php/dav/files/Giovanni/tmp/Bozze', '/remote.php/dav/files/giovanni'),
    'tmp/Bozze', 'radice minuscola, href con la maiuscola: riconosciuto');
T::is(WebDavClient::relativePath('/remote.php/dav/files/giovanni', $rootMaiuscola),
    '', 'la home stessa, maiuscole diverse');
T::is(WebDavClient::relativePath('/remote.php/dav/files/giovanni/Documenti/Nota.TXT', $rootMaiuscola),
    'Documenti/Nota.TXT', 'il resto del percorso mantiene le sue maiuscole');
T::is(WebDavClient::relativePath('/remote.php/dav/files/%C3%A8mile/x.txt', '/remote.php/dav/files/%C3%88mile'),
    'x.txt', 'uid con lettere accentate: maiuscole diverse riconosciute');

// Il confronto è più largo solo sulle maiuscole, non sul confine: un altro
// utente resta un altro utente.
T::is(WebDavClient::relativePath('/remote.php/dav/files/ALICIA/x.txt', '/remote.php/dav/files/alice'), null,
    'altro utente con maiuscole diverse: scartato');
T::is(WebDavClient::relativePath('/remote.php/dav/files/Bob/x.txt', $rootMaiuscola), null,
    'home di un altro utente, maiuscole diverse: scartata');

// -----------------------------------------------------------------------------
T::group('WebDavClient::entriesFromSearch — risultati di una ricerca');

// Corpo modellato su una risposta reale di Nextcloud: i risultati vengono da
// cartelle diverse, gli href sono codificati, e c'è anche la home stessa.
$searchXml = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
    . '<d:response><d:href>/remote.php/dav/files/alice/Documenti/2026/relazione%20Q1.pdf</d:href>'
    . '<d:propstat><d:prop>'
    . '<d:resourcetype/><d:getcontentlength>52000</d:getcontentlength>'
    . '<d:getcontenttype>application/pdf</d:getcontenttype>'
    . '<d:getlastmodified>Tue, 06 Oct 2026 10:00:00 GMT</d:getlastmodified>'
    . '<oc:permissions>RGDNVW</oc:permissions>'
    . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>'
    . '<d:response><d:href>/remote.php/dav/files/alice/Relazioni/</d:href>'
    . '<d:propstat><d:prop>'
    . '<d:resourcetype><d:collection/></d:resourcetype>'
    . '<oc:size>120000</oc:size><oc:permissions>RGDNVCK</oc:permissions>'
    . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>'
    . '<d:response><d:href>/remote.php/dav/files/alice/relazione.txt</d:href>'
    . '<d:propstat><d:prop>'
    . '<d:resourcetype/><d:getcontentlength>40</d:getcontentlength>'
    . '<oc:permissions>RDNVW</oc:permissions>'
    . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>'
    . '<d:response><d:href>/remote.php/dav/files/alice/</d:href>'
    . '<d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop>'
    . '<d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>'
    . '</d:multistatus>';

$found = WebDavClient::entriesFromSearch(new Response(207, [], $searchXml), '/remote.php/dav/files/alice');

T::is(count($found), 3, 'la home stessa non è un risultato, le tre voci sì');
T::is($found[0]['name'], 'Relazioni', 'ordinamento: prima le cartelle');
T::is($found[0]['is_dir'], true, 'la cartella è riconosciuta');
T::is($found[0]['path'], 'Relazioni', 'percorso della cartella, senza slash finale');
T::is($found[1]['name'], 'relazione Q1.pdf', 'nome decodificato');
T::is($found[1]['path'], 'Documenti/2026/relazione Q1.pdf',
    'percorso completo ricavato dall\'href, non dalla cartella richiesta');
T::is($found[1]['mime'], 'application/pdf', 'tipo MIME letto');
T::is($found[1]['size'], 52000, 'dimensione letta');
T::is($found[1]['writable'], true, 'permesso di scrittura letto da oc:permissions');
T::is($found[2]['path'], 'relazione.txt', 'file in radice');

// Un risultato fuori dalla home (condivisione montata altrove, href inatteso)
// non deve comparire con un percorso inventato.
$foreign = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">'
    . '<d:response><d:href>/remote.php/dav/files/bob/segreto.txt</d:href>'
    . '<d:propstat><d:prop><d:resourcetype/></d:prop>'
    . '<d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';

T::is(WebDavClient::entriesFromSearch(new Response(207, [], $foreign), '/remote.php/dav/files/alice'), [],
    'risultato fuori dalla home dell\'utente: scartato');

// Lo scarto non è più silenzioso: il chiamante riceve quanti risultati sono
// stati scartati e un esempio dell'href, perché «la ricerca non trova nulla»
// diventi diagnosticabile dal log invece di richiedere un confronto alla cieca
// fra log di Roundcube e di Nextcloud.
$scartati = [];
WebDavClient::entriesFromSearch(new Response(207, [], $foreign), '/remote.php/dav/files/alice', $scartati);
T::is(count($scartati), 1, 'un risultato scartato viene contato');
T::is($scartati[0] ?? '', '/remote.php/dav/files/bob/segreto.txt', 'e se ne ricorda l\'href');

// Un caso tipico: login `Giovanni`, uid `giovanni`.
$scarti = [];
$reale = WebDavClient::entriesFromSearch(new Response(207, [], $searchXml), '/remote.php/dav/files/alice', $scarti);
T::is(count($scarti), 0, 'ricerca normale: nessuno scarto');

$xmlUid = str_replace('/files/alice/', '/files/giovanni/', $searchXml);
$scarti = [];
$conMaiuscola = WebDavClient::entriesFromSearch(new Response(207, [], $xmlUid), '/remote.php/dav/files/Giovanni', $scarti);
T::is(count($conMaiuscola), count($reale), 'con la maiuscola nella radice si trovano gli stessi risultati');
T::is(count($scarti), 0, 'e nessun risultato è scartato');

// -----------------------------------------------------------------------------
T::group('Response::multiStatus — risposte legittime senza risultati');

// NR: una calendar-query che non trova nulla restituisce un 207 con zero
// <d:response>. È il caso NORMALE della ricerca per UID prima di creare un
// evento: trattarlo come errore di protocollo rendeva impossibile creare.
$empty = new Response(207, [], '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"/>');
T::is($empty->multiStatus(), [], 'NR: multistatus senza <d:response> -> array vuoto');

// Un corpo la cui radice non è un multistatus resta un errore di protocollo.
$error = new Response(207, [], '<?xml version="1.0"?><d:error xmlns:d="DAV:"><d:foo/></d:error>');
T::throws(
    static fn () => $error->multiStatus(),
    NcProtocolException::class,
    'una radice <d:error> è un errore di protocollo'
);

// I propstat non-200 vanno ignorati, non fatti sparire insieme all'elemento.
$mixed = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">'
    . '<d:response><d:href>/a/</d:href>'
    . '<d:propstat><d:prop><d:displayname>A</d:displayname></d:prop>'
    . '<d:status>HTTP/1.1 200 OK</d:status></d:propstat>'
    . '<d:propstat><d:prop><d:getctag/></d:prop>'
    . '<d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>'
    . '</d:response></d:multistatus>';

$mixedItems = (new Response(207, [], $mixed))->multiStatus();
T::is(count($mixedItems), 1, 'un elemento con propstat misti resta presente');
T::is(count($mixedItems[0]['props']), 1, 'solo il propstat 200 viene conservato');

T::group('SharePolicy — capability del solo caricamento');

// `upload` e `upload_files_drop` sono capability DISTINTE: un'istanza puo'
// consentire la scrittura sui link e non il solo caricamento. Confonderle
// offrirebbe un'opzione che il server rifiuta.
$p = new SharePolicy($caps(['enabled' => true, 'upload' => true]));
T::is($p->uploadAllowed(), true, 'upload=true -> scrittura consentita');
T::is($p->fileDropAllowed(), false, 'upload=true da solo NON abilita il file drop');

$p = new SharePolicy($caps(['enabled' => true, 'upload' => true, 'upload_files_drop' => true]));
T::is($p->fileDropAllowed(), true, 'upload_files_drop=true -> file drop consentito');

$p = new SharePolicy($caps(['enabled' => true, 'upload_files_drop' => false]));
T::is($p->fileDropAllowed(), false, 'upload_files_drop=false -> file drop negato');

$p = new SharePolicy($caps(['enabled' => true]));
T::is($p->fileDropAllowed(), false, 'capability assente -> file drop negato (default restrittivo)');
T::is($p->toArray()['file_drop_allowed'], false, 'il flag arriva al client in toArray()');

// -----------------------------------------------------------------------------
T::group('Tema its365 — contrasto, variabili e nessuna risorsa esterna');

$themeFile = __DIR__ . '/../skins/elastic/theme-its365.css';
$theme     = (string) @file_get_contents($themeFile);

T::true($theme !== '', 'il foglio di stile del tema esiste');

/** Le variabili `--its365-*` di un blocco (`:root` o `html.dark-mode`), nome => valore. */
$themeVars = static function (string $css, string $selector): array {
    if (preg_match('/^' . preg_quote($selector, '/') . '\s*\{(.*?)\n\}/ms', $css, $m) !== 1) {
        return [];
    }

    preg_match_all('/--its365-([a-z-]+):\s*([^;]+);/', $m[1], $all, PREG_SET_ORDER);
    $out = [];

    foreach ($all as $row) {
        $out[$row[1]] = trim($row[2]);
    }

    return $out;
};

$light = $themeVars($theme, ':root');
$dark  = $themeVars($theme, 'html.dark-mode');

T::true(count($light) >= 20, 'tavolozza chiara dichiarata in un punto solo (' . count($light) . ' variabili)');
T::true(count($dark) >= 20, 'tavolozza scura dichiarata in un punto solo (' . count($dark) . ' variabili)');

$isColor = static fn (string $v): bool => preg_match('/^#[0-9a-f]{6}$/i', $v) === 1;
$colors  = array_keys(array_filter($light, $isColor));

T::is(array_values(array_diff($colors, array_keys($dark))), [], 'ogni colore chiaro ha la sua versione scura');
T::is(array_values(array_filter($colors, static fn ($k) => !$isColor($dark[$k] ?? '') && isset($dark[$k]))), [], 'e quella scura è un colore esadecimale valido');

$luminance = static function (string $hex): float {
    $hex = ltrim($hex, '#');
    $chan = static function (int $c): float {
        $c /= 255;

        return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    };

    return 0.2126 * $chan((int) hexdec(substr($hex, 0, 2))) + 0.7152 * $chan((int) hexdec(substr($hex, 2, 2))) + 0.0722 * $chan((int) hexdec(substr($hex, 4, 2)));
};
$contrast = static function (string $a, string $b) use ($luminance): float {
    $la = $luminance($a);
    $lb = $luminance($b);

    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
};

// Coppie testo/sfondo che compaiono davvero nell'interfaccia. WCAG AA: 4,5 per il testo normale.
$pairs = [
    ['text', 'bg'], ['text', 'bg-subtle'], ['text', 'bg-hover'], ['text', 'brand-tint'],
    ['text-secondary', 'bg'], ['text-secondary', 'bg-subtle'], ['text-secondary', 'bg-hover'], ['text-secondary', 'brand-tint'],
    ['brand', 'bg'], ['brand', 'bg-subtle'], ['brand', 'bg-hover'], ['brand', 'brand-tint'],
    ['on-brand', 'brand'], ['on-brand', 'brand-hover'], ['on-brand', 'brand-pressed'],
    ['danger', 'bg'], ['danger', 'bg-hover'], ['on-brand', 'danger'],
    ['success', 'bg'], ['on-brand', 'success'], ['warning', 'bg'],
];
// La barra dei task ha il testo SEMPRE bianco (sul chiaro è il colore «sul principale»).
$railPairs = [['#ffffff', 'rail'], ['#ffffff', 'rail-selected'], ['#ffffff', 'rail-hover']];

foreach ([['chiaro', $light], ['scuro', $dark]] as [$mode, $vars]) {
    $bad = [];

    foreach ($pairs as [$fg, $bg]) {
        // In scuro il testo sui colori principali è scuro (on-brand), come dichiarato nel foglio; sul danger/success pure.
        if (!isset($vars[$fg], $vars[$bg])) {
            $bad[] = "$fg/$bg: variabile mancante";
            continue;
        }

        $r = $contrast($vars[$fg], $vars[$bg]);

        if ($r < 4.5) {
            $bad[] = sprintf('%s su %s = %.2f', $fg, $bg, $r);
        }
    }

    foreach ($railPairs as [$fg, $bg]) {
        $r = isset($vars[$bg]) ? $contrast($fg, $vars[$bg]) : 0.0;

        if ($r < 4.5) {
            $bad[] = sprintf('bianco su %s = %.2f', $bg, $r);
        }
    }

    T::is($bad, [], 'tema ' . $mode . ': ogni coppia testo/sfondo raggiunge il contrasto WCAG AA (4,5)');
}

// Nessuna risorsa esterna né contenuto testuale: il tema è solo colori e carattere.
T::false(strpos($theme, 'url(') !== false, 'nessun url(): nessuna immagine o carattere distribuito');
T::false(strpos($theme, '@import') !== false, 'nessun @import');
T::false(strpos($theme, '@font-face') !== false, 'nessun @font-face: Segoe UI non si distribuisce');
T::false(preg_match('/\bcontent\s*:/', $theme) === 1, 'nessun `content:`: non scrive testo nell\'interfaccia (né «Microsoft» né «Outlook»)');
T::true(strpos((string) ($light['font'] ?? ''), '"Segoe UI"') !== false && preg_match('/(sans-serif)\s*$/', (string) ($light['font'] ?? '')) === 1, 'la pila dei caratteri indica Segoe UI e ripiega su sans-serif');

// Ogni tema dichiarato ha il suo foglio di stile e il suo nome nel menu, nelle due lingue.
$missing = array_filter(Theme::NAMES, static fn (string $n): bool => !is_file(__DIR__ . '/../skins/elastic/theme-' . $n . '.css'));
T::is(array_values($missing), [], 'ogni tema dichiarato (' . implode(', ', Theme::NAMES) . ') ha il suo foglio di stile');

foreach (['it_IT', 'en_US'] as $lang) {
    $labels = [];
    require __DIR__ . '/../localization/' . $lang . '.inc';
    $need = ['theme_label', 'theme_default', 'theme_name_none', 'theme_name_standard'];

    foreach (Theme::NAMES as $n) {
        $need[] = 'theme_name_' . $n;
    }

    T::is(array_values(array_filter($need, static fn (string $k): bool => empty($labels[$k]))), [], 'testi del menu del tema in ' . $lang);
}

// -----------------------------------------------------------------------------
T::group('Scelta del tema — predefinito, blocco e preferenza dell\'utente');

T::is(Theme::normalize('its365'), 'its365', 'nome valido');
T::is(Theme::normalize('  ITS365 '), 'its365', 'maiuscole e spazi ripuliti');
T::is(Theme::normalize('m365'), 'its365', 'il vecchio nome (m365) vale il nuovo');
T::is(Theme::choice('m365'), 'its365', 'la scelta già salvata dagli utenti (m365) vale il nuovo nome');
T::is(Theme::resolve('m365', false, ''), 'its365', 'un predefinito m365 già scritto continua a funzionare');
T::is(Theme::resolve('', false, 'm365'), 'its365', 'e così la preferenza salvata');
T::is(Theme::normalize('../../etc/passwd'), '', 'un percorso non è mai un tema');
T::is(Theme::normalize('xyz'), '', 'nome sconosciuto = nessun tema');
T::is(Theme::normalize(null), '', 'nulla = nessun tema');
T::is(Theme::normalize(['its365']), '', 'un array non è un nome');

T::is(Theme::choice(''), '', 'scelta vuota = segui il predefinito');
T::is(Theme::choice('none'), 'none', 'scelta «nessun tema»');
T::is(Theme::choice(' NONE '), 'none', 'anche con maiuscole e spazi');
T::is(Theme::choice('its365'), 'its365', 'scelta di un tema');
T::is(Theme::choice('xyz'), '', 'scelta sconosciuta = segui il predefinito');

// resolve(predefinito dell'amministratore, bloccato, scelta dell'utente)
T::is(Theme::resolve('', false, ''), '', 'nessun predefinito, nessuna scelta: nessun tema');
T::is(Theme::resolve('its365', false, ''), 'its365', 'chi non sceglie segue il predefinito');
T::is(Theme::resolve('', false, 'its365'), 'its365', 'l\'utente accende il tema anche se il predefinito è spento');
T::is(Theme::resolve('its365', false, 'none'), '', 'l\'utente lo spegne anche se il predefinito è acceso');
T::is(Theme::resolve('its365', false, 'xyz'), 'its365', 'scelta sconosciuta: vale il predefinito');
T::is(Theme::resolve('xyz', false, ''), '', 'predefinito sconosciuto: nessun tema');
T::is(Theme::resolve('its365', true, 'none'), 'its365', 'bloccato: la scelta dell\'utente non conta (acceso)');
T::is(Theme::resolve('', true, 'its365'), '', 'bloccato: la scelta dell\'utente non conta (spento)');
T::is(Theme::resolve('its365', true, ''), 'its365', 'bloccato: vale il predefinito');

// -----------------------------------------------------------------------------
T::group('Liste di Elastic dentro l\'iframe di Nextcloud — trascinamento che non torna');

// Il comportamento (finestra stretta all'avvio, poi larga) si prova con `tests/lists.test.js` (Node) e nel browser:
// qui si controlla che il file esista e che il plugin lo carichi dove serve e solo lì.
$listsJs = (string) @file_get_contents(__DIR__ . '/../assets/lists.js');
$pluginSource = (string) @file_get_contents(__DIR__ . '/../its_nextcloud.php');

T::true($listsJs !== '', 'assets/lists.js esiste');
T::true(strpos($listsJs, 'TOUCH_MAX_WIDTH = 1024') !== false, 'la soglia è quella di Elastic (1024 px: «touch» se la finestra è larga al più 1024)');
T::true(strpos($listsJs, 'rcmail.is_framed()') !== false, 'non agisce nei riquadri incorporati');
T::false(preg_match('/\b(fetch|XMLHttpRequest|\$\.ajax|console\.)/', $listsJs) === 1, 'nessuna chiamata di rete né console.*');
T::true(
    preg_match("/in_array\(\\\$this->rc->task, \['mail', 'addressbook'\], true\)\)\s*\{\s*\\\$this->include_script\('assets\/lists\.js'\);/", $pluginSource) === 1,
    'il plugin carica lo script nella posta e nella rubrica, e solo lì (non nelle impostazioni né nell\'accesso)'
);

// -----------------------------------------------------------------------------
T::group('Client — login diverso dall\'uid: autenticazione e percorsi (Nextcloud finto)');

require_once __DIR__ . '/../lib/Client.php';

if (!class_exists('rcube', false)) {
    final class rcube
    {
        public static function write_log(string $name, $line): void
        {
        }
    }
}

(static function (): void {
    $uid    = '00000000-1111-2222-3333-444444444444';
    $router = tempnam(sys_get_temp_dir(), 'ncr');
    $log    = tempnam(sys_get_temp_dir(), 'ncl');

    // Accetta SOLO il nome con cui è nata la app-password, come Nextcloud.
    file_put_contents($router, '<?php
        $uid  = ' . var_export($uid, true) . ';
        $path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
        $auth = $_SERVER["HTTP_AUTHORIZATION"] ?? "";
        file_put_contents(' . var_export($log, true) . ', $_SERVER["REQUEST_METHOD"] . " " . $path . " " . $auth . "\n", FILE_APPEND);
        if ($auth !== "Basic " . base64_encode("jdoe:app-pw")) { http_response_code(401); return; }
        if ($path === "/ocs/v2.php/cloud/user") {
            header("Content-Type: application/json");
            echo json_encode(["ocs" => ["meta" => ["statuscode" => 200], "data" => ["id" => $uid, "display-name" => "J Doe"]]]);
            return;
        }
        if ($_SERVER["REQUEST_METHOD"] === "PROPFIND" && rtrim($path, "/") === "/remote.php/dav/files/" . $uid) {
            http_response_code(207);
            echo "<?xml version=\"1.0\"?><d:multistatus xmlns:d=\"DAV:\"><d:response><d:href>" . $path
                . "</d:href><d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop>"
                . "<d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>";
            return;
        }
        http_response_code(404);
    ');

    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port  = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);

    $server = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", $router],
        [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
        $pipes
    );

    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port);

        if ($socket !== false) {
            fclose($socket);
            break;
        }

        usleep(50000);
    }

    $basic = 'Basic ' . base64_encode('jdoe:app-pw');

    /** Le richieste arrivate dall'ultima lettura. */
    $requests = static function () use ($log): array {
        $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        file_put_contents($log, '');

        return $lines;
    };

    $mkClient = static function (FakeRcmail $rcmail) use ($port): \ITS\Nextcloud\Client {
        $config = new Config(['base_url' => "http://127.0.0.1:$port", 'allow_http' => true]);

        return new \ITS\Nextcloud\Client($config, new Credentials($config, $rcmail), $rcmail);
    };

    $ocs  = "GET /ocs/v2.php/cloud/user $basic";

    // Salvataggio e verifica con login «jdoe», posta «j.doe@…», uid UUID.
    $rcmail = new FakeRcmail('j.doe@example.org');
    $client = $mkClient($rcmail);
    $client->credentials()->storeUsername('jdoe');
    $client->credentials()->store('app-pw');

    $result = $client->verify();
    T::true($result['ok'], 'verifica riuscita con il login');
    T::is([$result['message'], $result['username'], $result['nc_user']], ['alias', 'jdoe', $uid], 'login e uid distinti');
    T::is($client->credentials()->ncUsername(), 'jdoe', 'il campo utente NON diventa l\'uid');
    T::is($client->credentials()->uid(), $uid, 'uid conservato a parte');
    $requests();

    $client->webdav()->listFolder('');
    $seen = $requests();
    T::is(count($seen), 1, 'uid già noto: una sola richiesta');
    T::contains($seen[0] ?? '', "PROPFIND /remote.php/dav/files/$uid", 'il percorso usa l\'uid');
    T::contains($seen[0] ?? '', $basic, 'l\'header Basic usa il login');

    // uid non noto: si chiede a cloud/user prima della chiamata DAV.
    unset($rcmail->user->prefs['its_nextcloud_uid']);
    $mkClient($rcmail)->webdav()->listFolder('');
    $seen = $requests();
    T::is($seen[0] ?? '', $ocs, 'uid ignoto: prima cloud/user');
    T::contains($seen[1] ?? '', "/remote.php/dav/files/$uid", 'poi il percorso con l\'uid');

    // Stato della 1.0.2, nome derivato giusto: si ripara da solo, senza tentativi falliti.
    $rcmail = new FakeRcmail('jdoe@example.org');
    $mkClient($rcmail)->credentials()->store('app-pw');
    $rcmail->user->prefs['its_nextcloud_username'] = $uid;
    $rcmail->user->prefs['its_nextcloud_rejected'] = ['at' => 1, 'login' => $uid];
    $mkClient($rcmail)->webdav()->listFolder('');
    $seen = $requests();
    T::is(count($seen), 2, 'due richieste, nessuna rifiutata');
    T::is($seen[0] ?? '', $ocs, 'entrambe con il login');

    // Nome derivato sbagliato: UN tentativo, poi fermi finché l'utente non scrive il login.
    $rcmail = new FakeRcmail('j.doe@example.org');
    $mkClient($rcmail)->credentials()->store('app-pw');
    $rcmail->user->prefs['its_nextcloud_username'] = $uid;
    $rcmail->user->prefs['its_nextcloud_rejected'] = ['at' => 1, 'login' => $uid];

    foreach ([1, 2, 3] as $unused) {
        try {
            $mkClient($rcmail)->webdav();
        } catch (\ITS\Nextcloud\NcAuthException $e) {
            continue;
        }
    }

    T::is(count($requests()), 1, 'un solo tentativo fallito, non uno per pagina');

    $client = $mkClient($rcmail);
    $client->credentials()->storeUsername('jdoe');
    $client->webdav()->listFolder('');
    T::is(count($requests()), 2, 'scritto il login, funziona senza reincollare la app-password');

    proc_terminate($server);
    proc_close($server);
    unlink($router);
    unlink($log);
})();

// -----------------------------------------------------------------------------
echo "\n";

if (T::$failed === 0) {
    echo "\033[32m" . T::$passed . " test superati.\033[0m\n";
    exit(0);
}

echo "\033[31m" . T::$failed . " test falliti\033[0m, " . T::$passed . " superati.\n";
exit(1);
