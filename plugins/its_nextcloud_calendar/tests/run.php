<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — test della logica pura.
 *
 *   docker exec <container> php /var/www/html/plugins/its_nextcloud_calendar/tests/run.php
 *
 * Richiede sabre/vobject, che arriva con Roundcube. Non richiede rete, mailbox
 * né Nextcloud: copre interpretazione degli inviti, riconoscimento del
 * partecipante, trasformazione dell'ICS per l'archiviazione e costruzione della
 * risposta.
 *
 * Gli ICS dei test sono modellati su messaggi reali (Nextcloud, Thunderbird,
 * Outlook): le forme che sbagliano di più sono i CAL-ADDRESS non-mailto, gli
 * eventi ricorrenti con override e i fusi orari.
 */

declare(strict_types=1);

// Si caricano gli autoload FINCHÉ sabre/vobject non risulta disponibile, non
// solo il primo trovato: in pipeline le classi di Roundcube stanno in un vendor e
// sabre/vobject in un altro, e fermarsi al primo dà "ICS non interpretabile" —
// un errore che sembra un difetto del parser e invece è un percorso mancante.
//
// Ci si ferma appena la libreria c'è, e non si caricano tutti: due vendor che
// sono copie della stessa installazione dichiarano la stessa
// ComposerAutoloaderInit<hash>, e richiederli entrambi è un fatal error. È il
// caso del container di sviluppo, dove /var/www/html/vendor e
// /usr/src/roundcubemail/vendor sono la stessa installazione.
$loaded = 0;

foreach ([
    // Container in esercizio: l'entrypoint ha già popolato il document root.
    '/var/www/html/vendor/autoload.php',

    // Immagine Roundcube usata in CI: lì l'entrypoint è neutralizzato per poter
    // eseguire uno script, quindi /var/www/html è VUOTO e i sorgenti stanno
    // ancora nella loro posizione di origine.
    '/usr/src/roundcubemail/vendor/autoload.php',

    // Dipendenze installate dalla pipeline (ci/deps): è qui che sta
    // sabre/vobject quando l'immagine del job non la include.
    __DIR__ . '/../../../ci/deps/vendor/autoload.php',

    // Repo con un vendor proprio.
    __DIR__ . '/../../../vendor/autoload.php',
    __DIR__ . '/../../../../vendor/autoload.php',
] as $candidate) {
    // class_exists con l'autoload ATTIVO: la domanda è "la libreria è
    // raggiungibile", e con l'autoload disattivato la risposta sarebbe sempre no
    // finché nessuno ha già istanziato quella classe.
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

require_once __DIR__ . '/../../its_nextcloud/lib/Exceptions.php';
require_once __DIR__ . '/../../its_nextcloud/lib/Path.php';
require_once __DIR__ . '/../../its_nextcloud/lib/Text.php';
require_once __DIR__ . '/../../its_nextcloud/lib/DavCollection.php';
require_once __DIR__ . '/../../its_nextcloud/lib/Calendar.php';

require_once __DIR__ . '/../../its_nextcloud/lib/Config.php';
require_once __DIR__ . '/../../its_nextcloud/lib/Response.php';
require_once __DIR__ . '/../../its_nextcloud/lib/HttpClient.php';
require_once __DIR__ . '/../../its_nextcloud/lib/CalDavClient.php';

foreach (['ItipEvent', 'ItipParser', 'EventWriter', 'ReplyBuilder', 'ReplyMessage', 'ReplyApplier', 'ReplyScanner'] as $class) {
    require_once __DIR__ . '/../lib/' . $class . '.php';
}

use ITS\Nextcloud\CalDavClient;
use ITS\Nextcloud\Calendar\EventWriter;
use ITS\Nextcloud\Calendar\ReplyScanner;
use ITS\Nextcloud\Calendar\ItipEvent;
use ITS\Nextcloud\Calendar\ItipParser;
use ITS\Nextcloud\Calendar\ReplyApplier;
use ITS\Nextcloud\Text;
use ITS\Nextcloud\Calendar\ReplyBuilder;
use ITS\Nextcloud\Calendar\ReplyMessage;

// -----------------------------------------------------------------------------
// Micro-harness
// -----------------------------------------------------------------------------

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

    public static function true($actual, string $what): void
    {
        self::is($actual === true, true, $what);
    }

    public static function false($actual, string $what): void
    {
        self::is($actual === false, true, $what);
    }

    /** Verifica che $haystack contenga $needle. */
    public static function contains(string $haystack, string $needle, string $what): void
    {
        if (strpos($haystack, $needle) !== false) {
            self::$passed++;
            echo "  \033[32m✓\033[0m $what\n";

            return;
        }

        self::$failed++;
        echo "  \033[31m✗\033[0m $what\n      '$needle' non presente\n";
    }

    public static function notContains(string $haystack, string $needle, string $what): void
    {
        if (strpos($haystack, $needle) === false) {
            self::$passed++;
            echo "  \033[32m✓\033[0m $what\n";

            return;
        }

        self::$failed++;
        echo "  \033[31m✗\033[0m $what\n      '$needle' presente ma non atteso\n";
    }

    private static function dump($v): string
    {
        return is_string($v) ? "'$v'" : var_export($v, true);
    }
}

/** Compone un ICS da righe, con i terminatori CRLF che la RFC richiede. */
function ics(array $lines): string
{
    return implode("\r\n", $lines) . "\r\n";
}

/**
 * Annulla il folding delle righe (RFC 5545 §3.1).
 *
 * Indispensabile prima di cercare una sottostringa: una riga oltre i 75 ottetti
 * viene spezzata con CRLF + spazio, quindi `PARTSTAT=NEEDS-ACTION` può risultare
 * "assente" pur essendoci. Asserire sull'ICS foldato produce fallimenti che non
 * corrispondono a nessun difetto.
 */
function unfold(string $ics): string
{
    return str_replace(["\r\n ", "\r\n\t", "\n ", "\n\t"], '', $ics);
}

/** Invito tipico: organizzatore esterno, due partecipanti, fuso orario. */
function inviteIcs(array $overrides = []): string
{
    $defaults = [
        'method'   => 'REQUEST',
        'uid'      => 'aBc-123@example.org',
        'sequence' => '0',
        'partstat' => 'NEEDS-ACTION',
    ];

    $v = $overrides + $defaults;

    return ics([
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//Example Corp//Calendar//EN',
        'METHOD:' . $v['method'],
        'BEGIN:VTIMEZONE',
        'TZID:Europe/Rome',
        'BEGIN:STANDARD',
        'DTSTART:19701025T030000',
        'TZOFFSETFROM:+0200',
        'TZOFFSETTO:+0100',
        'TZNAME:CET',
        'END:STANDARD',
        'END:VTIMEZONE',
        'BEGIN:VEVENT',
        'UID:' . $v['uid'],
        'DTSTAMP:20260301T090000Z',
        'DTSTART;TZID=Europe/Rome:20260315T100000',
        'DTEND;TZID=Europe/Rome:20260315T113000',
        'SEQUENCE:' . $v['sequence'],
        'SUMMARY:Riunione di progetto',
        'LOCATION:Sala riunioni 2',
        'DESCRIPTION:Ordine del giorno in allegato',
        'ORGANIZER;CN=Bob Bianchi:mailto:bob@partner.example.net',
        'ATTENDEE;CN=Alice Rossi;ROLE=REQ-PARTICIPANT;RSVP=TRUE;PARTSTAT=' . $v['partstat']
            . ':mailto:alice@example.org',
        'ATTENDEE;CN=Carol Verdi;PARTSTAT=ACCEPTED:mailto:carol@example.org',
        'X-CUSTOM-PROP:da preservare',
        'END:VEVENT',
        'END:VCALENDAR',
    ]);
}

$myEmails = ['alice@example.org', 'alice.rossi@example.org'];

// -----------------------------------------------------------------------------
T::group('ItipParser — interpretazione di un invito');

$event = ItipParser::parse(inviteIcs(), $myEmails);

T::true($event !== null, 'l\'invito viene interpretato');
T::is($event->method(), 'REQUEST', 'METHOD letto');
T::true($event->isRequest(), 'riconosciuto come richiesta');
T::is($event->uid(), 'aBc-123@example.org', 'UID letto senza alterazioni di maiuscole');
T::is($event->sequence(), 0, 'SEQUENCE letto');
T::is($event->summary(), 'Riunione di progetto', 'SUMMARY letto');
T::is($event->location(), 'Sala riunioni 2', 'LOCATION letto');
T::is($event->start()->format('Y-m-d H:i P'), '2026-03-15 10:00 +01:00', 'DTSTART con il fuso dell\'invito');
T::is($event->end()->format('H:i'), '11:30', 'DTEND letto');
T::false($event->isAllDay(), 'evento con orario: non è tutto il giorno');
T::is($event->organizer()['email'], 'bob@partner.example.net', 'organizzatore normalizzato senza mailto:');
T::is($event->organizer()['name'], 'Bob Bianchi', 'CN dell\'organizzatore');
T::is($event->organizerLabel(), 'Bob Bianchi <bob@partner.example.net>', 'etichetta organizzatore');
T::is(count($event->attendees()), 2, 'due partecipanti');

// -----------------------------------------------------------------------------
T::group('ItipParser — riconoscimento dell\'utente fra i partecipanti');

