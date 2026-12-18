<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Tiene allineate le caselle aggiunte e le loro identità di Roundcube.
 *
 * - aggiunta o modifica di una casella: l'identità si crea, o si aggiorna se esiste ancora;
 * - eliminazione: si elimina SOLO l'identità creata per quella casella.
 *
 * Il collegamento è l'identificativo dell'identità salvato nella casella (`identity_id`): le
 * identità create dall'utente non si toccano mai. Se l'utente ha eliminato a mano l'identità di
 * una casella, la prossima modifica della casella la ricrea.
 */
final class IdentitySync
{
    private AccountStore $accounts;
    private IdentityStore $identities;

    public function __construct(AccountStore $accounts, IdentityStore $identities)
    {
        $this->accounts   = $accounts;
        $this->identities = $identities;
    }

    /** Crea o aggiorna l'identità di una casella. @return int|null identificativo, null se non si è potuta creare */
    public function sync(string $accountId): ?int
    {
        $record = $this->accounts->find($accountId);

        if ($record === null) {
            return null;
        }

        $name  = (string) ($record['name'] ?? '') !== '' ? (string) $record['name'] : (string) $record['label'];
        $email = (string) ($record['email'] ?? '');
        $id    = isset($record['identity_id']) && is_numeric($record['identity_id']) ? (int) $record['identity_id'] : null;

        if ($id !== null && $this->identities->update($id, $name, $email)) {
            return $id;
        }

        $created = $this->identities->create($name, $email);
        $this->accounts->setIdentityId($accountId, $created);

        return $created;
    }

    /** Elimina l'identità creata per una casella (da chiamare PRIMA di eliminare la casella). */
    public function remove(string $accountId): void
    {
        $record = $this->accounts->find($accountId);

        if ($record !== null && isset($record['identity_id']) && is_numeric($record['identity_id'])) {
            $this->identities->delete((int) $record['identity_id']);
        }
    }
}
