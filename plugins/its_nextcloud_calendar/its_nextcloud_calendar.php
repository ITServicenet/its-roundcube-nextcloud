<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — inviti di calendario dentro la posta.
 *
 * Fasi 4 e 5 del piano: riconoscere un messaggio iTip, mostrarne il contenuto,
 * archiviarlo su un calendario Nextcloud (personale o condiviso, purché
 * scrivibile) e rispondere all'organizzatore.
 *
 * Tre scelte di sicurezza governano il file, tutte deliberate:
 *
 *   1. **L'ICS non arriva mai dal client.** Il browser manda solo i riferimenti
 *      del messaggio (cartella, uid, parte MIME); il server rilegge l'allegato
 *      dalla mailbox. Accettare l'ICS dal client permetterebbe di far scrivere a
 *      Roundcube un evento arbitrario nel calendario dell'utente.
 *   2. **Il calendario di destinazione si risolve per id opaco** contro l'elenco
 *      dell'utente (`Client::calendarById`), mai componendo un href da un
 *      parametro. Senza questo controllo si potrebbe scrivere
 *      nel calendario di un altro utente.
 *   3. **Si risponde solo se l'utente è fra i partecipanti.** Una risposta a nome
 *      di terzi non ha significato e l'organizzatore la scarterebbe.
 *
 * @license AGPL-3.0-or-later.
 */

declare(strict_types=1);

use ITS\Nextcloud\Calendar as NcCalendar;
use ITS\Nextcloud\Calendar\EventWriter;
use ITS\Nextcloud\Calendar\ItipEvent;
use ITS\Nextcloud\Calendar\ItipParser;
use ITS\Nextcloud\Calendar\ReplyApplier;
use ITS\Nextcloud\Calendar\ReplyBuilder;
use ITS\Nextcloud\Calendar\ReplyMessage;
use ITS\Nextcloud\Calendar\ReplyScanner;
use ITS\Nextcloud\NcAuthException;
use ITS\Nextcloud\NcException;
use ITS\Nextcloud\NcForbiddenException;
use ITS\Nextcloud\NcServerMessageException;

class its_nextcloud_calendar extends rcube_plugin
{
    public $task = 'mail|settings';

    /** @var rcmail */
    private $rc;

    /** @var its_nextcloud|null */
    private $core;

    /** Invito trovato nel messaggio in visualizzazione. */
    private ?ItipEvent $event = null;

    /** Riferimenti del messaggio da cui rileggere l'ICS. */
    private array $source = [];

    /** Il pannello va inserito una volta sola: l'hook scatta per ogni parte. */
    private bool $panelDone = false;

    /** Indirizzo del mittente del messaggio in visualizzazione, normalizzato. */
    private string $sender = '';

    /** Il corpo contiene i pulsanti di risposta dell'organizzatore. */
    private bool $organizerLinks = false;

    /**
     * Byte del corpo esaminati alla ricerca di quei pulsanti.
     *
     * Stanno in cima al messaggio: leggere per intero una lunga catena di
     * risposte citate costerebbe senza aggiungere nulla.
     */
    private const SCAN_BYTES = 262144;

    /** La scansione della posta nuova è già girata in questa richiesta. */
    private bool $scanned = false;

    /**
     * Gancio con cui un altro plugin può vietare la scansione (`allowed = false`). Il nome è un accordo
     * con its_nextcloud_mbox: un test di quel plugin controlla che i due coincidano.
     */
    public const SCAN_HOOK = 'its_nextcloud_calendar_scan';

    /** Sessione: ultimo UID visto e UIDVALIDITY della casella. */
    private const SCAN_STATE = 'its_nextcloud_calendar_scan';

    /** Sessione: quando è girata l'ultima scansione (timestamp). */
    private const SCAN_LAST = 'its_nextcloud_calendar_scan_last';

    /** Secondi dopo i quali una scansione smette e riprende al giro successivo. */
    private const SCAN_BUDGET_SECONDS = 8;

    /** Secondi minimi fra due scansioni avviate dal solo caricamento della lista. */
    private const SCAN_MIN_SECONDS = 30;

    /** Sessione: fino a quando la scansione è sospesa (credenziale mancante o rifiutata). */
    private const SCAN_PAUSE = 'its_nextcloud_calendar_scan_pause';

    /** Secondi di sospensione dopo un rifiuto di Nextcloud. */
    private const SCAN_PAUSE_SECONDS = 600;

    /** Esito della risposta via SMTP: non dovuta, spedita, non riuscita. */
    private const REPLY_NONE   = 'none';
    private const REPLY_SENT   = 'sent';
    private const REPLY_FAILED = 'failed';

