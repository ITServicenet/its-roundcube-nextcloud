<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_files — test della logica pura.
 *
 *   docker run --rm -v "$PWD:/src:ro" -w /src php:8.2-cli \
 *     php plugins/its_nextcloud_files/tests/run.php
 *
 * Copre Picker: briciole di pane, selezionabilità, limite di dimensione,
 * normalizzazione dei nomi file. Attach dipende da rcube_message e dagli hook
 * di Roundcube, quindi è coperto dal collaudo funzionale.
 */

declare(strict_types=1);

// Le classi si caricano tramite gli AUTOLOADER, come in produzione, non con
// require_once espliciti: un require diretto maschererebbe una mappatura
// namespace→directory sbagliata. È già capitato — `ITS\Nextcloud\Files\Picker`
// veniva cercata in its_nextcloud/lib/Files/ e il plugin dava 500 a runtime
// mentre i test passavano.
require_once __DIR__ . '/../../its_nextcloud/lib/Exceptions.php';

/** Replica la registrazione fatta da its_nextcloud::registerLibrary(). */
$registerLibrary = static function (string $prefix, string $libDir): void {
    spl_autoload_register(static function (string $class) use ($prefix, $libDir): void {
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }

        $path = $libDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require_once $path;
        }
    });
};

// Stessi prefissi e stesse directory dei due plugin.
$registerLibrary('ITS\\Nextcloud\\Files\\', __DIR__ . '/../lib/');
$registerLibrary('ITS\\Nextcloud\\', __DIR__ . '/../../its_nextcloud/lib/');

use ITS\Nextcloud\Files\Picker;
use ITS\Nextcloud\NcInvalidPathException;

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
        echo "  \033[31m✗\033[0m $what\n";
        echo '      atteso ' . var_export($expected, true) . ', ottenuto ' . var_export($actual, true) . "\n";
    }

    public static function throws(callable $fn, string $class, string $what): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            self::is($e instanceof $class, true, $what);

            return;
        }

        self::is(false, true, $what . ' (nessuna eccezione)');
    }
}

/** Formattatori finti, deterministici. */
$fmtDate = static fn (int $ts): string => 'D' . $ts;
$fmtSize = static fn (int $b): string => $b . 'B';

/** Voce come la produce WebDavClient. */
function entry(array $o = []): array
{
    return $o + [
        'name'      => 'file.txt',
        'path'      => 'file.txt',
        'is_dir'    => false,
        'size'      => 100,
        'mime'      => 'text/plain',
        'modified'  => 1700000000,
        'etag'      => 'x',
        'writable'  => true,
        'deletable' => true,
    ];
}

// -----------------------------------------------------------------------------
T::group('Autoloading — mappatura namespace/directory');

// Verificato per PRIMO: se la mappatura è sbagliata tutto il resto fallisce a
// runtime con "Class not found", non nei test.
T::is(class_exists(Picker::class), true, 'ITS\\Nextcloud\\Files\\Picker risolta dall\'autoloader');
T::is(class_exists(\ITS\Nextcloud\Path::class), true, 'ITS\\Nextcloud\\Path risolta dall\'autoloader del core');
T::is(class_exists(\ITS\Nextcloud\Files\Attach::class), true, 'ITS\\Nextcloud\\Files\\Attach risolta');
T::is(class_exists(\ITS\Nextcloud\NcInvalidPathException::class), true, 'le eccezioni sono caricate');

// -----------------------------------------------------------------------------
T::group('Picker — briciole di pane');

$c = Picker::breadcrumbs('', 'Nextcloud');
T::is(count($c), 1, 'radice: un solo elemento');
T::is($c[0]['path'], '', 'la radice ha path vuoto');
T::is($c[0]['is_root'], true, 'la radice è marcata');

$c = Picker::breadcrumbs('Documenti/2026/Fatture');
T::is(count($c), 4, 'radice + tre livelli');
T::is($c[1]['path'], 'Documenti', 'primo livello');
T::is($c[2]['path'], 'Documenti/2026', 'secondo livello cumulativo');
T::is($c[3]['path'], 'Documenti/2026/Fatture', 'terzo livello cumulativo');
T::is($c[3]['name'], 'Fatture', 'ultimo nome');

