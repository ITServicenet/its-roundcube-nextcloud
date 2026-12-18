<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — lettura delle ACL WebDAV.
 *
 * Logica di puro DAV, condivisa fra calendari (CalDAV) e rubriche (CardDAV):
 * la scrivibilità di una collection si ricava allo stesso modo in entrambi i
 * casi, e duplicarla significherebbe correggere due volte gli stessi errori.
 *
 * Nasce da un vincolo misurato su Nextcloud 32: `d:current-user-privileges`
 * risponde 404, quindi la scrivibilità va dedotta da `d:acl`.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class DavAcl
{
    public const NS_DAV = 'DAV:';

    /**
     * Ricava la scrivibilità di una collection dall'ACL.
     *
     * Si cercano le ACE il cui principal è ESATTAMENTE quello dell'utente e si
     * guarda se fra i privilegi concessi c'è `write` o `write-content`.
     *
     * Due precisazioni, entrambe verificate sulle ACE reali:
     *
     *   - **il confronto sul principal deve essere esatto.** I principal delegati
     *     sono `<principal>/calendar-proxy-read` e `/calendar-proxy-write`, cioè
     *     href distinti: il confronto esatto li esclude già. Con un confronto
     *     "contiene", ogni collection condivisa in sola lettura risulterebbe
     *     scrivibile, perché fra le sue ACE c'è sempre un `grant write` per il
     *     proxy del proprietario.
     *   - **`write-properties` non è scrittura di contenuto.** È il privilegio
     *     che Nextcloud concede sulle collection condivise in sola lettura:
     *     accettarlo le offrirebbe come destinazioni valide, che poi rifiutano
     *     la scrittura.
     */
    public static function isWritable(\SimpleXMLElement $acl, string $principalHref): bool
    {
        $wanted = Path::hrefKey($principalHref);

        foreach ($acl->children(self::NS_DAV)->ace as $ace) {
            $aceDav = $ace->children(self::NS_DAV);

            if (!isset($aceDav->principal->href)) {
                continue;
            }

            if (Path::hrefKey((string) $aceDav->principal->href) !== $wanted) {
                continue;
            }

            if (!isset($aceDav->grant)) {
                continue;
            }

            foreach ($aceDav->grant->privilege as $privilege) {
                $granted = $privilege->children(self::NS_DAV);

                if (isset($granted->write) || isset($granted->{'write-content'})) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Estrae un href annidato in una proprietà di una risposta PROPFIND.
     *
     * Serve per `current-user-principal` (DAV:), `calendar-home-set` (CalDAV) e
     * `addressbook-home-set` (CardDAV): in tutti i casi il valore è un
     * `<d:href>` **nel namespace DAV**, anche quando la proprietà che lo
     * contiene appartiene a un altro namespace.
     *
     * Il passaggio esplicito a NS_DAV per il figlio è OBBLIGATORIO: il namespace
     * impostato da `children()` resta attivo sui discendenti, quindi cercare
     * `->href` dentro un contesto CardDAV non trova nulla — e non trovarlo non
     * produce alcun errore, solo un risultato vuoto.
     *
     * @param array<int,array{href:string,props:\SimpleXMLElement[]}> $items
     *
     * @return string stringa vuota se la proprietà non è presente
     */
    public static function hrefFromProperty(array $items, string $namespace, string $property): string
    {
        foreach ($items as $item) {
            foreach ($item['props'] as $prop) {
                $container = $prop->children($namespace);

                if (!isset($container->{$property})) {
                    continue;
                }

                $href = $container->{$property}->children(self::NS_DAV)->href;

                if (isset($href)) {
                    return trim((string) $href);
                }
            }
        }

        return '';
    }
}
