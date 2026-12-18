<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — etichette italiane.
 */

$labels = [];

// Tipo di messaggio iTip.
$labels['kind_request'] = 'Invito a un appuntamento';
$labels['kind_update']  = 'Appuntamento modificato';
$labels['kind_cancel']  = 'Appuntamento annullato';
$labels['kind_reply']   = 'Risposta a un invito';
$labels['apply_reply']  = 'Aggiorna lo stato del partecipante';
$labels['kind_publish'] = 'Appuntamento';

// Dettagli.
$labels['event_title']     = 'Titolo';
$labels['event_when']      = 'Quando';
$labels['event_where']     = 'Dove';
$labels['event_organizer'] = 'Organizzatore';
$labels['event_attendees'] = 'Partecipanti';
$labels['all_day']         = 'tutto il giorno';

// Stato dei partecipanti.
$labels['partstat_accepted']    = 'ha accettato';
$labels['partstat_declined']    = 'ha rifiutato';
$labels['partstat_tentative']   = 'forse';
$labels['partstat_needsaction'] = 'non ha risposto';

// Azioni.
$labels['accept']            = 'Accetta';
$labels['tentative']         = 'Forse';
$labels['decline']           = 'Rifiuta';
$labels['save_only']         = 'Salva nel calendario';
$labels['remove']            = 'Rimuovi dal calendario';
$labels['choose_calendar']   = 'Calendario';
$labels['do_not_add']        = '— rispondi senza aggiungere —';
$labels['saving']            = 'Salvataggio in corso...';
$labels['loading_calendars'] = 'Caricamento dei calendari...';

// Preferenze.
$labels['default_calendar']    = 'Calendario predefinito per gli inviti';
$labels['no_default_calendar'] = '(chiedi ogni volta)';

// Oggetto delle risposte.
$labels['reply_subject_accepted']  = 'Accettato';
$labels['reply_subject_declined']  = 'Rifiutato';
$labels['reply_subject_tentative'] = 'Forse';

$messages = [];

// Avviso sui pulsanti che il groupware dell'organizzatore mette nel corpo del
// messaggio: puntano al SUO server e aggiornano solo la sua copia dell'evento.
$messages['organizer_links_warning'] = 'Attenzione: i pulsanti dentro il messaggio portano al '
    . 'server di chi ti ha invitato e aggiornano soltanto il suo calendario. '
    . 'Usa i pulsanti qui sotto per rispondere e salvare l\'appuntamento anche nel tuo. '
    . 'Se li hai già usati, puoi comunque aggiungerlo qui: non verrà creato un doppione.';

$messages['accepted_ok']  = 'Invito accettato e salvato in "$calendar".';
$messages['declined_ok']  = 'Invito rifiutato e aggiornato in "$calendar".';
$messages['tentative_ok'] = 'Risposta provvisoria salvata in "$calendar".';
$messages['stored_ok']    = 'Appuntamento salvato in "$calendar".';
// Nextcloud consegna da sé una copia dell'invito nel calendario predefinito:
// se l'utente ne sceglie un altro si evita la seconda copia, e lo si dice.
$messages['adopted_moved']    = 'Era già in "$from" (consegnato da Nextcloud): l\'ho spostato qui, non ci sono doppioni.';
$messages['adopted_replaced'] = 'Era già in "$from" (consegnato da Nextcloud): ora c\'è una sola copia, qui.';
$messages['adopted_kept']     = 'Era già in "$from" (consegnato da Nextcloud) e lì è rimasto: non è stato possibile spostarlo, quindi non ci sono doppioni.';
$messages['removed']      = 'Appuntamento rimosso dal calendario.';

// Risposta ricevuta da un invitato (METHOD:REPLY): si applica all'evento dell'organizzatore.
$messages['applying_reply']        = 'Aggiorno lo stato del partecipante...';
$messages['reply_applied']         = 'Stato aggiornato: $who — $status (appuntamento in "$calendar").';
$messages['reply_unchanged']       = 'Lo stato di $who nell\'appuntamento è già aggiornato ($status).';
$messages['reply_outdated']        = 'Di $who è già stata applicata una risposta più recente di questa: lo stato non cambia.';
$messages['reply_stale']           = 'Questa risposta riguarda una versione precedente dell\'appuntamento: non è stata applicata.';
$messages['reply_occurrence']      = 'La risposta riguarda una singola occorrenza di un appuntamento ricorrente: non è stata applicata.';
$messages['reply_not_invited']     = '$who non risulta fra i partecipanti dell\'appuntamento: la risposta non è stata applicata.';
$messages['reply_not_found']       = 'Non trovo questo appuntamento nei tuoi calendari: la risposta non è stata applicata.';
$messages['reply_not_organizer']   = 'Non sei l\'organizzatore di questo appuntamento: la risposta non viene applicata.';
$messages['reply_no_uid']          = 'La risposta non indica a quale appuntamento si riferisce: non viene applicata.';
$messages['reply_no_attendee']     ='La risposta non indica chiaramente chi risponde, oppure non è un\'accettazione, un rifiuto o una risposta provvisoria: non viene applicata.';
$messages['reply_sender_mismatch'] = 'Il mittente del messaggio ($sender) non coincide con il partecipante che risponde ($attendee): la risposta non viene applicata.';
$messages['reply_sent']   = 'La risposta è stata inviata all\'organizzatore.';
$messages['reply_failed'] = 'ATTENZIONE: la risposta all\'organizzatore NON è stata inviata, nel suo calendario risulterai ancora in attesa.';

// Rifiuto di un invito mai accettato: nessun evento viene creato, per non
// riempire il calendario di appuntamenti a cui non si partecipa.
$messages['answered_without_saving'] = 'Risposta registrata senza aggiungere l\'appuntamento al calendario.';
$messages['calendar_required']       = 'Scegliere un calendario di destinazione.';

$messages['no_writable_calendar'] = 'Nessun calendario disponibile in scrittura su Nextcloud.';
$messages['calendar_not_found']   = 'Il calendario scelto non è più disponibile. Riprova.';
$messages['itip_not_found']       = 'L\'invito non è più leggibile in questo messaggio.';
$messages['invite_superseded']    = 'Questo invito è superato da una versione più recente: il calendario non è stato modificato.';
$messages['invalid_request']      = 'Richiesta non valida.';
$messages['save_failed']          = 'Salvataggio nel calendario non riuscito.';

// Corpo delle risposte inviate all'organizzatore.
$messages['reply_body_accepted']  = 'Parteciperò a "$summary".';
$messages['reply_body_declined']  = 'Non potrò partecipare a "$summary".';
$messages['reply_body_tentative'] = 'Forse parteciperò a "$summary".';
