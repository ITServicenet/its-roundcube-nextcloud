<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_contacts — test della logica pura.
 *
 *   docker run --rm -v "$PWD:/src" -w /src --entrypoint bash \
 *     roundcube/roundcubemail:1.7.7-apache plugins/its_nextcloud_contacts/tests/run.php
 *
 * Richiede sabre/vobject. Nessuna rete, nessun Nextcloud: copre la conversione
 * delle vCard, che è la parte che si sbaglia più facilmente.
 *
 * Le vCard dei test sono nelle forme che si incontrano davvero: 3.0 e 4.0, tipi
 * di telefono in forma singola e multipla, nomi strutturati incompleti, valori
 * con a-capo escapati.
 */

declare(strict_types=1);

// Si caricano gli autoload finché sabre/vobject non è disponibile, non solo il
// primo trovato: vedi il commento nel bootstrap dei test del calendario. In
// pipeline le classi di Roundcube e sabre/vobject stanno in due vendor diversi,
// ma due vendor che sono copie della stessa installazione non possono essere
// caricati entrambi.
$loaded = 0;

foreach ([
    '/var/www/html/vendor/autoload.php',
    '/usr/src/roundcubemail/vendor/autoload.php',
    __DIR__ . '/../../../ci/deps/vendor/autoload.php',
    __DIR__ . '/../../../vendor/autoload.php',
] as $candidate) {
    if (class_exists(\Sabre\VObject\Reader::class)) {
        break;
    }

    if (file_exists($candidate)) {
        require_once $candidate;
        $loaded++;
    }
}

if ($loaded === 0 || !class_exists(\Sabre\VObject\Reader::class)) {
    fwrite(STDERR, "sabre/vobject non trovato: eseguire i test dentro l'immagine "
        . "Roundcube, oppure installare le dipendenze con ci/verify.sh.\n");
    exit(2);
}
require_once __DIR__ . '/../../its_nextcloud/lib/Text.php';
require_once __DIR__ . '/../lib/ContactCard.php';
require_once __DIR__ . '/../../its_nextcloud/lib/Path.php';

use ITS\Nextcloud\Contacts\ContactCard;
use ITS\Nextcloud\Text;

final class T
{
    public static int $passed = 0;
    public static int $failed = 0;

    public static function group(string $name): void
    {
        echo "\n\033[1m$name\033[0m\n";
    }

    public static function is($actual, $expected, string $what): void
    {
        if ($actual === $expected) {
            self::$passed++;
            echo "  \033[32m✓\033[0m $what\n";

            return;
        }

        self::$failed++;
        echo "  \033[31m✗\033[0m $what\n      atteso "
            . self::dump($expected) . ', ottenuto ' . self::dump($actual) . "\n";
    }

    private static function dump($v): string
    {
        if (is_string($v)) {
            return "'" . addcslashes($v, "\r\n") . "'";
        }

        return var_export($v, true);
    }
}

/** Compone una vCard da righe, con i CRLF che la specifica richiede. */
function vcard(array $lines): string
{
    return implode("\r\n", array_merge(['BEGIN:VCARD', 'VERSION:3.0'], $lines, ['END:VCARD'])) . "\r\n";
}

// -----------------------------------------------------------------------------
T::group('ContactCard — contatto completo');

$full = vcard([
    'UID:abc-123',
    'FN:Mario Rossi',
    'N:Rossi;Mario;;;',
    'ORG:Acme Srl;Vendite',
    'EMAIL;TYPE=WORK:mario.rossi@example.org',
    'EMAIL;TYPE=HOME:mario@casa.example.org',
    'TEL;TYPE=WORK,VOICE:+39 02 1234567',
    'TEL;TYPE=CELL:+39 333 1234567',
]);

$r = ContactCard::fromVCard($full, '/addressbooks/users/alice/contacts/abc.vcf');

