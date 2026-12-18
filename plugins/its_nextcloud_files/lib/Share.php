<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_files — generazione dei link di condivisione.
 *
 * Un file viene condiviso, non allegato: il messaggio riceve un URL. Utile per
 * i file grandi e per quelli che il destinatario deve poter riscaricare.
 *
 * Due regole di questa implementazione:
 *
 *   - si cerca prima e si crea dopo, così cliccare "condividi" più volte sullo
 *     stesso file aggiorna un link invece di moltiplicarlo — un file può
 *     comunque avere più link attivi (l'istanza può permetterlo, o possono
 *     essere stati creati direttamente su Nextcloud), e `existing()` li
 *     mostra tutti;
 *   - le policy dell'istanza (password obbligatoria, scadenza massima) vengono
 *     lette dalle capabilities e rispettate, non indovinate.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Files;

use ITS\Nextcloud\Client;
use ITS\Nextcloud\NcException;
use ITS\Nextcloud\Path;
use ITS\Nextcloud\SharePolicy;

final class Share
{
    /**
     * Permessi del link pubblico, nei tre livelli che Nextcloud distingue.
     *
     * `drop` e' il "file drop": permesso `CREATE` da solo, senza `READ`. Chi
     * riceve il link puo' caricare e non vede cosa c'e' dentro. Vale solo sulle
     * cartelle: su un file Nextcloud rimuove `CREATE` prima di validare e poi
     * rifiuta la richiesta lamentando permessi mancanti.
     */
    public const MODE_READ = 'read';
    public const MODE_EDIT = 'edit';
    public const MODE_DROP = 'drop';

    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * Genera (o riusa) i link pubblici per un elenco di percorsi.
     *
     * Un percorso che fallisce non interrompe gli altri: si prosegue e si
     * riporta l'esito per ciascuno, perché rifare la selezione da zero per un
     * singolo file negato è un costo inutile per l'utente.
     *
     * Due tipi di errore, tenuti separati perché richiedono reazioni diverse:
     * `policy` sono violazioni delle regole dell'istanza, che l'utente può
     * correggere nel form; `files` sono fallimenti sul singolo oggetto, che non
     * dipendono dai parametri scelti.
     *
     * @param string[] $paths
     * @param array    $options password, expire_days, permission, reuse_id
     *                          (reuse_id: quale link riusare quando il file ne
     *                          ha già più di uno; ignorato con force_new)
     *
     * @return array{links:array<int,array>,policy_errors:string[],file_errors:array<string,string>,permission_notes:array<string,string>,protected_notes:array<string,bool>}
     */
    public function generate(array $paths, array $options = []): array
    {
        $empty = ['links' => [], 'policy_errors' => [], 'file_errors' => [], 'permission_notes' => [], 'protected_notes' => []];

        $policy = $this->client->sharePolicy();

        if (!$policy->linksEnabled()) {
            return ['policy_errors' => ['links_disabled']] + $empty;
        }

        // Creare un secondo link è possibile solo se l'istanza lo consente. Il
        // client non offre la scelta quando `multiple_links` è false, ma la
        // richiesta può arrivare comunque: si rifiuta con un motivo, invece di
        // riusare in silenzio un link che l'utente ha chiesto di NON riusare.
        $forceNew = !empty($options['force_new']);

        if ($forceNew && !$policy->multipleLinks()) {
            return ['policy_errors' => ['multiple_links_disabled']] + $empty;
        }

        $password   = isset($options['password']) ? trim((string) $options['password']) : '';
        $expireDate = $this->resolveExpireDate($options, $policy);

        // La policy ragiona in giorni, l'utente e Nextcloud in date: si converte
        // qui, in un punto solo.
        $expireDays = $expireDate === null ? null : self::daysUntil($expireDate);

        // Validazione locale contro la policy: dà un errore comprensibile
        // prima della chiamata, invece di un 403 generico dopo.
        $violations = $policy->validate($password !== '' ? $password : null, $expireDays);

        if ($violations !== []) {
            return ['policy_errors' => $violations] + $empty;
        }

        $shareOptions = [];

        // La password si passa solo se valorizzata: una stringa vuota
        // *rimuoverebbe* la protezione da un link esistente.
        if ($password !== '') {
            $shareOptions['password'] = $password;
        }

        // null = nessuna scadenza richiesta da noi. Non si manda `expireDate`:
        // così Nextcloud applica la propria eventuale predefinita invece di
        // essere scavalcato da un valore nostro.
        if ($expireDate !== null) {
            $shareOptions['expireDate'] = $expireDate;
        }

        // Id del link da riusare, scelto dall'utente quando il file ne ha già
        // più di uno attivo. Ha senso solo per una selezione di UN file: con
        // più percorsi non c'è un unico "quello giusto" da riusare per
        // ciascuno, e infatti il form lo propone solo in quel caso.
        $reuseId = trim((string) ($options['reuse_id'] ?? ''));
        $reuseId = $reuseId !== '' ? $reuseId : null;

        $links          = [];
        $fileErrors     = [];
        $notes          = [];
        $protectedNotes = [];
        $ocs        = $this->client->ocs();

        foreach ($paths as $path) {
            $path = (string) $path;

            try {
                $normalized = Path::normalize($path);

                if ($normalized === '') {
                    continue;
                }

                $perFile = $shareOptions;

                // I permessi dipendono dal tipo: su un file la sola lettura è
                // l'unico valore sensato; su una cartella la scrittura richiede
                // 15 e che l'istanza consenta l'upload sui link.
                [$perFile['permissions'], $note] = $this->permissionsFor($options, $policy, $normalized);

                // Un "solo caricamento" chiesto e non applicabile non si
                // declassa in silenzio: il link funzionerebbe, ma mostrerebbe
                // il contenuto a chi doveva solo caricare.
                if ($note !== null) {
                    $notes[basename($normalized)] = $note;
                }

                if ($forceNew) {
                    // Creazione diretta: `ensurePublicLink` cercherebbe prima
                    // l'esistente e lo aggiornerebbe, che è l'opposto di quanto
                    // richiesto.
                    $share  = $this->client->run(static fn () => $ocs->createPublicLink($normalized, $perFile));
                    $result = ['created' => true, 'updated' => false];
                } else {
                    // Quale riusare, se il file ne ha più di uno attivo: la
                    // scelta dell'utente nel form. Vuota o assente = nessuna
                    // preferenza, ensurePublicLink ricade sul primo — invariato
                    // per chi ha al più un link, dove non c'è nulla da scegliere.
                    //
                    // Un link protetto da password non si riusa se qui non se ne
                    // imposta una: non è leggibile, e il destinatario riceverebbe
                    // un URL che non può aprire. Si crea un link nuovo (se
                    // l'istanza lo consente) e lo si dice.
                    $allowNew = $policy->multipleLinks();
                    $result   = $this->client->run(
                        static fn () => $ocs->ensurePublicLink($normalized, $perFile, $reuseId, $allowNew)
                    );
                    $share    = $result['share'];

                    if (!empty($result['skippedProtected'])) {
                        $protectedNotes[basename($normalized)] = true;
                    }
                }

                $links[] = [
                    'path'      => $normalized,
                    'name'      => basename($normalized),
                    'url'       => $share['url'],
                    'created'   => $result['created'],
                    'updated'   => $result['updated'],
                    'protected' => $share['has_password'],
                    'expires'   => $share['expiration'],
                    // false significa che l'origin dell'URL non corrisponde né a
                    // base_url né a public_url: le due configurazioni divergono
                    // e il link potrebbe non essere apribile dall'utente.
                    'url_known' => $share['url_known'],
                ];
            } catch (NcException $e) {
                $fileErrors[basename($path)] = $e->getMessage();
            }
        }

        return [
            'links'            => $links,
            'policy_errors'    => [],
            'file_errors'      => $fileErrors,
            'permission_notes' => $notes,
            // file per cui un link protetto da password non è stato riusato
            'protected_notes'  => $protectedNotes,
        ];
    }