$c = Picker::breadcrumbs('/Documenti//2026/');
T::is(count($c), 3, 'slash ridondanti non creano livelli vuoti');

T::throws(
    static fn () => Picker::breadcrumbs('../../etc'),
    NcInvalidPathException::class,
    'traversal rifiutata anche nelle briciole'
);

// -----------------------------------------------------------------------------
T::group('Picker — modalità allega');

$entries = [
    entry(['name' => 'Documenti', 'path' => 'Documenti', 'is_dir' => true, 'size' => 0, 'mime' => 'httpd/unix-directory']),
    entry(['name' => 'piccolo.pdf', 'path' => 'piccolo.pdf', 'size' => 1000, 'mime' => 'application/pdf']),
    entry(['name' => 'enorme.iso', 'path' => 'enorme.iso', 'size' => 900000000, 'mime' => 'application/x-iso9660-image']),
];

$out = Picker::formatEntries($entries, Picker::MODE_ATTACH, 25 * 1024 * 1024, $fmtDate, $fmtSize);

T::is(count($out), 3, 'in modalità allega si vedono cartelle e file');

// Spuntabile e allegabile sono due cose distinte: una cartella si CONDIVIDE con
// un link ma non si allega a un messaggio. Confonderle significherebbe o non
// poter condividere una cartella, o promettere un allegato impossibile.
T::is($out[0]['selectable'], true, 'una cartella è spuntabile: si può condividere');
T::is($out[0]['attachable'], false, 'una cartella NON è allegabile');

T::is($out[1]['selectable'], true, 'un file entro il limite è spuntabile');
T::is($out[1]['attachable'], true, 'un file entro il limite è allegabile');

T::is($out[2]['selectable'], false, 'un file oltre il limite non è spuntabile');
T::is($out[2]['attachable'], false, 'un file oltre il limite non è allegabile');
T::is($out[2]['too_large'], true, 'il file oltre il limite è marcato');
T::is($out[2]['size_text'], '900000000B', 'resta visibile con la sua dimensione');
T::is($out[0]['size_text'], '', 'per le cartelle non si mostra la dimensione');
T::is($out[1]['date_text'], 'D1700000000', 'data formattata dal callable');

$out = Picker::formatEntries($entries, Picker::MODE_ATTACH, 0, $fmtDate, $fmtSize);
T::is($out[2]['selectable'], true, 'limite 0 = nessun limite');
T::is($out[2]['too_large'], false, 'limite 0: nessuna voce marcata troppo grande');

// -----------------------------------------------------------------------------
T::group('Picker — posizione della voce (risultati di ricerca)');

// Sfogliando una cartella la posizione è sempre quella corrente e la UI la
// ignora; fra i risultati di una ricerca è l'unica cosa che distingue due file
// con lo stesso nome in cartelle diverse.
$found = [
    entry(['name' => 'relazione.pdf', 'path' => 'Documenti/2026/relazione.pdf', 'size' => 1000]),
    entry(['name' => 'relazione.pdf', 'path' => 'relazione.pdf', 'size' => 1000]),
];

$out = Picker::formatEntries($found, Picker::MODE_ATTACH, 0, $fmtDate, $fmtSize, 'Nextcloud');

T::is($out[0]['location'], 'Documenti/2026', 'cartella contenitrice del risultato');
T::is($out[0]['location_text'], 'Documenti/2026', 'mostrata com\'è quando c\'è un percorso');
T::is($out[1]['location'], '', 'una voce in radice non ha cartella contenitrice');
T::is($out[1]['location_text'], 'Nextcloud',
    'in radice si mostra il nome della radice: una posizione vuota si leggerebbe come "non si sa dove"');

T::is(Picker::locationText('a/b/c.txt', 'Nextcloud'), 'a/b', 'locationText: percorso del contenitore');
T::is(Picker::locationText('c.txt', 'Nextcloud'), 'Nextcloud', 'locationText: radice');

// -----------------------------------------------------------------------------
T::group('Picker — modalità salva');

$entries = [
    entry(['name' => 'Scrivibile', 'path' => 'Scrivibile', 'is_dir' => true, 'writable' => true]),
    entry(['name' => 'SolaLettura', 'path' => 'SolaLettura', 'is_dir' => true, 'writable' => false]),
    entry(['name' => 'documento.pdf', 'path' => 'documento.pdf', 'is_dir' => false]),
];