T::true($event->isAddressedToMe(), 'l\'utente è fra i partecipanti');
T::is($event->me()['email'], 'alice@example.org', 'partecipante corretto');
T::is($event->me()['partstat'], 'NEEDS-ACTION', 'PARTSTAT iniziale');
T::true($event->me()['rsvp'], 'RSVP=TRUE letto');
T::false($event->isOrganizedByMe($myEmails), 'organizzatore esterno: non è l\'utente');

// L'invito arriva a un alias: va riconosciuto comunque, ed è il caso in cui
// cercare solo l'identità predefinita farebbe sparire l'RSVP.
$aliasInvite = str_replace('mailto:alice@example.org', 'mailto:alice.rossi@example.org', inviteIcs());
$aliasEvent  = ItipParser::parse($aliasInvite, $myEmails);
T::true($aliasEvent->isAddressedToMe(), 'invito a un alias: l\'utente è riconosciuto');
T::is($aliasEvent->me()['email'], 'alice.rossi@example.org', 'alias corretto');

// Utente non fra i partecipanti: archiviabile, non rispondibile.
$notMine = ItipParser::parse(inviteIcs(), ['dave@example.org']);
T::false($notMine->isAddressedToMe(), 'utente estraneo: non è fra i partecipanti');
T::is($notMine->me(), null, 'nessun partecipante corrispondente per un estraneo');

// Nessuna identità nota: non si inventa una corrispondenza.
T::false(ItipParser::parse(inviteIcs(), [])->isAddressedToMe(), 'senza identità: nessuna corrispondenza');

// PARTSTAT già valorizzato.
$replied = ItipParser::parse(inviteIcs(['partstat' => 'ACCEPTED']), $myEmails);
T::is($replied->me()['partstat'], 'ACCEPTED', 'PARTSTAT già dato letto');

// PARTSTAT assente: resta vuoto, non si inventa un valore (il default RFC 5545
// NEEDS-ACTION è compito di chi mostra lo stato).
$noPartstat = ItipParser::parse(
    str_replace(';PARTSTAT=NEEDS-ACTION', '', inviteIcs()),
    $myEmails
);
T::is($noPartstat->me()['partstat'], '', 'PARTSTAT assente resta vuoto');

// L'utente è l'organizzatore: non deve essere invitato a rispondere a se stesso.
$mine = ItipParser::parse(
    str_replace('mailto:bob@partner.example.net', 'mailto:alice@example.org', inviteIcs()),
    $myEmails
);
T::true($mine->isOrganizedByMe($myEmails), 'organizzatore = utente riconosciuto');

// -----------------------------------------------------------------------------
T::group('ItipParser — normalizzazione degli indirizzi');

T::is(ItipParser::normalizeEmail('mailto:A@Example.ORG'), 'a@example.org', 'mailto: rimosso e minuscolo');
T::is(ItipParser::normalizeEmail('MAILTO:a@example.org'), 'a@example.org', 'prefisso maiuscolo');
T::is(ItipParser::normalizeEmail('  a@example.org  '), 'a@example.org', 'spazi rimossi');
T::is(ItipParser::normalizeEmail('a@example.org'), 'a@example.org', 'indirizzo nudo accettato');
T::is(ItipParser::normalizeEmail('mailto:Nome Cognome <a@example.org>'), 'a@example.org',
    'forma "Nome <indirizzo>"');
T::is(ItipParser::normalizeEmail(''), '', 'stringa vuota');
T::is(
    ItipParser::normalizeEmails(['mailto:A@x.org', 'a@X.org', '', 'b@x.org']),
    ['a@x.org', 'b@x.org'],
    'elenco normalizzato senza duplicati né vuoti'
);

// Outlook: CAL-ADDRESS non-mailto con l'indirizzo vero nel parametro EMAIL.
$outlook = ics([
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//Microsoft Corporation//Outlook//EN',
    'METHOD:REQUEST',
    'BEGIN:VEVENT',
    'UID:outlook-1',
    'DTSTAMP:20260301T090000Z',
    'DTSTART:20260315T090000Z',
    'SUMMARY:Invito Outlook',
    'ORGANIZER;CN=Bob:mailto:bob@partner.example.net',
    'ATTENDEE;CN=Alice;EMAIL=alice@example.org;PARTSTAT=NEEDS-ACTION:'
        . '/o=Example/ou=Exchange/cn=Recipients/cn=alice',
    'END:VEVENT',
    'END:VCALENDAR',
]);

$outlookEvent = ItipParser::parse($outlook, $myEmails);
T::true($outlookEvent->isAddressedToMe(), 'CAL-ADDRESS Exchange: l\'utente è riconosciuto dal parametro EMAIL');

// -----------------------------------------------------------------------------
T::group('ItipParser — indirizzi ostili (iniezione di header e destinatari)');

// L'ORGANIZER arriva dal messaggio, quindi da chiunque, e finisce nel campo To
// e nella lista dei destinatari SMTP della risposta. Un indirizzo che non è un
// indirizzo deve diventare stringa vuota: chi chiama lo tratta come "assente" e
// non spedisce, invece di spedire a destinatari scelti dal mittente dell'invito.
$injections = [
    "mailto:bob@example.org\r\nBcc: vittima@example.net" => 'CRLF: header aggiuntivo',
    "mailto:bob@example.org\nBcc: vittima@example.net"   => 'LF singolo',
    "mailto:bob@example.org\rBcc: vittima@example.net"   => 'CR singolo',
    'mailto:bob@example.org, vittima@example.net'        => 'virgola: due destinatari',
    'mailto:bob@example.org; vittima@example.net'        => 'punto e virgola',
    "mailto:bob@example.org\tvittima@example.net"        => 'tabulazione',
    'mailto:bob@example.org vittima@example.net'         => 'spazio',
    'mailto:bob@example.org(commento)'                   => 'commento RFC',
];

foreach ($injections as $address => $what) {
    T::is(ItipParser::normalizeEmail($address), '', 'rifiutato — ' . $what);
}

// L'invariante che protegge davvero non è "rifiuta tutto ciò che è strano", ma
// "quello che esce non può spezzare un header né aggiungere destinatari".
// Alcuni input ostili si normalizzano in un indirizzo pulito, ed è un esito
// corretto: un NUL finale lo toglie trim(), e in `"display" <addr>, altro`
// l'indirizzo giusto è quello fra angolari, con il resto scartato.
$normalized = [
    "mailto:bob@example.org\x00"          => 'byte nullo finale rimosso',
    'mailto:"a@b.org" <c@d.org>, e@f.org' => 'estratto solo l\'indirizzo fra angolari',
    "mailto:\r\nbob@example.org"          => 'CRLF iniziale rimosso',
];

foreach ($normalized as $address => $what) {
    $out = ItipParser::normalizeEmail($address);

    $safe = $out === ''
        || (preg_match('/[\x00-\x1F\x7F,;\s<>"]/', $out) !== 1 && substr_count($out, '@') === 1);

    T::is($safe, true, 'normalizzato in forma sicura — ' . $what . " (-> '$out')");
}

// Le forme legittime devono continuare a passare: una validazione che scarta
// tutto è sicura e inutile.
T::is(ItipParser::normalizeEmail('mailto:Bob Rossi <bob@example.org>'), 'bob@example.org',
    'forma "Nome <indirizzo>" ancora accettata');
T::is(ItipParser::normalizeEmail('MAILTO:Bob@Example.ORG'), 'bob@example.org', 'maiuscole');
T::is(ItipParser::normalizeEmail('  bob@example.org  '), 'bob@example.org', 'spazi esterni');
T::is(ItipParser::normalizeEmail('bob.rossi+tag@sub.example.org'), 'bob.rossi+tag@sub.example.org',
    'punto, più e sottodominio');
T::is(ItipParser::normalizeEmail('bob@example'), '', 'dominio senza punto: rifiutato');
T::is(ItipParser::normalizeEmail('@example.org'), '', 'parte locale vuota');
T::is(ItipParser::normalizeEmail('bob@'), '', 'dominio vuoto');
T::is(ItipParser::normalizeEmail('bob@a@b.org'), '', 'due chiocciole');

// Un organizzatore non valido non deve impedire di leggere l'invito: il
// pannello resta, si perde solo la possibilità di rispondergli.
$badOrganizer = str_replace(
    'ORGANIZER;CN=Bob Bianchi:mailto:bob@partner.example.net',
    "ORGANIZER:mailto:bob@partner.example.net\\, vittima@example.net",
    inviteIcs()
);

$badEvent = ItipParser::parse($badOrganizer, $myEmails);
T::true($badEvent !== null, 'invito con organizzatore ostile: comunque interpretato');
T::is($badEvent->organizer()['email'], '', 'ma l\'indirizzo è scartato');

// -----------------------------------------------------------------------------
T::group('ItipParser — pulsanti di risposta dell\'organizzatore');

// Forma reale di Nextcloud, verificata sull'istanza: il route e'
// /apps/dav/invitation/{accept|decline|moreOptions}/{token}, in URL assoluto
// verso il server dell'organizzatore.
$ncBody = '<html><body><p>Sei stato invitato.</p>'
    . '<a href="https://cloud.example.org/apps/dav/invitation/accept/AbC123">Accetta</a>'
    . '<a href="https://cloud.example.org/apps/dav/invitation/decline/AbC123">Rifiuta</a>'
    . '<a href="https://cloud.example.org/apps/dav/invitation/moreOptions/AbC123">Altro</a>'
    . '</body></html>';

