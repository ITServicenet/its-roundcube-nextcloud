<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_files — etichette italiane.
 */

$labels = [];

$labels['from_nextcloud'] = 'Da Nextcloud';
// Le due voci di salvataggio immediato nominano la cartella: $dir e' il
// valore di upload_dir, sostituito a runtime.
$labels['save_to_nextcloud'] = 'Salva su Nextcloud → $dir';
$labels['root_label'] = 'Nextcloud';

$labels['picker_title_attach'] = 'Allega da Nextcloud';
$labels['picker_title_save'] = 'Salva su Nextcloud';
$labels['attach'] = 'Allega';
$labels['save_here'] = 'Salva qui';
$labels['cancel'] = 'Annulla';


// --- condivisione ---
$labels['insert_link'] = 'Inserisci link';
$labels['share_title'] = 'Link di condivisione Nextcloud';
$labels['share_password'] = 'Password';
// La scadenza si chiede come data, non in giorni: è la forma usata dalla UI di
// Nextcloud, e chiedere la stessa cosa in due unità diverse nei due prodotti
// costringe l'utente a fare la conversione a mente.
$labels['share_expire_date'] = 'Scadenza';
$labels['share_existing_title'] = 'Condivisioni già attive';
$labels['share_mode_reuse'] = 'Riusa il link esistente e aggiornalo con i parametri qui sotto';
$labels['share_mode_new'] = 'Crea un nuovo link, lasciando invariato quello esistente';
// Con più file selezionati la scelta vale per TUTTI, e il testo lo dice: al
// singolare («il link esistente») sembrava riguardare un file solo.
$labels['share_mode_reuse_multi'] = 'Dove un file ha già un link, riusalo e aggiornalo con i parametri qui sotto; agli altri ne viene creato uno (vale per tutti i file selezionati)';
$labels['share_mode_new_multi'] = 'Crea un nuovo link per ciascun file selezionato, lasciando invariati quelli esistenti';
// Barra della selezione nel selettore: la selezione attraversa le cartelle.
$labels['selection_clear'] = 'Svuota selezione';
$labels['selection_show'] = 'Mostra elenco';
$labels['selection_hide'] = 'Nascondi elenco';
$labels['selection_remove'] = 'Togli dalla selezione';
$labels['share_allow_edit'] = 'Consenti la modifica del file';
$labels['share_perm_read'] = 'Sola lettura';
$labels['share_perm_edit'] = 'Lettura e modifica';
$labels['share_perm_drop'] = 'Solo caricamento';

// --- allegato grande ---
$labels['too_large_title'] = 'Allegato troppo grande';
$labels['upload_and_share'] = 'Carica e condividi';

$messages = [];

$messages['loading'] = 'Caricamento...';
$messages['attaching'] = 'Download da Nextcloud in corso...';
$messages['saving'] = 'Salvataggio su Nextcloud in corso...';

$messages['empty_folder'] = 'Cartella vuota.';

// Salvataggio degli allegati su Nextcloud.
$labels['save_attachments']      = 'Salva allegati su Nextcloud';
$labels['save_all_to_nextcloud'] = 'Salva tutti su Nextcloud → $dir';
$labels['save_choose_folder']    = 'Salva su Nextcloud in...';
$labels['choose_attachments']    = 'Allegati da salvare';
$labels['select_all']            = 'tutti';
$labels['select_none']           = 'nessuno';
$labels['rename']                = 'rinomina';
$labels['rename_hint']           = 'Cambia il nome con cui il file viene salvato. Senza estensione, resta quella dell\'allegato.';
$labels['new_folder']            = 'Nuova cartella';
$labels['new_folder_prompt']     = 'Nome della nuova cartella';
$labels['conflict_title']        = 'File già presenti';
$labels['conflict_rename']       = 'Mantieni entrambi';
$labels['conflict_overwrite']    = 'Sostituisci';
$labels['conflict_skip']         = 'Salta';
$messages['saved_many']          = '$n allegati salvati in "$dir".';
$messages['saved_many_renamed']  = '$n con un nome diverso, per non sovrascrivere.';
$messages['save_some_failed']    = 'Non salvati: $names.';
$messages['save_none_selected']  = 'Scegli almeno un allegato da salvare.';
$messages['no_attachments']      = 'Questo messaggio non ha allegati.';
$messages['unnamed_attachment']  = 'allegato senza nome';
$messages['conflict_prompt']     = 'In "$dir" esistono già: $names. Cosa vuoi fare?';
$messages['folder_created']      = 'Cartella "$name" creata.';
$messages['folder_missing_fallback'] = 'La cartella "$dir" non esiste su Nextcloud: parto dalla radice.';
$messages['folder_exists']       = 'Esiste già una cartella "$name".';
$messages['folder_name_invalid'] = 'Nome della cartella non valido.';