    /**
     * Scadenza da applicare, come data `YYYY-MM-DD`.
     *
     * La UI ragiona in date, per coerenza con Nextcloud; il protocollo OCS vuole
     * una data; solo la policy ragiona in giorni. Questo metodo è il confine: da
     * qui in poi si parla di date.
     *
     * Precedenza: la data scelta dall'utente; poi i giorni (accettati per
     * compatibilità con chi chiama in giorni); infine il suggerimento della
     * policy, che a sua volta preferisce il valore del server al default locale.
     *
     * @return string|null null = nessuna scadenza da imporre
     */
    private function resolveExpireDate(array $options, SharePolicy $policy): ?string
    {
        if (array_key_exists('expire_date', $options) && trim((string) $options['expire_date']) !== '') {
            return self::normalizeDate((string) $options['expire_date']);
        }

        // Una data vuota inviata esplicitamente è una scelta: "nessuna
        // scadenza". Distinguerla dalla chiave assente è ciò che permette
        // all'utente di svuotare il campo e ottenere davvero un link senza
        // scadenza, invece di riottenere il suggerimento.
        if (array_key_exists('expire_date', $options)) {
            return null;
        }

        if (array_key_exists('expire_days', $options) && $options['expire_days'] !== '') {
            $days = (int) $options['expire_days'];

            return $days > 0 ? self::dateInDays($days) : null;
        }

        $suggested = $policy->suggestedExpireDays($this->client->config()->shareExpireDays());

        return $suggested === null ? null : self::dateInDays($suggested);
    }

