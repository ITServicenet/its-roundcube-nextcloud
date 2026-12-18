// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud — trascinamento e doppio clic delle liste quando la pagina parte stretta.
 *
 * La skin Elastic decide una volta sola, quando prepara le liste, se la pagina è «touch» (finestra larga
 * al più 1024 px): in quel caso spegne il trascinamento dei messaggi e il doppio clic. Quando poi la
 * finestra si allarga aggiorna le classi del layout (`layout-large`), ma non riaccende le liste: restano
 * spente fino al ricaricamento della pagina.
 *
 * Succede dentro l'iframe di Nextcloud (app `mail_roundcube`): l'app dà all'iframe la sua dimensione
 * dopo il caricamento e mostra il contenitore a caricamento finito, quindi Roundcube può partire con un
 * iframe ancora piccolo o nascosto. A volte funziona e a volte no, secondo i tempi. Sintomo: non si
 * riesce a trascinare i messaggi in una cartella (e il doppio clic non apre il messaggio) finché non si
 * ricarica la pagina, anche col layout largo.
 *
 * Qui, quando la larghezza supera il limite di Elastic, si riaccendono le liste che Elastic aveva spento,
 * con i valori che Roundcube dà loro all'avvio; se la finestra si restringe di nuovo, quelle che abbiamo
 * riacceso noi si spengono come farebbe Elastic. Si controlla a ogni ridimensionamento e subito prima di
 * ogni pressione del mouse, così non serve che arrivi l'evento giusto al momento giusto.
 *
 * Solo la pagina intera (non i riquadri incorporati). Nessuna chiamata di rete.
 */

'use strict';

(function () {
    // Stessa soglia di Elastic (skins/elastic/ui.js, screen_mode): sopra, la pagina non è «touch».
    var TOUCH_MAX_WIDTH = 1024;

    // Liste che Elastic può spegnere, con il valore di `draggable` che Roundcube dà loro all'avvio.
    var lists = {
        message_list: function () {
            return true;
        },
        contact_list: function () {
            return !!rcmail.gui_objects.folderlist;
        }
    };

    // Liste che abbiamo riacceso noi: solo queste si rispengono se la finestra si restringe.
    var restored = {};
    var timer = null;

    function sync() {
        var wide = document.documentElement.clientWidth > TOUCH_MAX_WIDTH;

        Object.keys(lists).forEach(function (name) {
            var list = rcmail[name];

            if (!list || typeof list.draggable !== 'boolean') {
                return;
            }

            if (wide && !list.draggable && lists[name]()) {
                list.draggable = true;
                list.dblclick_time = rcmail.dblclick_time;
                restored[name] = true;
            } else if (!wide && restored[name]) {
                list.draggable = false;
                list.dblclick_time = 0;
                restored[name] = false;
            }
        });
    }

    /** Dopo il gestore del ridimensionamento di Elastic (25 ms), che decide le classi del layout. */
    function later() {
        window.clearTimeout(timer);
        timer = window.setTimeout(sync, 60);
    }

    if (window.rcmail) {
        rcmail.addEventListener('init', function () {
            if (rcmail.is_framed()) {
                return;
            }

            window.addEventListener('resize', later);

            // In fase di cattura: prima che la riga riceva il clic e decida se partire con il trascinamento.
            document.addEventListener('mousedown', sync, true);

            later();
        });
    }
})();
