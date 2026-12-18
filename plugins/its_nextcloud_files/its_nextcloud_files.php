<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_files — file Nextcloud dentro la posta.
 *
 * Fase 2 del piano: sfogliare il proprio Nextcloud, allegare un file a un
 * messaggio, salvare un allegato ricevuto. La generazione dei link di
 * condivisione è Fase 3 e non è implementata qui.
 *
 * Tutte le chiamate verso Nextcloud sono server-side (principio P2
 * dell'architettura): il browser parla solo con Roundcube.
 *
 * @license AGPL-3.0-or-later.
 */

declare(strict_types=1);

use ITS\Nextcloud\Files\Attach;
use ITS\Nextcloud\Files\Picker;
use ITS\Nextcloud\Files\Share;
use ITS\Nextcloud\NcAuthException;
use ITS\Nextcloud\NcConflictException;
use ITS\Nextcloud\NcException;
use ITS\Nextcloud\NcNotFoundException;
use ITS\Nextcloud\NcServerMessageException;
use ITS\Nextcloud\Path;
use ITS\Nextcloud\WebDavClient;

class its_nextcloud_files extends rcube_plugin
{
    public $task = 'mail';

    /**
     * Caratteri minimi per cercare.
     *
     * Con uno solo la ricerca restituirebbe mezza home e il taglio dei
     * risultati renderebbe l'esito casuale.
     */
    private const SEARCH_MIN_CHARS = 2;

    /**
     * Ultima cartella in cui l'utente ha salvato un allegato.
     *
     * Preferenza del singolo utente, non impostazione dell'istanza: è una
     * abitudine personale, e due persone che usano la stessa casella archiviano
     * in posti diversi.
     */
    private const PREF_LAST_SAVE_DIR = 'its_nextcloud_files_last_save_dir';

    /** @var rcmail */
    private $rc;

    /** @var its_nextcloud|null */
    private $core;

    public function init(): void
    {
        $this->rc = rcmail::get_instance();

        // Il core fornisce configurazione, credenziali e client. Senza, questo
        // plugin non ha nulla da fare: si disattiva in silenzio invece di
        // sollevare a ogni richiesta.
        $this->require_plugin('its_nextcloud');

        $core = $this->rc->plugins->get_plugin('its_nextcloud');

        if (!$core instanceof its_nextcloud || !$core->isAvailable()) {
            return;
        }

        $this->core = $core;

        // Le classi di questo plugin stanno sotto ITS\Nextcloud\Files\ e vivono
        // in questa directory: l'autoloader del core non può risolverle.
        its_nextcloud::registerLibrary('ITS\\Nextcloud\\Files\\', __DIR__ . '/lib/');

        $this->add_texts('localization/', true);

        $this->register_action('plugin.its_nextcloud_files.list', [$this, 'actionList']);
        $this->register_action('plugin.its_nextcloud_files.search', [$this, 'actionSearch']);
        $this->register_action('plugin.its_nextcloud_files.attach', [$this, 'actionAttach']);
        $this->register_action('plugin.its_nextcloud_files.save', [$this, 'actionSave']);
        $this->register_action('plugin.its_nextcloud_files.attachments', [$this, 'actionAttachments']);
        $this->register_action('plugin.its_nextcloud_files.mkdir', [$this, 'actionMkdir']);
        $this->register_action('plugin.its_nextcloud_files.share', [$this, 'actionShare']);
        $this->register_action('plugin.its_nextcloud_files.password', [$this, 'actionPassword']);
        $this->register_action('plugin.its_nextcloud_files.shares', [$this, 'actionShares']);
        $this->register_action('plugin.its_nextcloud_files.upload_share', [$this, 'actionUploadShare']);

        // La UI serve solo dove c'è qualcosa da fare: composizione e lettura.
        if (in_array($this->rc->action, ['compose', 'show', 'preview', ''], true)) {
            $this->add_hook('render_page', [$this, 'renderPage']);
        }

        // I contenuti nei container vanno aggiunti da init(): i
        // `<roundcube:container>` sono sostituiti quando il template viene
        // parsato, che avviene PRIMA che scatti l'hook render_page. Aggiungerli
        // da lì non produrrebbe nessun errore e nessun effetto — il caso più
        // scomodo da diagnosticare.
        if ($this->rc->action === 'compose') {
            $this->addComposeButton();
        }

        if (in_array($this->rc->action, ['show', 'preview'], true)) {
            $this->addAttachmentMenuItem();
        }
    }

    /**
     * Pulsante "Da Nextcloud" nel pannello "Opzioni e allegati".
     *
     * Il container `composeoptions` è l'unico punto di estensione di quel
     * pannello; il pulsante nativo "Allega un file" è scritto direttamente nel
     * template, senza container adiacente. Il JS sposta quindi questo pulsante
     * accanto a quello nativo, e se la struttura della skin è diversa lo lascia
     * dov'è: resta comunque nello stesso pannello.
     */
    private function addComposeButton(): void
    {
        $this->api->add_content(
            html::div(
                ['class' => 'its-nc-attach', 'id' => 'its-nc-attach'],
                html::tag('button', [
                    'type'    => 'button',
                    'class'   => 'btn btn-secondary its-nc-pick',
                    'id'      => 'its-nc-pick-button',
                    'tabindex' => '2',
                    'onclick' => sprintf(
                        "return %s.command('plugin.its_nextcloud_files.pick', '', this, event)",
                        rcmail_output::JS_OBJECT_NAME
                    ),
                ], rcube::Q($this->gettext('from_nextcloud')))
            ),
            'composeoptions'
        );
    }

    /**
     * Voci di salvataggio nel menu di un allegato ricevuto.
     *
     * Tre comandi, in ordine di frequenza d'uso: il caso normale è archiviare
     * dove si archivia sempre, e per quello non serve nessun dialogo. Scegliere
     * la cartella è l'eccezione, e sta in fondo.
     */
    private function addAttachmentMenuItem(): void
    {
        // I due salvataggi immediati dicono DOVE finisce il file: non aprono
        // niente, quindi la destinazione va letta prima di premere, non
        // scoperta dal messaggio di esito dopo.
        $dir = $this->archiveDir();

        $items = [
            ['save-attachment', $this->labelWithDir('save_to_nextcloud', $dir), 'its-nc-save-attachment'],
            ['save-all', $this->labelWithDir('save_all_to_nextcloud', $dir), 'its-nc-save-all'],
            ['save-choose', 'its_nextcloud_files.save_choose_folder', 'its-nc-save-choose'],
        ];

        foreach ($items as [$command, $label, $id]) {
            $this->api->add_content(
                html::tag('li', ['role' => 'menuitem'], $this->rc->output->button([
                    'command'  => 'plugin.its_nextcloud_files.' . $command,
                    'type'     => 'link-menuitem',
                    'label'    => $label,
                    'class'    => 'icon its-nc-save disabled',
                    'classact' => 'icon its-nc-save active',
                    'id'       => $id,
                ])),
                'attachmentmenu'
            );
        }
    }

    /**
     * Etichetta che nomina la cartella d'archivio, e sua chiave.
     *
     * `rcmail_output_html::button()` vuole la CHIAVE di un'etichetta, non un
     * testo: passandogli una frase già composta mostrerebbe
     * `[Salva su Nextcloud → its-rc-webmail]`, perché la cerca fra le traduzioni e non
     * la trova. E la frase non può stare nei file di traduzione, perché contiene
     * un valore di configurazione.
     *
     * La via supportata è `gettext()` stesso: ricevendo il testo per una lingua
     * lo memorizza sotto quel nome e da lì in poi lo restituisce. Si registra
     * come `en_us` perché il testo arriva già tradotto — è il risultato del
     * nostro `gettext()` nella lingua dell'utente.
     *
     * @return string la chiave da passare a button()
     */
    private function labelWithDir(string $key, string $dir): string
    {
        $fullKey = 'its_nextcloud_files.' . $key . '_dir';

        $this->rc->gettext([
            'name'  => $fullKey,
            'en_us' => $this->gettext(['name' => $key, 'vars' => ['dir' => $dir]]),
        ]);

        return $fullKey;
    }

    /**
     * Inietta asset, etichette e voci di menu.
     *
     * Un solo punto di innesto per entrambi i casi d'uso, così le etichette
     * client-side vengono registrate una volta sola.
     */
    public function renderPage(array $args): array
    {
        if ($args['template'] !== 'compose' && $args['template'] !== 'message' && $args['template'] !== 'mail') {
            return $args;
        }

        $this->include_script('assets/files.js');
        $this->include_stylesheet($this->local_skin_path() . '/files.css');

        $this->rc->output->add_label(
            'its_nextcloud_files.picker_title_attach',
            'its_nextcloud_files.picker_title_save',
            'its_nextcloud_files.attach',
            'its_nextcloud_files.save_here',
            'its_nextcloud_files.cancel',
            'its_nextcloud_files.loading',
            'its_nextcloud_files.empty_folder',
            'its_nextcloud_files.no_selection',
            'its_nextcloud_files.too_large',
            'its_nextcloud_files.not_writable',
            'its_nextcloud_files.conflict_prompt',
            'its_nextcloud_files.conflict_rename',
            'its_nextcloud_files.conflict_overwrite',
            'its_nextcloud_files.attaching',
            'its_nextcloud_files.saving',

            // condivisione
            'its_nextcloud_files.insert_link',
            'its_nextcloud_files.share_title',
            'its_nextcloud_files.share_password',
            'its_nextcloud_files.share_expire_date',
            'its_nextcloud_files.share_files_count',
            'its_nextcloud_files.share_files_count_one',
            'its_nextcloud_files.sharing',
            'its_nextcloud_files.password_optional_hint',
            'its_nextcloud_files.password_required_hint',
            'its_nextcloud_files.password_min_hint',
            'its_nextcloud_files.password_generate',
            'its_nextcloud_files.password_generating',
            'its_nextcloud_files.password_generated',
            'its_nextcloud_files.password_checking',
            'its_nextcloud_files.password_rejected',
            'its_nextcloud_files.password_rules_hint',
            'its_nextcloud_files.password_rule_upper_lower',
            'its_nextcloud_files.password_rule_numeric',
            'its_nextcloud_files.password_rule_special',
            'its_nextcloud_files.password_rule_non_common',
            'its_nextcloud_files.password_rule_breached',
            'its_nextcloud_files.expire_suggested_hint',
            'its_nextcloud_files.expire_current_hint',
            'its_nextcloud_files.expire_optional_date_hint',
            'its_nextcloud_files.expire_enforced_date_hint',
            'its_nextcloud_files.insert_failed',
            'its_nextcloud_files.policy_links_disabled',
            'its_nextcloud_files.policy_password_required',
            'its_nextcloud_files.policy_expire_required',

            // condivisioni già attive e scelta riuso/nuovo
            'its_nextcloud_files.share_existing_title',
            'its_nextcloud_files.share_has_password',
            'its_nextcloud_files.share_expires_on',
            'its_nextcloud_files.share_no_expiry',
            'its_nextcloud_files.share_allows_edit',
            'its_nextcloud_files.share_no_password',
            'its_nextcloud_files.share_read_only',
            'its_nextcloud_files.share_is_folder',
            'its_nextcloud_files.folders_share_only',
            'its_nextcloud_files.folders_not_attached',
            'its_nextcloud_files.share_mode_reuse',
            'its_nextcloud_files.share_mode_new',
            'its_nextcloud_files.share_mode_reuse_multi',
            'its_nextcloud_files.share_mode_new_multi',
            'its_nextcloud_files.selection_count',
            'its_nextcloud_files.selection_count_one',
            'its_nextcloud_files.selection_clear',
            'its_nextcloud_files.selection_show',
            'its_nextcloud_files.selection_hide',
            'its_nextcloud_files.selection_remove',
            'its_nextcloud_files.share_single_link_only',
            'its_nextcloud_files.share_multiple_existing_hint',
            'its_nextcloud_files.share_password_will_change',
            'its_nextcloud_files.share_protected_reuse_help',
            'its_nextcloud_files.share_reuse_needs_password',
            'its_nextcloud_files.share_reuse_needs_password_no_new',

            // permessi
            'its_nextcloud_files.share_allow_edit',
            'its_nextcloud_files.share_allow_edit_hint',
            'its_nextcloud_files.share_perm_read',
            'its_nextcloud_files.share_perm_edit',
            'its_nextcloud_files.share_perm_drop',
            'its_nextcloud_files.share_perm_drop_hint',
            'its_nextcloud_files.policy_expire_too_far',

            // allegato grande
            'its_nextcloud_files.too_large_title',
            'its_nextcloud_files.too_large_prompt',
            'its_nextcloud_files.upload_and_share',
            'its_nextcloud_files.uploading_to_nextcloud',
            'its_nextcloud_files.upload_failed',
            'its_nextcloud_files.upload_rejected_by_server'
        );

        $this->rc->output->set_env('its_nextcloud_files', [
            // Due destinazioni diverse, e vanno tenute distinte.
            //
            // `start_dir` è dove si APRE il selettore: l'ultima cartella usata
            // da questo utente, perché chi sceglie di scegliere riprende da
            // dove era rimasto.
            //
            // `archive_dir` è la cartella d'archivio dell'istanza: ci finisce
            // tutto quello che si salva SENZA scegliere — "Salva su Nextcloud"
            // e i file caricati al posto di un allegato troppo grande. Nomi
            // distinti perché i due valori si sono già scambiati di posto: il
            // dialogo dell'allegato grande annunciava l'ultima cartella usata
            // mentre il file finiva nell'archivio.
            'start_dir'     => $this->lastSaveDir(),
            'archive_dir'   => $this->archiveDir(),
            'max_attach'    => $this->core->client()->config()->maxAttachBytes(),
            'nextcloud_url' => $this->core->client()->config()->publicUrl(),

            // La policy serve già alla prima intercettazione di un allegato
            // grande, che può avvenire prima di aprire il selettore: senza,
            // il form non saprebbe se la password è obbligatoria.
            'policy'        => $this->policyPayload(),
        ]);

        return $args;
    }

    // -------------------------------------------------------------------------
    // Azioni
    // -------------------------------------------------------------------------

    /**
     * Policy nella forma che serve alla UI, con le scadenze già come date.
     *
     * Il form mostra una data e non un numero di giorni, per coerenza con la UI
     * di Nextcloud: la conversione sta qui e non nel JS perché il riferimento è
     * UTC — quello con cui Nextcloud interpreta `expireDate` — e calcolarla nel
     * browser la sfaserebbe di un giorno a seconda del fuso del client.
     *
     * `expire_suggested_date` è il valore da **preselezionare**: viene dalla
     * policy dell'istanza quando c'è, altrimenti dal default di configurazione.
     * Senza di esso il campo resterebbe vuoto anche con un default configurato.
     */
    private function policyPayload(): array
    {
        $policy    = $this->core->client()->sharePolicy();
        $payload   = $policy->toArray();
        $suggested = $policy->suggestedExpireDays($this->core->client()->config()->shareExpireDays());
        $maxDays   = $policy->maxExpireDays();

        $payload['expire_suggested_days'] = $suggested;
        $payload['expire_suggested_date'] = $suggested === null ? null : Share::dateInDays($suggested);
        $payload['expire_max_date']       = $maxDays === null ? null : Share::dateInDays($maxDays);

        // Il minimo utile è domani: una scadenza "oggi" produce un link già
        // scaduto, e Nextcloud la rifiuta.
        $payload['expire_min_date'] = Share::dateInDays(1);

        return $payload;
    }

    /**
     * Link pubblici già attivi per i percorsi selezionati.
     *
     * Azione separata dal form perché richiede una chiamata OCS per percorso:
     * farla all'apertura del selettore, su ogni cartella, sarebbe uno spreco.
     */
    public function actionShares(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));
            $this->rc->output->send();

            return;
        }

        $paths = rcube_utils::get_input_value('_paths', rcube_utils::INPUT_POST, true);

        if (!is_array($paths)) {
            $paths = ($paths !== null && $paths !== '') ? [$paths] : [];
        }

        $shares = [];

        try {
            if ($paths !== []) {
                $shares = (new Share($this->core->client()))->existing($paths);
            }
        } catch (NcException $e) {
            // Non è un errore bloccante: il form si apre comunque, senza
            // l'elenco. Impedire la condivisione perché non si è potuto leggere
            // un'informazione accessoria sarebbe sproporzionato.
            $this->log('lettura dei link esistenti fallita: ' . $e->getMessage());
        }

        foreach ($shares as &$share) {
            $share['expires_label'] = $share['expires'] !== null
                ? $this->rc->format_date($share['expires'], (string) $this->rc->config->get('date_format', 'Y-m-d'), false)
                : '';
        }

        unset($share);

        $this->rc->output->command('plugin.its_nextcloud_files.shares', [
            'shares' => $shares,
            'policy' => $this->policyPayload(),
        ]);

        $this->rc->output->send();
    }

    /** Elenca una cartella di Nextcloud. */
    public function actionList(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $dir  = (string) rcube_utils::get_input_value('_dir', rcube_utils::INPUT_POST, true);
        $mode = (string) rcube_utils::get_input_value('_mode', rcube_utils::INPUT_POST);
        $mode = $mode === Picker::MODE_SAVE ? Picker::MODE_SAVE : Picker::MODE_ATTACH;

        try {
            $client = $this->core->client();
            $webdav = $client->webdav();

            try {
                $entries = $client->run(static fn () => $webdav->listFolder($dir));
            } catch (NcNotFoundException $e) {
                // La cartella di partenza può non esistere: è il caso della
                // destinazione configurata su un'istanza nuova, o di una
                // cartella cancellata dopo esserci stato salvato qualcosa.
                // Mostrare un errore e un selettore vuoto bloccherebbe
                // un'operazione che la radice permette benissimo.
                if ($dir === '') {
                    throw $e;
                }

                // La cartella d'ARCHIVIO fa eccezione: è nostra, la crea il
                // primo salvataggio, e aprire il selettore prima di aver mai
                // salvato nulla non è un buon motivo per dirottare l'utente
                // nella radice con un avviso. La si crea e si prosegue in
                // silenzio: il risultato è quello che l'utente si aspetta di
                // vedere, una cartella vuota con il nome giusto.
                if ($dir === $this->archiveDir()) {
                    $client->run(static function () use ($webdav, $dir): void {
                        $webdav->makeFolderRecursive($dir);
                    });

                    $entries = $client->run(static fn () => $webdav->listFolder($dir));
                } else {
                    $this->rc->output->command('display_message', $this->text([
                        'name' => 'folder_missing_fallback',
                        'vars' => ['dir' => $dir],
                    ]), 'warning');

                    // La destinazione memorizzata non esiste più: dimenticarla
                    // evita di riproporla a ogni apertura.
                    if ((string) $this->rc->config->get(self::PREF_LAST_SAVE_DIR, '') === $dir) {
                        $this->rc->user->save_prefs([self::PREF_LAST_SAVE_DIR => '']);
                    }

                    // Il nome della cartella mancante viaggia con l'elenco: il
                    // pulsante "Nuova cartella" lo propone già scritto, così
                    // crearla è un clic invece di una digitazione.
                    $missing = $dir;
                    $dir     = '';
                    $entries = $client->run(static fn () => $webdav->listFolder(''));
                }
            }

            $this->listResult($dir, $entries, $mode, $missing ?? '');
        } catch (NcException $e) {
            // Il dettaglio del server resta nel log: all'utente arriva un
            // messaggio generico, e senza questa riga la causa di un elenco
            // vuoto non sarebbe ricostruibile.
            $this->log('elenco della cartella non disponibile: ' . $e->getMessage());
            $this->fail($this->messageFor($e));
        }

        $this->rc->output->send();
    }

    /**
     * Manda al selettore il contenuto di una cartella.
     *
     * Sta in un metodo perché actionList() ha due uscite riuscite — la cartella
     * chiesta, e la cartella d'archivio appena creata — e due copie dello stesso
     * payload divergerebbero alla prima aggiunta.
     *
     * @param array  $entries voci come le restituisce WebDavClient
     * @param string $missing cartella chiesta e non trovata, '' se tutto a posto
     */
    private function listResult(string $dir, array $entries, string $mode, string $missing): void
    {
        $rc     = $this->rc;
        $client = $this->core->client();

        $this->rc->output->command('plugin.its_nextcloud_files.list_result', [
            'dir'         => $dir,
            'missing_dir' => $missing,
            'mode'        => $mode,
            'breadcrumbs' => Picker::breadcrumbs($dir, $this->gettext('root_label')),
            'entries'     => Picker::formatEntries(
                $entries,
                $mode,
                $mode === Picker::MODE_ATTACH ? $client->config()->maxAttachBytes() : 0,
                static fn (int $ts): string => $rc->format_date($ts),
                static fn (int $bytes): string => $rc->show_bytes($bytes),
                $this->gettext('root_label')
            ),

            // La policy viaggia con l'elenco: il form di condivisione ne ha
            // bisogno e la cache è in sessione, quindi non costa una chiamata
            // di rete in più.
            'policy' => $this->policyPayload(),
        ]);
    }

    /**
     * Cerca file o cartelle per nome.
     *
     * Gemella di actionList(): stessa forma del payload, così la UI riusa il
     * rendering e la selezione resta valida passando dalla ricerca alla
     * navigazione e viceversa.
     *
     * L'ambito predefinito è l'intera home, che è ciò che ci si aspetta da un
     * campo di ricerca; `_scope=dir` lo restringe alla cartella in cui si sta
     * navigando, per chi sa dove guardare.
     */
    public function actionSearch(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $term  = (string) rcube_utils::get_input_value('_term', rcube_utils::INPUT_POST, true);
        $dir   = (string) rcube_utils::get_input_value('_dir', rcube_utils::INPUT_POST, true);
        $mode  = (string) rcube_utils::get_input_value('_mode', rcube_utils::INPUT_POST);
        $scope = (string) rcube_utils::get_input_value('_scope', rcube_utils::INPUT_POST);

        $mode = $mode === Picker::MODE_SAVE ? Picker::MODE_SAVE : Picker::MODE_ATTACH;
        $term = trim($term);

        // Sotto i due caratteri la ricerca restituirebbe mezza home: non è un
        // errore dell'utente, è una richiesta che non ha ancora senso eseguire.
        if (mb_strlen($term) < self::SEARCH_MIN_CHARS) {
            $this->fail($this->gettext([
                'name' => 'search_too_short',
                'vars' => ['min' => self::SEARCH_MIN_CHARS],
            ]));
            $this->rc->output->send();

            return;
        }

        // L'ambito "cartella corrente" vale solo se si sta davvero in una
        // cartella: alla radice coincide con tutta la home.
        $searchDir = $scope === 'dir' ? $dir : '';

        try {
            $client = $this->core->client();
            $webdav = $client->webdav();

            // In modalità salva si cerca una destinazione: i file non lo sono,
            // e scartarli sul server costa meno che mostrarli e poi filtrarli.
            $foldersOnly = $mode === Picker::MODE_SAVE;

            $entries = $client->run(
                static fn () => $webdav->search($term, $searchDir, $foldersOnly)
            );

            $rc = $this->rc;

            $this->rc->output->command('plugin.its_nextcloud_files.search_result', [
                'dir'   => $dir,
                'mode'  => $mode,
                'term'  => $term,
                'scope' => $searchDir === '' ? 'home' : 'dir',

                // Le briciole restano quelle della cartella in cui si tornerà
                // chiudendo la ricerca: la posizione di navigazione non cambia.
                'breadcrumbs' => Picker::breadcrumbs($dir, $this->gettext('root_label')),
                'entries'     => Picker::formatEntries(
                    $entries,
                    $mode,
                    $mode === Picker::MODE_ATTACH ? $client->config()->maxAttachBytes() : 0,
                    static fn (int $ts): string => $rc->format_date($ts),
                    static fn (int $bytes): string => $rc->show_bytes($bytes),
                    $this->gettext('root_label')
                ),

                // Risultati tagliati: va detto, altrimenti l'utente conclude che
                // il file cercato non esiste.
                'truncated' => count($entries) >= WebDavClient::SEARCH_LIMIT,
                'policy'    => $this->policyPayload(),
            ]);
        } catch (NcException $e) {
            // All'utente arriva un messaggio generico; nel log serve il dettaglio
            // del server, perché i modi in cui una ricerca può essere rifiutata
            // (ambito non valido, proprietà non interrogabile, metodo non
            // instradato dal proxy) si distinguono solo da lì.

            $this->fail($this->messageFor($e));
        }

        $this->rc->output->send();
    }

    /** Allega uno o più file di Nextcloud alla bozza. */
    public function actionAttach(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $composeId = (string) rcube_utils::get_input_value('_id', rcube_utils::INPUT_POST);
        $paths     = rcube_utils::get_input_value('_paths', rcube_utils::INPUT_POST, true);

        if (!is_array($paths)) {
            $paths = $paths !== null && $paths !== '' ? [$paths] : [];
        }

        // La bozza deve esistere in sessione: senza, l'allegato non avrebbe dove
        // essere registrato e resterebbe orfano sul disco.
        if ($composeId === '' || empty($_SESSION['compose_data_' . $composeId])) {
            $this->fail($this->gettext('compose_expired'));

            return;
        }

        if ($paths === []) {
            $this->fail($this->gettext('no_selection'));

            return;
        }

        $attach   = new Attach($this->core->client(), $this->rc);
        $attached = 0;
        $errors   = [];

        // Un file che fallisce non deve interrompere gli altri: si prosegue e
        // si riepiloga alla fine.
        foreach ($paths as $path) {
            try {
                $attachment = $attach->fromNextcloud((string) $path, $composeId);
                $this->emitAttachment($attachment);
                $attached++;
            } catch (NcException $e) {
                $errors[] = basename((string) $path) . ': ' . $this->messageFor($e);
                $this->log('allega "' . $path . '" fallito: ' . $e->getMessage());
            }
        }

        if ($attached > 0) {
            $this->rc->output->command(
                'display_message',
                $this->text(['name' => 'attached_ok', 'vars' => ['n' => $attached]]),
                'confirmation'
            );

            // Roundcube salva la bozza automaticamente: gli allegati appena
            // aggiunti devono entrare nel prossimo salvataggio.
            $this->rc->output->command('auto_save_start', false);
        }

        foreach ($errors as $error) {
            $this->rc->output->command('display_message', rcube::Q($error), 'error');
        }

        $this->rc->output->command('plugin.its_nextcloud_files.attach_done', ['ok' => $attached]);
        $this->rc->output->send();
    }

    /**
     * Genera link pubblici per i file scelti e li inserisce nel messaggio.
     *
     * Non scarica nulla: il file resta su Nextcloud. È la via per gli allegati
     * grandi e per quelli che il destinatario deve poter riscaricare.
     */
    /**
     * Genera o fa convalidare la password di un link, chiedendolo a Nextcloud.
     *
     * Perché passare dal server e non generarla nel browser: due delle regole
     * dell'istanza — password fra le più comuni, password presente in elenchi
     * di violazioni — si verificano contro dati che stanno dietro Nextcloud.
     * Una password generata qui rispetterebbe solo le regole misurabili e
     * potrebbe comunque essere rifiutata, che è il difetto da togliere.
     *
     * La password non viene mai scritta nei log, nemmeno in caso di errore: di
     * un rifiuto si registra il motivo, che il server formula senza citarla.
     */
    public function actionPassword(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $op     = (string) rcube_utils::get_input_value('_op', rcube_utils::INPUT_POST);
        $client = $this->core->client();
        $ocs    = $client->ocs();

        try {
            if ($op === 'generate') {
                $password = $client->run(static fn (): string => $ocs->generatePassword());

                $this->rc->output->command('plugin.its_nextcloud_files.password_result', [
                    'op'       => 'generate',
                    'password' => $password,
                ]);
            } else {
                // `true` come terzo argomento NON abilita l'HTML: evita che la
                // sanificazione tocchi i caratteri che una password può
                // legittimamente contenere.
                $password = (string) rcube_utils::get_input_value('_password', rcube_utils::INPUT_POST, true);

                if (trim($password) === '') {
                    $this->rc->output->command('plugin.its_nextcloud_files.password_result', [
                        'op'     => 'validate',
                        'passed' => true,
                    ]);
                    $this->rc->output->send();

                    return;
                }

                $esito = $client->run(static fn (): array => $ocs->validatePassword($password));

                $this->rc->output->command('plugin.its_nextcloud_files.password_result', [
                    'op'     => 'validate',
                    'passed' => $esito['passed'],

                    // Il motivo è testo dell'istanza, già nella lingua
                    // dell'utente: si mostra così com'è, senza reinterpretarlo.
                    'reason' => $esito['reason'],
                ]);
            }
        } catch (NcException $e) {
            $this->log('password del link (' . ($op === 'generate' ? 'generazione' : 'convalida')
                . ') non riuscita: ' . $e->getMessage());

            $this->rc->output->command('plugin.its_nextcloud_files.password_result', [
                'op'    => $op === 'generate' ? 'generate' : 'validate',
                'error' => $this->messageFor($e),
            ]);
        }

        $this->rc->output->send();
    }

    public function actionShare(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $paths = rcube_utils::get_input_value('_paths', rcube_utils::INPUT_POST, true);

        if (!is_array($paths)) {
            $paths = ($paths !== null && $paths !== '') ? [$paths] : [];
        }

        if ($paths === []) {
            $this->fail($this->gettext('no_selection'));

            return;
        }

        $options = [
            'password'   => (string) rcube_utils::get_input_value('_password', rcube_utils::INPUT_POST, true),

            // Permessi del link: 'read' | 'edit' | 'drop'. `_allow_edit` resta
            // accettato per chi chiama con il vecchio booleano.
            'permission' => (string) rcube_utils::get_input_value('_permission', rcube_utils::INPUT_POST),
            'allow_edit' => (bool) rcube_utils::get_input_value('_allow_edit', rcube_utils::INPUT_POST),

            // "Crea un nuovo link" invece di riusare quello esistente. Share
            // verifica che l'istanza consenta più link per oggetto.
            'force_new'  => (bool) rcube_utils::get_input_value('_force_new', rcube_utils::INPUT_POST),

            // Quale link riusare, se il file ne ha già più di uno: la scelta
            // fatta nel form. Stringa vuota o assente = nessuna preferenza.
            'reuse_id'   => (string) rcube_utils::get_input_value('_reuse_id', rcube_utils::INPUT_POST),
        ];

        // La scadenza arriva come DATA, per coerenza con la UI di Nextcloud. La
        // chiave si passa solo se il client l'ha mandata: la sua assenza
        // significa "usa il suggerimento", il suo valore vuoto significa
        // "nessuna scadenza", e sono due cose diverse.
        $expireDate = rcube_utils::get_input_value('_expire_date', rcube_utils::INPUT_POST);

        if ($expireDate !== null) {
            $options['expire_date'] = (string) $expireDate;
        }

        try {
            $result = (new Share($this->core->client()))->generate($paths, $options);
        } catch (NcException $e) {
            $this->fail($this->messageFor($e));

            return;
        }

        // Violazioni di policy: chiavi note, tradotte in messaggi azionabili.
        // Il dialog resta aperto perché l'utente possa correggere.
        if ($result['policy_errors'] !== []) {
            foreach ($result['policy_errors'] as $key) {
                $this->rc->output->command('display_message', $this->gettext('policy_' . $key), 'warning');
            }

            $this->rc->output->command('plugin.its_nextcloud_files.share_rejected', [
                'errors' => $result['policy_errors'],
            ]);
            $this->rc->output->send();

            return;
        }

        if ($result['links'] !== []) {
            $formatted = Share::formatForMessage($result['links']);

            $this->rc->output->command('plugin.its_nextcloud_files.insert_links', [
                'text'  => $formatted['text'],
                'html'  => $formatted['html'],
                'count' => count($result['links']),
            ]);

            // Un link con origin inatteso non è utilizzabile dal destinatario:
            // va detto, non nascosto.
            foreach ($result['links'] as $link) {
                if (empty($link['url_known'])) {
                    $this->rc->output->command(
                        'display_message',
                        $this->text(['name' => 'link_unknown_origin', 'vars' => ['name' => $link['name']]]),
                        'warning'
                    );
                }
            }

            $this->rc->output->command(
                'display_message',
                $this->text(['name' => 'shared_ok', 'vars' => ['n' => count($result['links'])]]),
                'confirmation'
            );
        }

        // "Solo caricamento" chiesto e non applicabile: il link esiste, ma in
        // sola lettura. Va detto prima che il messaggio parta, perché il
        // destinatario vedrebbe un contenuto che non doveva vedere.
        foreach ($result['permission_notes'] as $name => $code) {
            $this->rc->output->command(
                'display_message',
                $this->text(['name' => 'perm_note_' . $code, 'vars' => ['name' => $name]]),
                'warning'
            );
        }

        // Un link protetto da password non si riusa senza impostarne una nuova:
        // la password non è leggibile e il destinatario non potrebbe aprirlo. Se
        // ne è stato creato uno nuovo al suo posto, lo si dice.
        foreach (array_keys($result['protected_notes'] ?? []) as $name) {
            $this->rc->output->command(
                'display_message',
                $this->text(['name' => 'protected_not_reused', 'vars' => ['name' => $name]]),
                'notice'
            );
        }

        foreach ($result['file_errors'] as $name => $message) {
            $this->rc->output->command('display_message', rcube::Q($name . ': ' . $message), 'error');
            $this->log('condivisione "' . $name . '" fallita: ' . $message);
        }

        $this->rc->output->send();
    }

    /**
     * Carica su Nextcloud i file scelti dal disco e ne inserisce i link.
     *
     * È la via per gli allegati grandi: il file non viaggia per email, va su
     * Nextcloud e nel messaggio finisce l'URL.
     *
     * Tre scelte: agisce sull'account dell'utente e non su uno di servizio,
     * **chiede conferma** invece di sostituire l'allegato in silenzio, e in caso
     * di errore non lascia il messaggio senza né allegato né link.
     */
    public function actionUploadShare(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        // PHP scarta i file oltre upload_max_filesize/post_max_size prima di
        // arrivare qui, e $_FILES resta vuoto: senza questo messaggio l'utente
        // vedrebbe solo un nulla di fatto.
        if (empty($_FILES) && empty($_POST)) {
            $this->fail($this->gettext([
                'name' => 'upload_too_large_for_php',
                'vars' => ['size' => $this->rc->show_bytes((int) rcube_utils::max_upload_size())],
            ]));

            return;
        }

        $files = isset($_FILES['_file']) && is_array($_FILES['_file'])
            ? Attach::normalizeUploads($_FILES['_file'])
            : [];

        if ($files === []) {
            $this->fail($this->gettext('no_selection'));

            return;
        }

        $dir      = $this->archiveDir();
        $webdav   = $this->core->client()->webdav();
        $client   = $this->core->client();
        $uploaded = [];
        $errors   = [];

        foreach ($files as $file) {
            try {
                $name = Picker::safeFilename($file['name']);

                // availableName invece di sovrascrivere: il file di qualcun
                // altro con lo stesso nome non va perso.
                $target = Path::join($dir, $client->run(static fn () => $webdav->availableName($dir, $name)));

                $handle = fopen($file['tmp_name'], 'rb');

                if ($handle === false) {
                    throw new NcException('File temporaneo non leggibile.');
                }

                try {
                    $client->run(static function () use ($webdav, $target, $handle, $file): void {
                        rewind($handle);
                        $webdav->upload($target, $handle, false, (int) $file['size']);
                    });
                } finally {
                    fclose($handle);
                }

                $uploaded[] = $target;
            } catch (NcException $e) {
                $errors[$file['name']] = $this->messageFor($e);
                $this->log('upload di "' . $file['name'] . '" fallito: ' . $e->getMessage());
            }
        }

        foreach ($errors as $name => $message) {
            $this->rc->output->command('display_message', rcube::Q($name . ': ' . $message), 'error');
        }

        if ($uploaded === []) {
            $this->rc->output->command('plugin.its_nextcloud_files.failed', true);
            $this->rc->output->send();

            return;
        }

        // Caricati: ora si generano i link, con gli stessi parametri e le stesse
        // policy della condivisione di un file già presente.
        $shareResult = (new Share($client))->generate($uploaded, [
            'password'    => (string) rcube_utils::get_input_value('_password', rcube_utils::INPUT_POST, true),
            'expire_date' => (string) rcube_utils::get_input_value('_expire_date', rcube_utils::INPUT_POST),
        ]);

        foreach ($shareResult['policy_errors'] as $key) {
            $this->rc->output->command('display_message', $this->gettext('policy_' . $key), 'warning');
        }

        foreach ($shareResult['file_errors'] as $name => $message) {
            $this->rc->output->command('display_message', rcube::Q($name . ': ' . $message), 'error');
        }

        if ($shareResult['links'] !== []) {
            $formatted = Share::formatForMessage($shareResult['links']);

            $this->rc->output->command('plugin.its_nextcloud_files.insert_links', [
                'text'  => $formatted['text'],
                'html'  => $formatted['html'],
                'count' => count($shareResult['links']),
            ]);

            $this->rc->output->command(
                'display_message',
                $this->text([
                    'name' => 'uploaded_shared_ok',
                    'vars' => ['n' => count($shareResult['links']), 'dir' => $dir],
                ]),
                'confirmation'
            );
        } else {
            // Caricati ma non condivisi: va detto, perché i file sono su
            // Nextcloud e l'utente deve sapere dove sono.
            $this->rc->output->command(
                'display_message',
                $this->text(['name' => 'uploaded_not_shared', 'vars' => ['dir' => $dir]]),
                'warning'
            );
        }

        $this->rc->output->send();
    }

    /** Salva un allegato ricevuto su Nextcloud. */
    public function actionSave(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $uid        = (string) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
        $mbox       = (string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST, true);
        $onConflict = (string) rcube_utils::get_input_value('_conflict', rcube_utils::INPUT_POST);

        // Destinazione: il selettore la manda SEMPRE, anche vuota, perché la
        // radice è una destinazione legittima. Il salvataggio diretto invece la
        // omette del tutto, e allora vale la cartella d'ARCHIVIO. Distinguere
        // "vuota" da "assente" è l'unico modo per non dirottare in silenzio un
        // salvataggio nella radice.
        //
        // Non l'ultima cartella usata: "Salva su Nextcloud" non apre niente e
        // non mostra dove sta scrivendo, quindi la destinazione deve essere
        // sempre la stessa. Dipendere da una scelta fatta ieri in un altro
        // messaggio significa non sapere dove si è appena archiviato, e
        // accorgersene solo quando un file non si trova più.
        $requestedDir = rcube_utils::get_input_value('_dir', rcube_utils::INPUT_POST, true);
        $dir          = $requestedDir === null ? $this->archiveDir() : (string) $requestedDir;

        // Nomi scelti nel selettore, parte → nome. Chi non rinomina non li
        // manda, e vale il nome dell'allegato.
        $names = (array) rcube_utils::get_input_value('_names', rcube_utils::INPUT_POST, true);

        // `_parts` è l'elenco; `_part` resta accettato perché è la forma che
        // usa il menu del singolo allegato. `_all` evita al client di chiedere
        // prima l'elenco e poi mandarlo indietro: gli allegati li conosce già
        // il server.
        $all   = (string) rcube_utils::get_input_value('_all', rcube_utils::INPUT_POST) === '1';
        $parts = (array) rcube_utils::get_input_value('_parts', rcube_utils::INPUT_POST);

        if ($parts === []) {
            $single = (string) rcube_utils::get_input_value('_part', rcube_utils::INPUT_POST);
            $parts  = $single === '' ? [] : [$single];
        }

        $parts = array_values(array_filter(array_map('strval', $parts), static fn ($p): bool => $p !== ''));

        if (!in_array($onConflict, ['fail', 'rename', 'overwrite'], true)) {
            $onConflict = 'fail';
        }

        if ($uid === '' || ($parts === [] && !$all)) {
            $this->fail($this->gettext('save_failed'));
            $this->rc->output->send();

            return;
        }


        $saved     = [];
        $renamed   = [];
        $conflicts = [];
        $failed    = [];

        // Solo i nomi davvero scelti dall'utente: tornano al client con
        // l'esito e rientrano col tentativo successivo. Rimandare anche i nomi
        // originali li trasformerebbe in una scelta esplicita, e un allegato
        // senza nome verrebbe salvato con l'etichetta di ripiego della UI.
        $chosenNames = [];

        try {
            $message = new rcube_message($uid, $mbox !== '' ? $mbox : null);
            $attach  = new Attach($this->core->client(), $this->rc);

            if ($all) {
                $parts = [];

                foreach ((array) $message->attachments as $part) {
                    if (is_object($part) && isset($part->mime_id)) {
                        $parts[] = (string) $part->mime_id;
                    }
                }

                if ($parts === []) {
                    $this->rc->output->command('display_message', $this->gettext('no_attachments'), 'warning');
                    $this->rc->output->send();

                    return;
                }
            }

            foreach ($parts as $mimeId) {
                // Il nome scelto dall'utente se c'è, altrimenti quello
                // dell'allegato. Vale anche per i messaggi d'esito e per la
                // domanda sui conflitti: parlare del nome originale di un file
                // che l'utente ha appena rinominato lo lascerebbe a chiedersi
                // di quale file si stia parlando.
                $chosen = isset($names[$mimeId]) ? trim((string) $names[$mimeId]) : '';
                $name   = $chosen !== '' ? $chosen : $this->attachmentName($message, $mimeId);

                if ($chosen !== '') {
                    $chosenNames[$mimeId] = $chosen;
                }

                try {
                    $result = $attach->toNextcloud(
                        $message,
                        $mimeId,
                        $dir,
                        $chosen !== '' ? $chosen : null,
                        $onConflict
                    );

                    $saved[] = $result['name'];

                    if ($result['renamed']) {
                        $renamed[] = $result['name'];
                    }
                } catch (NcConflictException $e) {
                    // Non è un errore: è una domanda. Si raccolgono TUTTI i
                    // conflitti e si chiede una volta sola, invece di
                    // interrompere il gruppo al primo nome già esistente. Il
                    // nome viaggia con il conflitto e torna indietro al
                    // tentativo successivo: senza, "sostituisci" scriverebbe
                    // sotto il nome originale, cioè su un file diverso da
                    // quello di cui si è appena parlato all'utente.
                    $conflicts[] = ['part' => $mimeId, 'name' => $name];
                } catch (NcException $e) {
                    $failed[] = $name;
                    $this->log(sprintf('salva allegato "%s" fallito: %s', $name, $e->getMessage()));
                }
            }
        } catch (NcException $e) {
            $this->fail($this->messageFor($e));
            $this->log('salva allegati fallito: ' . $e->getMessage());
            $this->rc->output->send();

            return;
        }

        // La destinazione si ricorda solo se qualcosa è davvero finito lì: una
        // cartella in cui ogni scrittura è fallita non è una buona proposta per
        // la prossima volta.
        if ($saved !== []) {
            $this->rememberSaveDir($dir);
        }

        $this->reportSave($saved, $renamed, $failed, $conflicts, $dir, $uid, $mbox, $chosenNames);
        $this->rc->output->send();
    }

    /**
     * Comunica l'esito di un salvataggio.
     *
     * Un solo messaggio per l'intero gruppo: con cinque allegati, cinque
     * notifiche separate coprirebbero lo schermo e si leggerebbero come cinque
     * operazioni distinte.
     */
    private function reportSave(
        array $saved,
        array $renamed,
        array $failed,
        array $conflicts,
        string $dir,
        string $uid,
        string $mbox,
        array $chosenNames = []
    ): void {
        if ($saved !== []) {
            if (count($saved) === 1) {
                $message = $renamed !== []
                    ? $this->text(['name' => 'saved_renamed', 'vars' => ['name' => $saved[0]]])
                    : $this->text(['name' => 'saved_ok', 'vars' => ['name' => $saved[0]]]);
            } else {
                $message = $this->text([
                    'name' => 'saved_many',
                    'vars' => ['n' => count($saved), 'dir' => $dir === '' ? $this->gettext('root_label') : $dir],
                ]);

                if ($renamed !== []) {
                    $message .= ' ' . $this->text([
                        'name' => 'saved_many_renamed',
                        'vars' => ['n' => count($renamed)],
                    ]);
                }
            }

            $this->rc->output->command('display_message', $message, 'confirmation');
        }

        if ($failed !== []) {
            $this->rc->output->command('display_message', $this->text([
                'name' => 'save_some_failed',
                'vars' => ['names' => implode(', ', $failed)],
            ]), 'warning');
        }


        // I conflitti viaggiano con i riferimenti necessari a riprovare: il
        // client chiede una volta sola come comportarsi e rimanda SOLO questi.
        $this->rc->output->command('plugin.its_nextcloud_files.save_result', [
            'saved'     => count($saved),
            'failed'    => count($failed),
            'conflicts' => $conflicts,
            'dir'       => $dir,
            'uid'       => $uid,
            'mbox'      => $mbox,

            // I nomi scelti nel selettore tornano indietro così come sono: il
            // dialogo dei conflitti li rimanda col tentativo successivo, e il
            // file finisce sotto il nome che l'utente ha scritto anche quando
            // sceglie "sostituisci" o "mantieni entrambi".
            //
            // Cast a oggetto di proposito: i mime-id sono stringhe numeriche
            // ("2", "3"), PHP le riporta a interi come chiavi di array e
            // json_encode trasformerebbe la mappa in un ELENCO, perdendo
            // l'associazione fra parte e nome.
            'names'     => (object) $chosenNames,
        ]);
    }

    /** Nome dell'allegato, per i messaggi di esito. */
    private function attachmentName(rcube_message $message, string $mimeId): string
    {
        $part = $message->mime_parts[$mimeId] ?? null;

        return $part !== null && !empty($part->filename)
            ? (string) $part->filename
            : $this->gettext('unnamed_attachment');
    }

    /**
     * Allegati del messaggio, per la scelta di cosa salvare.
     *
     * L'elenco lo compone il server e non il JavaScript: i nomi delle parti
     * stanno nel messaggio, non nella pagina, e leggerli dal DOM significherebbe
     * dipendere dal markup della skin.
     */
    public function actionAttachments(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $uid  = (string) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
        $mbox = (string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST, true);

        if ($uid === '') {
            $this->fail($this->gettext('save_failed'));
            $this->rc->output->send();

            return;
        }

        $message = new rcube_message($uid, $mbox !== '' ? $mbox : null);
        $out     = [];

        foreach ((array) $message->attachments as $part) {
            if (!is_object($part) || !isset($part->mime_id)) {
                continue;
            }

            $size = (int) ($part->size ?? 0);

            $out[] = [
                'part'      => (string) $part->mime_id,
                'name'      => (string) ($part->filename ?: $this->gettext('unnamed_attachment')),
                'size'      => $size,
                'size_text' => $size > 0 ? $this->rc->show_bytes($size) : '',
            ];
        }

        $this->rc->output->command('plugin.its_nextcloud_files.attachments_result', ['attachments' => $out]);
        $this->rc->output->send();
    }

    /**
     * Crea una cartella dentro quella corrente.
     *
     * Serve a non interrompere il flusso: senza, archiviare in una cartella non
     * ancora esistente obbliga ad aprire Nextcloud, crearla e ricominciare.
     */
    public function actionMkdir(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));

            return;
        }

        $dir  = (string) rcube_utils::get_input_value('_dir', rcube_utils::INPUT_POST, true);
        $name = (string) rcube_utils::get_input_value('_name', rcube_utils::INPUT_POST, true);

        // Lo stesso filtro dei file caricati: il nome arriva dal client e
        // finisce in un percorso. Ripiego VUOTO di proposito: per un file un
        // nome di ripiego è meglio di un errore, per una cartella no — chi la
        // crea si aspetta quella che ha scritto, non una chiamata "allegato".
        $name = Picker::safeFilename(trim($name), '');

        if ($name === '') {
            $this->fail($this->gettext('folder_name_invalid'));
            $this->rc->output->send();

            return;
        }

        try {
            $webdav = $this->core->client()->webdav();
            $target = Path::join($dir, $name);

            $created = $this->core->client()->run(static fn (): bool => $webdav->makeFolder($target));

            if (!$created) {
                $this->fail($this->gettext(['name' => 'folder_exists', 'vars' => ['name' => $name]]));
                $this->rc->output->send();

                return;
            }

            $this->rc->output->command('display_message', $this->text([
                'name' => 'folder_created',
                'vars' => ['name' => $name],
            ]), 'confirmation');

            $this->rc->output->command('plugin.its_nextcloud_files.mkdir_result', [
                'dir'  => $dir,
                'path' => $target,
            ]);
        } catch (NcException $e) {
            $this->log(sprintf('creazione cartella "%s" fallita: %s', $name, $e->getMessage()));
            $this->fail($this->messageFor($e));
        }

        $this->rc->output->send();
    }

    /**
     * Cartella d'archivio dell'istanza.
     *
     * Destinazione di tutto ciò che si salva senza scegliere: "Salva su
     * Nextcloud", "Salva tutti" e i file caricati al posto di un allegato
     * troppo grande. Non esiste la variante "l'ultima usata": un'azione che non
     * mostra dove sta scrivendo deve scrivere sempre nello stesso posto.
     *
     * Se non c'è, la crea chi ci scrive: `upload()` la ricostruisce a tutti i
     * livelli al primo 404, e il selettore la crea aprendola.
     */
    private function archiveDir(): string
    {
        return $this->core->client()->config()->uploadDir();
    }

    /** Ultima cartella in cui l'utente ha salvato, o quella d'archivio. */
    private function lastSaveDir(): string
    {
        $last = (string) $this->rc->config->get(self::PREF_LAST_SAVE_DIR, '');

        return $last !== '' ? $last : $this->archiveDir();
    }

    /** Memorizza la destinazione, se diversa da quella già nota. */
    private function rememberSaveDir(string $dir): void
    {
        if ((string) $this->rc->config->get(self::PREF_LAST_SAVE_DIR, '') === $dir) {
            return;
        }

        $this->rc->user->save_prefs([self::PREF_LAST_SAVE_DIR => $dir]);
    }

    // -------------------------------------------------------------------------
    // Supporto
    // -------------------------------------------------------------------------

    /**
     * Comunica al client un allegato appena aggiunto.
     *
     * Riproduce il payload che Roundcube usa per gli upload normali
     * (`add2attachment_list`), così la voce compare identica a quelle caricate
     * dal disco e i comandi di rinomina ed eliminazione funzionano già.
     */
    private function emitAttachment(array $attachment): void
    {
        $id = $attachment['id'];

        $content = html::a([
            'href'    => '#load',
            'class'   => 'filename',
            'onclick' => sprintf(
                "return %s.command('load-attachment','rcmfile%s', this, event)",
                rcmail_output::JS_OBJECT_NAME,
                $id
            ),
        ], sprintf(
            '<span class="attachment-name">%s</span><span class="attachment-size">(%s)</span>',
            rcube::Q($attachment['name']),
            rcube::Q($this->rc->show_bytes((int) $attachment['size']))
        ));

        $content .= html::a([
            'href'       => '#delete',
            'class'      => 'delete',
            'title'      => $this->rc->gettext('delete'),
            'aria-label' => $this->rc->gettext('delete') . ' ' . $attachment['name'],
            'onclick'    => sprintf(
                "return %s.command('remove-attachment','rcmfile%s', this, event)",
                rcmail_output::JS_OBJECT_NAME,
                $id
            ),
        ], '');

        $this->rc->output->command('add2attachment_list', 'rcmfile' . $id, [
            'html'      => $content,
            'name'      => $attachment['name'],
            'mimetype'  => $attachment['mimetype'],
            'classname' => rcube_utils::file2class((string) $attachment['mimetype'], (string) $attachment['name']),
            'complete'  => true,
        ]);
    }

    /**
     * Messaggio da mostrare per un'eccezione.
     *
     * I messaggi di Nextcloud (policy di condivisione, quota) sono già
     * localizzati dal server e più precisi di qualunque nostra riformulazione:
     * si mostrano tali e quali. Per gli altri si usa l'etichetta associata
     * all'eccezione.
     */
    private function messageFor(NcException $e): string
    {
        if ($e instanceof NcServerMessageException) {
            return $e->getServerMessage();
        }

        if ($e instanceof NcAuthException) {
            // La chiave dipende dal caso: mancante, rifiutata e non riprovata, o
            // rifiutata ora.
            return $this->rc->gettext($e->getLabelKey());
        }

        $label = $e->getLabelKey();
        $text  = $this->rc->gettext($label);

        // gettext restituisce la chiave quando l'etichetta manca: in quel caso
        // il messaggio dell'eccezione è più utile di una chiave grezza.
        return $text !== $label && $text !== '' ? $text : $e->getMessage();
    }

    /**
     * Etichetta con i valori interpolati RESI INNOCUI, per i messaggi a schermo.
     *
     * `display_message`, lato browser, inserisce il testo con `.html()`. I nomi
     * che finiscono in questi messaggi non sono nostri: il nome di un allegato
     * lo decide chi ha mandato la mail, quello di un file o di una cartella lo
     * decide chi l'ha messo su Nextcloud. Un allegato chiamato
     * `<img src=x onerror=...>` eseguirebbe quel codice nella sessione di chi
     * legge il messaggio.
     *
     * Si escapano i VALORI e non il messaggio intero perché `fail()` escapa già
     * tutto: escapare due volte mostrerebbe `&amp;` al posto di `&`.
     *
     * Le etichette sono testo puro, quindi non c'è markup nostro da preservare.
     *
     * @param array|string $spec come lo vuole gettext()
     */
    private function text($spec): string
    {
        if (is_array($spec) && isset($spec['vars']) && is_array($spec['vars'])) {
            $spec['vars'] = array_map(static fn ($v): string => rcube::Q((string) $v), $spec['vars']);
        }

        return $this->gettext($spec);
    }

    private function fail(string $message): void
    {
        $this->rc->output->command('display_message', rcube::Q($message), 'error');
        $this->rc->output->command('plugin.its_nextcloud_files.failed', true);
        $this->rc->output->send();
    }

    private function log(string $message): void
    {
        rcube::write_log('its_nextcloud', '[ERROR] files: ' . $message);
    }
}
