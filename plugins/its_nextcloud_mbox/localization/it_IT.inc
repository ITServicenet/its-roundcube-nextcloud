<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

$labels   = [];
$messages = [];

// Il prefisso ITS dice che è una funzione del prodotto ITServiceNet (come «ITS Nextcloud»).
$labels['section_title'] = 'ITS Caselle aggiuntive';
$labels['form_title_add'] = 'Aggiungi una casella';
$labels['form_title_edit'] = 'Modifica la casella';

$labels['col_label'] = 'Nome';
$labels['col_email'] = 'Indirizzo';
$labels['col_server'] = 'Server IMAP';
$labels['action_edit'] = 'Modifica';
$labels['action_probe'] = 'Prova';
$labels['action_delete'] = 'Elimina';

$labels['field_label'] = 'Nome della casella';
$labels['field_name'] = 'Nome del mittente';
$labels['field_email'] = 'Indirizzo e-mail';
$labels['field_imap_uri'] = 'Server IMAP';
$labels['field_imap_user'] = 'Utente IMAP';
$labels['field_imap_pass'] = 'Password IMAP';
$labels['field_smtp_uri'] = 'Server SMTP';
$labels['field_smtp_same'] = 'Per l\'SMTP usa utente e password dell\'IMAP';
$labels['field_smtp_user'] = 'Utente SMTP';
$labels['field_smtp_pass'] = 'Password SMTP';
$labels['field_sieve_uri'] = 'Server dei filtri (facoltativo)';
$labels['field_sieve_off'] = 'Nascondi i filtri per questa casella (il suo server non li offre)';

$labels['button_save'] = 'Salva la casella';
$labels['button_test'] = 'Prova la connessione';
$labels['button_add'] = '+ Aggiungi casella';
$labels['button_cancel'] = 'Annulla';

// Descrizione in cima alla sezione, sul modello di «ITS Nextcloud»: che cosa è, come funziona, come si
// indica il server, chi la fornisce. Testo semplice: nessun markup nei file di localizzazione.
$messages['intro_lead'] = 'Aggiungi altre caselle di posta (un altro dominio, una PEC) e usale dalla stessa '
    . 'webmail, senza uscire e rientrare.';
$messages['intro_switch'] = 'Una casella alla volta: dal selettore in cima alle cartelle scegli quale usare, e la '
    . 'pagina si ricarica su quella. La tua casella principale, quella con cui accedi, resta sempre disponibile; '
    . 'da Nextcloud si apre sempre lei.';
$messages['intro_send'] = 'Leggi e scrivi da ogni casella: la posta parte dal server della casella in uso, con la '
    . 'sua identità e la sua firma. Anche i filtri e la cartella degli inviati sono quelli di quel server.';
$messages['intro_secure'] = 'Ogni casella ha la sua password, che inserisci qui una volta sola: è conservata '
    . 'cifrata sul server e non viene mai mostrata.';
$messages['intro_tls'] = 'Come indicare il server. ssl:// è la connessione cifrata fin dal primo istante '
    . '(IMAPS sulla porta 993, SMTPS sulla 465): è la scelta da preferire. tls:// (STARTTLS, porta 143 per '
    . 'l\'IMAP e 587 per l\'SMTP) parte in chiaro e passa alla cifratura subito dopo: usala solo se il fornitore '
    . 'non offre ssl://, perché con tls:// un server che non offre STARTTLS, o chi sta in mezzo, può far proseguire '
    . 'l\'IMAP senza cifratura.';
$messages['intro_vendor'] = 'Caselle aggiuntive ITS, sviluppate e distribuite da ITServiceNet.';
$messages['count'] = 'Caselle aggiunte: $n di $max.';
$messages['empty'] = 'Non hai ancora aggiunto nessuna casella.';