$out = Picker::formatEntries($entries, Picker::MODE_SAVE, 0, $fmtDate, $fmtSize);

// I file si vedono anche qui, pur non essendo destinazioni: nasconderli faceva
// apparire "cartella vuota" una cartella piena di documenti, e in collaudo è
// stato scambiato per un difetto del salvataggio. Vedere cosa c'è già dentro
// serve proprio mentre si sceglie dove archiviare.
T::is(count($out), 3, 'in modalità salva si vedono anche i file');
T::is($out[2]['name'], 'documento.pdf', 'il file è presente nell\'elenco');
T::is($out[2]['selectable'], false, 'ma un file non è una destinazione');
T::is($out[0]['selectable'], true, 'cartella scrivibile: destinazione valida');
T::is($out[1]['selectable'], false, 'cartella in sola lettura: non selezionabile');
T::is($out[1]['writable'], false, 'lo stato di scrittura è propagato alla UI');

// In modalità salva non si allega e non si condivide: entrambi i flag restano
// falsi, così un riuso distratto della struttura non abilita azioni sbagliate.
T::is($out[0]['attachable'], false, 'modalità salva: nulla è allegabile');

// -----------------------------------------------------------------------------
T::group('Picker — classi CSS per l\'icona');

$out = Picker::formatEntries([
    entry(['is_dir' => true, 'mime' => 'httpd/unix-directory']),
    entry(['mime' => 'application/pdf']),
    entry(['mime' => 'text/plain']),
    entry(['mime' => '']),
], Picker::MODE_ATTACH, 0, $fmtDate, $fmtSize);

T::is($out[0]['css_class'], 'folder', 'cartella');
T::is($out[1]['css_class'], 'file application applicationpdf', 'pdf: classe primaria e completa');
T::is($out[2]['css_class'], 'file text textplain', 'text/plain');
T::is($out[3]['css_class'], 'file', 'mime assente: classe generica');

// -----------------------------------------------------------------------------
T::group('Picker — nomi file sicuri');

T::is(Picker::safeFilename('report.pdf'), 'report.pdf', 'nome normale invariato');
T::is(Picker::safeFilename('report finale (v2).pdf'), 'report finale (v2).pdf', 'spazi e parentesi conservati');
T::is(Picker::safeFilename('àèì.txt'), 'àèì.txt', 'accenti conservati');
// Un percorso si riduce al suo ultimo segmento: è il nome del file, non una
// concatenazione dei segmenti.
T::is(Picker::safeFilename('../../etc/passwd'), 'passwd', 'percorso ridotto al nome file');
T::is(Picker::safeFilename('a/b/c.txt'), 'c.txt', 'slash: ultimo segmento');
T::is(Picker::safeFilename('C:\\Users\\x\\c.txt'), 'c.txt', 'percorso Windows: ultimo segmento');
T::is(Picker::safeFilename("nome\0nullo.txt"), 'nomenullo.txt', 'byte nullo rimosso');
T::is(Picker::safeFilename("con\ttab\ne.txt"), 'contabe.txt', 'caratteri di controllo rimossi');
T::is(Picker::safeFilename('.nascosto'), 'nascosto', 'punto iniziale rimosso: nessun file nascosto');

// Stessa funzione, uso diverso: il nome di una NUOVA CARTELLA passa di qui con
// ripiego vuoto. Per un file un nome di ripiego è meglio di un errore; per una
// cartella no, perché chi la crea si aspetta quella che ha scritto — quindi un
// nome che non sopravvive al filtro deve restare vuoto e farsi rifiutare.
T::is(Picker::safeFilename('Fatture 2026', ''), 'Fatture 2026', 'nome di cartella valido invariato');
T::is(Picker::safeFilename('..', ''), '', 'solo punti: nessun nome, la cartella non si crea');
T::is(Picker::safeFilename('   ', ''), '', 'solo spazi: nessun nome');
T::is(Picker::safeFilename('../../fuori', ''), 'fuori', 'tentativo di uscire dalla cartella: resta l\'ultimo segmento');
T::is(Picker::safeFilename(''), 'allegato', 'nome vuoto: fallback');
T::is(Picker::safeFilename('..'), 'allegato', '".." non è un nome file valido');
T::is(Picker::safeFilename('.'), 'allegato', '"." non è un nome file valido');
T::is(Picker::safeFilename('   '), 'allegato', 'solo spazi: fallback');
T::is(Picker::safeFilename('/'), 'allegato', 'solo separatore: fallback');