T::is($r !== null, true, 'la vCard viene interpretata');
T::is($r['name'], 'Mario Rossi', 'FN usato come nome visualizzato');
T::is($r['firstname'], 'Mario', 'nome da N');
T::is($r['surname'], 'Rossi', 'cognome da N');
T::is($r['organization'], 'Acme Srl', 'ORG: solo il primo campo, non "Acme Srl;Vendite"');
T::is($r['uid'], 'abc-123', 'UID letto');
T::is($r['emails'], ['mario.rossi@example.org', 'mario@casa.example.org'],
    'email nell\'ordine della vCard, in minuscolo');
T::is(count($r['phones']), 2, 'due telefoni');
T::is($r['phones'][0]['type'], 'work', 'TYPE=WORK,VOICE -> work (VOICE non è un uso)');
T::is($r['phones'][1]['type'], 'cell', 'TYPE=CELL -> cell');
T::is($r['phones'][0]['number'], '+39 02 1234567', 'numero invariato');

// L'id deve dipendere solo dall'href, così resta stabile fra due letture.
T::is($r['id'], ContactCard::idFor('/addressbooks/users/alice/contacts/abc.vcf'),
    'id derivato dall\'href');

// -----------------------------------------------------------------------------
T::group('ContactCard — chiave di ricerca');

T::is(
    $r['search'],
    'mario rossi mario rossi acme srl mario.rossi@example.org mario@casa.example.org',
    'la chiave contiene nome, organizzazione e tutti gli indirizzi, in minuscolo'
);

// La ricerca dei destinatari scatta a ogni tasto: la chiave è precalcolata.
T::is(strpos($r['search'], 'ACME') === false, true, 'la chiave è tutta minuscola');

// -----------------------------------------------------------------------------
T::group('ContactCard — nomi incompleti');

// Senza FN il nome si ricompone da N.
$noFn = vcard(['N:Bianchi;Anna;;;', 'EMAIL:anna@example.org']);
T::is(ContactCard::fromVCard($noFn, '/x.vcf')['name'], 'Anna Bianchi', 'senza FN si compone da N');

// Solo cognome.
$onlySurname = vcard(['N:Verdi;;;;', 'EMAIL:verdi@example.org']);
T::is(ContactCard::fromVCard($onlySurname, '/x.vcf')['name'], 'Verdi', 'solo cognome');

// Né FN né N: si usa l'organizzazione.
$onlyOrg = vcard(['ORG:Studio Legale', 'EMAIL:info@example.org']);
T::is(ContactCard::fromVCard($onlyOrg, '/x.vcf')['name'], 'Studio Legale', 'ricade su ORG');

// Nemmeno l'organizzazione: si usa l'indirizzo, perché una voce senza etichetta
// non è utilizzabile in un elenco.
$onlyEmail = vcard(['EMAIL:solo@example.org']);
T::is(ContactCard::fromVCard($onlyEmail, '/x.vcf')['name'], 'solo@example.org',
    'ultima istanza: il primo indirizzo');

// -----------------------------------------------------------------------------
T::group('ContactCard — forme da scartare');

T::is(ContactCard::fromVCard('', '/x.vcf'), null, 'stringa vuota');
T::is(ContactCard::fromVCard('non una vcard', '/x.vcf'), null, 'testo qualsiasi');
T::is(ContactCard::fromVCard(vcard(['NOTE:senza nome né email']), '/x.vcf'), null,
    'senza nome né indirizzi: scartato, sarebbe una voce vuota');

// Una vCard illeggibile deve restituire null SENZA sollevare: è così che il
// chiamante la salta e continua con le altre. Il valore di questa asserzione sta
// nell'assenza di eccezione, non nel risultato.
$broken = "BEGIN:VCARD\r\nquesta riga non è valida\r\nEND:VCARD\r\n";

$threw = false;

try {
    $result = ContactCard::fromVCard($broken, '/x.vcf');
} catch (\Throwable $e) {
    $threw = true;
}

T::is($threw, false, 'una vCard illeggibile non solleva eccezioni');
T::is($result, null, 'e viene scartata, così le altre restano utilizzabili');

