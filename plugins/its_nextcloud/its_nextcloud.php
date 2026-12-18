<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — plugin core dell'integrazione Nextcloud.
 *
 * Non espone funzionalità all'utente oltre alla pagina impostazioni: fornisce
 * il livello credenziali e i client WebDAV/OCS/CalDAV ai plugin
 * its_nextcloud_files e its_nextcloud_calendar, che lo dichiarano come
 * dipendenza con require_plugin().
 *
 * @license AGPL-3.0-or-later.
 */

declare(strict_types=1);

use ITS\Nextcloud\Client;
use ITS\Nextcloud\Config;
use ITS\Nextcloud\Theme;
use ITS\Nextcloud\Credentials;
use ITS\Nextcloud\NcConfigException;
use ITS\Nextcloud\NcException;

class its_nextcloud extends rcube_plugin
{
    /**
     * Il plugin deve essere caricato su ogni task: `mail` per il picker e il
     * pannello iTip, `settings` per la pagina di configurazione, `login` per
     * la presentazione sotto il modulo di accesso e per i colori, che
     * altrimenti si fermavano alla porta — `init()` non gira nemmeno sui task
     * non elencati qui, e sulla pagina di accesso il foglio di stile del
     * branding non veniva incluso affatto.
     */
    public $task = 'login|mail|settings|addressbook|calendar';

    /** @var rcmail */
    private $rc;

    private ?Config $config = null;
    private ?Client $client = null;

    /** Errore di configurazione, mostrato nelle impostazioni invece di rompere. */
    private ?string $configError = null;

    public function init(): void
    {
        $this->rc = rcmail::get_instance();

        self::registerAutoloader();

        $this->add_texts('localization/', true);

        // Una configurazione mancante o incoerente non deve impedire l'uso della
        // webmail: il plugin si disattiva da sé e lo dice nelle impostazioni.
        try {
            $this->config = new Config((array) $this->rc->config->get('its_nextcloud', []));
        } catch (NcConfigException $e) {
            $this->configError = $e->getMessage();
            rcube::write_log('its_nextcloud', '[ERROR] configurazione non valida: ' . $e->getMessage());
        }

        if ($this->rc->task === 'settings') {
            $this->add_hook('preferences_sections_list', [$this, 'preferencesSectionsList']);
            $this->add_hook('preferences_list', [$this, 'preferencesList']);
            $this->add_hook('preferences_save', [$this, 'preferencesSave']);

            // Il salvataggio della scelta del tema avviene in un riquadro: la pagina intera va ricaricata
            // perché il foglio di stile cambia (comando `parent.its_theme_reload`, vedi assets/theme.js).
            $this->include_script('assets/theme.js');

            $this->register_action('plugin.its_nextcloud.verify', [$this, 'actionVerify']);
            $this->register_action('plugin.its_nextcloud.forget', [$this, 'actionForget']);
        }

        // Le regole che servono sempre: pagina di accesso ed elenco dei destinatari che scorre.
        $this->include_stylesheet($this->local_skin_path() . '/base.css');

        // Colori ITServiceNet, spenti di default (`its_nextcloud.branding`): sono l'aspetto dell'intera
        // webmail, non di una funzione, e non dipendono dalla configurazione di Nextcloud.
        if ($this->branding()) {
            $this->include_stylesheet($this->local_skin_path() . '/branding.css');
        }

        // Tema grafico opzionale (spento di default): un secondo foglio di stile, DOPO il branding, che ne
        // prende il posto dove le regole coincidono. Non dipende dalla configurazione di Nextcloud.
        $theme = $this->theme();

        if ($theme !== '') {
            $this->include_stylesheet($this->local_skin_path() . '/theme-' . $theme . '.css');
        }

        // Elastic spegne trascinamento e doppio clic delle liste se la pagina parte stretta (iframe di Nextcloud
        // non ancora dimensionato) e non li riaccende quando si allarga: vedi assets/lists.js.
        if (in_array($this->rc->task, ['mail', 'addressbook'], true)) {
            $this->include_script('assets/lists.js');
        }

        // L'elenco dei suggerimenti dei destinatari non scorre da sé: vale ovunque si completi un
        // indirizzo (scrittura, inviti del calendario), quindi su ogni pagina dopo l'accesso.
        if ($this->rc->task !== 'login') {
            $this->include_script('assets/autocomplete.js');
        }

        if ($this->rc->task === 'login') {
            $this->addLoginFooter();
        }
    }

