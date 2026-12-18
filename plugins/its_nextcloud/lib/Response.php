<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — risposta HTTP e parsing dei formati di Nextcloud.
 *
 * Oggetto immutabile. I parser sono metodi di questa classe perché operano
 * sulla risposta e perché così restano testabili senza rete: si costruisce una
 * Response con un corpo di esempio e si verifica il parsing.
 */

declare(strict_types=1);

namespace ITS\Nextcloud;

final class Response
{
    private int $status;

    /** @var array<string,string> nomi in minuscolo */
    private array $headers;

    private string $body;

    public function __construct(int $status, array $headers, string $body)
    {
        $this->status  = $status;
        $this->headers = $headers;
        $this->body    = $body;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** ETag senza le virgolette e senza il prefisso weak. */
    public function etag(): ?string
    {
        $etag = $this->header('etag');

        if ($etag === null) {
            return null;
        }

        $etag = preg_replace('/^W\//', '', trim($etag)) ?? $etag;

        return trim($etag, '"');
    }

    /**
     * Messaggio d'errore di SabreDAV, se presente.
     *
     * Nextcloud risponde agli errori WebDAV con un XML che contiene
     * `<s:message>`, spesso più esplicativo del codice HTTP.
     */
    public function sabreMessage(): string
    {
        if ($this->body === '' || strpos($this->body, '<') === false) {
            return '';
        }

        $xml = self::parseXml($this->body, false);

        if ($xml === null) {
            return '';
        }

        $sabre = $xml->children('http://sabredav.org/ns');

        if (isset($sabre->message)) {
            return trim((string) $sabre->message);
        }

        return '';
    }

    /**
     * Messaggio d'errore OCS, se il corpo ne contiene uno.
     *
     * Le violazioni di policy (password troppo debole, scadenza oltre il
     * massimo) arrivano con un HTTP 4xx e un `ocs.meta.message` già localizzato
     * dal server. È più preciso di qualunque riformulazione nostra, quindi va
     * estratto prima di decidere che tipo di errore sollevare.
     */
    public function ocsMessage(): string
    {
        if ($this->body === '' || strpos($this->body, 'ocs') === false) {
            return '';
        }

        $decoded = json_decode($this->body, true);

        if (is_array($decoded)) {
            return trim((string) ($decoded['ocs']['meta']['message'] ?? ''));
        }

        // Anche in XML: è il formato di default se manca format=json.
        $xml = self::parseXml($this->body, false);

        if ($xml !== null && isset($xml->meta->message)) {
            return trim((string) $xml->meta->message);
        }

        return '';
    }

    /**
     * Parsa un XML in modo sicuro.
     *
     * LIBXML_NONET e la disattivazione delle entità esterne evitano che un XML
     * malevolo faccia richieste di rete o legga file locali (XXE). Il corpo
     * arriva da Nextcloud, ma è comunque input esterno.
     *
     * @param bool $throw se true solleva NcProtocolException invece di null
     * @throws NcProtocolException
     */
    public static function parseXml(string $xml, bool $throw = true): ?\SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $doc = simplexml_load_string(
                $xml,
                \SimpleXMLElement::class,
                LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($doc === false) {
            if ($throw) {
                throw new NcProtocolException('Risposta XML non interpretabile da Nextcloud.');
            }

            return null;
        }

        return $doc;
    }

    /**
     * Interpreta una risposta OCS.
     *
     * `ocs.meta.statuscode` è la fonte autorevole dell'esito: 100 su OCS v1,
     * 200 su v2. Entrambi valgono successo.
     *
     * Gli errori di policy (password obbligatoria sui link, scadenza massima)
     * arrivano con un `message` già localizzato da Nextcloud: viene propagato
     * tale e quale, perché è più utile di qualunque riformulazione nostra.
     *
     * @return array dati della risposta (`ocs.data`)
     * @throws NcProtocolException|NcServerMessageException
     */
    public function ocsData(): array
    {
        $decoded = json_decode($this->body, true);

        if (!is_array($decoded) || !isset($decoded['ocs']['meta'])) {
            throw new NcProtocolException(
                'Risposta OCS inattesa. Manca l\'header OCS-APIRequest, oppure format=json.'
            );
        }

        $meta = $decoded['ocs']['meta'];
        $code = (int) ($meta['statuscode'] ?? 0);

        if ($code !== 100 && $code !== 200) {
            $message = trim((string) ($meta['message'] ?? ''));

            throw new NcServerMessageException(
                $message !== '' ? $message : "Nextcloud ha rifiutato la richiesta (OCS $code)",
                $code
            );
        }

        $data = $decoded['ocs']['data'] ?? [];

        return is_array($data) ? $data : [];
    }

    /**
     * Interpreta una risposta 207 Multi-Status.
     *
     * Restituisce un elemento per ogni `<d:response>`, con href e le proprietà
     * trovate nei propstat con stato 200. I propstat 404 (proprietà richiesta ma
     * non disponibile) vengono ignorati: sono normali e non sono errori.
     *
     * Un multistatus **senza** `<d:response>` è una risposta valida e vuota: è
     * quello che restituisce una `calendar-query` che non trova nulla. Va reso
     * come array vuoto, non come errore, altrimenti la ricerca di un UID
     * inesistente — il caso normale prima di creare un evento — fallisce.
     *
     * Resta un errore di protocollo un corpo la cui radice non è un multistatus:
     * alcuni errori arrivano come 207 con un solo `<d:error>`.
     *
     * @return array<int,array{href:string,props:\SimpleXMLElement[]}>
     * @throws NcProtocolException
     */
    public function multiStatus(): array
    {
        $xml = self::parseXml($this->body);

        if ($xml === null) {
            throw new NcProtocolException('Multi-Status vuoto.');
        }

        if ($xml->getName() !== 'multistatus') {
            throw new NcProtocolException(sprintf(
                'Attesa una risposta Multi-Status, ricevuto <%s>.',
                $xml->getName()
            ));
        }

        $dav = $xml->children('DAV:');

        if (!isset($dav->response)) {
            return [];
        }

        $out = [];

        foreach ($dav->response as $response) {
            $rDav = $response->children('DAV:');
            $href = isset($rDav->href) ? trim((string) $rDav->href) : '';

            if ($href === '') {
                continue;
            }

            $props = [];

            foreach ($rDav->propstat as $propstat) {
                $psDav  = $propstat->children('DAV:');
                $status = isset($psDav->status) ? (string) $psDav->status : '';

                // "HTTP/1.1 200 OK" -> teniamo solo i propstat riusciti.
                if ($status !== '' && strpos($status, ' 200 ') === false) {
                    continue;
                }

                if (isset($psDav->prop)) {
                    $props[] = $psDav->prop;
                }
            }

            $out[] = ['href' => $href, 'props' => $props];
        }

        return $out;
    }
}
