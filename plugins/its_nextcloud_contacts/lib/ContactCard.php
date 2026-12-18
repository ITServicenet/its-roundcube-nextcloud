<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_contacts — conversione fra vCard e record Roundcube.
 *
 * Logica pura, senza rete e senza Roundcube: è la parte che si sbaglia più
 * facilmente — i tipi di email e telefono, i nomi composti, le vCard 3.0 contro
 * 4.0 — e va verificata su vCard reali.
 *
 * ## Le due direzioni non sono simmetriche
 *
 * In lettura si estrae quanto serve a indirizzare un messaggio e riconoscere una
 * persona: nome, indirizzi, organizzazione, telefoni. NON le foto, che pesano
 * quanto tutto il resto insieme e che la cache porterebbe in memoria a ogni
 * ricerca.
 *
 * In scrittura si parte dalla vCard che sta sul server e si toccano SOLO quei
 * campi. È la conseguenza diretta dell'asimmetria: ricostruire la vCard dal solo
 * record cancellerebbe tutto ciò che Roundcube non mostra — foto, indirizzi,
 * compleanno, note, categorie, proprietà X- dei client — e lo farebbe in
 * silenzio, alla prima modifica del nome. Il dettaglio è in toVCard().
 */

declare(strict_types=1);

namespace ITS\Nextcloud\Contacts;

use ITS\Nextcloud\Text;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;

final class ContactCard
{
    /**
     * Converte una vCard nella forma minima tenuta in cache.
     *
     * @return array{id:string,uid:string,href:string,etag:string,name:string,firstname:string,surname:string,organization:string,emails:string[],phones:array<int,array{type:string,number:string}>,search:string}|null
     *         null se la vCard non è interpretabile o non ha nulla di utile
     */
    public static function fromVCard(string $vcard, string $href, string $etag = ''): ?array
    {
        $card = self::read($vcard);

        if ($card === null) {
            return null;
        }

        $emails = self::emails($card);
        $name   = self::displayName($card);

        // Un contatto senza nome né indirizzi non serve a nulla in una rubrica di
        // posta: occuperebbe la cache e comparirebbe come voce vuota.
        if ($name === '' && $emails === []) {
            return null;
        }

        [$firstName, $surname] = self::structuredName($card);

        $organization = isset($card->ORG) ? Text::singleLine(self::firstValue($card->ORG)) : '';

        $record = [
            // L'id per Roundcube è l'href, che è univoco nella collection e
            // stabile: l'UID della vCard può mancare o essere duplicato fra
            // rubriche diverse.
            'id'           => self::idFor($href),
            'uid'          => isset($card->UID) ? trim((string) $card->UID) : '',
            // href ed etag servono a scrivere: l'href individua l'oggetto e l'etag
            // rende la scrittura condizionata, così una modifica concorrente
            // diventa un 412 invece di sovrascrivere il lavoro di qualcun altro.
            'href'         => $href,
            'etag'         => $etag,
            'name'         => $name,
            'firstname'    => $firstName,
            'surname'      => $surname,
            'organization' => $organization,
            'emails'       => $emails,
            'phones'       => self::phones($card),
        ];

        // Campo di ricerca precalcolato: la ricerca avviene a ogni tasto premuto
        // nel completamento dei destinatari, e ricomporre le stringhe a ogni
        // confronto costerebbe più della ricerca stessa.
        $record['search'] = self::searchKey($record);

        return $record;
    }

    /**
     * Legge una vCard senza propagare le eccezioni di parsing.
     *
     * Una vCard malformata in una rubrica non deve impedire di usare tutte le
     * altre: si scarta quella e si prosegue.
     */
    public static function read(string $vcard): ?VCard
    {
        if (trim($vcard) === '' || stripos($vcard, 'BEGIN:VCARD') === false) {
            return null;
        }

        try {
            // FORGIVING: le rubriche reali contengono vCard prodotte da client
            // di ogni epoca, e rifiutarle in blocco significherebbe perdere
            // contatti validi per una riga non conforme.
            $document = Reader::read($vcard, Reader::OPTION_FORGIVING);
        } catch (\Throwable $e) {
            return null;
        }

        return $document instanceof VCard ? $document : null;
    }

    /** Identificativo stabile e opaco derivato dall'href. */
    public static function idFor(string $href): string
    {
        return substr(sha1($href), 0, 16);
    }