    /**
     * Il tema grafico da caricare, o stringa vuota per nessuno: la scelta dell'utente (`its_theme` nelle sue
     * preferenze) sul predefinito dell'amministratore (`its_nextcloud.theme`), a meno che l'amministratore
     * non l'abbia bloccata (`its_nextcloud.theme_locked`). Sulla pagina di accesso non c'è un utente: vale
     * il predefinito.
     *
     * Un nome sconosciuto non fa sparire la webmail né fa includere un percorso scelto da chi ha scritto la
     * configurazione: vedi `Theme`.
     */
    private function theme(): string
    {
        $raw = (array) $this->rc->config->get('its_nextcloud', []);

        return Theme::resolve(
            $raw['theme'] ?? '',
            $this->themeLocked(),
            $this->rc->config->get('its_theme', Theme::FOLLOW_DEFAULT)
        );
    }

    /** Aspetto ITServiceNet: colori e, sulla pagina di accesso, il collegamento al sito. */
    private function branding(): bool
    {
        $raw = (array) $this->rc->config->get('its_nextcloud', []);

        return filter_var($raw['branding'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private function themeLocked(): bool
    {
        $raw = (array) $this->rc->config->get('its_nextcloud', []);

        return filter_var($raw['theme_locked'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Riga di presentazione sotto il modulo di accesso.
     *
     * Chi arriva alla pagina di accesso vede il nome del prodotto e basta: una
     * frase che dica *cosa* è questa webmail, e un collegamento a chi la fa,
     * valgono più di un nome da solo — soprattutto per chi ci capita senza
     * sapere cos'è.
     *
     * Si usa il container `loginfooter`, che la skin Elastic mette apposta
     * dentro `#login-footer`, subito dopo il nome del prodotto: nessun file
     * della skin viene toccato.
     *
     * I contenuti dei container vanno aggiunti da init(): i
     * `<roundcube:container>` si risolvono quando il template viene letto, e
     * farlo più tardi non darebbe nessun errore e nessun effetto.
     */
    private function addLoginFooter(): void
    {
        $html = html::div(['class' => 'its-login-about'], rcube::Q($this->gettext('login_tagline')));

        // Il collegamento è lo stesso del logo: in `skin_logo` la chiave
        // `[link]` è già "il nostro sito", e averne due configurabili
        // separatamente vuol dire solo vederli divergere prima o poi.
        $url = $this->branding() ? self::brandLink((array) $this->rc->config->get('skin_logo', [])) : '';

        if ($url !== '') {
            $html .= html::div(
                ['class' => 'its-login-about-link'],
                html::a(
                    ['href' => $url, 'target' => '_blank', 'rel' => 'noopener noreferrer'],
                    rcube::Q($this->gettext('login_site'))
                )
            );
        }

        $this->api->add_content($html, 'loginfooter');
    }

    /**
     * Collegamento al sito, letto dalla configurazione del logo.
     *
     * Roundcube cerca il logo per chiavi via via meno specifiche; qui bastano
     * quelle che nominano `[link]`, nello stesso ordine. Statica e pura, così
     * è verificabile dai test senza avviare Roundcube.
     *
     * @param array $skinLogo contenuto di $config['skin_logo']
     */
    public static function brandLink(array $skinLogo): string
    {
        foreach (['elastic:[link]', '*:[link]', '[link]'] as $key) {
            if (!empty($skinLogo[$key]) && is_string($skinLogo[$key])) {
                return $skinLogo[$key];
            }
        }

        return '';
    }

    /**
     * Autoloader per le classi ITS\Nextcloud\.
     *
     * Roundcube non offre PSR-4 per i plugin. Registrato una sola volta anche se
     * più plugin ITS sono attivi.
     */
    public static function registerAutoloader(): void
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;

        $libDir = __DIR__ . '/lib/';

        // La gerarchia delle eccezioni sta in un unico file: va richiesta
        // esplicitamente perché l'autoloader non può risolverla per nome.
        require_once $libDir . 'Exceptions.php';

        self::registerLibrary('ITS\\Nextcloud\\', $libDir);
    }

    /**
     * Registra un autoloader per un namespace dei plugin ITS.
     *
     * Ogni plugin ha le proprie classi in `lib/` sotto un sotto-namespace, e
     * l'autoloader del core non può risolverle: `ITS\Nextcloud\Files\Picker`
     * cercherebbe `its_nextcloud/lib/Files/Picker.php`, che sta invece in
     * `its_nextcloud_files/lib/Picker.php`. Ogni plugin registra quindi il
     * proprio prefisso:
     *
     *     its_nextcloud::registerLibrary('ITS\\Nextcloud\\Files\\', __DIR__ . '/lib/');
     *
     * Gli autoloader si concatenano: quello del core non trova il file, non
     * solleva, e PHP passa al successivo.
     *
     * @param string $prefix namespace con backslash finale
     * @param string $libDir directory con slash finale
     */
    public static function registerLibrary(string $prefix, string $libDir): void
    {
        static $seen = [];

        if (isset($seen[$prefix])) {
            return;
        }

        $seen[$prefix] = true;

        spl_autoload_register(static function (string $class) use ($prefix, $libDir): void {
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }

            $relative = substr($class, strlen($prefix));
            $path     = $libDir . str_replace('\\', '/', $relative) . '.php';

            if (is_file($path)) {
                require_once $path;
            }
        });
    }

    /**
     * Client Nextcloud per l'utente corrente.
     *
     * Punto di accesso per gli altri plugin ITS:
     *
     *     $core = $this->rc->plugins->get_plugin('its_nextcloud');
     *     $client = $core->client();
     *
     * @throws NcConfigException se il plugin non è configurato
     */
    public function client(): Client
    {
        if ($this->config === null) {
            throw new NcConfigException($this->configError ?? 'its_nextcloud non configurato.');
        }

        if ($this->client === null) {
            $this->client = new Client($this->config, new Credentials($this->config, $this->rc), $this->rc);
        }

        return $this->client;
    }

    /** true se il plugin è configurato e utilizzabile. */
    public function isAvailable(): bool
    {
        return $this->config !== null;
    }

    /**
     * Descrizione dell'integrazione, in cima alla pagina delle impostazioni.
     *
     * Elenca **solo le funzioni realmente attive**, interrogando i plugin
     * caricati: promettere l'RSVP dove il plugin calendario non è installato
     * manderebbe l'utente a cercare pulsanti che non esistono.
     *
     * Dice anche DOVE si vede l'effetto di queste credenziali, che è la domanda
     * naturale davanti a un campo password: la sezione Contatti, il pannello
     * degli inviti, il pulsante in composizione.
     */
    private function introHtml(): string
    {
        $plugins = $this->rc->plugins;

        $items = [];

        if ($plugins->get_plugin('its_nextcloud_files') !== false) {
            $items[] = $this->gettext('intro_files');
        }

        if ($plugins->get_plugin('its_nextcloud_calendar') !== false) {
            $items[] = $this->gettext('intro_calendar');
        }

        if ($plugins->get_plugin('its_nextcloud_contacts') !== false) {
            $items[] = $this->gettext('intro_contacts');
        }

        $html = html::div([], rcube::Q($this->gettext('intro_lead')));

        if ($items !== []) {
            $list = '';

            foreach ($items as $item) {
                // Testo semplice ed escapato: nessun markup nei file di
                // localizzazione, così una traduzione non può iniettare HTML
                // nella pagina delle impostazioni.
                $list .= html::tag('li', [], rcube::Q($item));
            }

            $html .= html::tag('ul', ['class' => 'its-nc-intro-list'], $list);
        }

        // Le credenziali valgono per tutte e tre le funzioni: è il motivo per cui
        // si inseriscono una volta sola, qui.
        $html .= html::div(['class' => 'its-nc-help'], rcube::Q($this->gettext('intro_credentials')));

        // Provenienza: chi fornisce l'integrazione e a che titolo. In fondo,
        // perché è informazione di contesto e non un'istruzione da seguire.
        $html .= html::div(['class' => 'its-nc-vendor'], rcube::Q($this->gettext('intro_vendor')));

        return html::div(['class' => 'its-nc-intro'], $html);
    }

    // -------------------------------------------------------------------------
    // Pagina impostazioni
    // -------------------------------------------------------------------------

    public function preferencesSectionsList(array $args): array
    {
        $args['list']['its_nextcloud'] = [
            'id'      => 'its_nextcloud',
            'section' => rcube::Q($this->gettext('section_title')),
        ];

        return $args;
    }

    /**
     * Menu «Tema grafico» nelle preferenze generali (Interfaccia utente). Non c'è se l'amministratore ha
     * bloccato la scelta: non si offre un controllo che non ha effetto.
     */
    private function themeOption(array $args): array
    {
        if ($this->themeLocked() || !isset($args['blocks']['main'])) {
            return $args;
        }

        $raw     = (array) $this->rc->config->get('its_nextcloud', []);
        $default = Theme::normalize($raw['theme'] ?? '');
        $current = Theme::choice($this->rc->config->get('its_theme', Theme::FOLLOW_DEFAULT));

        $select = new html_select(['name' => '_its_theme', 'id' => 'its-theme', 'class' => 'custom-select']);
        $select->add(
            $this->gettext('theme_default') . ' (' . $this->gettext('theme_name_' . ($default !== '' ? $default : 'none')) . ')',
            Theme::FOLLOW_DEFAULT
        );
        $select->add($this->gettext($this->branding() ? 'theme_name_none' : 'theme_name_standard'), Theme::NONE);

        foreach (Theme::NAMES as $name) {
            $select->add($this->gettext('theme_name_' . $name), $name);
        }

        $args['blocks']['main']['options']['its_theme'] = [
            'title'   => html::label('its-theme', rcube::Q($this->gettext('theme_label'))),
            'content' => $select->show($current),
        ];

        return $args;
    }

    public function preferencesList(array $args): array
    {
        if ($args['section'] === 'general') {
            return $this->themeOption($args);
        }

        if ($args['section'] !== 'its_nextcloud') {
            return $args;
        }

        $args['blocks']['its_nextcloud'] = [
            'name'    => rcube::Q($this->gettext('section_title')),
            'options' => [],
        ];

        if ($this->config === null) {
            $args['blocks']['its_nextcloud']['options']['error'] = [
                'title'   => rcube::Q($this->gettext('status')),
                'content' => html::div(
                    ['class' => 'boxerror'],
                    rcube::Q($this->gettext('not_configured')) . ' ' . rcube::Q((string) $this->configError)
                ),
            ];

            return $args;
        }

        $credentials = $this->client()->credentials();

        // Cosa fa questa pagina, prima dei campi da compilare. Senza, l'utente
        // vede una richiesta di credenziali senza sapere a cosa servono né dove
        // ne vedrà l'effetto.
        $args['blocks']['its_nextcloud']['options']['intro'] = [
            'title'   => '',
            'content' => $this->introHtml(),
        ];

        // Riquadro informativo: dove punta il plugin e con quale identità.
        $args['blocks']['its_nextcloud']['options']['server'] = [
            'title'   => rcube::Q($this->gettext('server')),
            'content' => html::span(['class' => 'its-nc-value'], rcube::Q($this->config->publicUrl())),
        ];

        // Modificabile: la derivazione automatica è un default, non una regola.
        // Quando l'uid Nextcloud non coincide con la local-part dell'indirizzo,
        // l'utente deve poterlo correggere da sé.
        $usernameInput = new html_inputfield([
            'name'        => '_its_nc_username',
            'id'          => 'its-nc-username',
            'size'        => 30,
            'placeholder' => $credentials->derivedUsername(),
        ]);

        $args['blocks']['its_nextcloud']['options']['account'] = [
            'title'   => html::label('its-nc-username', rcube::Q($this->gettext('nc_username'))),
            'content' => $usernameInput->show($credentials->hasUsernameOverride() ? $credentials->ncUsername() : '')
                . html::div(
                    ['class' => 'its-nc-help'],
                    // Istruzioni generali, senza nomi: il testo non deve contenere lo
                    // username ricavato né esempi con nomi di persone. Il valore che
                    // si userebbe lasciando vuoto sta già nel segnaposto del campo.
                    rcube::Q($this->gettext('nc_username_help'))
                ),
        ];

        $input = new html_inputfield([
            'name'         => '_its_nc_apppassword',
            'id'           => 'its-nc-apppassword',
            'type'         => 'password',
            'size'         => 40,
            'autocomplete' => 'new-password',
            // placeholder: se una credenziale è già salvata non mostriamo
            // nulla di essa, solo il fatto che c'è.
            'placeholder'  => $credentials->hasStoredSecret()
                ? $this->gettext('apppassword_saved')
                : $this->gettext('apppassword_placeholder'),
        ]);

        $help = html::div(
            ['class' => 'its-nc-help'],
            rcube::Q($this->gettext('apppassword_help'))
        );

        $args['blocks']['its_nextcloud']['options']['apppassword'] = [
            'title'   => html::label('its-nc-apppassword', rcube::Q($this->gettext('apppassword'))),
            'content' => $input->show() . $help,
        ];

        // Esito dell'ultima verifica, se l'utente l'ha appena eseguita.
        $verification = $this->rc->config->get('its_nextcloud_last_verify');

        if ($credentials->hasStoredSecret() && $credentials->isRejected()) {
            // Nextcloud ha risposto 401 alla credenziale salvata: non è stata
            // cancellata, e va detto che c'è e cosa fare. Ha la
            // precedenza sull'esito dell'ultima verifica, che può essere vecchio.
            $rejectedAt = $credentials->rejectedAt();

            $args['blocks']['its_nextcloud']['options']['status'] = [
                'title'   => rcube::Q($this->gettext('status')),
                'content' => html::span(
                    ['class' => 'its-nc-fail'],
                    rcube::Q($this->gettext([
                        'name' => 'status_rejected',
                        'vars' => ['user' => $credentials->ncUsername()],
                    ]))
                ) . ($rejectedAt !== null
                    ? html::span(['class' => 'its-nc-meta'], rcube::Q($this->rc->format_date($rejectedAt)))
                    : ''),
            ];
        } elseif (is_array($verification)) {
            $args['blocks']['its_nextcloud']['options']['status'] = [
                'title'   => rcube::Q($this->gettext('status')),
                'content' => $this->renderVerification($verification),
            ];
        }

        $this->include_script('assets/settings.js');
        $this->include_stylesheet($this->local_skin_path() . '/settings.css');

        $this->rc->output->add_label(
            'its_nextcloud.verify_running',
            'its_nextcloud.forget_confirm'
        );

        $buttons = html::p(
            ['class' => 'its-nc-actions'],
            $this->rc->output->button([
                'command' => 'plugin.its_nextcloud.verify',
                'type'    => 'input',
                'class'   => 'button',
                'label'   => 'its_nextcloud.verify',
            ])
            . ($credentials->hasStoredSecret()
                ? ' ' . $this->rc->output->button([
                    'command' => 'plugin.its_nextcloud.forget',
                    'type'    => 'input',
                    'class'   => 'button',
                    'label'   => 'its_nextcloud.forget',
                ])
                : '')
        );

        $args['blocks']['its_nextcloud']['options']['actions'] = [
            'title'   => '',
            'content' => $buttons,
        ];

        return $args;
    }

    /** Salva la scelta del tema e, se cambia quello che si vede, fa ricaricare la pagina intera. */
    private function themeSave(array $args): array
    {
        $posted = rcube_utils::get_input_value('_its_theme', rcube_utils::INPUT_POST);

        // Scelta bloccata, o campo assente (modulo non nostro): non si tocca la preferenza.
        if ($this->themeLocked() || !is_string($posted)) {
            return $args;
        }

        $raw    = (array) $this->rc->config->get('its_nextcloud', []);
        $before = Theme::resolve($raw['theme'] ?? '', false, $this->rc->config->get('its_theme', Theme::FOLLOW_DEFAULT));
        $choice = Theme::choice($posted);
        $after  = Theme::resolve($raw['theme'] ?? '', false, $choice);

        $args['prefs']['its_theme'] = $choice;

        if ($after !== $before) {
            $this->rc->output->command('parent.its_theme_reload');
        }

        return $args;
    }

    public function preferencesSave(array $args): array
    {
        if ($args['section'] === 'general') {
            return $this->themeSave($args);
        }

        if ($args['section'] !== 'its_nextcloud' || $this->config === null) {
            return $args;
        }

        $credentials = $this->client()->credentials();
        $changed     = false;

        // --- username -------------------------------------------------------
        // Campo vuoto = "usa la derivazione automatica": cancella l'override.
        $username = rcube_utils::get_input_value('_its_nc_username', rcube_utils::INPUT_POST, true);

        if (is_string($username)) {
            $username = trim($username);
            $previous = $credentials->ncUsername();

            // Digitare esattamente il valore derivato equivale a non impostare
            // nulla: si evita un override che diverrebbe stantio se cambiasse
            // la configurazione.
            if ($username === $credentials->derivedUsername()) {
                $username = '';
            }

            $credentials->storeUsername($username);

            // Client tiene in cache identità e client protocollari: dopo un
            // cambio di username andrebbero ricostruiti, altrimenti la verifica
            // girerebbe ancora sull'account precedente.
            $this->client()->reset();

            if ($credentials->ncUsername() !== $previous) {
                $changed = true;
            }
        }

        // --- app-password ---------------------------------------------------
        $password = rcube_utils::get_input_value('_its_nc_apppassword', rcube_utils::INPUT_POST, true);

        // Campo vuoto = "non cambiare": non azzera una credenziale già salvata.
        if (!is_string($password) || trim($password) === '') {
            // Se è cambiato solo lo username, la credenziale salvata va
            // rivalidata: era stata verificata per un altro account.
            if ($changed && $credentials->hasStoredSecret()) {
                $this->rememberVerification($this->adoptRecognisedUid($this->client()->verify()));
            }

            return $args;
        }

        try {
            $credentials->store($password);
            $this->client()->reset();

            // Validazione immediata: dire subito che la app-password è sbagliata
            // costa una chiamata e risparmia all'utente di scoprirlo al primo
            // utilizzo.
            $result = $this->adoptRecognisedUid($this->client()->verify());
            $this->rememberVerification($result);

            $saved = $result['ok']
                ? $this->gettext('apppassword_saved_ok')
                : $this->gettext('apppassword_saved_invalid');

            if (!empty($result['adopted'])) {
                $saved .= ' ' . $this->gettext(['name' => 'username_adopted', 'vars' => ['user' => $result['nc_user']]]);
            }

            $this->rc->output->command('display_message', $saved, $result['ok'] ? 'confirmation' : 'warning');
        } catch (NcException $e) {
            $this->rc->output->command('display_message', rcube::Q($e->getMessage()), 'error');
            rcube::write_log('its_nextcloud', '[ERROR] salvataggio credenziale: ' . $e->getMessage());
        }

        return $args;
    }

    // -------------------------------------------------------------------------
    // Azioni
    // -------------------------------------------------------------------------

    /**
     * Verifica la connessione e ricarica la pagina impostazioni.
     *
     * Se il modulo ha una app-password compilata, la verifica usa QUELLA, senza
     * salvarla. È il flusso naturale — si incolla la credenziale e si preme il
     * pulsante che sta sotto — e prima non funzionava: la verifica girava sulla
     * credenziale salvata, cioè nessuna, e riportava un rifiuto di Nextcloud
     * senza che fosse partita alcuna richiesta.
     *
     * Non la salva di proposito: un pulsante che si chiama "Verifica" non deve
     * scrivere nelle preferenze. A memorizzarla pensa Salva, che verifica a sua
     * volta.
     */
    public function actionVerify(): void
    {
        if (!$this->rc->check_request()) {
            $this->rc->output->command('display_message', $this->gettext('session_expired'), 'error');
            $this->rc->output->send();

            return;
        }

        $typed = rcube_utils::get_input_value('_its_nc_apppassword', rcube_utils::INPUT_POST, true);
        $typed = is_string($typed) ? trim($typed) : '';

        // Lo username compilato ma non ancora salvato va usato anche lui:
        // verificare la credenziale contro un account diverso da quello che si
        // sta impostando darebbe un esito che non riguarda ciò che si vede.
        $typedUser = rcube_utils::get_input_value('_its_nc_username', rcube_utils::INPUT_POST, true);
        $typedUser = is_string($typedUser) ? trim($typedUser) : '';

        try {
            if ($typed !== '') {
                $this->client()->credentials()->useTransient($typed, $typedUser);
            }

            $result = $this->client()->verify();
        } catch (NcException $e) {
            $result = [
                'ok'       => false,
                'username' => '',
                'nc_user'  => '',
                'message'  => 'error',
                'detail'   => $e->getMessage(),
            ];
        }

        // Una credenziale non salvata non deve entrare nello stato mostrato in
        // pagina: lì si riporta com'è configurata l'integrazione, non l'esito di
        // una prova su un valore che potrebbe non essere mai memorizzato.
        if ($typed === '') {
            $this->rememberVerification($result);
        }

        $this->rc->output->command(
            'display_message',
            $this->verificationMessage($result, $typed !== ''),
            $result['ok'] ? 'confirmation' : 'error'
        );

        // Con una credenziale appena incollata NON si ricarica la sezione: il
        // reload svuoterebbe il campo, e il messaggio dice di premere Salva —
        // che a quel punto salverebbe il vuoto. Non c'è nemmeno nulla da
        // aggiornare, perché lo stato in pagina non è cambiato.
        if ($typed === '') {
            $this->rc->output->command('plugin.its_nextcloud.reload_settings');
        }

        $this->rc->output->send();
    }

    /** Cancella la credenziale salvata. */
    public function actionForget(): void
    {
        if (!$this->rc->check_request()) {
            $this->rc->output->command('display_message', $this->gettext('session_expired'), 'error');
            $this->rc->output->send();

            return;
        }

        $this->client()->credentials()->forget();
        $this->rememberVerification(null);

        $this->rc->output->command('display_message', $this->gettext('forget_done'), 'confirmation');
        $this->rc->output->command('plugin.its_nextcloud.reload_settings');
        $this->rc->output->send();
    }

    // -------------------------------------------------------------------------
    // Esito della verifica
    // -------------------------------------------------------------------------

    /**
     * Dopo una verifica riuscita con un alias di login, salva l'uid riconosciuto.
     *
     * Il campo "Utente Nextcloud" deve contenere lo user di Nextcloud, non un
     * indirizzo di posta o un alias che funziona oggi e può smettere domani.
     * Si adotta solo qui, al salvataggio: il pulsante «Verifica» non scrive nelle
     * preferenze. Se l'uid coincide con quello derivato non serve nessun override.
     *
     * @param array $result esito di Client::verify()
     * @return array lo stesso esito; se si è adottato l'uid, `message` è vuoto,
     *               `username` è l'uid e `adopted` è true
     */
    private function adoptRecognisedUid(array $result): array
    {
        if (!$result['ok'] || $result['message'] !== 'alias') {
            return $result;
        }

        $uid = Credentials::uidToAdopt((string) $result['username'], (string) $result['nc_user']);

        if ($uid === null) {
            return $result;
        }

        $credentials = $this->client()->credentials();
        $credentials->storeUsername($uid === $credentials->derivedUsername() ? '' : $uid);
        $this->client()->reset();

        return ['message' => '', 'username' => $uid, 'adopted' => true] + $result;
    }

    /**
     * Conserva l'esito nelle preferenze.
     *
     * Senza il segreto e senza dati sensibili: solo uid e codice
     * dell'esito, per poterlo mostrare dopo il reload della pagina.
     */
    private function rememberVerification(?array $result): void
    {
        $prefs = $this->rc->user->get_prefs();

        $prefs['its_nextcloud_last_verify'] = $result === null ? false : [
            'ok'       => (bool) $result['ok'],
            'username' => (string) $result['username'],
            'nc_user'  => (string) $result['nc_user'],
            'message'  => (string) $result['message'],
            'detail'   => substr((string) $result['detail'], 0, 300),
            'at'       => time(),
        ];

        $this->rc->user->save_prefs($prefs);
        $this->rc->config->set_user_prefs($prefs);
    }

    /**
     * @param bool $typed la verifica ha usato una credenziale incollata e non
     *                    ancora salvata: l'esito va detto in modo diverso,
     *                    perché "funziona" senza "premi Salva" farebbe credere
     *                    di aver finito.
     */
    private function verificationMessage(array $result, bool $typed = false): string
    {
        // Nextcloud riconosce un account diverso dal nome usato per entrare: è un
        // caso lecito (alias di login, utente Nextcloud diverso dalla posta), e la
        // connessione funziona. Lo si dice, ma non come avviso.
        if ($result['ok'] && $result['message'] === 'alias') {
            return $this->gettext([
                'name' => $typed ? 'verify_typed_alias' : 'verify_alias',
                'vars' => ['nc' => $result['nc_user'], 'login' => $result['username']],
            ]);
        }

        if ($result['ok']) {
            return $typed
                ? $this->gettext(['name' => 'verify_typed_ok', 'vars' => ['user' => $result['nc_user']]])
                : $this->gettext([
                    'name' => 'verify_ok',
                    'vars' => ['user' => $result['nc_user']],
                ]);
        }

        switch ($result['message']) {
            case 'auth':
                return $typed
                    ? $this->gettext('verify_typed_rejected')
                    : $this->gettext('verify_auth_failed');
            case 'missing':
                return $this->gettext('verify_missing_credential');
            case 'unreachable':
                return $this->gettext('verify_unreachable');
            default:
                return $this->gettext('verify_failed') . ' ' . $result['detail'];
        }
    }

    private function renderVerification(array $verification): string
    {
        $ok    = !empty($verification['ok']);
        $class = $ok ? 'its-nc-ok' : 'its-nc-fail';

        $lines = [];

        $lines[] = html::span(
            ['class' => $class],
            rcube::Q($this->verificationMessage($verification + ['username' => '', 'detail' => '']))
        );

        if (!empty($verification['at'])) {
            $lines[] = html::span(
                ['class' => 'its-nc-meta'],
                rcube::Q($this->rc->format_date((int) $verification['at']))
            );
        }

        return html::div(['class' => 'its-nc-status'], implode('<br>', $lines));
    }
}
