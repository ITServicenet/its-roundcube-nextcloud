<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_contacts — le rubriche Nextcloud come UNA sorgente Roundcube.
 *
 * Implementa `rcube_addressbook` sulla copia locale mantenuta da ContactStore.
 * Roundcube la usa per il completamento dei destinatari, per l'elenco contatti
 * e per la ricerca, e da qui i contatti si possono anche creare e modificare.
 *
 * ## Una sorgente, un gruppo per rubrica
 *
 * Roundcube elenca le sorgenti in modo PIATTO: non esiste un modo per annidarle
 * sotto un'intestazione comune. Le rubriche Nextcloud comparivano quindi mescolate
 * a quelle locali, senza che si capisse quali venissero da dove.
 *
 * Ogni sorgente può però esporre i propri **gruppi**, che la UI mostra annidati e
 * richiudibili. Si presenta quindi una sorgente sola — "Contatti Nextcloud" — e
 * ogni rubrica dell'utente diventa un gruppo al suo interno. È l'unica forma di
 * raggruppamento che Roundcube sappia già disegnare, e ha un effetto collaterale
 * utile: senza gruppo selezionato la ricerca attraversa TUTTE le rubriche, che è
 * il comportamento desiderabile per il completamento dei destinatari.
 *
 * I gruppi non sono quindi i gruppi di contatti di Nextcloud (le CATEGORIES):
 * sono le rubriche. La distinzione è dichiarata perché il nome coincide.
 *
 * ## Scrittura, e cosa decide se è permessa
 *
 * I contatti si creano, si modificano e si eliminano anche da qui: la stessa
 * rubrica è scrivibile dai due lati. Non è però una proprietà della sorgente ma
 * di ogni singola rubrica, e la decide **Nextcloud**: `$readonly` si ricava dalle
 * ACL della collection e viene ricalcolato a ogni `set_group()`. Una rubrica
 * condivisa in sola lettura deve comparire come tale, non lasciar premere Salva
 * per poi fallire.
 *
 * Non è una sincronizzazione bidirezionale nel senso di un motore di sync: non
 * c'è coda, non c'è risoluzione di conflitti a campo. Ogni scrittura va subito su
 * Nextcloud, condizionata dall'etag, e la copia locale viene buttata. Il conflitto
 * possibile è dichiarato in ContactStore::update().
 *
 * ## Filtro e paginazione lavorano sulla copia
 *
 * Ricerca, ordinamento e pagine si applicano all'array in cache, non a Nextcloud:
 * è il motivo per cui la copia locale esiste. Una `search()` che interrogasse il
 * server renderebbe il completamento dei destinatari inutilizzabile, perché
 * scatta a ogni tasto premuto.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Contacts;

use ITS\Nextcloud\NcConflictException;
use ITS\Nextcloud\NcException;

class NextcloudAddressBook extends \rcube_addressbook
{
    /**
     * Colonna con cui si sceglie la rubrica di destinazione.
     *
     * Il prefisso `nc_` la tiene distinta dalle colonne di Roundcube: finisce nel
     * record come qualunque altro campo, e va riconosciuta al salvataggio.
     */
    public const COL_BOOK = 'nc_book';

    public $primary_key = 'ID';
    public $readonly = true;

    /** I gruppi sono le rubriche Nextcloud: vedi la nota in testa alla classe. */
    public $groups = true;

    public $undelete = false;
    public $ready = false;

    /**
     * Colonne offerte a Roundcube.
     *
     * `limit` non è decorativo: Roundcube lo legge per decidere se il campo
     * ammette più valori, e lo legge SENZA verificare che ci sia — ma solo quando
     * `subtypes` è vuoto. Azzerando i sottotipi delle email (non le distinguiamo
     * fra casa e lavoro) quel ramo diventa raggiungibile, e senza `limit` produce
     * un warning a ogni apertura della scheda. `0` significa "più valori".
     */
    public $coltypes = [
        'name'         => ['limit' => 1],
        'firstname'    => ['limit' => 1],
        'surname'      => ['limit' => 1],
        'organization' => ['limit' => 1],
        'email'        => ['subtypes' => null, 'limit' => 0],
        'phone'        => ['subtypes' => ['home', 'work', 'cell', 'fax', 'other'], 'limit' => 0],
    ];

    /** @var array<int,array{id:string,href:string,label:string}> le rubriche dell'utente */
    private array $books;

    private string $sourceName;
    private ContactStore $store;

    /** Rubrica attiva impostata da set_group(), vuoto = tutte. */
    private string $activeBook = '';

    /** Rubrica che riceve i contatti creati senza selezione: nome oppure id. */
    private string $defaultBook = '';

    /** @var array|null filtro impostato da set_search_set() */
    private $filter = null;

    /** @var \rcube_result_set|null */
    private $result = null;

    /** Copia locale per rubrica, caricata alla prima necessità. */
    private array $loaded = [];

    private bool $truncated = false;

    private bool $hideGroupMatches = false;

