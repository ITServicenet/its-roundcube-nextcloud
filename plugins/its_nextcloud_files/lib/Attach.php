<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_files — trasferimenti fra Nextcloud e i messaggi.
 *
 * Due direzioni:
 *   Nextcloud -> allegato in composizione   fromNextcloud()
 *   allegato ricevuto -> Nextcloud          toNextcloud()
 *
 * Entrambe passano da un file temporaneo e mai dalla memoria: un allegato da
 * 200 MB caricato in una stringa PHP esaurisce il memory_limit del processo.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Files;

use ITS\Nextcloud\Client;
use ITS\Nextcloud\NcConflictException;
use ITS\Nextcloud\NcException;
use ITS\Nextcloud\NcQuotaException;
use ITS\Nextcloud\Path;

final class Attach
{
    private Client $client;

    /** \rcmail */
    private $rcmail;

    public function __construct(Client $client, $rcmail)
    {
        $this->client = $client;
        $this->rcmail = $rcmail;
    }

    /**
     * Scarica un file da Nextcloud e lo aggiunge agli allegati della bozza.
     *
     * @param string $path      percorso relativo alla home Nextcloud
     * @param string $composeId identificativo della bozza in sessione
     *
     * @return array l'allegato registrato in sessione
     * @throws NcException|NcQuotaException
     */
    public function fromNextcloud(string $path, string $composeId): array
    {
        $path = Path::normalize($path);

        if ($path === '') {
            throw new NcException('Percorso del file mancante.');
        }

        $webdav  = $this->client->webdav();
        $maxSize = $this->client->config()->maxAttachBytes();

        // La dimensione si controlla PRIMA di scaricare: iniziare un download
        // da 200 MB per poi scartarlo spreca banda e tempo dell'utente.
        $remoteSize = $this->client->run(static fn () => $webdav->size($path));

        if ($maxSize > 0 && $remoteSize !== null && $remoteSize > $maxSize) {
            throw new NcQuotaException(sprintf(
                'Il file supera il limite per gli allegati (%s > %s).',
                $this->formatBytes($remoteSize),
                $this->formatBytes($maxSize)
            ));
        }

        $filename = Picker::safeFilename(basename($path));
        $tempPath = \rcube_utils::temp_filename('itsnc');

        $handle = fopen($tempPath, 'w+b');

        if ($handle === false) {
            throw new NcException('Impossibile creare il file temporaneo.');
        }

        try {
            $this->client->run(static function () use ($webdav, $path, $handle): void {
                $webdav->download($path, $handle);
            });
        } catch (NcException $e) {
            fclose($handle);
            @unlink($tempPath);

            throw $e;
        }

        fclose($handle);

        $size = (int) @filesize($tempPath);

        // Il limite va ricontrollato sul file scaricato: getcontentlength può
        // mancare o mentire, e a questo punto la dimensione vera la conosciamo.
        if ($maxSize > 0 && $size > $maxSize) {
            @unlink($tempPath);

            throw new NcQuotaException(sprintf(
                'Il file supera il limite per gli allegati (%s > %s).',
                $this->formatBytes($size),
                $this->formatBytes($maxSize)
            ));
        }

        $mimetype = $this->detectMimetype($tempPath, $filename);

        try {
            return self::register($this->rcmail, [
                'path'     => $tempPath,
                'name'     => $filename,
                'size'     => $size,
                'mimetype' => $mimetype,
            ], $composeId);
        } catch (NcException $e) {
            @unlink($tempPath);

            throw $e;
        }
    }