T::true(ItipParser::hasSchedulingLinks($ncBody), 'riconosce i pulsanti di Nextcloud');

T::true(
    ItipParser::hasSchedulingLinks('<a href="https://x.example.net/apps/dav/invitation/decline/T">no</a>'),
    'basta un solo pulsante, su qualunque host'
);

// Un invito senza quei pulsanti non deve produrre l'avviso: comparirebbe su ogni
// messaggio e verrebbe ignorato.
T::false(ItipParser::hasSchedulingLinks(''), 'corpo vuoto');
T::false(ItipParser::hasSchedulingLinks('<p>Ci vediamo domani</p>'), 'messaggio normale');
T::false(
    ItipParser::hasSchedulingLinks('<a href="https://cloud.example.org/apps/calendar/">Calendario</a>'),
    'un link a Nextcloud che NON è un pulsante di risposta'
);
T::false(
    ItipParser::hasSchedulingLinks('<a href="https://cloud.example.org/apps/dav/files/alice/x">file</a>'),
    'un altro percorso di /apps/dav/'
);

// Pattern aggiuntivi da configurazione, per altri groupware.
$google = '<a href="https://calendar.google.com/calendar/event?action=RESPOND&rst=1">Sì</a>';

T::false(ItipParser::hasSchedulingLinks($google), 'Google non è riconosciuto senza configurazione');
T::true(
    ItipParser::hasSchedulingLinks($google, ['#calendar\.google\.com/calendar/[^"\']*action=RESPOND#i']),
    'riconosciuto con il pattern in configurazione'
);

// Un pattern sbagliato in configurazione non deve far fallire la visualizzazione
// del messaggio: si comporta come "non trovato".
$threw = false;

try {
    $result = ItipParser::hasSchedulingLinks($ncBody, ['#(#']);
} catch (\Throwable $e) {
    $threw = true;
}

T::false($threw, 'un pattern non valido non solleva eccezioni');
T::true($result, 'e non impedisce ai pattern validi di funzionare');

// -----------------------------------------------------------------------------
T::group('ItipParser — testi a riga singola');

// Nell'iCalendar il ritorno a capo dentro SUMMARY si scrive "\n" ESCAPATO, e
// vobject lo restituisce come vero a-capo: non serve un ICS malformato per
// iniettare un header nell'oggetto della risposta, basta un invito conforme.
// I parametri (CN) ostili si scrivono fra virgolette: senza, un ':' non
// escapato fa perdere a vobject l'intera proprietà — fallimento sicuro, ma che
// non eserciterebbe la sanificazione.
$evil = ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//x//EN', 'METHOD:REQUEST',
    'BEGIN:VEVENT', 'UID:evil-1', 'DTSTAMP:20260301T090000Z', 'DTSTART:20260315T090000Z',
    'SUMMARY:Riunione\\nBcc: vittima@example.net',
    'LOCATION:Sala\\nX-Header: iniettato',
    'ORGANIZER;CN="Bob\\nX-Spoof: si":mailto:bob@partner.example.net',
    'ATTENDEE;CN="Alice\\nX-Spoof: si";PARTSTAT=NEEDS-ACTION:mailto:alice@example.org',
    'END:VEVENT', 'END:VCALENDAR',
]);

$evilEvent = ItipParser::parse($evil, $myEmails);

T::true($evilEvent !== null, 'invito con testi ostili interpretato');
T::true($evilEvent->me() !== null, 'il partecipante è comunque riconosciuto');

// SUMMARY e LOCATION sono il vettore REALE: vobject trasforma il "\n" escapato
// in un vero ritorno a capo, quindi basta un invito conforme.
T::is(preg_match('/[\r\n]/', $evilEvent->summary()), 0, 'NR: SUMMARY senza ritorni a capo');
T::is(preg_match('/[\r\n]/', $evilEvent->location()), 0, 'NR: LOCATION senza ritorni a capo');
T::is($evilEvent->summary(), 'Riunione Bcc: vittima@example.net',
    'il contenuto resta leggibile: l\'a-capo diventa uno spazio');

// Nei PARAMETRI il "\n" resta un backslash-n letterale: vobject non lo
// interpreta, quindi un CN non può portare un a-capo vero. La sanificazione si
// applica lo stesso, perché dipendere da questo dettaglio della libreria
// significherebbe che un suo cambiamento riaprirebbe il difetto in silenzio.
T::is(preg_match('/[\r\n]/', $evilEvent->organizer()['name']), 0, 'CN organizzatore su una riga');
T::is(preg_match('/[\r\n]/', $evilEvent->me()['name']), 0, 'CN partecipante su una riga');

// L'oggetto della mail non deve poter contenere un a-capo comunque sia composto.
$subject = ReplyBuilder::subjectFor('ACCEPTED', $evilEvent->summary(), ['accepted' => 'Accettato']);
T::is(preg_match('/[\r\n]/', $subject), 0, 'NR: oggetto della risposta su una riga sola');

T::is(Text::singleLine("a\r\nb"), 'a b', 'CRLF diventa spazio');
T::is(Text::singleLine("a\t\tb"), 'a b', 'tabulazioni collassate');
T::is(Text::singleLine("  a  b  "), 'a b', 'spazi multipli collassati');
T::is(Text::singleLine("a\x00b"), 'a b', 'byte nullo rimosso');
T::is(Text::singleLine('normale'), 'normale', 'testo pulito invariato');

// -----------------------------------------------------------------------------
T::group('ItipParser — forme da rifiutare o da trattare a parte');

T::true(ItipParser::parse('', $myEmails) === null, 'stringa vuota: nessun evento');
T::true(ItipParser::parse('Buongiorno, ci vediamo domani.', $myEmails) === null,
    'testo qualsiasi: nessun evento');
T::true(ItipParser::parse("BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n", $myEmails) === null,
    'calendario senza VEVENT: nessun evento');

$vtodo = ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//x//EN',
    'BEGIN:VTODO', 'UID:t1', 'DTSTAMP:20260301T090000Z', 'SUMMARY:Attività', 'END:VTODO',
    'END:VCALENDAR',
]);
T::true(ItipParser::parse($vtodo, $myEmails) === null, 'VTODO è fuori perimetro: nessun evento');

// METHOD assente: archiviabile ma non è un invito a cui rispondere.
$noMethod = str_replace("METHOD:REQUEST\r\n", '', inviteIcs());
$published = ItipParser::parse($noMethod, $myEmails);
T::is($published->method(), 'PUBLISH', 'METHOD assente vale PUBLISH');
T::false($published->isRequest(), 'senza METHOD non è una richiesta');

// -----------------------------------------------------------------------------
T::group('ItipParser — date, ricorrenze e tutto il giorno');

$allDay = ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//x//EN', 'METHOD:REQUEST',
    'BEGIN:VEVENT', 'UID:ad-1', 'DTSTAMP:20260301T090000Z',
    'DTSTART;VALUE=DATE:20260315', 'DTEND;VALUE=DATE:20260316',
    'SUMMARY:Ferie', 'ORGANIZER:mailto:bob@partner.example.net',
    'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org',
    'END:VEVENT', 'END:VCALENDAR',
]);

$allDayEvent = ItipParser::parse($allDay, $myEmails);
T::true($allDayEvent->isAllDay(), 'DTSTART;VALUE=DATE: tutto il giorno');
T::is($allDayEvent->start()->format('Y-m-d'), '2026-03-15', 'data di inizio');

// Il fuso dell'utente non deve spostare una DATE: resta mezzanotte UTC, che il
// pannello formatta senza conversione. Letta a mezzanotte di Tokyo, in UTC
// sarebbe il giorno prima.
$tokyo = new DateTimeZone('Asia/Tokyo');
$allDayTokyo = ItipParser::parse($allDay, $myEmails, $tokyo)->start();
T::is($allDayTokyo->format('Y-m-d H:i e'), '2026-03-15 00:00 UTC', 'DATE: sempre mezzanotte UTC, qualunque sia il fuso dell\'utente');

// -----------------------------------------------------------------------------
T::group('ItipParser — inviti fra fusi orari diversi');

/** Invito con le sole righe di data indicate. */
function tzInvite(array $dates, array $vtimezone = []): string
{
    return ics(array_merge(
        ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//x//EN', 'METHOD:REQUEST'],
        $vtimezone,
        ['BEGIN:VEVENT', 'UID:tz-1', 'DTSTAMP:20260301T090000Z'],
        $dates,
        ['SUMMARY:Fusi', 'ORGANIZER:mailto:bob@partner.example.net',
         'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org', 'END:VEVENT', 'END:VCALENDAR']
    ));
}

$rome = new DateTimeZone('Europe/Rome');
$ny   = new DateTimeZone('America/New_York');

// Un istante assoluto (UTC o TZID) è lo stesso per tutti: il fuso dell'utente
// cambia come lo si MOSTRA, non quando accade.
$utc = tzInvite(['DTSTART:20260826T100000Z', 'DTEND:20260826T103000Z']);
T::is(ItipParser::parse($utc, $myEmails, $rome)->start()->getTimestamp(),
    ItipParser::parse($utc, $myEmails, $ny)->start()->getTimestamp(),
    'UTC (Google): stesso istante per un utente a Roma e uno a New York');
T::is(ItipParser::parse($utc, $myEmails, $rome)->start()->setTimezone($rome)->format('H:i'), '12:00',
    'UTC 10:00 = 12:00 a Roma in estate');

