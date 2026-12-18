<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_contacts — copia locale dei contatti di una rubrica.
 *
 * Il completamento dei destinatari interroga la rubrica **a ogni tasto premuto**:
 * senza una copia locale ogni lettera sarebbe una richiesta CardDAV, e l'elenco
 * contatti non si potrebbe ordinare né paginare senza scaricarlo tutto. Questa
 * classe è quella copia.
 *
 * ## Come si mantiene aggiornata
 *
 * Il `ctag` della collection cambia a ogni modifica: confrontarlo costa una
 * richiesta leggera invece di rileggere tutte le vCard. Sopra il ctag c'è però
 * una **finestra di fiducia**: entro `cache_ttl` secondi la copia si usa senza
 * verificare nulla.
 *
 * Serve perché il confronto del ctag è comunque una richiesta di rete, e con una
 * richiesta per ogni tasto premuto il completamento diventerebbe inutilizzabile.
 * Il prezzo è dichiarato: nel completamento dei destinatari una modifica fatta su
 * Nextcloud può comparire fino a `cache_ttl` secondi dopo.
 *
 * **Dentro l'area Contatti la finestra non vale**: lì il ctag si confronta a ogni
 * lettura (`$verifyEveryRead`), una richiesta leggera per elenco o per contatto
 * aperto. Chi modifica un contatto su Nextcloud e passa a Roundcube se lo aspetta
 * già cambiato, e le modifiche fatte da Roundcube sono immediate perché svuotano
 * la copia: la finestra faceva sembrare la sincronizzazione a senso unico.
 *
 * ## Dove sta la copia
 *
 * In `rcube_cache`, il meccanismo di Roundcube: già per utente, con TTL, su
 * database. Nessuna tabella nostra, nessuna migrazione da mantenere.
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Contacts;

use ITS\Nextcloud\Client;
use ITS\Nextcloud\NcConflictException;
use ITS\Nextcloud\NcException;

final class ContactStore
{
    /** Nome della cache Roundcube. */
    private const CACHE_NAME = 'its_nc_contacts';

    /**
     * Durata della copia in cache lato Roundcube.
     *
     * Volutamente molto più lunga della finestra di fiducia: la freschezza la
     * governa questa classe con ctag e timestamp, non la scadenza della cache.
     * Una cache che scade da sé costringerebbe a una rilettura completa a
     * intervalli fissi, anche quando nulla è cambiato.
     */
    private const CACHE_TTL = 86400;

    /**
     * Formato della copia in cache.
     *
     * Da incrementare quando cambia la forma dei record. Serve perché la cache
     * SOPRAVVIVE all'aggiornamento del plugin: quando i record hanno acquisito
     * href ed etag, le copie scritte dalla versione precedente ne erano prive, e
     * la prima modifica di un contatto è finita in un errore invece di
     * funzionare. Un payload di versione diversa si butta e si ricostruisce.
     */
    private const CACHE_VERSION = 2;

    private Client $client;

    /** \rcmail */
    private $rc;

    private int $freshnessWindow;
    private int $maxContacts;
    private bool $verifyEveryRead;

    /**
     * @param bool $verifyEveryRead true = confronta il ctag a ogni lettura invece di
     *                              fidarsi della copia per `$freshnessWindow` secondi
     */
    public function __construct(
        Client $client,
        $rc,
        int $freshnessWindow = 300,
        int $maxContacts = 5000,
        bool $verifyEveryRead = false
    ) {
        $this->client          = $client;
        $this->rc              = $rc;
        $this->freshnessWindow = max(0, $freshnessWindow);
        $this->maxContacts     = max(1, $maxContacts);
        $this->verifyEveryRead = $verifyEveryRead;
    }

    /**
     * Record dei contatti di una rubrica, dalla copia locale.
     *
     * @param string $bookHref href della collection
     * @param string $bookId   id opaco, usato come chiave di cache
     *
     * @return array{records:array<int,array>,truncated:bool,at:int}
     * @throws NcException se la copia manca e non si riesce a costruirla
     */
    public function records(string $bookHref, string $bookId): array
    {
        $cache  = $this->cache();
        $key    = 'book_' . $bookId;
        $stored = $cache !== null ? $cache->get($key) : null;

        $usable = is_array($stored)
            && isset($stored['records'], $stored['at'], $stored['ctag'])
            && (int) ($stored['version'] ?? 0) === self::CACHE_VERSION;

        if ($usable) {
            $age = time() - (int) $stored['at'];

            // Finestra di fiducia: entro questo tempo la copia si usa senza
            // nemmeno confrontare il ctag, perché anche quello è rete. Non vale
            // quando chi legge è l'utente dentro la rubrica: lì una modifica fatta
            // su Nextcloud deve comparire subito.
            if (!$this->verifyEveryRead && $age < $this->freshnessWindow) {
                return [
                    'records'   => $stored['records'],
                    'truncated' => (bool) ($stored['truncated'] ?? false),
                    'at'        => (int) $stored['at'],
                ];
            }

            // Una richiesta leggera dice se serve rileggere.
            $ctag = $this->currentCtag($bookHref);

            if ($ctag !== '' && $ctag === $stored['ctag']) {
                // Nulla è cambiato: si rinnova solo il timestamp, così la
                // prossima raffica di ricerche non ricontrolla nulla. Se il
                // timestamp è ancora dentro la finestra non si riscrive niente:
                // la copia può pesare migliaia di record e qui si arriva a ogni
                // clic su un contatto.
                if ($age >= $this->freshnessWindow) {
                    $stored['at'] = time();
                    $this->store($cache, $key, $stored);
                }

                return [
                    'records'   => $stored['records'],
                    'truncated' => (bool) ($stored['truncated'] ?? false),
                    'at'        => (int) $stored['at'],
                ];
            }
        }

        return $this->rebuild($bookHref, $key, $cache);
    }