    /**
     * Registra un file già salvato come allegato della bozza.
     *
     * Sta qui, e non dentro fromNextcloud(), per due motivi: è la parte che cambia
     * fra le versioni di Roundcube, e così si prova senza WebDAV.
     *
     * `attachment_save` e NON `attachment_upload`.
     *
     * I due hook non sono equivalenti: `attachment_upload` è per i file
     * arrivati in $_FILES e usa move_uploaded_file(), che per progetto
     * accetta solo file effettivamente caricati via POST HTTP. Su un file
     * temporaneo creato da noi restituisce false senza spiegazioni, e
     * l'allegato viene rifiutato.
     *
     * `attachment_save` è la via per i contenuti generati server-side: è
     * quella che Roundcube usa lei stessa per "allega da un altro
     * messaggio". Accetta `path` oppure `data`, assegna l'id e registra il
     * file per la pulizia di sessione.
     *
     * **Due modi di registrare, perché Roundcube 1.7 ha cambiato dove stanno gli allegati.**
     *
     *   - 1.7: i metadati degli upload stanno in una tabella SQL (`uploads`), e
     *     `rcmail::insert_uploaded_file()` esegue l'hook e li scrive. Scrivere nella
     *     sessione, come sotto, non basta: la lista del compose
     *     (`list_uploaded_files()`) legge dalla tabella e l'allegato non comparirebbe.
     *   - 1.6: nessuna tabella; si esegue l'hook e si aggiunge l'allegato a
     *     `compose_data_<id>.attachments` nella sessione, come `save_attachment()`.
     *
     * Si distinguono dal metodo, non dal numero di versione: `insert_uploaded_file`
     * esiste in 1.7.5 e non in 1.6.20 (verificato).
     *
     * @param \rcmail $rcmail
     * @param array{path:string,name:string,size:int,mimetype:string} $file
     *
     * @return array l'allegato registrato (con `id`)
     * @throws NcException se Roundcube rifiuta l'allegato
     */
    public static function register($rcmail, array $file, string $composeId): array
    {
        $attachment = $file + ['group' => $composeId];

        if (method_exists($rcmail, 'insert_uploaded_file')) {
            if (!$rcmail->insert_uploaded_file($attachment, 'attachment_save')) {
                throw new NcException(
                    !empty($attachment['error'])
                        ? (string) $attachment['error']
                        : 'Roundcube ha rifiutato l\'allegato.'
                );
            }

            unset($attachment['status'], $attachment['abort']);

            return $attachment;
        }

        $attachment = $rcmail->plugins->exec_hook('attachment_save', $attachment);

        if (empty($attachment['status']) || !empty($attachment['abort'])) {
            throw new NcException(
                !empty($attachment['error'])
                    ? (string) $attachment['error']
                    : 'Roundcube ha rifiutato l\'allegato.'
            );
        }

        unset($attachment['status'], $attachment['abort']);

        $rcmail->session->append('compose_data_' . $composeId . '.attachments', $attachment['id'], $attachment);

        return $attachment;
    }

    /**
     * Salva un allegato ricevuto su Nextcloud.
     *
     * @param \rcube_message $message   messaggio di origine
     * @param string         $mimeId    id della parte MIME
     * @param string         $dir       cartella di destinazione, relativa alla home
     * @param string|null    $filename  nome scelto nel selettore; null = quello
     *                                  dell'allegato. Senza estensione, eredita
     *                                  quella dell'originale (keepExtension)
     * @param string         $onConflict 'fail' | 'rename' | 'overwrite'
     *
     * @return array{path:string,name:string,size:int,renamed:bool}
     * @throws NcException|NcConflictException|NcQuotaException
     */
    public function toNextcloud(
        $message,
        string $mimeId,
        string $dir,
        ?string $filename = null,
        string $onConflict = 'fail'
    ): array {
        $part = $message->mime_parts[$mimeId] ?? null;

        if ($part === null) {
            throw new NcException('Allegato inesistente nel messaggio.');
        }

        $original = (string) ($part->filename ?: 'allegato');

        $name = Picker::safeFilename(
            $filename !== null && trim($filename) !== ''
                ? self::keepExtension($filename, $original)
                : $original
        );

        $dir      = Path::normalize($dir);
        $webdav   = $this->client->webdav();
        $tempPath = \rcube_utils::temp_filename('itsnc');
        $handle   = fopen($tempPath, 'w+b');

        if ($handle === false) {
            throw new NcException('Impossibile creare il file temporaneo.');
        }

        // get_part_content con un file pointer scrive in streaming: è il motivo
        // per cui non si usa get_part_body(), che restituisce una stringa.
        $message->get_part_content($mimeId, $handle, true);

        $size = (int) @filesize($tempPath);

        if ($size === 0) {
            fclose($handle);
            @unlink($tempPath);

            throw new NcException('L\'allegato risulta vuoto.');
        }

        rewind($handle);

        try {
            $target  = Path::join($dir, $name);
            $renamed = false;

            if ($onConflict === 'rename') {
                $available = $this->client->run(static fn () => $webdav->availableName($dir, $name));

                if ($available !== $name) {
                    $renamed = true;
                    $name    = $available;
                    $target  = Path::join($dir, $name);
                }
            }

            $overwrite = $onConflict === 'overwrite';

            // La cartella di destinazione può non esistere ancora: upload() la
            // crea e ritenta una volta sola.
            $this->client->run(static function () use ($webdav, $target, $handle, $overwrite, $size): void {
                rewind($handle);
                $webdav->upload($target, $handle, $overwrite, $size);
            });

            return [
                'path'    => $target,
                'name'    => $name,
                'size'    => $size,
                'renamed' => $renamed,
            ];
        } finally {
            // Sempre, anche in caso di eccezione: il temporaneo non deve
            // restare a occupare il disco.
            if (is_resource($handle)) {
                fclose($handle);
            }

            @unlink($tempPath);
        }
    }

