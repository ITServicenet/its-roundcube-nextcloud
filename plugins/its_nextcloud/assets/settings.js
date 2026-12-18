// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud — pagina impostazioni.
 *
 * Registra i due comandi della pagina e gestisce il ricaricamento dopo una
 * verifica. Nessuna chiamata verso Nextcloud da qui: per il principio P2
 * dell'architettura tutte le chiamate sono server-side, e questo file non
 * conosce né l'URL di Nextcloud né alcuna credenziale.
 */

'use strict';

window.its_nextcloud = window.its_nextcloud || {};

(function (plugin) {
    /** Invia una richiesta al backend mostrando lo stato di attesa. */
    function post(action, data) {
        var lock = rcmail.set_busy(true, 'its_nextcloud.verify_running');
        rcmail.http_post(action, data || {}, lock);
    }

    /** Valore di un campo del modulo, stringa vuota se il campo non c'è. */
    function field(id) {
        var el = document.getElementById(id);

        return el && typeof el.value === 'string' ? el.value.trim() : '';
    }

    /**
     * La verifica invia anche i campi COMPILATI ma non ancora salvati.
     *
     * Chi incolla una app-password e preme il pulsante che ha sotto si aspetta
     * che venga provata quella. Senza questo il backend verificava la
     * credenziale salvata — cioè nessuna, al primo accesso — e riportava un
     * rifiuto di Nextcloud senza che fosse partita alcuna richiesta.
     *
     * Il valore viaggia nella stessa richiesta POST del modulo di impostazioni e
     * non viene memorizzato: a salvarlo pensa il pulsante Salva.
     */
    plugin.verify = function () {
        var data = {};
        var password = field('its-nc-apppassword');
        var username = field('its-nc-username');

        if (password !== '') {
            data._its_nc_apppassword = password;
        }

        if (username !== '') {
            data._its_nc_username = username;
        }

        post('plugin.its_nextcloud.verify', data);
    };

    plugin.forget = function () {
        if (!confirm(rcmail.get_label('forget_confirm', 'its_nextcloud'))) {
            return;
        }

        post('plugin.its_nextcloud.forget');
    };

    rcmail.addEventListener('init', function () {
        // enabled=true: i comandi sono sempre disponibili nella sezione.
        rcmail.register_command('plugin.its_nextcloud.verify', plugin.verify, true);
        rcmail.register_command('plugin.its_nextcloud.forget', plugin.forget, true);
    });

    /**
     * Ricarica la sezione impostazioni dopo verifica o cancellazione.
     *
     * Il backend risponde con un display_message più questo comando: il
     * messaggio viene mostrato dal frame padre, quindi il reload va fatto solo
     * sul frame del modulo per non perderlo.
     */
    rcmail.addEventListener('plugin.its_nextcloud.reload_settings', function () {
        // Il messaggio appena mostrato resterebbe invisibile se ricaricassimo
        // subito: un attimo di attesa lo rende leggibile.
        setTimeout(function () {
            rcmail.command('preferences', 'its_nextcloud');
        }, 1200);
    });
})(window.its_nextcloud);