$long = str_repeat('a', 300) . '.pdf';
$safe = Picker::safeFilename($long);
T::is(strlen($safe) <= 200, true, 'nome lungo troncato');
T::is(substr($safe, -4), '.pdf', 'estensione conservata nel troncamento');

// Il "punto" di un nome tipo "archivio.tar.gz.molto.lungo" non deve essere
// confuso con un'estensione: si conserva solo se breve.
$weird = str_repeat('b', 300) . '.unaestensioneassurdamentelunga';
T::is(strlen(Picker::safeFilename($weird)) <= 200, true, 'pseudo-estensione lunga: comunque entro il limite');

// -----------------------------------------------------------------------------
T::group('Attach — rinomina: estensione conservata');

use ITS\Nextcloud\Files\Attach;

// Il caso che la regola esiste per impedire: si riscrive il nome e si dimentica
// l'estensione. Il file arriverebbe su Nextcloud senza icona, senza anteprima e
// senza applicazione associata.
T::is(Attach::keepExtension('offerta Rossi', 'DOC0001.pdf'), 'offerta Rossi.pdf',
    'nome senza estensione: eredita quella dell\'allegato');

// Chi la scrive ha deciso: la sua vince, anche se diversa dall'originale.
T::is(Attach::keepExtension('note.txt', 'DOC0001.pdf'), 'note.txt',
    'estensione scritta dall\'utente: resta la sua');
T::is(Attach::keepExtension('offerta.pdf', 'DOC0001.pdf'), 'offerta.pdf',
    'stessa estensione: non si raddoppia');

// Una data NON è un'estensione. Senza questo distinguo "verbale del 4.11"
// diventerebbe un file con estensione ".11", cioè senza estensione utile.
T::is(Attach::keepExtension('verbale del 4.11', 'scan.pdf'), 'verbale del 4.11.pdf',
    'coda numerica: non è un\'estensione, si aggiunge quella vera');
T::is(Attach::keepExtension('nota.2', 'scan.pdf'), 'nota.2.pdf',
    'punto seguito da una cifra: non è un\'estensione');

// Un allegato senza estensione non ne inventa una.
T::is(Attach::keepExtension('appunti', 'allegato'), 'appunti',
    'originale senza estensione: niente da ereditare');

// Nomi che non dicono niente: si ricade sull'originale e sarà safeFilename() a
// occuparsi del resto.
T::is(Attach::keepExtension('   ', 'scan.pdf'), 'scan.pdf', 'nome vuoto: resta l\'originale');

// Un punto iniziale fa un file nascosto, non un'estensione: la coda del nome
// non va scambiata per tale.
T::is(Attach::keepExtension('.htaccess', 'scan.pdf'), '.htaccess.pdf',
    'solo un punto iniziale: non conta come estensione');

// Una coda lunghissima è parte del nome, non un'estensione — stesso criterio di
// safeFilename(), che su quel caso tronca senza conservarla.
T::is(Attach::keepExtension('archivio.unaestensioneassurdamentelunga', 'scan.pdf'),
    'archivio.unaestensioneassurdamentelunga.pdf',
    'pseudo-estensione lunga: si aggiunge comunque quella vera');

// -----------------------------------------------------------------------------
T::group('Attach — normalizzazione di $_FILES');

// Tutti i tmp_name sono considerati caricati: is_uploaded_file() è iniettata.
$anyUploaded = static fn (string $p): bool => $p !== '';

// Forma a file MULTIPLI: array paralleli, non array di strutture.
$multi = [
    'name'     => ['a.txt', 'b.pdf'],
    'tmp_name' => ['/tmp/php1', '/tmp/php2'],
    'size'     => [100, 200],
    'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
];