    /**
     * Conserva l'estensione dell'allegato se il nome scelto non ne ha una.
     *
     * Rinominando si scrive "offerta Rossi" e non "offerta Rossi.pdf": è
     * naturale, e lo è anche selezionare tutto il campo e riscriverlo da zero.
     * Senza estensione il file arriva su Nextcloud senza icona, senza anteprima
     * e senza applicazione associata — un file rotto, per un errore di
     * distrazione. Si rimette quella dell'originale.
     *
     * Chi vuole DAVVERO cambiarla la scrive, e allora vince la sua: la regola
     * interviene solo quando il nome scelto non ha alcuna estensione.
     *
     * `$typed` arriva dal client: la sanificazione resta a valle, in
     * safeFilename(). Qui si guardano solo i punti.
     */
    public static function keepExtension(string $typed, string $original): string
    {
        $typed = trim($typed);

        if ($typed === '') {
            return $original;
        }

        if (self::extensionOf($typed) !== '') {
            return $typed;
        }

        return $typed . self::extensionOf($original);
    }

    /**
     * Estensione col punto, '' se il nome non ne ha una riconoscibile.
     *
     * Serve almeno una LETTERA: "verbale del 4.11" e "nota.2" finiscono con un
     * punto e delle cifre, ma quella non è un'estensione — è una data o un
     * numero. Trattarla come tale lascerebbe il file senza la sua, che è
     * proprio il caso che questa regola deve impedire.
     *
     * Il limite di 12 caratteri punto compreso è quello di safeFilename(), così
     * i due non si contraddicono.
     */
    private static function extensionOf(string $name): string
    {
        $dot = strrpos($name, '.');

        if ($dot === false || $dot === 0) {
            return '';
        }

        $extension = substr($name, $dot);

        return strlen($extension) <= 12
            && preg_match('/^\.[A-Za-z0-9]+$/', $extension) === 1
            && preg_match('/[A-Za-z]/', $extension) === 1
                ? $extension
                : '';
    }

    /**
     * Normalizza una voce di $_FILES nella forma "un elemento per file".
     *
     * PHP struttura i campi multipli come array PARALLELI
     * (`name[]`, `tmp_name[]`, `size[]`, `error[]`) invece di un array di
     * strutture: iterarli assumendo la seconda forma è l'errore classico, e
     * produce indici sfalsati fra nome e contenuto.
     *
     * Gestisce anche il caso a file singolo, dove i campi sono scalari.
     *
     * @param array         $entry     $_FILES['<campo>']
     * @param callable|null $isUploaded iniettabile per i test; in produzione
     *                                  è is_uploaded_file()
     *
     * @return array<int,array{name:string,tmp_name:string,size:int}>
     */
    public static function normalizeUploads(array $entry, ?callable $isUploaded = null): array
    {
        if (!isset($entry['name'], $entry['tmp_name'])) {
            return [];
        }

        // Senza questo controllo un `tmp_name` arbitrario farebbe leggere un
        // file qualunque del server. In produzione è is_uploaded_file().
        $isUploaded = $isUploaded ?? static fn (string $path): bool => is_uploaded_file($path);

        $names = is_array($entry['name']) ? $entry['name'] : [$entry['name']];
        $out   = [];

        foreach (array_keys($names) as $i) {
            $pick = static function (string $key, $default) use ($entry, $i) {
                if (!array_key_exists($key, $entry)) {
                    return $default;
                }

                return is_array($entry[$key]) ? ($entry[$key][$i] ?? $default) : $entry[$key];
            };

            $tmp   = (string) $pick('tmp_name', '');
            $error = (int) $pick('error', UPLOAD_ERR_NO_FILE);
            $name  = (string) $pick('name', '');

            if ($error !== UPLOAD_ERR_OK || $tmp === '') {
                continue;
            }

            if (!$isUploaded($tmp)) {
                continue;
            }

            $out[] = [
                'name'     => $name,
                'tmp_name' => $tmp,
                'size'     => (int) $pick('size', 0),
            ];
        }

        return $out;
    }

    /**
     * Determina il mimetype di un file scaricato.
     *
     * Delegato a rcube_mime, che ispeziona il contenuto con fileinfo e ricade
     * sull'estensione: replicarlo qui significherebbe divergere dal resto di
     * Roundcube sui casi limite.
     *
     * Il quarto parametro è `$is_stream` e resta false: stiamo passando un
     * percorso su disco, non il contenuto.
     */
    private function detectMimetype(string $path, string $filename): string
    {
        $mime = \rcube_mime::file_content_type($path, $filename, 'application/octet-stream', false);

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    /** Dimensione leggibile, delegata a Roundcube per coerenza con il resto della UI. */
    private function formatBytes(int $bytes): string
    {
        return $this->rcmail->show_bytes($bytes);
    }
}