$fromNy = tzInvite(['DTSTART;TZID=America/New_York:20260826T090000', 'DTEND;TZID=America/New_York:20260826T100000']);
T::is(ItipParser::parse($fromNy, $myEmails, $rome)->start()->setTimezone($rome)->format('H:i'), '15:00',
    'TZID America/New_York 09:00 = 15:00 a Roma; il fuso dell\'utente non lo altera');

// Outlook usa nomi di fuso Windows: sabre/vobject li traduce in IANA.
$outlook = tzInvite(['DTSTART;TZID=W. Europe Standard Time:20260826T120000', 'DTEND;TZID=W. Europe Standard Time:20260826T130000']);
T::is(ItipParser::parse($outlook, $myEmails, $ny)->start()->setTimezone($ny)->format('H:i'), '06:00',
    'TZID Windows (Outlook) "W. Europe Standard Time" 12:00 = 06:00 a New York');

// Floating: nessun fuso nel dato, è ora locale di chi legge (RFC 5545 §3.3.5).
$floating = tzInvite(['DTSTART:20260826T120000', 'DTEND:20260826T130000']);
T::is(ItipParser::parse($floating, $myEmails, $rome)->start()->format('H:i e'), '12:00 Europe/Rome',
    'floating letto nel fuso dell\'utente (Roma)');
T::is(ItipParser::parse($floating, $myEmails, $ny)->start()->format('H:i e'), '12:00 America/New_York',
    'floating letto nel fuso dell\'utente (New York): stessa ora locale');
T::is(ItipParser::parse($floating, $myEmails, $ny)->end()->format('H:i e'), '13:00 America/New_York',
    'floating: anche DTEND nel fuso dell\'utente');

// -----------------------------------------------------------------------------
T::group('ItipParser — durata e ricorrenze');

// DURATION invece di DTEND.
$duration = ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//x//EN', 'METHOD:REQUEST',
    'BEGIN:VEVENT', 'UID:dur-1', 'DTSTAMP:20260301T090000Z',
    'DTSTART:20260315T090000Z', 'DURATION:PT45M',
    'SUMMARY:Breve', 'ORGANIZER:mailto:bob@partner.example.net',
    'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org',
    'END:VEVENT', 'END:VCALENDAR',
]);

T::is(ItipParser::parse($duration, $myEmails)->end()->format('H:i'), '09:45',
    'DURATION: la fine viene calcolata');

// Né DTEND né DURATION: la fine coincide con l'inizio (RFC 5545 §3.6.1).
$noEnd = str_replace("DURATION:PT45M\r\n", '', $duration);
T::is(ItipParser::parse($noEnd, $myEmails)->end()->format('H:i'), '09:00',
    'senza DTEND né DURATION: fine = inizio');

// Ricorrente con override: va preso il master, non l'occorrenza modificata.
$recurring = ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//x//EN', 'METHOD:REQUEST',
    'BEGIN:VEVENT', 'UID:rec-1', 'DTSTAMP:20260301T090000Z',
    'DTSTART:20260302T090000Z', 'RRULE:FREQ=WEEKLY;COUNT=5', 'SUMMARY:Settimanale',
    'ORGANIZER:mailto:bob@partner.example.net',
    'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org',
    'END:VEVENT',
    'BEGIN:VEVENT', 'UID:rec-1', 'DTSTAMP:20260301T090000Z',
    'RECURRENCE-ID:20260309T090000Z', 'DTSTART:20260309T140000Z', 'SUMMARY:Spostata',
    'ORGANIZER:mailto:bob@partner.example.net',
    'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org',
    'END:VEVENT',
    'END:VCALENDAR',
]);

$recEvent = ItipParser::parse($recurring, $myEmails);
T::is($recEvent->summary(), 'Settimanale', 'ricorrente: si prende il master, non l\'override');
T::is($recEvent->recurrenceId(), '', 'il master non ha RECURRENCE-ID');

// Invito a una singola occorrenza: c'è solo l'override.
$singleOccurrence = ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//x//EN', 'METHOD:REQUEST',
    'BEGIN:VEVENT', 'UID:rec-2', 'DTSTAMP:20260301T090000Z',
    'RECURRENCE-ID:20260309T090000Z', 'DTSTART:20260309T140000Z', 'SUMMARY:Solo questa',
    'ORGANIZER:mailto:bob@partner.example.net',
    'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.org',
    'END:VEVENT', 'END:VCALENDAR',
]);

$single = ItipParser::parse($singleOccurrence, $myEmails);
T::is($single->summary(), 'Solo questa', 'solo override: si usa quello');
T::is($single->recurrenceId(), '20260309T090000Z', 'RECURRENCE-ID conservato');

// -----------------------------------------------------------------------------
T::group('Scheduling del server — chi risponde all\'organizzatore');

// Quando la REPLY la manda Roundcube, il server non deve mandarne una sua:
// l'organizzatore riceverebbe due mail per la stessa risposta. `Schedule-Reply`
// vale SOLO per la richiesta in cui compare, quindi una risposta data dopo
// dall'app Calendario di Nextcloud parte come sempre.
T::is(
    CalDavClient::schedulingHeaders(false),
    ['Schedule-Reply' => 'F'],
    'rispondiamo noi: il server viene zittito per questa richiesta'
);

// Il valore e' normativo: sabre confronta esattamente 'F' ('F' !== $header).
// Un "false" o uno "0" non spegnerebbero niente, e in silenzio.
T::is(
    CalDavClient::schedulingHeaders(false)['Schedule-Reply'],
    'F',
    'il valore e\' F, quello che il server confronta'
);

// Caso opposto: con un organizzatore interno la risposta la deve mandare il
// server, ed e' l'unica via che aggiorna il suo calendario. Nessun header
// aggiunto, nemmeno uno vuoto che qualcuno potrebbe interpretare.
T::is(
    CalDavClient::schedulingHeaders(true),
    [],
    'risponde il server: nessun header, richiesta identica a prima'
);

// -----------------------------------------------------------------------------
T::group('EventWriter — preparazione dell\'ICS per l\'archiviazione');

$stored = unfold(EventWriter::prepareForStorage(inviteIcs(), 'alice@example.org',
    ItipEvent::PARTSTAT_ACCEPTED));

T::notContains($stored, 'METHOD:', 'METHOD rimosso: non appartiene a un oggetto CalDAV');
T::contains($stored, 'PARTSTAT=ACCEPTED', 'PARTSTAT dell\'utente aggiornato');
T::contains($stored, 'UID:aBc-123@example.org', 'UID invariato');
T::contains($stored, 'BEGIN:VTIMEZONE', 'VTIMEZONE preservato');
T::contains($stored, 'X-CUSTOM-PROP:da preservare', 'X-property preservata');
T::contains($stored, 'SUMMARY:Riunione di progetto', 'SUMMARY preservato');
T::notContains($stored, 'RSVP=TRUE', 'RSVP rimosso dopo la risposta');

// Il PARTSTAT degli ALTRI partecipanti non va toccato.
T::contains($stored, 'CN=Carol Verdi;PARTSTAT=ACCEPTED', 'il partecipante Carol resta invariato');

$declined = unfold(EventWriter::prepareForStorage(inviteIcs(), 'alice@example.org',
    ItipEvent::PARTSTAT_DECLINED));
T::contains($declined, 'PARTSTAT=DECLINED', 'rifiuto registrato');

// Senza PARTSTAT si archivia soltanto.
$archived = unfold(EventWriter::prepareForStorage(inviteIcs(), 'alice@example.org', ''));
T::notContains($archived, 'METHOD:', 'archiviazione senza risposta: METHOD comunque rimosso');
T::contains($archived, 'PARTSTAT=NEEDS-ACTION', 'archiviazione senza risposta: PARTSTAT invariato');
T::contains($archived, 'RSVP=TRUE', 'archiviazione senza risposta: RSVP conservato, serve ancora rispondere');

// Su un ricorrente il PARTSTAT va aggiornato su master E override.
$storedRecurring = unfold(EventWriter::prepareForStorage($recurring, 'alice@example.org',
    ItipEvent::PARTSTAT_ACCEPTED));
T::is(substr_count($storedRecurring, 'PARTSTAT=ACCEPTED'), 2,
    'ricorrente: PARTSTAT aggiornato sia sul master sia sull\'override');

// Un indirizzo che non compare fra i partecipanti non deve modificare nulla.
$untouched = unfold(EventWriter::prepareForStorage(inviteIcs(), 'dave@example.org',
    ItipEvent::PARTSTAT_ACCEPTED));
T::contains($untouched, 'CN=Alice Rossi;ROLE=REQ-PARTICIPANT;RSVP=TRUE;PARTSTAT=NEEDS-ACTION',
    'indirizzo estraneo: nessun partecipante modificato');

// L'oggetto archiviato deve essere valido PER CALDAV: è il profilo che vieta
// METHOD, e questo test è la ragione per cui la rimozione non è opzionale.
$storedDoc = ItipParser::read(EventWriter::prepareForStorage(inviteIcs(), 'alice@example.org',
    ItipEvent::PARTSTAT_ACCEPTED));
T::is(count($storedDoc->validate(Sabre\VObject\Node::PROFILE_CALDAV)), 0,
    'l\'oggetto archiviato è valido per il profilo CalDAV');

