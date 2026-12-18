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

    /** Preferenza utente: username Nextcloud, quando non segue l'indirizzo. */
    private const PREF_USERNAME = 'its_nextcloud_username';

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

        // Una credenziale nuova non eredita il rifiuto di quella vecchia.
        $this->clearRejection();

        $this->resolved  = null;
        $this->transient = false;
    }

    /** Rimuove la credenziale salvata. */
    public function forget(): void
    {
        $this->setPref(self::PREF_SECRET, null);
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

    /** Imposta lo username Nextcloud scelto dall'utente. */
    public function storeUsername(string $username): void
    {
        $this->setPref(self::PREF_USERNAME, trim($username) !== '' ? trim($username) : null);
        $this->resolved = null;
    }

    /**
     * Username Nextcloud da usare.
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
        $override = trim((string) $this->getPref(self::PREF_USERNAME, ''));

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
     * L'uid da adottare dopo una verifica riuscita, o null se non serve.
     *
     * Nextcloud accetta più nomi di accesso per lo stesso account (uid, indirizzo
     * di posta, maiuscole diverse) e dopo l'autenticazione dice qual è l'uid
     * vero. Se il nome usato è un alias, conviene salvare l'uid: è il valore che
     * il campo deve mostrare ("ci deve andare lo user di Nextcloud") e non
     * dipende da un indirizzo di posta che può cambiare.
     *
     * Le sole maiuscole non contano: "Alessandro" e "alessandro" sono lo stesso
     * accesso e riscriverlo non cambierebbe nulla.
     *
     * Si adotta solo dopo una verifica riuscita, cioè con la app-password
     * dell'account che Nextcloud ha appena riconosciuto: l'uid non è quindi un
     * valore scelto da chi scrive, ma restituito dal server per quella credenziale.
     *
     * @param string $login nome con cui si è entrati
     * @param string $uid   uid restituito da Nextcloud (OCS `cloud/user`)
     */
    public static function uidToAdopt(string $login, string $uid): ?string
    {
        $login = trim($login);
        $uid   = trim($uid);

        if ($uid === '' || $login === '' || strcasecmp($login, $uid) === 0) {
            return null;
        }

        return $uid;
    }

    /** true se l'utente ha impostato uno username diverso da quello derivato. */
    public function hasUsernameOverride(): bool
    {
        return trim((string) $this->getPref(self::PREF_USERNAME, '')) !== '';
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
