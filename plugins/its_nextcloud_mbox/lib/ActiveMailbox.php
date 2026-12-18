<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * La casella attiva della sessione.
 *
 * Roundcube si collega alla posta con cinque valori della SESSIONE (`storage_host`,
 * `storage_port`, `storage_ssl`, `username`, `password`: `rcmail::storage_connect()`). Cambiare
 * casella vuol dire sostituire quei cinque valori, tenendo una copia della principale per
 * tornarci, e azzerare lo stato legato alla casella (la cartella corrente di una non esiste
 * nell'altra). Provato con server veri.
 *
 * Due regole dalle prove:
 *
 *   - gli stati si ELIMINANO con `session->remove()`, mai con `unset($_SESSION[...])`: Roundcube
 *     fonde la sessione con quella salvata per non perdere le modifiche di richieste in parallelo,
 *     e un `unset` diretto riappare al salvataggio. Le assegnazioni invece persistono;
 *   - `get_user_name()` e `user_id` NON cambiano: restano quelli della principale, quindi l'identità
 *     Nextcloud, le preferenze e la rubrica sono sempre le stesse.
 *
 * La classe lavora su un array (in esercizio `$_SESSION`) e riceve come funzioni la cifratura e
 * l'eliminazione di una chiave: così si prova senza Roundcube.
 */
final class ActiveMailbox
{
    public const KEY_ACTIVE = 'its_mbox_active';
    public const KEY_MAIN   = 'its_mbox_main';

    /** I cinque valori con cui Roundcube si collega alla casella. */
    public const CONNECTION = ['storage_host', 'storage_port', 'storage_ssl', 'username', 'password'];

    /**
     * Stato di sessione legato alla casella, da ELIMINARE al cambio.
     *
     * `mbox` (cartella corrente) e `page` non ci sono: si ASSEGNANO da capo (INBOX, pagina 1), e le
     * assegnazioni persistono.
     */
    public const STATE = [
        'search', 'search_request', 'search_filter', 'search_scope', 'search_mods',
        'unseen_count', 'folders', 'imap_namespace', 'imap_delimiter', 'list_attrib', 'last_message_time',
        // Le cartelle speciali (Inviata, Bozze...) dichiarate dal server della casella in uso: sono di
        // QUEL server, e al cambio vanno rilette.
        'its_mbox_special',
    ];

    /** @var array<string,mixed> */
    private array $session;

    /** @var callable(string):string */
    private $encrypt;

    /** @var callable(string):void */
    private $remove;

    /**
     * @param array<string,mixed>   $session  la sessione, per riferimento
     * @param callable(string):string $encrypt cifra la password come fa Roundcube
     * @param callable(string):void   $remove  elimina una chiave dalla sessione (`session->remove`)
     */
    public function __construct(array &$session, callable $encrypt, callable $remove)
    {
        $this->session = &$session;
        $this->encrypt = $encrypt;
        $this->remove  = $remove;
    }

    /** Identificativo della casella attiva, o null se è la principale. */
    public function activeId(): ?string
    {
        $id = $this->session[self::KEY_ACTIVE] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Quante composizioni sono aperte (una per messaggio in scrittura, in qualunque scheda). */
    public function composeCount(): int
    {
        $count = 0;

        foreach (array_keys($this->session) as $key) {
            if (strncmp((string) $key, 'compose_data_', 13) === 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Passa a una casella aggiunta.
     *
     * La copia della principale si scrive UNA volta: passando da una casella aggiunta a un'altra
     * non si sovrascrive con le credenziali della prima. La password della principale nella copia è
     * già cifrata (è quella di sessione); quella nuova si cifra qui.
     */
    public function activate(string $id, string $host, int $port, string $scheme, string $user, string $password): void
    {
        if (empty($this->session[self::KEY_MAIN])) {
            $copy = [];

            foreach (self::CONNECTION as $key) {
                $copy[$key] = $this->session[$key] ?? null;
            }

            $this->session[self::KEY_MAIN] = $copy;
        }

        $this->session['storage_host'] = $host;
        $this->session['storage_port'] = $port;
        $this->session['storage_ssl']  = $scheme;
        $this->session['username']     = $user;
        $this->session['password']     = ($this->encrypt)($password);
        $this->session[self::KEY_ACTIVE] = $id;

        $this->reset();
    }

    /** Torna alla casella principale. Senza una copia (già principale) azzera solo lo stato. */
    public function restoreMain(): void
    {
        $copy = $this->session[self::KEY_MAIN] ?? null;

        if (is_array($copy)) {
            foreach (self::CONNECTION as $key) {
                $this->session[$key] = $copy[$key] ?? null;
            }
        }

        ($this->remove)(self::KEY_MAIN);
        ($this->remove)(self::KEY_ACTIVE);

        $this->reset();
    }

    /**
     * Azzera lo stato legato alla casella: le variabili si ELIMINANO con `remove`, mai con unset.
     * Le composizioni aperte si eliminano: il loro stato appartiene alla casella da cui nascono.
     */
    private function reset(): void
    {
        foreach (self::STATE as $key) {
            ($this->remove)($key);
        }

        foreach (array_keys($this->session) as $key) {
            if (strncmp((string) $key, 'compose_data_', 13) === 0) {
                ($this->remove)((string) $key);
            }
        }

        $this->session['mbox'] = 'INBOX';
        $this->session['page'] = 1;
    }
}
