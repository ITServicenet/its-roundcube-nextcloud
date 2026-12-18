<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_contacts — le rubriche Nextcloud dentro Roundcube.
 *
 * Le rubriche CardDAV dell'utente compaiono fra le sorgenti di Roundcube: si
 * cercano, si sfogliano, si usano per indirizzare i messaggi, e i contatti si
 * creano e si modificano dai due lati. Nextcloud resta l'unico archivio — qui non
 * c'è una seconda copia autorevole: ogni scrittura va subito su CardDAV.
 *
 * Quali rubriche siano scrivibili lo decide Nextcloud, con le ACL della
 * collection: una rubrica condivisa in sola lettura risulta tale anche qui.
 *
 * Non dipende dal plugin community `carddav`: quello mantiene un mirror completo
 * con sincronizzazione incrementale, un modello di gruppi proprio e un suo schema
 * di cifratura delle credenziali. Qui basta una copia locale per la ricerca e le
 * credenziali che il core già custodisce. Il prezzo di questa scelta è dichiarato:
 * dei campi della vCard si gestiscono solo quelli che Roundcube mostra — nome,
 * organizzazione, email, telefoni — e gli altri si preservano senza toccarli;
 * niente foto e niente gruppi di contatti (le CATEGORIES di Nextcloud).
 *
 * Tutte le chiamate verso Nextcloud sono server-side e sempre con l'identità
 * dell'utente (principi P2 e P5).
 *
 * @license AGPL-3.0-or-later.
 */

declare(strict_types=1);

use ITS\Nextcloud\Contacts\ContactStore;
use ITS\Nextcloud\Contacts\NextcloudAddressBook;
use ITS\Nextcloud\NcException;
use ITS\Nextcloud\Path;

class its_nextcloud_contacts extends rcube_plugin
{
    /**
     * Serve in mail (completamento destinatari), addressbook (elenco) e settings
     * (scelta della rubrica predefinita di Roundcube).
     */
    public $task = 'mail|addressbook|settings';

    /**
     * Id della sorgente unica.
     *
     * Una sola per tutte le rubriche Nextcloud: Roundcube elenca le sorgenti in
     * modo piatto, quindi il raggruppamento si ottiene esponendo le rubriche come
     * GRUPPI di questa sorgente. Vedi la nota in NextcloudAddressBook.
     */
    private const SOURCE_ID = 'its_nextcloud';

    /** Nome della sezione del modulo che ospita la scelta della rubrica. */
    private const FORM_SECTION = 'its_nextcloud_book';

    /** @var rcmail */
    private $rc;

    /** @var its_nextcloud|null */
    private $core;

    private ?ContactStore $store = null;

    /** Istanze già create nella richiesta corrente, per id sorgente. */
    private array $instances = [];

    /** true nel completamento dei destinatari: le rubriche non si propongono come gruppi. */
    private bool $hideGroupSuggestions = false;

    public function init(): void
    {
        $this->rc = rcmail::get_instance();

        $this->require_plugin('its_nextcloud');

        $core = $this->rc->plugins->get_plugin('its_nextcloud');

        if (!$core instanceof its_nextcloud || !$core->isAvailable()) {
            return;
        }

        // sabre/vobject interpreta le vCard. Se manca, ogni contatto risulterebbe
        // illeggibile e la rubrica comparirebbe vuota: un guasto indistinguibile
        // da "non ho contatti". Meglio disattivarsi dicendolo.
        if (!class_exists('Sabre\\VObject\\Reader')) {
            $core->client()->log(
                'its_nextcloud_contacts disattivato: sabre/vobject non disponibile.',
                'error'
            );

            return;
        }

        $this->core = $core;

        its_nextcloud::registerLibrary('ITS\\Nextcloud\\Contacts\\', __DIR__ . '/lib/');

        $this->add_texts('localization/', true);

        $this->add_hook('addressbooks_list', [$this, 'addressBooksList']);
        $this->add_hook('addressbook_get', [$this, 'addressBookGet']);

        // Trascinare un contatto su un'altra rubrica: per Roundcube è "aggiungi al
        // gruppo", ma qui un gruppo è una collection CardDAV vera e la richiesta è
        // uno spostamento. Vedi groupAddMembers(). Lo script toglie la riga spostata
        // dalla vista: senza, resterebbe visibile con un id che non esiste più.
        $this->add_hook('group_addmembers', [$this, 'groupAddMembers']);

        if ($this->rc->task === 'addressbook') {
            $this->include_script('assets/move.js');
        }

        // Il modulo del contatto: ci si aggiunge la scelta della rubrica Nextcloud,
        // che il menu delle sorgenti non può offrire.
        $this->add_hook('contact_form', [$this, 'contactForm']);

        $this->register_action('plugin.its_nextcloud_contacts.addcontact', [$this, 'actionAddContact']);

        if ($this->rc->task === 'mail') {
            $this->mailContactChooser();

            if ($this->rc->action === 'autocomplete') {
                $this->enableAutocomplete();
            }
        }
    }