    /**
     * Nome visualizzato.
     *
     * Precedenza a `FN`, che è quello che il proprietario del contatto ha scelto
     * di vedere. In mancanza si ricompone da `N`, e in ultima istanza si usa il
     * primo indirizzo: una voce senza etichetta è inutilizzabile in un elenco.
     */
    public static function displayName(VCard $card): string
    {
        if (isset($card->FN)) {
            $fn = Text::singleLine((string) $card->FN);

            if ($fn !== '') {
                return $fn;
            }
        }

        [$firstName, $surname] = self::structuredName($card);
        $composed = trim($firstName . ' ' . $surname);

        if ($composed !== '') {
            return $composed;
        }

        if (isset($card->ORG)) {
            $org = Text::singleLine(self::firstValue($card->ORG));

            if ($org !== '') {
                return $org;
            }
        }

        $emails = self::emails($card);

        return $emails[0] ?? '';
    }

    /**
     * Nome e cognome da `N`.
     *
     * `N` è strutturato: cognome;nome;secondi nomi;prefissi;suffissi. Va letto
     * come array — leggerlo come stringa restituisce i campi separati da punto e
     * virgola, che finirebbero così com'è nella UI.
     *
     * @return array{0:string,1:string} nome, cognome
     */
    public static function structuredName(VCard $card): array
    {
        if (!isset($card->N)) {
            return ['', ''];
        }

        $parts = $card->N->getParts();

        $surname   = Text::singleLine((string) ($parts[0] ?? ''));
        $firstName = Text::singleLine((string) ($parts[1] ?? ''));

        return [$firstName, $surname];
    }