    /**
     * Ricostruisce la copia locale scaricando le vCard.
     *
     * @return array{records:array<int,array>,truncated:bool,at:int}
     * @throws NcException
     */
    private function rebuild(string $bookHref, string $key, $cache): array
    {
        $carddav = $this->client->carddav();

        // Il ctag si legge PRIMA delle vCard: se lo si leggesse dopo e nel
        // frattempo qualcuno modificasse un contatto, si memorizzerebbe un ctag
        // più recente del contenuto, e quella modifica non verrebbe mai vista.
        $ctag = $this->currentCtag($bookHref);

        $fetched = $this->client->run(
            fn () => $carddav->contacts($bookHref, $this->maxContacts)
        );

        $records = [];

        foreach ($fetched['contacts'] as $entry) {
            $record = ContactCard::fromVCard($entry['vcard'], $entry['href'], $entry['etag']);

            if ($record === null) {
                continue;
            }

            $records[] = $record;
        }

        // Ordinamento per nome una volta sola: l'elenco viene mostrato ordinato,
        // e riordinarlo a ogni pagina costerebbe a ogni richiesta.
        usort($records, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $payload = [
            'version'   => self::CACHE_VERSION,
            'ctag'      => $ctag,
            'at'        => time(),
            'records'   => $records,
            'truncated' => (bool) $fetched['truncated'],
        ];

        $this->store($cache, $key, $payload);

        if ($payload['truncated']) {
            $this->client->log(sprintf(
                'rubrica "%s" troncata a %d contatti: la copia locale è incompleta',
                $bookHref,
                $this->maxContacts
            ), 'info');
        }

        return [
            'records'   => $records,
            'truncated' => $payload['truncated'],
            'at'        => $payload['at'],
        ];
    }

    /** Ctag della collection, stringa vuota se non leggibile. */
    private function currentCtag(string $bookHref): string
    {
        $carddav = $this->client->carddav();

        try {
            return $this->client->run(static fn () => $carddav->ctag($bookHref));
        } catch (NcException $e) {
            // Senza ctag si ricade su una rilettura completa: meno efficiente,
            // mai sbagliata.
            $this->client->log('ctag non leggibile: ' . $e->getMessage(), 'info');

            return '';
        }
    }

    /** @return \rcube_cache|null */
    private function cache()
    {
        // La cache può non essere disponibile (utente non autenticato, tipo di
        // cache disattivato): in quel caso si legge da Nextcloud ogni volta,
        // che è lento ma corretto.
        try {
            return $this->rc->get_cache(self::CACHE_NAME, 'db', self::CACHE_TTL);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function store($cache, string $key, array $payload): void
    {
        if ($cache !== null) {
            $cache->set($key, $payload);
        }
    }

    /**
     * Butta la copia locale di una rubrica.
     *
     * Va chiamata dopo ogni scrittura. Senza, il contatto appena creato da
     * Roundcube non comparirebbe fino allo scadere della finestra di fiducia — e
     * quella finestra esiste proprio per non contattare Nextcloud, quindi non si
     * accorgerebbe nemmeno del ctag cambiato. Sintomo: "ho salvato e non lo vedo",
     * seguito da un secondo salvataggio dello stesso contatto.
     *
     * Cancella e non aggiorna: ricostruire la copia richiede una richiesta, e
     * conviene farla alla prima lettura vera invece che dentro il salvataggio, che
     * è il momento in cui l'utente sta aspettando.
     */
    public function invalidate(string $bookId): void
    {
        $cache = $this->cache();

        if ($cache !== null) {
            $cache->remove('book_' . $bookId);
        }
    }

    /**
     * Crea un contatto nella rubrica indicata.
     *
     * @param array $record record nella forma di Roundcube
     *
     * @return array{id:string,href:string,etag:string}
     * @throws NcException
     */
    public function create(string $bookHref, string $bookId, array $record): array
    {
        $vcard    = ContactCard::toVCard($record);
        $filename = ContactCard::filenameFor(ContactCard::uidOf($vcard));

        $carddav = $this->client->carddav();

        $created = $this->client->run(
            fn () => $carddav->createContact($bookHref, $filename, $vcard)
        );

        $this->invalidate($bookId);

        return [
            'id'   => ContactCard::idFor($created['href']),
            'href' => $created['href'],
            'etag' => $created['etag'],
        ];
    }

    /**
     * Applica una modifica a un contatto esistente.
     *
     * La vCard viene **riletta dal server** e non presa dalla copia locale: la
     * modifica va applicata allo stato attuale, altrimenti un campo aggiunto su
     * Nextcloud dopo l'ultima lettura verrebbe cancellato. Su conflitto si rilegge
     * e si riapplica una volta sola: un ciclo di ritentativi su una collisione
     * persistente terrebbe occupato il processo senza risolvere nulla.
     *
     * Resta un limite dichiarato: i campi che Roundcube mostra li invia tutti, e
     * quindi una modifica fatta su Nextcloud DOPO l'apertura del modulo viene
     * sovrascritta dal valore che l'utente ha davanti. È lo stesso comportamento
     * della rubrica locale di Roundcube, e l'alternativa — rifiutare il
     * salvataggio a ogni etag cambiato — renderebbe la scrittura inutilizzabile.
     *
     * @return array{id:string,href:string,etag:string}
     * @throws NcException
     */
    public function update(string $bookId, string $href, array $record): array
    {
        $carddav = $this->client->carddav();

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $current = $this->client->run(fn () => $carddav->contact($href));
            $vcard   = ContactCard::toVCard($record, $current['vcard']);

            try {
                $etag = $this->client->run(
                    fn () => $carddav->updateContact($href, $vcard, $current['etag'])
                );

                $this->invalidate($bookId);

                return ['id' => ContactCard::idFor($href), 'href' => $href, 'etag' => $etag];
            } catch (NcConflictException $e) {
                if ($attempt === 2) {
                    throw $e;
                }

                $this->client->log('etag obsoleto sul contatto, rileggo e riapplico', 'info');
            }
        }

        // Irraggiungibile: il ciclo esce con un return o con l'eccezione.
        throw new NcConflictException('Aggiornamento del contatto non riuscito.');
    }

    /**
     * Sposta un contatto in un'altra rubrica.
     *
     * Stesso nome di file a destinazione: è la richiesta di chi trascina un
     * contatto da una rubrica all'altra, non una rinomina. `Overwrite: F` lato
     * client CardDAV rifiuta se a destinazione c'è già un oggetto con quel
     * nome — astronomicamente improbabile (il nome deriva dall'UID del
     * contatto) ma non impossibile se lo stesso contatto fosse già stato
     * copiato nelle due rubriche per altre vie.
     *
     * Niente ritentativo sul conflitto, a differenza di `update()`: un etag
     * obsoleto qui significa che il contatto è cambiato DOPO che l'utente ha
     * deciso di spostarlo, non prima — rileggerlo e riprovare sposterebbe una
     * versione diversa da quella scelta, senza che l'utente se ne accorga.
     * Meglio fermarsi e lasciar ripetere l'operazione.
     *
     * @return string href di destinazione
     * @throws NcConflictException se l'etag non coincide più, o se a
     *                              destinazione esiste già un oggetto con lo
     *                              stesso nome
     * @throws NcException
     */
    public function move(string $sourceBookId, string $href, string $destBookHref, string $destBookId, string $etag = ''): string
    {
        $carddav = $this->client->carddav();

        // Il nome del file non cambia: solo la collection che lo contiene.
        $filename = basename((string) (parse_url($href, PHP_URL_PATH) ?: $href));
        $destinationHref = rtrim($destBookHref, '/') . '/' . $filename;

        $this->client->run(fn () => $carddav->moveContact($href, $destinationHref, $etag));

        $this->invalidate($sourceBookId);
        $this->invalidate($destBookId);

        return $destinationHref;
    }

    /**
     * Elimina un contatto.
     *
     * L'etag rende l'eliminazione condizionata, ma su conflitto si ritenta senza:
     * l'utente ha chiesto di eliminare il contatto, e una modifica arrivata nel
     * frattempo verrebbe comunque perduta dall'eliminazione stessa. Fermarsi
     * lascerebbe un contatto che si rifiuta di essere cancellato senza che
     * l'utente possa farci nulla.
     *
     * @throws NcException
     */
    public function delete(string $bookId, string $href, string $etag = ''): void
    {
        $carddav = $this->client->carddav();

        try {
            $this->client->run(fn () => $carddav->deleteContact($href, $etag));
        } catch (NcConflictException $e) {
            $this->client->log('etag obsoleto in eliminazione, elimino senza condizione', 'info');
            $this->client->run(fn () => $carddav->deleteContact($href));
        }

        $this->invalidate($bookId);
    }
}