$out = Attach::normalizeUploads($multi, $anyUploaded);
T::is(count($out), 2, 'due file');
T::is($out[0]['name'], 'a.txt', 'primo nome');
T::is($out[0]['tmp_name'], '/tmp/php1', 'primo tmp_name allineato al nome');
T::is($out[1]['name'], 'b.pdf', 'secondo nome');
T::is($out[1]['tmp_name'], '/tmp/php2', 'secondo tmp_name allineato al nome');
T::is($out[1]['size'], 200, 'dimensione allineata');

// Forma a file SINGOLO: campi scalari.
$single = ['name' => 'solo.txt', 'tmp_name' => '/tmp/php9', 'size' => 42, 'error' => UPLOAD_ERR_OK];
$out = Attach::normalizeUploads($single, $anyUploaded);
T::is(count($out), 1, 'file singolo con campi scalari');
T::is($out[0]['name'], 'solo.txt', 'nome del file singolo');
T::is($out[0]['size'], 42, 'dimensione del file singolo');

// Un file in errore non interrompe gli altri: viene scartato.
$withError = [
    'name'     => ['ok.txt', 'troppo-grande.iso', 'ok2.txt'],
    'tmp_name' => ['/tmp/a', '', '/tmp/c'],
    'size'     => [10, 0, 30],
    'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_OK],
];

$out = Attach::normalizeUploads($withError, $anyUploaded);
T::is(count($out), 2, 'il file in errore è scartato, gli altri restano');
T::is($out[0]['name'], 'ok.txt', 'primo valido');
T::is($out[1]['name'], 'ok2.txt', 'il terzo NON slitta al posto del secondo');

// is_uploaded_file false: il file va scartato, altrimenti un tmp_name
// arbitrario farebbe leggere un file del server.
$out = Attach::normalizeUploads($multi, static fn (string $p): bool => $p === '/tmp/php2');
T::is(count($out), 1, 'solo i file effettivamente caricati passano');
T::is($out[0]['name'], 'b.pdf', 'e sono quelli giusti');

$out = Attach::normalizeUploads($multi, static fn (string $p): bool => false);
T::is($out, [], 'nessun file caricato: elenco vuoto');

// Strutture incomplete o vuote non devono far esplodere nulla.
T::is(Attach::normalizeUploads([], $anyUploaded), [], 'array vuoto');
T::is(Attach::normalizeUploads(['name' => 'x.txt'], $anyUploaded), [], 'manca tmp_name');
T::is(
    Attach::normalizeUploads(['name' => ['x'], 'tmp_name' => ['/tmp/x']], $anyUploaded),
    [],
    'manca error: si assume NO_FILE e si scarta, invece di caricare alla cieca'
);

// -----------------------------------------------------------------------------
T::group('Attach::register — dove finisce l\'allegato (Roundcube 1.6 e 1.7)');

use ITS\Nextcloud\NcException;

$file =['path' => '/tmp/itsnc-x', 'name' => 'relazione.pdf', 'size' => 1234, 'mimetype' => 'application/pdf'];

// Roundcube 1.6: nessun insert_uploaded_file; si esegue l'hook e si scrive nella sessione.
$session16 = new class () {
    public array $appended = [];

    public function append(string $key, $id, array $value): void
    {
        $this->appended[] = [$key, $id, $value];
    }
};
$rc16 = new class ($session16) {
    public $plugins;
    public $session;

    public function __construct($session)
    {
        $this->session = $session;
        $this->plugins = new class () {
            public bool $refuse = false;

            public function exec_hook(string $name, array $args): array
            {
                return $this->refuse
                    ? $args + ['status' => false, 'error' => 'troppo grande']
                    : $args + ['status' => true, 'id' => 'att-16'];
            }
        };
    }
};

$a = Attach::register($rc16, $file, 'compose-1');
T::is($a['id'], 'att-16', '1.6: l\'allegato ha l\'id assegnato dall\'hook');
T::is($a['group'], 'compose-1', '1.6: il gruppo è la bozza');
T::is(!isset($a['status']) && !isset($a['abort']), true, '1.6: status e abort non restano nell\'allegato');
T::is($session16->appended[0][0] ?? null, 'compose_data_compose-1.attachments', '1.6: finisce nella sessione, nella bozza giusta');
T::is($session16->appended[0][1] ?? null, 'att-16', '1.6: con il suo id come chiave');