    /**
     * Spostamenti riusciti nell'ultima `add_to_group()`, per rubrica di
     * PROVENIENZA: chiave = id della rubrica, valore = id (quelli VECCHI, con
     * cui il browser conosce ancora la riga) dei contatti spostati da lì. La
     * legge e la svuota `takeMoved()`: serve al plugin per dire al browser
     * quali righe, in quale vista, togliere — non basta "rubrica tale":
     * `rcube_list_widget::remove_row()` vuole l'id esatto, e con un drag la
     * selezione al momento in cui arriva questa risposta non è garantita
     * uguale a quella che ha avviato il trascinamento (vedi quel metodo).
     *
     * @var array<string,array<int,string>>
     */
    private array $lastMoved = [];

    /**
     * @param array<int,array{id:string,href:string,label:string,writable:bool,kind:string}> $books
     * @param string $defaultBook nome o id della rubrica che riceve i contatti
     *                            creati senza una rubrica selezionata
     */
    public function __construct(ContactStore $store, array $books, string $sourceName, string $defaultBook = '')
    {
        $this->store       = $store;
        $this->books       = array_values($books);
        $this->sourceName  = $sourceName;
        $this->defaultBook = trim($defaultBook);

        // `ready` dice a Roundcube che la sorgente è utilizzabile. Lo è: i dati
        // si caricano alla prima richiesta, e un errore di rete produce una
        // rubrica vuota con l'errore impostato, non una pagina rotta.
        $this->ready = true;

        // La scrivibilità dipende dalle ACL delle rubriche, quindi si calcola:
        // le rubriche condivise in sola lettura non devono comparire come
        // destinazione di salvataggio.
        $this->readonly = $this->computeReadonly();

        $this->declareBookColumn();
    }

    /**
     * Dichiara la colonna con cui scegliere la rubrica di destinazione.
     *
     * Serve perché il menu "Rubrica" del modulo contatto elenca le SORGENTI, e le
     * rubriche Nextcloud sono gruppi di una sorgente sola: da lì non sono
     * raggiungibili. Dichiarandola come colonna, Roundcube la disegna nel modulo e
     * la restituisce nel record al salvataggio, senza bisogno di una pagina nostra.
     *
     * Compare solo con almeno due rubriche scrivibili: con una sola la scelta non
     * esiste, e un menu a una voce è rumore.
     */
    private function declareBookColumn(): void
    {
        $options = [];

        foreach ($this->books as $book) {
            if (!empty($book['writable'])) {
                $options[$book['id']] = $book['label'];
            }
        }

        if (count($options) < 2) {
            return;
        }

        $this->coltypes[self::COL_BOOK] = [
            'label'   => $this->plugin_text('nc_book'),
            'type'    => 'select',
            'options' => $options,
            'limit'   => 1,
            'visible' => true,
        ];
    }

    public function get_name()
    {
        return $this->sourceName;
    }

    /**
     * Esclude le rubriche dai risultati di una ricerca per gruppi.
     *
     * Lo attiva il plugin solo durante il completamento dei destinatari.
     */
    public function hideGroupMatches(bool $hide): void
    {
        $this->hideGroupMatches = $hide;
    }

    /**
     * Le rubriche Nextcloud, presentate come gruppi.
     *
     * @param ?string $search filtro sul nome del gruppo
     * @param int     $mode   0 = contiene, 1 = uguale, 2 = inizia per
     */
    public function list_groups($search = null, $mode = 0)
    {
        // Nel completamento dei destinatari Roundcube cerca anche fra i gruppi e,
        // se un nome combacia, propone il gruppo intero. Per noi un gruppo è una
        // rubrica, non una lista di distribuzione: non si propone.
        if ($search !== null && $this->hideGroupMatches) {
            return [];
        }

        $out    = [];
        $needle = $search === null ? '' : mb_strtolower(trim($search));

        foreach ($this->books as $book) {
            if ($needle !== '' && !$this->matchesOne([$book['label']], $needle, (int) $mode & 3)) {
                continue;
            }

            $out[] = ['ID' => $book['id'], 'name' => $book['label']];
        }

        return $out;
    }

    /**
     * Limita le operazioni a una sola rubrica.
     *
     * `0`, `"0"` o null azzerano il filtro: è il contratto di rcube_addressbook,
     * e trattarli come un id valido lascerebbe la rubrica bloccata su un gruppo
     * inesistente, con elenchi sempre vuoti.
     */
    public function set_group($group_id)
    {
        $gid = (string) $group_id;

        $this->activeBook  = ($gid === '' || $gid === '0') ? '' : $gid;
        $this->group_id    = $this->activeBook !== '' ? $this->activeBook : null;
        $this->filter      = null;
        $this->cache_total = null;

        // La rubrica selezionata decide se si può scrivere: una condivisa in
        // sola lettura deve comparire come tale, non solo fallire al salvataggio.
        $this->readonly = $this->computeReadonly();
    }