// Ricerca nel selettore file.
$labels['search_placeholder']    = 'Cerca per nome...';
$labels['search_scope_current']  = 'solo in questa cartella';
$labels['search_results_home']   = 'Risultati in tutto Nextcloud';
$labels['search_results_in']     = 'Risultati in "$dir"';
$labels['search_exit']           = 'torna a sfogliare';
$messages['searching']           = 'Ricerca in corso...';
$messages['search_no_results']   = 'Nessun file corrisponde alla ricerca.';
$messages['search_too_short']    = 'Servono almeno $min caratteri per cercare.';
$messages['search_truncated']    = 'Mostrati solo i primi risultati: restringi la ricerca per vedere il resto.';
$messages['no_selection'] = 'Seleziona almeno un file.';
$messages['too_large'] = 'Troppo grande per essere allegato. Sarà possibile inviarlo come link di condivisione.';
$messages['not_writable'] = 'Non hai i permessi di scrittura su questa cartella.';

$messages['attached_ok'] = '$n file allegati da Nextcloud.';
$messages['saved_ok'] = '"$name" salvato su Nextcloud.';
$messages['saved_renamed'] = 'Un file con lo stesso nome esisteva già: salvato come "$name".';
$messages['save_failed'] = 'Salvataggio su Nextcloud non riuscito.';


$messages['compose_expired'] = 'La bozza non è più disponibile. Ricarica la pagina e riprova.';

// --- condivisione ---
$messages['sharing'] = 'Generazione del link in corso...';
$messages['shared_ok'] = '$n link inseriti nel messaggio.';
// Due forme: con un solo file "1 file selezionati" è sgrammaticato, e si vede
// nel caso più comune.
$messages['share_files_count'] = '$n file selezionati.';
$messages['share_files_count_one'] = '1 file selezionato.';
$messages['selection_count'] = '$n elementi selezionati';
$messages['selection_count_one'] = '1 elemento selezionato';

$messages['password_optional_hint'] = 'Facoltativa: senza, il link è aperto a chi lo riceve.';
$messages['password_required_hint'] = 'Obbligatoria: questa istanza Nextcloud la richiede sui link pubblici.';
$messages['password_min_hint'] = 'Almeno $n caratteri.';

// Il bottone genera la password SUL SERVER: due delle regole dell'istanza
// (password comuni, password violate) si verificano contro elenchi che stanno
// dietro Nextcloud, quindi una password generata nel browser potrebbe essere
// rifiutata proprio da quelle.
$labels['password_generate'] = 'Genera';
$messages['password_generating'] = 'Generazione della password...';
$messages['password_generated'] = 'Password generata: va comunicata a chi riceve il link, perché non viene inserita nel messaggio.';
$messages['password_checking'] = 'Verifica della password...';

// Il motivo ($reason) arriva da Nextcloud, già nella lingua dell'utente.
$messages['password_rejected'] = 'Password rifiutata dall\'istanza: $reason';

$messages['password_rules_hint'] = 'Inoltre: $rules.';
$messages['password_rule_upper_lower'] = 'maiuscole e minuscole';
$messages['password_rule_numeric'] = 'almeno una cifra';
$messages['password_rule_special'] = 'almeno un carattere speciale';
$messages['password_rule_non_common'] = 'non fra le password più comuni';
$messages['password_rule_breached'] = 'non presente in elenchi di password violate';

// Scadenza come data.
$messages['expire_suggested_hint'] = 'Proposta la scadenza predefinita di Nextcloud. Svuota il campo per un link senza scadenza.';
$messages['expire_current_hint'] = 'È la scadenza attuale del link esistente. Modificala per aggiornarla, o svuotala per togliere la scadenza.';
$messages['expire_optional_date_hint'] = 'Facoltativa. Svuota il campo per un link senza scadenza.';
$messages['expire_enforced_date_hint'] = 'Questa istanza Nextcloud impone una scadenza, non oltre il $d.';

// Condivisioni già attive.
// Ogni attributo ha la sua forma negativa: dichiarare solo i positivi rende
// "senza password" indistinguibile da "non rilevato".
$messages['share_has_password'] = 'protetto da password';
$messages['share_no_password'] = 'senza password';
$messages['share_expires_on'] = 'scade il $d';
$messages['share_no_expiry'] = 'senza scadenza';
$messages['share_allows_edit'] = 'modifica consentita';
$messages['share_read_only'] = 'sola lettura';
$messages['share_is_folder'] = 'cartella';

// Cartelle: condivisibili con un link, non allegabili a un messaggio.
$messages['folders_share_only'] = 'Le cartelle si possono condividere con un link, non allegare al messaggio. '
    . 'Usa "Inserisci link".';
$messages['folders_not_attached'] = '$n cartelle non sono state allegate: usa "Inserisci link" per condividerle.';

// Mostrato quando l'istanza consente un solo link pubblico per oggetto: in quel
// caso il riuso non è una preferenza, è l'unica possibilità.
$messages['share_single_link_only'] = 'Questa istanza Nextcloud consente un solo link per file: '
    . 'quello esistente viene riusato e aggiornato con i parametri qui sotto.';