$rc16->plugins->refuse = true;
T::throws(static fn () => Attach::register($rc16, $file, 'compose-1'), NcException::class, '1.6: un rifiuto dell\'hook è un errore');

try {
    Attach::register($rc16, $file, 'compose-1');
} catch (NcException $e) {
    T::is($e->getMessage(), 'troppo grande', '1.6: il motivo di Roundcube arriva all\'utente');
}

T::is(count($session16->appended), 1, '1.6: un rifiuto non scrive nulla in sessione');

// Roundcube 1.7: insert_uploaded_file registra nella tabella uploads; la sessione non si tocca.
$rc17 = new class () {
    public array $calls = [];
    public bool $ok = true;
    public $session;
    public $plugins;

    public function __construct()
    {
        $this->session = new class () {
            public int $touched = 0;

            public function append(): void
            {
                $this->touched++;
            }
        };
    }

    public function insert_uploaded_file(&$data, $hook = null)
    {
        $this->calls[] = [$data['group'] ?? null, $hook];

        if (!$this->ok) {
            $data['error'] = 'quota esaurita';

            return false;
        }

        $data['id'] = 'att-17';
        $data['status'] = true;

        return true;
    }
};

$a = Attach::register($rc17, $file, 'compose-2');
T::is($a['id'], 'att-17', '1.7: l\'allegato ha l\'id assegnato da insert_uploaded_file');
T::is($rc17->calls[0] ?? null, ['compose-2', 'attachment_save'], '1.7: gruppo = bozza, hook attachment_save (non attachment_upload)');
T::is(!isset($a['status']) && !isset($a['abort']), true, '1.7: status e abort non restano nell\'allegato');
T::is($rc17->session->touched, 0, '1.7: la sessione non si tocca (la lista del compose legge dalla tabella)');

$rc17->ok = false;
T::throws(static fn () => Attach::register($rc17, $file, 'compose-2'), NcException::class, '1.7: un rifiuto è un errore');

try {
    Attach::register($rc17, $file, 'compose-2');
} catch (NcException $e) {
    T::is($e->getMessage(), 'quota esaurita', '1.7: il motivo di Roundcube arriva all\'utente');
}

T::group('Share — scadenza come data');

use ITS\Nextcloud\Files\Share;

// Riferimento fisso: 15 marzo 2026, 22:00 UTC. L'ora tarda è deliberata — con un
// calcolo basato sull'ora locale del server la data risulterebbe sfalsata di un
// giorno, ed è l'errore che questi test devono impedire.
$now = strtotime('2026-03-15 22:00:00 UTC');

T::is(Share::dateInDays(30, $now), '2026-04-14', '30 giorni da oggi');
T::is(Share::dateInDays(1, $now), '2026-03-16', 'un giorno: domani');
T::is(Share::dateInDays(0, $now), '2026-03-15', 'zero giorni: oggi');

// Il calcolo inverso deve essere coerente con dateInDays().
T::is(Share::daysUntil('2026-04-14', $now), 30, '30 giorni, ricalcolati dalla data');
T::is(Share::daysUntil('2026-03-16', $now), 1, 'domani vale un giorno');
T::is(Share::daysUntil('2026-03-15', $now), 0, 'oggi vale zero giorni');
T::is(Share::daysUntil('2026-03-14', $now), -1, 'una data passata è negativa, non zero');

// Andata e ritorno su un intervallo ampio: nessuna deriva.
$roundTripOk = true;

for ($d = 1; $d <= 400; $d++) {
    if (Share::daysUntil(Share::dateInDays($d, $now), $now) !== $d) {
        $roundTripOk = false;
        break;
    }
}

T::is($roundTripOk, true, 'dateInDays e daysUntil sono inverse su 400 giorni');

// Il cambio dell'ora legale non deve spostare il conteggio: fra il 15 marzo e il
// 14 aprile 2026 l'Europa passa all'ora estiva.
T::is(
    Share::daysUntil('2026-04-14', strtotime('2026-03-15 00:30:00 UTC')),
    30,
    'il passaggio all\'ora legale non altera il numero di giorni'
);