// ICS illeggibile: si restituisce l'originale invece di perdere il contenuto.
T::is(EventWriter::prepareForStorage('non un calendario', 'alice@example.org', 'ACCEPTED'),
    'non un calendario', 'ICS illeggibile restituito invariato');

// -----------------------------------------------------------------------------
T::group('EventWriter — scelta della base con SEQUENCE');

$storedIcs = inviteIcs(['sequence' => '2']);

$newer = ItipParser::parse(inviteIcs(['sequence' => '3']), $myEmails);
T::true(EventWriter::mergeBase($storedIcs, $newer) === $newer->rawIcs(),
    'invito più recente: si adotta l\'invito');

$same = ItipParser::parse(inviteIcs(['sequence' => '2']), $myEmails);
T::is(EventWriter::mergeBase($storedIcs, $same), $storedIcs,
    'stessa versione: si tiene la copia archiviata');

$older = ItipParser::parse(inviteIcs(['sequence' => '1']), $myEmails);
T::true(EventWriter::mergeBase($storedIcs, $older) === null,
    'invito obsoleto: nessuna scrittura, il calendario non torna indietro');

// Copia archiviata illeggibile: l'invito è comunque meglio di niente.
T::true(EventWriter::mergeBase('rovinato', $same) === $same->rawIcs(),
    'copia archiviata illeggibile: si usa l\'invito');

// -----------------------------------------------------------------------------
T::group('EventWriter — nome file');

T::is(EventWriter::filenameFor('abc-123'), 'abc-123.ics', 'UID sicuro usato come nome');
T::is(EventWriter::filenameFor('aBc-123@example.org'), 'aBc-123-example.org.ics',
    'la chiocciola diventa un trattino, il resto è riconoscibile (stessa regola dei contatti)');
T::is(EventWriter::filenameFor(''), 'item.ics', 'UID vuoto: nome di ripiego, mai ".ics"');
T::true(strlen(EventWriter::filenameFor(str_repeat('a', 200))) <= 124, 'UID lunghissimo: nome troncato');
T::true(
    EventWriter::filenameFor(str_repeat('a', 200)) !== EventWriter::filenameFor(str_repeat('a', 201)),
    'due UID lunghi diversi restano distinti (hash di coda)'
);

// La proprietà che conta è che il nome non possa uscire dalla collection, non
// quale forma assuma: si asserisce quella, su UID costruiti per nuocere.
foreach ([
    '../../etc/passwd',
    '..',
    './x',
    '/etc/passwd',
    'a/../../b',
    "x\r\ny",
    'C:\\Windows\\win.ini',
    '%2e%2e%2f',
] as $hostile) {
    $name = EventWriter::filenameFor($hostile);

    $safe = strpos($name, '/') === false
        && strpos($name, '\\') === false
        && strpos($name, '..') === false
        && strpos($name, '.') !== 0
        && substr($name, -4) === '.ics'
        && $name !== '.ics'
        && preg_match('/[\x00-\x1F]/', $name) !== 1;

    T::true($safe, sprintf('UID ostile "%s" -> nome sicuro "%s"',
        addcslashes($hostile, "\r\n"), $name));
}

// -----------------------------------------------------------------------------
T::group('EventWriter — esiti dichiarati');

// Gli esiti sono distinti perché la conferma mostrata all'utente cambia:
// annunciare un salvataggio che non è avvenuto gli farebbe cercare un evento
// inesistente.
T::is(
    [
        EventWriter::ACTION_CREATED,
        EventWriter::ACTION_UPDATED,
        EventWriter::ACTION_DELETED,
        EventWriter::ACTION_STALE,
        EventWriter::ACTION_SKIPPED,
    ],
    ['created', 'updated', 'deleted', 'stale', 'skipped'],
    'gli esiti di store()/cancel() sono cinque e distinti'
);

// -----------------------------------------------------------------------------
T::group('EventWriter — una sola copia per appuntamento (#18)');

// Nextcloud consegna da sé la copia nel calendario predefinito dell'invitato.
// Se l'utente accetta in un altro calendario, cercare l'UID solo lì ne farebbe
// una seconda. La funzione decide cosa fare dato ciò che è stato trovato; le
// richieste vere sono provate dal vivo.
$ACC = ItipEvent::PARTSTAT_ACCEPTED;
$DEC = ItipEvent::PARTSTAT_DECLINED;

T::is(EventWriter::placementFor(true, false, false, $ACC), EventWriter::PLACE_HERE,
    'già nel calendario scelto: si aggiorna lì');
T::is(EventWriter::placementFor(true, true, false, $ACC), EventWriter::PLACE_HERE,
    'già nel calendario scelto: vince, anche se ce n\'è un\'altra altrove');
T::is(EventWriter::placementFor(false, false, false, $ACC), EventWriter::PLACE_CREATE,
    'da nessuna parte (invito esterno): si crea');
T::is(EventWriter::placementFor(false, true, false, $ACC), EventWriter::PLACE_MOVE,
    'consegnata altrove, destinazione propria: si sposta');
T::is(EventWriter::placementFor(false, true, false, ''), EventWriter::PLACE_MOVE,
    'anche solo salvando senza rispondere');
T::is(EventWriter::placementFor(false, true, true, $ACC), EventWriter::PLACE_REPLACE,
    'consegnata altrove, destinazione di un altro utente: una sola copia comunque');
T::is(EventWriter::placementFor(false, true, false, $DEC), EventWriter::PLACE_ANSWER,
    'rifiuto con copia consegnata: si risponde sulla copia, non si sposta');
T::is(EventWriter::placementFor(false, true, true, $DEC), EventWriter::PLACE_ANSWER,
    'rifiuto con destinazione condivisa: idem');
T::is(EventWriter::placementFor(false, false, false, $DEC), EventWriter::PLACE_CREATE,
    'rifiuto senza copie: lo scarto lo decide store(), non questa funzione');

T::is(
    [EventWriter::ADOPT_MOVED, EventWriter::ADOPT_REPLACED, EventWriter::ADOPT_KEPT],
    ['moved', 'replaced', 'kept'],
    'gli esiti dell\'adozione corrispondono alle chiavi dei messaggi (adopted_*)'
);

foreach (['it_IT', 'en_US'] as $lang) {
    $messages = [];
    include __DIR__ . '/../localization/' . $lang . '.inc';

    foreach (['adopted_moved', 'adopted_replaced', 'adopted_kept'] as $key) {
        T::true(isset($messages[$key]) && str_contains($messages[$key], '$from'),
            "$lang: messaggio $key presente e con il nome del calendario");
    }
}

// -----------------------------------------------------------------------------
T::group('ReplyApplier — applicare una risposta ricevuta all\'evento (#21)');

/** Evento dell'organizzatore con due invitati esterni; opzioni per sequenza e ricorrenza. */
$organizerEvent = static function (string $partstat1 = 'NEEDS-ACTION', string $partstat2 = 'NEEDS-ACTION', int $sequence = 0, array $extra = []): string {
    return ics(array_merge([
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//Test//EN',
        'BEGIN:VEVENT',
        'UID:evt-21@example.org',
        'DTSTAMP:20261021T090000Z',
        'DTSTART:20261112T100000Z',
        'DTEND:20261112T110000Z',
        'SUMMARY:Riunione',
        'SEQUENCE:' . $sequence,
        'ORGANIZER;CN=Org:mailto:org@example.org',
        'ATTENDEE;CN=Org;PARTSTAT=ACCEPTED:mailto:org@example.org',
        'ATTENDEE;CN=Uno;PARTSTAT=' . $partstat1 . ';RSVP=TRUE:mailto:uno@example.com',
        'ATTENDEE;CN=Due;PARTSTAT=' . $partstat2 . ';RSVP=TRUE:mailto:due@example.net',
        'END:VEVENT',
    ], $extra, ['END:VCALENDAR']));
};

/** Messaggio di risposta come lo spedisce un client esterno. */
$replyFrom = static function (string $attendee, string $partstat, int $sequence = 0, string $recurrenceId = ''): ItipEvent {
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Ext//EN', 'METHOD:REPLY',
        'BEGIN:VEVENT', 'UID:evt-21@example.org', 'DTSTAMP:20261021T101500Z',
        'DTSTART:20261112T100000Z', 'SEQUENCE:' . $sequence,
    ];

    if ($recurrenceId !== '') {
        $lines[] = 'RECURRENCE-ID:' . $recurrenceId;
    }

    $lines = array_merge($lines, [
        'ORGANIZER:mailto:org@example.org',
        'ATTENDEE;PARTSTAT=' . $partstat . ':mailto:' . $attendee,
        'END:VEVENT', 'END:VCALENDAR',
    ]);

    return ItipParser::parse(ics($lines), ['org@example.org']);
};

$reply = $replyFrom('uno@example.com', 'ACCEPTED');
T::true($reply->isReply(), 'il messaggio è riconosciuto come risposta');

$r = ReplyApplier::applyToIcs($organizerEvent(), $reply, 'uno@example.com', 'ACCEPTED');
$after = unfold((string) $r['ics']);
T::is($r['status'], ReplyApplier::UPDATED, 'lo stato di un invitato esterno si aggiorna');
T::contains($after, 'PARTSTAT=ACCEPTED;RSVP=TRUE;X-ITS-REPLY-DTSTAMP=20261021T101500Z:mailto:uno@example.com', 'la PARTSTAT di chi risponde è ACCEPTED, con il DTSTAMP della risposta');
T::contains($after, 'PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:due@example.net', 'l\'altro invitato resta com\'era');
T::contains($after, 'PARTSTAT=ACCEPTED:mailto:org@example.org', 'l\'organizzatore resta com\'era');
T::contains($after, 'SUMMARY:Riunione', 'le altre proprietà dell\'evento restano');

