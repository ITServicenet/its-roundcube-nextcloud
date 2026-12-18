<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Archivio delle caselle aggiunte da un utente.
 *
 * Ogni casella ha: etichetta, nome e indirizzo (per il mittente), server IMAP e utente,
 * server SMTP e utente (o «stesse credenziali dell'IMAP»), e le due password, SEMPRE cifrate.
 * Facoltativi, per i filtri: il server ManageSieve (`sieve_uri`, vuoto = quello dell'IMAP) e
 * `sieve_off` per le caselle il cui server non li offre. I filtri usano le credenziali dell'IMAP.
 *
 * Le password non escono mai da qui se non per `secrets()`, che serve a chi deve collegarsi:
 * la vista per l'interfaccia (`publicList()`) dice solo SE una password c'è.
 *
 * La stessa validazione serve a salvare e a provare la connessione di un modulo non ancora
 * salvato (`prepare()`): salvare e provare non possono avere regole diverse.
 */
final class AccountStore
{
    private const LABEL_MAX = 40;
    private const NAME_MAX  = 80;
    private const FIELD_MAX = 254;
    private const PASS_MAX  = 512;

    private PrefsStore $prefs;
    private Cipher $cipher;
    private Config $config;
    private HostPolicy $policy;

    public function __construct(PrefsStore $prefs, Cipher $cipher, Config $config, HostPolicy $policy)
    {
        $this->prefs  = $prefs;
        $this->cipher = $cipher;
        $this->config = $config;
        $this->policy = $policy;
    }

    /**
     * Tutte le caselle, per identificativo (record grezzi, con le password cifrate).
     *
     * @return array<string,array<string,mixed>>
     */
    public function all(): array
    {
        $out = [];

        foreach ($this->prefs->load() as $id => $record) {
            if (is_string($id) && $id !== '' && is_array($record) && isset($record['label'])) {
                $out[$id] = $record;
            }
        }

        return $out;
    }

    /** @return array<string,mixed>|null record grezzo */
    public function find(string $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * Gli indirizzi e-mail di tutte le caselle aggiunte (per riconoscere i mittenti che non sono
     * della casella in uso).
     *
     * @return string[]
     */
    public function emails(): array
    {
        $out = [];

        foreach ($this->all() as $record) {
            $email = trim((string) ($record['email'] ?? ''));

            if ($email !== '') {
                $out[] = $email;
            }
        }

        return $out;
    }

    /** Memorizza l'identità di Roundcube creata per la casella (null = nessuna). */
    public function setIdentityId(string $id, ?int $identityId): void
    {
        $all = $this->all();

        if (!isset($all[$id])) {
            return;
        }

        if ($identityId === null) {
            unset($all[$id]['identity_id']);
        } else {
            $all[$id]['identity_id'] = $identityId;
        }

        $this->prefs->save($all);
    }

    /**
     * Vista per l'interfaccia: senza password, nemmeno cifrate.
     *
     * @return array<int,array<string,mixed>>
     */
    public function publicList(): array
    {
        return array_values(array_map([$this, 'publicView'], $this->all()));
    }

    /**
     * @param array<string,mixed> $record
     *
     * @return array<string,mixed>
     */
    public function publicView(array $record): array
    {
        return [
            'id'            => (string) $record['id'],
            'label'         => (string) $record['label'],
            'name'          => (string) ($record['name'] ?? ''),
            'email'         => (string) ($record['email'] ?? ''),
            'imap_uri'      => (string) ($record['imap_uri'] ?? ''),
            'imap_user'     => (string) ($record['imap_user'] ?? ''),
            'smtp_uri'      => (string) ($record['smtp_uri'] ?? ''),
            'smtp_same'     => !empty($record['smtp_same']),
            'smtp_user'     => (string) ($record['smtp_user'] ?? ''),
            'sieve_uri'     => (string) ($record['sieve_uri'] ?? ''),
            'sieve_off'     => !empty($record['sieve_off']),
            'has_imap_pass' => ($record['imap_pass'] ?? '') !== '',
            'has_smtp_pass' => ($record['smtp_pass'] ?? '') !== '',
        ];
    }

    /**
     * Le credenziali in chiaro di una casella, per collegarsi.
     *
     * @return array{imap_user:string,imap_pass:string,smtp_user:string,smtp_pass:string}|null
     *         null se la casella non c'è o una password non si decifra (chiave ruotata)
     */
    public function secrets(string $id): ?array
    {
        $record = $this->find($id);

        if ($record === null) {
            return null;
        }

        $imapPass = $this->cipher->decrypt((string) ($record['imap_pass'] ?? ''));

        if ($imapPass === null) {
            return null;
        }

        if (!empty($record['smtp_same'])) {
            return [
                'imap_user' => (string) $record['imap_user'],
                'imap_pass' => $imapPass,
                'smtp_user' => (string) $record['imap_user'],
                'smtp_pass' => $imapPass,
            ];
        }

        $smtpPass = $this->cipher->decrypt((string) ($record['smtp_pass'] ?? ''));

        if ($smtpPass === null) {
            return null;
        }

        return [
            'imap_user' => (string) $record['imap_user'],
            'imap_pass' => $imapPass,
            'smtp_user' => (string) ($record['smtp_user'] ?? ''),
            'smtp_pass' => $smtpPass,
        ];
    }

    /**
     * Convalida un modulo, senza salvare nulla.
     *
     * Per una casella esistente (`$id`), una password lasciata vuota significa «tieni quella
     * che c'è». Gli errori sono codici per campo (`required`, `too_long`, `invalid`,
     * `duplicate`, e i motivi di HostPolicy), che l'interfaccia traduce.
     *
     * @param array<string,mixed> $input
     *
     * @return array{errors:array<string,string>,record:array<string,mixed>,secrets:array<string,string>,targets:array<string,array>}
     *         `secrets` ha le credenziali in chiaro da usare per provare; `targets` gli indirizzi normalizzati
     */
    public function prepare(array $input, ?string $id): array
    {
        $all      = $this->all();
        $existing = $id !== null ? ($all[$id] ?? null) : null;
        $errors   = [];

        if ($id !== null && $existing === null) {
            return ['errors' => ['_' => 'unknown'], 'record' => [], 'secrets' => [], 'targets' => []];
        }

        $label = self::text($input, 'label');
        $name  = self::text($input, 'name');
        $email = self::text($input, 'email');

        if ($label === '') {
            $errors['label'] = 'required';
        } elseif (self::tooLong($label, self::LABEL_MAX)) {
            $errors['label'] = 'too_long';
        } elseif (self::hasControl($label)) {
            $errors['label'] = 'invalid';
        } else {
            foreach ($all as $otherId => $other) {
                if ($otherId !== $id && strcasecmp((string) $other['label'], $label) === 0) {
                    $errors['label'] = 'duplicate';
                }
            }
        }

        if (self::tooLong($name, self::NAME_MAX)) {
            $errors['name'] = 'too_long';
        } elseif (self::hasControl($name)) {
            $errors['name'] = 'invalid';
        }

        if ($email === '') {
            $errors['email'] = 'required';
        } elseif (self::tooLong($email, self::FIELD_MAX)) {
            $errors['email'] = 'too_long';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'invalid';
        }

        $targets = [];

        $imap = $this->policy->check(self::text($input, 'imap_uri'), HostPolicy::KIND_IMAP);

        if ($imap['ok']) {
            $targets['imap'] = $imap['target'];
        } else {
            $errors['imap_uri'] = $imap['code'];
        }

        $smtp = $this->policy->check(self::text($input, 'smtp_uri'), HostPolicy::KIND_SMTP);

        if ($smtp['ok']) {
            $targets['smtp'] = $smtp['target'];
        } else {
            $errors['smtp_uri'] = $smtp['code'];
        }

        // Filtri (ManageSieve): server facoltativo (vuoto = lo stesso dell'IMAP) e un interruttore
        // per le caselle il cui server non li offre. Con l'interruttore acceso il server non si
        // legge né si convalida: non verrà mai contattato.
        $sieveOff = self::flag($input['sieve_off'] ?? false);
        $sieveRaw = $sieveOff ? '' : self::text($input, 'sieve_uri');

        if ($sieveRaw !== '') {
            $sieve = $this->policy->check($sieveRaw, HostPolicy::KIND_SIEVE);

            if ($sieve['ok']) {
                $targets['sieve'] = $sieve['target'];
            } else {
                $errors['sieve_uri'] = $sieve['code'];
            }
        }

        $imapUser = self::text($input, 'imap_user');
        $this->checkUser($errors, 'imap_user', $imapUser);

        $sameAuth = self::flag($input['smtp_same'] ?? false);
        $smtpUser = $sameAuth ? '' : self::text($input, 'smtp_user');

        if (!$sameAuth) {
            $this->checkUser($errors, 'smtp_user', $smtpUser);
        }

        // Password: quella digitata, oppure (per una casella esistente) quella salvata.
        $newImapPass = self::password($input, 'imap_pass');
        $newSmtpPass = $sameAuth ? null : self::password($input, 'smtp_pass');

        $imapPass = $this->resolvePassword($errors, 'imap_pass', $newImapPass, $existing['imap_pass'] ?? null);
        $smtpPass = $sameAuth
            ? $imapPass
            : $this->resolvePassword($errors, 'smtp_pass', $newSmtpPass, $existing['smtp_pass'] ?? null);

        // Stessa casella già presente (stesso server e stesso utente IMAP).
        if (!isset($errors['imap_uri']) && !isset($errors['imap_user'])) {
            foreach ($all as $otherId => $other) {
                if ($otherId === $id) {
                    continue;
                }

                $otherImap = HostPolicy::parse((string) ($other['imap_uri'] ?? ''), HostPolicy::KIND_IMAP);

                if ($otherImap['ok']
                    && $otherImap['host'] === $imap['target']['host']
                    && $otherImap['port'] === $imap['target']['port']
                    && strcasecmp((string) ($other['imap_user'] ?? ''), $imapUser) === 0
                ) {
                    $errors['imap_user'] = 'duplicate';
                }
            }
        }

        $record = [
            'id'        => $id ?? '',
            'label'     => $label,
            'name'      => $name,
            'email'     => $email,
            'imap_uri'  => $targets['imap']['uri'] ?? self::text($input, 'imap_uri'),
            'imap_user' => $imapUser,
            'smtp_uri'  => $targets['smtp']['uri'] ?? self::text($input, 'smtp_uri'),
            'smtp_same' => $sameAuth,
            'smtp_user' => $smtpUser,
            'sieve_uri' => $targets['sieve']['uri'] ?? $sieveRaw,
            'sieve_off' => $sieveOff,
            'created'   => (int) ($existing['created'] ?? 0),
        ];

        return [
            'errors'  => $errors,
            'record'  => $record,
            'secrets' => [
                'imap_user' => $imapUser,
                'imap_pass' => (string) $imapPass,
                'smtp_user' => $sameAuth ? $imapUser : $smtpUser,
                'smtp_pass' => (string) $smtpPass,
            ],
            'targets' => $targets,
            // Password nuove da cifrare al salvataggio (null = si tiene quella esistente).
            'new_passwords' => ['imap_pass' => $newImapPass, 'smtp_pass' => $newSmtpPass],
        ];
    }

    /**
     * Aggiunge una casella.
     *
     * @param array<string,mixed> $input
     *
     * @return array{ok:bool,id:?string,errors:array<string,string>}
     */
    public function add(array $input): array
    {
        if (count($this->all()) >= $this->config->maxAccounts()) {
            return ['ok' => false, 'id' => null, 'errors' => ['_' => 'limit']];
        }

        $prepared = $this->prepare($input, null);

        if ($prepared['errors'] !== []) {
            return ['ok' => false, 'id' => null, 'errors' => $prepared['errors']];
        }

        $id  = bin2hex(random_bytes(8));
        $all = $this->all();

        $record               = $prepared['record'];
        $record['id']         = $id;
        $record['created']    = time();
        $record['imap_pass']  = $this->cipher->encrypt((string) $prepared['new_passwords']['imap_pass']);
        $record['smtp_pass']  = $record['smtp_same'] ? '' : $this->cipher->encrypt((string) $prepared['new_passwords']['smtp_pass']);

        $all[$id] = $record;
        $this->prefs->save($all);

        return ['ok' => true, 'id' => $id, 'errors' => []];
    }

    /**
     * Modifica una casella. Una password vuota nel modulo lascia quella esistente.
     *
     * @param array<string,mixed> $input
     *
     * @return array{ok:bool,id:?string,errors:array<string,string>}
     */
    public function update(string $id, array $input): array
    {
        $prepared = $this->prepare($input, $id);

        if ($prepared['errors'] !== []) {
            return ['ok' => false, 'id' => $id, 'errors' => $prepared['errors']];
        }

        $all      = $this->all();
        $existing = $all[$id];
        $record   = $prepared['record'];
        $new      = $prepared['new_passwords'];

        // L'identità creata per la casella non si perde modificandola.
        if (isset($existing['identity_id'])) {
            $record['identity_id'] = $existing['identity_id'];
        }

        $record['imap_pass'] = $new['imap_pass'] !== null
            ? $this->cipher->encrypt($new['imap_pass'])
            : (string) ($existing['imap_pass'] ?? '');

        if ($record['smtp_same']) {
            $record['smtp_pass'] = '';
        } else {
            $record['smtp_pass'] = $new['smtp_pass'] !== null
                ? $this->cipher->encrypt($new['smtp_pass'])
                : (string) ($existing['smtp_pass'] ?? '');
        }

        $all[$id] = $record;
        $this->prefs->save($all);

        return ['ok' => true, 'id' => $id, 'errors' => []];
    }

    /** Elimina una casella, con le sue credenziali. */
    public function delete(string $id): bool
    {
        $all = $this->all();

        if (!isset($all[$id])) {
            return false;
        }

        unset($all[$id]);
        $this->prefs->save($all);

        return true;
    }

    /**
     * @param array<string,string> $errors
     * @param mixed                $stored password cifrata già salvata, se c'è
     */
    private function resolvePassword(array &$errors, string $field, ?string $typed, $stored): ?string
    {
        if ($typed !== null) {
            if (strlen($typed) > self::PASS_MAX) {
                $errors[$field] = 'too_long';
            }

            return $typed;
        }

        if (is_string($stored) && $stored !== '') {
            $plain = $this->cipher->decrypt($stored);

            if ($plain === null) {
                // Salvata, ma non più leggibile (chiave ruotata): va reinserita.
                $errors[$field] = 'unreadable';
            }

            return $plain;
        }

        $errors[$field] = 'required';

        return null;
    }

    /** @param array<string,string> $errors */
    private function checkUser(array &$errors, string $field, string $value): void
    {
        if ($value === '') {
            $errors[$field] = 'required';
        } elseif (self::tooLong($value, self::FIELD_MAX)) {
            $errors[$field] = 'too_long';
        } elseif (self::hasControl($value)) {
            $errors[$field] = 'invalid';
        }
    }

    /** @param array<string,mixed> $input */
    private static function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * La password non si ripulisce (può avere spazi): vuota = «non indicata».
     *
     * @param array<string,mixed> $input
     */
    private static function password(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param mixed $value */
    private static function flag($value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'true';
    }

    private static function tooLong(string $value, int $max): bool
    {
        return mb_strlen($value) > $max;
    }

    private static function hasControl(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }
}