T::is(Share::normalizeDate('2026-04-14'), '2026-04-14', 'data ISO invariata');
T::is(Share::normalizeDate('  2026-04-14  '), '2026-04-14', 'spazi rimossi');
T::is(Share::normalizeDate(''), null, 'stringa vuota: nessuna scadenza');
T::is(Share::normalizeDate('non-una-data'), null, 'valore non interpretabile scartato');
T::is(Share::normalizeDate('14/04/2026'), null, 'formato ambiguo scartato invece di indovinato');
T::is(Share::daysUntil('non-una-data', $now), null, 'daysUntil su input non valido');

// -----------------------------------------------------------------------------
T::group('Share::describeShare — un file con più link, uno per uno');

// Share normalizzati come li restituisce OcsClient::parsePublicLinks(): due
// link sullo stesso file, uno in sola lettura senza password, l'altro
// modificabile e protetto. describeShare() è la parte che traduce il singolo
// share nella forma che il form di condivisione elenca — è qui che un file
// con più condivisioni deve comparire come più righe, non una sola.
$readOnlyShare = [
    'id' => '10', 'url' => 'http://nextcloud.internal/s/aaa', 'url_known' => true,
    'has_password' => false, 'expiration' => null, 'item_type' => 'file',
    'permissions' => 1, // PERM_READ
];

$editableProtectedShare = [
    'id' => '11', 'url' => 'http://nextcloud.internal/s/bbb', 'url_known' => true,
    'has_password' => true, 'expiration' => '2026-12-31', 'item_type' => 'folder',
    'permissions' => 17, // PERM_READ | PERM_SHARE — Nextcloud aggiunge il bit share da sé
];

$descRO = Share::describeShare('Relazione.pdf', $readOnlyShare);
$descRW = Share::describeShare('Progetti', $editableProtectedShare);

T::is($descRO['id'], '10', 'id riportato, per distinguere le righe');
T::is($descRO['name'], 'Relazione.pdf', 'nome derivato dal percorso');
T::is($descRO['protected'], false, 'primo share: non protetto');
T::is($descRO['editable'], false, 'permissions=1 (solo PERM_READ): non modificabile');
T::is($descRO['is_dir'], false, 'item_type=file: non è una cartella');

T::is($descRW['id'], '11', 'id del secondo share, diverso dal primo');
T::is($descRW['protected'], true, 'secondo share: protetto da password');
T::is($descRW['is_dir'], true, 'item_type=folder: è una cartella');
T::is($descRW['permissions'], 1, 'il bit PERM_SHARE (16) va tolto dal valore esposto: 17 -> 1');
T::is($descRW['editable'], false, 'permissions=17 spogliato del bit share resta 1 (PERM_READ): non modificabile');

// Lo scenario segnalato: tre condivisioni sullo stesso file. describeShare()
// applicato a ciascuna, come fa existing(), deve produrre tre righe distinte
// con lo stesso percorso e id diversi — non una sola come prima di questa
// correzione (che usava OcsClient::findPublicLink(), un solo risultato).
$threeShares = [
    ['id' => '20', 'url' => 'x', 'url_known' => true, 'has_password' => false, 'expiration' => null, 'item_type' => 'file', 'permissions' => 1],
    ['id' => '21', 'url' => 'x', 'url_known' => true, 'has_password' => true, 'expiration' => '2026-06-01', 'item_type' => 'file', 'permissions' => 17],
    ['id' => '22', 'url' => 'x', 'url_known' => true, 'has_password' => false, 'expiration' => '2026-07-01', 'item_type' => 'file', 'permissions' => 1],
];

$described = array_map(
    static fn (array $s): array => Share::describeShare('Templates credits.md', $s),
    $threeShares
);

T::is(count($described), 3, 'tre condivisioni sullo stesso file -> tre righe, non una');
T::is(array_column($described, 'id'), ['20', '21', '22'], 'un id per riga, nell\'ordine ricevuto');
T::is(array_unique(array_column($described, 'path')), ['Templates credits.md'],
    'stesso percorso su tutte le righe: sono condivisioni dello stesso file');

T::group('Share — i tre livelli di permesso del link');

use ITS\Nextcloud\OcsClient;

