// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud — elenco dei suggerimenti (destinatari) che scorre.
 *
 * Il riquadro di Roundcube (`#rcmKSearchpane`) non ha né un'altezza massima né uno scorrimento: con molti
 * risultati le voci oltre il fondo della finestra non si raggiungono. Succede anche con la skin originale.
 *
 * Due vincoli dal codice di Roundcube (app.js, init_address_input_events):
 *   - il riquadro si chiude a QUALUNQUE scorrimento della pagina, tranne quello del riquadro stesso: lo
 *     scorrimento va quindi messo su `#rcmKSearchpane`, non su un suo figlio;
 *   - con le frecce si cambia la voce scelta ma nulla la porta in vista: si sposta `scrollTop` del solo
 *     riquadro (scrollIntoView potrebbe far scorrere anche la pagina, e il riquadro si chiuderebbe).
 *
 * L'altezza si calcola a ogni risposta: dipende da dove sta il campo (A, Cc, Ccn, finestra di dialogo).
 * Lo scorrimento sta nel foglio di stile (branding.css). Nessuna chiamata di rete.
 */

'use strict';

(function () {
    var MARGIN = 8;
    var MIN_HEIGHT = 160;

    // Il riquadro può stare nel documento genitore (Roundcube in un riquadro interno): si misura la sua finestra.
    function fit(pane) {
        var view = pane.ownerDocument.defaultView || window;
        var room = view.innerHeight - pane.getBoundingClientRect().top - MARGIN;

        pane.style.maxHeight = Math.max(Math.floor(room), MIN_HEIGHT) + 'px';
    }

    function showSelected(pane) {
        var item = pane.querySelector('li.selected');

        if (!item) {
            return;
        }

        var box = pane.getBoundingClientRect();
        var row = item.getBoundingClientRect();

        if (row.top < box.top) {
            pane.scrollTop -= box.top - row.top;
        } else if (row.bottom > box.bottom) {
            pane.scrollTop += row.bottom - box.bottom;
        }
    }

    function install() {
        var results = rcmail.ksearch_query_results;
        var keydown = rcmail.ksearch_keydown;

        if (typeof results !== 'function' || typeof keydown !== 'function') {
            return;
        }

        rcmail.ksearch_query_results = function (list, search, reqid) {
            var outcome = results.apply(this, arguments);
            var pane = this.ksearch_pane && this.ksearch_pane[0];

            if (pane && this.ksearch_pane.is(':visible')) {
                fit(pane);
            }

            return outcome;
        };

        rcmail.ksearch_keydown = function (event) {
            var outcome = keydown.apply(this, arguments);
            var key = event.which || event.keyCode;

            if ((key === 38 || key === 40) && this.ksearch_pane) {
                showSelected(this.ksearch_pane[0]);
            }

            return outcome;
        };

        // Premere sulla barra di scorrimento non deve togliere il cursore dal campo: le frecce e Invio
        // continuano a funzionare. Il riquadro viene creato alla prima ricerca.
        rcmail.addEventListener('autocomplete_create', function (event) {
            event.obj.on('mousedown', function (down) {
                if (down.target === this) {
                    down.preventDefault();
                }
            });
        });
    }

    if (window.rcmail) {
        rcmail.addEventListener('init', install);
    }
})();