    /**
     * Mette le rubriche Nextcloud fra quelle usate dal completamento dei destinatari.
     *
     * Digitando un nome nel campo A:/Cc:, Roundcube cerca solo nelle rubriche
     * elencate in `autocomplete_addressbooks`, che di serie è la sola personale
     * (`sql`) più le raccolte automatiche. Una sorgente fornita da un plugin
     * compare nell'elenco dei contatti e nel selettore di indirizzi, ma NON qui
     * finché qualcuno non la aggiunge: era il difetto — il completamento non
     * proponeva nessun contatto Nextcloud.
     *
     * L'id della sorgente è uno solo e fisso (`its_nextcloud`: le rubriche sono i
     * suoi gruppi), quindi si può aggiungere a runtime senza una configurazione per
     * utente. Si fa solo per l'azione `autocomplete`: negli altri casi l'elenco non
     * serve e non c'è motivo di toccarlo.
     *
     * Si accoda a ciò che c'è, senza sostituirlo: le rubriche che l'amministratore
     * ha già scelto restano. Si disattiva con `autocomplete => false` nella
     * configurazione del plugin.
     *
     * Senza nessuna rubrica Nextcloud la sorgente non esiste (vedi
     * addressBooksList): aggiungerla farebbe ricadere Roundcube su un'altra rubrica.
     */
    private function enableAutocomplete(): void
    {
        $config = (array) $this->rc->config->get('its_nextcloud_contacts', []);

        if (array_key_exists('autocomplete', $config) && !$config['autocomplete']) {
            return;
        }

        if ($this->books() === []) {
            return;
        }

        // Dentro il completamento un nome di rubrica che combacia con ciò che si
        // digita non deve proporre l'intera rubrica come gruppo di destinatari: le
        // rubriche Nextcloud sono esposte come gruppi, ma non sono liste di
        // distribuzione, e un clic sbagliato scriverebbe a migliaia di persone.
        $this->hideGroupSuggestions = true;

        $list = (array) $this->rc->config->get('autocomplete_addressbooks', ['sql']);

        if (!in_array(self::SOURCE_ID, $list, true)) {
            $list[] = self::SOURCE_ID;
            $this->rc->config->set('autocomplete_addressbooks', $list);
        }
    }

    /**
     * Prepara la scelta della rubrica per "aggiungi ai contatti".
     *
     * Il comando nativo di Roundcube scrive sempre nella rubrica predefinita. Lo si
     * intercetta lato client (`register_command`) per chiedere prima dove salvare:
     * qui si passano al client le rubriche scrivibili e le etichette.
     *
     * La versione precedente aggiungeva voci al menu del mittente. Ha richiesto tre
     * correzioni e non funzionava ancora, perché quel menu è territorio della
     * skin: `ui.js` disattiva i gestori delle voci a ogni apertura e riaggancia il
     * proprio a tutto ciò che ha classe `addressbook` — la stessa che serve per
     * l'icona. Intercettare il comando toglie di mezzo quella convivenza: il
     * gestore registrato ha la precedenza su quello interno, e l'indirizzo arriva
     * come argomento invece di essere ricavato dal DOM.
     *
     * L'elenco delle rubriche sta in cache di sessione (`Client::addressBooks()`),
     * quindi non aggiunge chiamate a Nextcloud nel percorso di rendering
     * (principio P7).
     */
    private function mailContactChooser(): void
    {
        $books = [];

        foreach ($this->books() as $book) {
            if (!empty($book['writable'])) {
                $books[] = ['id' => $book['id'], 'name' => $book['label']];
            }
        }

        // Nessuna rubrica scrivibile: non si intercetta nulla e il comando nativo
        // resta quello di Roundcube.
        if ($books === []) {
            return;
        }

        $this->include_script('assets/contacts.js');

        $this->rc->output->set_env('its_nc_books', $books);
        $this->rc->output->add_label(
            'its_nextcloud_contacts.adding_contact',
            'its_nextcloud_contacts.where_to_save',
            'its_nextcloud_contacts.personal_book',
            'its_nextcloud_contacts.no_sender'
        );
    }