    /**
     * Indirizzi email, nell'ordine della vCard e senza duplicati.
     *
     * Il primo è quello che i client mostrano come principale, quindi l'ordine va
     * preservato: riordinarli cambierebbe quale viene proposto per primo.
     *
     * @return string[]
     */
    public static function emails(VCard $card): array
    {
        if (!isset($card->EMAIL)) {
            return [];
        }

        $out = [];

        foreach ($card->EMAIL as $email) {
            $value = strtolower(Text::singleLine((string) $email));

            // Nelle vCard capitano indirizzi vuoti o con il prefisso mailto:.
            if (stripos($value, 'mailto:') === 0) {
                $value = substr($value, 7);
            }

            if ($value === '' || strpos($value, '@') === false) {
                continue;
            }

            if (!in_array($value, $out, true)) {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * Telefoni con il loro tipo.
     *
     * Il tipo sta nel parametro TYPE, che può contenere più valori (`WORK,VOICE`)
     * e in vCard 3.0 anche in forma ripetuta. Si prende il primo valore
     * significativo, ignorando `VOICE` e `PREF` che non identificano un uso.
     *
     * @return array<int,array{type:string,number:string}>
     */
    public static function phones(VCard $card): array
    {
        if (!isset($card->TEL)) {
            return [];
        }

        $out = [];

        foreach ($card->TEL as $tel) {
            $number = Text::singleLine((string) $tel);

            if ($number === '') {
                continue;
            }

            $out[] = ['type' => self::phoneType($tel), 'number' => $number];
        }

        return $out;
    }

    /** Tipo di telefono normalizzato: home, work, cell, fax, other. */
    private static function phoneType($tel): string
    {
        $param = $tel['TYPE'];

        if ($param === null) {
            return 'other';
        }

        // Il parametro può portare più usi in due forme diverse, e vanno gestite
        // entrambe:
        //
        //   TYPE=WORK,VOICE      -> getParts() restituisce due elementi
        //   TYPE="home,voice"    -> getParts() restituisce UN elemento con la
        //                           virgola dentro, perché le virgolette la
        //                           proteggono dalla separazione
        //
        // Senza il secondo passaggio, il tipo quotato — che è la forma prodotta
        // da diversi client vCard 4.0 — verrebbe letto come un uso ignoto e ogni
        // telefono risulterebbe "other".
        $values = [];

        foreach ($param->getParts() as $part) {
            foreach (explode(',', (string) $part) as $piece) {
                $values[] = strtolower(trim($piece, " \t\"'"));
            }
        }

        foreach ($values as $value) {
            switch ($value) {
                case 'home':
                    return 'home';
                case 'work':
                    return 'work';
                case 'cell':
                case 'mobile':
                    return 'cell';
                case 'fax':
                    return 'fax';
            }
        }

        return 'other';
    }

    /**
     * Chiave di ricerca: tutto ciò su cui è sensato cercare, in minuscolo.
     *
     * Precalcolata una volta e messa in cache, perché la ricerca dei destinatari
     * scatta a ogni tasto premuto.
     */
    public static function searchKey(array $record): string
    {
        $parts = [
            $record['name'] ?? '',
            $record['firstname'] ?? '',
            $record['surname'] ?? '',
            $record['organization'] ?? '',
        ];

        foreach ($record['emails'] ?? [] as $email) {
            $parts[] = $email;
        }

        return strtolower(implode(' ', array_filter($parts, static fn ($p) => $p !== '')));
    }

    /**
     * Primo valore di una proprietà eventualmente strutturata.
     *
     * `ORG` è strutturata (azienda;reparto): letta come stringa restituirebbe i
     * campi uniti dal punto e virgola.
     */
    private static function firstValue($property): string
    {
        if (method_exists($property, 'getParts')) {
            $parts = $property->getParts();

            if (isset($parts[0])) {
                return (string) $parts[0];
            }
        }

        return (string) $property;
    }

    /**
     * Converte un record Roundcube in vCard, fondendolo con quella esistente.
     *
     * La fusione è il punto delicato di tutta la scrittura. Roundcube conosce solo
     * i campi dichiarati in `coltypes` — nome, organizzazione, email, telefoni —
     * mentre una vCard di Nextcloud contiene anche foto, indirizzi, compleanno,
     * note, categorie e proprietà X- dei client. Ricostruire la vCard dal solo
     * record significherebbe **cancellare tutto il resto** alla prima modifica
     * fatta da Roundcube: il contatto resterebbe con nome ed email e perderebbe
     * silenziosamente foto e indirizzo. Si parte quindi dalla vCard che sta sul
     * server e si toccano solo le proprietà gestite.
     *
     * Per lo stesso motivo email e telefoni si riscrivono **solo se sono
     * cambiati**: riscriverli sempre farebbe perdere i loro TYPE, che Roundcube
     * non trasporta tutti. E di `N` si conservano secondi nomi, prefissi e
     * suffissi, che Roundcube non mostra e quindi non può restituire.
     *
     * @param array       $record   record nella forma di Roundcube
     * @param string|null $existing vCard attuale, null per un contatto nuovo
     */
    public static function toVCard(array $record, ?string $existing = null): string
    {
        $card = $existing !== null ? self::read($existing) : null;

        if ($card === null) {
            // Contatto nuovo, oppure vCard illeggibile: in quel caso l'oggetto
            // era già inutilizzabile, e ricostruirlo dal record è il recupero
            // migliore possibile. VERSION 3.0 perché è la forma che Nextcloud
            // produce e che ogni client sa leggere.
            $card = new VCard(['VERSION' => '3.0']);
        }

        $emails = self::recordEmails($record);
        $phones = self::recordPhones($record);

        self::writeName($card, $record);
        self::writeOrganization($card, $record);

        // Confronto prima di riscrivere: vedi la nota sui TYPE in testa al metodo.
        if ($emails !== self::emails($card)) {
            $card->remove('EMAIL');

            foreach ($emails as $email) {
                $card->add('EMAIL', $email);
            }
        }

        if ($phones !== self::phones($card)) {
            $card->remove('TEL');

            foreach ($phones as $phone) {
                // 'other' non è un TYPE della specifica: si omette, e alla
                // rilettura torna 'other' da sé. Emetterlo produrrebbe una vCard
                // con un tipo che nessun altro client riconosce.
                $params = $phone['type'] === 'other' ? [] : ['TYPE' => self::telType($phone['type'])];

                $card->add('TEL', $phone['number'], $params);
            }
        }

        if (!isset($card->UID) || trim((string) $card->UID) === '') {
            $card->UID = self::newUid();
        }

        // REV dice ai client quale versione è più recente: senza, alcuni non si
        // accorgono della modifica.
        $card->REV = gmdate('Y-m-d\TH:i:s\Z');

        return $card->serialize();
    }

    /** UID per un contatto nuovo. */
    public static function newUid(): string
    {
        // Casuale e non derivato dal nome: due omonimi devono avere UID diversi, e
        // un UID non deve rivelare nulla del contatto.
        return 'its-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    }

    /**
     * Nome del file dell'oggetto CardDAV.
     *
     * Derivato dall'UID e ripulito: l'UID può venire da client di terze parti e
     * contenere caratteri che nel nome file cambierebbero percorso.
     */
    public static function filenameFor(string $uid): string
    {
        $slug = \ITS\Nextcloud\Path::slugForFilename($uid);

        return ($slug === '' ? self::newUid() : $slug) . '.vcf';
    }

    /** Scrive `FN` e `N`, conservando le parti di `N` che Roundcube non gestisce. */
    private static function writeName(VCard $card, array $record): void
    {
        $first   = Text::singleLine((string) ($record['firstname'] ?? ''));
        $surname = Text::singleLine((string) ($record['surname'] ?? ''));
        $display = Text::singleLine((string) ($record['name'] ?? ''));

        if ($display === '') {
            $display = trim($first . ' ' . $surname);
        }

        // Senza FN alcuni client mostrano una voce vuota: se non c'è nulla di
        // meglio si usa il primo indirizzo, come fa displayName() in lettura.
        if ($display === '') {
            $emails  = self::recordEmails($record);
            $display = $emails[0] ?? '';
        }

        $card->FN = $display;

        // Parti di N: cognome;nome;secondi nomi;prefissi;suffissi. Le ultime tre
        // vengono dalla vCard esistente, perché Roundcube non le mostra e quindi
        // non può restituirle: ricostruirle vuote le cancellerebbe.
        $keep = ['', '', ''];

        if (isset($card->N)) {
            $parts = $card->N->getParts();
            $keep  = [(string) ($parts[2] ?? ''), (string) ($parts[3] ?? ''), (string) ($parts[4] ?? '')];
        }

        $card->N = [$surname, $first, $keep[0], $keep[1], $keep[2]];
    }

    /** Scrive `ORG` conservando il reparto, che Roundcube non gestisce. */
    private static function writeOrganization(VCard $card, array $record): void
    {
        $org = Text::singleLine((string) ($record['organization'] ?? ''));

        if ($org === '') {
            $card->remove('ORG');

            return;
        }

        // ORG è strutturata (azienda;reparto): il reparto esistente si conserva,
        // perché Roundcube mostra un solo campo e riscrivere l'intera proprietà lo
        // perderebbe.
        $department = '';

        if (isset($card->ORG)) {
            $parts      = $card->ORG->getParts();
            $department = (string) ($parts[1] ?? '');
        }

        $card->ORG = $department !== '' ? [$org, $department] : [$org];
    }

    /**
     * Indirizzi dal record Roundcube, normalizzati come in lettura.
     *
     * La normalizzazione deve essere la STESSA di emails(), altrimenti il
     * confronto "sono cambiati?" risulterebbe sempre vero e i TYPE si
     * perderebbero a ogni salvataggio.
     *
     * @return string[]
     */
    private static function recordEmails(array $record): array
    {
        $out = [];

        foreach ($record as $key => $value) {
            $key = (string) $key;

            if ($key !== 'email' && strpos($key, 'email:') !== 0) {
                continue;
            }

            foreach ((array) $value as $email) {
                $email = strtolower(Text::singleLine((string) $email));

                if ($email === '' || strpos($email, '@') === false) {
                    continue;
                }

                if (!in_array($email, $out, true)) {
                    $out[] = $email;
                }
            }
        }

        return $out;
    }

    /**
     * Telefoni dal record Roundcube.
     *
     * Roundcube trasporta il sottotipo nella chiave: `phone:work`. Una chiave
     * `phone` senza sottotipo è ammessa e diventa 'other'.
     *
     * @return array<int,array{type:string,number:string}>
     */
    private static function recordPhones(array $record): array
    {
        $out = [];

        foreach ($record as $key => $value) {
            $key = (string) $key;

            if ($key !== 'phone' && strpos($key, 'phone:') !== 0) {
                continue;
            }

            $type = $key === 'phone' ? 'other' : substr($key, 6);
            $type = in_array($type, ['home', 'work', 'cell', 'fax'], true) ? $type : 'other';

            foreach ((array) $value as $number) {
                $number = Text::singleLine((string) $number);

                if ($number === '') {
                    continue;
                }

                $out[] = ['type' => $type, 'number' => $number];
            }
        }

        return $out;
    }

    /** TYPE da emettere per un tipo di telefono di Roundcube. */
    private static function telType(string $type): array
    {
        // VOICE accanto a HOME e WORK è la forma prodotta da Nextcloud e dalla
        // maggior parte dei client: senza, alcuni non riconoscono il numero come
        // telefonico.
        switch ($type) {
            case 'home':
                return ['HOME', 'VOICE'];
            case 'work':
                return ['WORK', 'VOICE'];
            case 'cell':
                return ['CELL'];
            case 'fax':
                return ['FAX'];
        }

        return [];
    }

    /** UID di una vCard serializzata, stringa vuota se assente. */
    public static function uidOf(string $vcard): string
    {
        $card = self::read($vcard);

        return $card !== null && isset($card->UID) ? trim((string) $card->UID) : '';
    }
}