$messages['hint_imap_uri'] = 'Preferisci ssl:// (IMAPS), per esempio ssl://mail.esempio.it:993. Con tls:// (STARTTLS) la porta è la 143. Senza porta: 993 con ssl://, 143 con tls://.';
$messages['hint_smtp_uri'] = 'Preferisci ssl:// (SMTPS), per esempio ssl://smtp.esempio.it:465. Con tls:// (STARTTLS) la porta è la 587. Senza porta: 465 con ssl://, 587 con tls://.';
$messages['hint_sieve_off'] = 'Lasciala spenta se il server della casella ha i filtri: «Prova la connessione» dice se ci sono. Serve solo per un server che non li offre, per non mostrare un errore di connessione nella pagina dei filtri.';
$messages['hint_sieve_uri'] ='Lascialo vuoto per usare lo stesso server dell\'IMAP (tls://server:4190). Indicalo solo se i filtri stanno su un altro server o su un\'altra porta, per esempio tls://sieve.esempio.it:4190. Si usano utente e password dell\'IMAP.';
// Per le password non c'è un suggerimento fisso: il segnaposto del campo cambia da solo fra
// «obbligatoria» (casella nuova) e «lasciala vuota per tenere quella salvata» (modifica).

$messages['password_keep'] = 'Lasciala vuota per tenere quella già salvata.';
$messages['password_required'] = 'Obbligatoria per una nuova casella.';

$messages['working'] = 'Operazione in corso...';
$messages['saved'] = 'Casella salvata.';
$messages['deleted'] = 'Casella eliminata.';
$messages['confirm_delete'] = 'Eliminare la casella e le sue credenziali salvate?';
$messages['session_expired'] = 'La sessione è scaduta: ricarica la pagina.';
$messages['check_fields'] = 'Controlla i campi evidenziati.';
$messages['too_many_probes'] = 'Troppe prove di connessione: riprova fra $s secondi.';

$messages['probe_ok'] = 'connessione riuscita';
$messages['probe_connect'] = 'impossibile collegarsi al server';
$messages['probe_tls'] = 'problema con la connessione cifrata o con il certificato';
$messages['probe_auth'] = 'utente o password rifiutati';
$messages['probe_error'] = 'errore';
$messages['probe_sieve_label'] = 'Filtri';
$messages['probe_sieve_off'] = 'disattivati per questa casella';

// --- più schede: la casella in uso è cambiata altrove
$messages['stale_title'] = 'La casella in uso è cambiata';
$messages['stale_message'] = 'In un\'altra scheda hai cambiato casella: questa pagina mostra ancora i messaggi di quella di prima e non va più usata. Ricaricala per continuare.';
$messages['stale_reload'] = 'Ricarica la pagina';

// --- invio: mittente
$messages['sender_not_active'] = 'Il mittente deve essere l\'indirizzo della casella in uso ($email): scegli l\'identità giusta, oppure cambia casella dal selettore in cima alle cartelle.';
$messages['sender_of_other'] = 'Questo mittente appartiene a una casella aggiunta: per usarlo passa a quella casella dal selettore in cima alle cartelle.';

// --- selettore della casella in uso (schermata della posta)
$messages['switch_title'] = 'Cambia casella';
$messages['main_label'] = 'Principale';
$messages['switch_active'] = 'In uso';
$messages['confirm_compose'] = 'Ci sono $n messaggi in composizione: cambiando casella andranno persi. Continuare?';
$messages['switch_failed'] = 'Impossibile passare alla casella «$l»: $r.';

$messages['err_required'] = 'Campo obbligatorio.';
$messages['err_too_long'] = 'Testo troppo lungo.';
$messages['err_invalid'] = 'Valore non valido.';
$messages['err_duplicate'] = 'Esiste già una casella uguale.';
$messages['err_scheme'] = 'Indica ssl:// oppure tls:// davanti al server.';
$messages['err_format'] = 'Indirizzo del server non valido.';
$messages['err_host'] = 'Nome del server non valido.';
$messages['err_port'] = 'Porta non valida (1-65535).';
$messages['err_not_allowed'] = 'Questo server non è tra quelli consentiti dall\'amministratore.';
$messages['err_private'] = 'Il server è su una rete privata o su un indirizzo riservato (localhost, link-local): l\'amministratore non lo ammette.';
$messages['err_port_private'] = 'Per un server su una rete privata la porta deve essere quella della posta: IMAP 143 o 993, SMTP 25, 465 o 587, filtri 4190.';
$messages['err_unresolvable'] = 'Il nome del server non si risolve.';
$messages['err_unreadable'] = 'La password salvata non è più leggibile: inseriscila di nuovo.';
$messages['err_limit'] = 'Hai raggiunto il numero massimo di caselle.';
$messages['err_unknown'] = 'Casella non trovata.';
