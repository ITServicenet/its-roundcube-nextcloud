<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — configurazione del plugin.
 *
 * Legge `$config['its_nextcloud']`, valida e normalizza. Nessuna dipendenza da
 * Roundcube: riceve l'array e lo espone con getter tipizzati, così è testabile
 * senza avviare Roundcube.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Config
{
    public const MAPPING_STRIP_DOMAIN = 'strip_domain';
    public const MAPPING_AS_IS        = 'as_is';

    /**
     * Cartella d'archivio predefinita, relativa alla home dell'utente.
     *
     * Il nome NON segue la lingua dell'interfaccia: la cartella è un oggetto
     * reale sulla home dell'utente, e se dipendesse dalla lingua, cambiarla
     * manderebbe i salvataggi successivi altrove lasciando indietro quelli già
     * fatti — un archivio spezzato in due, in silenzio. Serve un nome solo,
     * uguale per tutti gli utenti dell'istanza.
     *
     * Fra i candidati si è scelto quello che **non può collidere** con una
     * cartella già esistente: `Mail`, `Email` o `Webmail` sono più belli da
     * leggere, ma su una home già in uso rischiano di trovarsi addosso roba di
     * qualcun altro, e due archivi mescolati sono peggio di un nome tecnico.
     *
     * Chi preferisce un nome più umano lo imposta per istanza con
     * `upload_dir`: è lì che la scelta ha senso, perché un'istanza serve
     * di norma un'organizzazione sola, e chi la amministra sa cosa c'è già
     * nelle home.
     *
     * Un solo livello: il nome compare nella voce di menu, e una cartella
     * annidata la allungherebbe senza dire niente di più. Più livelli restano
     * ammessi in configurazione: chi li usa li crea per intero.
     */
    public const DEFAULT_UPLOAD_DIR = 'its-rc-webmail';

    /** URL con cui Roundcube raggiunge Nextcloud lato server, senza slash finale. */
    private string $baseUrl;

    /** URL con cui il browser raggiunge Nextcloud, senza slash finale. */
    private string $publicUrl;

    private string $usernameMapping;
    private string $uploadDir;
    private int $shareExpireDays;
    private int $maxAttachBytes;
    private bool $verifyTls;
    private bool $allowHttp;
    private int $timeout;
    private int $calendarCacheTtl;
    private bool $debug;

    /**
     * @param array $raw contenuto di $config['its_nextcloud']
     * @throws NcConfigException se la configurazione non è utilizzabile
     */
    public function __construct(array $raw)
    {
        $this->allowHttp = (bool) ($raw['allow_http'] ?? false);

        $this->baseUrl = $this->normalizeUrl((string) ($raw['base_url'] ?? ''), 'base_url');

        // public_url vuoto significa "uguale a base_url": è il caso in cui
        // browser e server raggiungono Nextcloud allo stesso indirizzo.
        $publicRaw = trim((string) ($raw['public_url'] ?? ''));
        $this->publicUrl = $publicRaw === ''
            ? $this->baseUrl
            : $this->normalizeUrl($publicRaw, 'public_url');

        // `auth_provider` non esiste più: la credenziale è la app-password e
        // basta. Una configurazione che lo dichiara ancora viene ignorata, non
        // rifiutata: un'istanza non deve smettere di funzionare per una chiave
        // di troppo.

        $mapping = (string) ($raw['username_mapping'] ?? self::MAPPING_STRIP_DOMAIN);

        // `prefs` era una terza modalità, e si comportava esattamente come
        // `as_is`: lo username scelto dall'utente ha la precedenza in OGNI
        // modalità, quindi non c'era niente da scegliere. Un'istanza che la
        // dichiara ancora continua a funzionare.
        if ($mapping === 'prefs') {
            $mapping = self::MAPPING_AS_IS;
        }

        if (!in_array($mapping, [self::MAPPING_STRIP_DOMAIN, self::MAPPING_AS_IS], true)) {
            throw new NcConfigException("username_mapping non valido: $mapping");
        }

        $this->usernameMapping = $mapping;

        // Cartella d'archivio, relativa alla home: gli slash ai bordi sono
        // rumore, e un percorso con traversal va rifiutato subito. Può avere
        // più livelli: chi la configura così la crea per intero.
        //
        // Il ripiego non è più `Mail`: una cartella con quel nome esiste già
        // su molte home per altri motivi, e ci si ritrovavano dentro allegati
        // mai chiesti.
        $this->uploadDir = Path::normalize((string) ($raw['upload_dir'] ?? self::DEFAULT_UPLOAD_DIR));

        $this->shareExpireDays  = max(0, (int) ($raw['share_expire_days'] ?? 30));
        $this->maxAttachBytes   = max(0, (int) ($raw['max_attach_bytes'] ?? 25 * 1024 * 1024));
        $this->verifyTls        = (bool) ($raw['verify_tls'] ?? true);
        $this->timeout          = max(1, (int) ($raw['timeout'] ?? 15));
        $this->calendarCacheTtl = max(0, (int) ($raw['calendar_cache_ttl'] ?? 300));
        $this->debug            = (bool) ($raw['debug'] ?? false);
    }

    /**
     * Valida e normalizza un URL di base.
     *
     * @throws NcConfigException
     */
    private function normalizeUrl(string $url, string $key): string
    {
        $url = rtrim(trim($url), '/');

        if ($url === '') {
            throw new NcConfigException("$key non configurato.");
        }

        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new NcConfigException("$key non è un URL valido: $url");
        }

        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'https' && !($scheme === 'http' && $this->allowHttp)) {
            // Un http:// non intenzionale manderebbe le credenziali in chiaro:
            // meglio un errore evidente che una configurazione insicura che
            // funziona.
            throw new NcConfigException(
                "$key deve usare https:// (attuale: $scheme://). "
                . "Per un lab locale imposta allow_http = true."
            );
        }

        return $url;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function publicUrl(): string
    {
        return $this->publicUrl;
    }

    /** Origin (schema://host:porta) di base_url, per la verifica anti-redirect. */
    public function baseOrigin(): string
    {
        return self::originOf($this->baseUrl);
    }

    public function publicOrigin(): string
    {
        return self::originOf($this->publicUrl);
    }

    /** Estrae l'origin da un URL assoluto. */
    public static function originOf(string $url): string
    {
        $p = parse_url($url);

        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return '';
        }

        $origin = strtolower($p['scheme']) . '://' . strtolower($p['host']);

        if (!empty($p['port'])) {
            $origin .= ':' . $p['port'];
        }

        return $origin;
    }

    /**
     * Riscrive l'origin di un URL restituito da Nextcloud verso public_url.
     *
     * Nextcloud costruisce i link di condivisione sul proprio
     * `overwrite.cli.url`. Quando Roundcube lo raggiunge per un nome interno,
     * quell'URL non è apribile dal browser dell'utente.
     *
     * Un URL con un origin che non corrisponde né a base_url né a public_url
     * viene restituito invariato e segnalato dal chiamante: significa che le
     * due configurazioni divergono, e riscriverlo alla cieca nasconderebbe il
     * disallineamento.
     */
    public function toPublicUrl(string $url): string
    {
        $origin = self::originOf($url);

        if ($origin === '' || $origin === $this->publicOrigin()) {
            return $url;
        }

        if ($origin === $this->baseOrigin()) {
            return $this->publicUrl . substr($url, strlen($this->baseOrigin()));
        }

        return $url;
    }

    /** true se l'URL ha un origin riconosciuto (base o public). */
    public function isKnownOrigin(string $url): bool
    {
        $origin = self::originOf($url);

        return $origin !== '' && ($origin === $this->baseOrigin() || $origin === $this->publicOrigin());
    }

    public function usernameMapping(): string
    {
        return $this->usernameMapping;
    }

    public function uploadDir(): string
    {
        return $this->uploadDir;
    }

    public function shareExpireDays(): int
    {
        return $this->shareExpireDays;
    }

    public function maxAttachBytes(): int
    {
        return $this->maxAttachBytes;
    }

    public function verifyTls(): bool
    {
        return $this->verifyTls;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    public function calendarCacheTtl(): int
    {
        return $this->calendarCacheTtl;
    }

    public function debug(): bool
    {
        return $this->debug;
    }

    /** URL della radice WebDAV dei file dell'utente: vuole l'uid, non il nome di accesso. */
    public function webdavRoot(string $uid): string
    {
        return $this->baseUrl . '/remote.php/dav/files/' . rawurlencode($uid);
    }

    /** URL base dell'API OCS di condivisione. */
    public function ocsSharesUrl(): string
    {
        return $this->baseUrl . '/ocs/v2.php/apps/files_sharing/api/v1/shares';
    }

    /** Endpoint OCS per la verifica dell'identità. */
    public function ocsUserUrl(): string
    {
        return $this->baseUrl . '/ocs/v2.php/cloud/user';
    }

    /**
     * Radice DAV: punto di partenza della discovery CalDAV, e destinatario
     * della ricerca file.
     *
     * La `SEARCH` (RFC 5323) non si manda sulla cartella in cui cercare ma qui,
     * perché è il punto in cui Nextcloud registra il proprio motore di ricerca;
     * la cartella viaggia nel corpo della richiesta come "scope".
     */
    public function davRoot(): string
    {
        return $this->baseUrl . '/remote.php/dav/';
    }

    /**
     * Porta un href DAV a URL assoluto.
     *
     * Gli href nelle risposte DAV sono path assoluti (`/remote.php/dav/...`), ma
     * la specifica ammette anche URL completi: si gestiscono entrambi. HttpClient
     * verificherà comunque che l'origin sia quello configurato.
     */
    public function resolveHref(string $href): string
    {
        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }

        return $this->baseUrl . '/' . ltrim($href, '/');
    }
}