$READ = OcsClient::PERM_READ;
$EDIT_DIR = OcsClient::PERM_READ | OcsClient::PERM_UPDATE | OcsClient::PERM_CREATE | OcsClient::PERM_DELETE;
$EDIT_FILE = OcsClient::PERM_READ | OcsClient::PERM_UPDATE;

// --- modalita' richiesta, e compatibilita' col vecchio booleano
T::is(Share::modeFrom([]), Share::MODE_READ, 'nessuna opzione -> sola lettura');
T::is(Share::modeFrom(['allow_edit' => true]), Share::MODE_EDIT, 'allow_edit=true -> modifica (compatibilita\')');
T::is(Share::modeFrom(['permission' => 'drop']), Share::MODE_DROP, 'permission=drop -> solo caricamento');
T::is(Share::modeFrom(['permission' => 'DROP']), Share::MODE_DROP, 'il valore non e\' sensibile alle maiuscole');
T::is(Share::modeFrom(['permission' => 'qualunque', 'allow_edit' => true]), Share::MODE_EDIT,
    'valore non riconosciuto -> si guarda il booleano');
T::is(Share::modeFrom(['permission' => 'qualunque']), Share::MODE_READ,
    'valore non riconosciuto e nessun booleano -> sola lettura, il meno permissivo');

// --- sola lettura: nessun gate, nessuna dipendenza dal tipo
T::is(Share::decidePermissions(Share::MODE_READ, true, true, true), [$READ, null],
    'sola lettura su cartella -> 1');
T::is(Share::decidePermissions(Share::MODE_READ, true, true, null), [$READ, null],
    'sola lettura senza conoscere il tipo -> 1, nessuna rete necessaria');

// --- modifica: gate su `upload`, valore diverso per file e cartelle
T::is(Share::decidePermissions(Share::MODE_EDIT, true, false, true), [$EDIT_DIR, null],
    'modifica su CARTELLA -> 15: con 3 il link sembrerebbe scrivibile senza poter creare file');
T::is(Share::decidePermissions(Share::MODE_EDIT, true, false, false), [$EDIT_FILE, null],
    'modifica su FILE -> 3');
T::is(Share::decidePermissions(Share::MODE_EDIT, false, false, true), [$READ, null],
    'istanza senza upload -> declassamento silenzioso a sola lettura');
T::is(Share::decidePermissions(Share::MODE_EDIT, true, false, null), [$READ, null],
    'tipo non determinabile -> sola lettura');

// --- solo caricamento: CREATE nudo, solo su cartelle, e declassamenti dichiarati
T::is(Share::decidePermissions(Share::MODE_DROP, true, true, true), [OcsClient::PERM_CREATE, null],
    'solo caricamento su CARTELLA -> 4 (CREATE senza READ: e\' la forma del file drop)');
T::is(Share::decidePermissions(Share::MODE_DROP, true, true, true)[0] & OcsClient::PERM_READ, 0,
    'il file drop NON contiene READ: con READ il contenuto sarebbe visibile');
T::is(Share::decidePermissions(Share::MODE_DROP, true, false, true), [$READ, 'drop_not_allowed'],
    'istanza senza upload_files_drop -> sola lettura, e il motivo viene detto');
T::is(Share::decidePermissions(Share::MODE_DROP, true, true, false), [$READ, 'drop_needs_folder'],
    'solo caricamento su FILE -> sola lettura: Nextcloud rifiuterebbe la richiesta');
T::is(Share::decidePermissions(Share::MODE_DROP, true, true, null), [$READ, 'drop_unknown_type'],
    'tipo non determinabile -> sola lettura, e il motivo viene detto');
T::is(Share::decidePermissions(Share::MODE_DROP, false, true, true), [OcsClient::PERM_CREATE, null],
    'il file drop dipende dalla PROPRIA capability, non da `upload`');

// -----------------------------------------------------------------------------
// -----------------------------------------------------------------------------
echo "\n";

if (T::$failed === 0) {
    echo "\033[32m" . T::$passed . " test superati.\033[0m\n";
    exit(0);
}

echo "\033[31m" . T::$failed . " test falliti\033[0m, " . T::$passed . " superati.\n";
exit(1);
