<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — base comune a una collection DAV (calendario o rubrica).
 *
 * `Calendar` e `AddressBook` sono lo stesso value object — proprietà, id
 * stabile, scrivibilità, etichetta condivisa, (de)serializzazione — applicato a
 * due tipi di collection CalDAV/CardDAV. Solo `fromMultiStatusItem()` differisce
 * davvero: quale `resourcetype` cercare e quali proprietà specifiche leggere
 * (VEVENT per i calendari, nessun equivalente per le rubriche). Il resto era
 * duplicato riga per riga fra i due file; qui sta una volta sola.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

abstract class DavCollection
{
    public const NS_DAV = 'DAV:';
    public const NS_CS  = 'http://calendarserver.org/ns/';

    /**
     * Namespace Nextcloud, in entrambe le forme in circolazione.
     *
     * Le risposte DAV dell'istanza di collaudo dichiarano il prefisso `nc` come
     * `http://nextcloud.org/ns`, mentre altre proprietà Nextcloud usano `.com`.
     * Su quell'istanza `owner-displayname` risponde 404, quindi non è possibile
     * osservare quale delle due userebbe: si interrogano entrambe, perché
     * sceglierne una a caso significherebbe perdere il nome del proprietario
     * senza alcun segnale d'errore.
     */
    public const NS_NC_ORG = 'http://nextcloud.org/ns';
    public const NS_NC_COM = 'http://nextcloud.com/ns';

    protected string $href;
    protected string $displayName;
    protected string $ownerHref;
    protected string $ownerName;
    protected bool $writable;
    protected bool $shared;
    protected string $ctag;

    public function __construct(
        string $href,
        string $displayName,
        string $ownerHref,
        string $ownerName,
        bool $writable,
        bool $shared,
        string $ctag = ''
    ) {
        $this->href        = $href;
        $this->displayName = $displayName;
        $this->ownerHref   = $ownerHref;
        $this->ownerName   = $ownerName;
        $this->writable    = $writable;
        $this->shared      = $shared;
        $this->ctag        = $ctag;
    }

    /**
     * Costruisce l'istanza da un elemento di risposta PROPFIND.
     *
     * @param array  $item          elemento di Response::multiStatus()
     * @param string $principalHref principal dell'utente corrente
     *
     * @return static|null null se l'elemento non è del tipo cercato
     */
    abstract public static function fromMultiStatusItem(array $item, string $principalHref): ?self;

    public function href(): string
    {
        return $this->href;
    }

    /** Identificativo stabile e opaco, usato nella select della UI. */
    public function id(): string
    {
        return substr(sha1($this->href), 0, 16);
    }

    public function displayName(): string
    {
        // Senza displayname si ricade sull'ultimo segmento dell'href: meglio un
        // nome tecnico che una voce vuota nella select.
        return $this->displayName !== ''
            ? $this->displayName
            : rawurldecode(basename(rtrim($this->href, '/')));
    }

    public function ownerName(): string
    {
        return $this->ownerName !== ''
            ? $this->ownerName
            : rawurldecode(basename(rtrim($this->ownerHref, '/')));
    }

    public function isWritable(): bool
    {
        return $this->writable;
    }

    public function isShared(): bool
    {
        return $this->shared;
    }

    public function ctag(): string
    {
        return $this->ctag;
    }

    /**
     * Etichetta per la UI.
     *
     * Sui condivisi il proprietario va reso esplicito: scrivere nel calendario o
     * nella rubrica di qualcun altro senza saperlo è il tipo di errore che
     * l'utente scopre dopo. Nextcloud aggiunge già il nome fra parentesi nel
     * displayname, quindi non lo si duplica.
     */
    public function label(): string
    {
        $name = $this->displayName();

        if (!$this->shared) {
            return $name;
        }

        $owner = $this->ownerName();

        if ($owner === '' || stripos($name, $owner) !== false) {
            return $name;
        }

        return sprintf('%s (%s)', $name, $owner);
    }

    /** Forma serializzabile, per la cache di sessione e per la UI. */
    public function toArray(): array
    {
        return [
            'id'       => $this->id(),
            'href'     => $this->href,
            'name'     => $this->displayName(),
            'label'    => $this->label(),
            'owner'    => $this->ownerName(),
            'writable' => $this->writable,
            'shared'   => $this->shared,
            'ctag'     => $this->ctag,
        ];
    }

    /** Ricostruisce da toArray(). */
    public static function fromArray(array $data): static
    {
        return new static(
            (string) ($data['href'] ?? ''),
            (string) ($data['name'] ?? ''),
            '',
            (string) ($data['owner'] ?? ''),
            (bool) ($data['writable'] ?? false),
            (bool) ($data['shared'] ?? false),
            (string) ($data['ctag'] ?? '')
        );
    }
}
