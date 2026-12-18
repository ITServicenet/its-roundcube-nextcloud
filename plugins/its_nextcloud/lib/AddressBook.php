<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — una collection rubrica CardDAV.
 *
 * Solo il parsing della risposta PROPFIND: il resto del value object (id,
 * scrivibilità, etichetta, (de)serializzazione) è in DavCollection, condiviso
 * con Calendar.
 *
 * Le proprietà usate sono quelle che Nextcloud espone davvero. Valgono le stesse
 * trappole misurate sui calendari, e per gli stessi motivi:
 *
 *   - `d:current-user-privileges` risponde 404: la scrivibilità viene da `d:acl`
 *     (vedi DavAcl);
 *   - `addressbook-home-set` è nel namespace CardDAV ma contiene un `<d:href>`,
 *     quindi il passaggio di namespace è obbligatorio.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class AddressBook extends DavCollection
{
    public const NS_CARDDAV = 'urn:ietf:params:xml:ns:carddav';

    /**
     * Costruisce una AddressBook da un elemento di risposta PROPFIND.
     *
     * @param array  $item          elemento di Response::multiStatus()
     * @param string $principalHref principal dell'utente corrente
     *
     * @return self|null null se non è una rubrica
     */
    public static function fromMultiStatusItem(array $item, string $principalHref): ?self
    {
        $href = (string) $item['href'];

        if ($href === '') {
            return null;
        }

        $isAddressBook = false;
        $displayName   = '';
        $ownerHref     = '';
        $ownerName     = '';
        $ctag          = '';
        $writable      = false;

        foreach ($item['props'] as $prop) {
            $dav = $prop->children(self::NS_DAV);

            if (isset($dav->resourcetype)) {
                // La sottoespressione va assegnata: isset() non accetta il
                // risultato di una chiamata di metodo, ed è un errore a
                // compile-time, non un avviso.
                $cardType = $dav->resourcetype->children(self::NS_CARDDAV);

                if (isset($cardType->addressbook)) {
                    $isAddressBook = true;
                }
            }

            if (isset($dav->displayname)) {
                $displayName = trim((string) $dav->displayname);
            }

            if (isset($dav->owner->href)) {
                $ownerHref = trim((string) $dav->owner->href);
            }

            if (isset($dav->acl)) {
                $writable = DavAcl::isWritable($dav->acl, $principalHref);
            }

            foreach ([self::NS_NC_ORG, self::NS_NC_COM] as $ncNamespace) {
                $nc = $prop->children($ncNamespace);

                if (isset($nc->{'owner-displayname'})) {
                    $ownerName = trim((string) $nc->{'owner-displayname'});
                    break;
                }
            }

            $cs = $prop->children(self::NS_CS);

            if (isset($cs->getctag)) {
                $ctag = trim((string) $cs->getctag);
            }
        }

        if (!$isAddressBook) {
            return null;
        }

        $shared = $ownerHref !== '' && !Path::hrefMatches($ownerHref, $principalHref);

        return new self($href, $displayName, $ownerHref, $ownerName, $writable, $shared, $ctag);
    }
}