// -----------------------------------------------------------------------------
T::group('ContactCard — indirizzi da normalizzare');

$dirty = vcard([
    'FN:Test',
    'EMAIL:MAIUSCOLO@Example.ORG',
    'EMAIL:mailto:conprefisso@example.org',
    'EMAIL:maiuscolo@example.org',
    'EMAIL:nonvalido',
    'EMAIL:',
]);

$d = ContactCard::fromVCard($dirty, '/x.vcf');

T::is($d['emails'], ['maiuscolo@example.org', 'conprefisso@example.org'],
    'minuscolo, mailto: rimosso, duplicati e non validi scartati');

// -----------------------------------------------------------------------------
T::group('ContactCard — vCard 4.0 e tipi in forma ripetuta');

$v4 = "BEGIN:VCARD\r\nVERSION:4.0\r\n"
    . "FN:Carla Neri\r\nN:Neri;Carla;;;\r\n"
    . "EMAIL;TYPE=\"work\":carla@example.org\r\n"
    . "TEL;TYPE=\"home,voice\":+39 011 999\r\n"
    . "END:VCARD\r\n";

$c = ContactCard::fromVCard($v4, '/x.vcf');

T::is($c['name'], 'Carla Neri', 'vCard 4.0 interpretata');
T::is($c['emails'], ['carla@example.org'], 'email con TYPE quotato');
T::is($c['phones'][0]['type'], 'home', 'TYPE quotato e multiplo -> home');

// Telefono senza TYPE.
$noType = vcard(['FN:X', 'EMAIL:x@example.org', 'TEL:+39 06 111']);
T::is(ContactCard::fromVCard($noType, '/x.vcf')['phones'][0]['type'], 'other',
    'telefono senza TYPE -> other');

// -----------------------------------------------------------------------------
T::group('ContactCard — valori su più righe');

// Nelle vCard l'a-capo dentro un valore si scrive escapato, e vobject lo
// restituisce come vero a-capo: in un elenco romperebbe la resa.
$multi = vcard(['FN:Nome\\nSecondaRiga', 'ORG:Az\\nienda', 'EMAIL:m@example.org']);
$m     = ContactCard::fromVCard($multi, '/x.vcf');

T::is(preg_match('/[\r\n]/', $m['name']), 0, 'nome ridotto a una riga');
T::is($m['name'], 'Nome SecondaRiga', 'l\'a-capo diventa uno spazio');
T::is(preg_match('/[\r\n]/', $m['organization']), 0, 'organizzazione su una riga');

T::is(Text::singleLine("a\r\nb"), 'a b', 'CRLF diventa spazio');
T::is(Text::singleLine("  a   b  "), 'a b', 'spazi multipli collassati');


// -----------------------------------------------------------------------------
T::group('ContactCard::toVCard — contatto nuovo');

$new = ContactCard::toVCard([
    'name'         => 'Giulia Ferri',
    'firstname'    => 'Giulia',
    'surname'      => 'Ferri',
    'organization' => 'Gamma Srl',
    'email'        => ['giulia@example.org', 'g.ferri@example.org'],
    'phone:work'   => ['+39 02 555'],
    'phone:cell'   => ['+39 333 555'],
]);

T::is(strpos($new, 'BEGIN:VCARD') === 0, true, 'produce una vCard');
T::is(strpos($new, 'VERSION:3.0') !== false, true, 'VERSION 3.0, la forma che Nextcloud produce');
T::is(strpos($new, 'FN:Giulia Ferri') !== false, true, 'FN scritto');
T::is(strpos($new, 'N:Ferri;Giulia;;;') !== false, true, 'N strutturato cognome;nome');
T::is(strpos($new, 'ORG:Gamma Srl') !== false, true, 'ORG scritto');
T::is(substr_count($new, 'EMAIL') >= 2, true, 'entrambi gli indirizzi presenti');
T::is(strpos($new, 'TYPE=CELL') !== false, true, 'il cellulare ha TYPE=CELL');
T::is(preg_match('/UID:.+/', $new), 1, 'UID generato: senza, il contatto non ha identità');
T::is(preg_match('/REV:\d{4}-\d{2}-\d{2}T/', $new), 1, 'REV impostata, così i client vedono la modifica');

