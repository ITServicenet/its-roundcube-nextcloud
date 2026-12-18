<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_mbox — più caselle IMAP/SMTP in una sessione (altri domini, PEC).
 *
 * In Impostazioni → «Caselle aggiuntive» l'utente aggiunge, modifica ed elimina le proprie
 * caselle e ne PROVA la connessione.
 * Nella schermata della posta, cliccando il nome in cima alla colonna delle cartelle si
 * sceglie la casella in uso (una alla volta). Il cambio sostituisce nella sessione i valori con
 * cui Roundcube si collega, e torna alla principale quando si vuole.
 * I filtri (plugin managesieve, che deve essere caricato PRIMA di questo) sono quelli della
 * casella in uso: server, credenziali e TLS della casella, o nessuna voce se il server non li ha.
 * Si invia dalla casella in uso. Ogni casella ha un'identità (creata con la casella), il mittente
 * di un invio deve essere quello della casella in uso, e le cartelle speciali (Inviata...) sono
 * quelle del suo server.
 * Con una casella aggiunta in uso il calendario non scansiona la posta (gancio
 * its_nextcloud_calendar_scan), e una scheda del browser che mostra un'altra casella di quella in uso
 * si copre con un avviso (assets/guard.js).
 *
 * Il plugin è OPZIONALE e indipendente: non richiede its_nextcloud. L'identità Nextcloud resta
 * quella della casella principale: `get_user_name()` e `user_id` non cambiano mai.
 *
 * @license AGPL-3.0-or-later.
 */

declare(strict_types=1);

use ITS\Mbox\AccountStore;
use ITS\Mbox\ActiveMailbox;
use ITS\Mbox\Config;
use ITS\Mbox\HostPolicy;
use ITS\Mbox\IdentitySync;
use ITS\Mbox\Overrides;
use ITS\Mbox\Probe;
use ITS\Mbox\ProbeLimiter;
use ITS\Mbox\RcmailCipher;
use ITS\Mbox\RcubeIdentityStore;
use ITS\Mbox\RcubePrefsStore;
use ITS\Mbox\RcubeProbe;
use ITS\Mbox\Scrub;
use ITS\Mbox\SenderPolicy;
use ITS\Mbox\TlsPolicy;

class its_nextcloud_mbox extends rcube_plugin
{
    public $task = 'mail|settings';

    private const SECTION = 'its_nextcloud_mbox';

    /**
     * Gancio con cui its_nextcloud_calendar chiede se può scansionare la posta in arrivo. Il nome è un
     * accordo fra i due plugin: un test controlla che il calendario lo chiami davvero con questo nome.
     */
    public const CALENDAR_SCAN_HOOK = 'its_nextcloud_calendar_scan';

    /** Pagine intere (non i riquadri incorporati) in cui si controlla che la casella in uso non sia cambiata. */
    private const GUARDED_TEMPLATES = ['mail', 'compose', 'message', 'settings'];

    /** Ogni quanti secondi una scheda visibile chiede quale casella è in uso (oltre al ritorno sulla scheda e al refresh). */
    private const GUARD_POLL_SECONDS = 20;

    /** Campi del modulo, nella richiesta con il prefisso «_». */
    private const FIELDS = [
        'label', 'name', 'email', 'imap_uri', 'imap_user', 'imap_pass',
        'smtp_uri', 'smtp_user', 'smtp_pass', 'sieve_uri',
    ];

    /** Campi che servono a provare la connessione (gli altri, come l'etichetta, no). */
    private const PROBE_FIELDS = ['imap_uri', 'imap_user', 'imap_pass', 'smtp_uri', 'smtp_user', 'smtp_pass', 'sieve_uri'];

    /** @var rcmail */
    private $rc;

    private Config $config;
    private ?AccountStore $store    = null;
    private ?HostPolicy $policy     = null;
    private ?TlsPolicy $tls         = null;
    private ?ActiveMailbox $active  = null;
    private ?Probe $probe           = null;
    private ?IdentitySync $sync     = null;

