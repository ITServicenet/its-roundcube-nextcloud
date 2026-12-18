<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — normalizzazione e codifica dei percorsi remoti.
 *
 * Classe senza stato e senza dipendenze da Roundcube: è la parte più facile da
 * sbagliare e la più facile da testare, quindi vive separata.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Path
{
    private function __construct()
    {
    }

    /**
     * Normalizza un percorso relativo alla home dell'utente.
     *
     * Rifiuta invece di ripulire: un percorso con `..` è un tentativo di
     * traversal o un bug del chiamante, e in entrambi i casi silenziarlo
     * nasconde il problema. Nextcloud si difenderebbe da sé, ma non è una
     * difesa su cui appoggiarsi.
     *
     * @throws NcInvalidPathException
     */
    public static function normalize(string $path): string
    {
        if (strpos($path, "\0") !== false) {
            throw new NcInvalidPathException('Percorso con byte nullo.');
        }

        // I backslash non sono separatori validi lato Nextcloud: se arrivano,
        // qualcuno ha passato un percorso Windows.
        if (strpos($path, '\\') !== false) {
            throw new NcInvalidPathException('Percorso con backslash: ' . $path);
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            // Segmenti vuoti (slash doppi) e "." sono rumore innocuo.
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new NcInvalidPathException('Percorso con traversal: ' . $path);
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * Codifica un percorso per l'uso in un URL, preservando gli slash.
     *
     * rawurlencode e non urlencode: quest'ultimo codifica lo spazio come `+`,
     * che dentro un path è il carattere `+` letterale e non uno spazio. È
     * l'errore che rompe i file con lo spazio nel nome.
     *
     * @throws NcInvalidPathException
     */
    public static function encode(string $path): string
    {
        $normalized = self::normalize($path);

        if ($normalized === '') {
            return '';
        }

        return implode('/', array_map('rawurlencode', explode('/', $normalized)));
    }

    /**
     * Estrae il nome del file/cartella da un href WebDAV.
     *
     * Gli href nelle risposte 207 sono URL-encoded e possono essere assoluti o
     * relativi alla radice del server.
     */
    public static function basenameFromHref(string $href): string
    {
        $path = parse_url($href, PHP_URL_PATH);

        if (!is_string($path) || $path === '') {
            return '';
        }

        // rawurldecode e non urldecode, simmetrico a encode(): un `+` nell'href
        // è un `+` nel nome del file.
        return rawurldecode(basename(rtrim($path, '/')));
    }

    /**
     * Confronta due href WebDAV ignorando codifica, slash finale e host.
     *
     * Serve a riconoscere la collection stessa nella risposta a un PROPFIND
     * Depth:1, dove compare insieme ai figli. Confrontare il path decodificato
     * è più robusto che assumere che sia il primo elemento della lista.
     */
    public static function hrefMatches(string $hrefA, string $hrefB): bool
    {
        return self::hrefKey($hrefA) === self::hrefKey($hrefB);
    }

    /** Forma canonica di un href, per il confronto. */
    public static function hrefKey(string $href): string
    {
        $path = parse_url($href, PHP_URL_PATH);

        if (!is_string($path)) {
            $path = $href;
        }

        $decoded = rawurldecode($path);
        $trimmed = rtrim($decoded, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }

    /** Unisce segmenti di percorso normalizzando gli slash. */
    public static function join(string ...$parts): string
    {
        $clean = [];

        foreach ($parts as $part) {
            $part = trim($part, '/');

            if ($part !== '') {
                $clean[] = $part;
            }
        }

        return implode('/', $clean);
    }

    /** Cartella contenitrice di un percorso, stringa vuota se è in radice. */
    public static function parent(string $path): string
    {
        $normalized = self::normalize($path);
        $pos = strrpos($normalized, '/');

        return $pos === false ? '' : substr($normalized, 0, $pos);
    }

    /**
     * Rende un nome utilizzabile come nome di file.
     *
     * Usato per derivare il nome dell'oggetto CalDAV/CardDAV dall'UID di un
     * evento o di un contatto (EventWriter, ContactCard). Il valore restituito
     * NON sostituisce l'UID dentro l'ICS o la vCard: quello resta letterale, ed è
     * il vincolo su cui poggia tutta la correlazione iTip.
     *
     * L'UID arriva da un messaggio o da un client di terzi, quindi può contenere
     * qualunque cosa. Invariante garantita: nessun separatore di percorso,
     * nessuna sequenza di punti, nessun punto o trattino iniziale.
     */
    public static function slugForFilename(string $value, int $maxLength = 120): string
    {
        $slug = preg_replace('/[^A-Za-z0-9._-]+/', '-', $value) ?? '';
        $slug = preg_replace('/\.{2,}/', '.', $slug) ?? '';
        $slug = trim($slug, '-.');

        if ($slug === '') {
            $slug = 'item';
        }

        if (strlen($slug) > $maxLength) {
            // Tronca ma mantiene l'unicità con un hash del valore completo.
            $slug = substr($slug, 0, $maxLength - 9) . '-' . substr(sha1($value), 0, 8);
        }

        return $slug;
    }
}