    public function init(): void
    {
        $this->rc = rcmail::get_instance();

        $this->require_plugin('its_nextcloud');

        $core = $this->rc->plugins->get_plugin('its_nextcloud');

        if (!$core instanceof its_nextcloud || !$core->isAvailable()) {
            return;
        }

        // sabre/vobject arriva col `vendor/` di Roundcube. Se manca, ogni ICS
        // risulterebbe non interpretabile e il pannello non comparirebbe mai:
        // un guasto indistinguibile da "nessun messaggio contiene inviti".
        // Meglio disattivarsi dicendolo, una volta, nel log.
        if (!class_exists('Sabre\\VObject\\Reader')) {
            $core->client()->log(
                'its_nextcloud_calendar disattivato: sabre/vobject non disponibile. '
                . 'Va installato nel vendor di Roundcube (composer require sabre/vobject).',
                'error'
            );

            return;
        }

        $this->core = $core;

        its_nextcloud::registerLibrary('ITS\\Nextcloud\\Calendar\\', __DIR__ . '/lib/');

        $this->add_texts('localization/', true);

        $this->register_action('plugin.its_nextcloud_calendar.calendars', [$this, 'actionCalendars']);
        $this->register_action('plugin.its_nextcloud_calendar.rsvp', [$this, 'actionRsvp']);
        $this->register_action('plugin.its_nextcloud_calendar.applyreply', [$this, 'actionApplyReply']);

        if ($this->rc->task === 'settings') {
            $this->add_hook('preferences_list', [$this, 'preferencesList']);
            $this->add_hook('preferences_save', [$this, 'preferencesSave']);

            return;
        }

        if (in_array($this->rc->action, ['show', 'preview'], true)) {
            $this->add_hook('message_load', [$this, 'messageLoad']);
            $this->add_hook('message_body_prefix', [$this, 'messageBodyPrefix']);
            $this->add_hook('render_page', [$this, 'renderPage']);
        }

        // Posta nuova mentre Roundcube è aperto: `check-recent` e `refresh` sono le
        // richieste periodiche della lista messaggi.
        if ($this->rc->task === 'mail'
            && in_array($this->rc->action, ['refresh', 'check-recent'], true)
            && $this->scanEnabled()
        ) {
            $this->add_hook('new_messages', [$this, 'scanOnNewMessages']);
            $this->add_hook('refresh', [$this, 'scanOnRefresh']);
        }

        // Il timer di Roundcube non basta: se la scheda è in secondo piano o il browser
        // la sospende, nessun refresh parte, e la scansione non scatta nemmeno
        // ricaricando la pagina. Si aggancia anche al caricamento della lista messaggi
        // (con un limite di frequenza) e, nel browser, al ritorno sulla scheda.
        if ($this->rc->task === 'mail' && $this->scanEnabled()) {
            if ($this->rc->action === 'list') {
                $this->add_hook('messages_list', [$this, 'scanOnList']);
            }

            if ($this->rc->action === '') {
                $this->add_hook('render_page', [$this, 'renderMailList']);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Riconoscimento dell'invito
    // -------------------------------------------------------------------------

    /**
     * Cerca una parte `text/calendar` nel messaggio appena caricato.
     *
     * Il riconoscimento avviene qui e non nel rendering perché serve anche a
     * decidere se caricare asset e etichette.
     */
    public function messageLoad(array $args): array
    {
        $message = $args['object'] ?? null;

        if (!$message instanceof rcube_message) {
            return $args;
        }

        $part = $this->findCalendarPart($message);

        if ($part === null) {
            return $args;
        }

        $ics = $this->readPart($message, $part->mime_id);

        if ($ics === '') {
            return $args;
        }

        $event = $this->parseInvite($ics);

        if ($event === null) {
            // Il pannello non compare e nessuno saprebbe perché: una riga lo dice.
            $this->log('parte di calendario non interpretabile: nessun VEVENT leggibile', 'info');

            return $args;
        }

        $this->event  = $event;
        $this->sender = self::senderOf($message);
        $this->source = [
            'uid'  => (string) $message->uid,
            'mbox' => (string) $message->folder,
            'part' => (string) $part->mime_id,
        ];

        $this->organizerLinks = $this->detectOrganizerLinks($message);

        return $args;
    }

    /**
     * Il messaggio contiene i pulsanti di risposta dell'organizzatore?
     *
     * Quei link puntano al server di chi ha invitato e aggiornano SOLO la sua
     * copia dell'evento: chi li usa crede di aver accettato e nel proprio
     * calendario non trova nulla. Non possiamo cambiare cosa fa un link verso un
     * altro server — possiamo dirlo.
     *
     * La scansione è limitata ai primi byte del corpo: i pulsanti stanno in cima
     * al messaggio, e leggere per intero un messaggio con una lunga catena di
     * risposte citate costerebbe senza aggiungere nulla.
     */
    private function detectOrganizerLinks(rcube_message $message): bool
    {
        $extra = (array) $this->rc->config->get('its_nextcloud_calendar_scheduling_patterns', []);
        $parts = is_array($message->mime_parts ?? null) ? $message->mime_parts : [];

        foreach ($parts as $part) {
            if (!is_object($part) || !isset($part->mime_id)) {
                continue;
            }

            if (!in_array(self::mimeType($part), ['text/html', 'text/plain'], true)) {
                continue;
            }

            try {
                $body = $message->get_part_body($part->mime_id, false, self::SCAN_BYTES);
            } catch (\Throwable $e) {
                continue;
            }

            if (is_string($body) && ItipParser::hasSchedulingLinks($body, $extra)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parte di calendario del messaggio.
     *
     * Si accetta anche un `.ics` inviato come `application/octet-stream`: diversi
     * mittenti lo fanno, e rifiutarlo significherebbe non mostrare l'invito
     * proprio con quei mittenti.
     *
     * @return rcube_message_part|null
     */
    private function findCalendarPart(rcube_message $message)
    {
        $parts = array_merge(
            is_array($message->mime_parts ?? null) ? $message->mime_parts : [],
            is_array($message->attachments ?? null) ? $message->attachments : []
        );

        $fallback = null;

        foreach ($parts as $part) {
            if (!is_object($part) || !isset($part->mime_id)) {
                continue;
            }

            if (self::mimeType($part) === 'text/calendar') {
                return $part;
            }

            if ($fallback === null && self::isIcsFile($part)) {
                $fallback = $part;
            }
        }

        return $fallback;
    }

    /** Tipo MIME di una parte, in minuscolo (`text/calendar`, `text/html`...). */
    private static function mimeType($part): string
    {
        return strtolower((string) ($part->ctype_primary ?? ''))
            . '/' . strtolower((string) ($part->ctype_secondary ?? ''));
    }

    /** Allegato `.ics` spedito con un tipo generico (`application/octet-stream`). */
    private static function isIcsFile($part): bool
    {
        return substr(strtolower((string) ($part->filename ?? '')), -4) === '.ics';
    }

    /**
     * Legge una parte come testo.
     *
     * `formatted = true` per la conversione di charset: un ICS può essere
     * ISO-8859-1 e leggerlo come UTF-8 corromperebbe i nomi. La normalizzazione
     * dei fine-riga che ne consegue è irrilevante, perché l'ICS che archiviamo
     * viene riserializzato da vobject con i CRLF richiesti dalla RFC.
     */
    private function readPart(rcube_message $message, string $mimeId): string
    {
        try {
            $body = $message->get_part_body($mimeId, true);
        } catch (\Throwable $e) {
            return '';
        }

        return is_string($body) ? $body : '';
    }

    /**
     * Interpreta un ICS dal punto di vista dell'utente corrente.
     *
     * Unico punto d'ingresso, usato sia per il pannello sia per l'azione: le due
     * letture devono riconoscere lo stesso partecipante e le stesse date.
     */
    private function parseInvite(string $ics): ?ItipEvent
    {
        return ItipParser::parse($ics, $this->myEmails(), $this->userTimezone());
    }

    /**
     * Fuso dell'utente: preferenza personale, altrimenti il default
     * dell'installazione.
     *
     * Serve per gli orari "floating" degli inviti, che sono ora locale di chi li
     * legge. Gli orari con un fuso esplicito non ne dipendono.
     */
    private function userTimezone(): ?\DateTimeZone
    {
        try {
            return new \DateTimeZone((string) $this->rc->config->get('timezone'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Indirizzi di tutte le identità dell'utente, normalizzati. */
    private function myEmails(): array
    {
        $emails = [];

        foreach ((array) $this->rc->user->list_emails() as $identity) {
            if (isset($identity['email'])) {
                $emails[] = (string) $identity['email'];
            }
        }

        return ItipParser::normalizeEmails($emails);
    }

    // -------------------------------------------------------------------------
    // Pannello
    // -------------------------------------------------------------------------

    /** Inietta asset ed etichette quando c'è un invito da mostrare. */
    public function renderPage(array $args): array
    {
        if ($this->event === null) {
            return $args;
        }

        $this->include_script('assets/calendar.js');
        $this->include_stylesheet($this->local_skin_path() . '/calendar.css');

        $this->rc->output->add_label(
            'its_nextcloud_calendar.accept',
            'its_nextcloud_calendar.tentative',
            'its_nextcloud_calendar.decline',
            'its_nextcloud_calendar.save_only',
            'its_nextcloud_calendar.remove',
            'its_nextcloud_calendar.saving',
            'its_nextcloud_calendar.loading_calendars',
            'its_nextcloud_calendar.no_writable_calendar',
            'its_nextcloud_calendar.choose_calendar',
            'its_nextcloud_calendar.do_not_add',
            'its_nextcloud_calendar.apply_reply',
            'its_nextcloud_calendar.applying_reply'
        );

        // Al client serve solo sapere quali pulsanti disegnare: i dati
        // dell'invito sono già nel pannello costruito lato server, e l'azione
        // rilegge comunque l'ICS dalla mailbox.
        // Per una risposta ricevuta il client sa solo se può applicarla e come:
        // `auto` all'apertura, `manual` con un pulsante. La decisione vera si
        // ripete sul server, nell'azione.
        $apply = null;

        if ($this->event->isReply()) {
            $check = $this->replyCheck($this->event, $this->sender);
            $apply = ['ok' => $check['ok'], 'mode' => $this->applyMode()];

            // Con la modalità `never` il motivo è vuoto e non c'è nulla da spiegare.
            if (!$check['ok'] && $check['reason'] !== '') {
                $this->logReply('non applicabile', $this->event, $this->sender, $check['reason']);
            }
        }

        $this->rc->output->set_env('its_nextcloud_calendar', [
            'source'    => $this->source,
            'method'    => $this->event->method(),
            'can_reply' => $this->canReply($this->event),
            'apply'     => $apply,
        ]);

        return $args;
    }

    /**
     * L'utente può rispondere a questo invito?
     *
     * Serve sia al pannello sia al controllo lato azione: la UI nasconde i
     * pulsanti, ma la decisione va ripetuta sul server, perché la richiesta può
     * arrivare comunque.
     */
    private function canReply(ItipEvent $event): bool
    {
        if (!$event->isAddressedToMe()) {
            return false;
        }

        if ($event->isOrganizedByMe($this->myEmails())) {
            return false;
        }

        return $event->isRequest() || $event->isCancel();
    }

    // -------------------------------------------------------------------------
    // Risposte ricevute (METHOD:REPLY)
    // -------------------------------------------------------------------------

    /**
     * Indirizzo del mittente di un messaggio, normalizzato.
     *
     * Serve a una sola cosa, ma decisiva: confrontarlo con l'invitato che
     * risponde. Una mail si falsifica, e senza questo confronto chiunque potrebbe
     * cambiare lo stato di un altro.
     */
    private static function senderOf(rcube_message $message): string
    {
        $mailto = is_array($message->sender) ? (string) ($message->sender['mailto'] ?? '') : '';

        if ($mailto === '' && !empty($message->headers->from)) {
            $list   = rcube_mime::decode_address_list((string) $message->headers->from, 1, false);
            $first  = reset($list);
            $mailto = is_array($first) ? (string) ($first['mailto'] ?? '') : '';
        }

        return ItipParser::normalizeEmail($mailto);
    }

    /**
     * Come applicare le risposte ricevute: `auto`, `manual` o `never`.
     *
     * `auto` è l'impostazione di serie: l'organizzatore vuole che l'accettazione di
     * un invitato esterno compaia nell'evento senza altri passaggi. `manual` mette
     * un pulsante nel riquadro; `never` non applica nulla.
     */
    private function applyMode(): string
    {
        $mode = strtolower((string) $this->rc->config->get('its_nextcloud_calendar_apply_replies', 'auto'));

        return in_array($mode, ['auto', 'manual', 'never'], true) ? $mode : 'auto';
    }

    /**
     * Si può applicare questa risposta? Se no, perché.
     *
     * Serve sia al pannello sia all'azione, che lo ripete: la UI nasconde il
     * pulsante, ma la richiesta può arrivare comunque.
     *
     * @return array{ok:bool,reason:string,vars:array<string,string>,attendee:?array}
     */
    private function replyCheck(ItipEvent $event, string $sender): array
    {
        $no = static fn (string $reason, array $vars = []): array => [
            'ok' => false, 'reason' => $reason, 'vars' => $vars, 'attendee' => null,
        ];

        if (!$event->isReply() || $this->applyMode() === 'never') {
            return $no('');
        }

        // Senza UID non si sa a quale appuntamento si risponde.
        if ($event->uid() === '') {
            return $no('reply_no_uid');
        }

        // Solo l'organizzatore applica le risposte dei suoi invitati. Se il messaggio
        // indica un ORGANIZER, deve essere l'utente. Se non lo indica (Exchange/Outlook
        // è segnalato come uno che lo toglie dalle risposte) non è un motivo per
        // rifiutare: l'organizzatore si verifica sull'evento archiviato, in apply().
        if ($event->organizer()['email'] !== '' && !$event->isOrganizedByMe($this->myEmails())) {
            return $no('reply_not_organizer');
        }

        $attendee = ReplyApplier::replyingAttendee($event, $sender);

        if ($attendee === null) {
            return $no('reply_no_attendee');
        }

        if (!ReplyApplier::senderMatches($sender, $attendee['email'])) {
            return $no('reply_sender_mismatch', [
                'sender'   => $sender !== '' ? $sender : '?',
                'attendee' => $attendee['email'],
            ]);
        }

        $answers = [ItipEvent::PARTSTAT_ACCEPTED, ItipEvent::PARTSTAT_DECLINED, ItipEvent::PARTSTAT_TENTATIVE];

        if (!in_array(strtoupper($attendee['partstat']), $answers, true)) {
            return $no('reply_no_attendee');
        }

        return ['ok' => true, 'reason' => '', 'vars' => [], 'attendee' => $attendee];
    }

    /** Messaggio del motivo per cui una risposta non si applica, già reso innocuo. */
    private function replyReasonText(array $check): string
    {
        $vars = array_map(static fn ($v): string => rcube::Q((string) $v), $check['vars']);

        return $this->gettext(['name' => $check['reason'], 'vars' => $vars]);
    }

    /**
     * Rilegge dal messaggio la risposta e il suo mittente.
     *
     * Come reloadEvent(), ma restituisce anche il mittente: il client non manda
     * né l'ICS né l'indirizzo, solo i riferimenti del messaggio.
     *
     * @return array{event:ItipEvent,sender:string}|null
     */
    private function loadReply(string $uid, string $mbox, string $mimeId): ?array
    {
        $message = new rcube_message($uid, $mbox !== '' ? $mbox : null);

        $part = $message->mime_parts[$mimeId] ?? null;

        if ($part === null || (self::mimeType($part) !== 'text/calendar' && !self::isIcsFile($part))) {
            return null;
        }

        $ics = $this->readPart($message, $mimeId);

        if ($ics === '') {
            return null;
        }

        $event = $this->parseInvite($ics);

        return $event === null ? null : ['event' => $event, 'sender' => self::senderOf($message)];
    }

    /**
     * Applica all'evento dell'organizzatore la risposta ricevuta.
     *
     * Nessun parametro dal client oltre ai riferimenti del messaggio: l'ICS, il
     * mittente e le verifiche sono tutti rifatti qui.
     */
    public function actionApplyReply(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));
            $this->rc->output->send();

            return;
        }

        $uid    = (string) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
        $mbox   = (string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST, true);
        $mimeId = (string) rcube_utils::get_input_value('_part', rcube_utils::INPUT_POST);

        if ($uid === '' || $mimeId === '') {
            $this->fail($this->gettext('invalid_request'));
            $this->rc->output->send();

            return;
        }

        try {
            $loaded = $this->loadReply($uid, $mbox, $mimeId);

            if ($loaded === null) {
                $this->fail($this->gettext('itip_not_found'));
                $this->rc->output->send();

                return;
            }

            $event = $loaded['event'];
            $check = $this->replyCheck($event, $loaded['sender']);

            if (!$check['ok']) {
                $this->logReply('rifiutata', $event, $loaded['sender'], $check['reason']);
                $this->fail($check['reason'] !== '' ? $this->replyReasonText($check) : $this->gettext('invalid_request'));
                $this->rc->output->send();

                return;
            }

            $attendee = $check['attendee'];
            $result   = $this->applyToCalendar($event, $attendee, $loaded['sender']);

            $who =rcube::Q($attendee['name'] !== '' ? $attendee['name'] : $attendee['email']);

            switch ($result['status']) {
                case ReplyApplier::UPDATED:
                    $this->doneReply($this->gettext([
                        'name' => 'reply_applied',
                        'vars' => ['who' => $who, 'status' => $this->partstatLabel($attendee['partstat']), 'calendar' => rcube::Q($result['calendar'])],
                    ]), false, false);
                    break;

                case ReplyApplier::UNCHANGED:
                    // Già aggiornato (dallo scheduling del server, o da un'apertura
                    // precedente): si dice nel riquadro, senza un avviso a ogni apertura.
                    $this->doneReply($this->gettext([
                        'name' => 'reply_unchanged',
                        'vars' => ['who' => $who, 'status' => $this->partstatLabel($attendee['partstat'])],
                    ]), false, true);
                    break;

                case ReplyApplier::STALE:
                    $this->doneReply($this->gettext('reply_stale'), true, false);
                    break;

                case ReplyApplier::OCCURRENCE:
                    $this->doneReply($this->gettext('reply_occurrence'), true, false);
                    break;

                case ReplyApplier::NO_ATTENDEE:
                    $this->doneReply($this->gettext(['name' => 'reply_not_invited', 'vars' => ['who' => $who]]), true, false);
                    break;

                case ReplyApplier::NOT_FOUND:
                    $this->doneReply($this->gettext('reply_not_found'), true, false);
                    break;

                case ReplyApplier::NOT_ORGANIZER:
                    $this->doneReply($this->gettext('reply_not_organizer'), true, false);
                    break;

                case ReplyApplier::OUTDATED:
                    $this->doneReply($this->gettext(['name' => 'reply_outdated', 'vars' => ['who' => $who]]), true, false);
                    break;

                default:
                    $this->fail($this->gettext('save_failed'));
            }
        } catch (NcException $e) {
            $this->log('applicazione della risposta fallita: ' . $e->getMessage());
            $this->fail($this->messageFor($e));
        }

        $this->rc->output->send();
    }

    /**
     * Applica all'evento dell'organizzatore una risposta già verificata.
     *
     * Unico punto in cui una risposta ricevuta diventa una scrittura: lo usano sia
     * l'apertura del messaggio sia la scansione della posta nuova, quindi le due
     * strade non possono divergere.
     *
     * @param array{email:string,name:string,partstat:string} $attendee quello restituito da replyCheck()
     *
     * @return array{status:string,calendar:string}
     * @throws NcException
     */
    private function applyToCalendar(ItipEvent $event, array $attendee, string $sender): array
    {
        $client    = $this->core->client();
        $calendars = $client->calendars();
        $applier   = new ReplyApplier($client->caldav());
        $mine      = $this->myEmails();

        $result = $client->run(
            static fn () => $applier->apply($calendars, $event, $attendee['email'], $attendee['partstat'], $mine)
        );

        $this->logReply('esito ' . $result['status'], $event, $sender, '');

        return $result;
    }

    // -------------------------------------------------------------------------
    // Risposte che arrivano mentre Roundcube è aperto
    // -------------------------------------------------------------------------

    /**
     * La scansione della posta nuova è attiva?
     *
     * Solo con `apply_replies = auto`: con `manual` l'utente vuole decidere con un
     * clic, e applicare di nascosto lo contraddirebbe.
     */
    private function scanEnabled(): bool
    {
        return $this->applyMode() === 'auto'
            && (bool) $this->rc->config->get('its_nextcloud_calendar_scan_new_mail', true);
    }

    /** Hook `new_messages`: c'è posta nuova in una cartella. Solo la posta in arrivo. */
    public function scanOnNewMessages(array $args): array
    {
        if (strcasecmp((string) ($args['mailbox'] ?? ''), 'INBOX') === 0) {
            $this->scanInbox();
        }

        return $args;
    }

    /**
     * Hook `messages_list`: la lista messaggi si sta caricando (apertura della posta,
     * ricarica della pagina, cambio di cartella o di pagina).
     *
     * Non dipende dal timer del browser. Con un limite di frequenza: la lista si
     * ricarica spesso e la scansione non deve seguirla a ogni richiesta.
     */
    public function scanOnList(array $args): array
    {
        $last = (int) ($_SESSION[self::SCAN_LAST] ?? 0);

        if (ReplyScanner::due($last, time(), self::SCAN_MIN_SECONDS)) {
            $this->scanInbox();
        }

        return $args;
    }

    /**
     * Pagina della posta: carica lo script che controlla la posta al ritorno sulla
     * scheda. Solo la pagina principale, non le anteprime dei messaggi.
     */
    public function renderMailList(array $args): array
    {
        if (($args['template'] ?? '') === 'mail') {
            $this->include_script('assets/mailview.js');
        }

        return $args;
    }

    /**
     * Hook `refresh`: a ogni refresh. Serve solo per il recupero del primo passaggio
     * dopo il login; dopo, la scansione la fa `new_messages` e qui non si paga nulla.
     */
    public function scanOnRefresh(array $args): array
    {
        if (!isset($_SESSION[self::SCAN_STATE])) {
            $this->scanInbox();
        }

        return $args;
    }

    /**
     * Cerca nella posta in arrivo le risposte nuove e le applica.
     *
     * Non deve MAI far fallire la richiesta di refresh in cui gira: la lista dei
     * messaggi dell'utente non può dipendere dallo stato di Nextcloud. Ogni errore
     * si registra e basta; un rifiuto di Nextcloud sospende la scansione, per non
     * ritentare ogni minuto una credenziale che non funziona.
     */
    private function scanInbox(): void
    {
        if ($this->scanned) {
            return;
        }

        $this->scanned = true;

        // La scansione legge la posta in arrivo della connessione CORRENTE e ne applica le risposte
        // agli inviti al calendario Nextcloud dell'utente. Se un altro plugin cambia la casella con
        // cui Roundcube si collega (its_nextcloud_mbox: una casella aggiunta, magari una PEC), le
        // risposte trovate lì non devono arrivare nel calendario: il plugin lo comunica rispondendo
        // `allowed = false`. Senza nessun plugin in ascolto il gancio non cambia nulla.
        $plugin = $this->rc->plugins->exec_hook(self::SCAN_HOOK, ['allowed' => true]);

        if (empty($plugin['allowed'])) {
            return;
        }

        $_SESSION[self::SCAN_LAST] = time();

        if (($_SESSION[self::SCAN_PAUSE] ?? 0) > time()) {
            return;
        }

        $storage = $this->rc->get_storage();
        $folder  = $storage->get_folder();

        try {
            $credentials = $this->core->client()->credentials();

            // Senza una credenziale Nextcloud utilizzabile non c'è nulla da scrivere:
            // si evita anche di leggere la posta.
            if (!$credentials->isConfigured() || $credentials->isRejected()) {
                $_SESSION[self::SCAN_PAUSE] = time() + self::SCAN_PAUSE_SECONDS;

                return;
            }

            $this->scanInboxMessages($storage);
        } catch (NcAuthException $e) {
            $_SESSION[self::SCAN_PAUSE] = time() + self::SCAN_PAUSE_SECONDS;
            $this->log('scansione delle risposte sospesa: ' . $e->getMessage(), 'info');
        } catch (\Throwable $e) {
            // Anche un errore qualunque sospende: senza stato salvato, il refresh dopo
            // riproverebbe e riscriverebbe lo stesso errore ogni minuto.
            $_SESSION[self::SCAN_PAUSE] = time() + self::SCAN_PAUSE_SECONDS;
            $this->log('scansione delle risposte non riuscita: ' . $e->getMessage());
        } finally {
            // rcube_message sceglie la cartella e chiede tutte le intestazioni:
            // l'utente sta guardando un'altra cartella, e la richiesta di refresh che
            // ci ospita deve continuare a lavorare su quella.
            $storage->set_folder($folder);
            $storage->set_options(['all_headers' => false]);
        }
    }

    /** Legge i messaggi scelti e applica le risposte. */
    private function scanInboxMessages(rcube_imap $storage): void
    {
        $max  = max(1, (int) $this->rc->config->get('its_nextcloud_calendar_scan_max', 25));
        $days = max(1, (int) $this->rc->config->get('its_nextcloud_calendar_scan_days', 14));

        // folder_data seleziona la cartella e dà UIDVALIDITY e UIDNEXT: l'ultimo UID
        // si fissa PRIMA di cercare, così un messaggio arrivato durante la scansione
        // non viene saltato al giro dopo.
        $data     = (array) $storage->folder_data('INBOX');
        $validity = (int) ($data['UIDVALIDITY'] ?? 0);
        $next     = (int) ($data['UIDNEXT'] ?? 0);

        if ($validity <= 0 || $next <= 0) {
            return;
        }

        $state = $_SESSION[self::SCAN_STATE] ?? null;

        if (ReplyScanner::stateIsValid($state, $validity)) {
            $last     = (int) $state['last'];
            $criteria = ReplyScanner::afterCriteria($last);
        } else {
            $last     = 0;
            $criteria = ReplyScanner::sinceCriteria($days, new \DateTimeImmutable());
        }

        $index = $storage->search_once('INBOX', $criteria);
        $uids  = ReplyScanner::pickUids($index->is_empty() ? [] : $index->get(), $last, $max);

        $started = microtime(true);
        $reached = $last;

        foreach ($uids as $uid) {
            // La scansione gira anche mentre la lista messaggi si carica: se IMAP o
            // Nextcloud sono lenti non deve tenere ferma la pagina. Si ferma e il giro
            // dopo riparte dall'ultimo messaggio letto.
            if ($reached > $last && (microtime(true) - $started) > self::SCAN_BUDGET_SECONDS) {
                $_SESSION[self::SCAN_STATE] = ['validity' => $validity, 'last' => $reached];

                return;
            }

            $this->scanMessage($uid);
            $reached = $uid;
        }

        // Solo a scansione finita: se si è interrotta, il giro dopo riparte da qui.
        $_SESSION[self::SCAN_STATE] = ['validity' => $validity, 'last' => $next - 1];
    }

    /** Un messaggio: se è una risposta applicabile, la applica. */
    private function scanMessage(int $uid): void
    {
        $message = new rcube_message((string) $uid, 'INBOX');

        if (empty($message->headers)) {
            return;
        }

        $part = $this->findCalendarPart($message);

        if ($part === null) {
            return;
        }

        $ics = $this->readPart($message, (string) $part->mime_id);

        if ($ics === '') {
            return;
        }

        $event = $this->parseInvite($ics);

        if ($event === null || !$event->isReply()) {
            return;
        }

        $sender = self::senderOf($message);
        $check  = $this->replyCheck($event, $sender);

        if (!$check['ok']) {
            if ($check['reason'] !== '') {
                $this->logReply('non applicabile (posta nuova)', $event, $sender, $check['reason']);
            }

            return;
        }

        $attendee = $check['attendee'];
        $result   = $this->applyToCalendar($event, $attendee, $sender);

        // Il messaggio a comparsa solo per ciò che è cambiato davvero: le risposte
        // già applicate (dall'apertura del messaggio) non devono disturbare.
        if ($result['status'] === ReplyApplier::UPDATED) {
            $who = rcube::Q($attendee['name'] !== '' ? $attendee['name'] : $attendee['email']);

            $this->rc->output->show_message($this->gettext([
                'name' => 'reply_applied',
                'vars' => [
                    'who'      => $who,
                    'status'   => $this->partstatLabel($attendee['partstat']),
                    'calendar' => rcube::Q($result['calendar']),
                ],
            ]), 'confirmation');
        }
    }

    /**
     * Esito dell'applicazione di una risposta ricevuta.
     *
     * `quiet` evita il messaggio a comparsa: riaprire una risposta già applicata
     * non deve disturbare, basta la riga nel riquadro.
     */
    private function doneReply(string $message, bool $warning, bool $quiet): void
    {
        $this->rc->output->command('plugin.its_nextcloud_calendar.done', [
            'message'  => $message,
            'decision' => 'APPLY',
            'warning'  => $warning,
            'quiet'    => $quiet,
        ]);
    }

    /** Aggiunge il pannello dell'invito sopra il corpo del messaggio. */
    public function messageBodyPrefix(array $args): array
    {
        if ($this->event === null || $this->panelDone) {
            return $args;
        }

        $this->panelDone = true;
        $args['prefix'] = ($args['prefix'] ?? '') . $this->panelHtml($this->event);

        return $args;
    }

    /**
     * HTML del pannello.
     *
     * Costruito lato server: i dati dell'invito non passano dal client, e
     * `rcube::Q()` su ogni valore evita che un SUMMARY malevolo inietti markup
     * nella pagina.
     */
    private function panelHtml(ItipEvent $event): string
    {
        $rows = [];

        $rows[] = $this->row('event_title', $event->summary());
        $rows[] = $this->row('event_when', $this->formatRange($event));

        if ($event->location() !== '') {
            $rows[] = $this->row('event_where', $event->location());
        }

        $rows[] = $this->row('event_organizer', $event->organizerLabel());

        $attendees = $event->attendees();

        if ($attendees !== []) {
            $rows[] = $this->row('event_attendees', $this->formatAttendees($attendees));
        }

        $body = html::div(['class' => 'its-itip-head'], html::span(
            ['class' => 'its-itip-kind its-itip-kind-' . strtolower($event->method())],
            rcube::Q($this->kindLabel($event))
        ));

        $body .= html::tag('table', ['class' => 'its-itip-details'], implode('', $rows));

        // Risposta ricevuta che non si può applicare: va detto il motivo (non
        // sei l'organizzatore, il mittente non coincide con l'invitato…) invece
        // di lasciare un riquadro muto.
        if ($event->isReply()) {
            $check = $this->replyCheck($event, $this->sender);

            if (!$check['ok'] && $check['reason'] !== '') {
                $body .= html::div(['class' => 'its-itip-warning'], $this->replyReasonText($check));
            }
        }

        // Avviso sui pulsanti dentro il messaggio. Va PRIMA dei nostri, perché
        // serve a dirigere il clic: dopo, sarebbe una spiegazione a cose fatte.
        if ($this->organizerLinks && $this->canReply($event)) {
            $body .= html::div(
                ['class' => 'its-itip-warning'],
                rcube::Q($this->gettext('organizer_links_warning'))
            );
        }

        $body .= html::div(['class' => 'its-itip-actions', 'id' => 'its-itip-actions'], '');
        $body .= html::div(['class' => 'its-itip-status', 'id' => 'its-itip-status'], '');

        return html::div(['class' => 'its-itip-panel', 'id' => 'its-itip-panel'], $body);
    }

    private function row(string $label, string $value): string
    {
        if ($value === '') {
            return '';
        }

        return html::tag('tr', [], html::tag('td', ['class' => 'its-itip-label'],
                rcube::Q($this->gettext($label)))
            . html::tag('td', ['class' => 'its-itip-value'], rcube::Q($value)));
    }

    /**
     * Etichetta che spiega di cosa si tratta.
     *
     * L'utente deve capire subito se è un invito nuovo, una modifica, una
     * cancellazione o la risposta di un collega: sono situazioni che richiedono
     * azioni diverse.
     */
    private function kindLabel(ItipEvent $event): string
    {
        if ($event->isCancel()) {
            return $this->gettext('kind_cancel');
        }

        if ($event->isReply()) {
            return $this->gettext('kind_reply');
        }

        if ($event->isRequest()) {
            return $event->sequence() > 0
                ? $this->gettext('kind_update')
                : $this->gettext('kind_request');
        }

        return $this->gettext('kind_publish');
    }

    /**
     * Intervallo dell'evento in forma leggibile.
     *
     * I formati vengono dalla configurazione dell'utente (`date_long`,
     * `time_format`), non da costanti nostre: un utente che ha scelto il formato
     * americano deve vedere le date degli inviti nello stesso modo del resto
     * della posta.
     */
    private function formatRange(ItipEvent $event): string
    {
        $start = $event->start();

        if ($start === null) {
            return '';
        }

        $end        = $event->end();
        $dateFormat = (string) $this->rc->config->get('date_long', 'd/m/Y H:i');
        $dayFormat  = (string) $this->rc->config->get('date_format', 'Y-m-d');
        $timeFormat = (string) $this->rc->config->get('time_format', 'H:i');

        if ($event->isAllDay()) {
            // Nessuna conversione di fuso: una DATE non ha ora, e convertirla
            // potrebbe spostarla al giorno prima.
            $first = $this->rc->format_date($start, $dayFormat, false);

            // DTEND di un evento "tutto il giorno" è ESCLUSIVO (RFC 5545
            // §3.8.2.2): un evento di un giorno solo ha DTEND al giorno dopo, e
            // mostrarlo farebbe apparire l'evento più lungo di com'è.
            $lastDay = $end !== null
                ? \DateTimeImmutable::createFromFormat('U', (string) $end->getTimestamp())
                    ->modify('-1 day')
                : null;

            if ($lastDay !== null && $lastDay->format('Y-m-d') > $start->format('Y-m-d')) {
                return sprintf('%s – %s (%s)',
                    $first,
                    $this->rc->format_date($lastDay, $dayFormat, false),
                    $this->gettext('all_day'));
            }

            return sprintf('%s (%s)', $first, $this->gettext('all_day'));
        }

        $from = $this->rc->format_date($start, $dateFormat);

        if ($end === null) {
            return $from;
        }

        // Stesso giorno: la data non si ripete, si mostra solo l'ora di fine.
        // Il confronto va fatto nel fuso dell'UTENTE, lo stesso in cui le date
        // vengono mostrate: 17:30–18:30 a New York è 23:30–00:30 a Roma, e
        // confrontando nel fuso dell'invito si perderebbe la data di fine.
        $sameDay = $this->rc->format_date($start, 'Y-m-d') === $this->rc->format_date($end, 'Y-m-d');

        return sprintf('%s – %s', $from, $this->rc->format_date(
            $end,
            $sameDay ? $timeFormat : $dateFormat
        ));
    }

    /** Partecipanti con il loro stato, per il pannello. */
    private function formatAttendees(array $attendees): string
    {
        $out = [];

        foreach ($attendees as $attendee) {
            $label  = ItipEvent::personLabel($attendee);
            $status = $this->partstatLabel($attendee['partstat']);

            $out[] = $status !== '' ? sprintf('%s (%s)', $label, $status) : $label;
        }

        return implode(', ', $out);
    }

    private function partstatLabel(string $partstat): string
    {
        $keys = [
            ItipEvent::PARTSTAT_ACCEPTED    => 'partstat_accepted',
            ItipEvent::PARTSTAT_DECLINED    => 'partstat_declined',
            ItipEvent::PARTSTAT_TENTATIVE   => 'partstat_tentative',
            ItipEvent::PARTSTAT_NEEDSACTION => 'partstat_needsaction',
        ];

        $key = $keys[strtoupper($partstat)] ?? '';

        return $key === '' ? '' : $this->gettext($key);
    }

    // -------------------------------------------------------------------------
    // Azioni
    // -------------------------------------------------------------------------

    /**
     * Elenco dei calendari in cui si può scrivere.
     *
     * Solo gli scrivibili: offrire un calendario in sola lettura porterebbe
     * l'utente a scegliere una destinazione che poi rifiuta la scrittura.
     */
    public function actionCalendars(): void
    {
        // Anche un'azione di sola lettura passa dal token: senza, una pagina
        // esterna può far compiere al browser dell'utente tre PROPFIND verso
        // Nextcloud a ogni caricamento. La risposta non è leggibile da
        // quell'origine, ma il lavoro viene comunque svolto.
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));
            $this->rc->output->send();

            return;
        }

        try {
            $calendars = [];

            foreach ($this->core->client()->calendars() as $calendar) {
                if (!$calendar->isWritable()) {
                    continue;
                }

                $calendars[] = [
                    'id'     => $calendar->id(),
                    'label'  => $calendar->label(),
                    'shared' => $calendar->isShared(),
                ];
            }

            $this->rc->output->command('plugin.its_nextcloud_calendar.calendars', [
                'calendars' => $calendars,
                'selected'  => $this->defaultCalendarId($calendars),
            ]);
        } catch (NcException $e) {
            $this->log('elenco calendari fallito: ' . $e->getMessage());
            $this->fail($this->messageFor($e));
        }

        $this->rc->output->send();
    }

    /**
     * Calendario preselezionato.
     *
     * La preferenza dell'utente se è ancora valida, altrimenti il primo
     * personale: proporre un condiviso come destinazione predefinita
     * significherebbe far scrivere per errore nel calendario di un collega.
     */
    private function defaultCalendarId(array $calendars): string
    {
        $preferred = (string) $this->rc->config->get('its_nextcloud_calendar_default', '');

        foreach ($calendars as $calendar) {
            if ($calendar['id'] === $preferred) {
                return $preferred;
            }
        }

        foreach ($calendars as $calendar) {
            if (!$calendar['shared']) {
                return $calendar['id'];
            }
        }

        return $calendars[0]['id'] ?? '';
    }

    /**
     * Archivia l'invito e, se richiesto, risponde all'organizzatore.
     *
     * L'ICS viene riletto dal messaggio: i parametri accettati sono soltanto i
     * riferimenti del messaggio, l'azione e il calendario.
     */
    public function actionRsvp(): void
    {
        if (!$this->rc->check_request()) {
            $this->fail($this->gettext('its_nextcloud.session_expired'));
            $this->rc->output->send();

            return;
        }

        $uid        = (string) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
        $mbox       = (string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST, true);
        $mimeId     = (string) rcube_utils::get_input_value('_part', rcube_utils::INPUT_POST);
        $calendarId = (string) rcube_utils::get_input_value('_calendar', rcube_utils::INPUT_POST);
        $decision   = strtoupper((string) rcube_utils::get_input_value('_decision', rcube_utils::INPUT_POST));

        $allowed = [
            ItipEvent::PARTSTAT_ACCEPTED,
            ItipEvent::PARTSTAT_DECLINED,
            ItipEvent::PARTSTAT_TENTATIVE,
            'STORE',
            'REMOVE',
        ];

        if (!in_array($decision, $allowed, true)) {
            $this->fail($this->gettext('invalid_request'));
            $this->rc->output->send();

            return;
        }

        if ($uid === '' || $mimeId === '') {
            $this->fail($this->gettext('invalid_request'));
            $this->rc->output->send();

            return;
        }

        try {
            $event = $this->reloadEvent($uid, $mbox, $mimeId);

            if ($event === null) {
                $this->fail($this->gettext('itip_not_found'));
                $this->rc->output->send();

                return;
            }

            $client = $this->core->client();

            // Calendario vuoto = "rispondi senza aggiungere al calendario".
            // Serve a chi vuole far sapere all'organizzatore che non partecipa
            // senza tenere traccia dell'appuntamento. Non è ammesso per le
            // azioni che agiscono SUL calendario.
            $replyOnly = $calendarId === '';

            if ($replyOnly && in_array($decision, ['STORE', 'REMOVE'], true)) {
                $this->fail($this->gettext('calendar_required'));
                $this->rc->output->send();

                return;
            }

            // L'elenco serve due volte: per risolvere il calendario scelto e per
            // sapere dove può stare la copia che Nextcloud ha già consegnato.
            // È in cache di sessione, quindi non costa una richiesta in più.
            $allCalendars = $replyOnly ? [] : $client->calendars();
            $calendar     = null;

            foreach ($allCalendars as $candidate) {
                if (!$replyOnly && $candidate->id() === $calendarId) {
                    $calendar = $candidate;
                }
            }

            if (!$replyOnly && $calendar === null) {
                $this->fail($this->gettext('calendar_not_found'));
                $this->rc->output->send();

                return;
            }

            $writer = new EventWriter($client->caldav());

            if ($decision === 'REMOVE') {
                $client->run(static fn () => $writer->cancel($calendar, $event));
                $this->done($this->gettext('removed'), $decision);
                $this->rc->output->send();

                return;
            }

            $partstat = $decision === 'STORE' ? '' : $decision;
            $me       = $event->me();
            $myEmail  = $me !== null ? $me['email'] : '';

            // Il PARTSTAT si applica solo se l'utente è davvero fra i
            // partecipanti: la UI lo impedisce, ma la richiesta può arrivare
            // comunque e una risposta a nome di terzi non ha significato.
            if ($partstat !== '' && !$this->canReply($event)) {
                $partstat = '';
            }

            // Chi risponde all'organizzatore si decide PRIMA di scrivere, non
            // dopo: la stessa risposta a questa domanda governa due cose — la
            // nostra mail e lo scheduling del server — e se le due decisioni
            // fossero prese in due punti diversi potrebbero divergere, che è
            // esattamente il difetto da togliere.
            $weReply = $partstat !== '' && ($replyOnly || $this->shouldReplyBySmtp($event));

            // Il server tace solo quando la sua risposta sarebbe un DOPPIONE
            // della nostra, cioè con un organizzatore esterno. Per uno interno
            // lo scheduling di Nextcloud è l'unica via che aggiorna davvero il
            // suo calendario: lì non si tocca, anche se stiamo scrivendo pure
            // noi (configurazione `always`).
            $serverSchedules = !($weReply && !$this->organizerIsLocal($event));

            $action  = EventWriter::ACTION_SKIPPED;
            $adopted = null;

            if ($calendar !== null) {
                $result = $client->run(
                    static fn () => $writer->store(
                        $calendar,
                        $event,
                        $myEmail,
                        $partstat,
                        $serverSchedules,
                        $allCalendars
                    )
                );

                $action  = $result['action'];
                $adopted = $result['adopted'];

                if ($action === EventWriter::ACTION_STALE) {
                    $this->fail($this->gettext('invite_superseded'));
                    $this->rc->output->send();

                    return;
                }
            }

            // Rispondendo senza scrivere sul calendario, la REPLY via SMTP è
            // l'unica cosa che l'organizzatore riceverà: senza il PUT non scatta
            // lo scheduling di Nextcloud, quindi va inviata anche a un
            // organizzatore interno.
            $reply = self::REPLY_NONE;

            if ($weReply) {
                $reply = $this->sendReply($event, $myEmail, $partstat) ? self::REPLY_SENT : self::REPLY_FAILED;
            }

            $this->done(
                $this->confirmationFor($decision, $calendar, $reply, $action, $adopted),
                $decision,
                $reply === self::REPLY_FAILED
            );
        } catch (NcException $e) {
            $this->log('rsvp fallito: ' . $e->getMessage());
            $this->fail($this->messageFor($e));
        }

        $this->rc->output->send();
    }

    /**
     * Rilegge l'invito dal messaggio.
     *
     * La parte MIME indicata dal client va verificata: deve essere davvero un
     * calendario. Senza il controllo si potrebbe far interpretare come invito
     * una qualunque parte del messaggio.
     */
    private function reloadEvent(string $uid, string $mbox, string $mimeId): ?ItipEvent
    {
        $message = new rcube_message($uid, $mbox !== '' ? $mbox : null);

        $part = $message->mime_parts[$mimeId] ?? null;

        // Stesso criterio di findCalendarPart(): solo le parti che il pannello
        // avrebbe riconosciuto come invito.
        if ($part === null || (self::mimeType($part) !== 'text/calendar' && !self::isIcsFile($part))) {
            return null;
        }

        $ics = $this->readPart($message, $mimeId);

        return $ics === '' ? null : $this->parseInvite($ics);
    }

    // -------------------------------------------------------------------------
    // Risposta via SMTP
    // -------------------------------------------------------------------------

    /**
     * Va mandata una REPLY via SMTP?
     *
     * Chi consegna la risposta dipende da dove sta l'organizzatore:
     *
     *   - **stessa istanza Nextcloud**: NO. Il PUT con il PARTSTAT aggiornato
     *     attiva lo scheduling interno e Nextcloud consegna la risposta da sé
     *     (RFC 6638, verificato dal vivo). Una seconda via SMTP sarebbe
     *     una risposta doppia.
     *   - **esterno** (Google, Microsoft 365, un altro Nextcloud): SÌ. Quando il
     *     PUT CREA l'evento Nextcloud non manda nulla — sabre/vobject genera le
     *     risposte del partecipante solo sugli aggiornamenti — quindi senza
     *     questa mail l'organizzatore non saprebbe mai che l'invito è stato
     *     accettato. Verificato il 2026-09-10 con Google, Microsoft 365 e un
     *     Nextcloud esterno: la risposta arriva e lo stato si aggiorna.
     *
     * Quando rispondiamo noi, il server viene zittito **per quella richiesta**
     * con `Schedule-Reply: F` (vedi `CalDavClient::schedulingHeaders()`): fino
     * al 9 ottobre 2026 non lo era, e cambiare una risposta già data
     * (Accetta → Forse) produceva due mail — la nostra e quella di Nextcloud.
     *
     * L'header non lascia tracce nell'oggetto salvato, quindi una risposta data
     * in seguito dall'app Calendario di Nextcloud continua a partire come
     * sempre: è la differenza con `SCHEDULE-AGENT=CLIENT`, che spegnerebbe lo
     * scheduling per sempre ed era il motivo per cui il difetto era stato
     * accettato.
     *
     * Distinguere "stessa istanza" da fuori richiede una lista di domini locali:
     * è una euristica, non una certezza, e per questo è configurabile. Con
     * `reply_smtp = always` o `never` si scavalca la decisione — ma non quella
     * sullo scheduling del server, che resta legata al dominio: con un
     * organizzatore interno la sua è l'unica via che aggiorna il calendario.
     */
    private function shouldReplyBySmtp(ItipEvent $event): bool
    {
        $mode = (string) $this->rc->config->get('its_nextcloud_calendar_reply_smtp', 'auto');

        if ($mode === 'never' || $mode === 'always') {
            return $mode === 'always';
        }

        return $event->organizer()['email'] !== '' && !$this->organizerIsLocal($event);
    }

    /**
     * L'organizzatore sta su questa istanza?
     *
     * Serve a due domande diverse, ed è il motivo per cui sta in un metodo suo:
     * se mandare la nostra REPLY (modalità `auto`), e se lasciare che la mandi
     * il server. La seconda vale anche quando la prima è forzata dalla
     * configurazione.
     *
     * Un organizzatore senza indirizzo non è "locale": nel dubbio si risponde,
     * invece di tacere con tutti e due i canali.
     */
    private function organizerIsLocal(ItipEvent $event): bool
    {
        $organizer = $event->organizer()['email'];

        return $organizer !== '' && in_array(self::domainOf($organizer), $this->localDomains(), true);
    }

    /**
     * Domini considerati "interni".
     *
     * Se non configurati si usano quelli delle identità dell'utente: nella
     * configurazione tipica gli utenti Nextcloud condividono il dominio di posta,
     * quindi è il default che sbaglia meno.
     *
     * @return string[]
     */
    private function localDomains(): array
    {
        $domains = [];

        foreach ((array) $this->rc->config->get('its_nextcloud_calendar_local_domains', []) as $domain) {
            $domain = ltrim(strtolower(trim((string) $domain)), '@');

            if ($domain !== '') {
                $domains[] = $domain;
            }
        }

        if ($domains === []) {
            $domains = array_map([self::class, 'domainOf'], $this->myEmails());
        }

        return array_values(array_unique($domains));
    }

    /** Dominio di un indirizzo già normalizzato da ItipParser::normalizeEmail(). */
    private static function domainOf(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false ? '' : substr($email, $at + 1);
    }

    /**
     * Spedisce la REPLY all'organizzatore.
     *
     * Mittente SMTP e ATTENDEE della risposta sono lo stesso indirizzo, quello
     * con cui l'utente compare nell'invito: è il valore che il server
     * dell'organizzatore confronta per attribuire la risposta al partecipante.
     * Organizzatore e partecipante arrivano da ItipParser, quindi sono già
     * normalizzati e validati.
     *
     * @return bool true se la consegna a SMTP è riuscita
     */
    private function sendReply(ItipEvent $event, string $myEmail, string $partstat): bool
    {
        $organizer = $event->organizer()['email'];

        if ($organizer === '' || $myEmail === '') {
            return false;
        }

        // Il nome dell'invito ha la precedenza: è quello che l'organizzatore
        // conosce. L'identità di Roundcube serve quando l'invito non ne ha uno,
        // o quando il "nome" è l'indirizzo stesso — Google mette così il CN dei
        // partecipanti esterni, e un mittente `"a@b" <a@b>` non dice nulla in
        // più ed è una forma che i filtri antispam penalizzano.
        $myName = (string) ($event->me()['name'] ?? '');

        if ($myName === '' || strcasecmp($myName, $myEmail) === 0) {
            $myName = (string) ($this->identityFor($myEmail)['name'] ?? '');
        }

        $subject = ReplyBuilder::subjectFor($partstat, $event->summary(), [
            'accepted'  => $this->gettext('reply_subject_accepted'),
            'declined'  => $this->gettext('reply_subject_declined'),
            'tentative' => $this->gettext('reply_subject_tentative'),
        ]);

        try {
            $mail = ReplyMessage::compose([
                'from'       => $myEmail,
                'from_name'  => $myName,
                'to'         => $organizer,
                'subject'    => $subject,
                'text'       => $this->replyText($event, $partstat),
                'ics'        => ReplyBuilder::build($event, $myEmail, $partstat, $myName),
                'message_id' => $this->rc->gen_message_id($myEmail),
                'date'       => $this->rc->user_date(),
            ]);

            $error = null;
            $sent  = $this->rc->deliver_message($mail, $myEmail, [$organizer], $error);

            if (!$sent) {
                $this->log('invio REPLY fallito: ' . (is_array($error) ? json_encode($error) : (string) $error));
            }

            return (bool) $sent;
        } catch (\Throwable $e) {
            $this->log('invio REPLY fallito: ' . $e->getMessage());

            return false;
        }
    }

    /** Corpo testuale della risposta, per i destinatari che non leggono l'ICS. */
    private function replyText(ItipEvent $event, string $partstat): string
    {
        $key = [
            ItipEvent::PARTSTAT_ACCEPTED  => 'reply_body_accepted',
            ItipEvent::PARTSTAT_DECLINED  => 'reply_body_declined',
            ItipEvent::PARTSTAT_TENTATIVE => 'reply_body_tentative',
        ][strtoupper($partstat)] ?? 'reply_body_accepted';

        return $this->gettext([
            'name' => $key,
            'vars' => ['summary' => $event->summary() !== '' ? $event->summary() : $event->uid()],
        ]);
    }

    /** Identità dell'utente corrispondente a un indirizzo. */
    private function identityFor(string $email): ?array
    {
        $wanted = ItipParser::normalizeEmail($email);

        foreach ((array) $this->rc->user->list_emails() as $identity) {
            if (ItipParser::normalizeEmail((string) ($identity['email'] ?? '')) === $wanted) {
                return $identity;
            }
        }

        return null;
    }

    // -------------------------------------------------------------------------
    // Preferenze
    // -------------------------------------------------------------------------

    /** Aggiunge le preferenze del calendario alla sezione del core. */
    public function preferencesList(array $args): array
    {
        if ($args['section'] !== 'its_nextcloud' || $this->core === null) {
            return $args;
        }

        try {
            $options = ['' => $this->gettext('no_default_calendar')];

            foreach ($this->core->client()->calendars() as $calendar) {
                if ($calendar->isWritable()) {
                    $options[$calendar->id()] = $calendar->label();
                }
            }
        } catch (NcException $e) {
            // Senza connessione non si può elencare: si omette il campo invece
            // di mostrarne uno vuoto e inspiegabile.
            return $args;
        }

        $select = new html_select(['name' => '_its_nc_default_calendar', 'id' => 'its-nc-default-calendar']);

        foreach ($options as $value => $label) {
            $select->add($label, (string) $value);
        }

        $args['blocks']['its_nextcloud']['options']['default_calendar'] = [
            'title'   => rcube::Q($this->gettext('default_calendar')),
            'content' => $select->show((string) $this->rc->config->get('its_nextcloud_calendar_default', '')),
        ];

        return $args;
    }

    /** Salva la preferenza del calendario predefinito. */
    public function preferencesSave(array $args): array
    {
        if ($args['section'] !== 'its_nextcloud') {
            return $args;
        }

        $value = (string) rcube_utils::get_input_value('_its_nc_default_calendar', rcube_utils::INPUT_POST);

        // L'id va verificato contro l'elenco dell'utente: è lo stesso controllo
        // dell'azione, perché anche una preferenza è un valore che arriva dal
        // client.
        if ($value !== '') {
            try {
                if ($this->core->client()->calendarById($value) === null) {
                    $value = '';
                }
            } catch (NcException $e) {
                $value = '';
            }
        }

        $args['prefs']['its_nextcloud_calendar_default'] = $value;

        return $args;
    }

    // -------------------------------------------------------------------------
    // Esito e messaggi
    // -------------------------------------------------------------------------

    /**
     * Conferma da mostrare all'utente.
     *
     * Deve dire cosa è realmente accaduto: un rifiuto che non ha creato l'evento
     * e un rifiuto che ne ha aggiornato uno esistente sono esiti diversi, e
     * annunciare un salvataggio che non c'è stato farebbe cercare all'utente un
     * evento inesistente.
     */
    private function confirmationFor(
        string $decision,
        ?NcCalendar $calendar,
        string $reply,
        string $action,
        ?array $adopted = null
    ): string {
        if ($calendar === null || $action === EventWriter::ACTION_SKIPPED) {
            return $this->withReplyOutcome($this->gettext('answered_without_saving'), $reply);
        }

        // Rifiuto di un invito che Nextcloud aveva già messo in un calendario: la
        // risposta è registrata su quella copia, non nel calendario scelto, e
        // citare quest'ultimo sarebbe falso.
        if ($adopted !== null && $decision === ItipEvent::PARTSTAT_DECLINED) {
            return $this->withReplyOutcome($this->gettext([
                'name' => 'declined_ok',
                'vars' => ['calendar' => rcube::Q($adopted['label'])],
            ]), $reply);
        }

        $keys = [
            ItipEvent::PARTSTAT_ACCEPTED  => 'accepted_ok',
            ItipEvent::PARTSTAT_DECLINED  => 'declined_ok',
            ItipEvent::PARTSTAT_TENTATIVE => 'tentative_ok',
            'STORE'                       => 'stored_ok',
        ];

        $key = $keys[$decision] ?? 'stored_ok';

        // Il nome del calendario è reso innocuo: finisce in un messaggio che il
        // browser inserisce con `.html()`, e lo decide Nextcloud — chi ha creato
        // il calendario o chi l'ha condiviso con questo utente, non noi.
        $message = $this->gettext([
            'name' => $key,
            'vars' => ['calendar' => rcube::Q($calendar->label())],
        ]);

        if ($adopted !== null) {
            $message .= ' ' . $this->gettext([
                'name' => 'adopted_' . $adopted['how'],
                'vars' => ['from' => rcube::Q($adopted['label'])],
            ]);
        }

        return $this->withReplyOutcome($message, $reply);
    }

    /**
     * Aggiunge alla conferma l'esito della risposta all'organizzatore.
     *
     * Va detto sia quando è partita sia, soprattutto, quando doveva partire e
     * non è partita: tacerlo lascia l'utente convinto di aver risposto, mentre
     * nel calendario dell'organizzatore resta "in attesa".
     */
    private function withReplyOutcome(string $message, string $reply): string
    {
        if ($reply === self::REPLY_SENT) {
            return $message . ' ' . $this->gettext('reply_sent');
        }

        if ($reply === self::REPLY_FAILED) {
            return $message . ' ' . $this->gettext('reply_failed');
        }

        return $message;
    }

    private function done(string $message, string $decision, bool $warning = false): void
    {
        $this->rc->output->command('plugin.its_nextcloud_calendar.done', [
            'message'  => $message,
            'decision' => $decision,
            'warning'  => $warning,
        ]);
    }

    private function fail(string $message): void
    {
        $this->rc->output->command('plugin.its_nextcloud_calendar.failed', ['message' => $message]);
    }

    /**
     * Traduce un'eccezione in un messaggio per l'utente.
     *
     * I messaggi che arrivano da Nextcloud si propagano tali e quali: sono già
     * localizzati e più precisi di qualunque riformulazione nostra.
     */
    private function messageFor(NcException $e): string
    {
        if ($e instanceof NcServerMessageException || $e instanceof NcForbiddenException) {
            return $e->getMessage();
        }

        if ($e instanceof NcAuthException) {
            // Ogni eccezione di autenticazione porta la chiave del suo messaggio:
            // credenziale mancante, rifiutata e non riprovata, o rifiutata ora.
            return $this->gettext($e->getLabelKey());
        }

        return $this->gettext('save_failed');
    }

    private function log(string $message, string $level = 'error'): void
    {
        if ($this->core !== null) {
            $this->core->client()->log($message, $level);
        }
    }

    /**
     * Una riga di log per ogni risposta ricevuta che non si applica, e per l'esito
     * di quelle che si applicano.
     *
     * Senza questa riga, una risposta scartata da un client che manda un ICS
     * inatteso (ORGANIZER assente, indirizzo diverso dal mittente) è
     * indistinguibile da una mai arrivata, e per capirla serve la mail grezza.
     * Si scrivono gli indirizzi perché il confronto fra mittente e invitato è
     * proprio il punto da vedere; niente titolo né altri dati dell'evento.
     */
    private function logReply(string $what, ItipEvent $event, string $sender, string $reason): void
    {
        $attendees = array_map(static fn (array $a): string => $a['email'], $event->attendees());

        $this->log(sprintf(
            'risposta ricevuta %s%s: uid=%s metodo=%s mittente=%s invitati=[%s] organizzatore-nel-messaggio=%s',
            $what,
            $reason !== '' ? ' (' . $reason . ')' : '',
            $event->uid() !== '' ? $event->uid() : '-',
            $event->method(),
            $sender !== '' ? $sender : '-',
            implode(',', $attendees),
            $event->organizer()['email'] !== '' ? $event->organizer()['email'] : 'assente'
        ), 'info');
    }
}
