<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — risoluzione e conservazione della credenziale Nextcloud.
 *
 * L'integrazione Nextcloud↔Roundcube esistente autentica l'utente *alla casella
 * di posta*: non consegna al backend PHP di Roundcube un token con cui chiamare
 * WebDAV, OCS o CalDAV. Questa classe colma quel divario.
 *
 * La credenziale è una sola: la **app-password Nextcloud**, che l'utente genera
 * sulla propria istanza e incolla una volta in Impostazioni → Nextcloud. È
 * l'unica che funziona con la 2FA attiva, e non costringe a mandare a Nextcloud
 * la password della posta.
 *
 * Invarianti:
 *   - il segreto non raggiunge mai il client
 *   - a riposo è cifrato con des_key
 *   - un 401 segna subito la credenziale salvata come rifiutata e non se ne
 *     riprova l'uso (ma non la cancella: vedi invalidate())
 *   - nessun account di servizio, in nessun percorso di codice
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Credentials
{
    /** Preferenza utente: segreto cifrato. */
    private const PREF_SECRET = 'its_nextcloud_secret';

    /**
     * Preferenza utente: nome di accesso a Nextcloud, quando non segue
     * l'indirizzo. Serve SOLO per l'autenticazione: una app-password vale
     * soltanto con il nome con cui è stata creata.
     */
    private const PREF_USERNAME = 'its_nextcloud_username';

    /** Preferenza utente: true se PREF_USERNAME è stato scritto dall'utente. */
    private const PREF_USERNAME_TYPED = 'its_nextcloud_username_typed';

    /**
     * Preferenza utente: uid Nextcloud (`uid`) riconosciuto per un nome di
     * accesso (`login`). Serve SOLO per i percorsi DAV.
     */
    private const PREF_UID = 'its_nextcloud_uid';

    /**
     * Preferenza utente: la credenziale salvata è stata rifiutata (401).
     * Contiene `at` (timestamp) e `login` (lo username con cui è stata rifiutata).
     */
    private const PREF_REJECTED = 'its_nextcloud_rejected';

    private Config $config;

    /** \rcmail — iniettata per poterla sostituire nei test. */
    private $rcmail;

    private ?Identity $resolved = null;

    /** true se l'identità in uso è una credenziale incollata e non salvata. */
    private bool $transient = false;

    public function __construct(Config $config, $rcmail)
    {
        $this->config = $config;
        $this->rcmail = $rcmail;
    }

    /**
     * Restituisce l'identità con cui parlare a Nextcloud.
     *
     * @throws NcAuthException se non c'è una credenziale utilizzabile
     */
    public function resolve(): Identity
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $username = $this->ncUsername();

        if ($username === '') {
            throw new NcAuthException('Impossibile determinare lo username Nextcloud.');
        }

        $secret = $this->storedSecret();

        if ($secret === null || $secret === '') {
            throw new NcCredentialMissingException(
                'Serve una app-password Nextcloud: inseriscila in Impostazioni → ITS Nextcloud.'
            );
        }

        // Rifiutata da Nextcloud con questo stesso username: non si riprova. Si
        // evita di martellare il server (blocco per tentativi falliti) senza
        // buttare una credenziale che potrebbe essere buona.
        if ($this->isRejected()) {
            throw new NcCredentialRejectedException(
                'Nextcloud ha rifiutato la credenziale salvata per "' . $username . '": '
                . 'controlla lo username o rigenera la app-password in Impostazioni → ITS Nextcloud.'
            );
        }

        return $this->resolved = new Identity($username, $secret);
    }

    /**
     * Usa questa credenziale per le prossime chiamate, SENZA salvarla.
     *
     * Serve alla "Verifica connessione": l'utente incolla la app-password e
     * preme il pulsante che ha sotto, che è la cosa naturale da fare. Senza
     * questo, la verifica girava sulla credenziale *salvata* — cioè nessuna — e
     * riportava un rifiuto di Nextcloud senza che nulla fosse stato inviato.
     *
     * Non salva di proposito: un pulsante che si chiama "Verifica" non deve
     * scrivere nelle preferenze, e una credenziale sbagliata non deve restare.
     * A salvarla pensa il pulsante Salva del modulo.
     */
    public function useTransient(string $secret, string $username = ''): Identity
    {
        $secret = trim($secret);

        if ($secret === '') {
            throw new NcCredentialMissingException('App-password vuota.');
        }

        $username = trim($username);

        if ($username === '') {
            $username = $this->ncUsername();
        }

        if ($username === '') {
            throw new NcAuthException('Impossibile determinare lo username Nextcloud.');
        }

        // Da qui un 401 riguarda il valore incollato, non quello salvato: non
        // deve segnare come rifiutata la credenziale in archivio (vedi invalidate()).
        $this->transient = true;

        return $this->resolved = new Identity($username, $secret);
    }

    /** true se esiste una credenziale utilizzabile, senza sollevare. */
    public function isConfigured(): bool
    {
        try {
            $this->resolve();

            return true;
        } catch (NcAuthException $e) {
            return false;
        }
    }

    /**
     * Reagisce a un 401 ricevuto usando la credenziale salvata.
     *
     * La SEGNA come rifiutata, con lo username con cui è stata rifiutata; non la
     * cancella. Un 401 non prova che la app-password sia sbagliata: lo può essere
     * lo username (il nome ricavato dalla posta non è lo user Nextcloud), e
     * cancellare faceva perdere all'utente una credenziale valida, che poi
     * ricompariva come «Serve una app-password». Finché è segnata, resolve() non
     * fa partire altre richieste con quella coppia, così non si arriva al blocco
     * per tentativi falliti di Nextcloud.
     *
     * Si riprova da sé quando cambia lo username, quando si salva una
     * app-password nuova, e con «Verifica connessione» (retryAfterRejection()).
     *
     * Con una credenziale incollata e non salvata (useTransient) non fa nulla: il
     * 401 riguarda quel valore, e segnare quella in archivio sarebbe falso.
     */
    public function invalidate(): void
    {
        $this->resolved = null;

        if ($this->transient) {
            return;
        }

        $this->setPref(self::PREF_REJECTED, ['at' => time(), 'login' => $this->ncUsername()]);
    }

    /**
     * La credenziale salvata è stata rifiutata con lo username in uso?
     *
     * Con uno username diverso da quello della volta del rifiuto non lo è più:
     * è proprio il caso di una correzione dello username.
     */
    public function isRejected(): bool
    {
        $rejected = $this->getPref(self::PREF_REJECTED, null);

        if (!is_array($rejected) || !isset($rejected['login'])) {
            return false;
        }

        return strcasecmp((string) $rejected['login'], $this->ncUsername()) === 0;
    }

    /** Quando è stata rifiutata (timestamp), o null. */
    public function rejectedAt(): ?int
    {
        if (!$this->isRejected()) {
            return null;
        }

        $rejected = $this->getPref(self::PREF_REJECTED, null);

        return isset($rejected['at']) ? (int) $rejected['at'] : null;
    }

    /**
     * Permette un nuovo tentativo con la credenziale salvata.
     *
     * È l'azione esplicita dell'utente («Verifica connessione»): se Nextcloud la
     * rifiuta di nuovo, invalidate() la segna un'altra volta. Con una credenziale
     * incollata non si tocca quella in archivio.
     */
    public function retryAfterRejection(): void
    {
        if (!$this->transient) {
            $this->clearRejection();
        }
    }

    /** Salva l'app-password cifrata nelle preferenze utente. */
    public function store(string $appPassword): void
    {
        $appPassword = trim($appPassword);

        if ($appPassword === '') {
            throw new NcAuthException('App-password vuota.');
        }

        $this->setPref(self::PREF_SECRET, $this->rcmail->encrypt($appPassword));

        // Una credenziale nuova non eredita il rifiuto di quella vecchia, né
        // l'uid: potrebbe appartenere a un altro account.
        $this->clearRejection();
        $this->setPref(self::PREF_UID, null);

        $this->resolved  = null;
        $this->transient = false;
    }

    /** Rimuove la credenziale salvata. */
    public function forget(): void
    {
        $this->setPref(self::PREF_SECRET, null);
        $this->setPref(self::PREF_UID, null);
        $this->clearRejection();

        $this->resolved = null;
    }

    private function clearRejection(): void
    {
        if ($this->getPref(self::PREF_REJECTED, null) !== null) {
            $this->setPref(self::PREF_REJECTED, null);
        }

        $this->resolved = null;
    }

    /** true se l'utente ha salvato una app-password. */
    public function hasStoredSecret(): bool
    {
        return $this->storedSecret() !== null;
    }

    /** Imposta il nome di accesso a Nextcloud scelto dall'utente. */
    public function storeUsername(string $username): void
    {
        $username = trim($username);

        // Il modulo rimanda indietro anche il valore che non si è toccato: solo un
        // cambiamento è una scelta dell'utente.
        if ($username !== trim((string) $this->getPref(self::PREF_USERNAME, ''))) {
            $this->setPref(self::PREF_USERNAME, $username !== '' ? $username : null);
            $this->setPref(self::PREF_USERNAME_TYPED, $username !== '' ? true : null);
        }

        $this->resolved = null;
    }

    /**
     * Nome di accesso a Nextcloud da usare per l'autenticazione.
     *
     * NON è l'uid: con LDAP l'uid interno è spesso un UUID, e una app-password
     * usata con un nome diverso da quello con cui è nata viene rifiutata. Per i
     * percorsi DAV c'è uid().
     *
     * Un valore impostato dall'utente ha sempre la precedenza sulla derivazione
     * automatica: la derivazione è un default sensato, non una regola da far
     * rispettare. Se l'uid Nextcloud non segue la convenzione dell'indirizzo di
     * posta, l'utente deve poterlo correggere senza che l'amministratore cambi
     * la configurazione per tutti.
     *
     * Non è un problema di sicurezza: lo stesso valore è anche lo username
     * dell'autenticazione Basic, quindi indicare l'uid di un altro utente
     * produce un 401, non un accesso ai suoi file.
     */
    public function ncUsername(): string
    {
        $override = $this->override();

        if ($override !== '') {
            return $override;
        }

        return $this->derivedUsername();
    }

    /**
     * Username che la configurazione ricava automaticamente.
     *
     * Mostrato come segnaposto nel campo delle impostazioni, così l'utente vede
     * cosa verrà usato se lascia vuoto.
     */
    public function derivedUsername(): string
    {
        $rcUsername = (string) $this->rcmail->get_user_name();

        if ($this->config->usernameMapping() === Config::MAPPING_AS_IS) {
            return $rcUsername;
        }

        $at = strpos($rcUsername, '@');

        return $at === false ? $rcUsername : substr($rcUsername, 0, $at);
    }

    /**
     * L'uid Nextcloud riconosciuto per il nome di accesso in uso, o null se non
     * è ancora noto (lo si chiede a OCS `cloud/user`).
     *
     * Con una credenziale incollata e non salvata è sempre null.
     */
    public function uid(): ?string
    {
        $known = $this->getPref(self::PREF_UID, null);

        if ($this->transient || !is_array($known) || empty($known['uid']) || !isset($known['login'])) {
            return null;
        }

        return strcasecmp((string) $known['login'], $this->ncUsername()) === 0 ? (string) $known['uid'] : null;
    }

    /** Ricorda l'uid restituito da Nextcloud per la credenziale salvata. */
    public function storeUid(string $uid): void
    {
        $uid = trim($uid);

        if ($this->transient || $uid === '' || $uid === $this->uid()) {
            return;
        }

        $this->setPref(self::PREF_UID, ['uid' => $uid, 'login' => $this->ncUsername()]);
    }

    /**
     * Il nome usato per entrare è diverso dall'uid (alias di login, posta, LDAP)?
     * Le sole maiuscole non contano.
     */
    public static function isAlias(string $login, string $uid): bool
    {
        $login = trim($login);
        $uid   = trim($uid);

        return $uid !== '' && $login !== '' && strcasecmp($login, $uid) !== 0;
    }

    /** true se l'utente ha impostato uno username diverso da quello derivato. */
    public function hasUsernameOverride(): bool
    {
        return $this->override() !== '';
    }

    /**
     * Il nome di accesso salvato, dopo l'eventuale recupero.
     *
     * Fino alla 1.0.2 una verifica riuscita scriveva qui l'uid al posto del nome
     * digitato; con uid interni (UUID) la app-password veniva poi rifiutata. Un
     * valore di quella forma, non scritto dall'utente e rifiutato da Nextcloud,
     * si toglie: si torna al nome derivato e si riprova una volta. Se non basta,
     * la pagina impostazioni chiede il nome di accesso.
     */
    private function override(): string
    {
        $override = trim((string) $this->getPref(self::PREF_USERNAME, ''));

        if ($override === '' || $this->getPref(self::PREF_USERNAME_TYPED, false)
            || !self::isInternalId($override)) {
            return $override;
        }

        $rejected = $this->getPref(self::PREF_REJECTED, null);

        if (!is_array($rejected) || strcasecmp((string) ($rejected['login'] ?? ''), $override) !== 0) {
            return $override;
        }

        $this->setPref(self::PREF_USERNAME, null);
        $this->setPref('its_nextcloud_last_verify', null);
        $this->clearRejection();

        return '';
    }

    /** UUID, nella forma consueta o in quella a quattro gruppi di 389 Directory Server. */
    private static function isInternalId(string $value): bool
    {
        return preg_match('/^(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|[0-9a-f]{8}(?:-[0-9a-f]{8}){3})$/i', $value) === 1;
    }

    /** App-password salvata, decifrata. */
    private function storedSecret(): ?string
    {
        $encrypted = (string) $this->getPref(self::PREF_SECRET, '');

        if ($encrypted === '') {
            return null;
        }

        $plain = $this->rcmail->decrypt($encrypted);

        // Decifratura fallita: tipicamente la des_key è stata ruotata. Il
        // segreto è irrecuperabile, quindi va rimosso perché l'utente possa
        // reinserirlo, invece di produrre 401 a ripetizione.
        if (!is_string($plain) || $plain === '') {
            $this->setPref(self::PREF_SECRET, null);

            return null;
        }

        return $plain;
    }

    private function getPref(string $key, $default = null)
    {
        return $this->rcmail->config->get($key, $default);
    }

    /**
     * Scrive una preferenza utente. Un valore null la cancella.
     */
    private function setPref(string $key, $value): void
    {
        $prefs = $this->rcmail->user->get_prefs();

        $prefs[$key] = $value === null ? false : $value;

        $this->rcmail->user->save_prefs($prefs);

        // save_prefs non aggiorna l'istanza di config in uso nella richiesta
        // corrente: senza questo, un resolve() successivo leggerebbe il valore
        // vecchio.
        $this->rcmail->config->set_user_prefs($prefs);
    }
}
