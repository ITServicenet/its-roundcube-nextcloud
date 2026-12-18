<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_files — costruzione del payload per il selettore file.
 *
 * Prende le voci grezze di WebDavClient e le porta nella forma che consuma la
 * UI. La formattazione di date e dimensioni arriva da callable iniettate, così
 * la classe resta verificabile senza avviare Roundcube.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Files;

use ITS\Nextcloud\Path;

final class Picker
{
    /** Modalità: si scelgono file da allegare. */
    public const MODE_ATTACH = 'attach';

    /** Modalità: si scegle una cartella di destinazione. */
    public const MODE_SAVE = 'save';

    /**
     * Cartella contenitrice in forma leggibile.
     *
     * Per una voce in radice non c'è un percorso da mostrare: si usa il nome
     * della radice, perché una posizione vuota si legge come "non si sa dove".
     */
    public static function locationText(string $path, string $rootLabel): string
    {
        $parent = Path::parent($path);

        return $parent === '' ? $rootLabel : $parent;
    }

    /**
     * Costruisce le briciole di pane per un percorso.
     *
     * Il primo elemento è sempre la radice, con `path` vuoto. Nessun troncamento
     * lato server: quando la catena è lunga è la UI a decidere come comprimerla,
     * perché dipende dalla larghezza disponibile.
     *
     * @return array<int,array{name:string,path:string,is_root:bool}>
     */
    public static function breadcrumbs(string $dir, string $rootLabel = 'Nextcloud'): array
    {
        $crumbs = [[
            'name'    => $rootLabel,
            'path'    => '',
            'is_root' => true,
        ]];

        $normalized = Path::normalize($dir);

        if ($normalized === '') {
            return $crumbs;
        }

        $accumulated = '';

        foreach (explode('/', $normalized) as $segment) {
            $accumulated = Path::join($accumulated, $segment);

            $crumbs[] = [
                'name'    => $segment,
                'path'    => $accumulated,
                'is_root' => false,
            ];
        }

        return $crumbs;
    }

    /**
     * Porta le voci di WebDavClient nella forma consumata dalla UI.
     *
     * @param array    $entries    voci da WebDavClient::listFolder() o search()
     * @param string   $mode       MODE_ATTACH o MODE_SAVE
     * @param int      $maxBytes   0 = nessun limite
     * @param callable $formatDate fn(int $timestamp): string
     * @param callable $formatSize fn(int $bytes): string
     * @param string   $rootLabel  nome della radice, per la posizione mostrata
     *                             accanto ai risultati di una ricerca
     */
    public static function formatEntries(
        array $entries,
        string $mode,
        int $maxBytes,
        callable $formatDate,
        callable $formatSize,
        string $rootLabel = ''
    ): array {
        $out = [];

        foreach ($entries as $entry) {
            // In modalità "salva" i file NON si nascondono, benché non siano
            // destinazioni: nasconderli faceva apparire "cartella vuota" una
            // cartella piena di documenti, e vedere cosa c'è già dentro è
            // proprio l'informazione che serve mentre si sceglie dove
            // archiviare. Restano non selezionabili, e la UI li mostra spenti.
            $tooLarge = !$entry['is_dir'] && $maxBytes > 0 && (int) $entry['size'] > $maxBytes;

            $out[] = [
                'name'      => $entry['name'],
                'path'      => $entry['path'],
                'is_dir'    => (bool) $entry['is_dir'],
                'mime'      => $entry['mime'],
                'size'      => (int) $entry['size'],
                'size_text' => $entry['is_dir'] ? '' : $formatSize((int) $entry['size']),
                'date_text' => $entry['modified'] > 0 ? $formatDate((int) $entry['modified']) : '',
                'writable'  => (bool) $entry['writable'],

                // Spuntabile. In modalità allega lo sono anche le CARTELLE,
                // perché condividerle con un link è legittimo; in save solo le
                // cartelle scrivibili, che sono la destinazione.
                'selectable' => $mode === self::MODE_ATTACH
                    ? !$tooLarge
                    : ($entry['is_dir'] && (bool) $entry['writable']),

                // Allegabile è cosa diversa da spuntabile: una cartella si
                // condivide come link ma non si allega a un messaggio. Tenere i
                // due concetti separati è ciò che permette di selezionarla senza
                // promettere un allegato che non può esistere.
                'attachable' => $mode === self::MODE_ATTACH && !$entry['is_dir'] && !$tooLarge,

                // Segnalato come troppo grande: la voce resta visibile, perché
                // sparire senza spiegazione è peggio che comparire disabilitata.
                'too_large'  => $tooLarge,
                'css_class'  => self::cssClass($entry),

                // Cartella che contiene la voce. Navigando è sempre quella
                // corrente e la UI la ignora; fra i risultati di una ricerca è
                // l'unica cosa che distingue due file con lo stesso nome.
                'location'      => Path::parent($entry['path']),
                'location_text' => self::locationText($entry['path'], $rootLabel),
            ];
        }

        return $out;
    }

    /**
     * Classe CSS per l'icona, derivata dal mime.
     *
     * Riusa la convenzione di Roundcube (`rcube_utils::file2class`) invece di
     * inventare un set di icone: così le icone della skin valgono anche qui.
     */
    private static function cssClass(array $entry): string
    {
        if ($entry['is_dir']) {
            return 'folder';
        }

        $mime = (string) $entry['mime'];
        $slash = strpos($mime, '/');

        if ($slash === false) {
            return 'file';
        }

        $primary = preg_replace('/[^a-z0-9]/', '', strtolower(substr($mime, 0, $slash))) ?? '';
        $sub     = preg_replace('/[^a-z0-9]/', '', strtolower(substr($mime, $slash + 1))) ?? '';

        return trim('file ' . $primary . ' ' . $primary . $sub);
    }

    /**
     * Nome file sicuro per un allegato in arrivo da Nextcloud.
     *
     * Il nome viene da un sistema esterno e finisce in un header MIME e in un
     * nome file su disco: si tolgono i separatori di percorso e i caratteri di
     * controllo. Non è una sanitizzazione HTML — quella spetta all'output.
     */
    public static function safeFilename(string $name, string $fallback = 'allegato'): string
    {
        // Caratteri di controllo e byte nulli via per primi: un NUL a metà
        // stringa troncherebbe il nome nelle chiamate di sistema.
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        // I backslash diventano separatori così che basename() prenda anche i
        // percorsi in stile Windows, che arrivano dai client di posta.
        $name = str_replace('\\', '/', $name);

        // basename() e non una rimozione dei separatori: se arriva un percorso,
        // il nome che vogliamo è l'ultimo segmento. Concatenare i segmenti
        // produrrebbe nomi come "etcpasswd" da "../../etc/passwd".
        $name = basename($name);

        $name = trim($name);

        // I punti iniziali fanno un file nascosto su Unix, e "." / ".." sono
        // nomi riservati: si tolgono.
        $name = ltrim($name, '.');
        $name = trim($name);

        if ($name === '') {
            return $fallback;
        }

        // I filesystem si fermano a 255 byte: si tronca lo stem conservando
        // l'estensione, che è ciò che determina come il destinatario apre il file.
        if (strlen($name) > 200) {
            $dot       = strrpos($name, '.');
            $extension = $dot !== false && strlen($name) - $dot <= 12 ? substr($name, $dot) : '';
            $name      = substr($name, 0, 200 - strlen($extension)) . $extension;
        }

        return $name;
    }
}