    /**
     * Data a N giorni da oggi, in UTC.
     *
     * UTC perché è il riferimento con cui Nextcloud interpreta `expireDate`:
     * usare il fuso locale del server produrrebbe scadenze sfalsate di un giorno
     * a seconda dell'ora in cui si crea il link.
     */
    public static function dateInDays(int $days, ?int $now = null): string
    {
        return gmdate('Y-m-d', ($now ?? time()) + $days * 86400);
    }

    /**
     * Giorni da oggi alla data indicata, arrotondati per eccesso.
     *
     * Serve solo a validare contro una policy espressa in giorni. Il confronto è
     * fra date, non fra istanti: una scadenza "domani" vale 1 giorno anche se
     * mancano poche ore.
     */
    public static function daysUntil(string $date, ?int $now = null): ?int
    {
        $target = strtotime($date . ' 00:00:00 UTC');

        if ($target === false) {
            return null;
        }

        $today = strtotime(gmdate('Y-m-d', $now ?? time()) . ' 00:00:00 UTC');

        return (int) round(($target - $today) / 86400);
    }

    /**
     * Porta una data nella forma `YYYY-MM-DD`, o null se non interpretabile.
     *
     * Il valore arriva da un `<input type="date">`, ma un client può mandare
     * qualunque cosa: una data non valida non deve diventare una scadenza
     * casuale, quindi si scarta.
     */
    public static function normalizeDate(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : gmdate('Y-m-d', $timestamp);
    }

    /**
     * Link pubblici già attivi per un elenco di percorsi.
     *
     * Mostrarli prima di crearne uno evita la domanda che l'utente si fa
     * guardando il form: "ne sto creando un altro?". La risposta è no —
     * `ensurePublicLink()` riusa — ma senza vederlo non è ovvio.
     *
     * Un percorso può comparire più volte nel risultato, una per ciascun link
     * attivo: niente li limita a uno solo (vedi OcsClient::publicLinks()).
     *
     * Un percorso che fallisce viene semplicemente omesso: è un'informazione
     * accessoria, e un errore qui non deve impedire di condividere.
     *
     * @param string[] $paths
     * @return array<int,array{id:string,path:string,name:string,url:string,protected:bool,expires:?string,url_known:bool,editable:bool,is_dir:bool,permissions:int}>
     */
    public function existing(array $paths): array
    {
        $ocs  = $this->client->ocs();
        $out  = [];

        foreach ($paths as $path) {
            try {
                $normalized = Path::normalize((string) $path);

                if ($normalized === '') {
                    continue;
                }

                $shares = $this->client->run(static fn () => $ocs->publicLinks($normalized));

                foreach ($shares as $share) {
                    $out[] = self::describeShare($normalized, $share);
                }
            } catch (NcException $e) {
                $this->client->log(sprintf(
                    'lettura dei link esistenti di "%s" fallita: %s',
                    $path,
                    $e->getMessage()
                ), 'info');
            }
        }

        return $out;
    }