$r = ReplyApplier::applyToIcs($organizerEvent('ACCEPTED'), $reply, 'uno@example.com', 'ACCEPTED');
T::is([$r['status'], $r['ics']], [ReplyApplier::UNCHANGED, null], 'già accettato: nessuna modifica, nessuna scrittura');

$r = ReplyApplier::applyToIcs($organizerEvent('ACCEPTED'), $replyFrom('uno@example.com', 'DECLINED'), 'uno@example.com', 'DECLINED');
T::is($r['status'], ReplyApplier::UPDATED, 'un invitato che cambia idea (accettato → rifiutato) si aggiorna');
T::contains(unfold((string) $r['ics']), 'PARTSTAT=DECLINED', 'e lo stato nuovo è DECLINED');

$r = ReplyApplier::applyToIcs($organizerEvent(), $replyFrom('uno@example.com', 'TENTATIVE'), 'uno@example.com', 'TENTATIVE');
T::contains(unfold((string) $r['ics']), 'PARTSTAT=TENTATIVE', 'la risposta provvisoria si applica');

$r = ReplyApplier::applyToIcs($organizerEvent(), $reply, 'ALTRO@Example.com', 'ACCEPTED');
T::is($r['status'], ReplyApplier::NO_ATTENDEE, 'un indirizzo che non è fra gli invitati: non si applica');

$r = ReplyApplier::applyToIcs($organizerEvent(), $replyFrom('UNO@EXAMPLE.COM', 'ACCEPTED'), 'UNO@EXAMPLE.COM', 'ACCEPTED');
T::is($r['status'], ReplyApplier::UPDATED, 'maiuscole e minuscole non contano');

foreach (['NEEDS-ACTION', 'DELEGATED', ''] as $notAnswer) {
    $r = ReplyApplier::applyToIcs($organizerEvent(), $reply, 'uno@example.com', $notAnswer);
    T::is($r['status'], ReplyApplier::NO_ATTENDEE, "stato «{$notAnswer}»: non è una risposta, non si applica");
}

// Versione superata: la risposta si riferisce a un orario che non c'è più.
$r = ReplyApplier::applyToIcs($organizerEvent('NEEDS-ACTION', 'NEEDS-ACTION', 3), $replyFrom('uno@example.com', 'ACCEPTED', 1), 'uno@example.com', 'ACCEPTED');
T::is($r['status'], ReplyApplier::STALE, 'SEQUENCE della risposta minore di quella dell\'evento: superata');
$r = ReplyApplier::applyToIcs($organizerEvent('NEEDS-ACTION', 'NEEDS-ACTION', 3), $replyFrom('uno@example.com', 'ACCEPTED', 3), 'uno@example.com', 'ACCEPTED');
T::is($r['status'], ReplyApplier::UPDATED, 'stessa SEQUENCE: si applica');
$r = ReplyApplier::applyToIcs($organizerEvent('NEEDS-ACTION', 'NEEDS-ACTION', 1), $replyFrom('uno@example.com', 'ACCEPTED', 2), 'uno@example.com', 'ACCEPTED');
T::is($r['status'], ReplyApplier::UPDATED, 'SEQUENCE maggiore: si applica');

// Serie ricorrente.
$series = $organizerEvent('NEEDS-ACTION', 'NEEDS-ACTION', 0, [
    'BEGIN:VEVENT', 'UID:evt-21@example.org', 'DTSTAMP:20261021T090000Z', 'RECURRENCE-ID:20261119T100000Z',
    'DTSTART:20261119T110000Z', 'DTEND:20261119T120000Z', 'SUMMARY:Riunione spostata', 'SEQUENCE:0',
    'ORGANIZER;CN=Org:mailto:org@example.org',
    'ATTENDEE;CN=Uno;PARTSTAT=NEEDS-ACTION:mailto:uno@example.com',
    'END:VEVENT',
]);
$r = ReplyApplier::applyToIcs($series, $reply, 'uno@example.com', 'ACCEPTED');
T::is(preg_match_all('/PARTSTAT=ACCEPTED[^:\r\n]*:mailto:uno@example\.com/', unfold((string) $r['ics'])), 2,
    'senza RECURRENCE-ID la risposta vale per tutta la serie: master e eccezione');

$r = ReplyApplier::applyToIcs($series, $replyFrom('uno@example.com', 'ACCEPTED', 0, '20261119T100000Z'), 'uno@example.com', 'ACCEPTED');
$flat = unfold((string) $r['ics']);
T::is($r['status'], ReplyApplier::UPDATED, 'con RECURRENCE-ID si aggiorna l\'eccezione indicata');
T::contains($flat, 'PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:uno@example.com', 'e il master non cambia');

$r = ReplyApplier::applyToIcs($series, $replyFrom('uno@example.com', 'ACCEPTED', 0, '20261126T100000Z'), 'uno@example.com', 'ACCEPTED');
T::is($r['status'], ReplyApplier::OCCURRENCE, 'occorrenza senza eccezione propria: non si crea di nascosto');

$r = ReplyApplier::applyToIcs('non un calendario', $reply, 'uno@example.com', 'ACCEPTED');
T::is($r['status'], ReplyApplier::UNREADABLE, 'ICS archiviato illeggibile: nessuna scrittura');

// Risposta senza ORGANIZER, come la manda Exchange/Outlook secondo le segnalazioni:
// l'organizzatore si verifica sull'evento archiviato, non sul messaggio.
$noOrganizer = ItipParser::parse(ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Ext//EN', 'METHOD:REPLY',
    'BEGIN:VEVENT', 'UID:evt-21@example.org', 'DTSTAMP:20261021T101500Z', 'SEQUENCE:0',
    'ATTENDEE;PARTSTAT=ACCEPTED:mailto:uno@example.com',
    'END:VEVENT', 'END:VCALENDAR',
]), ['org@example.org']);
T::is($noOrganizer->organizer()['email'], '', 'risposta senza ORGANIZER: l\'indirizzo è vuoto, non un errore');
T::is(ReplyApplier::replyingAttendee($noOrganizer, 'uno@example.com')['email'], 'uno@example.com',
    'senza ORGANIZER si riconosce comunque chi risponde');

$mine = ['org@example.org'];
$r = ReplyApplier::applyToIcs($organizerEvent(), $noOrganizer, 'uno@example.com', 'ACCEPTED', $mine);
T::is($r['status'], ReplyApplier::UPDATED, 'senza ORGANIZER nel messaggio: si applica se l\'evento archiviato è dell\'utente');
T::contains(unfold((string) $r['ics']), 'PARTSTAT=ACCEPTED;RSVP=TRUE;X-ITS-REPLY-DTSTAMP=20261021T101500Z:mailto:uno@example.com', 'e lo stato dell\'invitato cambia');

$r = ReplyApplier::applyToIcs($organizerEvent(), $noOrganizer, 'uno@example.com', 'ACCEPTED', ['altro@example.org']);
T::is([$r['status'], $r['ics']], [ReplyApplier::NOT_ORGANIZER, null],
    'evento organizzato da un altro: non si applica, nessuna scrittura');

$r = ReplyApplier::applyToIcs($organizerEvent(), $noOrganizer, 'uno@example.com', 'ACCEPTED', ['ORG@Example.ORG']);
T::is($r['status'], ReplyApplier::NOT_ORGANIZER, 'l\'elenco degli indirizzi dell\'utente va passato già normalizzato');
$r = ReplyApplier::applyToIcs($organizerEvent(), $noOrganizer, 'uno@example.com', 'ACCEPTED', ItipParser::normalizeEmails(['ORG@Example.ORG']));
T::is($r['status'], ReplyApplier::UPDATED, 'normalizzato, le maiuscole non contano');

$withoutOrganizerStored = str_replace('ORGANIZER;CN=Org:mailto:org@example.org', 'X-NOTE:senza organizzatore', $organizerEvent());
$r = ReplyApplier::applyToIcs($withoutOrganizerStored, $noOrganizer, 'uno@example.com', 'ACCEPTED', $mine);
T::is($r['status'], ReplyApplier::NOT_ORGANIZER, 'evento archiviato senza ORGANIZER: non è dell\'utente, non si applica');

$r = ReplyApplier::applyToIcs($organizerEvent(), $reply, 'uno@example.com', 'ACCEPTED');
T::is($r['status'], ReplyApplier::UPDATED, 'senza l\'elenco degli indirizzi il comportamento di prima non cambia');

// DTSTAMP: una risposta più vecchia di una già applicata non vale (RFC 5546 §2.1.5).
// Accade se l'invitato accetta e poi rifiuta, e si rilegge la mail dell'«accetto».
$replyAt = static function (string $attendee, string $partstat, string $stamp): ItipEvent {
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Ext//EN', 'METHOD:REPLY', 'BEGIN:VEVENT', 'UID:evt-21@example.org'];

    if ($stamp !== '') {
        $lines[] = 'DTSTAMP:' . $stamp;
    }

    return ItipParser::parse(ics(array_merge($lines, [
        'SEQUENCE:0', 'ORGANIZER:mailto:org@example.org',
        'ATTENDEE;PARTSTAT=' . $partstat . ':mailto:' . $attendee,
        'END:VEVENT', 'END:VCALENDAR',
    ])), ['org@example.org']);
};

