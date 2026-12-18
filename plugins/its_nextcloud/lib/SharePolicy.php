<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — policy di condivisione dichiarate da Nextcloud.
 *
 * Costruita dalle capabilities OCS (`/ocs/v2.php/cloud/capabilities`). Non
 * indovina nulla: se l'istanza impone una password sui link pubblici o una
 * scadenza massima, è lì che lo dice, e la UI deve rispecchiarlo invece di
 * proporre valori che il server rifiuterà.
 *
 * Nessuna dipendenza da Roundcube: si costruisce da un array, quindi è
 * verificabile senza rete.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class SharePolicy
{
    private bool $linksEnabled;
    private bool $passwordEnforced;
    private bool $askForOptionalPassword;
    private int $passwordMinLength;

    /** @var string[] codici delle regole attive, vedi PASSWORD_RULES */
    private array $passwordRules;

    private string $passwordPolicySource;
    private bool $passwordApiAvailable;
    private bool $expireEnabled;
    private ?int $expireDays;
    private bool $expireEnforced;
    private bool $uploadAllowed;
    private bool $fileDropAllowed;
    private bool $multipleLinks;

    /**
     * @param array $capabilities contenuto di `ocs.data.capabilities`
     */
    public function __construct(array $capabilities)
    {
        $sharing = $capabilities['files_sharing'] ?? [];
        $public  = is_array($sharing['public'] ?? null) ? $sharing['public'] : [];

        // `api_enabled` false significa che l'API di condivisione è spenta:
        // nessun link è possibile, qualunque cosa dica `public.enabled`.
        $apiEnabled = self::flag($sharing, 'api_enabled', true);

        $this->linksEnabled  = $apiEnabled && self::flag($public, 'enabled', false);
        $this->uploadAllowed = self::flag($public, 'upload', false);

        // Il "file drop" — un link che accetta SOLO caricamenti, senza mostrare
        // il contenuto della cartella — ha una capability propria: un'istanza
        // puo' consentire la scrittura sui link e non il solo caricamento.
        // Guardare `upload` offrirebbe un'opzione che il server rifiuta.
        $this->fileDropAllowed = self::flag($public, 'upload_files_drop', false);

        // Con `multiple_links` false Nextcloud consente un solo link per
        // oggetto: il riuso non è un'ottimizzazione, è l'unico comportamento
        // possibile.
        $this->multipleLinks = self::flag($public, 'multiple_links', true);

        $password = is_array($public['password'] ?? null) ? $public['password'] : [];

        $this->passwordEnforced       = self::flag($password, 'enforced', false);
        $this->askForOptionalPassword = self::flag($password, 'askForOptionalPassword', false);

        // Le regole della password non stanno sotto files_sharing ma nell'app
        // password_policy, e dal contesto giusto: vedi passwordPolicyFrom().
        $pwPolicy = self::passwordPolicyFrom($capabilities);

        $this->passwordMinLength    = $pwPolicy['min'];
        $this->passwordRules        = $pwPolicy['rules'];
        $this->passwordPolicySource = $pwPolicy['source'];
        $this->passwordApiAvailable = $pwPolicy['api'];

        $expire = is_array($public['expire_date'] ?? null) ? $public['expire_date'] : [];

        $this->expireEnabled = self::flag($expire, 'enabled', false);

        // `days` arriva come int, come stringa o come null a seconda della
        // versione: normalizziamo, e 0 vale come "non specificato".
        $days = $expire['days'] ?? null;
        $days = ($days === null || $days === '') ? null : (int) $days;
        $this->expireDays = ($days !== null && $days > 0) ? $days : null;

        // `enforced` senza un numero di giorni non è applicabile.
        $this->expireEnforced = self::flag($expire, 'enforced', false) && $this->expireDays !== null;
    }

    /**
     * Le regole dell'app password_policy che ci interessano, nel nome che usiamo
     * noi. L'ordine è quello in cui vengono elencate all'utente.
     *
     * @var array<string,string> codice nostro => chiave delle capabilities
     */
    public const PASSWORD_RULES = [
        'upper_lower' => 'enforceUpperLowerCase',
        'numeric'     => 'enforceNumericCharacters',
        'special'     => 'enforceSpecialCharacters',
        'non_common'  => 'enforceNonCommonPassword',
        'breached'    => 'enforceHaveIBeenPwned',
    ];

    /**
     * Estrae le regole della password per i LINK PUBBLICI dalle capabilities.
     *
     * Tre cose misurate su un'istanza 33.0.9 con password_policy 5.0.0, che
     * spiegano perché questa funzione non è una riga:
     *
     * 1. **il contesto conta**: da Nextcloud 31 l'app pubblica
     *    `policies.<contesto>` con regole separate per `account` e `sharing`, e
     *    il server valida la password di un link con quelle di `sharing`.
     *    Leggere le chiavi in cima — che sono quelle degli account, e sono
     *    marcate deprecate nel sorgente dell'app — significa mostrare all'utente
     *    un vincolo che non è quello applicato;
     * 2. **`policies.sharing` può non esserci**: sull'istanza di prova è presente
     *    solo `account`, e il server valida comunque i link. Quindi il ripiego è
     *    a catena: `sharing`, poi `account`, poi le chiavi deprecate;
     * 3. **`enforceHaveIBeenPwned` esiste solo dentro `policies`**: una regola
     *    attiva che dalle chiavi in cima non si vede affatto.
     *
     * @param array $capabilities contenuto di `ocs.data.capabilities`
     *
     * @return array{min:int,rules:string[],source:string,api:bool}
     *         `source` dice da dove vengono le regole — serve a spiegare un
     *         vincolo inatteso senza rifare questa indagine.
     */
    public static function passwordPolicyFrom(array $capabilities): array
    {
        $policy = is_array($capabilities['password_policy'] ?? null) ? $capabilities['password_policy'] : [];

        $policies = is_array($policy['policies'] ?? null) ? $policy['policies'] : [];

        $source = 'none';
        $rules  = [];

        foreach (['sharing', 'account'] as $context) {
            if (is_array($policies[$context] ?? null)) {
                $rules  = $policies[$context];
                $source = $context;
                break;
            }
        }

        if ($source === 'none' && $policy !== []) {
            // Istanze con password_policy anteriore alla 31: solo le chiavi in
            // cima, senza `policies` e senza enforceHaveIBeenPwned.
            $rules  = $policy;
            $source = 'legacy';
        }

        $attive = [];

        foreach (self::PASSWORD_RULES as $codice => $chiave) {
            if (self::flag($rules, $chiave, false)) {
                $attive[] = $codice;
            }
        }

        $api = is_array($policy['api'] ?? null)
            && isset($policy['api']['generate'], $policy['api']['validate']);

        return [
            'min'    => max(0, (int) ($rules['minLength'] ?? 0)),
            'rules'  => $attive,
            'source' => $source,
            'api'    => $api,
        ];
    }

    /**
     * Normalizza un flag delle capabilities.
     *
     * Nextcloud restituisce booleani veri in JSON, ma in alcune versioni e per
     * alcune chiavi arrivano come "1"/"0" o "true"/"false": un cast diretto a
     * bool su "false" darebbe true.
     */
    private static function flag(array $source, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $source)) {
            return $default;
        }

        $value = $source[$key];

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'no', 'off'], true);
        }

        return $default;
    }

    /** Policy permissiva, usata quando le capabilities non sono raggiungibili. */
    public static function permissive(): self
    {
        return new self(['files_sharing' => ['api_enabled' => true, 'public' => ['enabled' => true]]]);
    }

    public function linksEnabled(): bool
    {
        return $this->linksEnabled;
    }

    public function passwordEnforced(): bool
    {
        return $this->passwordEnforced;
    }

    public function askForOptionalPassword(): bool
    {
        return $this->askForOptionalPassword;
    }

    public function passwordMinLength(): int
    {
        return $this->passwordMinLength;
    }

    /** @return string[] codici delle regole attive, vedi PASSWORD_RULES */
    public function passwordRules(): array
    {
        return $this->passwordRules;
    }

    /** `sharing`, `account`, `legacy` o `none`: da dove vengono le regole. */
    public function passwordPolicySource(): string
    {
        return $this->passwordPolicySource;
    }

    /** L'istanza espone gli endpoint `generate`/`validate` di password_policy. */
    public function passwordApiAvailable(): bool
    {
        return $this->passwordApiAvailable;
    }

    public function expireEnabled(): bool
    {
        return $this->expireEnabled;
    }

    public function expireDays(): ?int
    {
        return $this->expireDays;
    }

    public function expireEnforced(): bool
    {
        return $this->expireEnforced;
    }

    public function uploadAllowed(): bool
    {
        return $this->uploadAllowed;
    }

    public function fileDropAllowed(): bool
    {
        return $this->fileDropAllowed;
    }

    public function multipleLinks(): bool
    {
        return $this->multipleLinks;
    }

    /**
     * Scadenza da proporre nella UI, in giorni.
     *
     * La policy del server ha la precedenza sul default locale: se Nextcloud
     * dichiara una scadenza predefinita, proporne un'altra genera un link
     * diverso da quello che l'utente si aspetta, o un rifiuto.
     *
     * @param int $configuredDefault `share_expire_days` della configurazione
     * @return int|null null = nessuna scadenza da proporre
     */
    public function suggestedExpireDays(int $configuredDefault): ?int
    {
        if ($this->expireEnabled && $this->expireDays !== null) {
            // Con scadenza imposta il valore del server è un massimo: si può
            // proporre di meno, mai di più.
            if ($this->expireEnforced) {
                return $configuredDefault > 0
                    ? min($configuredDefault, $this->expireDays)
                    : $this->expireDays;
            }

            return $this->expireDays;
        }

        return $configuredDefault > 0 ? $configuredDefault : null;
    }

    /**
     * Numero massimo di giorni ammesso, se il server lo impone.
     *
     * @return int|null null = nessun massimo
     */
    public function maxExpireDays(): ?int
    {
        return $this->expireEnforced ? $this->expireDays : null;
    }

    /**
     * Valida i parametri scelti dall'utente contro la policy.
     *
     * Serve a dare un errore comprensibile prima della chiamata, invece di
     * lasciare che Nextcloud risponda 403 con un messaggio generico. Le
     * verifiche del server restano l'autorità: questa è solo cortesia verso
     * l'utente.
     *
     * @return string[] chiavi di errore, vuoto se accettabile
     */
    public function validate(?string $password, ?int $expireDays): array
    {
        $errors = [];

        if (!$this->linksEnabled) {
            return ['links_disabled'];
        }

        $password = $password === null ? '' : trim($password);

        if ($this->passwordEnforced && $password === '') {
            $errors[] = 'password_required';
        }

        // In BYTE, non in caratteri, perché così la misura il server:
        // `LengthValidator` dell'app password_policy fa `strlen($password)`
        // mentre il suo messaggio parla di "characters". Verificato dal vivo:
        // `àèìòù` — cinque caratteri, dieci byte — passa la
        // convalida con un minimo di dieci. Usare `mb_strlen` qui rifiuterebbe
        // una password che Nextcloud accetta, cioè l'errore opposto a quello
        // che questa validazione serve a evitare.
        if ($password !== '' && $this->passwordMinLength > 0
            && strlen($password) < $this->passwordMinLength) {
            $errors[] = 'password_too_short';
        }

        if ($this->expireEnforced) {
            if ($expireDays === null || $expireDays <= 0) {
                $errors[] = 'expire_required';
            } elseif ($this->expireDays !== null && $expireDays > $this->expireDays) {
                $errors[] = 'expire_too_far';
            }
        }

        return $errors;
    }

    /** Forma serializzabile per la UI e per la cache di sessione. */
    public function toArray(): array
    {
        return [
            'links_enabled'      => $this->linksEnabled,
            'password_enforced'  => $this->passwordEnforced,
            'password_suggested' => $this->askForOptionalPassword,
            'password_min'       => $this->passwordMinLength,
            'password_rules'     => $this->passwordRules,
            'password_generate'  => $this->passwordApiAvailable,
            'expire_enabled'     => $this->expireEnabled,
            'expire_days'        => $this->expireDays,
            'expire_enforced'    => $this->expireEnforced,
            'expire_max_days'    => $this->maxExpireDays(),
            'upload_allowed'     => $this->uploadAllowed,
            'file_drop_allowed'  => $this->fileDropAllowed,
            'multiple_links'     => $this->multipleLinks,
        ];
    }
}