    public function addressBooksList(array $args): array
    {
        $books = $this->books();

        // Nessuna rubrica su Nextcloud, o Nextcloud non raggiungibile: la
        // sorgente non compare affatto, invece di comparire vuota. Una voce che
        // non contiene nulla e non spiega perché è peggio della sua assenza.
        if ($books === []) {
            return $args;
        }

        $args['sources'][self::SOURCE_ID] = [
            'id'   => self::SOURCE_ID,
            'name' => $this->gettext('sourcename'),

            // Le singole rubriche compaiono come gruppi annidati sotto questa
            // voce: è l'unico raggruppamento che Roundcube sappia disegnare.
            'groups' => true,

            // Scrivibile se almeno una rubrica lo è. Lo decide Nextcloud con le
            // ACL, non questo plugin: chi vede solo rubriche condivise in lettura
            // non deve trovarsi la sorgente offerta come destinazione di
            // salvataggio, e chi ha una rubrica propria deve poterci scrivere.
            'readonly' => !$this->hasWritableBook($books),

            // Su CardDAV non esiste un cestino: l'eliminazione è definitiva, e
            // dichiarare `undelete` porterebbe Roundcube a offrire un ripristino
            // che non può funzionare. `deletable` riguarda la sorgente stessa, che
            // non si elimina da qui.
            'undelete'  => false,
            'deletable' => false,
        ];

        return $args;
    }

