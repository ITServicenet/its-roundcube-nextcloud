<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — client HTTP verso Nextcloud.
 *
 * Unico punto da cui passano tutte le chiamate: WebDAV, OCS e CalDAV. Concentra
 * qui timeout, TLS, gestione degli errori e — soprattutto — la redazione dei
 * segreti, così non c'è nessun altro posto in cui una credenziale possa finire
 * in un log.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class HttpClient
{
    private Config $config;
    private Identity $identity;

    /** Callable(string $message, string $level): void — logger iniettato. */
    private $logger;

    /**
     * Id di correlazione della richiesta corrente.
     *
     * Compare sia nel log sia nel messaggio mostrato all'utente in caso di
     * errore inatteso, così una segnalazione si ritrova nei log senza dover
     * incrociare i timestamp.
     */
    private string $correlationId = '';

    public function __construct(Config $config, Identity $identity, ?callable $logger = null)
    {
        $this->config   = $config;
        $this->identity = $identity;
        $this->logger   = $logger ?? static function (string $m, string $l): void {
        };
    }

    /**
     * Esegue una richiesta e restituisce la risposta.
     *
     * @param string   $method  metodo HTTP, anche WebDAV (PROPFIND, MKCOL, REPORT)
     * @param string   $url     URL assoluto, deve stare nell'origin di base_url
     * @param array    $options headers, body, sink, expect
     *
     *   headers  array<string,string>  header aggiuntivi
     *   body     string|resource|null  corpo della richiesta
     *   sink     resource|null         handle su cui scrivere il corpo della risposta
     *   expect   int[]                 codici accettati; fuori da questi si solleva
     *
     * @throws NcException
     */
    public function request(string $method, string $url, array $options = []): Response
    {
        $this->assertSameOrigin($url);

        $this->correlationId = substr(bin2hex(random_bytes(6)), 0, 12);

        $headers = $options['headers'] ?? [];
        $body    = $options['body'] ?? null;
        $sink    = $options['sink'] ?? null;
        $expect  = $options['expect'] ?? [];

        $ch = curl_init();

        $curlOptions = [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->config->timeout()),
            CURLOPT_TIMEOUT        => $this->config->timeout(),

            // Disattivato di proposito: un redirect verso un host diverso
            // riproporrebbe l'header Authorization a un server non fidato.
            // I redirect vanno gestiti dal chiamante, verificando l'origin.
            CURLOPT_FOLLOWLOCATION => false,

            CURLOPT_SSL_VERIFYPEER => $this->config->verifyTls(),
            CURLOPT_SSL_VERIFYHOST => $this->config->verifyTls() ? 2 : 0,

            // HTTP/1.1: Nextcloud dietro proxy con HTTP/2 e richieste WebDAV con
            // metodi non standard ha comportamenti meno prevedibili.
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,

            // Basic auth. Non compare mai nei log: l'unico punto in cui la
            // credenziale entra in cURL è questo.
            CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
            CURLOPT_USERPWD        => $this->identity->username() . ':' . $this->identity->secret(),
        ];

        if ($sink !== null) {
            // Streaming su handle: un GET di un file da 200 MB non deve
            // passare per la memoria del processo PHP.
            $curlOptions[CURLOPT_FILE] = $sink;
        } else {
            $curlOptions[CURLOPT_RETURNTRANSFER] = true;
        }

        // Gli header di risposta servono per etag e Location: li raccogliamo
        // con una callback invece di CURLOPT_HEADER, che li mescolerebbe al
        // corpo (e romperebbe lo streaming su file).
        $responseHeaders = [];
        $curlOptions[CURLOPT_HEADERFUNCTION] = static function ($ch, string $line) use (&$responseHeaders): int {
            $length = strlen($line);
            $parts  = explode(':', $line, 2);

            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return $length;
        };

        if ($body !== null) {
            if (is_resource($body)) {
                $curlOptions[CURLOPT_UPLOAD] = true;
                $curlOptions[CURLOPT_INFILE] = $body;

                $size = $options['body_size'] ?? null;
                if ($size !== null) {
                    // CURLOPT_INFILESIZE e non _LARGE: quest'ultima esiste in
                    // libcurl ma l'estensione PHP non la espone, e in un file
                    // con namespace una costante inesistente diventa un fatal.
                    $curlOptions[CURLOPT_INFILESIZE] = (int) $size;
                }
            } else {
                $curlOptions[CURLOPT_POSTFIELDS] = (string) $body;
            }
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        if ($headerLines !== []) {
            $curlOptions[CURLOPT_HTTPHEADER] = $headerLines;
        }

        curl_setopt_array($ch, $curlOptions);

        $raw       = curl_exec($ch);
        $errno     = curl_errno($ch);
        $errmsg    = curl_error($ch);
        $status    = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        // Il log riporta metodo, URL, stato e id di correlazione. Mai header,
        // mai corpo, mai credenziali.
        $this->log(sprintf('%s %s -> %d [%s]', $method, $this->redactUrl($url), $status, $this->correlationId), 'debug');

        if ($errno !== 0) {
            throw new NcTransportException(
                sprintf('Nextcloud non raggiungibile (%s) [%s]', $errmsg !== '' ? $errmsg : "curl $errno", $this->correlationId),
                $errno
            );
        }

        $response = new Response($status, $responseHeaders, is_string($raw) ? $raw : '');

        if ($expect !== [] && !in_array($status, $expect, true)) {
            throw $this->exceptionForStatus($status, $response, $method, $url);
        }

        return $response;
    }

    /**
     * Verifica che l'URL stia nell'origin configurato.
     *
     * Difesa contro URL costruiti a partire da dati del server (href di una
     * risposta PROPFIND, `url` di uno share): senza questo controllo un
     * Nextcloud compromesso, o semplicemente mal configurato, potrebbe far
     * inviare le credenziali Basic a un host arbitrario.
     *
     * @throws NcException
     */
    private function assertSameOrigin(string $url): void
    {
        $origin = Config::originOf($url);

        if ($origin === '') {
            throw new NcException('URL non assoluto: ' . $url);
        }

        if ($origin !== $this->config->baseOrigin()) {
            throw new NcException(sprintf(
                'Rifiutata richiesta fuori origin: %s (atteso %s)',
                $origin,
                $this->config->baseOrigin()
            ));
        }
    }

    /**
     * Traduce un codice HTTP nell'eccezione corrispondente.
     *
     * Il corpo viene ispezionato solo per estrarre un messaggio utile
     * (`s:message` di SabreDAV), non per decidere il tipo di errore.
     */
    private function exceptionForStatus(int $status, Response $response, string $method, string $url): NcException
    {
        $detail = $response->sabreMessage();
        $suffix = sprintf(' [%s]', $this->correlationId);
        $where  = sprintf(' (%s %s)', $method, $this->redactUrl($url));

        // Un 4xx da OCS porta spesso un messaggio già localizzato dal server —
        // "la password non rispetta i requisiti", "scadenza oltre il massimo".
        // Va estratto PRIMA di classificare l'errore, altrimenti si perde
        // l'informazione più utile per l'utente.
        //
        // Il 401 resta escluso: lì la reazione (invalidare la credenziale) conta
        // più del testo.
        if ($status !== 401 && $status >= 400 && $status < 500) {
            $ocsMessage = $response->ocsMessage();

            if ($ocsMessage !== '') {
                return new NcServerMessageException($ocsMessage, $status);
            }
        }

        switch ($status) {
            case 401:
                return new NcAuthException('Credenziali Nextcloud rifiutate' . $suffix, $status);

            case 403:
                return new NcForbiddenException(
                    ($detail !== '' ? $detail : 'Permessi insufficienti su Nextcloud') . $suffix,
                    $status
                );

            case 404:
                return new NcNotFoundException(
                    ($detail !== '' ? $detail : 'Risorsa inesistente su Nextcloud') . $where . $suffix,
                    $status
                );

            case 405:
                return new NcConflictException('Metodo non consentito' . $where . $suffix, $status);

            case 409:
            case 412:
                return new NcConflictException(
                    ($detail !== '' ? $detail : 'Precondizione non soddisfatta') . $suffix,
                    $status
                );

            case 413:
                return new NcQuotaException('File troppo grande per Nextcloud' . $suffix, $status);

            case 507:
                return new NcQuotaException('Spazio Nextcloud esaurito' . $suffix, $status);
        }

        if ($status >= 500) {
            return new NcException(
                sprintf('Errore del server Nextcloud (HTTP %d)%s%s', $status, $where, $suffix),
                $status
            );
        }

        return new NcException(
            sprintf('Risposta inattesa da Nextcloud (HTTP %d)%s%s', $status, $where, $suffix),
            $status
        );
    }

    /**
     * Rimuove eventuali credenziali dall'URL prima di scriverlo nel log.
     *
     * Non dovrebbero mai esserci — l'autenticazione passa da CURLOPT_USERPWD —
     * ma questo è l'unico punto in cui un URL viene loggato, quindi è qui che
     * la garanzia va resa incondizionata.
     */
    public static function redactUrl(string $url): string
    {
        return (string) preg_replace('#(://)[^/@\s]*@#', '$1<redatto>@', $url);
    }

    public function log(string $message, string $level): void
    {
        if ($level === 'debug' && !$this->config->debug()) {
            return;
        }

        ($this->logger)($message, $level);
    }
}