// Il giro completo deve restituire quello che si è scritto: è la verifica che le
// due direzioni parlino la stessa lingua.
$back = ContactCard::fromVCard($new, '/book/nuovo.vcf');

T::is($back['name'], 'Giulia Ferri', 'round-trip: nome');
T::is($back['firstname'], 'Giulia', 'round-trip: nome proprio');
T::is($back['surname'], 'Ferri', 'round-trip: cognome');
T::is($back['organization'], 'Gamma Srl', 'round-trip: organizzazione');
T::is($back['emails'], ['giulia@example.org', 'g.ferri@example.org'], 'round-trip: indirizzi in ordine');
T::is(count($back['phones']), 2, 'round-trip: due telefoni');
T::is($back['phones'][0]['type'], 'work', 'round-trip: tipo work');
T::is($back['phones'][1]['type'], 'cell', 'round-trip: tipo cell');

// Un telefono 'other' non deve produrre un TYPE inventato.
$other = ContactCard::toVCard(['name' => 'X', 'email' => ['x@example.org'], 'phone' => ['+39 06 1']]);
T::is(strpos($other, 'TYPE=OTHER') === false, true, "'other' non emette un TYPE fuori specifica");
T::is(ContactCard::fromVCard($other, '/x.vcf')['phones'][0]['type'], 'other',
    "e alla rilettura torna 'other' da sé");

// -----------------------------------------------------------------------------
T::group('ContactCard::toVCard — la fusione non distrugge il resto della vCard');

// Questo è il gruppo che conta. Roundcube mostra quattro campi; una vCard di
// Nextcloud ne contiene molti altri. Ricostruirla dal solo record cancellerebbe
// foto, indirizzo, compleanno e note al primo salvataggio, in silenzio.
$rich = vcard([
    'UID:contatto-esistente-1',
    'FN:Marco Neri',
    'N:Neri;Marco;Maria;Dott.;Jr',
    'ORG:Delta Spa;Amministrazione',
    'EMAIL;TYPE=WORK:marco@example.org',
    'TEL;TYPE=WORK,VOICE:+39 011 1',
    'ADR;TYPE=HOME:;;Via Roma 1;Torino;;10100;IT',
    'BDAY:1980-05-17',
    'NOTE:Preferisce essere contattato di mattina',
    'CATEGORIES:Clienti,Fornitori',
    'PHOTO;ENCODING=b;TYPE=JPEG:/9j/4AAQSkZJRg==',
    'X-SOCIALPROFILE;TYPE=linkedin:https://example.org/in/mneri',
]);

// Si modifica SOLO il nome, come farebbe l'utente dalla scheda del contatto.
$merged = ContactCard::toVCard([
    'name'         => 'Marco Neri',
    'firstname'    => 'Marco',
    'surname'      => 'Neri',
    'organization' => 'Delta Spa',
    'email'        => ['marco@example.org'],
    'phone:work'   => ['+39 011 1'],
], $rich);

foreach (['ADR', 'BDAY', 'NOTE', 'CATEGORIES', 'PHOTO', 'X-SOCIALPROFILE'] as $kept) {
    T::is(strpos($merged, $kept) !== false, true, "$kept conservata: Roundcube non la mostra, non deve cancellarla");
}

T::is(strpos($merged, 'Via Roma 1') !== false, true, 'il contenuto dell\'indirizzo è intatto');
T::is(strpos($merged, '/9j/4AAQSkZJRg==') !== false, true, 'la foto non viene ricodificata né perduta');
T::is(strpos($merged, 'UID:contatto-esistente-1') !== false, true,
    'UID invariato: cambiarlo creerebbe un contatto nuovo su tutti i dispositivi');

