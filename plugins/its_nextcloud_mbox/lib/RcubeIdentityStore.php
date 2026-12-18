<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Identità nel database di Roundcube, tramite `rcube_user`.
 *
 * Gira solo dentro Roundcube: è coperta dalla prova dal vivo (`tests/live/`).
 */
final class RcubeIdentityStore implements IdentityStore
{
    private \rcmail $rc;

    public function __construct(\rcmail $rc)
    {
        $this->rc = $rc;
    }

    public function create(string $name, string $email): ?int
    {
        $id = $this->rc->user->insert_identity(['name' => $name, 'email' => $email, 'standard' => 0]);

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    public function update(int $id, string $name, string $email): bool
    {
        // Esiste ancora, ed è dell'utente? L'utente può averla eliminata dalle Impostazioni.
        $exists = false;

        foreach ($this->rc->user->list_identities() as $identity) {
            if ((int) $identity['identity_id'] === $id) {
                $exists = true;
            }
        }

        if (!$exists) {
            return false;
        }

        return (bool) $this->rc->user->update_identity($id, ['name' => $name, 'email' => $email]);
    }

    public function delete(int $id): bool
    {
        return $this->rc->user->delete_identity($id) === true;
    }
}
