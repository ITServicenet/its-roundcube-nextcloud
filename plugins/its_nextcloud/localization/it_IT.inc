<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — etichette italiane.
 *
 * I messaggi d'errore dicono cosa è andato storto e cosa fare, senza scuse e
 * senza gergo: è la regola di scrittura del progetto.
 */

$labels = [];

$labels['section_title'] = 'ITS Nextcloud';

// Scelta del tema grafico (Preferenze → Interfaccia utente). Cambia solo colori e carattere.
$labels['theme_label']       = 'Tema grafico';
$labels['theme_default']     = 'Predefinito del server';
$labels['theme_name_none']   = 'ITServiceNet classico';
$labels['theme_name_standard'] = 'Standard';
$labels['theme_name_its365']   = 'ITServiceNet 360 (blu e grigi)';

// Descrizione in cima alla pagina: cosa fa l'integrazione e dove se ne vede
// l'effetto. Le voci dell'elenco compaiono solo se il plugin corrispondente è
// installato.
$labels['intro_lead'] = 'Queste credenziali collegano Roundcube al tuo account Nextcloud. '
    . 'Con una sola app-password vengono usati i protocolli WebDAV per i file, '
    . 'CalDAV per i calendari e CardDAV per le rubriche.';

$labels['intro_files'] = 'File (WebDAV): allega da Nextcloud o inserisci un link di condivisione, '
    . 'anche per le cartelle. Gli allegati ricevuti si salvano su Nextcloud.';

$labels['intro_calendar'] = 'Calendari (CalDAV): rispondi agli inviti (accetta, rifiuta, "forse") '
    . 'scegliendo il calendario Nextcloud, anche condiviso in scrittura.';

$labels['intro_contacts'] = 'Contatti (CardDAV): le rubriche Nextcloud sono sorgenti di Roundcube '
    . '— indirizzi suggeriti in composizione, contatti che si creano e modificano anche da qui. '
    . 'Da un messaggio ricevuto scegli subito in quale rubrica salvare.';

$labels['intro_credentials'] = 'La stessa app-password vale per tutte le funzioni elencate: '
    . 'si inserisce una volta sola qui. Revocandola su Nextcloud si interrompono tutte.';

// Provenienza dell'integrazione. Va in fondo alla descrizione perché risponde a
// una domanda diversa da "a cosa serve questa pagina": chi la fornisce e a chi
// rivolgersi. In cima ruberebbe attenzione alle istruzioni.
$labels['intro_vendor'] = 'Integrazione ITS Nextcloud, sviluppata e distribuita da '
    . 'ITServiceNet.';

$labels['server'] = 'Server Nextcloud';
$labels['nc_username'] = 'Utente Nextcloud';
$labels['nc_username_help'] = 'È il nome utente con cui accedi a Nextcloud, che può essere diverso dal tuo indirizzo '
    . 'di posta. Se coincide con la parte dell\'indirizzo che precede la @ puoi lasciare il campo vuoto: verrà '
    . 'usata quella. Altrimenti scrivilo qui. Dopo aver verificato la connessione il campo mostra l\'utente che '
    . 'Nextcloud ha riconosciuto. Se lo modifichi, verifica di nuovo la connessione: la app-password appartiene '
    . 'a un solo account.';
$labels['status'] = 'Stato della connessione';

$labels['apppassword'] = 'App-password';
$labels['apppassword_placeholder'] = 'Incolla la app-password';
$labels['apppassword_saved'] = 'Una app-password è salvata';
$labels['apppassword_help'] = 'Generala su Nextcloud in Impostazioni → Sicurezza → Dispositivi e sessioni. '
    . 'Viene mostrata una sola volta, funziona anche con l\'autenticazione a due fattori e puoi revocarla '
    . 'quando vuoi senza cambiare la password principale. Lascia il campo vuoto per mantenere quella già salvata.';

$labels['verify'] = 'Verifica connessione';
$labels['forget'] = 'Rimuovi password salvata';

$messages = [];

$messages['not_configured'] = 'L\'integrazione con Nextcloud non è configurata.';
$messages['session_expired'] = 'La sessione è scaduta. Ricarica la pagina e riprova.';

$messages['status_rejected'] = 'Nextcloud ha rifiutato la app-password salvata per l\'utente "$user". '
    . 'Non è stata cancellata: controlla l\'utente Nextcloud e premi «Verifica connessione», '
    . 'oppure incolla una nuova app-password.';