// Le parti di N che Roundcube non mostra non possono tornare dal modulo: se non si
// conservassero, un salvataggio le azzererebbe.
T::is(strpos($merged, 'N:Neri;Marco;Maria;Dott.;Jr') !== false, true,
    'secondi nomi, prefissi e suffissi di N conservati');
T::is(strpos($merged, 'ORG:Delta Spa;Amministrazione') !== false, true,
    'il reparto in ORG è conservato');

// Email e telefoni invariati: non si riscrivono, così i loro TYPE sopravvivono.
T::is(strpos($merged, 'EMAIL;TYPE=WORK:marco@example.org') !== false, true,
    'il TYPE dell\'indirizzo sopravvive quando gli indirizzi non cambiano');

// -----------------------------------------------------------------------------
T::group('ContactCard::toVCard — modifiche vere');

// Indirizzo cambiato: la proprietà va riscritta, e il vecchio valore deve sparire.
$changed = ContactCard::toVCard([
    'name'  => 'Marco Neri',
    'email' => ['nuovo@example.org'],
], $rich);

T::is(strpos($changed, 'nuovo@example.org') !== false, true, 'il nuovo indirizzo è presente');
T::is(strpos($changed, 'marco@example.org') === false, true, 'il vecchio indirizzo è stato rimosso');

// Svuotare i campi deve rimuovere le proprietà, non lasciarle vuote: una
// proprietà vuota è una riga che i client mostrano come dato mancante.
$cleared = ContactCard::toVCard(['name' => 'Marco Neri', 'organization' => ''], $rich);

T::is(strpos($cleared, 'ORG:') === false, true, 'organizzazione svuotata: ORG rimossa');
T::is(strpos($cleared, 'EMAIL') === false, true, 'nessun indirizzo nel record: EMAIL rimossa');
T::is(strpos($cleared, 'TEL') === false, true, 'nessun telefono nel record: TEL rimossa');
T::is(strpos($cleared, 'PHOTO') !== false, true, 'e la foto resta comunque: non era in discussione');

// -----------------------------------------------------------------------------
T::group('ContactCard::toVCard — nomi e casi limite');

// Senza nome visualizzato si compone dai due campi.
$composed = ContactCard::toVCard(['firstname' => 'Ada', 'surname' => 'Lovelace']);
T::is(strpos($composed, 'FN:Ada Lovelace') !== false, true, 'FN composto da nome e cognome');

// Senza nulla, il primo indirizzo: una voce senza etichetta è inutilizzabile.
$onlyMail = ContactCard::toVCard(['email' => ['solo@example.org']]);
T::is(strpos($onlyMail, 'FN:solo@example.org') !== false, true, 'ultima istanza: FN dal primo indirizzo');

// Iniezione: un a-capo nel nome non deve uscire come tale nella vCard, dove
// spezzerebbe la struttura del documento.
$injected = ContactCard::toVCard(['name' => "Mario\nBEGIN:VCARD", 'email' => ['m@example.org']]);
$lines    = preg_split('/\r\n|\n/', trim($injected));
T::is(count(array_filter($lines, static fn ($l) => strpos($l, 'BEGIN:VCARD') === 0)), 1,
    'un a-capo nel nome non produce una seconda vCard');

// Indirizzi non validi e duplicati si scartano come in lettura, altrimenti il
// confronto "sono cambiati?" sarebbe sempre vero e i TYPE si perderebbero.
$dirtyWrite = ContactCard::toVCard([
    'name'  => 'X',
    'email' => ['UNO@Example.ORG', 'uno@example.org', 'nonvalido', ''],
]);
T::is(substr_count($dirtyWrite, 'EMAIL'), 1, 'duplicati e non validi scartati anche in scrittura');

// vCard illeggibile: si riparte dal record invece di propagare l'errore. L'oggetto
// era già inutilizzabile, e rifiutare il salvataggio non lo riparerebbe.
$fromBroken = ContactCard::toVCard(['name' => 'Y', 'email' => ['y@example.org']], 'non una vcard');
T::is(strpos($fromBroken, 'FN:Y') !== false, true, 'vCard illeggibile: si ricostruisce dal record');