// Mostrato con PIÙ file selezionati insieme, quando almeno uno di essi ha già
// più link attivi: qui non c'è un controllo per scegliere, file per file,
// quale riusare — si può solo aggiungerne un altro per l'intera selezione. Con
// un solo file selezionato si sceglie invece quale dei link esistenti riusare
// (vedi share_mode_reuse).
$messages['share_multiple_existing_hint'] = 'Uno o più file di questa selezione hanno già più link attivi: '
    . 'da qui puoi solo crearne uno nuovo per l\'intera selezione. Per scegliere quale link riusare, '
    . 'condividi i file uno alla volta; per modificare o revocare quelli esistenti, usa Nextcloud.';

$messages['share_allow_edit_hint'] = 'Chi riceve il link potrà modificare il file, non solo scaricarlo.';
$messages['share_perm_drop_hint'] = 'Chi riceve il link può caricare file nella cartella e non vede quelli già presenti. Disponibile solo sulle cartelle.';
// Riuso di un link protetto da password: la password non è leggibile, quindi chi scrive
// non potrebbe darla al destinatario. Senza una password nuova non si riusa.
$messages['protected_not_reused'] = 'Il link già esistente per "$name" è protetto da una password che non si può leggere, '
    . 'quindi non è stato riusato: ne è stato creato uno nuovo.';
$messages['share_password_will_change'] = 'riusandolo la password verrà cambiata';
$messages['share_protected_reuse_help'] = 'I link senza password si riusano così come sono. I link protetti da password '
    . 'si possono riusare, ma la loro password verrà cambiata: scrivi qui sotto quella nuova.';
$messages['share_reuse_needs_password'] = 'Riusando questo link la sua password verrà cambiata (quella attuale non si può '
    . 'leggere): scrivi qui sotto la nuova, e chi lo ha già ricevuto dovrà usare quella. '
    . 'Oppure scegli «Crea un nuovo link».';
$messages['share_reuse_needs_password_no_new'] = 'Riusando questo link la sua password verrà cambiata (quella attuale non si '
    . 'può leggere): scrivi qui sotto la nuova, e chi lo ha già ricevuto dovrà usare quella.';
$messages['perm_note_drop_not_allowed'] = '$name: questa istanza Nextcloud non consente i link di solo caricamento. Il link è in sola lettura.';
$messages['perm_note_drop_needs_folder'] = '$name non è una cartella: il solo caricamento vale solo sulle cartelle. Il link è in sola lettura.';
$messages['perm_note_drop_unknown_type'] = '$name: non è stato possibile verificare se è una cartella. Il link è in sola lettura.';

$messages['policy_multiple_links_disabled'] = 'Questa istanza Nextcloud consente un solo link pubblico per file: '
    . 'non è possibile crearne un altro.';

$messages['insert_failed'] = 'Non è stato possibile inserire i link nel messaggio. '
    . 'Copiali da qui:';
$messages['link_unknown_origin'] = 'Il link di "$name" punta a un indirizzo diverso da quello configurato: '
    . 'potrebbe non essere apribile dal destinatario. Segnalalo all\'amministratore.';

// Violazioni delle policy dell'istanza. Le chiavi corrispondono ai valori
// restituiti da SharePolicy::validate().
$messages['policy_links_disabled'] = 'Questa istanza Nextcloud non consente i link pubblici.';
$messages['policy_password_required'] = 'Questa istanza Nextcloud richiede una password sui link pubblici.';
$messages['policy_password_too_short'] = 'La password è troppo corta per le regole di questa istanza Nextcloud.';
$messages['policy_expire_required'] = 'Questa istanza Nextcloud richiede una scadenza sui link pubblici.';
$messages['policy_expire_too_far'] = 'La scadenza indicata supera il massimo consentito da questa istanza Nextcloud.';

// --- allegato grande ---
$messages['too_large_prompt'] = 'La selezione pesa $size, oltre il limite di $limit per gli allegati. '
    . 'Vuoi caricare i file su Nextcloud nella cartella "$dir" e inserire nel messaggio il link di condivisione?';
$messages['uploading_to_nextcloud'] = 'Caricamento su Nextcloud in corso...';
$messages['uploaded_shared_ok'] = '$n file caricati in "$dir" su Nextcloud e link inseriti nel messaggio.';
$messages['uploaded_not_shared'] = 'I file sono stati caricati in "$dir" su Nextcloud, '
    . 'ma non è stato possibile generare i link. I file non sono stati perduti.';
$messages['upload_failed'] = 'Caricamento su Nextcloud non riuscito.';
$messages['upload_rejected_by_server'] = 'Il file è stato rifiutato dal web server perché troppo grande. '
    . 'Serve alzare il limite di upload lato server.';
$messages['upload_too_large_for_php'] = 'Il file supera il limite di upload di PHP ($size) e non è arrivato al server. '
    . 'Segnalalo all\'amministratore.';
