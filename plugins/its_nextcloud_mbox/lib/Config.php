<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Configurazione del plugin its_nextcloud_mbox.
 *
 * Arriva da `$config['its_nextcloud_mbox']`. Ogni valore
 * ha un default prudente e viene limitato a un intervallo sensato: una
 * configurazione sbagliata non deve poter spegnere i controlli di sicurezza
 * (per esempio un limite di caselle a mille, o un timeout a zero = nessun limite,
 * che è il default di Roundcube e lascia pendere una connessione per sempre).
 */
final class Config
{
    public const DEFAULT_MAX_ACCOUNTS = 10;
    public const MAX_ACCOUNTS_CEILING = 25;
    public const DEFAULT_TIMEOUT      = 10;
    public const DEFAULT_PROBE_LIMIT  = 10;
    public const DEFAULT_PROBE_WINDOW = 600;
    public const DEFAULT_SESSION_TIMEOUT = 30;

    private int $maxAccounts;
    private int $timeout;
    private int $probeLimit;
    private int $probeWindow;
    private int $sessionTimeout;
    private string $defaultImap;
    private string $defaultSmtp;
    private bool $allowPrivate;

    /** @var string[] */
    private array $allowedHosts;

    /** @var string[] */
    private array $unverifiedTlsHosts;

    public function __construct(array $raw = [])
    {
        $this->maxAccounts = self::clamp($raw['max_accounts'] ?? null, 1, self::MAX_ACCOUNTS_CEILING, self::DEFAULT_MAX_ACCOUNTS);
        $this->timeout     = self::clamp($raw['timeout'] ?? null, 3, 60, self::DEFAULT_TIMEOUT);
        $this->probeLimit  = self::clamp($raw['probe_limit'] ?? null, 1, 100, self::DEFAULT_PROBE_LIMIT);
        $this->probeWindow = self::clamp($raw['probe_window'] ?? null, 60, 3600, self::DEFAULT_PROBE_WINDOW);
        $this->sessionTimeout = self::clamp($raw['session_timeout'] ?? null, 5, 120, self::DEFAULT_SESSION_TIMEOUT);

        $this->defaultImap = is_string($raw['default_imap'] ?? null) ? trim($raw['default_imap']) : '';
        $this->defaultSmtp = is_string($raw['default_smtp'] ?? null) ? trim($raw['default_smtp']) : '';

        $this->allowedHosts       = self::hostList($raw['allowed_hosts'] ?? []);
        $this->unverifiedTlsHosts = self::hostList($raw['unverified_tls_hosts'] ?? []);
        $this->allowPrivate       = filter_var($raw['allow_private'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** Quante caselle aggiuntive può avere un utente. */
    public function maxAccounts(): int
    {
        return $this->maxAccounts;
    }

    /** Tempo massimo, in secondi, di una connessione di prova. Mai zero. */
    public function timeout(): int
    {
        return $this->timeout;
    }

    /** Prove di connessione consentite a un utente nella finestra. */
    public function probeLimit(): int
    {
        return $this->probeLimit;
    }

    /** Durata, in secondi, della finestra del limite di prove. */
    public function probeWindow(): int
    {
        return $this->probeWindow;
    }

    /**
     * Tempo massimo, in secondi, delle operazioni sulla casella attiva (5-120, mai «nessun limite»).
     *
     * Più lungo di `timeout`, che vale per una connessione di prova: una ricerca o l'apertura di una
     * cartella grande può richiedere più tempo di un semplice accesso.
     */
    public function sessionTimeout(): int
    {
        return $this->sessionTimeout;
    }

    /** Server IMAP suggerito nel modulo «Aggiungi casella» (vuoto = nessun suggerimento). */
    public function defaultImap(): string
    {
        return $this->defaultImap;
    }

    /** Server SMTP suggerito nel modulo «Aggiungi casella». */
    public function defaultSmtp(): string
    {
        return $this->defaultSmtp;
    }

    /**
     * Elenco consentito dall'amministratore.
     *
     * Vuoto: si ammettono i soli host PUBBLICI. Non vuoto: si ammettono SOLO
     * questi, anche se su una rete privata (è una scelta esplicita dell'amministratore:
     * per esempio il mail server aziendale dentro la LAN).
     *
     * @return string[]
     */
    public function allowedHosts(): array
    {
        return $this->allowedHosts;
    }

    /**
     * Ammette anche i server su una rete PRIVATA (10/8, 172.16/12, 192.168/16, fc00::/7), oltre a quelli pubblici.
     *
     * Vale solo senza elenco (`allowedHosts()` vuoto): con un elenco decide l'elenco. Non apre mai
     * loopback, link-local (compresi i metadati del cloud), multicast e indirizzi riservati; e per un
     * server su rete privata ammette solo le porte della posta (vedi `HostPolicy::MAIL_PORTS`), così
     * non diventa un modo per sondare altri servizi interni. Default: spento.
     */
    public function allowPrivate(): bool
    {
        return $this->allowPrivate;
    }

    /**
     * Host per cui la verifica del certificato TLS è disattivata, per TUTTI gli utenti.
     *
     * Decisione dell'amministratore (per esempio un mail server interno con un
     * certificato autofirmato): un utente non può disattivare la verifica da sé.
     *
     * @return string[]
     */
    public function unverifiedTlsHosts(): array
    {
        return $this->unverifiedTlsHosts;
    }

    /**
     * Normalizza un elenco di host: accetta un array o una stringa separata da
     * virgole, spazi o punto e virgola; minuscolo; scarta ciò che non è un nome di
     * host o un indirizzo IPv4; senza doppioni.
     *
     * @param mixed $value
     *
     * @return string[]
     */
    public static function hostList($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/', $value) ?: [];
        }

        if (!is_array($value)) {
            return [];
        }

        $hosts = [];

        foreach ($value as $host) {
            $host = strtolower(trim((string) $host));

            if ($host !== '' && preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $host)) {
                $hosts[$host] = true;
            }
        }

        return array_keys($hosts);
    }

    /**
     * @param mixed $value
     */
    private static function clamp($value, int $min, int $max, int $default): int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', trim($value)))) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }
}