    public function get_group($group_id)
    {
        foreach ($this->books as $book) {
            if ($book['id'] === (string) $group_id) {
                return ['ID' => $book['id'], 'name' => $book['label']];
            }
        }

        return null;
    }

    /**
     * Rubriche a cui appartiene un contatto.
     *
     * Una sola, sempre: un contatto vive in una collection CardDAV. La firma
     * resta quella di Roundcube, che si aspetta una mappa id => nome.
     */
    public function get_record_groups($id)
    {
        foreach ($this->records() as $record) {
            if ($record['id'] !== $id) {
                continue;
            }

            $group = $this->get_group($record['book']);

            return $group === null ? [] : [$group['ID'] => $group['name']];
        }

        return [];
    }

    // `: void` perché Roundcube 1.7 dichiara il tipo di ritorno nella classe base
    // (`set_search_set($filter): void`) e una firma diversa è un errore fatale al
    // caricamento. Nella 1.6 la base non lo dichiara: un tipo in più nella figlia è
    // ammesso, quindi la stessa firma vale per entrambe.
    public function set_search_set($filter): void
    {
        $this->filter = $filter;
        $this->cache_total = null;
    }

    public function get_search_set()
    {
        return $this->filter;
    }

    public function reset(): void
    {
        $this->result = null;
        $this->filter = null;
        $this->cache_total = null;

        // Il gruppo NON si azzera: Roundcube chiama reset() fra le ricerche
        // mentre la rubrica selezionata nella colonna resta quella, e perderla
        // farebbe comparire i contatti di tutte le rubriche dentro una sola.
    }

    /**
     * Elenca i record della pagina corrente.
     *
     * @param mixed $cols    colonne richieste, ignorate: i record sono già
     *                       completi e filtrarli costerebbe più che passarli
     * @param int   $subset  se diverso da 0, limita il numero di record
     * @param bool  $nocount se true si può omettere il conteggio totale
     */
    public function list_records($cols = null, $subset = 0, $nocount = false)
    {
        $all   = $this->filtered();
        $total = count($all);

        $start = ($this->list_page - 1) * $this->page_size;
        $size  = $subset > 0 ? min($subset, $this->page_size) : $this->page_size;

        $page = array_slice($all, $start, $size);

        $this->result = new \rcube_result_set($nocount ? count($page) : $total, $start);

        foreach ($page as $record) {
            $this->result->add($this->toRoundcube($record));
        }

        return $this->result;
    }

    /**
     * Cerca nei contatti.
     *
     * @param mixed $fields   colonne su cui cercare, oppure '*'
     * @param mixed $value    termine o termini da cercare
     * @param int   $mode     0 = contiene, 1 = uguale, 2 = inizia per
     * @param bool  $select   se false si vuole solo il conteggio
     * @param bool  $nocount  se true si può omettere il conteggio totale
     * @param mixed $required colonne che devono essere valorizzate
     */
    public function search($fields, $value, $mode = 0, $select = true, $nocount = false, $required = [])
    {
        // Roundcube combina il modo con altri flag: il completamento dei
        // destinatari vi aggiunge SEARCH_GROUPS (4). Qui contano solo "uguale" (1)
        // e "inizia per" (2); senza la maschera, `2|4` non sarebbe riconosciuto e
        // la ricerca "inizia per" ricadrebbe silenziosamente su "contiene".
        $mode     = (int) $mode & (\rcube_addressbook::SEARCH_STRICT | \rcube_addressbook::SEARCH_PREFIX);
        $required = (array) $required;

        // Roundcube passa più termini quando la ricerca è avanzata: vanno
        // soddisfatti tutti, non uno qualsiasi.
        $needles = array_filter(array_map(
            static fn ($v) => mb_strtolower(trim((string) $v)),
            is_array($value) ? $value : [$value]
        ), static fn ($v) => $v !== '');

        $fieldList = $fields === '*' || $fields === null ? null : (array) $fields;

        $found = [];

        foreach ($this->records() as $record) {
            if (!$this->matches($record, $fieldList, $needles, $mode)) {
                continue;
            }

            if (!$this->hasRequired($record, $required)) {
                continue;
            }

            $found[] = $record;
        }

        // Il risultato diventa il set corrente: Roundcube chiama poi
        // list_records() per paginarlo.
        $this->filter = ['records' => $found];
        $this->cache_total = null;

        if (!$select) {
            $this->result = new \rcube_result_set(count($found), 0);

            return $this->result;
        }

        return $this->list_records(null, 0, $nocount);
    }

    public function count()
    {
        return new \rcube_result_set(count($this->filtered()), ($this->list_page - 1) * $this->page_size);
    }

    public function get_result()
    {
        return $this->result;
    }

    /**
     * Un singolo contatto.
     *
     * @param string $id    id del record
     * @param bool   $assoc true per l'array, false per un result set
     */
    public function get_record($id, $assoc = false)
    {
        foreach ($this->records() as $record) {
            if ($record['id'] !== $id) {
                continue;
            }

            $converted    = $this->toRoundcube($record);
            $this->result = new \rcube_result_set(1);
            $this->result->add($converted);

            return $assoc ? $converted : $this->result;
        }

        $this->result = new \rcube_result_set(0);

        return $assoc ? null : $this->result;
    }

