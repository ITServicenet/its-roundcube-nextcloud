<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — client per l'API OCS di condivisione.
 *
 * Due scelte di questa implementazione:
 *
 *  - `ensurePublicLink()` cerca prima e crea dopo, così cliccare "condividi"
 *    più volte sullo stesso file aggiorna un link invece di moltiplicarlo —
 *    ma un file può comunque finire con più link attivi, per scelta
 *    dell'istanza (`multiple_links`) o perché creati direttamente da
 *    Nextcloud: `publicLinks()` li restituisce tutti, non solo il primo;
 *  - gli URL restituiti passano da `Config::toPublicUrl()`, perché Nextcloud li
 *    costruisce sul proprio `overwrite.cli.url`, che non è necessariamente
 *    l'indirizzo con cui il browser dell'utente lo raggiunge.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class OcsClient
{
    /** shareType 3 = link pubblico. */
    public const SHARE_TYPE_LINK = 3;

    public const PERM_READ   = 1;
    public const PERM_UPDATE = 2;
    public const PERM_CREATE = 4;
    public const PERM_DELETE = 8;

    /**
     * Bit "share".
     *
     * Nextcloud lo aggiunge da sé ai link pubblici: un link creato con
     * `permissions=1` viene restituito con `17`. Non è una nostra scelta e non
     * va confrontato.
     */
    public const PERM_SHARE = 16;

    private Config $config;
    private HttpClient $http;

    public function __construct(Config $config, HttpClient $http)
    {
        $this->config = $config;
        $this->http   = $http;
    }

    /**
     * Verifica l'identità e restituisce l'uid Nextcloud.
     *
     * È il test da eseguire quando l'utente salva una app-password: dirgli
     * subito che è sbagliata costa una chiamata e gli risparmia di scoprirlo
     * al primo utilizzo.
     *
     * @throws NcException
     */
    public function whoami(): array
    {
        $response = $this->http->request('GET', $this->config->ocsUserUrl() . '?format=json', [
            'headers' => $this->headers(),
            'expect'  => [200],
        ]);

        $data = $response->ocsData();

        return [
            'id'           => (string) ($data['id'] ?? ''),
            'display_name' => (string) ($data['display-name'] ?? $data['displayname'] ?? ''),
            'email'        => (string) ($data['email'] ?? ''),
            'quota'        => $data['quota'] ?? [],
        ];
    }

    /**
     * Policy di condivisione dichiarate dall'istanza.
     *
     * Interroga le capabilities OCS. Non fa cache: la gestisce il chiamante
     * (Client) in sessione, perché è lui a conoscere il ciclo di vita della
     * richiesta.
     *
     * @throws NcException
     */
    public function capabilities(): array
    {
        $response = $this->http->request('GET', $this->config->baseUrl() . '/ocs/v2.php/cloud/capabilities?format=json', [
            'headers' => $this->headers(),
            'expect'  => [200],
        ]);

        $data = $response->ocsData();

        return is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [];
    }

    /**
     * Contesto delle regole: l'app password_policy ne tiene due, e per un link
     * pubblico vale `sharing`. Chiedere con `account` significherebbe generare
     * e convalidare contro le regole sbagliate.
     */
    public const PASSWORD_CONTEXT_SHARING = 'sharing';

    /**
     * Fa generare a Nextcloud una password conforme alle sue regole.
     *
     * Perché al server e non nel browser: `enforceNonCommonPassword` e
     * `enforceHaveIBeenPwned` si verificano contro elenchi che stanno dietro
     * l'istanza. Un generatore locale rispetterebbe le regole misurabili —
     * lunghezza, cifre, simboli, maiuscole — e produrrebbe comunque password
     * che il server rifiuta, cioè il difetto che si vuole togliere.
     *
     * L'URL si costruisce da `baseUrl()`, non dall'URL che le capabilities
     * pubblicano in `password_policy.api`: quello è l'indirizzo PUBBLICO
     * dell'istanza, che in sviluppo è un origin diverso da quello con cui il
     * container la raggiunge, e `HttpClient` rifiuta — giustamente — di mandare
     * la credenziale a un origin che non è il suo.
     *
     * @throws NcException se l'app non c'è (404) o non riesce a produrne una
     */
    public function generatePassword(string $context = self::PASSWORD_CONTEXT_SHARING): string
    {
        $url = $this->config->baseUrl()
            . '/ocs/v2.php/apps/password_policy/api/v1/generate?format=json&context=' . rawurlencode($context);

        // Il 409 è previsto dall'app: il generatore ha prodotto una password che
        // non passa le sue stesse regole e chiede di riprovare. Tre tentativi,
        // poi si dichiara l'errore invece di insistere.
        for ($tentativo = 1; $tentativo <= 3; $tentativo++) {
            $response = $this->http->request('GET', $url, [
                'headers' => $this->headers(),
                'expect'  => [200, 409],
            ]);

            if ($response->status() === 200) {
                $password = (string) ($response->ocsData()['password'] ?? '');

                if ($password !== '') {
                    return $password;
                }
            }
        }

        throw new NcException('Nextcloud non ha prodotto una password conforme alle proprie regole');
    }

    /**
     * Fa convalidare una password dall'istanza, con il motivo del rifiuto.
     *
     * Il motivo arriva già scritto e tradotto dal server (`reason`), e dice
     * cose che noi non potremmo dire: se la password è in un elenco di password
     * violate, o fra il milione più comuni. Mostrarlo è meglio che riscrivere
     * le regole qui e sbagliarle.
     *
     * @return array{passed:bool,reason:?string}
     *
     * @throws NcException
     */
    public function validatePassword(string $password, string $context = self::PASSWORD_CONTEXT_SHARING): array
    {
        $response = $this->http->request(
            'POST',
            $this->config->baseUrl() . '/ocs/v2.php/apps/password_policy/api/v1/validate?format=json',
            [
                'headers' => $this->headers(['Content-Type' => 'application/x-www-form-urlencoded']),
                'body'    => http_build_query(['password' => $password, 'context' => $context]),
                'expect'  => [200],
            ]
        );

        $data   = $response->ocsData();
        $passed = self::boolFrom($data['passed'] ?? false);
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : '';

        return ['passed' => $passed, 'reason' => $reason !== '' ? $reason : null];
    }

    /**
     * `passed` arriva booleano in JSON, ma le risposte OCS in XML lo darebbero
     * come "1"/"0": un cast diretto su "false" darebbe true.
     */
    private static function boolFrom($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'no'], true);
        }

        return (bool) $value;
    }

    /**
     * Tutti i link pubblici attivi per un percorso.
     *
     * Un file può averne più di uno: l'istanza può consentire "più link per
     * oggetto" (`multiple_links`), e comunque nulla impedisce a un utente di
     * crearne altri direttamente da Nextcloud, fuori da questo plugin — che li
     * ha sempre potuti scrivere, ma fino a qui ne leggeva soltanto uno,
     * arbitrariamente il primo restituito dal server. Chi apriva il form dopo
     * aver condiviso da Nextcloud vedeva un elenco incompleto.
     *
     * @return array<int,array> share normalizzati, in ordine di risposta del server
     * @throws NcException
     */
    public function publicLinks(string $path): array
    {
        $query = http_build_query([
            'path'     => '/' . Path::normalize($path),
            'reshares' => 'false',
            'format'   => 'json',
        ]);

        try {
            $response = $this->http->request('GET', $this->config->ocsSharesUrl() . '?' . $query, [
                'headers' => $this->headers(),
                'expect'  => [200],
            ]);
        } catch (NcNotFoundException $e) {
            return [];
        } catch (NcServerMessageException $e) {
            // 404 OCS su percorso senza condivisioni: non è un errore.
            if ((int) $e->getCode() === 404) {
                return [];
            }

            throw $e;
        }

        return $this->parsePublicLinks($response->ocsData());
    }

    /**
     * Estrae e normalizza i link pubblici da una risposta OCS già decodificata.
     *
     * Separato da publicLinks() perché è logica pura, verificabile senza rete —
     * stesso motivo di changesFor(): è il punto dove un difetto di parsing
     * passerebbe inosservato senza un test che gli dia in pasto una risposta con
     * più di un link sullo stesso oggetto.
     *
     * @param array<int,mixed> $ocsData corpo `ocs.data` già decodificato
     * @return array<int,array> share normalizzati, share_type=link soltanto
     */
    public function parsePublicLinks(array $ocsData): array
    {
        $links = [];

        foreach ($ocsData as $share) {
            if (!is_array($share)) {
                continue;
            }

            if ((int) ($share['share_type'] ?? -1) === self::SHARE_TYPE_LINK) {
                $links[] = $this->normalizeShare($share);
            }
        }

        return $links;
    }


    /**
     * Crea un link pubblico.
     *
     * @param array $options password, expireDate (YYYY-MM-DD), permissions
     * @throws NcServerMessageException se una policy dell'istanza lo rifiuta
     * @throws NcException
     */
    public function createPublicLink(string $path, array $options = []): array
    {
        $fields = [
            'path'        => '/' . Path::normalize($path),
            'shareType'   => self::SHARE_TYPE_LINK,
            // Senza permessi espliciti si crea il link meno permissivo: la
            // sola lettura. Chi condivide li passa sempre (Share::generate).
            'permissions' => (int) ($options['permissions'] ?? self::PERM_READ),
        ];

        if (!empty($options['password'])) {
            $fields['password'] = (string) $options['password'];
        }

        $expire = $this->expireDate($options);
        if ($expire !== null) {
            $fields['expireDate'] = $expire;
        }

        $response = $this->http->request('POST', $this->config->ocsSharesUrl() . '?format=json', [
            'headers' => $this->headers(['Content-Type' => 'application/x-www-form-urlencoded']),
            'body'    => http_build_query($fields),
            'expect'  => [200],
        ]);

        return $this->normalizeShare($response->ocsData());
    }

    /**
     * Aggiorna un link esistente.
     *
     * L'API accetta un solo parametro per chiamata, quindi si itera. Passare
     * `password` a stringa vuota rimuove la protezione.
     *
     * @throws NcException
     */
    public function updatePublicLink(string $shareId, array $options): array
    {
        $updates = [];

        if (array_key_exists('password', $options)) {
            $updates['password'] = (string) $options['password'];
        }

        if (array_key_exists('permissions', $options)) {
            $updates['permissions'] = (string) (int) $options['permissions'];
        }

        if (array_key_exists('expireDate', $options) || array_key_exists('expire_days', $options)) {
            $updates['expireDate'] = (string) ($this->expireDate($options) ?? '');
        }

        $last = null;

        foreach ($updates as $field => $value) {
            $response = $this->http->request(
                'PUT',
                $this->config->ocsSharesUrl() . '/' . rawurlencode($shareId) . '?format=json',
                [
                    'headers' => $this->headers(['Content-Type' => 'application/x-www-form-urlencoded']),
                    'body'    => http_build_query([$field => $value]),
                    'expect'  => [200],
                ]
            );

            $last = $response->ocsData();
        }

        if ($last === null) {
            throw new NcException('updatePublicLink chiamata senza parametri da aggiornare.');
        }

        return $this->normalizeShare($last);
    }

    /**
     * Sceglie, fra i link di un file, quello da riusare.
     *
     * Pura, senza rete — stesso motivo di changesFor()/parsePublicLinks(): è la
     * decisione "quale candidato" che ensurePublicLink() applica, isolata per
     * poterla verificare senza costruire una risposta HTTP.
     *
     * Priorità: l'id indicato, se corrisponde a uno dei link attuali; altrimenti
     * il primo della lista — mai un errore, perché un id non più valido (il link
     * scelto nel form è stato eliminato nel frattempo, altrove) non deve
     * impedire di condividere, solo far ricadere sul comportamento di sempre.
     *
     * @param array<int,array> $links          esito di publicLinks()
     * @param string|null      $preferredId    id del link scelto, se l'utente ne ha scelto uno
     */
    public static function pickShare(array $links, ?string $preferredId): ?array
    {
        if ($preferredId !== null && $preferredId !== '') {
            foreach ($links as $link) {
                if ($link['id'] === $preferredId) {
                    return $link;
                }
            }
        }

        return $links[0] ?? null;
    }

    /**
     * Sceglie il link da riusare, escludendo quelli di cui non si conosce la password.
     *
     * Nextcloud non restituisce la password di un link, solo il fatto che c'è.
     * Riusare un link protetto senza impostarne una nuova mette nel messaggio un
     * URL che il destinatario non può aprire: chi scrive non conosce la password
     * e non può dargliela. Il riuso ha senso solo se la password si imposta ADESSO
     * (e quindi è nota), oppure se il link non ne ha.
     *
     * Senza password fornita i link protetti vengono quindi scartati, anche se
     * erano quello scelto o il primo: si riusa un altro link aperto, se c'è.
     *
     * Pura, senza rete, come pickShare().
     *
     * @param array<int,array> $links          esito di publicLinks()
     * @param string|null      $preferredId    id del link scelto nel form
     * @param bool             $passwordGiven  il chiamante imposta una password adesso
     *
     * @return array{share:?array,skippedProtected:bool}
     *         `skippedProtected` è true se un link protetto è stato scartato e la
     *         scelta ricade su un altro o su nessuno: serve a dirlo all'utente.
     */
    public static function pickReusable(array $links, ?string $preferredId, bool $passwordGiven): array
    {
        $picked = self::pickShare($links, $preferredId);

        if ($passwordGiven || $picked === null || empty($picked['has_password'])) {
            return ['share' => $picked, 'skippedProtected' => false];
        }

        $open = array_values(array_filter($links, static fn (array $l): bool => empty($l['has_password'])));

        return ['share' => self::pickShare($open, $preferredId), 'skippedProtected' => true];
    }

    /**
     * Garantisce un link pubblico con i parametri richiesti, riusandolo.
     *
     * Ordine: cerca, poi decide. È l'inverso dell'implementazione che
     * sostituisce, dove ogni click creava una condivisione nuova e su Nextcloud
     * si accumulavano link duplicati che nessuno revocava.
     *
     * Con più link già attivi sullo stesso percorso, "il candidato" non è
     * scontato: $preferredShareId indica QUALE riusare — la scelta fatta
     * dall'utente nel form, quando il file ne ha più di uno. Se non indicato,
     * o se non corrisponde più a nessuno dei link attuali (può essere stato
     * eliminato nel frattempo), si ricade sul primo restituito dal server:
     * comportamento invariato per chi non ha nulla da scegliere.
     *
     * **Un link protetto da password non si riusa senza una password nuova**
     * (vedi pickReusable): la password non è leggibile, quindi chi scrive non
     * potrebbe darla al destinatario. Se tutti i link del file sono protetti si
     * crea un link nuovo; se l'istanza non permette un secondo link
     * (`$allowNew` false) si rifiuta con un motivo, invece di riusare il link
     * inaccessibile.
     *
     * @param bool $allowNew l'istanza consente più link per oggetto
     *
     * @return array{share:array,created:bool,updated:bool,skippedProtected:bool}
     * @throws NcException
     */
    public function ensurePublicLink(
        string $path,
        array $options = [],
        ?string $preferredShareId = null,
        bool $allowNew = true
    ): array {
        $passwordGiven = trim((string) ($options['password'] ?? '')) !== '';

        $pick     = self::pickReusable($this->publicLinks($path), $preferredShareId, $passwordGiven);
        $existing = $pick['share'];

        if ($existing === null) {
            if ($pick['skippedProtected'] && !$allowNew) {
                throw new NcException(
                    'Il file ha già un link protetto da password e non se ne può creare un altro: '
                    . 'imposta una nuova password per riusarlo.'
                );
            }

            return [
                'share'            => $this->createPublicLink($path, $options),
                'created'          => true,
                'updated'          => false,
                'skippedProtected' => $pick['skippedProtected'],
            ];
        }

        $changes = $this->changesFor($existing, $options);

        if ($changes === []) {
            return ['share' => $existing, 'created' => false, 'updated' => false, 'skippedProtected' => $pick['skippedProtected']];
        }

        return [
            'share'            => $this->updatePublicLink((string) $existing['id'], $changes),
            'created'          => false,
            'updated'          => true,
            'skippedProtected' => $pick['skippedProtected'],
        ];
    }

    /**
     * Calcola quali parametri di uno share esistente vanno cambiati.
     *
     * Separato da ensurePublicLink perché è logica pura, verificabile senza
     * rete: è il cuore del riuso e va coperto da test.
     */
    public function changesFor(array $existing, array $options): array
    {
        $changes = [];

        // La password non è leggibile dall'API: si può solo sapere se c'è
        // (`share_with` valorizzato). Quindi si aggiorna solo quando il
        // chiamante ne passa una esplicitamente.
        if (array_key_exists('password', $options)) {
            $wanted = (string) $options['password'];

            if ($wanted !== '' || $existing['has_password']) {
                $changes['password'] = $wanted;
            }
        }

        if (array_key_exists('permissions', $options)) {
            // Il bit PERM_SHARE va ignorato nel confronto: Nextcloud lo aggiunge
            // da sé ai link pubblici, quindi un link creato con `permissions=1`
            // viene restituito con `17`. Confrontando i valori grezzi ogni
            // chiamata risulterebbe una modifica, e il riuso — che è il punto di
            // ensurePublicLink() — non avverrebbe mai.
            $wanted   = self::comparablePermissions((int) $options['permissions']);
            $current  = self::comparablePermissions((int) $existing['permissions']);

            if ($wanted !== $current) {
                $changes['permissions'] = (int) $options['permissions'];
            }
        }

        $wantedExpire = $this->expireDate($options);

        if ($wantedExpire !== null && $wantedExpire !== $existing['expiration']) {
            $changes['expireDate'] = $wantedExpire;
        }

        return $changes;
    }

    /**
     * Permessi in forma confrontabile, senza il bit aggiunto dal server.
     *
     * Usata solo per decidere se un link esistente va aggiornato: il valore da
     * inviare resta quello scelto dal chiamante.
     */
    public static function comparablePermissions(int $permissions): int
    {
        return $permissions & ~self::PERM_SHARE;
    }

    /**
     * Normalizza la scadenza in YYYY-MM-DD.
     *
     * Accetta `expireDate` esplicita oppure `expire_days`; senza nessuna delle
     * due usa il default di configurazione. Restituisce null quando non va
     * impostata alcuna scadenza.
     */
    private function expireDate(array $options): ?string
    {
        if (array_key_exists('expireDate', $options)) {
            $value = trim((string) $options['expireDate']);

            return $value === '' ? null : $this->formatDate($value);
        }

        $days = array_key_exists('expire_days', $options)
            ? (int) $options['expire_days']
            : $this->config->shareExpireDays();

        if ($days <= 0) {
            return null;
        }

        return gmdate('Y-m-d', time() + $days * 86400);
    }

    /** @throws NcException se la data non è interpretabile */
    private function formatDate(string $value): string
    {
        $timestamp = strtotime($value);

        if ($timestamp === false) {
            throw new NcException('Data di scadenza non valida: ' . $value);
        }

        return gmdate('Y-m-d', $timestamp);
    }

    /**
     * Porta uno share nella forma usata dal resto del plugin.
     *
     * L'URL passa da toPublicUrl(): `data.url` è costruito da Nextcloud sul
     * proprio overwrite.cli.url e può non essere raggiungibile dal browser.
     */
    private function normalizeShare(array $share): array
    {
        $rawUrl = (string) ($share['url'] ?? '');
        $url    = $rawUrl !== '' ? $this->config->toPublicUrl($rawUrl) : '';

        return [
            'id'           => (string) ($share['id'] ?? ''),
            'token'        => (string) ($share['token'] ?? ''),
            'url'          => $url,
            'raw_url'      => $rawUrl,
            // false segnala che l'origin non è né base_url né public_url: le due
            // configurazioni divergono e il chiamante deve avvisare invece di
            // inserire un link che l'utente non può aprire.
            'url_known'    => $rawUrl === '' || $this->config->isKnownOrigin($rawUrl),
            'path'         => (string) ($share['path'] ?? ''),
            'permissions'  => (int) ($share['permissions'] ?? 0),
            'has_password' => !empty($share['share_with']),
            'expiration'   => $this->normalizeExpiration($share['expiration'] ?? null),
            'item_type'    => (string) ($share['item_type'] ?? ''),
        ];
    }

    /** Nextcloud restituisce la scadenza come datetime: teniamo la sola data. */
    private function normalizeExpiration($value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : gmdate('Y-m-d', $timestamp);
    }

    /**
     * Header comuni a ogni chiamata OCS.
     *
     * `OCS-APIRequest: true` è obbligatorio: senza, il server risponde 401
     * anche con credenziali valide.
     */
    private function headers(array $extra = []): array
    {
        return ['OCS-APIRequest' => 'true', 'Accept' => 'application/json'] + $extra;
    }
}