    /**
     * Forma di uno share pubblico per la UI.
     *
     * Pubblico e senza rete, come dateInDays()/normalizeDate(): è la parte che
     * traduce lo share grezzo (bit dei permessi compresi) nei campi che la UI
     * legge, e va poter verificare senza costruire un OcsClient.
     *
     * @param string $path  percorso già normalizzato del file/cartella
     * @param array  $share share normalizzato restituito da OcsClient
     */
    public static function describeShare(string $path, array $share): array
    {
        return [
            'id'        => $share['id'],
            'path'      => $path,
            'name'      => basename($path),
            'url'       => $share['url'],
            'protected' => $share['has_password'],
            'expires'   => $share['expiration'],
            'url_known' => $share['url_known'],

            // Il bit di scrittura va letto SENZA il PERM_SHARE che Nextcloud
            // aggiunge da sé, altrimenti un link di sola lettura (che torna
            // come 17) risulterebbe modificabile.
            'editable'  => (\ITS\Nextcloud\OcsClient::comparablePermissions((int) $share['permissions'])
                & \ITS\Nextcloud\OcsClient::PERM_UPDATE) !== 0,

            // Tipo dell'oggetto condiviso, così l'elenco distingue un link a
            // una cartella da uno a un file. Lo dichiara lo share stesso:
            // nessuna richiesta aggiuntiva.
            'is_dir'    => ($share['item_type'] ?? '') === 'folder',

            // Permessi grezzi, per la diagnosi: il valore che Nextcloud
            // restituisce non coincide con quello inviato (aggiunge
            // PERM_SHARE), e vederlo aiuta a capire perché.
            'permissions' => \ITS\Nextcloud\OcsClient::comparablePermissions(
                (int) $share['permissions']
            ),
        ];
    }

    /**
     * Permessi del link per un percorso, e l'eventuale declassamento.
     *
     * Tre livelli (`MODE_*`), ciascuno con il proprio gate sulle capabilities:
     *
     *   - `read`  nessun gate: `1` vale identico per file e cartelle;
     *   - `edit`  gate su `files_sharing.public.upload`. Su un FILE serve `3`,
     *             su una CARTELLA `15`: offrire "modifica" su una cartella con
     *             `3` produrrebbe un link che sembra scrivibile e non consente
     *             di creare file;
     *   - `drop`  gate su `files_sharing.public.upload_files_drop`, che è una
     *             capability DIVERSA da `upload`: un'istanza può consentire la
     *             scrittura e non il solo caricamento. Solo su cartelle.
     *
     * Per `edit` la capability `upload` è usata come approssimazione nella
     * direzione RESTRITTIVA: non esiste un flag per la modifica di un singolo
     * file, e fra concedere scrittura dove l'amministratore l'ha disabilitata e
     * non offrirla dove sarebbe lecita, il secondo errore è preferibile.
     *
     * Il tipo dell'oggetto lo dice il SERVER, e solo quando serve: in sola
     * lettura, o quando la capability nega già la richiesta, non si spende una
     * chiamata di rete per percorso.
     *
     * @return array{0:int,1:?string} permessi OCS, e codice del declassamento
     *                                (null se la richiesta è stata rispettata)
     */
    private function permissionsFor(array $options, SharePolicy $policy, string $path): array
    {
        $mode = self::modeFrom($options);

        $needsType = ($mode === self::MODE_EDIT && $policy->uploadAllowed())
            || ($mode === self::MODE_DROP && $policy->fileDropAllowed());

        $isDir = null;

        if ($needsType) {
            // Il client sa già se ha selezionato una cartella, ma farglielo
            // decidere significherebbe lasciare al browser la scelta dei
            // permessi di una condivisione pubblica: un `is_dir` falso
            // trasformerebbe il link a un file in uno con permessi da cartella.
            $webdav = $this->client->webdav();
            $isDir  = $this->client->run(static fn () => $webdav->isDirectory($path));
        }

        return self::decidePermissions(
            $mode,
            $policy->uploadAllowed(),
            $policy->fileDropAllowed(),
            $isDir
        );
    }