    public function init(): void
    {
        $this->rc = rcmail::get_instance();

        self::registerAutoloader();

        $this->add_texts('localization/', true);

        $this->config = new Config((array) $this->rc->config->get('its_nextcloud_mbox', []));

        // Con una casella aggiunta attiva, la connessione di Roundcube (IMAP e SMTP) deve usare i
        // suoi dati in OGNI pagina che parla con il server, non solo nella lista della posta: le
        // Impostazioni mostrano le cartelle della casella in uso.
        $this->add_hook('startup', [$this, 'onStartup']);
        $this->add_hook('storage_connect', [$this, 'onStorageConnect']);
        $this->add_hook('smtp_connect', [$this, 'onSmtpConnect']);

        // I filtri (plugin managesieve, se attivo) si collegano alla casella in uso, non alla principale.
        $this->add_hook('managesieve_connect', [$this, 'onManagesieveConnect']);

        // Invio: il mittente deve essere della casella in uso, l'identità giusta si propone da sola, e
        // la cartella «Inviata» (e le altre speciali) è quella che il server della casella dichiara.
        $this->add_hook('message_before_send', [$this, 'onMessageBeforeSend']);
        $this->add_hook('identity_select', [$this, 'onIdentitySelect']);
        $this->add_hook('config_get', [$this, 'onConfigGet']);

        // Interazioni: il calendario non deve applicare le risposte trovate in una casella aggiunta; una
        // scheda del browser che mostra un'altra casella di quella in uso deve avvisare.
        $this->add_hook(self::CALENDAR_SCAN_HOOK, [$this, 'onCalendarScan']);
        $this->add_hook('refresh', [$this, 'onRefresh']);
        $this->add_hook('render_page', [$this, 'renderGuard']);
        $this->register_action('plugin.its_nextcloud_mbox.status', [$this, 'actionStatus']);

        if ($this->rc->task === 'settings') {
            $this->add_hook('settings_actions', [$this, 'onSettingsActions']);
            $this->add_hook('preferences_sections_list', [$this, 'preferencesSectionsList']);
            $this->add_hook('preferences_list', [$this, 'preferencesList']);
            $this->add_hook('preferences_save', [$this, 'preferencesSave']);

            $this->register_action('plugin.its_nextcloud_mbox.save', [$this, 'actionSave']);
            $this->register_action('plugin.its_nextcloud_mbox.delete', [$this, 'actionDelete']);
            $this->register_action('plugin.its_nextcloud_mbox.test', [$this, 'actionTest']);
        }

        if ($this->rc->task === 'mail') {
            $this->register_action('plugin.its_nextcloud_mbox.switch', [$this, 'actionSwitch']);

            // Il selettore sta nella schermata principale della posta (azione vuota).
            if ($this->rc->action === '') {
                $this->add_hook('render_page', [$this, 'renderSwitcher']);
            }
        }
    }

    /** Autoloader per le classi ITS\Mbox\. */
    public static function registerAutoloader(): void
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;
        $libDir     = __DIR__ . '/lib/';

