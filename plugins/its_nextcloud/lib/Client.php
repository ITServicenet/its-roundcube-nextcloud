<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — facciata per l'accesso a Nextcloud nella richiesta corrente.
 *
 * Assembla configurazione, credenziali e client protocollari, e centralizza la
 * reazione a un 401: la credenziale salvata viene rimossa, così l'utente la
 * reinserisce invece di accumulare tentativi falliti.
 *
 * È il punto di ingresso per i plugin its_nextcloud_files e
 * its_nextcloud_calendar, che non costruiscono mai i client da sé.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Client
{
    private Config $config;
    private Credentials $credentials;

    /** \rcmail */
    private $rcmail;

    private ?Identity $identity = null;
    private ?HttpClient $http = null;
    private ?WebDavClient $webdav = null;
    private ?OcsClient $ocs = null;
    private ?CalDavClient $caldav = null;
    private ?CardDavClient $carddav = null;

    public function __construct(Config $config, Credentials $credentials, $rcmail)
    {
        $this->config      = $config;
        $this->credentials = $credentials;
        $this->rcmail      = $rcmail;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function credentials(): Credentials
    {
        return $this->credentials;
    }

    /** @throws NcAuthException */
    public function identity(): Identity
    {
        if ($this->identity === null) {
            $this->identity = $this->credentials->resolve();
        }

        return $this->identity;
    }

    /** @throws NcAuthException */
    public function http(): HttpClient
    {
        if ($this->http === null) {
            $this->http = new HttpClient($this->config, $this->identity(), [$this, 'log']);
        }

        return $this->http;
    }

    /** @throws NcAuthException */
    public function webdav(): WebDavClient
    {
        if ($this->webdav === null) {
            $uid          = $this->uid();
            $this->webdav = new WebDavClient($this->config, $this->http(), $uid);
        }

        return $this->webdav;
    }

    /**
     * L'uid dell'account, per i percorsi DAV (`files/<uid>`). Il nome con cui ci
     * si autentica può essere un altro. Se non è noto lo si chiede a Nextcloud
     * una volta e lo si conserva.
     *
     * @throws NcException
     */
    private function uid(): string
    {
        $uid = $this->credentials->uid();

        if ($uid !== null) {
            return $uid;
        }

        $login  = $this->identity()->username();
        $whoami = $this->run(function () {
            return $this->ocs()->whoami();
        });

        $this->credentials->storeUid($whoami['id']);

        return $whoami['id'] !== '' ? $whoami['id'] : $login;
    }

    /** @throws NcAuthException */
    public function ocs(): OcsClient
    {
        if ($this->ocs === null) {
            $this->ocs = new OcsClient($this->config, $this->http());
        }

        return $this->ocs;
    }

    /** @throws NcAuthException */
    public function caldav(): CalDavClient
    {
        if ($this->caldav === null) {
            $this->caldav = new CalDavClient($this->config, $this->http());
        }

        return $this->caldav;
    }

    /** @throws NcAuthException */
    public function carddav(): CardDavClient
    {
        if ($this->carddav === null) {
            $this->carddav = new CardDavClient($this->config, $this->http());
        }

        return $this->carddav;
    }

    /**
     * Elenco delle rubriche, con cache in sessione.
     *
     * Stesso criterio dei calendari: la discovery costa tre PROPFIND e non va
     * rifatta a ogni apertura delle impostazioni.
     *
     * @return AddressBook[]
     * @throws NcException
     */
    public function addressBooks(bool $refresh = false): array
    {
        $key = 'its_nextcloud_addressbooks';
        $ttl = $this->config->calendarCacheTtl();

        if (!$refresh && $ttl > 0 && isset($_SESSION[$key]['at'], $_SESSION[$key]['list'])) {
            if (time() - (int) $_SESSION[$key]['at'] < $ttl && is_array($_SESSION[$key]['list'])) {
                return array_map(
                    static fn (array $row): AddressBook => AddressBook::fromArray($row),
                    $_SESSION[$key]['list']
                );
            }
        }

        $carddav = $this->carddav();
        $books   = $this->run(static fn () => $carddav->addressBooks());

        $_SESSION[$key] = [
            'at'   => time(),
            'list' => array_map(static fn (AddressBook $b): array => $b->toArray(), $books),
        ];

        return $books;
    }

    /**
     * Elenco dei calendari, con cache in sessione.
     *
     * La discovery costa tre PROPFIND: farla a ogni messaggio aperto sarebbe
     * inaccettabile, ed è il motivo per cui il principio P7 dell'architettura
     * chiede zero chiamate nel percorso di rendering.
     *
     * @return Calendar[]
     * @throws NcException
     */
    public function calendars(bool $refresh = false): array
    {
        $key = 'its_nextcloud_calendars';
        $ttl = $this->config->calendarCacheTtl();

        // In cache va la forma serializzabile: una classe in sessione si rompe
        // al primo cambio di firma del costruttore.
        if (!$refresh && $ttl > 0 && isset($_SESSION[$key]['at'], $_SESSION[$key]['list'])) {
            if (time() - (int) $_SESSION[$key]['at'] < $ttl && is_array($_SESSION[$key]['list'])) {
                return array_map(
                    static fn (array $row): Calendar => Calendar::fromArray($row),
                    $_SESSION[$key]['list']
                );
            }
        }

        $caldav    = $this->caldav();
        $calendars = $this->run(static fn () => $caldav->calendars());

        $_SESSION[$key] = [
            'at'   => time(),
            'list' => array_map(static fn (Calendar $c): array => $c->toArray(), $calendars),
        ];

        return $calendars;
    }

    /**
     * Calendario per id opaco.
     *
     * L'id arriva dal client: va risolto contro l'elenco dell'utente, non usato
     * per costruire un href. Senza questo controllo si potrebbe scrivere nel
     * calendario di un altro utente.
     *
     * @throws NcException
     */
    public function calendarById(string $id): ?Calendar
    {
        foreach ($this->calendars() as $calendar) {
            if ($calendar->id() === $id) {
                return $calendar;
            }
        }

        return null;
    }

    /**
     * Policy di condivisione dell'istanza, con cache in sessione.
     *
     * Le capabilities cambiano solo quando l'amministratore tocca la
     * configurazione: interrogarle a ogni apertura del selettore sarebbe una
     * chiamata di rete sprecata. La cache usa lo stesso TTL dei calendari.
     *
     * Se le capabilities non sono raggiungibili non si blocca l'operazione: si
     * ricade su una policy permissiva e sarà Nextcloud a rifiutare ciò che non
     * accetta, con il suo messaggio.
     */
    public function sharePolicy(bool $refresh = false): SharePolicy
    {
        $key = 'its_nextcloud_share_policy';
        $ttl = $this->config->calendarCacheTtl();

        // In cache va l'array grezzo delle capabilities, non l'oggetto: una
        // classe serializzata in sessione si rompe al primo cambio di firma del
        // costruttore, e sarebbe un errore difficile da collegare alla causa.
        if (!$refresh && $ttl > 0 && isset($_SESSION[$key]['at'], $_SESSION[$key]['caps'])) {
            if (time() - (int) $_SESSION[$key]['at'] < $ttl && is_array($_SESSION[$key]['caps'])) {
                return new SharePolicy($_SESSION[$key]['caps']);
            }
        }

        try {
            $capabilities = $this->run(function () {
                return $this->ocs()->capabilities();
            });
        } catch (NcException $e) {
            // Non si blocca l'operazione: si ricade su una policy permissiva e
            // sarà Nextcloud a rifiutare ciò che non accetta, con il suo
            // messaggio, che è più preciso di una nostra supposizione.
            $this->log('capabilities non leggibili, uso una policy permissiva: ' . $e->getMessage(), 'info');

            return SharePolicy::permissive();
        }

        $_SESSION[$key] = ['at' => time(), 'caps' => $capabilities];

        return new SharePolicy($capabilities);
    }

    /**
     * Esegue un'operazione, segnando la credenziale come rifiutata su 401.
     *
     * Non ritenta: con una sola credenziale possibile non c'è un'alternativa da
     * provare, e insistere porterebbe al blocco per tentativi falliti di
     * Nextcloud. La app-password NON viene cancellata: un 401 può
     * dipendere dallo username o essere transitorio. Si segna come rifiutata, e da
     * lì non partono altre richieste con quella coppia finché l'utente non cambia
     * username, non salva una app-password nuova o non preme «Verifica connessione».
     *
     * @template T
     * @param callable():T $operation
     * @return T
     * @throws NcException
     */
    public function run(callable $operation)
    {
        try {
            return $operation();
        } catch (NcAuthException $e) {
            // Un 401 sollevato prima di avere un'identità (nessuna credenziale
            // disponibile) non ha niente da invalidare.
            if ($this->identity === null) {
                throw $e;
            }

            $this->log('401 da Nextcloud: la app-password salvata viene segnata come rifiutata (non cancellata)', 'info');

            $this->credentials->invalidate();
            $this->reset();

            throw $e;
        }
    }

    /**
     * Verifica la credenziale corrente contro Nextcloud.
     *
     * Restituisce l'esito in forma già presentabile: usata dal pulsante
     * "Verifica connessione" della pagina impostazioni, ed è lo strumento con
     * cui si chiude il rischio.
     *
     * @return array{ok:bool,username:string,nc_user:string,message:string,detail:string}
     */
    public function verify(): array
    {
        $result = [
            'ok'       => false,
            'username' => $this->credentials->ncUsername(),
            'nc_user'  => '',
            'message'  => '',
            'detail'   => '',
        ];

        // «Verifica connessione» è l'azione esplicita con cui l'utente chiede di
        // riprovare: se la credenziale salvata era stata segnata come rifiutata,
        // qui si riprova. Se Nextcloud la rifiuta di nuovo, run() la segna ancora.
        $this->credentials->retryAfterRejection();
        $this->reset();

        try {
            $whoami = $this->run(function () {
                return $this->ocs()->whoami();
            });

            $result['ok']      = true;
            $result['nc_user'] = $whoami['id'];
            $result['detail']   = $whoami['display_name'];

            // Il nome usato davvero: con una credenziale incollata può non essere
            // quello salvato.
            $result['username'] = $this->identity()->username();
            $this->credentials->storeUid($whoami['id']);

            // L'uid che Nextcloud riconosce può differire dal nome con cui si è
            // entrati: è un caso lecito (indirizzo di posta, alias, LDAP con uid
            // interni). La connessione funziona, quindi non è un avviso. L'uid serve
            // ai percorsi DAV, mai al posto del nome di accesso.
            if (Credentials::isAlias($result['username'], $whoami['id'])) {
                $result['message'] = 'alias';
            }

            return $result;
        } catch (NcCredentialMissingException $e) {
            // Prima di NcAuthException, di cui è sottoclasse: qui non è partita
            // nessuna richiesta, quindi "rifiutata" sarebbe falso.
            $result['message'] = 'missing';
            $result['detail']  = $e->getMessage();
        } catch (NcAuthException $e) {
            $result['message'] = 'auth';
            $result['detail']  = $e->getMessage();
        } catch (NcTransportException $e) {
            $result['message'] = 'unreachable';
            $result['detail']  = $e->getMessage();
        } catch (NcException $e) {
            $result['message'] = 'error';
            $result['detail']  = $e->getMessage();
        }

        return $result;
    }

    /** Dimentica identità e client, per riconstruirli con una credenziale nuova. */
    public function reset(): void
    {
        $this->identity = null;
        $this->http     = null;
        $this->webdav   = null;
        $this->ocs      = null;
        $this->caldav   = null;
        $this->carddav  = null;
    }

    /**
     * Logger del plugin.
     *
     * Sempre via rcube::write_log, mai error_log(): rispetta la configurazione
     * di logging di Roundcube e finisce dove l'amministratore si aspetta.
     */
    public function log(string $message, string $level = 'info'): void
    {
        if ($level === 'debug' && !$this->config->debug()) {
            return;
        }

        \rcube::write_log('its_nextcloud', sprintf('[%s] %s', strtoupper($level), $message));
    }
}
