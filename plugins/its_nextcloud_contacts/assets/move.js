// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud_contacts — dopo uno spostamento riuscito, toglie la riga
 * spostata dalla vista se è quella aperta.
 *
 * Trascinare un contatto su un'altra rubrica lo SPOSTA davvero
 * (`NextcloudAddressBook::add_to_group()`); l'id con cui la riga compare nella
 * pagina deriva dall'href, e dopo lo spostamento cambia — la riga resterebbe
 * visibile, con un id che non esiste più in quella rubrica, finché non si
 * ricarica la pagina. Chi la ritrascina ottiene «il contatto non è più in
 * questa rubrica», che è vero ma non aiuta a capire cos'è successo.
 *
 * Il core ha già un comando per questo, `remove_group_contacts`, usato per
 * `group_delmembers`: toglie però la SELEZIONE corrente, non id precisi — e la
 * selezione al momento in cui arriva questa risposta (asincrona) non è
 * garantita uguale a quella che ha avviato il trascinamento. Qui il backend
 * manda gli id esatti spostati (`NextcloudAddressBook::takeMoved()`), e si
 * tolgono quelli, indipendentemente da cosa sia selezionato ora. `remove_row()`
 * non fa nulla se l'id non è (più) nel DOM: nessun controllo da fare prima.
 */

'use strict';

if (window.rcube_webmail) {
    rcube_webmail.prototype.its_nextcloud_contacts_moved = function (props) {
        if (this.env.source !== props.source || this.env.group !== props.gid || !this.contact_list) {
            return;
        }

        var i;

        for (i = 0; i < props.cids.length; i++) {
            this.contact_list.remove_row(props.cids[i], false);
        }
    };

    /**
     * Trascinare un contatto su "Account" o "Recently contacted" (le due
     * rubriche che Nextcloud genera e gestisce da sé, sempre in sola lettura)
     * arrivava comunque al server, che rifiutava con un messaggio nativo di
     * Roundcube («La rubrica è in sola lettura») fisso e non personalizzabile
     * — lo decide `group_addmembers.php` del core PRIMA di qualunque gancio di
     * plugin, perché `contact_source()` imposta già il gruppo di destinazione.
     * Non c'è modo di intervenire da un gancio server: si intercetta qui, PRIMA
     * che la richiesta parta, e si chiede comunque al core di fare il resto
     * (copia, altro menu, …) quando il bersaglio non è una di queste due.
     *
     * `its_nextcloud_contacts_books` arriva da `addressBookGet()`: id di ogni
     * rubrica di questa sorgente con la sua scrivibilità e, se non scrivibile
     * perché generata da Nextcloud, quale delle due sia (vedi
     * `its_nextcloud_contacts::bookKind()`).
     *
     * Si riassegna sull'ISTANZA globale `rcmail`, non su
     * `rcube_webmail.prototype`: il core assegna `contacts_drag_menu` dentro
     * il costruttore (`this.contacts_drag_menu = function (...) {...}`), quindi
     * è già una proprietà propria di `rcmail` quando questo script gira — sulla
     * prototype non la si raggiungerebbe mai, la proprietà dell'istanza vince
     * sempre. (`its_nextcloud_contacts_moved` sopra è diverso: è un nome NUOVO,
     * che il core non assegna, quindi lì la prototype basta.)
     */
    if (window.rcmail) {
        var itsContactsDragMenu = rcmail.contacts_drag_menu;

        rcmail.contacts_drag_menu = function (e, to) {
            var books = this.env.its_nextcloud_contacts_books || {},
                book  = to && to.type === 'group' ? books[to.id] : null;

            if (book && !book.writable) {
                var key = book.kind === 'accounts' ? 'book_readonly_accounts'
                    : book.kind === 'recent' ? 'book_readonly_recent'
                        : 'book_readonly',
                    text = this.gettext(key, 'its_nextcloud_contacts', { book: to.name || '' });

                this.display_message(text, 'warning');

                return true;
            }

            return itsContactsDragMenu.call(this, e, to);
        };
    }
}
