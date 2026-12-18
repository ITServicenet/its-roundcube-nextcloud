// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud_contacts — "aggiungi ai contatti" chiede dove salvare.
 *
 * Il comando nativo di Roundcube scrive sempre nella rubrica predefinita, e da lì
 * il contatto va spostato a mano. Qui si intercetta quel comando e si chiede in
 * quale rubrica salvare, prima di scrivere.
 *
 * ## Perché si intercetta il comando invece di aggiungere voci al menu
 *
 * La prima versione aggiungeva una voce di menu per rubrica. Ha richiesto tre
 * correzioni e non funzionava ancora, per un motivo strutturale: quel menu è
 * territorio della skin. `ui.js`, aprendo il menu del mittente, esegue
 * `obj.find('a').off('click')` su tutte le voci e riaggancia il proprio gestore a
 * tutto ciò che ha classe `addressbook` — la stessa classe che serve per l'icona.
 * Ogni convivenza con quel codice dipendeva dall'ordine degli eventi, e i sintomi
 * erano silenziosi: la voce non faceva nulla, oppure il contatto finiva nella
 * rubrica sbagliata.
 *
 * `rcmail.register_command('add-contact', ...)` sostituisce invece il comando:
 * `command_handlers[...]` ha la precedenza sul ramo interno di Roundcube, quindi
 * il gestore nativo non viene eseguito affatto. L'indirizzo arriva come argomento,
 * già calcolato dalla skin — non va più catturato con euristiche — e il punto di
 * ingresso è unico, qualunque elemento della UI inneschi il comando.
 *
 * Nessuna chiamata verso Nextcloud da qui: si posta l'indirizzo al backend, che
 * agisce con l'identità dell'utente (principio P2).
 */

'use strict';

window.its_nextcloud_contacts = window.its_nextcloud_contacts || {};

(function (plugin) {
    /** Etichetta del plugin. */
    function label(name) {
        return rcmail.get_label(name, 'its_nextcloud_contacts');
    }

    /** Rubriche Nextcloud scrivibili, come le manda il backend. */
    function books() {
        return rcmail.env.its_nc_books || [];
    }

    /**
     * Salva nella rubrica scelta.
     *
     * Valore vuoto = rubrica personale di Roundcube: si chiama il metodo nativo,
     * non il comando, per non rientrare in questo stesso gestore.
     */
    function save(address, book) {
        if (!book) {
            rcmail.add_contact(address);

            return;
        }

        var lock = rcmail.set_busy(true, 'its_nextcloud_contacts.adding_contact');

        rcmail.http_post(
            'plugin.its_nextcloud_contacts.addcontact',
            { _address: address, _book: book },
            lock
        );
    }

    /**
     * La copia del plugin che deve aprire la finestra.
     *
     * Il messaggio si legge dentro un iframe, e i dialoghi vivono nella finestra
     * principale: `show_popup_dialog()` inoltra al parent quando è chiamata da un
     * frame. La finestra nasce quindi nel documento del parent mentre il nostro
     * codice continua a girare in quello del frame, con la SUA jQuery — che cerca
     * il `<select>` in un documento dove non c'è, e non ha nemmeno il plugin
     * `dialog` per chiudere. Il risultato: scelta letta come vuota, cioè rubrica
     * personale, qualunque cosa l'utente avesse scelto. È il difetto che faceva
     * "funzionare solo Contatti".
     *
     * Roundcube stesso conosce il problema — in `show_popup_dialog()` si annota la
     * jQuery di provenienza per poter chiudere la finestra. Qui si evita in
     * partenza: nel frame si delega alla copia del plugin del parent, che lavora
     * su un solo documento.
     */
    function chooser() {
        try {
            if (rcmail.is_framed() && parent.its_nextcloud_contacts
                && typeof parent.its_nextcloud_contacts.ask === 'function'
            ) {
                return parent.its_nextcloud_contacts;
            }
        } catch (e) {
            // Stessa origine sempre, ma un errore qui non deve impedire il
            // salvataggio: si prosegue con la copia locale.
        }

        return plugin;
    }

    /** Chiede in quale rubrica salvare. */
    function ask(address) {
        var select = $('<select>')
            .attr({ id: 'its-nc-book-choice', 'class': 'form-control custom-select' });

        $.each(books(), function (i, book) {
            select.append($('<option>').val(book.id).text(book.name));
        });

        // La rubrica personale di Roundcube resta una destinazione legittima: è
        // quella che il comando nativo usa, e togliere la scelta sarebbe una
        // regressione per chi la usa.
        select.append($('<option>').val('').text(label('personal_book')));

        var content = $('<div>').append(
            $('<p>').text(address),
            $('<label>').attr('for', 'its-nc-book-choice').text(label('where_to_save')),
            select
        );

        // I pulsanti si passano in forma di ARRAY con `text` esplicito: la forma a
        // oggetto, combinata con le classi dei pulsanti, produce voci senza
        // etichetta e una voce vuota in più. È annotato nel README del progetto.
        rcmail.show_popup_dialog(content, label('where_to_save'), [
            {
                text: rcmail.get_label('save'),
                'class': 'mainaction save',
                click: function (e, ui, dialog) {
                    // Si legge l'elemento che abbiamo creato, non lo si ricerca
                    // per id: la ricerca dipende da quale documento sta guardando
                    // la jQuery in uso, il riferimento no.
                    var chosen = select.val();

                    (dialog || $(this)).dialog('close');
                    save(address, chosen);
                }
            },
            {
                text: rcmail.get_label('cancel'),
                'class': 'cancel',
                click: function (e, ui, dialog) {
                    (dialog || $(this)).dialog('close');
                }
            }
        ]);
    }

    // Il frame del messaggio deve poter chiamare la finestra di scelta del parent.
    plugin.ask = ask;

    rcmail.addEventListener('init', function () {
        // Senza rubriche scrivibili non c'è nulla da scegliere: il comando nativo
        // resta quello di Roundcube, intatto.
        if (books().length === 0) {
            return;
        }

        rcmail.register_command('add-contact', function (props) {
            var address = typeof props === 'string' ? props : '';

            if (address === '') {
                // Non è mai capitato, ma se capitasse si vedrebbe: una voce che
                // non fa nulla in silenzio è indistinguibile da un guasto.
                rcmail.display_message(label('no_sender'), 'error');

                return;
            }

            chooser().ask(address);
        }, true);
    });
})(window.its_nextcloud_contacts);
