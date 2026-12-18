// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud_mbox — pagina «Caselle aggiuntive».
 *
 * Elenco e modulo: aggiungi, modifica, elimina e prova la connessione. Tutto il lavoro vero
 * (convalida, cifratura, controllo degli host, connessione) sta sul server: qui si raccolgono i
 * campi, si inviano e si mostrano gli esiti. Le password non tornano mai alla pagina: il
 * campo resta vuoto e, per una casella esistente, vuoto vuol dire «tieni quella salvata».
 *
 * I testi che arrivano dal server si mostrano con textContent, mai come HTML.
 */

'use strict';

window.its_nextcloud_mbox = window.its_nextcloud_mbox || {};

(function (plugin) {
    var FIELDS = ['label', 'name', 'email', 'imap_uri', 'imap_user', 'imap_pass', 'smtp_uri', 'smtp_user', 'smtp_pass', 'sieve_uri'];

    function label(key) {
        return rcmail.get_label(key, 'its_nextcloud_mbox');
    }

    function el(name) {
        return document.getElementById('its-mbox-' + name);
    }

    function read(name) {
        var e = el(name);

        return e && typeof e.value === 'string' ? e.value : '';
    }

    function write(name, value) {
        var e = el(name);

        if (e) {
            e.value = value;
        }
    }

    function accounts() {
        return rcmail.env.its_mbox_accounts || {};
    }

    function post(action, data) {
        rcmail.http_post(action, data, rcmail.set_busy(true, 'its_nextcloud_mbox.working'));
    }

    function clearErrors() {
        $('#its-mbox-form .its-mbox-error').remove();
        $('#its-mbox-form .form-control.error').removeClass('error');
    }

    /** Evidenzia i campi con un errore e scrive sotto di essi il testo che arriva dal server. */
    function showErrors(errors) {
        clearErrors();

        $.each(errors || {}, function (field, text) {
            var $group = $('#its-mbox-group-' + field);

            if (!$group.length) {
                return;
            }

            $('#its-mbox-' + field).addClass('error');
            $group.append($('<div>').addClass('its-mbox-error').text(text));
        });
    }

    /** Parte da un'altra casella (o da una vuota): riempie il modulo, mai le password. */
    function fill(account) {
        clearErrors();

        var defaults = rcmail.env.its_mbox_defaults || {};
        var editing = !!account;

        write('id', editing ? account.id : '');
        write('label', editing ? account.label : '');
        write('name', editing ? account.name : '');
        write('email', editing ? account.email : '');
        write('imap_uri', editing ? account.imap_uri : (defaults.imap_uri || ''));
        write('imap_user', editing ? account.imap_user : '');
        write('smtp_uri', editing ? account.smtp_uri : (defaults.smtp_uri || ''));
        write('smtp_user', editing ? account.smtp_user : '');
        write('imap_pass', '');
        write('smtp_pass', '');
        write('sieve_uri', editing ? (account.sieve_uri || '') : '');

        var same = el('smtp_same');

        if (same) {
            same.checked = editing ? !!account.smtp_same : true;
        }

        var off = el('sieve_off');

        if (off) {
            off.checked = editing ? !!account.sieve_off : false;
        }

        toggleSmtpAuth();
        toggleSieve();

        ['imap_pass', 'smtp_pass'].forEach(function (name) {
            var e = el(name);

            if (e) {
                e.placeholder = editing && account['has_' + name] ? label('password_keep') : label('password_required');
            }
        });

        $('#its-mbox-form-title').text(label(editing ? 'form_title_edit' : 'form_title_add'));
    }

    function toggleSmtpAuth() {
        var same = el('smtp_same');

        $('#its-mbox-smtp-auth').toggle(!(same && same.checked));
    }

    /** Con «questa casella non ha i filtri» il server dei filtri non serve e si nasconde. */
    function toggleSieve() {
        var off = el('sieve_off');

        $('#its-mbox-sieve-server').toggle(!(off && off.checked));
    }

    /** I campi del modulo come li vuole il server. */
    function collect() {
        var data = {_id: read('id')};

        FIELDS.forEach(function (name) {
            data['_' + name] = read(name);
        });

        var same = el('smtp_same');
        var off = el('sieve_off');

        data._smtp_same = same && same.checked ? '1' : '0';
        data._sieve_off = off && off.checked ? '1' : '0';

        return data;
    }

    /** Il riquadro del modulo (titolo compreso): Roundcube lo racchiude in un fieldset. */
    function formBlock() {
        var $form = $('#its-mbox-form');
        var $block = $form.closest('fieldset');

        return $block.length ? $block : $form;
    }

    /** Mostra il modulo e porta il cursore sul primo campo. */
    function showForm() {
        formBlock().show();

        var first = el('label');

        if (first && first.scrollIntoView) {
            first.scrollIntoView({block: 'center'});
        }

        if (first) {
            first.focus();
        }
    }

    /** Il modulo non si vede finché non si preme «+ Aggiungi casella» o «Modifica». */
    plugin.add = function () {
        fill(null);
        showForm();
    };

    plugin.edit = function (id) {
        var account = accounts()[id];

        if (account) {
            fill(account);
            showForm();
        }
    };

    /** Chiude il modulo senza salvare nulla. */
    plugin.cancel = function () {
        clearErrors();
        fill(null);
        formBlock().hide();

        var add = el('add');

        if (add && add.scrollIntoView) {
            add.scrollIntoView({block: 'center'});
        }
    };

    plugin.save = function () {
        clearErrors();
        post('plugin.its_nextcloud_mbox.save', collect());
    };

    /**
     * Prova la connessione. Dalla riga dell'elenco (con l'id) si prova la casella salvata, con le
     * sue password; dal pulsante del modulo, i valori che si vedono (anche non ancora salvati).
     */
    plugin.test = function (id) {
        clearErrors();

        if (typeof id === 'string' && accounts()[id]) {
            var a = accounts()[id];

            post('plugin.its_nextcloud_mbox.test', {
                _id: a.id,
                _label: a.label,
                _name: a.name,
                _email: a.email,
                _imap_uri: a.imap_uri,
                _imap_user: a.imap_user,
                _imap_pass: '',
                _smtp_uri: a.smtp_uri,
                _smtp_user: a.smtp_user,
                _smtp_pass: '',
                _smtp_same: a.smtp_same ? '1' : '0',
                _sieve_uri: a.sieve_uri || '',
                _sieve_off: a.sieve_off ? '1' : '0'
            });

            return;
        }

        post('plugin.its_nextcloud_mbox.test', collect());
    };

    plugin.remove = function (id) {
        if (typeof id !== 'string' || !confirm(label('confirm_delete'))) {
            return;
        }

        post('plugin.its_nextcloud_mbox.delete', {_id: id});
    };

    rcmail.addEventListener('init', function () {
        rcmail.register_command('plugin.its_nextcloud_mbox.add', plugin.add, true);
        rcmail.register_command('plugin.its_nextcloud_mbox.cancel', plugin.cancel, true);
        rcmail.register_command('plugin.its_nextcloud_mbox.edit', plugin.edit, true);
        rcmail.register_command('plugin.its_nextcloud_mbox.save', plugin.save, true);
        rcmail.register_command('plugin.its_nextcloud_mbox.test', plugin.test, true);
        rcmail.register_command('plugin.its_nextcloud_mbox.delete', plugin.remove, true);

        $('#its-mbox-smtp_same').on('change', toggleSmtpAuth);
        $('#its-mbox-sieve_off').on('change', toggleSieve);

        // Pronto per una casella nuova, ma nascosto: si apre dal pulsante.
        fill(null);
        formBlock().hide();
    });

    rcmail.addEventListener('plugin.its_nextcloud_mbox.errors', showErrors);

    // Dopo un salvataggio o un'eliminazione la pagina si ricarica: l'elenco deve riflettere lo stato vero.
    rcmail.addEventListener('plugin.its_nextcloud_mbox.saved', function () {
        window.setTimeout(function () {
            window.location.reload();
        }, 700);
    });
})(window.its_nextcloud_mbox);
