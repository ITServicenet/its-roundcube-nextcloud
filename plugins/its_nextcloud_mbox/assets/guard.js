// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud_mbox — avviso quando la casella in uso è cambiata in un'altra scheda.
 *
 * La sessione di Roundcube è una sola: se in una scheda si passa a un'altra casella, tutte le schede
 * ne risentono, ma quelle già aperte continuano a mostrare la lista dei messaggi della casella di
 * prima. I numeri dei messaggi (UID) non valgono più: aprire o eliminare un messaggio da quella
 * scheda agirebbe su un messaggio diverso. Per questo, appena la scheda si accorge che la casella in
 * uso non è più quella che mostra, si copre con un avviso e chiede di ricaricare la pagina.
 *
 * Come ci si accorge: a ogni controllo periodico di Roundcube (il server comunica la casella in uso),
 * quando la scheda torna in primo piano e, finché è visibile, ogni pochi secondi. Il confronto è fra
 * la casella con cui la pagina è stata disegnata e quella che il server dichiara adesso.
 *
 * Il testo dell'avviso si scrive con textContent, mai come HTML.
 */

'use strict';

window.its_nextcloud_mbox = window.its_nextcloud_mbox || {};

(function (plugin) {
    var expected = null;
    var shown = false;

    function label(key) {
        return rcmail.get_label(key, 'its_nextcloud_mbox');
    }

    /** Copre la pagina con l'avviso. Una volta sola: dopo si può solo ricaricare. */
    function show() {
        if (shown) {
            return;
        }

        shown = true;

        var box = document.createElement('div');
        var title = document.createElement('h2');
        var text = document.createElement('p');
        var button = document.createElement('button');
        var overlay = document.createElement('div');

        overlay.id = 'its-mbox-stale';
        overlay.setAttribute('role', 'alertdialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-labelledby', 'its-mbox-stale-title');
        overlay.setAttribute('aria-describedby', 'its-mbox-stale-text');

        box.className = 'its-mbox-stale-box';
        title.id = 'its-mbox-stale-title';
        title.textContent = label('stale_title');
        text.id = 'its-mbox-stale-text';
        text.textContent = label('stale_message');
        button.type = 'button';
        button.className = 'btn btn-primary';
        button.textContent = label('stale_reload');
        button.addEventListener('click', function () {
            window.location.reload();
        });

        box.appendChild(title);
        box.appendChild(text);
        box.appendChild(button);
        overlay.appendChild(box);
        document.body.appendChild(overlay);

        button.focus();
    }

    /** La casella che il server dichiara in uso è diversa da quella che la pagina mostra? */
    plugin.compare = function (data) {
        var active = data && data.active ? data.active : null;

        // Il cambio lo sta facendo QUESTA scheda (selettore): tra poco la pagina si ricarica da sola.
        if (plugin.switching) {
            return;
        }

        if (active !== expected) {
            show();
        }
    };

    function check() {
        if (!shown) {
            rcmail.http_post('plugin.its_nextcloud_mbox.status', {});
        }
    }

    rcmail.addEventListener('plugin.its_nextcloud_mbox.status', plugin.compare);

    rcmail.addEventListener('init', function () {
        var guard = rcmail.env.its_mbox_guard;

        // Solo la pagina intera: i riquadri incorporati (anteprima, modulo delle identità...) no.
        if (!guard || rcmail.is_framed()) {
            return;
        }

        expected = guard.active || null;

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') {
                check();
            }
        });

        window.addEventListener('focus', check);

        if (guard.poll > 0) {
            window.setInterval(function () {
                if (document.visibilityState === 'visible') {
                    check();
                }
            }, guard.poll * 1000);
        }
    });
})(window.its_nextcloud_mbox);