    /**
     * Modalità richiesta, con la compatibilità verso il vecchio booleano.
     *
     * Prima della scelta a tre valori esisteva solo `allow_edit`: chi chiama
     * ancora così deve continuare a funzionare, e un valore non riconosciuto
     * ricade sulla sola lettura — il meno permissivo.
     */
    public static function modeFrom(array $options): string
    {
        $mode = strtolower(trim((string) ($options['permission'] ?? '')));

        if (in_array($mode, [self::MODE_READ, self::MODE_EDIT, self::MODE_DROP], true)) {
            return $mode;
        }

        return !empty($options['allow_edit']) ? self::MODE_EDIT : self::MODE_READ;
    }

    /**
     * Decisione pura: dalla modalità, dalle capabilities e dal tipo ai permessi.
     *
     * Separata dalla rete di proposito: è la regola che vale la pena verificare
     * con un test, e qui non serve né un client né un'istanza.
     *
     * Il declassamento è silenzioso per `edit` — comportamento storico, e la UI
     * non offre nemmeno l'opzione quando la capability la nega — mentre per
     * `drop` viene segnalato: un link in sola lettura al posto di un "solo
     * caricamento" mostra a chi lo riceve il contenuto che non doveva vedere, e
     * accorgersene dopo l'invio è troppo tardi.
     *
     * @param bool|null $isDir null = tipo non determinabile
     * @return array{0:int,1:?string}
     */
    public static function decidePermissions(
        string $mode,
        bool $uploadAllowed,
        bool $fileDropAllowed,
        ?bool $isDir
    ): array {
        $readOnly = \ITS\Nextcloud\OcsClient::PERM_READ;

        if ($mode === self::MODE_DROP) {
            if (!$fileDropAllowed) {
                return [$readOnly, 'drop_not_allowed'];
            }

            if ($isDir === null) {
                return [$readOnly, 'drop_unknown_type'];
            }

            if (!$isDir) {
                return [$readOnly, 'drop_needs_folder'];
            }

            // `CREATE` da solo, senza `READ`: è questa la forma che Nextcloud
            // riconosce come file drop. Aggiungere `UPDATE` lo farebbe
            // rifiutare ("Share must have READ permission if UPDATE or DELETE
            // permission is set"), e aggiungere `READ` renderebbe visibile il
            // contenuto, che è esattamente ciò che l'opzione evita.
            return [\ITS\Nextcloud\OcsClient::PERM_CREATE, null];
        }

        if ($mode !== self::MODE_EDIT || !$uploadAllowed || $isDir === null) {
            // Sola lettura: `1` vale identico per file e cartelle. Ci si arriva
            // anche quando l'istanza nega la scrittura o il tipo non è
            // determinabile, che è l'esito meno permissivo fra i possibili.
            return [$readOnly, null];
        }

        return $isDir
            ? [
                \ITS\Nextcloud\OcsClient::PERM_READ
                    | \ITS\Nextcloud\OcsClient::PERM_UPDATE
                    | \ITS\Nextcloud\OcsClient::PERM_CREATE
                    | \ITS\Nextcloud\OcsClient::PERM_DELETE,
                null,
            ]
            : [\ITS\Nextcloud\OcsClient::PERM_READ | \ITS\Nextcloud\OcsClient::PERM_UPDATE, null];
    }

    /**
     * Compone il testo da inserire nel messaggio.
     *
     * Restituisce sia la versione testuale sia quella HTML: è il compositore a
     * scegliere, e produrre entrambe qui evita che il JS faccia formattazione.
     *
     * @param array $links esito di generate()['links']
     * @return array{text:string,html:string}
     */
    public static function formatForMessage(array $links): array
    {
        $textLines = [];
        $htmlItems = [];

        foreach ($links as $link) {
            $url  = (string) $link['url'];
            $name = (string) $link['name'];

            if ($url === '') {
                continue;
            }

            $textLines[] = $name . ': ' . $url;

            // rcube::Q su nome e URL: il nome arriva da Nextcloud e finisce in
            // un contesto HTML.
            $htmlItems[] = sprintf(
                '<a href="%s">%s</a>',
                \rcube::Q($url),
                \rcube::Q($name !== '' ? $name : $url)
            );
        }

        return [
            'text' => implode("\n", $textLines),
            'html' => implode('<br>', $htmlItems),
        ];
    }
}