        spl_autoload_register(static function (string $class) use ($libDir): void {
            $prefix = 'ITS\\Mbox\\';

            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }

            $path = $libDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($path)) {
                require_once $path;
            }
        });
    }

    private function policy(): HostPolicy
    {
        return $this->policy ??= new HostPolicy($this->config);
    }

    private function tls(): TlsPolicy
    {
        return $this->tls ??= new TlsPolicy($this->config);
    }

    private function store(): AccountStore
    {
        return $this->store ??= new AccountStore(
            new RcubePrefsStore($this->rc),
            new RcmailCipher($this->rc),
            $this->config,
            $this->policy()
        );
    }

    private function probe(): Probe
    {
        return $this->probe ??= new RcubeProbe();
    }

    private function identitySync(): IdentitySync
    {
        return $this->sync ??= new IdentitySync($this->store(), new RcubeIdentityStore($this->rc));
    }

    /** La casella attiva della sessione (la sessione e `session->remove` esistono solo a richiesta avviata). */
    private function mailbox(): ActiveMailbox
    {
        return $this->active ??= new ActiveMailbox(
            $_SESSION,
            fn (string $plain): string => (string) $this->rc->encrypt($plain),
            fn (string $key) => $this->rc->session->remove($key)
        );
    }

    /** @return array<string,mixed>|null record della casella attiva, null se è la principale */
    private function activeRecord(): ?array
    {
        $id = $this->mailbox()->activeId();

        return $id === null ? null : $this->store()->find($id);
    }

    // -------------------------------------------------------------------------
    // Casella attiva: ganci della connessione
    // -------------------------------------------------------------------------

    /**
     * Se la casella attiva non c'è più (eliminata da un'altra scheda) o le sue password non si
     * leggono più (chiave ruotata), si torna alla principale PRIMA che Roundcube si colleghi:
     * altrimenti l'IMAP resterebbe sulla casella vecchia e l'SMTP perderebbe i suoi dati.
     */
    public function onStartup(array $args): array
    {
        $id = $this->mailbox()->activeId();

        if ($id !== null && ($this->store()->find($id) === null || $this->store()->secrets($id) === null)) {
            $this->mailbox()->restoreMain();
            rcube::write_log('its_nextcloud_mbox', '[INFO] la casella attiva non è più disponibile: ritorno alla principale');
        }

        return $args;
    }

    /** IMAP della casella attiva: certificato secondo la politica TLS e tempo massimo finito. */
    public function onStorageConnect(array $args): array
    {
        $account = $this->activeRecord();

        return $account === null ? $args : Overrides::imap($args, $account, $this->tls(), $this->config->sessionTimeout());
    }

    /** SMTP della casella attiva: server, utente e password espliciti (non `%u` e `%p`). */
    public function onSmtpConnect(array $args): array
    {
        $id      = $this->mailbox()->activeId();
        $account = $id === null ? null : $this->store()->find($id);
        $secrets = $id === null ? null : $this->store()->secrets($id);

        if ($account === null || $secrets === null) {
            return $args;
        }

        return Overrides::smtp($args, $account, $secrets, $this->tls(), $this->config->sessionTimeout());
    }

    /**
     * Filtri della casella attiva: il SUO server ManageSieve, le SUE credenziali, la politica TLS del
     * plugin. L'indirizzo si ricontrolla a ogni connessione, come per l'IMAP e l'SMTP; se non è
     * ammesso, o i filtri sono disattivati per la casella, la connessione va a una porta chiusa in
     * locale (si vede l'errore di connessione dei filtri e non esce nessuna credenziale).
     */
    public function onManagesieveConnect(array $args): array
    {
        $id      = $this->mailbox()->activeId();
        $account = $id === null ? null : $this->store()->find($id);
        $secrets = $id === null ? null : $this->store()->secrets($id);

        if ($account === null || $secrets === null) {
            return $args;
        }

        $target = Overrides::sieveTarget($account);

        if ($target !== null) {
            $checked = $this->policy()->check($target['uri'], HostPolicy::KIND_SIEVE);
            $target  = $checked['ok'] ? $checked['target'] : null;
        }

        return Overrides::sieve($args, $secrets, $target, $this->tls());
    }

    /**
     * Con una casella aggiunta in uso il cui server non offre i filtri, le voci Filtri, Assenza e
     * Inoltro (tutte di ManageSieve) non si mostrano: meglio nessuna voce che un errore di connessione.
     */
    public function onSettingsActions(array $args): array
    {
        $account = $this->activeRecord();

        if ($account === null || empty($account['sieve_off'])) {
            return $args;
        }

        $args['actions'] = array_values(array_filter(
            (array) ($args['actions'] ?? []),
            static fn (array $action): bool => strpos((string) ($action['action'] ?? ''), 'plugin.managesieve') !== 0
        ));

        return $args;
    }

    // -------------------------------------------------------------------------
    // Invio: mittente, identità, cartella «Inviata»
    // -------------------------------------------------------------------------

    /** Indirizzo e-mail della casella aggiunta in uso, null se è in uso la principale. */
    private function activeEmail(): ?string
    {
        $account = $this->activeRecord();
        $email   = $account === null ? '' : trim((string) ($account['email'] ?? ''));

        return $email === '' ? null : $email;
    }

    /**
     * Rifiuta l'invio se il mittente non è quello della casella in uso (SenderPolicy). Senza caselle
     * aggiunte non fa nulla. L'errore arriva all'utente come errore di invio di Roundcube.
     */
    public function onMessageBeforeSend(array $args): array
    {
        $extra = $this->store()->emails();

        if ($extra === []) {
            return $args;
        }

        $active = $this->activeEmail();
        $code   = SenderPolicy::check($active, $extra, (string) ($args['from'] ?? ''), $this->headerFrom($args['message'] ?? null));

        if ($code === null) {
            return $args;
        }

        rcube::write_log('its_nextcloud_mbox', sprintf(
            '[WARN] invio rifiutato (%s): casella in uso %s',
            $code,
            $this->mailbox()->activeId() ?? 'principale'
        ));

        $args['abort']  = true;
        $args['result'] = false;
        $args['error']  = str_replace('$email', (string) $active, $this->gettext($code));

        return $args;
    }

    /** L'indirizzo dell'intestazione From di un messaggio in uscita, se si legge. */
    private function headerFrom($message): ?string
    {
        if (!is_object($message) || !method_exists($message, 'headers')) {
            return null;
        }

        $from = ((array) $message->headers())['From'] ?? null;

        if (!is_string($from) || $from === '') {
            return null;
        }

        $list  = rcube_mime::decode_address_list($from, 1, false);
        $first = is_array($list) ? reset($list) : false;

        return is_array($first) && !empty($first['mailto']) ? (string) $first['mailto'] : null;
    }

    /**
     * L'identità proposta nel comporre: con una casella aggiunta in uso, la sua; con la principale,
     * mai quella di una casella aggiunta.
     */
    public function onIdentitySelect(array $args): array
    {
        $extra = $this->store()->emails();

        if ($extra === []) {
            return $args;
        }

        $selected = isset($args['selected']) && is_numeric($args['selected']) ? (int) $args['selected'] : null;

        $args['selected'] = SenderPolicy::selectIdentity((array) ($args['identities'] ?? []), $selected, $this->activeEmail(), $extra);

        return $args;
    }

    /** Impostazioni di Roundcube per le cartelle speciali, e il tipo che il server dichiara con SPECIAL-USE. */
    private const SPECIAL_FOLDERS = ['sent_mbox' => 'sent', 'drafts_mbox' => 'drafts', 'trash_mbox' => 'trash', 'junk_mbox' => 'junk'];

    private bool $detecting = false;

    /**
     * Cartelle speciali (Inviata, Bozze, Cestino, Indesiderata) della casella aggiunta.
     *
     * Roundcube rileva gli attributi SPECIAL-USE del server SOLO AL LOGIN, e li salva nelle preferenze
     * dell'utente principale: nel comporre propone poi quei nomi per qualunque casella. Sul server di
     * una casella aggiunta (per esempio una «Posta inviata») la copia dell'inviato non andrebbe dove
     * dovrebbe. Con una casella aggiunta in uso le quattro cartelle si chiedono al SUO server, una volta
     * sola per casella (la risposta sta in sessione e si azzera a ogni cambio); per i tipi che il server
     * non dichiara resta il nome della principale. In più il blocco `lock_special_folders` (che l'utente
     * attiva assegnando le cartelle speciali nelle Impostazioni) non vale per le caselle aggiunte, se no
     * il rilevamento sarebbe ignorato.
     */
    public function onConfigGet(array $args): array
    {
        $active = $_SESSION[ActiveMailbox::KEY_ACTIVE] ?? null;

        if (empty($active)) {
            return $args;
        }

        $name = (string) ($args['name'] ?? '');

        // Anche mentre si rilegge il server: se no il rilevamento tornerebbe subito con i nomi della principale.
        if ($name === 'lock_special_folders') {
            $args['result'] = false;

            return $args;
        }

        $type = $this->detecting ? null : (self::SPECIAL_FOLDERS[$name] ?? null);

        if ($type !== null) {
            $folder = $this->specialFolders((string) $active)[$type] ?? '';

            if ($folder !== '') {
                $args['result'] = $folder;
            }
        }

        return $args;
    }

    /**
     * Le cartelle speciali del server della casella in uso: attributi SPECIAL-USE sopra i nomi della
     * principale. Se il server non risponde si ricorda un elenco vuoto: non si riprova a ogni lettura
     * di una impostazione.
     *
     * @return array<string,string>
     */
    private function specialFolders(string $id): array
    {
        $cached = $_SESSION['its_mbox_special'] ?? null;

        if (is_array($cached) && ($cached['id'] ?? null) === $id) {
            return (array) $cached['folders'];
        }

        $folders         = [];
        $this->detecting = true;

        try {
            foreach ((array) $this->rc->get_storage()->get_special_folders(true) as $type => $folder) {
                if (is_string($type) && is_string($folder)) {
                    $folders[$type] = $folder;
                }
            }
        } catch (\Throwable $e) {
            $folders = [];
        } finally {
            $this->detecting = false;
        }

        $_SESSION['its_mbox_special'] = ['id' => $id, 'folders' => $folders];

        return $folders;
    }

    // -------------------------------------------------------------------------
    // Interazioni: calendario, più schede
    // -------------------------------------------------------------------------

    /**
     * Il calendario chiede se può scansionare la posta in arrivo: con una casella aggiunta in uso no,
     * le risposte agli inviti trovate in un'altra casella (una PEC) non devono finire nel calendario
     * Nextcloud dell'utente.
     */
    public function onCalendarScan(array $args): array
    {
        if (!empty($_SESSION[ActiveMailbox::KEY_ACTIVE])) {
            $args['allowed'] = false;
        }

        return $args;
    }

    /**
     * La sessione è una sola, quindi cambiare casella in una scheda la cambia per tutte: una scheda
     * che mostra ancora l'altra casella avrebbe una lista di messaggi i cui numeri non valgono più.
     * A ogni controllo periodico di Roundcube si comunica la casella in uso; è la pagina a confrontarla
     * con quella che mostra (assets/guard.js).
     */
    public function onRefresh(array $args): array
    {
        $this->rc->output->command('plugin.its_nextcloud_mbox.status', ['active' => $this->mailbox()->activeId()]);

        return $args;
    }

    /** Risposta alla richiesta di una scheda che torna in primo piano: quale casella è in uso adesso. */
    public function actionStatus(): void
    {
        $this->rc->output->command('plugin.its_nextcloud_mbox.status', ['active' => $this->mailbox()->activeId()]);
        $this->rc->output->send();
    }

    /**
     * Nelle pagine intere della posta e delle impostazioni: la casella che la pagina sta mostrando e lo
     * script che avvisa se nel frattempo è cambiata. Sempre, anche a chi non ha caselle aggiunte: una
     * scheda aperta PRIMA di aggiungerne una deve accorgersi che da un'altra scheda si è passati a una.
     */
    public function renderGuard(array $args): array
    {
        if (!in_array((string) ($args['template'] ?? ''), self::GUARDED_TEMPLATES, true) || !empty($_REQUEST['_framed'])) {
            return $args;
        }

        $this->include_script('assets/guard.js');
        $this->include_stylesheet($this->local_skin_path() . '/guard.css');

        $this->rc->output->add_label(...array_map(
            static fn (string $key): string => 'its_nextcloud_mbox.' . $key,
            ['stale_title', 'stale_message', 'stale_reload']
        ));

        $this->rc->output->set_env('its_mbox_guard', [
            'active' => $this->mailbox()->activeId(),
            'poll'   => self::GUARD_POLL_SECONDS,
        ]);

        return $args;
    }

    // -------------------------------------------------------------------------
    // Selettore nella schermata della posta
    // -------------------------------------------------------------------------

    /**
     * Prepara il selettore: dati per il JavaScript e, solo se ci sono caselle aggiunte, gli script.
     *
     * Senza caselle aggiunte non si carica nulla: la webmail resta com'è. Il selettore NON mostra
     * password né indirizzi dei server: solo identificativo, nome e indirizzo e-mail.
     */
    public function renderSwitcher(array $args): array
    {
        $accounts = [];

        foreach ($this->store()->publicList() as $account) {
            $accounts[] = ['id' => $account['id'], 'label' => $account['label'], 'email' => $account['email']];
        }

        if ($accounts === []) {
            return $args;
        }

        $this->include_script('assets/mailbox.js');
        $this->include_stylesheet($this->local_skin_path() . '/mailbox.css');

        $this->rc->output->add_label(...array_map(
            static fn (string $key): string => 'its_nextcloud_mbox.' . $key,
            ['working', 'switch_title', 'main_label', 'switch_active', 'confirm_compose']
        ));

        $this->rc->output->set_env('its_mbox', [
            'active'   => $this->mailbox()->activeId(),
            'main'     => ['email' => (string) $this->rc->user->get_username()],
            'accounts' => $accounts,
        ]);

        return $args;
    }

    /**
     * Cambia la casella in uso: `_to` è l'identificativo di una casella aggiunta, oppure `main`.
     *
     * Prima di toccare la sessione si verifica che la casella risponda: se non risponde (password
     * cambiata, server giù) la sessione resta com'era e l'utente vede il motivo. Se ci sono
     * composizioni aperte si chiede conferma, perché il cambio le elimina.
     */
    public function actionSwitch(): void
    {
        if (!$this->guard()) {
            return;
        }

        $to    = rcube_utils::get_input_value('_to', rcube_utils::INPUT_POST, true);
        $to    = is_string($to) ? $to : '';
        $force = rcube_utils::get_input_value('_force', rcube_utils::INPUT_POST, true) === '1';
        $box   = $this->mailbox();

        // Ritorno alla principale.
        if ($to === 'main') {
            if ($box->activeId() === null) {
                $this->switched();

                return;
            }

            if (!$force && $box->composeCount() > 0) {
                $this->askConfirm($box->composeCount(), $to);

                return;
            }

            $box->restoreMain();
            $this->switched();

            return;
        }

        $record = preg_match('/^[a-f0-9]{16}$/', $to) ? $this->store()->find($to) : null;

        if ($record === null) {
            $this->switchFailed($this->gettext('err_unknown'));

            return;
        }

        if ($box->activeId() === $to) {
            $this->switched();

            return;
        }

        $secrets = $this->store()->secrets($to);

        if ($secrets === null) {
            $this->switchFailed($this->gettext('err_unreadable'), $record['label']);

            return;
        }

        // L'indirizzo si ricontrolla ogni volta che ci si collega (un nome può cambiare indirizzo).
        $imap = $this->policy()->check((string) $record['imap_uri'], HostPolicy::KIND_IMAP);
        $smtp = $this->policy()->check((string) $record['smtp_uri'], HostPolicy::KIND_SMTP);

        foreach ([$imap, $smtp] as $checked) {
            if (!$checked['ok']) {
                $this->switchFailed($this->gettext('err_' . $checked['code']), $record['label']);

                return;
            }
        }

        if (!$force && $box->composeCount() > 0) {
            $this->askConfirm($box->composeCount(), $to);

            return;
        }

        $target = $imap['target'];
        $result = $this->probe()->imap(
            $target,
            $secrets['imap_user'],
            $secrets['imap_pass'],
            $this->tls()->socketOptions($target['host']),
            $this->config->timeout()
        );

        if (!$result['ok']) {
            $this->switchFailed($this->describe($result, [$secrets['imap_pass']]), $record['label']);

            return;
        }

        $box->activate($to, $target['host'], $target['port'], $target['scheme'], $secrets['imap_user'], $secrets['imap_pass']);

        rcube::write_log('its_nextcloud_mbox', sprintf('[INFO] casella attiva: %s (%s:%d)', $to, $target['host'], $target['port']));

        $this->switched();
    }

    private function switched(): void
    {
        $this->rc->output->command('plugin.its_nextcloud_mbox.switched');
        $this->rc->output->send();
    }

    private function askConfirm(int $count, string $to): void
    {
        $this->rc->output->command('plugin.its_nextcloud_mbox.confirm_compose', ['count' => $count, 'to' => $to]);
        $this->rc->output->send();
    }

    private function switchFailed(string $reason, string $label = ''): void
    {
        $message = $label === ''
            ? $reason
            : str_replace(['$l', '$r'], [$label, $reason], $this->gettext('switch_failed'));

        $this->rc->output->command('display_message', rcube::Q($message), 'error');
        $this->rc->output->command('plugin.its_nextcloud_mbox.switch_failed');
        $this->rc->output->send();
    }

    // -------------------------------------------------------------------------
    // Sezione nelle impostazioni
    // -------------------------------------------------------------------------

    public function preferencesSectionsList(array $args): array
    {
        $args['list'][self::SECTION] = [
            'id'      => self::SECTION,
            'section' => rcube::Q($this->gettext('section_title')),
        ];

        return $args;
    }

    public function preferencesList(array $args): array
    {
        if ($args['section'] !== self::SECTION) {
            return $args;
        }

        $this->include_script('assets/settings.js');
        $this->include_stylesheet($this->local_skin_path() . '/settings.css');

        $this->rc->output->add_label(...array_map(
            static fn (string $key): string => 'its_nextcloud_mbox.' . $key,
            $this->clientLabels()
        ));

        $accounts = [];

        foreach ($this->store()->publicList() as $account) {
            $accounts[$account['id']] = $account;
        }

        $this->rc->output->set_env('its_mbox_accounts', (object) $accounts);
        $this->rc->output->set_env('its_mbox_defaults', [
            'imap_uri' => $this->config->defaultImap(),
            'smtp_uri' => $this->config->defaultSmtp(),
        ]);

        $args['blocks']['accounts'] = [
            'name'    => rcube::Q($this->gettext('section_title')),
            'options' => [
                'intro' => ['title' => '', 'content' => $this->introHtml(count($accounts))],
                'list'  => ['title' => '', 'content' => $this->listHtml($accounts) . $this->addButtonHtml(count($accounts))],
            ],
        ];

        $args['blocks']['form'] = [
            'name'    => html::span(['id' => 'its-mbox-form-title'], rcube::Q($this->gettext('form_title_add'))),
            'options' => [
                'form' => ['title' => '', 'content' => $this->formHtml()],
            ],
        ];

        return $args;
    }

    /** Il salvataggio standard di Roundcube non c'entra: la sezione ha i suoi pulsanti. */
    public function preferencesSave(array $args): array
    {
        return $args;
    }

    /** @return string[] chiavi di testo che servono al JavaScript */
    private function clientLabels(): array
    {
        $keys = [
            'working', 'confirm_delete', 'form_title_add', 'form_title_edit', 'password_keep', 'password_required',
        ];

        foreach (['required', 'too_long', 'invalid', 'duplicate', 'scheme', 'format', 'host', 'port',
            'not_allowed', 'private', 'port_private', 'unresolvable', 'unreadable'] as $code) {
            $keys[] = 'err_' . $code;
        }

        return $keys;
    }

    /**
     * Descrizione in cima alla sezione, sul modello di quella di «ITS Nextcloud» (its_nextcloud): che cosa
     * è, come funziona, come si indica il server, e in fondo chi la fornisce. Testo semplice ed escapato:
     * nessun markup nei file di localizzazione, così una traduzione non può iniettare HTML.
     */
    private function introHtml(int $count): string
    {
        $items = '';

        foreach (['intro_switch', 'intro_send', 'intro_secure'] as $key) {
            $items .= html::tag('li', [], rcube::Q($this->gettext($key)));
        }

        $box = html::div([], rcube::Q($this->gettext('intro_lead')))
            . html::tag('ul', ['class' => 'its-mbox-intro-list'], $items)
            . html::div(['class' => 'its-mbox-help'], rcube::Q($this->gettext('intro_tls')))
            . html::div(['class' => 'its-mbox-vendor'], rcube::Q($this->gettext('intro_vendor')));

        return html::div(['class' => 'its-mbox-intro'], $box)
            . html::div(
                ['class' => 'its-mbox-count'],
                rcube::Q(str_replace(
                    ['$n', '$max'],
                    [(string) $count, (string) $this->config->maxAccounts()],
                    $this->gettext('count')
                ))
            );
    }

    /**
     * Il pulsante «+ Aggiungi casella»: il modulo non si vede finché non lo si preme (né quando si
     * preme «Modifica» su una riga). Con il numero massimo di caselle raggiunto è spento e dice perché.
     */
    private function addButtonHtml(int $count): string
    {
        $full  = $count >= $this->config->maxAccounts();
        $attrs = [
            'type'    => 'button',
            'id'      => 'its-mbox-add',
            'class'   => 'button mainaction',
            'value'   => $this->gettext('button_add'),
            'onclick' => "return rcmail.command('plugin.its_nextcloud_mbox.add')",
        ];

        if ($full) {
            $attrs['disabled'] = 'disabled';
            $attrs['title']    = $this->gettext('err_limit');
        }

        return html::div(['class' => 'its-mbox-add'], html::tag('input', $attrs));
    }

    /** @param array<string,array<string,mixed>> $accounts */
    private function listHtml(array $accounts): string
    {
        if ($accounts === []) {
            return html::div(['class' => 'its-mbox-empty'], rcube::Q($this->gettext('empty')));
        }

        $rows = html::tag('tr', [], html::tag('th', [], rcube::Q($this->gettext('col_label')))
            . html::tag('th', [], rcube::Q($this->gettext('col_email')))
            . html::tag('th', [], rcube::Q($this->gettext('col_server')))
            . html::tag('th', [], ''));

        foreach ($accounts as $id => $account) {
            if (!preg_match('/^[a-f0-9]{16}$/', (string) $id)) {
                continue;
            }

            $rows .= html::tag('tr', [], html::tag('td', ['class' => 'its-mbox-cell-label'], rcube::Q($account['label']))
                . html::tag('td', [], rcube::Q($account['email']))
                . html::tag('td', [], rcube::Q($account['imap_uri']))
                . html::tag('td', ['class' => 'its-mbox-actions'],
                    $this->actionLink('edit', $id) . ' ' . $this->actionLink('probe', $id) . ' ' . $this->actionLink('delete', $id)));
        }

        return html::tag('table', ['class' => 'its-mbox-list records-table'], $rows);
    }

    private function actionLink(string $action, string $id): string
    {
        $command = ['edit' => 'edit', 'probe' => 'test', 'delete' => 'delete'][$action];

        return html::a([
            'href'    => '#',
            'class'   => 'its-mbox-link its-mbox-' . $action,
            'onclick' => "return rcmail.command('plugin.its_nextcloud_mbox.$command', '$id')",
        ], rcube::Q($this->gettext('action_' . $action)));
    }

    private function formHtml(): string
    {
        $field = function (string $name, string $type = 'text', array $extra = []): string {
            $label = html::label(['for' => 'its-mbox-' . $name], rcube::Q($this->gettext('field_' . $name)));
            $input = html::tag('input', $extra + [
                'type'         => $type,
                'id'           => 'its-mbox-' . $name,
                'class'        => 'form-control',
                'autocomplete' => $type === 'password' ? 'new-password' : 'off',
                'maxlength'    => $type === 'password' ? 512 : 254,
            ]);
            $hint = $this->hint($name);

            return html::div(['class' => 'form-group its-mbox-field', 'id' => 'its-mbox-group-' . $name], $label . $input . $hint);
        };

        $hidden = html::tag('input', ['type' => 'hidden', 'id' => 'its-mbox-id', 'value' => '']);

        $same = html::div(['class' => 'form-group its-mbox-field its-mbox-same'],
            html::tag('input', ['type' => 'checkbox', 'id' => 'its-mbox-smtp_same', 'checked' => 'checked'])
            . html::label(['for' => 'its-mbox-smtp_same'], rcube::Q($this->gettext('field_smtp_same'))));

        // Filtri: il server si indica solo se è diverso da quello dell'IMAP; l'interruttore è per le
        // caselle il cui server non li offre (le voci Filtri/Assenza/Inoltro spariscono). Il suggerimento
        // dice quando NON serve: quasi sempre.
        $sieveOff = html::div(['class' => 'form-group its-mbox-field its-mbox-same', 'id' => 'its-mbox-group-sieve_off'],
            html::tag('input', ['type' => 'checkbox', 'id' => 'its-mbox-sieve_off'])
            . html::label(['for' => 'its-mbox-sieve_off'], rcube::Q($this->gettext('field_sieve_off')))
            . $this->hint('sieve_off'));

        $buttons = html::div(['class' => 'its-mbox-buttons'],
            $this->button('save', true) . ' ' . $this->button('test') . ' ' . $this->button('cancel'));

        return html::div(['class' => 'its-mbox-form', 'id' => 'its-mbox-form'],
            $hidden
            . $field('label') . $field('name') . $field('email', 'email')
            . $field('imap_uri') . $field('imap_user') . $field('imap_pass', 'password')
            . $field('smtp_uri') . $same . html::div(['id' => 'its-mbox-smtp-auth'],
                $field('smtp_user') . $field('smtp_pass', 'password'))
            . $sieveOff . html::div(['id' => 'its-mbox-sieve-server'], $field('sieve_uri'))
            . $buttons);
    }

    private function hint(string $name): string
    {
        $text = $this->gettext('hint_' . $name);

        // Se il testo manca Roundcube restituisce il nome tra parentesi quadre: il
        // suggerimento è facoltativo, e in quel caso non si mostra nulla.
        return preg_match('/^\[.*\]$/', $text)
            ? ''
            : html::div(['class' => 'its-nc-help its-mbox-hint'], rcube::Q($text));
    }

    private function button(string $name, bool $main = false): string
    {
        $command = ['save' => 'save', 'test' => 'test', 'cancel' => 'cancel'][$name];

        return html::tag('input', [
            'type'    => 'button',
            'class'   => 'button' . ($main ? ' mainaction' : ''),
            'value'   => $this->gettext('button_' . $name),
            'onclick' => "return rcmail.command('plugin.its_nextcloud_mbox.$command')",
        ]);
    }

    // -------------------------------------------------------------------------
    // Azioni delle impostazioni
    // -------------------------------------------------------------------------

    public function actionSave(): void
    {
        if (!$this->guard()) {
            return;
        }

        $id     = $this->postedId();
        $input  = $this->postedInput();
        $result = $id === '' ? $this->store()->add($input) : $this->store()->update($id, $input);

        if (!$result['ok']) {
            $this->reportErrors($result['errors']);
            $this->rc->output->send();

            return;
        }

        // L'identità per comporre: si crea con la casella, si aggiorna se la casella cambia. Se non si
        // riesce a crearla la casella resta salvata: il mittente si sceglie fra le identità esistenti.
        if ($this->identitySync()->sync((string) $result['id']) === null) {
            rcube::write_log('its_nextcloud_mbox', '[WARN] identità non creata per la casella ' . $result['id']);
        }

        $this->rc->output->command('display_message', $this->gettext('saved'), 'confirmation');
        $this->rc->output->command('plugin.its_nextcloud_mbox.saved');
        $this->rc->output->send();
    }

    public function actionDelete(): void
    {
        if (!$this->guard()) {
            return;
        }

        $id = $this->postedId();

        // Prima l'identità (si ritrova dalla casella), poi la casella.
        if ($id !== '') {
            $this->identitySync()->remove($id);
        }

        if ($id !== '' && $this->store()->delete($id)) {
            $this->rc->output->command('display_message', $this->gettext('deleted'), 'confirmation');
            $this->rc->output->command('plugin.its_nextcloud_mbox.saved');
        } else {
            $this->rc->output->command('display_message', $this->gettext('err_unknown'), 'error');
        }

        $this->rc->output->send();
    }

    /**
     * Prova la connessione IMAP e SMTP di una casella (salvata, o del modulo non ancora salvato).
     *
     * Stesse regole del salvataggio, un limite di prove per utente, e il controllo dell'host
     * rifatto qui: le prove sono il punto in cui il SERVER si collega a un indirizzo scelto
     * dall'utente.
     */
    public function actionTest(): void
    {
        if (!$this->guard()) {
            return;
        }

        $limiter = new ProbeLimiter($this->config->probeLimit(), $this->config->probeWindow());
        $log     = (array) ($_SESSION['its_mbox_probes'] ?? []);

        if (!$limiter->allow($log)) {
            $wait = $limiter->retryAfter($log);
            $this->rc->output->command('display_message',
                str_replace('$s', (string) $wait, $this->gettext('too_many_probes')), 'warning');
            $this->rc->output->send();

            return;
        }

        $_SESSION['its_mbox_probes'] = $log;

        $id       = $this->postedId();
        $prepared = $this->store()->prepare($this->postedInput(), $id !== '' ? $id : null);
        $errors   = array_intersect_key($prepared['errors'], array_flip(array_merge(self::PROBE_FIELDS, ['_'])));

        // Un doppione impedisce di SALVARE, non di PROVARE: provare la connessione di un modulo
        // che ripete utente e server di una casella già presente è una richiesta legittima.
        $errors = array_filter($errors, static fn (string $code): bool => $code !== 'duplicate');

        if ($errors !== []) {
            $this->reportErrors($errors);
            $this->rc->output->send();

            return;
        }

        $secrets = $prepared['secrets'];
        $imap    = $prepared['targets']['imap'];
        $smtp    = $prepared['targets']['smtp'];
        $timeout = $this->config->timeout();
        $hide    = [$secrets['imap_pass'], $secrets['smtp_pass']];

        $imapResult = $this->probe()->imap($imap, $secrets['imap_user'], $secrets['imap_pass'], $this->tls()->socketOptions($imap['host']), $timeout);
        $smtpResult = $this->probe()->smtp($smtp, $secrets['smtp_user'], $secrets['smtp_pass'], $this->tls()->socketOptions($smtp['host']), $timeout);

        // I filtri: l'esito si mostra ma NON rende la prova «fallita» (non tutti i server li offrono).
        // Il server si ricontrolla con HostPolicy come per gli altri due.
        $sieveText   = '';
        $sieveCode   = 'off';
        $sieveTarget = Overrides::sieveTarget($prepared['record']);

        if ($sieveTarget === null) {
            $sieveText = $this->gettext('probe_sieve_off');
        } else {
            $checked = $this->policy()->check($sieveTarget['uri'], HostPolicy::KIND_SIEVE);

            if (!$checked['ok']) {
                $sieveCode = $checked['code'];
                $sieveText = $this->gettext('err_' . $checked['code']);
            } else {
                $sieve     = $checked['target'];
                $sieveRes  = $this->probe()->sieve($sieve, $secrets['imap_user'], $secrets['imap_pass'], $this->tls()->socketOptions($sieve['host']), $timeout);
                $sieveCode = $sieveRes['code'];
                $sieveText = $this->describe($sieveRes, $hide);
            }
        }

        rcube::write_log('its_nextcloud_mbox', sprintf(
            '[INFO] prova connessione: imap %s:%d -> %s, smtp %s:%d -> %s, filtri -> %s',
            $imap['host'], $imap['port'], $imapResult['code'],
            $smtp['host'], $smtp['port'], $smtpResult['code'],
            $sieveCode
        ));

        $message = 'IMAP: ' . $this->describe($imapResult, $hide) . ' · SMTP: ' . $this->describe($smtpResult, $hide)
            . ' · ' . $this->gettext('probe_sieve_label') . ': ' . $sieveText;

        if (!$imapResult['ok'] || !$smtpResult['ok']) {
            $type = 'error';
        } else {
            $type = in_array($sieveCode, ['ok', 'off'], true) ? 'confirmation' : 'warning';
        }

        $this->rc->output->command('display_message', rcube::Q($message), $type);
        $this->rc->output->send();
    }

    /**
     * @param array{ok:bool,code:string,detail:string} $result
     * @param string[]                                $hide
     */
    private function describe(array $result, array $hide): string
    {
        $text = $this->gettext('probe_' . ($result['ok'] ? 'ok' : $result['code']));

        if (!$result['ok'] && $result['detail'] !== '') {
            $text .= ' (' . Scrub::text($result['detail'], $hide) . ')';
        }

        return $text;
    }

    /** Controllo comune: richiesta valida (CSRF). */
    private function guard(): bool
    {
        if ($this->rc->check_request()) {
            return true;
        }

        $this->rc->output->command('display_message', $this->gettext('session_expired'), 'error');
        $this->rc->output->send();

        return false;
    }

    private function postedId(): string
    {
        $id = rcube_utils::get_input_value('_id', rcube_utils::INPUT_POST, true);

        return is_string($id) && preg_match('/^[a-f0-9]{16}$/', $id) ? $id : '';
    }

    /** @return array<string,mixed> */
    private function postedInput(): array
    {
        $input = [];

        foreach (self::FIELDS as $field) {
            $value = rcube_utils::get_input_value('_' . $field, rcube_utils::INPUT_POST, true);
            $input[$field] = is_string($value) ? $value : '';
        }

        $same = rcube_utils::get_input_value('_smtp_same', rcube_utils::INPUT_POST, true);
        $input['smtp_same'] = $same === '1';

        $off = rcube_utils::get_input_value('_sieve_off', rcube_utils::INPUT_POST, true);
        $input['sieve_off'] = $off === '1';

        return $input;
    }

    /** @param array<string,string> $errors codici per campo */
    private function reportErrors(array $errors): void
    {
        $general = $errors['_'] ?? null;

        if ($general !== null) {
            $this->rc->output->command('display_message', $this->gettext('err_' . $general), 'error');

            return;
        }

        $texts = [];

        foreach ($errors as $field => $code) {
            $texts[$field] = $this->gettext('err_' . $code);
        }

        $this->rc->output->command('plugin.its_nextcloud_mbox.errors', $texts);
        $this->rc->output->command('display_message', $this->gettext('check_fields'), 'error');
    }
}