// -----------------------------------------------------------------------------
T::group('ContactCard — UID e nome del file');

T::is(ContactCard::uidOf($new) !== '', true, 'uidOf legge l\'UID di una vCard serializzata');
T::is(ContactCard::uidOf('non una vcard'), '', 'uidOf su testo qualsiasi: stringa vuota');
T::is(ContactCard::newUid() === ContactCard::newUid(), false, 'due UID nuovi non coincidono');

T::is(substr(ContactCard::filenameFor('abc-123@example.org'), -4), '.vcf', 'il nome file finisce in .vcf');
T::is(ContactCard::filenameFor('abc-123@example.org'), 'abc-123-example.org.vcf',
    'caratteri non sicuri sostituiti');

// UID ostile: il nome file non deve poter uscire dalla collection.
$hostile = ContactCard::filenameFor('../../altro-utente/contatti/x');
T::is(strpos($hostile, '..') === false, true, 'nessuna traversal nel nome file');
T::is(strpos($hostile, '/') === false, true, 'nessuno slash nel nome file');

// -----------------------------------------------------------------------------
T::group('NextcloudAddressBook — ricerca del completamento destinatari (#16)');

// La rubrica si prova senza rete: si crea l'oggetto senza costruttore e si
// precarica la copia locale per via riflessa, così `search()` e `list_groups()`
// girano sui record e non sul ContactStore. Serve rcube_addressbook, che c'è
// nell'immagine Roundcube in cui girano i test.
// Nell'immagine ufficiale i sorgenti stanno in /usr/src/roundcubemail finché
// l'entrypoint non li copia in /var/www/html: si provano entrambi.
foreach (['/var/www/html', '/usr/src/roundcubemail'] as $rcRoot) {
    if (class_exists('rcube_addressbook')) {
        break;
    }

    if (is_file($rcRoot . '/program/lib/Roundcube/bootstrap.php')) {
        require_once $rcRoot . '/program/lib/Roundcube/bootstrap.php';
    }
}

