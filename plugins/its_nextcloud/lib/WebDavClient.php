<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — client WebDAV per i file dell'utente.
 *
 * Copre quello che serve al perimetro: elencare, scaricare, caricare, creare
 * cartelle. Implementato sui contratti di RFC 4918 e delle estensioni Nextcloud.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class WebDavClient
{
    /** Namespace delle proprietà proprietarie di Nextcloud/ownCloud. */
    private const NS_OC = 'http://owncloud.org/ns';

    /**
     * Risultati restituiti da una ricerca, e tetto invalicabile.
     *
     * Un elenco più lungo non si legge: chi cerca restringe il termine. Il tetto
     * protegge anche il server, visto che il numero arriva da una richiesta.
     */
    public const SEARCH_LIMIT     = 100;
    public const SEARCH_LIMIT_MAX = 500;

    private Config $config;
    private HttpClient $http;
    private string $root;

    public function __construct(Config $config, HttpClient $http, string $ncUsername)
    {
        $this->config = $config;
        $this->http   = $http;
        $this->root   = $config->webdavRoot($ncUsername);
    }

    /**
     * Elenca il contenuto di una cartella.
     *
     * @param string $dir percorso relativo alla home; '' per la radice
     * @return array<int,array> voci ordinate: cartelle prima, poi per nome
     * @throws NcException
     */
    public function listFolder(string $dir = ''): array
    {
        $url = $this->urlFor($dir, true);

        $requestBody = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
  <d:prop>
    <d:resourcetype/>
    <d:getlastmodified/>
    <d:getcontentlength/>
    <d:getcontenttype/>
    <d:getetag/>
    <oc:size/>
    <oc:permissions/>
  </d:prop>
</d:propfind>
XML;

        $response = $this->http->request('PROPFIND', $url, [
            // Depth: 1 e non infinity: su una home grande la risposta sarebbe
            // enorme, e molti server rifiutano infinity.
            'headers' => ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $requestBody,
            'expect'  => [207],
        ]);

        $entries = [];

        foreach ($response->multiStatus() as $item) {
            // Il PROPFIND Depth:1 include la collection stessa. Confrontiamo
            // l'href normalizzato invece di assumere che sia il primo elemento.
            if (Path::hrefMatches($item['href'], parse_url($url, PHP_URL_PATH) ?: $url)) {
                continue;
            }

            $entry = self::entryFromProps($item, $dir);

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return self::sortEntries($entries);
    }

    /**
     * Cerca file e cartelle per nome (RFC 5323, `SEARCH`).
     *
     * Nextcloud espone la ricerca sulla radice del server DAV; la cartella in
     * cui cercare viaggia nel corpo come "scope". Le proprietà richieste sono le
     * stesse del PROPFIND, così le voci risultanti hanno la forma identica a
     * quelle di listFolder() e la UI non deve distinguere i due casi.
     *
     * @param string $term        testo cercato, confrontato con il nome
     * @param string $dir         cartella da cui scendere; '' = tutta la home
     * @param bool   $foldersOnly solo cartelle, per la scelta di una destinazione
     * @param int    $limit       numero massimo di risultati
     *
     * @return array<int,array> voci nella stessa forma di listFolder()
     * @throws NcException
     */
    public function search(string $term, string $dir = '', bool $foldersOnly = false, int $limit = self::SEARCH_LIMIT): array
    {
        $term = trim($term);

        // Una ricerca vuota restituirebbe l'intera home: è il caso in cui il
        // costo è massimo e il risultato inutile.
        if ($term === '') {
            return [];
        }

        // Lo scope è l'URL COMPLETO della cartella, non il suo percorso: il
        // server risolve l'href con `calculateUri()` solo se contiene `://`,
        // altrimenti lo usa alla lettera come percorso dentro l'albero DAV.
        // Passando `/remote.php/dav/files/utente` Nextcloud cerca una cartella
        // chiamata `remote.php` nella radice e risponde 404 — con un messaggio
        // che sembra un file mancante (verificato il 2026-10-08, Nextcloud 32 e
        // 33, `icewind/searchdav` PathHelper::getPathFromUri).
        $scope    = $this->urlFor($dir);
        $rootPath = parse_url($this->root, PHP_URL_PATH) ?: '';

        // davRoot() termina già con lo slash.
        $response = $this->http->request('SEARCH', $this->config->davRoot(), [
            'headers' => ['Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => self::searchBody($scope, $term, $foldersOnly, $limit),
            'expect'  => [207],
        ]);

        $discarded = [];
        $entries   = self::entriesFromSearch($response, $rootPath, $discarded);

        // Il server ha risposto con dei risultati e il plugin non li riconosce
        // come suoi: senza una riga di log questo caso non si
        // distingue da «nessun file corrisponde». Si scrive solo l'inizio
        // dell'href (radice e primi livelli), non il nome del file.
        if ($discarded !== []) {
            $sample = implode('/', array_slice(explode('/', trim($discarded[0], '/')), 0, 5));

            $this->http->log(sprintf(
                'ricerca: %d risultati scartati perché fuori dalla radice %s (primo: /%s/...)',
                count($discarded),
                $rootPath,
                $sample
            ), 'info');
        }

        return $entries;
    }

    /**
     * Voci di una risposta di ricerca.
     *
     * Statica e separata dall'invio perché è la parte che si verifica senza
     * rete: i risultati arrivano da cartelle diverse e il percorso va ricavato
     * dall'href, dove un errore produce voci che puntano al file sbagliato.
     *
     * @return array<int,array> voci nella stessa forma di listFolder()
     */
    public static function entriesFromSearch(Response $response, string $rootPath, ?array &$discarded = null): array
    {
        $entries   = [];
        $discarded = [];

        foreach ($response->multiStatus() as $item) {
            $path = self::relativePath($item['href'], $rootPath);

            // Fuori dalla home dell'utente non può esserci nulla di
            // selezionabile: una voce che non sappiamo collocare si scarta
            // invece di mostrarla con un percorso inventato.
            //
            // Lo scarto si ricorda (non per la home stessa, che è attesa): se
            // il server risponde con dati e non ne esce nessuna voce, il motivo
            // si legge dal log invece di restare «la ricerca non trova nulla».
            if ($path === null) {
                $discarded[] = (string) (parse_url($item['href'], PHP_URL_PATH) ?: $item['href']);
                continue;
            }

            if ($path === '') {
                continue;
            }

            $entry = self::entryFromProps($item, Path::parent($path), $path);

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return self::sortEntries($entries);
    }

    /**
     * Corpo della richiesta di ricerca.
     *
     * Statico e senza rete perché è la parte che si sbaglia: un `<d:where>` mal
     * formato non dà errore evidente, restituisce semplicemente risultati
     * sbagliati.
     *
     * `<d:scope>` con `depth infinity` significa "questa cartella e tutto quello
     * che contiene". Il confronto è `like` su `displayname`, cioè sul nome
     * visualizzato: Nextcloud non consente di cercare sul percorso.
     *
     * @param string $scopeHref URL COMPLETO della cartella (con schema e host),
     *                          non il solo percorso: vedi la nota in search()
     */
    public static function searchBody(string $scopeHref, string $term, bool $foldersOnly, int $limit): string
    {
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $condition = sprintf(
            '<d:like><d:prop><d:displayname/></d:prop><d:literal>%s</d:literal></d:like>',
            $x(self::likePattern($term))
        );

        // Solo cartelle: serve quando si sceglie dove salvare un allegato, dove
        // i file non sono una destinazione possibile.
        if ($foldersOnly) {
            $condition = '<d:and>' . $condition . '<d:is-collection/></d:and>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<d:searchrequest xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">' . "\n"
            . '  <d:basicsearch>' . "\n"
            . '    <d:select><d:prop>'
            . '<d:resourcetype/><d:getlastmodified/><d:getcontentlength/>'
            . '<d:getcontenttype/><d:getetag/><oc:size/><oc:permissions/>'
            . '</d:prop></d:select>' . "\n"
            . '    <d:from><d:scope><d:href>' . $x($scopeHref) . '</d:href>'
            . '<d:depth>infinity</d:depth></d:scope></d:from>' . "\n"
            . '    <d:where>' . $condition . '</d:where>' . "\n"
            . '    <d:orderby><d:order><d:prop><d:displayname/></d:prop><d:ascending/></d:order></d:orderby>' . "\n"
            . '    <d:limit><d:nresults>' . max(1, min(self::SEARCH_LIMIT_MAX, $limit)) . '</d:nresults></d:limit>' . "\n"
            . '  </d:basicsearch>' . "\n"
            . '</d:searchrequest>' . "\n";
    }

    /**
     * Trasforma il testo cercato in un pattern "contiene".
     *
     * `%` e `_` sono caratteri jolly: un file che si chiama "100%.pdf" cercato
     * così com'è restituirebbe tutto. Vanno protetti, insieme alla barra
     * rovesciata che li protegge.
     */
    public static function likePattern(string $term): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
    }

    /**
     * Percorso relativo alla home dell'utente, ricavato dall'href di un
     * risultato.
     *
     * I risultati di una ricerca vengono da cartelle diverse, quindi il percorso
     * non si può comporre dalla cartella richiesta come nell'elenco: va letto
     * dall'href. Il confronto si fa sui percorsi DECODIFICATI, perché server e
     * client possono codificare in modo diverso lo stesso nome.
     *
     * @return string|null null se l'href è fuori dalla home dell'utente
     */
    public static function relativePath(string $href, string $rootPath): ?string
    {
        $path = rawurldecode((string) (parse_url($href, PHP_URL_PATH) ?: ''));
        $root = rawurldecode($rootPath);

        $path = '/' . trim($path, '/');
        $root = '/' . trim($root, '/');

        // Le maiuscole del NOME UTENTE non contano. Il login con cui il plugin
        // si autentica e costruisce la radice può differire da quello che
        // Nextcloud considera l'uid ("Alessandro" contro "alessandro"): per
        // l'elenco delle cartelle Nextcloud ripete nella risposta l'URL richiesto,
        // ma la ricerca restituisce gli href con l'uid canonico, e un confronto
        // che distingue le maiuscole scartava ogni risultato.
        //
        // Il confronto è più largo solo sulle maiuscole, non sul confine: il
        // prefisso deve finire a uno slash, quindi `alice` non diventa `alicia`.
        // Non c'è confusione fra utenti: lo scope della ricerca è la home
        // dell'utente autenticato, e Nextcloud non ammette due account che
        // differiscono solo per le maiuscole.
        $prefix = $root . '/';
        $length = mb_strlen($prefix);

        if (mb_strtolower($path) === mb_strtolower($root)) {
            return '';
        }

        if (mb_strtolower(mb_substr($path, 0, $length)) !== mb_strtolower($prefix)) {
            return null;
        }

        // Il resto del percorso va tenuto com'è: lì le maiuscole sono quelle dei nomi.
        return Path::normalize(mb_substr($path, $length));
    }

    /** Ordinamento comune a elenco e ricerca: cartelle prima, poi per nome. */
    private static function sortEntries(array $entries): array
    {
        usort($entries, static function (array $a, array $b): int {
            if ($a['is_dir'] !== $b['is_dir']) {
                return $a['is_dir'] ? -1 : 1;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return $entries;
    }

    /**
     * Costruisce una voce di elenco dalle proprietà di un <d:response>.
     *
     * @param string|null $path percorso già noto (ricerca); se null si compone
     *                          da $dir e dal nome, come nell'elenco di cartella
     *
     * @return array|null null se la voce non è utilizzabile
     */
    private static function entryFromProps(array $item, string $dir, ?string $path = null): ?array
    {
        $name = Path::basenameFromHref($item['href']);

        if ($name === '') {
            return null;
        }

        $isDir       = false;
        $size        = null;
        $mime        = '';
        $modified    = 0;
        $etag        = '';
        $permissions = '';

        foreach ($item['props'] as $prop) {
            $dav = $prop->children('DAV:');

            if (isset($dav->resourcetype)) {
                // isset() non accetta il risultato di una chiamata: la
                // sottoespressione va assegnata prima.
                $resourceType = $dav->resourcetype->children('DAV:');

                if (isset($resourceType->collection)) {
                    $isDir = true;
                }
            }

            if (isset($dav->getcontentlength) && (string) $dav->getcontentlength !== '') {
                $size = (int) $dav->getcontentlength;
            }

            if (isset($dav->getcontenttype)) {
                $mime = trim((string) $dav->getcontenttype);
            }

            if (isset($dav->getlastmodified)) {
                $modified = (int) strtotime((string) $dav->getlastmodified);
            }

            if (isset($dav->getetag)) {
                $etag = trim((string) $dav->getetag, '"');
            }

            $oc = $prop->children(self::NS_OC);

            // Le cartelle non hanno getcontentlength: la dimensione ricorsiva
            // sta in oc:size.
            if ($size === null && isset($oc->size) && (string) $oc->size !== '') {
                $size = (int) $oc->size;
            }

            if (isset($oc->permissions)) {
                $permissions = (string) $oc->permissions;
            }
        }

        return [
            'name'      => $name,
            'path'      => $path ?? Path::join($dir, $name),
            'is_dir'    => $isDir,
            'size'      => $size ?? 0,
            'mime'      => $isDir ? 'httpd/unix-directory' : ($mime !== '' ? $mime : 'application/octet-stream'),
            'modified'  => $modified,
            'etag'      => $etag,
            // Flag Nextcloud: W scrivibile, D eliminabile, N rinominabile.
            'writable'  => $permissions === '' || strpos($permissions, 'W') !== false,
            'deletable' => strpos($permissions, 'D') !== false,
        ];
    }

    /**
     * Scarica un file scrivendolo su un handle.
     *
     * Streaming e non stringa di ritorno: un file da 200 MB in memoria
     * esaurirebbe il memory_limit del processo PHP.
     *
     * @param resource $sink handle aperto in scrittura
     * @throws NcException
     */
    public function download(string $path, $sink): void
    {
        $this->http->request('GET', $this->urlFor($path), [
            'sink'   => $sink,
            'expect' => [200],
        ]);
    }

    /**
     * Carica un file.
     *
     * @param string|resource $body contenuto, o handle per lo streaming
     * @param bool $overwrite se false un file esistente produce NcConflictException
     *
     * @throws NcConflictException se il file esiste e $overwrite è false
     * @throws NcQuotaException se lo spazio è esaurito
     * @throws NcException
     */
    public function upload(string $path, $body, bool $overwrite = false, ?int $size = null): string
    {
        $headers = ['Content-Type' => 'application/octet-stream'];

        if (!$overwrite) {
            // È questo header a trasformare una sovrascrittura silenziosa in un
            // 412 gestibile. Senza, un PUT su un nome già presente sostituisce
            // il file di qualcun altro senza dirlo.
            $headers['If-None-Match'] = '*';
        }

        $options = [
            'headers' => $headers,
            'body'    => $body,
            'expect'  => [200, 201, 204],
        ];

        if ($size !== null) {
            $options['body_size'] = $size;
        }

        try {
            $response = $this->http->request('PUT', $this->urlFor($path), $options);
        } catch (NcNotFoundException $e) {
            // 404 su PUT significa cartella padre inesistente: la creiamo e
            // ritentiamo una sola volta.
            $parent = Path::parent($path);

            if ($parent === '') {
                throw $e;
            }

            $this->makeFolderRecursive($parent);
            $response = $this->http->request('PUT', $this->urlFor($path), $options);
        }

        return (string) $response->etag();
    }

    /**
     * Crea una cartella.
     *
     * @return bool true se creata, false se esisteva già
     * @throws NcException
     */
    public function makeFolder(string $path): bool
    {
        try {
            $this->http->request('MKCOL', $this->urlFor($path, true), ['expect' => [201]]);

            return true;
        } catch (NcConflictException $e) {
            // 405 Method Not Allowed su MKCOL = la collection esiste già.
            // Non è un errore: è il risultato che volevamo.
            return false;
        }
    }

    /**
     * Crea una cartella e tutti i livelli mancanti.
     *
     * MKCOL non è ricorsivo: `Mail/2026/09` richiede tre chiamate.
     *
     * @throws NcException
     */
    public function makeFolderRecursive(string $path): void
    {
        $segments = explode('/', Path::normalize($path));
        $current  = '';

        foreach ($segments as $segment) {
            $current = Path::join($current, $segment);
            $this->makeFolder($current);
        }
    }

    /** true se il percorso esiste. */
    public function exists(string $path): bool
    {
        try {
            $this->http->request('PROPFIND', $this->urlFor($path), [
                'headers' => ['Depth' => '0'],
                'expect'  => [207],
            ]);

            return true;
        } catch (NcNotFoundException $e) {
            return false;
        }
    }

    /**
     * Dimensione di un file, o null se non determinabile.
     *
     * Usata per decidere se scaricare un allegato o proporre il link, senza
     * iniziare un download che poi va abbandonato.
     */
    public function size(string $path): ?int
    {
        $body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getcontentlength/></d:prop></d:propfind>';

        $response = $this->http->request('PROPFIND', $this->urlFor($path), [
            'headers' => ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        foreach ($response->multiStatus() as $item) {
            foreach ($item['props'] as $prop) {
                $dav = $prop->children('DAV:');

                if (isset($dav->getcontentlength) && (string) $dav->getcontentlength !== '') {
                    return (int) $dav->getcontentlength;
                }
            }
        }

        return null;
    }

    /**
     * L'oggetto è una cartella?
     *
     * Serve alla condivisione: i permessi di un link dipendono dal tipo, e su una
     * cartella la sola scrittura (`3`) produrrebbe un link che sembra scrivibile
     * ma non consente di creare file.
     *
     * Il tipo si chiede al SERVER e non al client: arriva dalla selezione
     * dell'utente, e fidarsene significherebbe far decidere al browser quali
     * permessi assegnare a una condivisione pubblica.
     *
     * @return bool|null null se il tipo non è determinabile
     * @throws NcException
     */
    public function isDirectory(string $path): ?bool
    {
        $body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>';

        $response = $this->http->request('PROPFIND', $this->urlFor($path), [
            'headers' => ['Depth' => '0', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body'    => $body,
            'expect'  => [207],
        ]);

        foreach ($response->multiStatus() as $item) {
            foreach ($item['props'] as $prop) {
                $dav = $prop->children('DAV:');

                if (!isset($dav->resourcetype)) {
                    continue;
                }

                // isset() non accetta il risultato di una chiamata di metodo: la
                // sottoespressione va assegnata prima, altrimenti è un errore a
                // compile-time.
                $resourceType = $dav->resourcetype->children('DAV:');

                return isset($resourceType->collection);
            }
        }

        return null;
    }

    /**
     * Trova un nome libero aggiungendo un suffisso numerico.
     *
     * Alternativa alla sovrascrittura quando l'utente sceglie "rinomina":
     * `report.pdf` diventa `report (1).pdf`.
     */
    public function availableName(string $dir, string $filename, int $maxAttempts = 50): string
    {
        if (!$this->exists(Path::join($dir, $filename))) {
            return $filename;
        }

        $dot       = strrpos($filename, '.');
        $stem      = $dot === false ? $filename : substr($filename, 0, $dot);
        $extension = $dot === false ? '' : substr($filename, $dot);

        for ($i = 1; $i <= $maxAttempts; $i++) {
            $candidate = sprintf('%s (%d)%s', $stem, $i, $extension);

            if (!$this->exists(Path::join($dir, $candidate))) {
                return $candidate;
            }
        }

        throw new NcConflictException('Impossibile trovare un nome libero per ' . $filename);
    }

    /** URL assoluto di un percorso, con ogni segmento codificato. */
    private function urlFor(string $path, bool $trailingSlash = false): string
    {
        $encoded = Path::encode($path);
        $url     = $this->root . ($encoded === '' ? '' : '/' . $encoded);

        return $trailingSlash ? $url . '/' : $url;
    }
}