    /** @param array<int,array{writable:bool}> $books */
    private function hasWritableBook(array $books): bool
    {
        foreach ($books as $book) {
            if (!empty($book['writable'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Restituisce l'istanza della rubrica richiesta.
     *
     * L'id arriva da Roundcube ma origina dal client: va risolto contro l'elenco
     * dell'utente, mai usato per comporre un href. È lo stesso controllo dei
     * calendari, e la ragione è identica — senza, si potrebbe leggere la rubrica
     * di un altro utente.
     */
    public function addressBookGet(array $args): array
    {
        if ((string) ($args['id'] ?? '') !== self::SOURCE_ID) {
            return $args;
        }

        $books = $this->books();

        if ($books === []) {
            return $args;
        }

        // Roundcube chiede più volte la stessa sorgente nella stessa richiesta:
        // riusare l'istanza evita di ricostruire la copia locale ogni volta.
        if (!isset($this->instances[self::SOURCE_ID])) {
            $this->instances[self::SOURCE_ID] = new NextcloudAddressBook(
                $this->store(),
                $books,
                $this->gettext('sourcename'),
                $this->defaultBookName()
            );

            $this->instances[self::SOURCE_ID]->hideGroupMatches($this->hideGroupSuggestions);

            // Al client serve sapere, PRIMA di un trascinamento, quali rubriche
            // non accettano scritture e perché: vedi assets/move.js. Solo nei
            // contatti, dove si trascina — altrove sarebbe un env inutile.
            if ($this->rc->task === 'addressbook') {
                $this->rc->output->set_env('its_nextcloud_contacts_books', array_combine(
                    array_column($books, 'id'),
                    array_map(
                        static fn (array $b): array => ['writable' => (bool) $b['writable'], 'kind' => (string) $b['kind']],
                        $books
                    )
                ));
            }
        }

        $args['instance'] = $this->instances[self::SOURCE_ID];

        return $args;
    }

    /**
     * Trascinare un contatto su un'altra rubrica Nextcloud: è uno spostamento.
     *
     * Il core chiama il gancio `group_addmembers` PRIMA di chiamare
     * `add_to_group()` sulla sorgente, e gli lascia decidere l'esito al posto
     * suo se si imposta `abort`. Qui si prende sempre quella strada quando la
     * sorgente è la nostra: `add_to_group()` chiamato una volta sola, da
     * questo gancio, sa già distinguere da solo "il contatto è già lì" da
     * "va spostato" (vedi quel metodo) — non serve prevederlo qui e il
     * risultato è lo stesso identico oggetto di `NextcloudAddressBook` che il
     * core avrebbe usato, perché `addressbook_get` lo mette in cache per
     * l'intera richiesta.
     *
     * Il messaggio d'errore del core, senza questo gancio, sarebbe sempre il
     * generico "si è verificato un errore nel salvataggio": qui si passa
     * quello vero (`message`). Dopo uno spostamento riuscito si dice al
     * browser quali righe togliere dalla vista — per id preciso
     * (`assets/move.js`, `its_nextcloud_contacts_moved`), non per selezione
     * corrente come farebbe il comando nativo `remove_group_contacts`: con un
     * trascinamento la selezione al momento in cui arriva questa risposta
     * asincrona non è garantita uguale a quella che l'ha avviato, e senza
     * questo la riga resterebbe visibile con un id che non esiste più nella
     * rubrica di provenienza — ritrascinarla dà «il contatto non è più in
     * questa rubrica», vero ma non spiega perché.
     */
    public function groupAddMembers(array $args): array
    {
        if ((string) ($args['source'] ?? '') !== self::SOURCE_ID) {
            return $args;
        }

        $contacts = $this->bookInstance();

        if ($contacts === null) {
            return $args;
        }

        $ids = is_array($args['ids'] ?? null) ? $args['ids'] : explode(',', (string) ($args['ids'] ?? ''));
        $gid = (string) ($args['group_id'] ?? '');

        $result = $contacts->add_to_group($gid, $ids);

        $args['abort']  = true;
        $args['result'] = $result;
        $args['ids']    = $ids;

        if ($result) {
            foreach ($contacts->takeMoved() as $bookId => $movedIds) {
                $this->rc->output->command('its_nextcloud_contacts_moved', [
                    'source' => self::SOURCE_ID,
                    'gid'    => $bookId,
                    'cids'   => $movedIds,
                ]);
            }
        } else {
            $error = $contacts->get_error();
            $args['message'] = (string) ($error['message'] ?? '');
        }

        return $args;
    }

    /**
     * Rubriche dell'utente, in forma serializzabile.
     *
     * @return array<int,array{id:string,href:string,label:string,writable:bool,kind:string}>
     */
    private function books(): array
    {
        try {
            $out = [];

            foreach ($this->core->client()->addressBooks() as $book) {
                $out[] = [
                    'id'       => $book->id(),
                    'href'     => $book->href(),
                    'label'    => $book->label(),
                    'writable' => $book->isWritable(),
                    'kind'     => self::bookKind($book->href()),
                ];
            }

            return $out;
        } catch (NcException $e) {
            $this->core->client()->log('elenco rubriche non disponibile: ' . $e->getMessage(), 'error');

            return [];
        }
    }

    /**
     * Distingue le due rubriche che Nextcloud genera e gestisce da sé,
     * sempre in sola lettura, dalle rubriche vere (proprie o condivise).
     *
     * L'etichetta non basta a riconoscerle: è tradotta, quindi "Account"
     * diventa "Accounts" con un'altra lingua. Il nome tecnico nell'href
     * (`z-server-generated--…`, `z-app-generated--…`) è invece lo stesso in
     * ogni lingua e in ogni istanza: lo fissa Nextcloud, non l'utente — un
     * conflitto richiederebbe all'utente di aver chiamato una SUA rubrica
     * esattamente così, cosa che l'interfaccia di Nextcloud non permette di
     * fare per sbaglio. Confermato sui dati reali di una rubrica di prova:
     * vedi CHANGELOG.
     */
    private static function bookKind(string $href): string
    {
        $basename = Path::basenameFromHref($href);

        if (strpos($basename, 'z-server-generated--system') === 0) {
            return 'accounts';
        }

        if (strpos($basename, 'z-app-generated--contactsinteraction--recent') === 0) {
            return 'recent';
        }

        return '';
    }

    private function store(): ContactStore
    {
        if ($this->store === null) {
            $config = (array) $this->rc->config->get('its_nextcloud_contacts', []);

            $this->store = new ContactStore(
                $this->core->client(),
                $this->rc,
                (int) ($config['cache_ttl'] ?? 300),
                (int) ($config['max_contacts'] ?? 5000),
                // Nell'area Contatti si verifica sempre il ctag; la finestra di
                // fiducia resta per il completamento dei destinatari, che scatta
                // a ogni tasto e vive nel task mail.
                $this->rc->task === 'addressbook'
            );
        }

        return $this->store;
    }

    /**
     * Rubrica che riceve i contatti creati senza una rubrica selezionata.
     *
     * Si configura per NOME e non per id: l'id è un'impronta dell'href, quindi
     * illeggibile e diverso da utente a utente. Vuoto significa "la prima
     * scrivibile", che sulle installazioni normali è la rubrica personale.
     */
    private function defaultBookName(): string
    {
        $config = (array) $this->rc->config->get('its_nextcloud_contacts', []);

        return trim((string) ($config['default_book'] ?? ''));
    }

    /**
     * Colloca nel modulo il campo con cui si sceglie la rubrica Nextcloud.
     *
     * Il menu "Rubrica" del modulo contatto è `sourceselector`: elenca le
     * SORGENTI, e le rubriche Nextcloud sono gruppi di una sorgente sola — da lì
     * non sono raggiungibili, e Roundcube non offre un hook per estendere quel
     * menu. Senza questo campo un contatto nuovo finisce sempre nella rubrica
     * predefinita.
     *
     * Roundcube disegna però qualunque colonna dichiarata dalla rubrica e presente
     * nella definizione del modulo, e la restituisce nel record al salvataggio.
     *
     * Il campo va in una sezione PROPRIA e non nella testata: `contact_form()`
     * rende la testata chiamando `get_edit_field()` **senza passare il tipo**, che
     * di default è `text`. Nella testata un menu verrebbe disegnato come casella
     * di testo — è quello che accadeva, e il campo risultava inutilizzabile pur
     * essendo presente nell'HTML. Nelle sezioni normali il tipo viene passato.
     *
     * In creazione è un menu, preselezionato sulla rubrica aperta nella colonna di
     * sinistra. In visualizzazione mostra la rubrica in cui il contatto sta: la
     * traduzione da identificativo a nome la fa Roundcube stesso, dalle `options`
     * della colonna. In modifica non compare, perché cambiarla sarebbe uno
     * spostamento fra collection — un href nuovo per tutti i dispositivi
     * sincronizzati.
     */
    public function contactForm(array $args): array
    {
        $col  = NextcloudAddressBook::COL_BOOK;
        $book = $this->instances[self::SOURCE_ID] ?? null;

        // La colonna esiste solo con almeno due rubriche scrivibili: senza, non
        // c'è nulla da scegliere.
        if (!$book instanceof NextcloudAddressBook || !isset($book->coltypes[$col])) {
            return $args;
        }

        $action = (string) $this->rc->action;

        if ($action !== 'add' && $action !== 'show') {
            return $args;
        }

        // Il modulo arriva in due chiamate: la testata (nome e società) e il
        // resto. Questa è la testata: si lascia stare, vedi la nota sopra.
        if (isset($args['form']['head'])) {
            return $args;
        }

        if ($action === 'add') {
            // Preselezione sulla rubrica aperta: è quella che l'utente ha in
            // mente. L'id si valida contro i gruppi, non si copia dalla richiesta.
            $gid = rcube_utils::get_input_string('_gid', rcube_utils::INPUT_GPC);

            if ($gid !== null && $gid !== '' && $book->get_group($gid) !== null) {
                $args['record'][$col] = $gid;
            }
        }

        // Sezione propria e in cima: "dove lo salvo" viene prima dei dati del
        // contatto. L'unione con `+` tiene la nostra chiave davanti alle altre.
        $args['form'] = [
            self::FORM_SECTION => [
                'name'    => (string) $book->coltypes[$col]['label'],
                'content' => [$col => ['visible' => true, 'limit' => 1, 'skip-empty' => true]],
            ],
        ] + $args['form'];

        return $args;
    }

    // -------------------------------------------------------------------------
    // Aggiungi ai contatti dal messaggio
    // -------------------------------------------------------------------------

    /**
     * Crea il contatto nella rubrica scelta nella finestra di scelta.
     *
     * Ricalca il percorso dell'azione nativa — decodifica dell'indirizzo,
     * validazione, controllo del duplicato — cambiando la sola cosa che serve: la
     * destinazione.
     */
    public function actionAddContact(): void
    {
        if (!$this->rc->check_request()) {
            $this->rc->output->command('display_message', $this->rc->gettext('errorsavingcontact'), 'error');
            $this->rc->output->send();

            return;
        }

        $address = rcube_utils::get_input_string('_address', rcube_utils::INPUT_POST, true);
        $wanted  = rcube_utils::get_input_string('_book', rcube_utils::INPUT_POST);

        $book = $this->writableBook((string) $wanted);

        $this->core->client()->log(sprintf(
            'aggiungi ai contatti: rubrica richiesta "%s" -> %s',
            (string) $wanted,
            $book === null ? 'NON RISOLTA fra quelle scrivibili' : '"' . $book['label'] . '"'
        ), 'info');

        if ($book === null) {
            // Rubrica sparita o non più scrivibile fra l'apertura della pagina e
            // il clic: succede con le condivise, e non è un errore dell'utente.
            $this->fail($this->gettext('book_gone'));

            return;
        }

        // La decodifica è quella di Roundcube: l'indirizzo arriva nella forma
        // `"Nome" <indirizzo>` costruita dalla skin.
        $parsed = rcube_mime::decode_address_list((string) $address, 1, false);
        $email  = (string) ($parsed[1]['mailto'] ?? '');

        if ($email === '' || !rcube_utils::check_email(rcube_utils::idn_to_ascii($email), false)) {
            $this->fail($this->rc->gettext('errorsavingcontact'));

            return;
        }

        $instance = $this->bookInstance();

        if ($instance === null) {
            $this->fail($this->gettext('book_gone'));

            return;
        }

        // Con la rubrica selezionata si carica solo quella: il controllo del
        // duplicato non deve leggere tutte le rubriche dell'utente.
        $instance->set_group($book['id']);

        $record = [
            'name'  => (string) ($parsed[1]['name'] ?? ''),
            'email' => [$email],
        ];

        // true = non creare un duplicato per indirizzo: questo pulsante si preme
        // due volte con facilità.
        $created = $instance->insert($record, true);

        // Dove è finito il contatto, nel log: senza questa riga "è finito nella
        // rubrica sbagliata" non si diagnostica se non ripercorrendo tutto a mano.
        $this->core->client()->log(sprintf(
            'aggiungi ai contatti: in "%s" esito %s',
            $book['label'],
            $created === false ? 'non creato (già presente)' : 'creato ' . $created
        ), 'info');

        if ($created === false) {
            $error = (string) ($instance->get_error()['message'] ?? '');

            // Nessun errore impostato significa che il contatto c'era già: è il
            // risultato voluto, e dirlo come errore sarebbe fuorviante.
            //
            // Il messaggio nomina la rubrica. Quello di Roundcube dice solo
            // "esiste già un contatto con questo indirizzo", e con più rubriche
            // davanti si legge come "non ha funzionato" invece di "c'è già lì".
            if ($error === '') {
                $this->rc->output->command('display_message', $this->text([
                    'name' => 'already_in_book',
                    'vars' => ['book' => $book['label']],
                ]), 'warning');

                $this->rc->output->send();

                return;
            }

            $this->fail($error);

            return;
        }

        $this->rc->output->command('display_message', $this->text([
            'name' => 'added_to_book',
            'vars' => ['book' => $book['label']],
        ]), 'confirmation');

        $this->rc->output->send();
    }

    /**
     * Etichetta con i valori interpolati RESI INNOCUI, per i messaggi a schermo.
     *
     * `display_message`, lato browser, inserisce il testo con `.html()`, e il
     * nome di una rubrica lo decide Nextcloud — chi l'ha creata o chi l'ha
     * condivisa con questo utente, non noi. Gemella di its_nextcloud_files.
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
        // Anche i rifiuti nel log: la prima versione registrava solo gli
        // inserimenti riusciti, e una segnalazione di "non funziona" non lasciava
        // alcuna traccia da leggere — che è il motivo per cui questa diagnosi è
        // costata due giri.
        if ($this->core !== null) {
            $this->core->client()->log('aggiungi ai contatti rifiutato: ' . $message, 'info');
        }

        $this->rc->output->command('display_message', rcube::Q($message), 'error');
        $this->rc->output->send();
    }

    /**
     * Rubrica scrivibile con questo id, null se non c'è.
     *
     * L'id arriva dal client: si risolve contro l'elenco dell'utente e si verifica
     * la scrivibilità, mai usato per comporre un href.
     *
     * @return array{id:string,href:string,label:string,writable:bool}|null
     */
    private function writableBook(string $id): ?array
    {
        if ($id === '') {
            return null;
        }

        foreach ($this->books() as $book) {
            if ($book['id'] === $id && !empty($book['writable'])) {
                return $book;
            }
        }

        return null;
    }

    /** Istanza della rubrica, la stessa che riceve Roundcube. */
    private function bookInstance(): ?NextcloudAddressBook
    {
        $books = $this->books();

        if ($books === []) {
            return null;
        }

        if (!isset($this->instances[self::SOURCE_ID])) {
            $this->instances[self::SOURCE_ID] = new NextcloudAddressBook(
                $this->store(),
                $books,
                $this->gettext('sourcename'),
                $this->defaultBookName()
            );
        }

        return $this->instances[self::SOURCE_ID];
    }
}
