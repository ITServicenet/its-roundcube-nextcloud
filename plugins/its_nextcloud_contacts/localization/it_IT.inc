<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_contacts — etichette italiane.
 *
 * Poche: le rubriche compaiono con il proprio nome fra le sorgenti di Roundcube,
 * e l'interfaccia dei contatti è quella nativa.
 */

$labels = [];

$labels['sourcename'] = 'Contatti Nextcloud';

$messages = [];

// --- Scrittura -------------------------------------------------------------
// I contatti si creano e si modificano anche da Roundcube, ma non in tutte le
// rubriche: quali siano scrivibili lo decide Nextcloud con le ACL. Questi
// messaggi dicono cosa fare, non solo cosa non è andato.

$messages['no_writable_book'] = 'Nessuna rubrica Nextcloud in cui scrivere: quelle che vedi sono '
    . 'condivise in sola lettura. Crea una rubrica tua su Nextcloud, oppure chiedi il permesso di '
    . 'modifica a chi te le ha condivise.';

$messages['book_readonly'] = 'La rubrica "$book" è condivisa in sola lettura: i contatti si '
    . 'modificano su Nextcloud, o in una rubrica tua.';

// Le due rubriche qui sotto le genera e le gestisce Nextcloud stesso: sono
// sempre in sola lettura per chiunque, non solo per questo utente. Dirlo con lo
// stesso messaggio della condivisione manderebbe a chiedere un permesso che non esiste.
$messages['book_readonly_accounts'] = 'La rubrica "$book" è l\'elenco automatico degli account di '
    . 'Nextcloud: la genera e la mantiene Nextcloud stesso, non si scrive né da qui né da Nextcloud. '
    . 'Per aggiungere qualcuno ai tuoi contatti, scegli una rubrica tua.';

$messages['book_readonly_recent'] = 'La rubrica "$book" è generata automaticamente da Nextcloud con '
    . 'i contatti usati di recente: non si scrive né da qui né da Nextcloud. Per tenere un contatto, '
    . 'spostalo in una rubrica tua.';

$messages['contact_gone'] = 'Il contatto non è più in questa rubrica: potrebbe essere stato '
    . 'eliminato, o spostato altrove (anche da qui, in un tentativo precedente). Ricarica l\'elenco.';

$messages['groups_in_nextcloud'] = 'I gruppi qui sono le tue rubriche Nextcloud: si creano, si '
    . 'rinominano e si eliminano su Nextcloud.';

// Spostare un contatto fra due rubriche proprie (trascinandolo) funziona: vedi
// NextcloudAddressBook::add_to_group(). Qui solo i casi in cui non riesce.
$messages['move_conflict'] = 'Nella rubrica di destinazione esiste già un contatto con lo stesso '
    . 'nome file: lo spostamento non è stato eseguito. Riprova, o spostalo da Nextcloud.';

$messages['remove_is_delete'] = 'Un contatto appartiene a una sola rubrica: togliercelo '
    . 'significa eliminarlo. Usa Elimina, se è questo che vuoi.';

// Etichetta del campo con cui si sceglie la rubrica di destinazione: compare nel
// modulo del contatto, dove il menu delle sorgenti non arriva.
$labels['nc_book'] = 'Rubrica Nextcloud';

$messages['cache_stale'] = 'La copia locale dei contatti era di un formato precedente ed è stata '
    . 'aggiornata: riprova a salvare.';

// --- Aggiungi ai contatti dal messaggio ------------------------------------


$messages['added_to_book'] = 'Contatto aggiunto a "$book".';
$messages['adding_contact'] = 'Aggiunta del contatto in corso...';
$messages['book_gone'] = 'La rubrica scelta non è più disponibile in scrittura: ricarica la pagina.';

$messages['already_in_book'] = 'Questo contatto è già nella rubrica "$book".';

// Se l'indirizzo del mittente non arriva, lo si dice: un comando che non fa nulla
// senza spiegare perché è indistinguibile da un guasto.
$messages['no_sender'] = 'Non è stato possibile leggere l\'indirizzo del mittente: riprova.';

$labels['where_to_save'] = 'In quale rubrica salvare il contatto?';
$labels['personal_book'] = 'Rubrica personale di Roundcube';