    // -------------------------------------------------------------------------

    /**
     * Record delle rubriche in gioco, caricati una volta per richiesta.
     *
     * Con un gruppo attivo si carica SOLO quella rubrica: è il caso della
     * navigazione, e leggere anche le altre sarebbe lavoro buttato. Senza gruppo
     * si caricano tutte, perché è il caso della ricerca e del completamento dei
     * destinatari, che devono attraversare l'intero insieme.
     *
     * Un errore di rete su una rubrica non svuota le altre: si registra, si
     * segnala l'errore e si prosegue. Così una rubrica condivisa che ha perso i
     * permessi non rende inutilizzabili anche i contatti personali.
     */
    private function records(): array
    {
        $wanted = $this->activeBook !== ''
            ? array_values(array_filter($this->books, fn (array $b): bool => $b['id'] === $this->activeBook))
            : $this->books;

        $out = [];

        foreach ($wanted as $book) {
            if (!isset($this->loaded[$book['id']])) {
                try {
                    $data = $this->store->records($book['href'], $book['id']);

                    // La provenienza va marcata sul record: è ciò che permette a
                    // get_record_groups() di dire da quale rubrica viene un
                    // contatto, senza rileggere nulla.
                    $records = array_map(static function (array $r) use ($book): array {
                        $r['book'] = $book['id'];

                        return $r;
                    }, $data['records']);

                    $this->loaded[$book['id']] = $records;

                    if ($data['truncated']) {
                        $this->truncated = true;
                    }
                } catch (NcException $e) {
                    $this->loaded[$book['id']] = [];
                    $this->set_error(self::ERROR_SEARCH, $e->getMessage());
                }
            }

            foreach ($this->loaded[$book['id']] as $record) {
                $out[] = $record;
            }
        }

        // Con più rubriche l'ordinamento per nome va rifatto sull'unione: ogni
        // copia è ordinata al suo interno, ma concatenarle non basta.
        if (count($wanted) > 1) {
            usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        }

        return $out;
    }

    /** Record correnti: il set filtrato da search(), o tutti. */
    private function filtered(): array
    {
        if (is_array($this->filter) && isset($this->filter['records'])) {
            return $this->filter['records'];
        }

        return $this->records();
    }