T::is($replyAt('uno@example.com', 'ACCEPTED', '20261027T100000Z')->dtstamp(), '20261027T100000Z', 'il DTSTAMP del messaggio si legge');
T::is($replyAt('uno@example.com', 'ACCEPTED', '')->dtstamp(), '', 'senza DTSTAMP: stringa vuota');

$r1 = ReplyApplier::applyToIcs($organizerEvent(), $replyAt('uno@example.com', 'ACCEPTED', '20261027T100000Z'), 'uno@example.com', 'ACCEPTED', $mine);
T::is($r1['status'], ReplyApplier::UPDATED, 'prima risposta: si applica');
T::contains(unfold((string) $r1['ics']), 'X-ITS-REPLY-DTSTAMP=20261027T100000Z', 'il DTSTAMP applicato si ricorda sull\'ATTENDEE');
T::is(substr_count(unfold((string) $r1['ics']), 'X-ITS-REPLY-DTSTAMP'), 1, 'e solo su chi ha risposto, non sugli altri invitati');

$r2 = ReplyApplier::applyToIcs((string) $r1['ics'], $replyAt('uno@example.com', 'DECLINED', '20261027T110000Z'), 'uno@example.com', 'DECLINED', $mine);
T::is($r2['status'], ReplyApplier::UPDATED, 'risposta più recente con stato diverso: si applica');
T::contains(unfold((string) $r2['ics']), 'X-ITS-REPLY-DTSTAMP=20261027T110000Z', 'e il DTSTAMP ricordato avanza');

$r3 = ReplyApplier::applyToIcs((string) $r2['ics'], $replyAt('uno@example.com', 'ACCEPTED', '20261027T100000Z'), 'uno@example.com', 'ACCEPTED', $mine);
T::is([$r3['status'], $r3['ics']], [ReplyApplier::OUTDATED, null], 'l\'«accetto» riletto dopo il «rifiuto»: più vecchio, non si applica e non si scrive');

$r4 = ReplyApplier::applyToIcs((string) $r2['ics'], $replyAt('uno@example.com', 'DECLINED', '20261027T110000Z'), 'uno@example.com', 'DECLINED', $mine);
T::is($r4['status'], ReplyApplier::UNCHANGED, 'stessa risposta riletta: già aggiornato, non «superata»');

$r5 = ReplyApplier::applyToIcs($organizerEvent('ACCEPTED'), $replyAt('uno@example.com', 'DECLINED', '20261027T090000Z'), 'uno@example.com', 'DECLINED', $mine);
T::is($r5['status'], ReplyApplier::UPDATED, 'nessun DTSTAMP ricordato (stato messo da altri canali): si applica');

$r6 = ReplyApplier::applyToIcs($organizerEvent(), $replyAt('uno@example.com', 'ACCEPTED', ''), 'uno@example.com', 'ACCEPTED', $mine);
T::is($r6['status'], ReplyApplier::UPDATED, 'risposta senza DTSTAMP: si applica comunque');
T::notContains(unfold((string) $r6['ics']), 'X-ITS-REPLY-DTSTAMP', 'e non si inventa un DTSTAMP da ricordare');

T::true(ReplyApplier::isOlder('20261027T100000Z', '20261027T110000Z'), 'isOlder: prima di');
T::false(ReplyApplier::isOlder('20261027T110000Z', '20261027T100000Z'), 'isOlder: dopo');
T::false(ReplyApplier::isOlder('20261027T100000Z', '20261027T100000Z'), 'isOlder: uguale non è più vecchio');
T::false(ReplyApplier::isOlder('', '20261027T100000Z'), 'isOlder: senza DTSTAMP della risposta non blocca');
T::false(ReplyApplier::isOlder('20261027T100000Z', ''), 'isOlder: senza DTSTAMP ricordato non blocca');
T::false(ReplyApplier::isOlder('non una data', '20261027T100000Z'), 'isOlder: formato illeggibile non blocca');
T::true(ReplyApplier::isOlder('20261026T235959Z', '20261027T000000Z'), 'isOlder: a cavallo del giorno');

// Chi risponde e fiducia nel mittente.
T::is(ReplyApplier::replyingAttendee($reply, 'uno@example.com')['email'], 'uno@example.com',
    'una sola ATTENDEE: è chi risponde');
$two = ItipParser::parse(ics([
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'METHOD:REPLY', 'BEGIN:VEVENT', 'UID:evt-21@example.org',
    'DTSTAMP:20261021T101500Z', 'DTSTART:20261112T100000Z', 'ORGANIZER:mailto:org@example.org',
    'ATTENDEE;PARTSTAT=ACCEPTED:mailto:uno@example.com',
    'ATTENDEE;PARTSTAT=DECLINED:mailto:due@example.net',
    'END:VEVENT', 'END:VCALENDAR',
]), ['org@example.org']);
T::is(ReplyApplier::replyingAttendee($two, 'due@example.net')['email'], 'due@example.net',
    'più ATTENDEE: solo quella che coincide con il mittente');
T::is(ReplyApplier::replyingAttendee($two, 'altro@example.com'), null,
    'più ATTENDEE e mittente che non coincide con nessuna: nessuna scelta, non si indovina');
T::is(ReplyApplier::replyingAttendee($two, ''), null, 'più ATTENDEE e mittente ignoto: nessuna scelta');

T::true(ReplyApplier::senderMatches('uno@example.com', 'uno@example.com'), 'mittente = invitato');
T::true(ReplyApplier::senderMatches('Uno@Example.COM', 'mailto:uno@example.com'), 'confronto normalizzato');
T::false(ReplyApplier::senderMatches('altro@example.com', 'uno@example.com'), 'mittente diverso dall\'invitato: non passa');
T::false(ReplyApplier::senderMatches('', 'uno@example.com'), 'mittente ignoto: non passa');
T::false(ReplyApplier::senderMatches('segretaria@example.com', 'uno@example.com'),
    'un delegato che risponde per un altro non passa: lo decide l\'organizzatore');

foreach (['it_IT', 'en_US'] as $lang) {
    $labels = [];
    $messages = [];
    include __DIR__ . '/../localization/' . $lang . '.inc';

    foreach (['reply_applied', 'reply_unchanged', 'reply_stale', 'reply_occurrence', 'reply_not_invited',
        'reply_not_found', 'reply_not_organizer', 'reply_no_attendee', 'reply_no_uid', 'reply_outdated', 'reply_sender_mismatch', 'applying_reply'] as $key) {
        T::true(isset($messages[$key]) && $messages[$key] !== '', "$lang: messaggio $key presente");
    }

    T::true(isset($labels['apply_reply']), "$lang: etichetta del pulsante presente");
}

// -----------------------------------------------------------------------------
T::group('ReplyScanner — quali messaggi guardare quando arriva posta (#22)');

T::is(ReplyScanner::pickUids([5, 9, 7], 4, 25), [5, 7, 9], 'gli UID nuovi, dal più vecchio al più nuovo');
T::is(ReplyScanner::pickUids(['12', '15'], 10, 25), [12, 15], 'il server può rispondere con stringhe: si leggono come numeri');
T::is(ReplyScanner::pickUids([3, 3, 8, 8], 0, 25), [3, 8], 'un UID ripetuto vale una volta');
T::is(ReplyScanner::pickUids([], 4, 25), [], 'nessun risultato: niente da leggere');

// `UID n:*` risponde sempre con almeno l'ultimo messaggio, anche se è già stato visto.
T::is(ReplyScanner::pickUids([41], 41, 25), [], 'l\'ultimo messaggio già visto non si rilegge a ogni refresh');
T::is(ReplyScanner::pickUids([40, 41], 41, 25), [], 'tutto già visto: niente');
T::is(ReplyScanner::pickUids([42], 41, 25), [42], 'solo oltre l\'ultimo visto');

// Una casella con centinaia di non letti non diventa una lettura completa.
T::is(ReplyScanner::pickUids(range(1, 100), 0, 5), [96, 97, 98, 99, 100], 'oltre il massimo si tengono i più recenti');
T::is(count(ReplyScanner::pickUids(range(1, 100), 0, 25)), 25, 'il massimo di serie limita il lavoro di un refresh');
T::is(ReplyScanner::pickUids([1, 2, 3], 0, 0), [1, 2, 3], 'massimo 0: nessun limite');

$now = new \DateTimeImmutable('2026-10-27 15:00:00', new \DateTimeZone('Europe/Rome'));
T::is(ReplyScanner::sinceCriteria(14, $now), 'UNSEEN SINCE 13-Oct-2026', 'recupero: non letti degli ultimi 14 giorni');
T::is(ReplyScanner::sinceCriteria(14, new \DateTimeImmutable('2026-03-05')), 'UNSEEN SINCE 19-Feb-2026', 'a cavallo del mese');
T::is(ReplyScanner::sinceCriteria(0, $now), 'UNSEEN SINCE 26-Oct-2026', 'meno di un giorno vale un giorno');
T::is(ReplyScanner::sinceCriteria(14, new \DateTimeImmutable('2026-01-03')), 'UNSEEN SINCE 20-Dec-2025', 'a cavallo dell\'anno');
T::is(ReplyScanner::afterCriteria(41), 'UID 42:*', 'incrementale: dopo l\'ultimo UID visto');