if (!class_exists('rcube_addressbook')) {
    echo "  (saltato: rcube_addressbook non disponibile fuori dall'immagine Roundcube)\n";
} else {
    require_once __DIR__ . '/../lib/NextcloudAddressBook.php';

    $record = static fn (string $id, string $name, string $first, string $sur, array $emails): array => [
        'id' => $id, 'name' => $name, 'firstname' => $first, 'surname' => $sur,
        'organization' => '', 'emails' => $emails, 'phones' => [], 'book' => 'b1',
        'search' => mb_strtolower($name . ' ' . $first . ' ' . $sur . ' ' . implode(' ', $emails)),
    ];

    $book = (new ReflectionClass(\ITS\Nextcloud\Contacts\NextcloudAddressBook::class))->newInstanceWithoutConstructor();
    $set  = static function (string $prop, $value) use ($book): void {
        $p = new ReflectionProperty(\ITS\Nextcloud\Contacts\NextcloudAddressBook::class, $prop);
        $p->setAccessible(true);
        $p->setValue($book, $value);
    };

    $set('books', [['id' => 'b1', 'href' => '/x/', 'label' => 'Contatti', 'writable' => true]]);
    $set('loaded', ['b1' => [
        $record('1', 'Maria Prova', 'Maria', 'Prova', ['maria.prova@example.org']),
        $record('2', 'Paolo Bianchi', 'Paolo', 'Bianchi', ['paolo@example.org']),
        $record('3', 'Senza Posta', 'Senza', 'Posta', []),
    ]]);

    $count = static function ($result): int {
        $n = 0;

        while ($result && $result->iterate()) {
            $n++;
        }

        return $n;
    };

    $fields = ['name', 'firstname', 'surname', 'email'];
    $GROUPS = \rcube_addressbook::SEARCH_GROUPS;
    $PREFIX = \rcube_addressbook::SEARCH_PREFIX;
    $STRICT = \rcube_addressbook::SEARCH_STRICT;

    // Il completamento aggiunge SEARCH_GROUPS (4) al modo configurato. Senza
    // maschera `2|4` non era riconosciuto e "inizia per" diventava "contiene".
    T::is($count($book->search($fields, 'maria', 0 | $GROUPS, true, true, 'email')), 1,
        'modo predefinito + gruppi: trova per nome');
    T::is($count($book->search($fields, 'mar', $PREFIX | $GROUPS, true, true, 'email')), 1,
        '«inizia per» + gruppi: "mar" trova Maria');
    T::is($count($book->search($fields, 'ria', $PREFIX | $GROUPS, true, true, 'email')), 0,
        '«inizia per» + gruppi: "ria" (in mezzo al nome) NON trova Maria');
    T::is($count($book->search($fields, 'paolo@example.org', $STRICT | $GROUPS, true, true, 'email')), 1,
        '«uguale» + gruppi: indirizzo esatto');
    T::is($count($book->search($fields, 'paolo@example', $STRICT | $GROUPS, true, true, 'email')), 0,
        '«uguale» + gruppi: indirizzo parziale non combacia');
    T::is($count($book->search($fields, 'senza', 0 | $GROUPS, true, true, 'email')), 0,
        'un contatto senza indirizzo non si propone come destinatario');
    T::is($count($book->search($fields, 'example.org', 0 | $GROUPS, true, true, 'email')), 2,
        'ricerca per dominio: i due con indirizzo');

    // Le rubriche sono esposte come gruppi, ma non sono liste di distribuzione.
    T::is(count($book->list_groups('contat', 0 | $GROUPS)), 1,
        'senza filtro, un nome che combacia propone la rubrica come gruppo');

    $book->hideGroupMatches(true);
    T::is($book->list_groups('contat', 0 | $GROUPS), [],
        'nel completamento le rubriche non si propongono come gruppi');
    T::is(count($book->list_groups()), 1,
        'l\'elenco dei gruppi senza ricerca (l\'albero dei contatti) resta intero');

    // -------------------------------------------------------------------------
    T::group('NextcloudAddressBook — messaggio giusto per "Account" e "Recently contacted"');

    // Spiegare una rubrica generata da Nextcloud con "chiedi il permesso a chi
    // te l'ha condivisa" manda a chiedere un permesso che non esiste: queste due
    // devono avere un testo proprio, non quello generico delle rubriche condivise.
    $readonlyMessageKey = new ReflectionMethod(
        \ITS\Nextcloud\Contacts\NextcloudAddressBook::class,
        'readonlyMessageKey'
    );
    $readonlyMessageKey->setAccessible(true);

    // readonlyMessageKey() non legge $this: l'istanza serve solo perché
    // ReflectionMethod::invoke() la richiede sui metodi non statici.
    $keyOf = static fn (?array $target): string => $readonlyMessageKey->invoke($book, $target);

    $labeled = static fn (string $kind): array => ['label' => 'x', 'kind' => $kind];

    T::is($keyOf($labeled('accounts')), 'book_readonly_accounts',
        'rubrica "Account" (kind=accounts): messaggio dedicato');
    T::is($keyOf($labeled('recent')), 'book_readonly_recent',
        'rubrica "Recently contacted" (kind=recent): messaggio dedicato');
    T::is($keyOf(['label' => 'Contatti del collega']), 'book_readonly',
        'rubrica condivisa qualunque (senza kind): messaggio generico');
    T::is($keyOf(null), 'contact_gone',
        'nessuna rubrica (il contatto non c\'è più): messaggio diverso, non "sola lettura"');
}

// -----------------------------------------------------------------------------
echo "\n";

if (T::$failed === 0) {
    echo "\033[32m" . T::$passed . " test superati.\033[0m\n";
    exit(0);
}

echo "\033[31m" . T::$failed . " test falliti\033[0m, " . T::$passed . " superati.\n";
exit(1);
