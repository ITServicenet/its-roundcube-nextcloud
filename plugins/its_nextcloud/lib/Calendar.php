<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — una collection calendario CalDAV.
 *
 * Solo il parsing della risposta PROPFIND: il resto del value object (id,
 * scrivibilità, etichetta, (de)serializzazione) è in DavCollection, condiviso
 * con AddressBook.
 *
 * Le proprietà usate sono quelle che Nextcloud espone DAVVERO: verificate con un
 * `PROPFIND <d:propname/>` su istanza reale, non dedotte dalla documentazione.
 * In particolare `d:current-user-privileges` risponde 404 e la scrivibilità va
 * ricavata da `d:acl`.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Calendar extends DavCollection
{
    public const NS_CALDAV = 'urn:ietf:params:xml:ns:caldav';

    /**
     * Costruisce un Calendar da un elemento di risposta PROPFIND.
     *
     * @param array  $item          elemento di Response::multiStatus()
     * @param string $principalHref principal dell'utente corrente
     *
     * @return self|null null se non è un calendario utilizzabile
     */
    public static function fromMultiStatusItem(array $item, string $principalHref): ?self
    {
        $href = (string) $item['href'];

        if ($href === '') {
            return null;
        }

        $isCalendar    = false;
        $isSubscribed  = false;
        $acceptsEvents = null;   // null = proprietà assente
        $displayName   = '';
        $ownerHref     = '';
        $ownerName     = '';
        $ctag          = '';
        $writable      = false;

        foreach ($item['props'] as $prop) {
            $dav = $prop->children(self::NS_DAV);

            if (isset($dav->resourcetype)) {
                // Le sottoespressioni vanno assegnate: isset() non accetta il
                // risultato di una chiamata di metodo, ed è un fatal a
                // compile-time, non un warning.
                $caldavType = $dav->resourcetype->children(self::NS_CALDAV);
                $csType     = $dav->resourcetype->children(self::NS_CS);

                if (isset($caldavType->calendar)) {
                    $isCalendar = true;
                }

                // Le sottoscrizioni a ICS remoti sono calendari a tutti gli
                // effetti ma non scrivibili: escluderle qui evita di offrirle
                // come destinazione.
                if (isset($csType->subscribed)) {
                    $isSubscribed = true;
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

            $cal = $prop->children(self::NS_CALDAV);

            if (isset($cal->{'supported-calendar-component-set'})) {
                $acceptsEvents = false;

                foreach ($cal->{'supported-calendar-component-set'}->comp as $comp) {
                    // `attributes('')` è OBBLIGATORIO: il namespace impostato da
                    // children() resta attivo sui discendenti, quindi
                    // `$comp['name']` cercherebbe un attributo NEL namespace
                    // CalDAV, mentre `name="VEVENT"` è senza prefisso. Senza
                    // questo si legge una stringa vuota — senza errore — e ogni
                    // calendario risulta non idoneo agli eventi.
                    if ((string) $comp->attributes('')['name'] === 'VEVENT') {
                        $acceptsEvents = true;
                        break;
                    }
                }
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

        if (!$isCalendar || $isSubscribed) {
            return null;
        }

        // Proprietà assente = il server non la dichiara: si assume che accetti
        // eventi, perché rifiutare un calendario valido è peggio che offrirne
        // uno che poi rifiuta la scrittura.
        if ($acceptsEvents === false) {
            return null;
        }

        $shared = $ownerHref !== '' && !Path::hrefMatches($ownerHref, $principalHref);

        return new self($href, $displayName, $ownerHref, $ownerName, $writable, $shared, $ctag);
    }
}