T::true(ReplyScanner::due(0, 1000, 30), 'mai scansionato: è ora');
T::false(ReplyScanner::due(1000, 1010, 30), 'dopo 10 secondi: troppo presto');
T::false(ReplyScanner::due(1000, 1029, 30), 'a 29 secondi: troppo presto');
T::true(ReplyScanner::due(1000, 1030, 30), 'a 30 secondi: è ora');
T::true(ReplyScanner::due(1000, 5000, 30), 'molto tempo dopo: è ora');
T::true(ReplyScanner::due(2000, 1000, 30), 'orologio tornato indietro: meglio una lettura in più');
T::true(ReplyScanner::due(1000, 1001, 0), 'intervallo nullo vale un secondo, non zero');

T::true(ReplyScanner::stateIsValid(['validity' => 1700, 'last' => 41], 1700), 'stato della sessione valido');
T::false(ReplyScanner::stateIsValid(['validity' => 1700, 'last' => 41], 1701), 'UIDVALIDITY cambiata: gli UID di prima non valgono');
T::false(ReplyScanner::stateIsValid(null, 1700), 'nessuno stato: si fa il recupero');
T::false(ReplyScanner::stateIsValid(['validity' => 1700], 1700), 'stato incompleto: si fa il recupero');
T::false(ReplyScanner::stateIsValid(['validity' => 0, 'last' => 0], 0), 'casella senza UIDVALIDITY: non ci si fida');
T::false(ReplyScanner::stateIsValid('x', 1700), 'stato non valido: si fa il recupero');

// -----------------------------------------------------------------------------
T::group('ReplyBuilder — costruzione della risposta');

$replyRaw = ReplyBuilder::build($event, 'alice@example.org', ItipEvent::PARTSTAT_ACCEPTED, 'Alice Rossi');
$reply    = unfold($replyRaw);

T::contains($reply, 'METHOD:REPLY', 'METHOD:REPLY presente');
T::contains($reply, 'UID:aBc-123@example.org', 'UID identico a quello della richiesta');
T::contains($reply, 'PARTSTAT=ACCEPTED', 'PARTSTAT della risposta');
T::contains($reply, 'mailto:alice@example.org', 'partecipante che risponde');
T::contains($reply, 'ORGANIZER', 'ORGANIZER riportato');
T::contains($reply, 'mailto:bob@partner.example.net', 'indirizzo dell\'organizzatore');
// Il `;` di REQUEST-STATUS è un separatore di valore strutturato: se venisse
// escapato (`2.0\;Success`) l'organizzatore leggerebbe un codice inesistente.
T::contains($reply, 'REQUEST-STATUS:2.0;Success', 'REQUEST-STATUS presente');
T::notContains($reply, '2.0\\;Success', 'il separatore di REQUEST-STATUS non è escapato');
T::contains($reply, 'SEQUENCE:0', 'SEQUENCE della richiesta');
T::contains($reply, 'BEGIN:VTIMEZONE', 'VTIMEZONE copiato, i TZID restano risolvibili');
T::contains($reply, 'DTSTART;TZID=Europe/Rome:20260315T100000', 'DTSTART copiato con il TZID');

// Solo il partecipante che risponde: l'elenco completo verrebbe letto come un
// tentativo di modificare i partecipanti.
T::is(substr_count($reply, 'ATTENDEE'), 1, 'un solo ATTENDEE nella risposta');
T::notContains($reply, 'carol@example.org', 'gli altri partecipanti non compaiono');

// La risposta deve essere un documento conforme. Si valida SENZA il profilo
// CalDAV: quel profilo vieta METHOD, che in un messaggio iTip è obbligatorio.
// Applicarlo qui segnalerebbe come difetto proprio la proprietà che serve.
$parsedReply = ItipParser::read($replyRaw);
T::true($parsedReply !== null, 'la risposta è un iCalendar valido');
T::is(count($parsedReply->validate()), 0, 'la risposta non produce segnalazioni di validazione');
T::is((string) $parsedReply->METHOD, 'REPLY', 'METHOD:REPLY presente nel documento riletto');

// Risposta a una singola occorrenza.
$occurrenceReply = unfold(ReplyBuilder::build($single, 'alice@example.org',
    ItipEvent::PARTSTAT_DECLINED));
T::contains($occurrenceReply, 'RECURRENCE-ID:20260309T090000Z',
    'RECURRENCE-ID riportato: la risposta vale per la singola occorrenza');
T::contains($occurrenceReply, 'PARTSTAT=DECLINED', 'rifiuto della singola occorrenza');
T::notContains($occurrenceReply, 'CN=', 'senza nome non si inventa un CN');

// -----------------------------------------------------------------------------
T::group('ReplyBuilder — oggetto della mail');

$labels = ['accepted' => 'Accettato', 'declined' => 'Rifiutato', 'tentative' => 'Forse'];

T::is(ReplyBuilder::subjectFor('ACCEPTED', 'Riunione', $labels), 'Accettato: Riunione', 'oggetto accettazione');
T::is(ReplyBuilder::subjectFor('DECLINED', 'Riunione', $labels), 'Rifiutato: Riunione', 'oggetto rifiuto');
T::is(ReplyBuilder::subjectFor('TENTATIVE', 'Riunione', $labels), 'Forse: Riunione', 'oggetto provvisorio');
T::is(ReplyBuilder::subjectFor('ACCEPTED', '', $labels), 'Accettato', 'senza titolo: solo il prefisso');
T::is(ReplyBuilder::subjectFor('COSA-STRANA', 'Riunione', $labels), 'Accettato: Riunione',
    'PARTSTAT ignoto: si ricade su accettato invece di produrre un oggetto vuoto');

// -----------------------------------------------------------------------------
T::group('ReplyMessage — mail che trasporta la risposta');

// Mail_mime arriva col vendor di Roundcube. In un ambiente che ha solo
// sabre/vobject il gruppo si salta dicendolo: un fallimento qui sembrerebbe un
// difetto del messaggio e sarebbe invece una dipendenza mancante.
if (!class_exists(\Mail_mime::class)) {
    echo "  (saltato: Mail_mime non disponibile, eseguire i test nel container Roundcube)\n";
} else {
    // Regressione: la prima versione chiamava Mail_mime::getFrom(), che non
    // esiste. La risposta non partiva mai e l'utente vedeva comunque "Invito
    // accettato", mentre l'organizzatore lo vedeva ancora in attesa.
    $mail = ReplyMessage::compose([
        'from'       => 'test@example.org',
        'from_name'  => 'Rossi, Niccolò',
        'to'         => 'mailto:Organizer@Example.NET',
        'subject'    => 'Accettato: Riunione',
        'text'       => 'Ho accettato l\'invito.',
        'ics'        => $replyRaw,
        'message_id' => '<abc.123@example.org>',
        'date'       => 'Thu, 10 Sep 2026 15:00:00 +0200',
    ]);

    $headers = $mail->txtHeaders();
    $body    = $mail->get();
    $raw     = $headers . "\r\n" . $body;

    T::contains($headers, 'multipart/alternative', 'testo e calendario sono alternative, come in Outlook');
    T::contains($raw, 'text/calendar; method=REPLY', 'la parte di calendario dichiara method=REPLY');
    T::contains($raw, 'charset=UTF-8', 'charset UTF-8 dichiarato');
    T::contains($raw, 'text/plain', 'c\'è anche il testo leggibile');
    T::contains($headers, 'To: organizer@example.net', 'destinatario normalizzato, senza mailto:');
    T::contains($headers, '<test@example.org>', 'mittente = indirizzo del partecipante');
    T::notContains($headers, 'Rossi, Niccolò <', 'il nome con la virgola non resta nudo: sarebbero due indirizzi');
    T::contains($headers, 'Message-ID: <abc.123@example.org>', 'Message-ID presente');
    T::contains($headers, 'Date: Thu, 10 Sep 2026 15:00:00 +0200', 'Date presente');
    T::notContains($raw, 'Content-Disposition: attachment', 'la risposta non è un allegato da scaricare');

    $decoded = quoted_printable_decode($body);
    T::contains(unfold(str_replace("=\r\n", '', $decoded)), 'METHOD:REPLY', 'l\'ICS arriva intatto nel corpo');

    // Iniezione di header: il titolo dell'invito lo sceglie chi invita.
    $hostile = ReplyMessage::compose([
        'from'    => 'test@example.org',
        'to'      => 'organizer@example.net',
        'subject' => "Accettato: Riunione\r\nBcc: vittima@example.com",
        'text'    => 'x',
        'ics'     => $replyRaw,
    ]);

    T::notContains($hostile->txtHeaders(), "\r\nBcc:", 'un CRLF nell\'oggetto non crea un header Bcc');

    $threw = false;

    try {
        ReplyMessage::compose([
            'from'    => 'test@example.org',
            'to'      => "organizer@example.net\r\nBcc: vittima@example.com",
            'subject' => 'x',
            'text'    => 'x',
            'ics'     => $replyRaw,
        ]);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }

    T::true($threw, 'destinatario ostile: nessuna mail composta');
}

// -----------------------------------------------------------------------------
echo "\n";

if (T::$failed === 0) {
    echo "\033[32m" . T::$passed . " test superati.\033[0m\n";
    exit(0);
}

echo "\033[31m" . T::$failed . " test falliti\033[0m, " . T::$passed . " superati.\n";
exit(1);
