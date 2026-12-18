<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

declare(strict_types=1);

namespace ITS\Mbox;

/**
 * Le identità di Roundcube create per le caselle aggiunte.
 *
 * Una casella aggiunta ha un'identità sua (nome e indirizzo e-mail del modulo), così nel comporre
 * si può scegliere come mittente. Le identità sono dell'utente principale; il plugin tocca SOLO
 * quelle che ha creato, riconosciute dall'identificativo salvato nella casella: mai quelle
 * create dall'utente.
 *
 * Interfaccia, per provare la logica senza Roundcube.
 */
interface IdentityStore
{
    /** @return int|null identificativo dell'identità creata, null se non si è potuta creare */
    public function create(string $name, string $email): ?int;

    /** @return bool true se l'identità esiste ed è stata aggiornata */
    public function update(int $id, string $name, string $email): bool;

    /** Elimina l'identità. @return bool false se non esiste o è l'ultima rimasta */
    public function delete(int $id): bool;
}
