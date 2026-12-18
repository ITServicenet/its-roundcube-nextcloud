// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud_files — selettore file e integrazione con posta.
 *
 * Nessuna chiamata verso Nextcloud da qui: il browser parla solo con Roundcube,
 * che a sua volta parla con Nextcloud lato server (principio P2
 * dell'architettura). Questo file non conosce l'URL di Nextcloud né alcuna
 * credenziale.
 */

'use strict';

window.its_nextcloud_files = window.its_nextcloud_files || {};

(function (plugin) {
    /** Stato del dialog aperto. Null quando è chiuso. */
    var state = null;

    function label(key) {
        return rcmail.get_label(key, 'its_nextcloud_files');
    }

    /**
     * Condivisione in attesa della convalida della password.
     *
     * Serve perché la convalida è una chiamata al server: il dialog non si può
     * chiudere prima di conoscerne l'esito, altrimenti una password rifiutata
     * lascerebbe l'utente senza il campo da correggere.
     */
    var pendingShare = null;

    /**
     * Elementi del selettore, cercati DENTRO il contenuto del dialogo.
     *
     * Non con un selettore globale: aprendo il selettore dal riquadro di
     * anteprima di un messaggio, Roundcube inoltra il dialogo alla finestra
     * PADRE (`show_popup_dialog` → `parent.rcmail`), quindi gli elementi non
     * stanno nel documento in cui gira questo codice. Cercarli lì non dà
     * errore: semplicemente non trova nulla, e il selettore resta per sempre su
     * "Caricamento...". Il nodo del contenuto invece è lo stesso ovunque venga
     * mostrato, ed è l'unico riferimento affidabile.
     */
    function ui(selector) {
        return state && state.$content ? state.$content.find(selector) : $();
    }

    /** Pulsante della barra del dialogo, raggiunto a partire dal contenuto. */
    function dialogButton(selector) {
        return state && state.$content ? state.$content.closest('.ui-dialog').find(selector) : $();
    }

    // -------------------------------------------------------------------------
    // Dialog
    // -------------------------------------------------------------------------

    /**
     * Apre il selettore.
     *
     * @param {string} mode    'attach' oppure 'save'
     * @param {object} context dati necessari alla conferma
     */
    plugin.open = function (mode, context) {
        state = {
            mode: mode,
            context: context || {},
            dir: mode === 'save' ? (rcmail.env.its_nextcloud_files || {}).start_dir || '' : '',
            entries: [],
            selected: {},

            // Allegati del messaggio e quelli spuntati, in modalità salva.
            attachments: [],
            parts: {},

            // Nomi cambiati dall'utente, parte -> nome. Solo quelli davvero
            // cambiati: il server, non trovandone uno, usa il nome originale.
            names: {},

            // {term, scope} mentre si guardano dei risultati, null sfogliando.
            search: null
        };

        var $content = $('<div>').addClass('its-nc-picker');

        // In modalità salva si sceglie PRIMA cosa salvare: l'elenco sta in
        // cima, sopra la destinazione, perché è l'ordine in cui si ragiona.
        if (mode === 'save') {
            $content.append($('<div>').addClass('its-nc-attachments').text(label('loading')));
        }

        $content
            .append(buildSearchBar())
            .append($('<div>').addClass('its-nc-breadcrumbs'));

        // La selezione attraversa le cartelle e le ricerche (si possono
        // allegare o condividere file di cartelle diverse insieme), quindi deve
        // vedersi sempre: un file spuntato altrove e non più visibile finiva
        // nella condivisione senza che l'utente lo sapesse.
        if (mode === 'attach') {
            $content.append(buildSelectionBar());
        }

        $content.append($('<div>').addClass('its-nc-list').text(label('loading')));

        // Forma ad ARRAY con `text` esplicito, e senza `button_classes`.
        //
        // La forma a oggetto (`{etichetta: funzione}`) sembra più naturale, ma
        // combinata con `button_classes` di Roundcube produce due difetti:
        // il valore diventa un oggetto senza `text`, e jQuery UI genera un
        // pulsante SENZA etichetta; inoltre la normalizzazione di Roundcube
        // aggiunge al volo una chiave `class`, che jQuery UI interpreta come un
        // pulsante in più — vuoto. Risultato: tre pulsanti, due senza scritta.
        //
        // Con la forma ad array la normalizzazione non viene invocata e le
        // classi si passano per pulsante.
        var buttons = [
            {
                text: mode === 'save' ? label('save_here') : label('attach'),
                'class': 'mainaction',
                click: function () {
                    plugin.confirm();
                }
            }
        ];

        // Creare la cartella da qui evita il giro "esci, creala su Nextcloud,
        // ricomincia". Solo in salva: in allega non c'è niente da creare.
        if (mode === 'save') {
            buttons.push({
                text: label('new_folder'),
                'class': 'its-nc-mkdir-btn',
                click: function () {
                    plugin.askNewFolder();
                }
            });
        }

        // In modalità allega si può anche condividere: il file resta su
        // Nextcloud e nel messaggio va il link. È un'azione distinta, non una
        // variante dell'allegato, quindi ha un pulsante suo.
        if (mode === 'attach') {
            buttons.push({
                text: label('insert_link'),
                'class': 'its-nc-share-btn',
                click: function () {
                    plugin.openShareOptions();
                }
            });
        }

        buttons.push({
            text: label('cancel'),
            click: function () {
                plugin.close();
            }
        });

        // Il contenuto si conserva: è il punto da cui si raggiungono gli
        // elementi del dialogo, ovunque Roundcube decida di mostrarlo.
        state.$content = $content;

        state.dialog = rcmail.show_popup_dialog($content, label(mode === 'save' ? 'picker_title_save' : 'picker_title_attach'), buttons, {
            width: 620,
            height: 460,
            closeOnEscape: true,
            close: function () {
                state = null;
            }
        });

        plugin.load(state.dir);

        if (mode === 'save') {
            rcmail.http_post('plugin.its_nextcloud_files.attachments', {
                _uid: state.context.uid,
                _mbox: state.context.mbox
            });
        }
    };

    plugin.close = function () {
        if (state && state.dialog) {
            state.dialog.dialog('close');
        }

        state = null;
    };

    /** Chiede al backend il contenuto di una cartella. */
    plugin.load = function (dir) {
        if (!state) {
            return;
        }

        state.dir = dir || '';
        state.search = null;

        // Si svuota anche il campo: lasciarci dentro un termine mentre si
        // sfoglia un'altra cartella farebbe credere che l'elenco sia filtrato.
        ui('.its-nc-search-input').val('');
        ui('.its-nc-list').empty().text(label('loading'));

        rcmail.http_post('plugin.its_nextcloud_files.list', {
            _dir: state.dir,
            _mode: state.mode
        }, rcmail.set_busy(true, 'loading'));
    };

    // -------------------------------------------------------------------------
    // Allegati da salvare
    // -------------------------------------------------------------------------

    /**
     * Elenco degli allegati con le caselle di scelta.
     *
     * Parte spuntato quello da cui si è aperto il menu: è quello che l'utente
     * aveva in mente. Gli altri sono lì a un clic di distanza, che è il punto
     * di tutta la modifica — prima servivano tanti giri quanti gli allegati.
     */
    function renderAttachments() {
        var $box = ui('.its-nc-attachments').empty();

        if (!state.attachments.length) {
            $box.append($('<p>').addClass('its-nc-empty').text(label('no_attachments')));
            return;
        }

        var $head = $('<div>').addClass('its-nc-attachments-head')
            .append($('<span>').addClass('its-nc-attachments-title').text(label('choose_attachments')));

        // Scorciatoie solo quando servono davvero: con un allegato solo
        // sarebbero due comandi per fare quello che fa già la casella.
        if (state.attachments.length > 1) {
            $head.append($('<span>').addClass('its-nc-bulk')
                .append($('<a>').attr('href', '#').text(label('select_all')).on('click', function (e) {
                    e.preventDefault();
                    setAllParts(true);
                }))
                .append($('<span>').text(' / '))
                .append($('<a>').attr('href', '#').text(label('select_none')).on('click', function (e) {
                    e.preventDefault();
                    setAllParts(false);
                })));
        }

        var $list = $('<ul>').addClass('its-nc-attachment-list');

        $.each(state.attachments, function (i, att) {
            var $check = $('<input>').attr({type: 'checkbox', id: 'its-nc-att-' + i})
                .prop('checked', !!state.parts[att.part])
                .on('change', function () {
                    if (this.checked) {
                        state.parts[att.part] = true;
                    } else {
                        delete state.parts[att.part];
                    }
                });

            var $li = $('<li>');

            $li.append(
                $('<label>').attr('for', 'its-nc-att-' + i)
                    .append($check)
                    .append($('<span>').addClass('its-nc-att-name').text(chosenName(att)))
                    .append($('<span>').addClass('its-nc-att-size').text(att.size_text))
            );

            // Il nome resta dentro la label — cliccarlo spunta la casella, come
            // prima. Rinominare è un'azione a parte, con un comando suo: un
            // nome che diventa modificabile al clic farebbe perdere la spunta
            // a chi voleva solo scegliere il file.
            $li.append($('<a>').attr('href', '#').addClass('its-nc-att-rename')
                .attr('title', label('rename_hint'))
                .text(label('rename'))
                .on('click', function (e) {
                    e.preventDefault();
                    editName($li, att);
                }));

            $list.append($li);
        });

        $box.append($head).append($list);
    }

    /** Nome con cui l'allegato verrà salvato: quello scelto, o l'originale. */
    function chosenName(att) {
        return state.names[att.part] || att.name;
    }

    /**
     * Rinomina in riga.
     *
     * Il campo prende il posto della riga invece di aprire un dialogo: con tre
     * allegati da sistemare, tre dialoghi in fila sarebbero tre interruzioni.
     *
     * Invio conferma, Esc annulla, e l'uscita dal campo conferma — perché
     * cliccare altrove dopo aver scritto un nome significa "va bene così", non
     * "butta via quello che ho scritto".
     */
    function editName($li, att) {
        var original = chosenName(att);
        var annullato = false;

        // Confermare ridisegna l'elenco, e rimuovere il campo mentre ha il
        // fuoco fa scattare un altro `blur`: senza questa guardia il nome
        // verrebbe applicato due volte, la seconda su un campo già staccato.
        var chiuso = false;

        var $input = $('<input>')
            .attr({type: 'text', 'class': 'its-nc-rename-input', 'aria-label': label('rename')})
            .val(original);

        $li.addClass('its-nc-renaming').empty().append($input);

        function chiudi(nome) {
            if (chiuso) {
                return;
            }

            chiuso = true;

            var pulito = $.trim(nome);

            if (pulito && pulito !== att.name) {
                state.names[att.part] = pulito;
            } else {
                // Tornare al nome originale non è una scelta da ricordare: si
                // dimentica, e il server riusa il nome dell'allegato.
                delete state.names[att.part];
            }

            // Si rinomina il file, non si cambia idea su cosa salvare: se la
            // riga era spuntata resta spuntata, e rinominarla la spunta —
            // nessuno riscrive il nome di un file che non vuole salvare.
            state.parts[att.part] = true;

            renderAttachments();
        }

        $input
            .on('keydown', function (e) {
                if (e.which === 13) {
                    e.preventDefault();
                    chiudi($input.val());
                } else if (e.which === 27) {
                    e.preventDefault();
                    annullato = true;
                    chiuso    = true;
                    renderAttachments();
                }
            })
            .on('blur', function () {
                if (!annullato) {
                    chiudi($input.val());
                }
            })
            .trigger('focus');

        selectStem($input.get(0));
    }

    /**
     * Seleziona il nome SENZA l'estensione.
     *
     * Chi rinomina riscrive "offerta", non ".pdf": selezionando tutto, la prima
     * lettera digitata cancellerebbe anche l'estensione. Il server la
     * rimetterebbe, ma vedersela sparire mentre si scrive è sconcertante.
     */
    function selectStem(input) {
        if (!input || typeof input.setSelectionRange !== 'function') {
            return;
        }

        var value = input.value || '';
        var dot = value.lastIndexOf('.');

        try {
            input.setSelectionRange(0, dot > 0 ? dot : value.length);
        } catch (e) {
            // Alcuni browser rifiutano setSelectionRange su campi non ancora
            // visibili: la selezione è una comodità, non una funzione.
        }
    }

    function setAllParts(on) {
        state.parts = {};

        if (on) {
            $.each(state.attachments, function (i, att) {
                state.parts[att.part] = true;
            });
        }

        renderAttachments();
    }

    // -------------------------------------------------------------------------
    // Nuova cartella
    // -------------------------------------------------------------------------

    /** Chiede il nome e crea la cartella dentro quella corrente. */
    plugin.askNewFolder = function () {
        if (!state) {
            return;
        }

        // Se si è appena ripiegati sulla radice perché la destinazione non
        // esisteva, il nome proposto è quello: è quasi sempre ciò che si vuole
        // creare.
        var proposed = state.dir === '' && state.missingDir
            ? state.missingDir.split('/').pop()
            : '';

        var $input = $('<input>').attr({type: 'text', 'class': 'its-nc-folder-name'}).val(proposed);
        var $form = $('<div>').addClass('its-nc-mkdir')
            .append($('<label>').text(label('new_folder_prompt')))
            .append($input);

        var dialog = null;

        // Stessa regola del dialogo di conflitto: prima si manda la richiesta,
        // poi si chiude. E la chiusura passa dal riferimento restituito
        // all'apertura, non dal contesto del clic.
        function crea() {
            var name = $.trim($input.val());

            if (!name) {
                return;
            }

            rcmail.http_post('plugin.its_nextcloud_files.mkdir', {
                _dir: state ? state.dir : '',
                _name: name
            }, rcmail.set_busy(true, 'loading'));

            if (dialog && dialog.dialog) {
                dialog.dialog('close');
            }
        }

        dialog = rcmail.show_popup_dialog($form, label('new_folder'), [
            {
                text: label('new_folder'),
                'class': 'mainaction',
                click: crea
            },
            {
                text: label('cancel'),
                click: function () {
                    if (dialog && dialog.dialog) {
                        dialog.dialog('close');
                    }
                }
            }
        ], {width: 400, closeOnEscape: true});

        // Il campo è l'unica cosa da fare in questo dialogo: il fuoco ci va
        // subito, così si digita senza passare dal mouse, e Invio conferma.
        $input.trigger('focus').on('keydown', function (e) {
            if (e.which === 13) {
                e.preventDefault();
                crea();
            }
        });
    };

    // -------------------------------------------------------------------------
    // Ricerca
    // -------------------------------------------------------------------------

    /** Millisecondi di quiete prima di interrogare il server. */
    var SEARCH_DELAY = 350;

    /** Caratteri minimi: stesso valore del controllo lato server. */
    var SEARCH_MIN_CHARS = 2;

    /**
     * Barra di ricerca del selettore.
     *
     * L'ambito predefinito è l'intera home, che è ciò che ci si aspetta
     * scrivendo in un campo di ricerca; la casella accanto lo restringe alla
     * cartella in cui si sta navigando, per chi sa già dove guardare.
     */
    function buildSearchBar() {
        var timer = null;

        var $input = $('<input>').attr({
            type: 'search',
            'class': 'its-nc-search-input',
            placeholder: label('search_placeholder'),
            'aria-label': label('search_placeholder')
        });

        var $scope = $('<input>').attr({type: 'checkbox', 'class': 'its-nc-search-scope'});

        var run = function () {
            if (!state) {
                return;
            }

            var term = $.trim($input.val());

            // Campo svuotato: si torna a sfogliare la cartella di prima, senza
            // far perdere all'utente la posizione in cui si trovava.
            if (term === '') {
                if (state.search) {
                    plugin.load(state.dir);
                }

                return;
            }

            if (term.length < SEARCH_MIN_CHARS) {
                return;
            }

            plugin.search(term, $scope.prop('checked') ? 'dir' : 'home');
        };

        $input.on('input', function () {
            // Attesa fra un tasto e l'altro: senza, ogni lettera digitata
            // diventa una ricerca sull'intera home.
            clearTimeout(timer);
            timer = setTimeout(run, SEARCH_DELAY);
        }).on('keydown', function (e) {
            if (e.which === 13) {
                e.preventDefault();
                clearTimeout(timer);
                run();
            } else if (e.which === 27 && $.trim($input.val()) !== '') {
                // Escape svuota la ricerca invece di chiudere il dialogo:
                // chiuderlo farebbe perdere anche la selezione fatta finora.
                e.preventDefault();
                e.stopPropagation();
                $input.val('');
                clearTimeout(timer);
                run();
            }
        });

        $scope.on('change', function () {
            clearTimeout(timer);
            run();
        });

        return $('<div>').addClass('its-nc-searchbar')
            .append($input)
            .append($('<label>').addClass('its-nc-search-scope-label')
                .append($scope)
                .append($('<span>').text(label('search_scope_current'))));
    }

    /** Chiede al backend i file che corrispondono al termine cercato. */
    plugin.search = function (term, scope) {
        if (!state) {
            return;
        }

        state.search = {term: term, scope: scope};
        ui('.its-nc-list').empty().text(label('searching'));

        rcmail.http_post('plugin.its_nextcloud_files.search', {
            _term: term,
            _dir: state.dir,
            _mode: state.mode,
            _scope: scope
        }, rcmail.set_busy(true, 'loading'));
    };

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    function renderBreadcrumbs(crumbs) {
        var $bar = ui('.its-nc-breadcrumbs').empty();

        $.each(crumbs, function (i, crumb) {
            if (i > 0) {
                $bar.append($('<span>').addClass('sep').text('/'));
            }

            // L'ultimo elemento è la posizione corrente: non è un link.
            if (i === crumbs.length - 1) {
                $bar.append($('<span>').addClass('current').text(crumb.name));
                return;
            }

            $bar.append($('<a>').attr('href', '#').text(crumb.name).on('click', function (e) {
                e.preventDefault();
                plugin.load(crumb.path);
            }));
        });
    }

    /**
     * Intestazione dei risultati, al posto delle briciole di pane.
     *
     * Dice cosa si sta guardando e dove, perché i risultati arrivano da cartelle
     * diverse e senza questa riga l'elenco sembrerebbe il contenuto della
     * cartella corrente.
     */
    function renderSearchHeader(data) {
        var $bar = ui('.its-nc-breadcrumbs').empty().addClass('its-nc-searching');

        $bar.append($('<span>').addClass('its-nc-search-title').text(
            data.scope === 'dir'
                ? label('search_results_in').replace('$dir', lastCrumb(data.breadcrumbs))
                : label('search_results_home')
        ));

        $bar.append($('<a>').attr('href', '#').addClass('its-nc-search-exit')
            .text(label('search_exit'))
            .on('click', function (e) {
                e.preventDefault();
                plugin.load(data.dir);
            }));
    }

    /** Nome della cartella in cui si sta navigando. */
    function lastCrumb(crumbs) {
        return crumbs && crumbs.length ? crumbs[crumbs.length - 1].name : '';
    }

    // -------------------------------------------------------------------------
    // Selezione visibile
    // -------------------------------------------------------------------------

    /** Barra con il numero degli elementi selezionati, l'elenco e «Svuota». */
    function buildSelectionBar() {
        var $bar = $('<div>').addClass('its-nc-selection').hide();

        var $toggle = $('<a>').attr('href', '#').addClass('its-nc-selection-toggle')
            .on('click', function (e) {
                e.preventDefault();

                if (state) {
                    state.selectionOpen = !state.selectionOpen;
                    renderSelection();
                }
            });

        var $clear = $('<a>').attr('href', '#').addClass('its-nc-selection-clear')
            .text(label('selection_clear'))
            .on('click', function (e) {
                e.preventDefault();
                selectionClear();
            });

        return $bar
            .append($('<span>').addClass('its-nc-selection-count'))
            .append($toggle)
            .append($clear)
            .append($('<ul>').addClass('its-nc-selection-list'));
    }

    /** Allinea la barra a `state.selected`: conteggio, elenco, pulsanti. */
    function renderSelection() {
        if (!state) {
            return;
        }

        var $bar = ui('.its-nc-selection');

        if (!$bar.length) {
            return;
        }

        var paths = Object.keys(state.selected);

        if (!paths.length) {
            $bar.hide();
            return;
        }

        $bar.show();

        $bar.find('.its-nc-selection-count').text(
            paths.length === 1
                ? label('selection_count_one')
                : label('selection_count').replace('$n', paths.length)
        );

        var $list = $bar.find('.its-nc-selection-list').empty();

        $.each(paths, function (i, path) {
            var parts = path.split('/');
            var name  = parts.pop();

            $list.append(
                $('<li>')
                    .append($('<span>').addClass('its-nc-selection-name').text(name).attr('title', path))
                    .append($('<span>').addClass('its-nc-selection-where').text(parts.join('/')))
                    .append($('<a>').attr({href: '#', title: label('selection_remove')})
                        .addClass('its-nc-selection-remove')
                        .text('×')
                        .on('click', function (e) {
                            e.preventDefault();
                            delete state.selected[path];
                            syncChecks();
                            renderSelection();
                        }))
            );
        });

        $list.toggle(!!state.selectionOpen);
        $bar.find('.its-nc-selection-toggle').text(label(state.selectionOpen ? 'selection_hide' : 'selection_show'));
    }

    /** Riallinea le spunte della cartella mostrata a `state.selected`. */
    function syncChecks() {
        ui('.its-nc-entries input[type=checkbox]').each(function () {
            this.checked = !!state.selected[$(this).attr('data-path')];
        });
    }

    function selectionClear() {
        if (!state) {
            return;
        }

        state.selected = {};
        syncChecks();
        renderSelection();
    }

    function renderList(entries) {
        var $list = ui('.its-nc-list').empty();

        if (!entries.length) {
            $list.append($('<p>').addClass('its-nc-empty')
                .text(label(state.search ? 'search_no_results' : 'empty_folder')));
            return;
        }

        var $table = $('<table>').addClass('its-nc-entries').attr('role', 'listbox');

        $.each(entries, function (i, entry) {
            var $row = $('<tr>').addClass(entry.css_class).attr('role', 'option');

            if (entry.too_large) {
                $row.addClass('its-nc-disabled').attr('title', label('too_large'));
            } else if (!entry.selectable && !entry.is_dir) {
                $row.addClass('its-nc-disabled');
            } else if (state.mode === 'attach' && entry.is_dir) {
                // Spuntabile per la condivisione, non per l'allegato: il titolo
                // lo dice, così la spunta non promette un allegato.
                $row.addClass('its-nc-share-only').attr('title', label('folders_share_only'));
            } else if (state.mode === 'save' && entry.is_dir && !entry.writable) {
                $row.addClass('its-nc-readonly').attr('title', label('not_writable'));
            }

            // Colonna di selezione: solo in modalità allega, e solo sui file.
            var $check = $('<td>').addClass('its-nc-check');

            if (state.mode === 'attach' && entry.selectable) {
                $check.append(
                    $('<input>').attr({type: 'checkbox', 'aria-label': entry.name, 'data-path': entry.path})
                        .prop('checked', !!state.selected[entry.path])
                        .on('change', function () {
                            if (this.checked) {
                                // Si memorizza il TIPO, non solo la spunta:
                                // "Allega" deve poter escludere le cartelle
                                // senza rileggere l'elenco, che nel frattempo
                                // può essere cambiato navigando.
                                state.selected[entry.path] = {is_dir: !!entry.is_dir};
                            } else {
                                delete state.selected[entry.path];
                            }

                            renderSelection();
                        })
                );
            }

            var $name = $('<td>').addClass('its-nc-name').append(
                $('<span>').addClass('its-nc-icon')
            );

            if (entry.is_dir) {
                $name.append($('<a>').attr('href', '#').text(entry.name).on('click', function (e) {
                    e.preventDefault();
                    plugin.load(entry.path);
                }));
            } else {
                $name.append($('<span>').text(entry.name));
            }

            // Fra i risultati la posizione è l'unica cosa che distingue due file
            // con lo stesso nome; sfogliando è sempre la cartella corrente e
            // mostrarla sarebbe rumore.
            if (state.search) {
                $name.append($('<span>').addClass('its-nc-location')
                    .attr('title', entry.location_text)
                    .text(entry.location_text));
            }

            $row.append($check)
                .append($name)
                .append($('<td>').addClass('its-nc-size').text(entry.size_text))
                .append($('<td>').addClass('its-nc-date').text(entry.date_text));

            // Click sulla riga = spunta, comodo su schermi piccoli. Sulle
            // cartelle naviga, che è l'azione attesa.
            if (state.mode === 'attach' && entry.selectable) {
                $row.on('click', function (e) {
                    if (e.target.tagName === 'INPUT' || e.target.tagName === 'A') {
                        return;
                    }

                    $row.find('input[type=checkbox]').prop('checked', function (i, v) {
                        return !v;
                    }).trigger('change');
                });
            }

            $table.append($row);
        });

        $list.append($table);
    }

    // -------------------------------------------------------------------------
    // Conferma
    // -------------------------------------------------------------------------

    plugin.confirm = function () {
        if (!state) {
            return;
        }

        if (state.mode === 'attach') {
            var paths = Object.keys(state.selected);

            if (!paths.length) {
                rcmail.display_message(label('no_selection'), 'warning');
                return;
            }

            // Le cartelle sono spuntabili perché si possono CONDIVIDERE, ma non
            // si allegano a un messaggio. Vanno separate qui: mandarle al server
            // produrrebbe un errore per oggetto, senza spiegare all'utente che
            // esiste invece la via del link.
            var files = paths.filter(function (p) {
                return !state.selected[p].is_dir;
            });

            var dirs = paths.length - files.length;

            if (!files.length) {
                rcmail.display_message(label('folders_share_only'), 'warning');
                return;
            }

            if (dirs > 0) {
                rcmail.display_message(label('folders_not_attached').replace('$n', dirs), 'warning');
            }

            rcmail.http_post('plugin.its_nextcloud_files.attach', {
                _id: rcmail.env.compose_id,
                _paths: files
            }, rcmail.set_busy(true, 'its_nextcloud_files.attaching'));

            plugin.close();
            return;
        }

        // Modalità salva: la destinazione è la cartella in cui si è navigati,
        // e si salvano tutti gli allegati spuntati.
        var parts = Object.keys(state.parts);

        if (!parts.length) {
            rcmail.display_message(label('save_none_selected'), 'warning');
            return;
        }

        rcmail.http_post('plugin.its_nextcloud_files.save', {
            _uid: state.context.uid,
            _mbox: state.context.mbox,
            _parts: parts,
            _names: state.names,
            _dir: state.dir,
            _conflict: 'fail'
        }, rcmail.set_busy(true, 'its_nextcloud_files.saving'));

        plugin.close();
    };

    // -------------------------------------------------------------------------
    // Condivisione
    // -------------------------------------------------------------------------

    /**
     * Form delle opzioni del link, costruito sulle policy dell'istanza.
     *
     * I campi non sono liberi: se Nextcloud impone la password il campo è
     * obbligatorio, se impone una scadenza massima il selettore non la supera.
     * Meglio impedire una scelta invalida che mostrare un rifiuto dopo.
     */
    plugin.openShareOptions = function () {
        if (!state) {
            return;
        }

        var paths = Object.keys(state.selected);

        if (!paths.length) {
            rcmail.display_message(label('no_selection'), 'warning');
            return;
        }

        if (state.policy && state.policy.links_enabled === false) {
            rcmail.display_message(label('policy_links_disabled'), 'error');
            return;
        }

        // Prima si chiedono i link già attivi: l'utente deve poter vedere che
        // esiste già una condivisione — e con quali parametri — prima di
        // decidere. La risposta porta anche la policy aggiornata.
        state.sharePaths = paths;

        rcmail.http_post('plugin.its_nextcloud_files.shares', {
            _paths: paths
        }, rcmail.set_busy(true, 'its_nextcloud_files.loading'));
    };

    /**
     * Conteggio dei file selezionati, al singolare quando è uno.
     *
     * "1 file selezionati" si legge nel caso più frequente, quindi non è un
     * dettaglio trascurabile.
     */
    function filesCount(n) {
        return n === 1
            ? label('share_files_count_one')
            : label('share_files_count').replace('$n', n);
    }

    /**
     * Testo di aiuto del campo scadenza.
     *
     * @param current scadenza del link esistente, o null se se ne crea uno nuovo
     */
    function expHintFor(policy, current) {
        if (policy.expire_enforced && policy.expire_max_date) {
            return label('expire_enforced_date_hint').replace('$d', policy.expire_max_date);
        }

        if (current) {
            return label('expire_current_hint');
        }

        return policy.expire_suggested_date
            ? label('expire_suggested_hint')
            : label('expire_optional_date_hint');
    }

    /** Radio con etichetta, per le scelte del form di condivisione. */
    function radio(name, value, text, checked) {
        var id = name + '-' + value;

        var $input = $('<input>').attr({type: 'radio', name: name, id: id, value: value});

        if (checked) {
            $input.prop('checked', true);
        }

        return $('<div>').addClass('its-nc-radio')
            .append($input)
            .append($('<label>').attr('for', id).text(text));
    }

    /**
     * Descrizione leggibile di un link esistente: usata sia per la riga
     * nell'elenco sia per l'etichetta del radio quando c'è da scegliere quale
     * riusare — stesso testo, un solo punto in cui costruirlo.
     *
     * Ogni attributo va dichiarato in ENTRAMBI i casi. Elencando solo quelli
     * positivi, "senza password" era indistinguibile da "non rilevato", e chi
     * guardava non poteva sapere se il link fosse protetto o se
     * l'informazione mancasse.
     */
    function shareDetails(share) {
        var details = [
            // Un link protetto si può riusare, ma la password verrà cambiata:
            // quella attuale non è leggibile, quindi se ne imposta una nuova. Lo si
            // dice accanto al link, prima che l'utente lo scelga.
            share.protected
                ? label('share_has_password') + ' (' + label('share_password_will_change') + ')'
                : label('share_no_password'),

            share.expires_label
                ? label('share_expires_on').replace('$d', share.expires_label)
                : label('share_no_expiry'),

            share.editable
                ? label('share_allows_edit')
                : label('share_read_only')
        ];

        if (share.is_dir) {
            details.unshift(label('share_is_folder'));
        }

        return details;
    }

    /**
     * Costruisce e apre il form, con i link esistenti in evidenza.
     *
     * @param shares elenco dei link già attivi per la selezione
     */
    function buildShareDialog(paths, policy, shares) {
        var $form = $('<div>').addClass('its-nc-share-form propform');

        // --- link già attivi, con la scelta su cosa farne ---
        var hasExisting = !!(shares && shares.length);
        var singlePath  = paths.length === 1;

        // Condivisioni del file selezionato, quando la selezione è un solo
        // file: è l'unico caso in cui "riusa QUESTO link" ha un destinatario
        // univoco — con più file insieme non c'è un controllo per-file, e
        // "riusa" resta un'operazione sull'intera selezione.
        var samePath = singlePath
            ? shares.filter(function (share) { return share.path === paths[0]; })
            : [];

        // Con più file selezionati, un percorso con più di un link attivo
        // rende "riusa" ambiguo lo stesso, ma qui non c'è un controllo per
        // scegliere quale: il form può solo dire di non poter riusare.
        var countByPath = {};
        (shares || []).forEach(function (share) {
            countByPath[share.path] = (countByPath[share.path] || 0) + 1;
        });
        var ambiguousAcrossPaths = !singlePath && Object.keys(countByPath).some(function (path) {
            return countByPath[path] > 1;
        });

        if (hasExisting) {
            var $list = $('<ul>').addClass('its-nc-share-existing-list');

            shares.forEach(function (share) {
                $list.append(
                    $('<li>')
                        .append($('<span>').addClass('its-nc-share-existing-name').text(share.name))
                        .append($('<span>').addClass('its-nc-share-existing-meta')
                            .text(' — ' + shareDetails(share).join(', ')))
                );
            });

            var $existing = $('<div>').addClass('its-nc-share-existing')
                .append($('<div>').addClass('its-nc-share-existing-title')
                    .text(label('share_existing_title')))
                .append($list);

            // Regola del riuso, detta una volta sola sopra la scelta: i link senza
            // password si riusano così come sono; quelli protetti si possono
            // riusare ma la loro password verrà cambiata.
            if (shares.some(function (share) { return !!share.protected; })) {
                $existing.append($('<div>').addClass('its-nc-help').text(label('share_protected_reuse_help')));
            }

            if (singlePath && samePath.length > 1) {
                // Più link sullo stesso, unico file selezionato: si sceglie
                // QUALE riusare — un radio per link, con l'id come valore —
                // invece del riuso generico che non saprebbe a quale dei tanti
                // riferirsi.
                var $choice = $('<div>').addClass('its-nc-share-choice');

                samePath.forEach(function (share, i) {
                    $choice.append(radio(
                        'its-nc-share-mode',
                        share.id,
                        shareDetails(share).join(', '),
                        i === 0
                    ));
                });

                // "Nessuno di questi, creane un altro" resta un'opzione, ma
                // solo se il server la accetterebbe.
                if (policy.multiple_links) {
                    $choice.append(radio('its-nc-share-mode', 'new', label('share_mode_new'), false));
                }

                $existing.append($choice);
            } else if (policy.multiple_links && !ambiguousAcrossPaths) {
                // Al più un link esistente per percorso: la scelta binaria di
                // sempre.
                $existing.append(
                    $('<div>').addClass('its-nc-share-choice')
                        // Con più file la scelta vale per tutti, e l'etichetta lo
                        // dice: «il link esistente» al singolare lasciava
                        // credere che riguardasse un file solo.
                        .append(radio('its-nc-share-mode', 'reuse',
                            label(singlePath ? 'share_mode_reuse' : 'share_mode_reuse_multi'), true))
                        .append(radio('its-nc-share-mode', 'new',
                            label(singlePath ? 'share_mode_new' : 'share_mode_new_multi'), false))
                );
            } else if (ambiguousAcrossPaths) {
                $existing.append($('<div>').addClass('its-nc-help')
                    .text(label('share_multiple_existing_hint')));
                // Nessun radio in questo ramo: il click del pulsante deve
                // comunque sapere di forzare un link nuovo, non l'assenza di
                // scelta letta come "riusa" per default.
                $existing.attr('data-force-new', '1');
            } else {
                $existing.append($('<div>').addClass('its-nc-help')
                    .text(label('share_single_link_only')));
            }

            $form.append($existing);
        }

        // --- password ---
        var required = !!policy.password_enforced;

        // Nessun placeholder: ripeterebbe parola per parola il testo di aiuto
        // sotto il campo, come si vedeva nella prima versione del form.
        var $pw = $('<input>').attr({
            type: 'password',
            id: 'its-nc-share-pw',
            autocomplete: 'new-password'
        });

        var pwHint = required ? label('password_required_hint') : label('password_optional_hint');

        if (policy.password_min > 0) {
            pwHint += ' ' + label('password_min_hint').replace('$n', policy.password_min);
        }

        // Le regole attive dell'istanza, non solo la lunghezza: finché si
        // mostrava il solo minimo, una password lunga a sufficienza ma senza
        // cifra passava il controllo locale e tornava rifiutata dal server, a
        // messaggio già composto.
        var rules = policy.password_rules || [];

        if (rules.length) {
            pwHint += ' ' + label('password_rules_hint').replace('$rules', $.map(rules, function (code) {
                return label('password_rule_' + code);
            }).join(', '));
        }

        var $pwGroup = $('<div>').addClass('form-group')
            .append($('<label>').attr('for', 'its-nc-share-pw').text(label('share_password')));

        // Il bottone compare solo se l'istanza espone gli endpoint dell'app
        // password_policy: altrimenti prometterebbe una cosa che il server non
        // sa fare. La password la genera LUI, perché due delle sue regole
        // (password comuni, password violate) si verificano contro elenchi che
        // stanno dietro l'istanza.
        if (policy.password_generate) {
            $pwGroup.append(
                $('<div>').addClass('its-nc-share-pw-row')
                    .append($pw)
                    .append($('<a>').addClass('button').attr('href', '#')
                        .text(label('password_generate'))
                        .on('click', function (e) {
                            e.preventDefault();
                            rcmail.http_post('plugin.its_nextcloud_files.password', {_op: 'generate'},
                                rcmail.set_busy(true, 'its_nextcloud_files.password_generating'));
                        }))
            );
        } else {
            $pwGroup.append($pw);
        }

        $form.append($pwGroup.append($('<div>').addClass('its-nc-help').text(pwHint)));

        // --- scadenza, come DATA (coerente con la UI di Nextcloud) ---
        // Le date sono calcolate dal server in UTC: farlo qui le sfaserebbe di un
        // giorno a seconda del fuso del browser.
        var $exp = $('<input>').attr({
            type: 'date',
            id: 'its-nc-share-exp'
        });

        if (policy.expire_min_date) {
            $exp.attr('min', policy.expire_min_date);
        }

        if (policy.expire_max_date) {
            $exp.attr('max', policy.expire_max_date);
        }

        // Scadenza del link a cui corrisponde una scelta del radio "modalità":
        // un id di share (il caso nuovo, più link sullo stesso file), il
        // "reuse" generico di sempre (al più un link in gioco), o "new"
        // (nessuna scadenza da mostrare, se ne crea uno senza precedenti).
        function expiryForSelection(value) {
            if (!value || value === 'new') {
                return null;
            }

            if (value === 'reuse') {
                // La scadenza di UN link si mostra solo se la selezione è UN
                // file: con più file lo stesso valore verrebbe inviato per
                // tutti, e un file senza link nascerebbe con la scadenza di un
                // altro.
                return (singlePath && shares && shares.length === 1 && shares[0].expires) ? shares[0].expires : null;
            }

            var match = samePath.filter(function (share) { return share.id === value; })[0];

            return match ? match.expires : null;
        }

        // Preselezione: la scadenza predefinita dell'istanza se c'è, altrimenti
        // quella di configurazione. Se una condivisione esiste già, vince la sua
        // scadenza attuale: il form deve mostrare lo stato reale del link, non
        // proporne silenziosamente un altro. Con più link sullo stesso file, è
        // quella del primo — lo stesso che il radio ha preselezionato.
        var initialMode = singlePath && samePath.length > 1
            ? samePath[0].id
            : (hasExisting ? 'reuse' : 'new');

        var current = expiryForSelection(initialMode);

        $exp.val(current || policy.expire_suggested_date || '');

        var expHint = expHintFor(policy, current);

        // Scadenza imposta dall'istanza: il campo è obbligatorio anche qui, e va
        // detto prima, non con un errore dopo il clic.
        var expireLabel = label('share_expire_date');

        if (policy.expire_enforced) {
            $exp.attr('required', 'required');
            expireLabel += ' *';

            // Senza un valore l'utente non potrebbe procedere: si parte dal
            // massimo consentito, che è la scelta meno restrittiva possibile.
            if (!$exp.val()) {
                $exp.val(policy.expire_max_date || policy.expire_suggested_date || '');
            }
        }

        $form.append(
            $('<div>').addClass('form-group')
                .append($('<label>').attr('for', 'its-nc-share-exp').text(expireLabel))
                .append($exp)
                .append($('<div>').addClass('its-nc-help').text(expHint))
        );

        // Cambiando la scelta — nuovo link, o un altro fra quelli esistenti —
        // la scadenza precompilata deve seguire: quella mostrata prima
        // descriveva un link diverso da quello ora selezionato.
        $form.on('change', 'input[name="its-nc-share-mode"]', function () {
            var selected = $(this).val();

            current = expiryForSelection(selected);

            var $field = $('#its-nc-share-exp');
            var fallback = policy.expire_suggested_date || '';

            $field.val(current || fallback);

            $field.closest('.form-group').find('.its-nc-help').text(expHintFor(policy, current));
        });

        // --- permessi del link ---
        // Tre livelli, e si offre solo quello che l'istanza consente: la
        // lettura sempre, la modifica con `upload_allowed`, il solo caricamento
        // con `file_drop_allowed` — che è una capability diversa — e soltanto
        // su cartelle, perché su un file Nextcloud rifiuta la richiesta con un
        // messaggio che parla di permessi mancanti.
        var allFolders = paths.length > 0 && paths.every(function (p) {
            return !!(state && state.selected && state.selected[p] && state.selected[p].is_dir);
        });

        var perms = [{value: 'read', text: label('share_perm_read')}];

        if (policy.upload_allowed) {
            perms.push({value: 'edit', text: label('share_perm_edit')});
        }

        if (policy.file_drop_allowed && allFolders) {
            perms.push({
                value: 'drop',
                text: label('share_perm_drop'),
                hint: label('share_perm_drop_hint')
            });
        }

        // Con un solo livello disponibile non c'è niente da scegliere: il
        // gruppo non compare e il link resta in sola lettura.
        if (perms.length > 1) {
            var $perms = $('<div>').addClass('form-group its-nc-share-perms');

            perms.forEach(function (perm, i) {
                var id = 'its-nc-share-perm-' + perm.value;
                var $radio = $('<input>').attr({
                    type: 'radio',
                    name: 'its-nc-share-perm',
                    id: id,
                    value: perm.value
                });

                if (i === 0) {
                    $radio.prop('checked', true);
                }

                $perms.append($('<div>').addClass('its-nc-radio')
                    .append($radio)
                    .append($('<label>').attr('for', id).text(perm.text)));

                if (perm.hint) {
                    $perms.append($('<div>').addClass('its-nc-help').text(perm.hint));
                }
            });

            $form.append($perms);
        }

        // --- riepilogo dei file ---
        // Ogni elemento per nome, con il percorso: il solo conteggio non basta a
        // riconoscere un file spuntato in un'altra cartella.
        var $names = $('<ul>').addClass('its-nc-share-filelist');

        $.each(paths, function (i, path) {
            var isDir = !!(state && state.selected && state.selected[path] && state.selected[path].is_dir);

            $names.append($('<li>').text((isDir ? label('share_is_folder') + ': ' : '') + path));
        });

        $form.append(
            $('<div>').addClass('its-nc-share-files')
                .append($('<div>').addClass('its-nc-help').text(filesCount(paths.length)))
                .append($names)
        );

        var buttons = [
            {
                text: label('insert_link'),
                'class': 'mainaction',
                click: function () {
                    var pw = $('#its-nc-share-pw').val() || '';
                    var date = $('#its-nc-share-exp').val() || '';
                    var selectedMode = $('input[name="its-nc-share-mode"]:checked').val();
                    var forceNew = $form.find('.its-nc-share-existing').attr('data-force-new') === '1'
                        || selectedMode === 'new';

                    // Un id di link (non 'reuse'/'new', i due valori generici):
                    // è la scelta fatta fra più condivisioni dello stesso file.
                    var reuseId = (selectedMode && selectedMode !== 'new' && selectedMode !== 'reuse')
                        ? selectedMode
                        : '';

                    var permission = $('input[name="its-nc-share-perm"]:checked').val() || 'read';

                    // Un link protetto da password non si riusa senza impostarne una
                    // nuova: Nextcloud non fa leggere quella esistente, quindi chi
                    // scrive non potrebbe darla al destinatario, che riceverebbe un
                    // URL che non può aprire. Va detto qui, prima di partire; il
                    // server applica comunque la stessa regola.
                    function reusedLinkIsProtected() {
                        if (forceNew || !shares || !shares.length) {
                            return false;
                        }

                        if (selectedMode === 'reuse') {
                            return shares.some(function (share) { return !!share.protected; });
                        }

                        var chosen = samePath.filter(function (share) { return share.id === selectedMode; })[0];

                        return !!(chosen && chosen.protected);
                    }

                    if (!pw && reusedLinkIsProtected()) {
                        rcmail.display_message(
                            label(policy.multiple_links ? 'share_reuse_needs_password' : 'share_reuse_needs_password_no_new'),
                            'warning'
                        );
                        return;
                    }

                    if (required && !pw) {
                        rcmail.display_message(label('policy_password_required'), 'warning');
                        return;
                    }

                    // Convalida lato server prima di creare il link: il motivo
                    // di un rifiuto lo conosce solo l'istanza — "fra il milione
                    // più comuni", "presente in elenchi di violazioni" — e
                    // arriva già scritto nella lingua dell'utente. Senza questo
                    // passaggio l'errore si scopre dopo, a link non creato e
                    // form chiuso.
                    if (pw && policy.password_generate) {
                        pendingShare = {
                            dialog: this,
                            args: [paths, pw, date, forceNew, permission, reuseId]
                        };

                        rcmail.http_post('plugin.its_nextcloud_files.password',
                            {_op: 'validate', _password: pw},
                            rcmail.set_busy(true, 'its_nextcloud_files.password_checking'));

                        return;
                    }

                    if (policy.expire_enforced && !date) {
                        rcmail.display_message(label('policy_expire_required'), 'warning');
                        return;
                    }

                    // Oltre il massimo imposto: il server rifiuterebbe, ma il
                    // messaggio arriverebbe dopo aver chiuso il form.
                    if (policy.expire_max_date && date && date > policy.expire_max_date) {
                        rcmail.display_message(label('policy_expire_too_far'), 'warning');
                        return;
                    }

                    $(this).dialog('close');
                    plugin.share(paths, pw, date, forceNew, permission, reuseId);
                }
            },
            {
                text: label('cancel'),
                click: function () {
                    $(this).dialog('close');
                }
            }
        ];

        rcmail.show_popup_dialog($form, label('share_title'), buttons, {width: 460});
    }

    /**
     * Chiede al backend di generare i link e chiude il selettore.
     *
     * `_expire_date` viene inviato SEMPRE, anche vuoto: il server distingue
     * "chiave assente" (usa il suggerimento) da "valore vuoto" (nessuna
     * scadenza), ed è così che svuotare il campo produce davvero un link senza
     * scadenza.
     */
    plugin.share = function (paths, password, expireDate, forceNew, permission, reuseId) {
        rcmail.http_post('plugin.its_nextcloud_files.share', {
            _paths: paths,
            _password: password,
            _expire_date: expireDate || '',
            _force_new: forceNew ? 1 : 0,
            _permission: permission || 'read',
            _reuse_id: reuseId || ''
        }, rcmail.set_busy(true, 'its_nextcloud_files.sharing'));

        plugin.close();
    };

    /**
     * Inserisce i link nel corpo del messaggio.
     *
     * Passa dall'editor di Roundcube, non frugando nel DOM del documento
     * padre: frugando nel DOM, in composer HTML i link andrebbero persi senza
     * nessun errore.
     *
     * `rcmail.editor.replace()` è il solo metodo che `rcube_text_editor` offre
     * per inserire nel punto del cursore (lo usa anche per le risposte salvate)
     * e accetta `{html, text}`: con l'editor HTML (TinyMCE) inserisce il codice
     * HTML, con quello di testo il testo semplice. Un `insert_html()` NON esiste
     * né in Roundcube 1.6 né in 1.7: chiamarlo faceva fallire l'inserimento nelle
     * mail HTML, con il messaggio di conferma già comparso.
     */
    function insertLinks(data) {
        if (rcmail.editor && typeof rcmail.editor.replace === 'function') {
            rcmail.editor.replace({html: data.html + '<br>', text: data.text + '\n'});
            return true;
        }

        // Senza l'editor (non dovrebbe accadere in composizione) si ripiega sul
        // campo di testo, se c'è.
        var $body = $('#composebody');

        if (!$body.length) {
            return false;
        }

        // Inserimento alla posizione del cursore, non in coda: se l'utente ha
        // già scritto una firma, appendere sotto sarebbe sbagliato.
        var el = $body.get(0);
        var text = data.text + '\n';

        if (typeof el.selectionStart === 'number') {
            var at = el.selectionStart;
            el.value = el.value.slice(0, at) + text + el.value.slice(el.selectionEnd);
            el.selectionStart = el.selectionEnd = at + text.length;
        } else {
            el.value += '\n' + text;
        }

        $body.trigger('change');

        return true;
    }

    // -------------------------------------------------------------------------
    // Allegato grande: carica su Nextcloud e condividi
    // -------------------------------------------------------------------------

    /**
     * Intercetta l'allegato oltre soglia e propone la via Nextcloud.
     *
     * Roundcube non emette un evento prima dell'upload: l'unico punto utile è
     * `file_upload()`, che fa già il controllo di dimensione e si limita a
     * mostrare un errore. Lo avvolgiamo per offrire un'alternativa invece di un
     * rifiuto — chiedendo, mai decidendo al posto dell'utente.
     *
     * Il comportamento per i file entro soglia resta identico: si delega
     * all'implementazione originale.
     */
    function installUploadInterceptor() {
        var core = rcmail.file_upload;

        if (typeof core !== 'function') {
            return;
        }

        rcmail.file_upload = function (files, post_args, props) {
            var env = rcmail.env.its_nextcloud_files || {};
            var limit = env.max_attach || 0;

            // Solo in composizione, e solo sugli allegati: `file_upload` serve
            // anche ad altro (import contatti, immagini della skin).
            if (limit > 0 && rcmail.env.action === 'compose' && files && files.length) {
                var total = 0;

                for (var i = 0; i < files.length; i++) {
                    total += files[i].size || 0;
                }

                if (total > limit) {
                    plugin.offerUploadShare(files, total, limit);
                    return false;
                }
            }

            return core.apply(this, arguments);
        };
    }

    /** Chiede se caricare su Nextcloud, con i parametri del link. */
    plugin.offerUploadShare = function (files, total, limit) {
        var env = rcmail.env.its_nextcloud_files || {};
        var policy = state && state.policy ? state.policy : (env.policy || {});
        var names = [];

        for (var i = 0; i < files.length; i++) {
            names.push(files[i].name);
        }

        var $content = $('<div>').addClass('its-nc-share-form propform');

        $content.append($('<p>').text(
            label('too_large_prompt')
                .replace('$size', formatBytes(total))
                .replace('$limit', formatBytes(limit))
                .replace('$dir', env.archive_dir || '')
        ));

        $content.append(
            $('<ul>').addClass('its-nc-filelist').append(
                names.map(function (n) {
                    return $('<li>').text(n);
                })
            )
        );

        var required = !!policy.password_enforced;
        var $pw = $('<input>').attr({
            type: 'password',
            id: 'its-nc-up-pw',
            autocomplete: 'new-password'
        });
        // Scadenza come data, con lo stesso suggerimento del form di
        // condivisione: due form che chiedono la stessa cosa in unità diverse
        // sarebbero una trappola.
        var $exp = $('<input>').attr({type: 'date', id: 'its-nc-up-exp'})
            .val(policy.expire_suggested_date || '');

        if (policy.expire_min_date) {
            $exp.attr('min', policy.expire_min_date);
        }

        if (policy.expire_max_date) {
            $exp.attr('max', policy.expire_max_date);
        }

        $content
            .append($('<div>').addClass('form-group')
                .append($('<label>').attr('for', 'its-nc-up-pw').text(label('share_password')))
                .append($pw)
                .append($('<div>').addClass('its-nc-help')
                    .text(required ? label('password_required_hint') : label('password_optional_hint'))))
            .append($('<div>').addClass('form-group')
                .append($('<label>').attr('for', 'its-nc-up-exp').text(label('share_expire_date')))
                .append($exp));

        var buttons = [
            {
                text: label('upload_and_share'),
                'class': 'mainaction',
                click: function () {
                    var pw = $('#its-nc-up-pw').val() || '';

                    if (required && !pw) {
                        rcmail.display_message(label('policy_password_required'), 'warning');
                        return;
                    }

                    $(this).dialog('close');
                    plugin.uploadAndShare(files, pw, $('#its-nc-up-exp').val());
                }
            },
            {
                text: label('cancel'),
                click: function () {
                    $(this).dialog('close');
                }
            }
        ];

        rcmail.show_popup_dialog($content, label('too_large_title'), buttons, {width: 480});
    };

    /** Carica i file su Nextcloud e inserisce i link. */
    plugin.uploadAndShare = function (files, password, expireDate) {
        var data = new FormData();

        for (var i = 0; i < files.length; i++) {
            data.append('_file[]', files[i]);
        }

        // Token di richiesta: la nostra azione passa da check_request() come
        // tutte le altre.
        data.append('_token', rcmail.env.request_token);
        data.append('_password', password || '');
        data.append('_expire_date', expireDate || '');

        var lock = rcmail.set_busy(true, 'its_nextcloud_files.uploading_to_nextcloud');

        $.ajax({
            type: 'POST',
            url: rcmail.url('plugin.its_nextcloud_files.upload_share'),
            data: data,
            contentType: false,
            processData: false,
            dataType: 'json'
        }).done(function (response) {
            // Si delega a Roundcube l'esecuzione dei comandi della risposta,
            // così messaggi e inserimenti seguono la via normale.
            rcmail.http_response(response);
        }).fail(function (xhr) {
            rcmail.set_busy(false, null, lock);

            // 413 è il rifiuto del web server, non di PHP: il messaggio di PHP
            // non arriverebbe mai.
            rcmail.display_message(
                xhr.status === 413 ? label('upload_rejected_by_server') : label('upload_failed'),
                'error'
            );
        }).always(function () {
            rcmail.set_busy(false, null, lock);
        });
    };

    /** Dimensione leggibile, senza dipendere da helper lato server. */
    function formatBytes(bytes) {
        var units = ['B', 'KB', 'MB', 'GB'];
        var i = 0;

        while (bytes >= 1024 && i < units.length - 1) {
            bytes /= 1024;
            i++;
        }

        return (i === 0 ? bytes : bytes.toFixed(1)) + ' ' + units[i];
    }

    // -------------------------------------------------------------------------
    // Comandi e integrazione
    // -------------------------------------------------------------------------

    /** Allegato attualmente selezionato nel menu allegati. */
    var currentAttachment = null;

    /**
     * Sposta il pulsante accanto a quello nativo "Allega un file".
     *
     * Il pulsante è reso lato server nel container `composeoptions`, che è
     * l'unico punto di estensione del pannello. Il pulsante nativo però è
     * scritto direttamente nel template, dentro `.upload-form`, senza un
     * container adiacente: l'unico modo per affiancarli è spostare il nostro
     * dopo il rendering.
     *
     * Se la struttura della skin è diversa non si sposta nulla: il pulsante
     * resta dov'era, nello stesso pannello. Nessun errore, nessuna funzione
     * persa.
     */
    function placeNextToNativeAttach() {
        var $wrap = $('#its-nc-attach');
        var $uploadForm = $('#compose-attachments .upload-form');

        if (!$wrap.length || !$uploadForm.length) {
            return;
        }

        $uploadForm.append($wrap.children());
        $wrap.remove();
    }

    rcmail.addEventListener('init', function () {
        // Composizione: pulsante nel pannello "Opzioni e allegati".
        rcmail.register_command('plugin.its_nextcloud_files.pick', function () {
            plugin.open('attach', {});
        }, true);

        // Il comando va dichiarato fra i `compose_commands`, altrimenti
        // Roundcube lo tratta come un'uscita dalla composizione: con la bozza
        // modificata (per esempio dopo aver inserito un link) `command()`
        // interpone il "Il messaggio non è stato inviato…" e il selettore non si
        // apre. Vale per qualunque comando usato mentre si compone.
        if (rcmail.env.action === 'compose' && $.isArray(rcmail.env.compose_commands)) {
            rcmail.env.compose_commands.push('plugin.its_nextcloud_files.pick');
        }

        placeNextToNativeAttach();
        installUploadInterceptor();

        // Lettura: tre voci nel menu di un allegato.
        //
        // Le prime due non aprono niente: archiviano dove si archivia di
        // solito, che è il caso normale. La terza apre il selettore, per quando
        // la destinazione è un'altra.
        rcmail.register_command('plugin.its_nextcloud_files.save-attachment', function () {
            if (!currentAttachment) {
                return;
            }

            saveDirect({_part: currentAttachment});
        }, false);

        rcmail.register_command('plugin.its_nextcloud_files.save-all', function () {
            saveDirect({_all: 1});
        }, false);

        rcmail.register_command('plugin.its_nextcloud_files.save-choose', function () {
            plugin.open('save', {
                uid: rcmail.env.uid,
                mbox: rcmail.env.mailbox,
                part: currentAttachment
            });
        }, false);
    });

    /**
     * Salvataggio senza dialogo, nella cartella d'archivio.
     *
     * NON si manda `_dir`: la sua assenza è ciò che dice al server "usa la
     * cartella d'archivio". Mandarla vuota significherebbe invece la radice.
     * La destinazione è sempre quella, anche se l'ultima volta si era scelto
     * altro dal selettore: un'azione che non mostra dove scrive non può
     * scrivere in un posto che cambia.
     */
    function saveDirect(extra) {
        var data = {
            _uid: rcmail.env.uid,
            _mbox: rcmail.env.mailbox,
            _conflict: 'fail'
        };

        $.extend(data, extra);

        rcmail.http_post('plugin.its_nextcloud_files.save', data,
            rcmail.set_busy(true, 'its_nextcloud_files.saving'));
    }

    /**
     * Il menu allegati è condiviso fra lettura e composizione.
     *
     * In composizione gli allegati sono locali e non c'è nulla da salvare su
     * Nextcloud, quindi la voce va nascosta. `p.id` è il mime-id della parte.
     */
    rcmail.addEventListener('beforemenu-open', function (p) {
        if (p.menu !== 'attachmentmenu') {
            return;
        }

        var isCompose = rcmail.env.action === 'compose';
        currentAttachment = isCompose ? null : p.id;

        // In composizione gli allegati sono locali: non c'è niente da salvare
        // su Nextcloud, quindi le tre voci spariscono invece di restare
        // disabilitate senza spiegazione.
        var usable = !isCompose && !!p.id;

        $.each({
            'its-nc-save-attachment': 'save-attachment',
            'its-nc-save-all': 'save-all',
            'its-nc-save-choose': 'save-choose'
        }, function (id, command) {
            $('#' + id).parent().toggle(!isCompose);
            rcmail.enable_command('plugin.its_nextcloud_files.' + command, usable);
        });
    });

    // -------------------------------------------------------------------------
    // Risposte dal backend
    // -------------------------------------------------------------------------

    rcmail.addEventListener('plugin.its_nextcloud_files.shares', function (data) {
        // Il lock di http_post lo rilascia Roundcube gestendo la risposta: farlo
        // qui senza l'id azzererebbe lo stato "occupato" di altre operazioni in
        // corso.
        if (!state || !state.sharePaths) {
            return;
        }

        var policy = (data && data.policy) || state.policy || {};

        state.policy = policy;

        if (policy.links_enabled === false) {
            rcmail.display_message(label('policy_links_disabled'), 'error');
            return;
        }

        buildShareDialog(state.sharePaths, policy, (data && data.shares) || []);
    });

    rcmail.addEventListener('plugin.its_nextcloud_files.password_result', function (data) {
        if (!data) {
            return;
        }

        if (data.op === 'generate') {
            if (data.error) {
                rcmail.display_message(data.error, 'error');
                return;
            }

            // In chiaro: la password va letta e comunicata a chi riceve il
            // link. Nasconderla non protegge nulla e costringerebbe a
            // rigenerarla per leggerla.
            $('#its-nc-share-pw').attr('type', 'text').val(data.password).trigger('focus');
            rcmail.display_message(label('password_generated'), 'confirmation');

            return;
        }

        var pending = pendingShare;

        pendingShare = null;

        if (!pending) {
            return;
        }

        if (data.passed === false) {
            // Il motivo è testo dell'istanza, già tradotto: si mostra com'è.
            rcmail.display_message(
                data.reason
                    ? label('password_rejected').replace('$reason', data.reason)
                    : label('policy_password_required'),
                'warning'
            );

            return;
        }

        // Convalida non riuscita (endpoint assente, rete): si procede. È un
        // controllo di cortesia, l'autorità resta il server quando crea il
        // link, e rifiutare qui una password magari valida sarebbe peggio.
        $(pending.dialog).dialog('close');
        plugin.share.apply(null, pending.args);
    });

    rcmail.addEventListener('plugin.its_nextcloud_files.list_result', function (data) {
        if (!state) {
            return;
        }

        state.dir = data.dir;
        state.entries = data.entries;

        // Cartella di destinazione inesistente: si ricorda il nome per
        // proporlo alla creazione.
        state.missingDir = data.missing_dir || '';

        // La policy arriva con l'elenco: serve al form di condivisione, e così
        // non richiede un round-trip a parte.
        if (data.policy) {
            state.policy = data.policy;

            // Se l'istanza non consente link pubblici, il pulsante sparisce
            // invece di dare errore al click.
            if (data.policy.links_enabled === false) {
                dialogButton('.its-nc-share-btn').hide();
            }
        }

        ui('.its-nc-breadcrumbs').removeClass('its-nc-searching');
        renderBreadcrumbs(data.breadcrumbs);
        renderList(data.entries);
    });

    rcmail.addEventListener('plugin.its_nextcloud_files.search_result', function (data) {
        if (!state) {
            return;
        }

        // La cartella di navigazione NON cambia: chiudendo la ricerca si torna
        // dov'eravamo. Cambia solo cosa è mostrato.
        state.entries = data.entries;
        state.search = {term: data.term, scope: data.scope};

        if (data.policy) {
            state.policy = data.policy;

            if (data.policy.links_enabled === false) {
                dialogButton('.its-nc-share-btn').hide();
            }
        }

        renderSearchHeader(data);
        renderList(data.entries);

        // Risultati tagliati: dirlo evita che l'utente concluda che il file non
        // esiste quando semplicemente non è stato mostrato.
        if (data.truncated) {
            ui('.its-nc-list').prepend(
                $('<p>').addClass('its-nc-truncated').text(label('search_truncated'))
            );
        }
    });

    rcmail.addEventListener('plugin.its_nextcloud_files.insert_links', function (data) {
        if (!insertLinks(data)) {
            // Non si perde il lavoro in silenzio: se l'inserimento non è
            // possibile, i link si mostrano perché l'utente possa copiarli.
            rcmail.show_popup_dialog(
                $('<div>').append($('<p>').text(label('insert_failed')))
                          .append($('<textarea>').addClass('its-nc-fallback').attr('rows', 5).val(data.text)),
                label('share_title'),
                [{text: label('cancel'), click: function () { $(this).dialog('close'); }}],
                {width: 460}
            );
        }
    });

    rcmail.addEventListener('plugin.its_nextcloud_files.failed', function () {
        plugin.close();
    });

    /**
     * Il file esiste già: si chiede all'utente, non si decide per lui.
     *
     * Una sovrascrittura silenziosa distruggerebbe il file di qualcun altro.
     */
    rcmail.addEventListener('plugin.its_nextcloud_files.save_result', function (data) {
        if (!data.conflicts || !data.conflicts.length) {
            return;
        }

        var names = $.map(data.conflicts, function (c) {
            return c.name;
        });

        var dialog = null;

        /**
         * Prima si manda la richiesta, poi si chiude.
         *
         * L'ordine non è estetico: chiudendo per primo, un errore nella
         * chiusura impedirebbe il salvataggio e il dialogo resterebbe lì senza
         * che succeda niente — che è esattamente il difetto trovato in
         * collaudo. La chiusura usa il riferimento restituito all'apertura, non
         * il contesto del clic, perché quel contesto dipende da come il dialogo
         * è stato costruito.
         */
        function decidi(strategy) {
            if (strategy) {
                resave(data, strategy);
            }

            if (dialog && dialog.dialog) {
                dialog.dialog('close');
            }
        }

        // Una domanda sola per tutti i file in conflitto: con cinque allegati,
        // cinque dialoghi uguali in fila sarebbero una trappola per il clic
        // automatico, e basta sbagliarne uno per sovrascrivere.
        var buttons = [
            {
                text: label('conflict_rename'),
                'class': 'mainaction',
                click: function () {
                    decidi('rename');
                }
            },
            {
                text: label('conflict_overwrite'),
                click: function () {
                    decidi('overwrite');
                }
            },
            {
                text: label('conflict_skip'),
                click: function () {
                    decidi(null);
                }
            }
        ];

        dialog = rcmail.show_popup_dialog(
            $('<p>').text(
                label('conflict_prompt')
                    .replace('$dir', data.dir || label('root_label'))
                    .replace('$names', names.join(', '))
            ),
            label('conflict_title'),
            buttons,
            {width: 460}
        );
    });

    rcmail.addEventListener('plugin.its_nextcloud_files.attachments_result', function (data) {
        if (!state) {
            return;
        }

        state.attachments = data.attachments || [];

        // Spuntato di partenza: l'allegato da cui si è aperto il menu. Se non
        // c'è (apertura senza contesto) si parte da tutti, perché "salva gli
        // allegati" senza averne scelto nessuno non vuol dire niente.
        state.parts = {};

        // I nomi si riferiscono a QUESTI allegati: arrivando un elenco nuovo,
        // quelli di prima non vogliono dire più niente.
        state.names = {};

        var wanted = state.context.part;
        var found = false;

        $.each(state.attachments, function (i, att) {
            if (att.part === wanted) {
                state.parts[att.part] = true;
                found = true;
            }
        });

        if (!found) {
            $.each(state.attachments, function (i, att) {
                state.parts[att.part] = true;
            });
        }

        renderAttachments();
    });

    rcmail.addEventListener('plugin.its_nextcloud_files.mkdir_result', function (data) {
        if (!state) {
            return;
        }

        // Si entra subito nella cartella appena creata: è il motivo per cui la
        // si è create.
        plugin.load(data.path);
    });

    function resave(data, strategy) {
        rcmail.http_post('plugin.its_nextcloud_files.save', {
            _uid: data.uid,
            _mbox: data.mbox,
            _parts: $.map(data.conflicts, function (c) {
                return c.part;
            }),

            // I nomi scelti rientrano identici: senza, "sostituisci" e
            // "mantieni entrambi" agirebbero sul nome originale dell'allegato,
            // cioè su un file diverso da quello nominato nella domanda.
            _names: data.names || {},
            _dir: data.dir,
            _conflict: strategy
        }, rcmail.set_busy(true, 'its_nextcloud_files.saving'));
    }
})(window.its_nextcloud_files);