$messages['verify_ok'] = 'Connesso a Nextcloud come $user.';
// Lo user di Nextcloud può non coincidere con la posta: è un caso lecito, non un
// avviso. Si dice cosa Nextcloud ha riconosciuto, e basta.
$messages['verify_alias'] = 'Connesso a Nextcloud come "$nc" (accesso con "$login"). '
    . 'Va bene: lo user di Nextcloud e l\'indirizzo di posta possono essere diversi.';
$messages['verify_typed_alias'] = 'La app-password funziona: Nextcloud risponde come "$nc" (accesso con "$login"). '
    . 'Premi Salva per memorizzarla: l\'utente Nextcloud verrà impostato su "$nc".';
$messages['username_adopted'] = 'L\'utente Nextcloud è stato impostato su "$user", quello che Nextcloud ha riconosciuto.';
$messages['verify_auth_failed'] = 'Nextcloud ha rifiutato la credenziale. Se hai l\'autenticazione a due fattori '
    . 'attiva, serve una app-password.';

// Caso distinto dal precedente: non è stata inviata alcuna credenziale, quindi
// non c'è nessun rifiuto da parte di Nextcloud. Dirlo come rifiuto manda a
// cercare il problema sull'app-password o sulla 2FA, mentre basta salvarne una.
$messages['verify_missing_credential'] = 'Nessuna credenziale da verificare: incolla la app-password nel campo '
    . 'qui sopra, poi premi Salva.';

// Esito della verifica di una app-password appena incollata e non ancora
// salvata: dire "funziona" senza dire che non è memorizzata farebbe credere di
// aver finito.
$messages['verify_typed_ok'] = 'La app-password funziona: Nextcloud risponde come $user. Premi Salva per '
    . 'memorizzarla.';
$messages['verify_typed_rejected'] = 'Nextcloud ha rifiutato la app-password che hai incollato. Controlla di '
    . 'averla copiata per intero e che sia stata generata su questo server Nextcloud.';
$messages['verify_unreachable'] = 'Nextcloud non ha risposto. Potrebbe essere spento, o l\'indirizzo del server '
    . 'potrebbe essere sbagliato.';
$messages['verify_failed'] = 'La verifica della connessione è fallita.';
$messages['verify_running'] = 'Verifica della connessione in corso...';

$messages['apppassword_saved_ok'] = 'App-password salvata e verificata.';
$messages['apppassword_saved_invalid'] = 'App-password salvata, ma Nextcloud l\'ha rifiutata. '
    . 'Controlla di averla copiata per intero.';
$messages['forget_confirm'] = 'Rimuovere la app-password Nextcloud salvata? Dovrai reinserirla per usare '
    . 'file e calendari.';
$messages['forget_done'] = 'Password Nextcloud salvata rimossa.';

// --- Errori, allineati alla gerarchia delle eccezioni ----------------------
$messages['error_generic'] = 'Operazione su Nextcloud non riuscita.';
$messages['error_not_configured'] = 'L\'integrazione con Nextcloud non è configurata.';
$messages['error_auth'] = 'Nextcloud ha rifiutato la credenziale. Controlla l\'utente Nextcloud e la app-password '
    . 'in Impostazioni → ITS Nextcloud, poi premi «Verifica connessione».';
$messages['error_credential_rejected'] = 'Nextcloud ha rifiutato la app-password salvata, che non è stata cancellata: '
    . 'controlla l\'utente Nextcloud in Impostazioni → ITS Nextcloud e premi «Verifica connessione», '
    . 'oppure incolla una nuova app-password.';
$messages['error_no_credential'] = 'Nessuna credenziale Nextcloud configurata: inseriscine una in '
    . 'Impostazioni → ITS Nextcloud.';
$messages['error_forbidden'] = 'Non hai i permessi per questo elemento su Nextcloud.';
$messages['error_not_found'] = 'L\'elemento non esiste più su Nextcloud.';
$messages['error_conflict'] = 'L\'elemento è stato modificato su Nextcloud nel frattempo.';
$messages['error_quota'] = 'Lo spazio disponibile su Nextcloud è esaurito.';
$messages['error_unreachable'] = 'Nextcloud non è raggiungibile in questo momento. La posta non è interessata.';
$messages['error_protocol'] = 'Nextcloud ha restituito una risposta inattesa.';
$messages['error_invalid_path'] = 'Percorso del file non valido.';
// $msg è il messaggio di Nextcloud, già localizzato dal server: si mostra così com'è.
$messages['error_server_message'] = 'Nextcloud: $msg';

// Pagina di accesso: cosa e' questa webmail, e chi la fa.
$labels['login_tagline'] = 'Posta, calendario, contatti e file del tuo Nextcloud, in un\'unica interfaccia.';
$labels['login_site']    = 'Scopri ITServiceNet';