    /**
     * Il record soddisfa i termini di ricerca?
     *
     * @param string[]|null $fieldList colonne su cui cercare, null = tutte
     * @param string[]      $needles   termini, tutti da soddisfare
     */
    private function matches(array $record, ?array $fieldList, array $needles, int $mode): bool
    {
        if ($needles === []) {
            return true;
        }

        $haystack = $this->haystack($record, $fieldList);

        foreach ($needles as $needle) {
            if (!$this->matchesOne($haystack, $needle, $mode)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Testo su cui cercare.
     *
     * Con `$fieldList` null si usa la chiave precalcolata da ContactCard, che è
     * il caso del completamento dei destinatari: ricomporre le stringhe a ogni
     * confronto costerebbe più della ricerca.
     *
     * @param string[]|null $fieldList
     * @return string[]
     */
    private function haystack(array $record, ?array $fieldList): array
    {
        if ($fieldList === null) {
            return [$record['search']];
        }

        $out = [];

        foreach ($fieldList as $field) {
            switch ($field) {
                case 'email':
                    foreach ($record['emails'] as $email) {
                        $out[] = $email;
                    }
                    break;

                case 'phone':
                    foreach ($record['phones'] as $phone) {
                        $out[] = $phone['number'];
                    }
                    break;

                case '*':
                    $out[] = $record['search'];
                    break;

                default:
                    if (isset($record[$field]) && is_string($record[$field])) {
                        $out[] = mb_strtolower($record[$field]);
                    }
            }
        }

        return $out;
    }

    /** @param string[] $haystack */
    private function matchesOne(array $haystack, string $needle, int $mode): bool
    {
        foreach ($haystack as $value) {
            $value = mb_strtolower($value);

            // I modi sono quelli di Roundcube: 1 = uguale, 2 = inizia per,
            // tutto il resto = contiene.
            if ($mode === 1 && $value === $needle) {
                return true;
            }

            if ($mode === 2 && strncmp($value, $needle, strlen($needle)) === 0) {
                return true;
            }

            if ($mode !== 1 && $mode !== 2 && strpos($value, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le colonne obbligatorie sono valorizzate?
     *
     * Roundcube lo usa nel completamento dei destinatari con `required =
     * ['email']`: un contatto senza indirizzo non va proposto come destinatario.
     *
     * @param string[] $required
     */
    private function hasRequired(array $record, array $required): bool
    {
        foreach ($required as $field) {
            switch ($field) {
                case 'email':
                    if ($record['emails'] === []) {
                        return false;
                    }
                    break;

                case 'phone':
                    if ($record['phones'] === []) {
                        return false;
                    }
                    break;

                default:
                    if (empty($record[$field])) {
                        return false;
                    }
            }
        }

        return true;
    }

    /**
     * Converte un record interno nella forma attesa da Roundcube.
     *
     * I telefoni usano la notazione `phone:<tipo>`, che è quella con cui
     * Roundcube distingue i sottotipi di un campo multiplo.
     */
    private function toRoundcube(array $record): array
    {
        $out = [
            'ID'           => $record['id'],
            // Quale rubrica: la mostra la scheda del contatto, e in creazione è il
            // valore preselezionato del menu.
            self::COL_BOOK => $record['book'] ?? '',
            'name'         => $record['name'],
            'firstname'    => $record['firstname'],
            'surname'      => $record['surname'],
            'organization' => $record['organization'],
        ];

        if ($record['emails'] !== []) {
            $out['email'] = $record['emails'];
        }

        foreach ($record['phones'] as $phone) {
            $key = 'phone:' . $phone['type'];

            if (!isset($out[$key])) {
                $out[$key] = [];
            }

            $out[$key][] = $phone['number'];
        }

        // Le chiavi senza valore vanno rimosse: Roundcube mostrerebbe righe
        // vuote nella scheda del contatto.
        return array_filter($out, static fn ($v) => $v !== '' && $v !== []);
    }

    // -------------------------------------------------------------------------
    // Scrittura
    // -------------------------------------------------------------------------

    /**
     * Crea un contatto su Nextcloud.
     *
     * La rubrica di destinazione è quella selezionata; senza selezione si usa
     * quella predefinita. Senza nessuna rubrica scrivibile si rifiuta con un
     * messaggio invece di fallire a metà: succede quando l'utente vede solo
     * rubriche condivise in lettura.
     *
     * @param array $record record nella forma di Roundcube
     * @param bool  $check  se true, non creare un duplicato di un indirizzo già
     *                      presente: è la richiesta di "aggiungi ai contatti" da
     *                      un messaggio, che l'utente può premere due volte
     *
     * @return string|false id del nuovo contatto, false se non creato
     */
    public function insert($record, $check = false)
    {
        $book = $this->chosenBook((array) $record) ?? $this->writeTarget();

        if ($book === null) {
            $this->set_error(self::ERROR_SAVING, $this->cannotWriteMessage());

            return false;
        }

        if ($check && $this->existingByEmail($book['id'], (array) $record) !== null) {
            // Non è un errore: il contatto c'è già, ed è il risultato voluto.
            return false;
        }

        try {
            $created = $this->store->create($book['href'], $book['id'], (array) $record);
        } catch (NcException $e) {
            $this->set_error(self::ERROR_SAVING, $e->getMessage());

            return false;
        }

        $this->forgetLoaded($book['id']);

        return $created['id'];
    }

    /**
     * Aggiorna un contatto esistente.
     *
     * @param string $id
     * @param array  $record
     *
     * @return string|bool nuovo id, true se invariato, false se non salvato
     */
    public function update($id, $record)
    {
        $existing = $this->recordById((string) $id);

        if ($existing === null) {
            $this->set_error(self::ERROR_SAVING, $this->plugin_text('contact_gone'));

            return false;
        }

        $book = $this->bookOf($existing['book']);

        if ($book === null || empty($book['writable'])) {
            $this->set_error(self::ERROR_SAVING, $this->readonlyBookMessage($book));

            return false;
        }

        $href = $this->hrefOf($existing, $book['id']);

        if ($href === '') {
            return false;
        }

        try {
            $saved = $this->store->update($book['id'], $href, (array) $record);
        } catch (NcException $e) {
            $this->set_error(self::ERROR_SAVING, $e->getMessage());

            return false;
        }

        $this->forgetLoaded($book['id']);

        // L'id deriva dall'href, che un aggiornamento non cambia: si restituisce
        // true, che per Roundcube significa "salvato, id invariato".
        return $saved['id'] === (string) $id ? true : $saved['id'];
    }

    /**
     * Elimina uno o più contatti.
     *
     * @param mixed $ids   array di id, oppure id separati da virgola
     * @param bool  $force ignorato: su CardDAV non esiste un cestino, quindi
     *                     l'eliminazione è sempre definitiva. Dirlo qui evita di
     *                     lasciar credere che `undelete` possa funzionare.
     *
     * @return int|false quanti eliminati, false su errore
     */
    public function delete($ids, $force = true)
    {
        $ids = is_array($ids) ? $ids : explode(',', (string) $ids);
        $done = 0;

        foreach ($ids as $id) {
            $record = $this->recordById(trim((string) $id));

            if ($record === null) {
                continue;
            }

            $book = $this->bookOf($record['book']);

            if ($book === null || empty($book['writable'])) {
                $this->set_error(self::ERROR_SAVING, $this->readonlyBookMessage($book));

                return false;
            }

            $href = $this->hrefOf($record, $book['id']);

            if ($href === '') {
                return false;
            }

            try {
                $this->store->delete($book['id'], $href, (string) ($record['etag'] ?? ''));
            } catch (NcException $e) {
                $this->set_error(self::ERROR_SAVING, $e->getMessage());

                return false;
            }

            $this->forgetLoaded($book['id']);
            $done++;
        }

        return $done;
    }

    /**
     * I gruppi sono le rubriche Nextcloud: si creano su Nextcloud.
     *
     * Implementati per DIRLO. Senza queste tre, Roundcube offre i comandi (la
     * sorgente non è più in sola lettura) e l'utente ottiene un "salvataggio non
     * riuscito" senza spiegazione. Creare una rubrica CardDAV da qui sarebbe
     * possibile con un MKCOL, ma è amministrazione della propria area Nextcloud e
     * il posto giusto per farla è Nextcloud.
     */
    public function create_group($name)
    {
        $this->set_error(self::ERROR_SAVING, $this->plugin_text('groups_in_nextcloud'));

        return false;
    }

    public function delete_group($gid)
    {
        $this->set_error(self::ERROR_SAVING, $this->plugin_text('groups_in_nextcloud'));

        return false;
    }

    public function rename_group($gid, $newname, &$newid = null)
    {
        $this->set_error(self::ERROR_SAVING, $this->plugin_text('groups_in_nextcloud'));

        return false;
    }

    /**
     * "Aggiungi al gruppo", dove il gruppo è una rubrica Nextcloud: sposta.
     *
     * Roundcube chiama questo metodo in DUE casi, e li tratta come lo stesso
     * comando — per lui un "gruppo" è un'etichetta che un contatto può avere
     * insieme ad altre, mai una collection fisica:
     *
     *  1. **Subito dopo `insert()`**, quando l'utente sta lavorando dentro un
     *     gruppo: il contatto è già stato creato in quella rubrica, la
     *     richiesta è già soddisfatta e va solo confermata. Rispondere "non
     *     riuscito" produrrebbe un avviso di errore proprio sul percorso
     *     normale — creare un contatto in una rubrica Nextcloud.
     *  2. **Trascinando un contatto su un'altra rubrica** (le rubriche sono i
     *     "gruppi" di questa sorgente, e per Roundcube restano la STESSA
     *     sorgente): qui serve davvero spostare l'oggetto fra due collection
     *     CardDAV, con `MOVE` (verificato dal vivo, vedi
     *     `CardDavClient::moveContact()`). L'UID non cambia; l'id che Roundcube
     *     usa sì, perché deriva dall'href e l'href include la rubrica — la
     *     riga nella vista corrente va tolta a mano, non aggiornata: lo fa il
     *     gancio `group_addmembers` del plugin con `takeMoved()`.
     *
     * Si ferma al primo id che non si riesce a spostare, senza riprovare gli
     * altri: stesso compromesso già accettato in `delete()` di questa classe.
     * Quanto già spostato prima dell'errore resta spostato — non è un'
     * operazione atomica, e non potrebbe esserlo restando un oggetto CardDAV
     * alla volta.
     *
     * **Il chiamante ha già impostato il gruppo attivo prima di questa
     * chiamata** — `group_addmembers.php` del core, tramite `contact_source()`,
     * fa `set_group($group_id)` con la rubrica di DESTINAZIONE PRIMA di
     * eseguire il gancio che arriva a questo metodo. Senza accorgersene, la
     * ricerca del contatto (che sta nella rubrica di PARTENZA) userebbe quel
     * filtro e non lo troverebbe MAI, tranne quando partenza e destinazione
     * coincidono: è il motivo per cui questo difetto si è manifestato solo
     * trascinando fra due rubriche diverse, mai sulla stessa — e per cui una
     * prima prova di questo metodo, che non riproduceva quella sequenza
     * esatta (`set_group` seguito da `add_to_group`), non se ne era accorta.
     * Il filtro si azzera per la ricerca e si ripristina sempre, anche sugli
     * errori.
     *
     * @return int|false quanti risultano nella rubrica di destinazione (già
     *                    lì + spostati con successo), false al primo errore
     */
    public function add_to_group($group_id, $ids)
    {
        $ids    = is_array($ids) ? $ids : explode(',', (string) $ids);
        $target = $this->bookOf((string) $group_id);
        $done   = 0;

        // Chi chiama (`group_addmembers.php` del core, tramite `contact_source()`) ha
        // GIÀ impostato il gruppo attivo con `set_group($group_id)` prima ancora di
        // arrivare qui: `$group_id` è la rubrica di DESTINAZIONE, su cui si è
        // rilasciato il contatto. Cercare il record con quel filtro significherebbe
        // cercarlo SOLO nella destinazione — e il contatto, che sta nella rubrica di
        // PARTENZA, lì non c'è mai: `recordById()` darebbe sempre "non trovato", tranne
        // nel caso banale in cui partenza e destinazione coincidono. Per la ricerca si
        // azzera il filtro (come quando nessun gruppo è selezionato: vedi `records()`),
        // e si ripristina sempre, anche sugli errori: l'oggetto è condiviso per
        // l'intera richiesta HTTP, e il resto del codice del core si aspetta di
        // ritrovare il gruppo che aveva impostato.
        $savedActiveBook  = $this->activeBook;
        $this->activeBook = '';

        try {
            foreach ($ids as $id) {
                $record = $this->recordById(trim((string) $id));

                if ($record === null) {
                    $this->set_error(self::ERROR_SAVING, $this->plugin_text('contact_gone'));

                    return false;
                }

                if ($record['book'] === (string) $group_id) {
                    $done++;
                    continue;
                }

                if ($target === null) {
                    $this->set_error(self::ERROR_SAVING, $this->plugin_text('book_gone'));

                    return false;
                }

                if (empty($target['writable'])) {
                    $this->set_error(self::ERROR_SAVING, $this->readonlyBookMessage($target));

                    return false;
                }

                $source = $this->bookOf($record['book']);

                if ($source === null || empty($source['writable'])) {
                    $this->set_error(self::ERROR_SAVING, $this->readonlyBookMessage($source));

                    return false;
                }

                $href = $this->hrefOf($record, $source['id']);

                if ($href === '') {
                    return false;
                }

                try {
                    $this->store->move($source['id'], $href, $target['href'], $target['id'], (string) ($record['etag'] ?? ''));
                } catch (NcConflictException $e) {
                    $this->set_error(self::ERROR_SAVING, $this->plugin_text('move_conflict'));

                    return false;
                } catch (NcException $e) {
                    $this->set_error(self::ERROR_SAVING, $e->getMessage());

                    return false;
                }

                $this->forgetLoaded($source['id']);
                $this->forgetLoaded($target['id']);
                $this->lastMoved[$source['id']][] = $record['id'];
                $done++;
            }

            return $done;
        } finally {
            $this->activeBook = $savedActiveBook;
        }
    }

    /**
     * Spostamenti riusciti nell'ultima `add_to_group()`, e dimentica
     * l'elenco: si legge una volta sola.
     *
     * @return array<string,array<int,string>> chiave = id della rubrica di
     *                                          provenienza, valore = id
     *                                          (vecchi) dei contatti spostati
     */
    public function takeMoved(): array
    {
        $out = $this->lastMoved;
        $this->lastMoved = [];

        return $out;
    }

    public function remove_from_group($group_id, $ids)
    {
        // Togliere un contatto dalla "sua" rubrica significa eliminarlo, e
        // l'utente ha chiesto un'altra cosa: lo dice, invece di eliminare.
        $this->set_error(self::ERROR_SAVING, $this->plugin_text('remove_is_delete'));

        return false;
    }

    // -------------------------------------------------------------------------

    /**
     * Rubrica in cui creare un contatto nuovo.
     *
     * Ordine: la rubrica selezionata, poi quella indicata come predefinita, poi la
     * prima scrivibile. L'ultima regola evita che "salva contatto" non funzioni
     * solo perché nessuno ha configurato una predefinita.
     *
     * @return array{id:string,href:string,label:string,writable:bool,kind:string}|null
     */
    private function writeTarget(): ?array
    {
        if ($this->activeBook !== '') {
            $book = $this->bookOf($this->activeBook);

            // Rubrica selezionata ma non scrivibile: si rifiuta invece di
            // scrivere altrove. Un contatto che compare in una rubrica diversa da
            // quella aperta è peggio di un errore.
            return $book !== null && !empty($book['writable']) ? $book : null;
        }

        if ($this->defaultBook !== '') {
            foreach ($this->books as $book) {
                if (!empty($book['writable'])
                    && (strcasecmp($book['label'], $this->defaultBook) === 0
                        || $book['id'] === $this->defaultBook)) {
                    return $book;
                }
            }
        }

        foreach ($this->books as $book) {
            if (!empty($book['writable'])) {
                return $book;
            }
        }

        return null;
    }

    /**
     * Rubrica scelta nel modulo, se valida e scrivibile.
     *
     * L'id arriva dal client, quindi si risolve contro l'elenco dell'utente: mai
     * usato per comporre un href. Una scelta non valida non fa fallire il
     * salvataggio, si ricade sulla destinazione predefinita — il contatto che
     * l'utente sta scrivendo vale più di un menu compilato male.
     *
     * @return array{id:string,href:string,label:string,writable:bool,kind:string}|null
     */
    private function chosenBook(array $record): ?array
    {
        $wanted = trim((string) ($record[self::COL_BOOK] ?? ''));

        if ($wanted === '') {
            return null;
        }

        $book = $this->bookOf($wanted);

        return $book !== null && !empty($book['writable']) ? $book : null;
    }

    /** Almeno una rubrica scrivibile fra quelle in gioco? */
    private function computeReadonly(): bool
    {
        if ($this->activeBook !== '') {
            $book = $this->bookOf($this->activeBook);

            return $book === null || empty($book['writable']);
        }

        return $this->writeTarget() === null;
    }

    /** @return array{id:string,href:string,label:string,writable:bool,kind:string}|null */
    private function bookOf(string $id): ?array
    {
        foreach ($this->books as $book) {
            if ($book['id'] === $id) {
                return $book;
            }
        }

        return null;
    }

    /** Record con questo id fra quelli caricati, null se non c'è. */
    private function recordById(string $id): ?array
    {
        foreach ($this->records() as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Contatto già presente nella rubrica con uno degli indirizzi indicati.
     *
     * Il confronto è sugli indirizzi e non sul nome: due persone possono
     * chiamarsi allo stesso modo, un indirizzo è di una sola.
     */
    private function existingByEmail(string $bookId, array $record): ?array
    {
        $wanted = [];

        foreach ($record as $key => $value) {
            if ($key !== 'email' && strpos((string) $key, 'email:') !== 0) {
                continue;
            }

            foreach ((array) $value as $email) {
                $email = strtolower(trim((string) $email));

                if ($email !== '') {
                    $wanted[] = $email;
                }
            }
        }

        if ($wanted === []) {
            return null;
        }

        foreach ($this->records() as $existing) {
            if ($existing['book'] !== $bookId) {
                continue;
            }

            if (array_intersect($wanted, $existing['emails']) !== []) {
                return $existing;
            }
        }

        return null;
    }

    /**
     * Dimentica la copia in memoria di una rubrica dopo una scrittura.
     *
     * La copia in cache la invalida ContactStore; questa è quella della richiesta
     * corrente, e senza azzerarla l'elenco mostrato subito dopo il salvataggio
     * sarebbe ancora quello di prima.
     */
    private function forgetLoaded(string $bookId): void
    {
        unset($this->loaded[$bookId]);

        $this->filter      = null;
        $this->cache_total = null;
    }

    /**
     * Href dell'oggetto CardDAV di un record, stringa vuota se non c'è.
     *
     * Un record senza href viene da una copia in cache scritta da una versione
     * del plugin che non lo memorizzava: la cache sopravvive all'aggiornamento.
     * A non riproporla più pensa la versione del formato in ContactStore; qui si
     * evita che il caso finisca in un errore fatale, si butta la copia e si chiede
     * di riprovare — al secondo tentativo i record hanno l'href.
     */
    private function hrefOf(array $record, string $bookId): string
    {
        $href = (string) ($record['href'] ?? '');

        if ($href !== '') {
            return $href;
        }

        $this->store->invalidate($bookId);
        $this->forgetLoaded($bookId);
        $this->set_error(self::ERROR_SAVING, $this->plugin_text('cache_stale'));

        return '';
    }

    /**
     * Perché non si può scrivere.
     *
     * Due casi diversi, e confonderli manda l'utente sulla strada sbagliata: con
     * una rubrica condivisa aperta il problema è QUELLA rubrica, non l'assenza di
     * un posto dove scrivere — che sarebbe falso, perché la rubrica personale c'è.
     */
    private function cannotWriteMessage(): string
    {
        if ($this->activeBook !== '') {
            return $this->readonlyBookMessage($this->bookOf($this->activeBook));
        }

        return $this->plugin_text('no_writable_book');
    }

    /**
     * Quale messaggio spiega perché QUELLA rubrica non si può scrivere.
     *
     * Tre casi, non due: oltre alla rubrica condivisa da un collega (il motivo
     * generico, "sola lettura"), Nextcloud stesso genera due rubriche SEMPRE in
     * sola lettura — "Account" (l'elenco dei suoi utenti) e "Recently contacted"
     * — che nessuno può scrivere, non da qui e non da Nextcloud. Dirlo con lo
     * stesso messaggio generico ("chiedi il permesso a chi te l'ha condivisa")
     * manda l'utente a chiedere un permesso che non esiste. `kind` arriva da
     * `its_nextcloud_contacts::bookKind()`, che le riconosce dal nome tecnico
     * dell'href, stabile a differenza dell'etichetta tradotta.
     *
     * @param array{kind?:string}|null $book
     */
    private function readonlyMessageKey(?array $book): string
    {
        if ($book === null) {
            return 'contact_gone';
        }

        switch ($book['kind'] ?? '') {
            case 'accounts':
                return 'book_readonly_accounts';
            case 'recent':
                return 'book_readonly_recent';
            default:
                return 'book_readonly';
        }
    }

    /** @param array{label:string}|null $book */
    private function readonlyBookMessage(?array $book): string
    {
        $text = $this->plugin_text($this->readonlyMessageKey($book));

        return $book === null ? $text : str_replace('$book', $book['label'], $text);
    }

    /**
     * Testo localizzato del plugin.
     *
     * Passa da rcmail perché questa classe non è un rcube_plugin e non ha
     * gettext(): i messaggi restano comunque nei file di localizzazione, come
     * ogni altra stringa visibile.
     */
    private function plugin_text(string $name): string
    {
        $rc = \rcmail::get_instance();

        return $rc->gettext($name, 'its_nextcloud_contacts');
    }
}
