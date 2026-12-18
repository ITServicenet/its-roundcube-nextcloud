// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud_calendar — pannello iTip lato client.
 *
 * Il client non interpreta l'ICS e non lo trasmette: manda solo i riferimenti
 * del messaggio, la decisione e l'id del calendario. Tutto il resto è del
 * server, che rilegge l'invito dalla mailbox.
 */

window.its_nextcloud_calendar = window.its_nextcloud_calendar || {};

(function (plugin) {
    'use strict';

    var state = {
        env: null,
        calendars: [],
        selected: '',
        busy: false,
        loaded: false
    };

    function label(name) {
        return rcmail.get_label(name, 'its_nextcloud_calendar');
    }

    /** Container delle azioni, creato lato server insieme al pannello. */
    function actionsNode() {
        return document.getElementById('its-itip-actions');
    }

    function statusNode() {
        return document.getElementById('its-itip-status');
    }

    function setStatus(text, isError) {
        var node = statusNode();

        if (!node) {
            return;
        }

        node.textContent = text || '';
        node.className = 'its-itip-status' + (isError ? ' its-itip-error' : '');
    }

    /** L'invito è una cancellazione dell'organizzatore. */
    function isCancel() {
        return state.env.method === 'CANCEL';
    }

    /**
     * Si può rispondere all'organizzatore?
     *
     * Il server dice se l'utente è fra gli invitati (`can_reply`); a una
     * cancellazione comunque non si risponde, si rimuove l'evento.
     */
    function canAnswer() {
        return !!state.env.can_reply && !isCancel();
    }

    /**
     * Disegna i comandi disponibili.
     *
     * I pulsanti compaiono solo dopo che i calendari sono stati caricati: senza
     * una destinazione valida un clic non potrebbe che fallire.
     */
    function render() {
        var host = actionsNode();

        if (!host) {
            return;
        }

        host.innerHTML = '';

        // Senza calendari scrivibili si può ancora rispondere all'organizzatore:
        // negare tutto lascerebbe l'utente senza modo di far sapere che non
        // partecipa, che è il caso più frequente quando manca il calendario.
        if (!state.calendars.length) {
            setStatus(label('no_writable_calendar'), !canAnswer());

            if (!canAnswer()) {
                return;
            }
        }

        host.appendChild(buildCalendarSelect());

        if (isCancel()) {
            host.appendChild(button('remove', 'REMOVE', 'its-itip-decline'));
        } else if (canAnswer()) {
            host.appendChild(button('accept', 'ACCEPTED', 'its-itip-accept'));
            host.appendChild(button('tentative', 'TENTATIVE', 'its-itip-tentative'));
            host.appendChild(button('decline', 'DECLINED', 'its-itip-decline'));
        } else {
            // Non è un invito rivolto all'utente: si può solo archiviarlo.
            host.appendChild(button('save_only', 'STORE', 'its-itip-store'));
        }
    }

    function buildCalendarSelect() {
        var wrap = document.createElement('span');
        wrap.className = 'its-itip-calendar';

        var caption = document.createElement('label');
        caption.setAttribute('for', 'its-itip-calendar-select');
        caption.textContent = label('choose_calendar');
        wrap.appendChild(caption);

        var select = document.createElement('select');
        select.id = 'its-itip-calendar-select';

        // "Non aggiungere": risponde all'organizzatore senza tenere traccia
        // dell'appuntamento. Solo se c'è una risposta da dare — senza, l'unica
        // azione possibile è il salvataggio e la voce non avrebbe senso.
        if (canAnswer()) {
            var none = document.createElement('option');
            none.value = '';
            none.textContent = label('do_not_add');
            select.appendChild(none);
        }

        state.calendars.forEach(function (calendar) {
            var option = document.createElement('option');
            option.value = calendar.id;
            option.textContent = calendar.label;

            if (calendar.id === state.selected) {
                option.selected = true;
            }

            select.appendChild(option);
        });

        select.onchange = function () {
            state.selected = select.value;
        };

        wrap.appendChild(select);

        return wrap;
    }

    function button(labelName, decision, className) {
        var node = document.createElement('button');

        node.type = 'button';
        node.className = 'btn btn-secondary ' + className;
        node.textContent = label(labelName);
        node.onclick = function () {
            submit(decision);
        };

        return node;
    }

    function submit(decision) {
        if (state.busy) {
            return;
        }

        var select = document.getElementById('its-itip-calendar-select');
        var calendar = select ? select.value : state.selected;

        // Un calendario vuoto è ammesso solo per le risposte: significa
        // "rispondi senza aggiungere". Salvare o rimuovere richiede per forza
        // una destinazione.
        if (!calendar && (decision === 'STORE' || decision === 'REMOVE')) {
            setStatus(label('no_writable_calendar'), true);

            return;
        }

        state.busy = true;
        setStatus(label('saving'), false);

        rcmail.http_post('plugin.its_nextcloud_calendar.rsvp', {
            _uid: state.env.source.uid,
            _mbox: state.env.source.mbox,
            _part: state.env.source.part,
            _calendar: calendar,
            _decision: decision
        }, rcmail.set_busy(true, 'its_nextcloud_calendar.saving'));
    }

    /** Carica l'elenco dei calendari scrivibili. */
    function loadCalendars() {
        if (state.loaded) {
            return;
        }

        state.loaded = true;
        setStatus(label('loading_calendars'), false);

        rcmail.http_post('plugin.its_nextcloud_calendar.calendars', {});
    }

    /**
     * Applica all'evento la risposta ricevuta da un invitato.
     *
     * Il client manda solo i riferimenti del messaggio: l'ICS, il mittente e le
     * verifiche (organizzatore, mittente = invitato) sono rifatti dal server.
     */
    function applyReply() {
        if (state.busy) {
            return;
        }

        state.busy = true;
        setStatus(label('applying_reply'), false);

        rcmail.http_post('plugin.its_nextcloud_calendar.applyreply', {
            _uid: state.env.source.uid,
            _mbox: state.env.source.mbox,
            _part: state.env.source.part
        });
    }

    /** Pannello di una risposta ricevuta: nessun calendario da scegliere. */
    function initReply() {
        var apply = state.env.apply;

        // Non applicabile: il server ha già scritto il motivo nel riquadro.
        if (!apply || !apply.ok) {
            return;
        }

        if (apply.mode === 'auto') {
            applyReply();

            return;
        }

        // `manual`: un pulsante, nessuna scrittura senza un clic.
        var host = actionsNode();

        if (!host) {
            return;
        }

        var node = document.createElement('button');

        node.type = 'button';
        node.className = 'btn btn-secondary its-itip-accept';
        node.textContent = label('apply_reply');
        node.onclick = applyReply;

        host.appendChild(node);
    }

    rcmail.addEventListener('init', function () {
        state.env = rcmail.env.its_nextcloud_calendar;

        if (!state.env || !actionsNode()) {
            return;
        }

        if (state.env.method === 'REPLY') {
            initReply();

            return;
        }

        loadCalendars();
    });

    rcmail.addEventListener('plugin.its_nextcloud_calendar.calendars', function (data) {
        state.calendars = (data && data.calendars) || [];
        state.selected = (data && data.selected) || (state.calendars[0] && state.calendars[0].id) || '';

        setStatus('', false);
        render();
    });

    rcmail.addEventListener('plugin.its_nextcloud_calendar.done', function (data) {
        state.busy = false;
        rcmail.set_busy(false);

        // Calendario aggiornato ma risposta all'organizzatore non partita: va
        // mostrato come avviso, non come conferma, altrimenti l'utente crede di
        // aver risposto. Con `quiet` (risposta ricevuta già applicata) basta la
        // riga nel riquadro: riaprire il messaggio non deve disturbare.
        if (!data.quiet) {
            rcmail.display_message(data.message, data.warning ? 'warning' : 'confirmation');
        }

        // Il pannello non va più usato: ripeterebbe un'azione già eseguita.
        var host = actionsNode();

        if (host) {
            host.innerHTML = '';
        }

        setStatus(data.message, !!data.warning);
    });

    rcmail.addEventListener('plugin.its_nextcloud_calendar.failed', function (data) {
        state.busy = false;
        rcmail.set_busy(false);
        rcmail.display_message(data.message, 'error');
        setStatus(data.message, true);
    });
})(window.its_nextcloud_calendar);
