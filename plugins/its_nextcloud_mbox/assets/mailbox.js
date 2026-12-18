// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud_mbox — selettore della casella in uso, nella schermata della posta.
 *
 * Cliccando il nome in cima alla colonna delle cartelle (dove Elastic mostra l'indirizzo
 * dell'utente) si apre l'elenco: «Principale» e le caselle aggiunte, con quella in uso segnata.
 * Il nome diventa anche l'indicatore della casella attiva, sempre visibile.
 *
 * Il lavoro vero (verifica della connessione, scambio dei dati di sessione) sta sul server: qui si
 * costruisce il menu, si invia la scelta e, a cambio avvenuto, si ricarica la posta. Il menu non
 * contiene password né indirizzi di server: solo nome e indirizzo e-mail. Tutti i testi si
 * scrivono con textContent, mai come HTML.
 */

'use strict';

window.its_nextcloud_mbox = window.its_nextcloud_mbox || {};

(function (plugin) {
    var $trigger = null;
    var $menu = null;

    function label(key) {
        return rcmail.get_label(key, 'its_nextcloud_mbox');
    }

    function env() {
        return rcmail.env.its_mbox || null;
    }

    /** Identificativo della casella in uso: `main` per la principale. */
    function activeId() {
        var e = env();

        return e && e.active ? e.active : 'main';
    }

    /** Le voci del menu: la principale per prima. */
    function entries() {
        var e = env();
        var list = [{id: 'main', name: label('main_label'), email: e.main.email}];

        $.each(e.accounts, function (i, account) {
            list.push({id: account.id, name: account.label, email: account.email});
        });

        return list;
    }

    function closeMenu() {
        if (!$menu) {
            return;
        }

        $menu.prop('hidden', true);
        $trigger.attr('aria-expanded', 'false');
    }

    function toggleMenu() {
        var opening = $menu.prop('hidden');

        if (opening) {
            $menu.css('top', $('#layout-sidebar > .header').outerHeight() + 'px');
        }

        $menu.prop('hidden', !opening);
        $trigger.attr('aria-expanded', opening ? 'true' : 'false');

        if (opening) {
            $menu.find('button[aria-checked="true"]').trigger('focus');
        }
    }

    /**
     * Passa a un'altra casella. `force` conferma la perdita delle composizioni aperte.
     */
    plugin.switchTo = function (id, force) {
        closeMenu();

        if (id === activeId()) {
            return;
        }

        var data = {_to: id};

        if (force) {
            data._force = '1';
        }

        // Il cambio lo fa questa scheda: l'avviso «casella cambiata altrove» (guard.js) non deve scattare.
        plugin.switching = true;

        rcmail.http_post('plugin.its_nextcloud_mbox.switch', data, rcmail.set_busy(true, 'its_nextcloud_mbox.working'));
    };

    function build() {
        var e = env();

        if (!e || !e.accounts || !e.accounts.length) {
            return;
        }

        var $header = $('#layout-sidebar > .header');
        var $title = $header.find('.header-title.username');

        if (!$title.length) {
            return;
        }

        var active = activeId();
        var shown = entries().filter(function (entry) {
            return entry.id === active;
        })[0];

        // Il nome in cima alla colonna diventa il pulsante del menu e l'indicatore della casella in uso.
        $title
            .empty()
            .append($('<span>').addClass('its-mbox-current').text(shown ? shown.email : ''))
            .append($('<span>').addClass('its-mbox-caret').attr('aria-hidden', 'true'))
            .addClass('its-mbox-trigger')
            .attr({role: 'button', tabindex: 0, 'aria-haspopup': 'true', 'aria-expanded': 'false', title: label('switch_title')});

        // Con una casella aggiunta in uso l'intestazione cambia aspetto: non ci si deve dimenticare
        // di essere altrove, per esempio rispondendo da una casella che non è quella solita.
        $header.toggleClass('its-mbox-extra', active !== 'main');

        $menu = $('<ul>').attr({id: 'its-mbox-menu', role: 'menu', 'aria-label': label('switch_title')}).prop('hidden', true);

        $.each(entries(), function (i, entry) {
            var isActive = entry.id === active;

            $menu.append(
                $('<li>').attr('role', 'none').append(
                    $('<button>')
                        .attr({type: 'button', role: 'menuitemradio', 'aria-checked': isActive ? 'true' : 'false'})
                        .toggleClass('active', isActive)
                        .append($('<span>').addClass('its-mbox-item-name').text(entry.name))
                        .append($('<span>').addClass('its-mbox-item-email').text(entry.email))
                        .on('click', function () {
                            plugin.switchTo(entry.id, false);
                        })
                )
            );
        });

        // L'intestazione di Elastic ha overflow nascosto: il menu sta nella colonna, sotto di essa.
        $trigger = $title;
        $header.after($menu);

        $title.on('click', function (event) {
            event.preventDefault();
            toggleMenu();
        }).on('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ' || event.key === 'ArrowDown') {
                event.preventDefault();
                toggleMenu();
            }
        });

        $menu.on('keydown', function (event) {
            if (event.key === 'Escape') {
                closeMenu();
                $trigger.trigger('focus');
            }
        });

        // Un clic fuori dal menu lo chiude.
        $(document).on('click', function (event) {
            if (!$(event.target).closest('#its-mbox-menu, .its-mbox-trigger').length) {
                closeMenu();
            }
        });
    }

    // A cambio avvenuto la posta si ricarica dalla cartella principale della nuova casella.
    rcmail.addEventListener('plugin.its_nextcloud_mbox.switched', function () {
        window.location.href = rcmail.env.comm_path + '&_mbox=INBOX';
    });

    // Il cambio elimina le composizioni aperte: si chiede conferma prima di perderle.
    rcmail.addEventListener('plugin.its_nextcloud_mbox.confirm_compose', function (data) {
        // Il cambio non è ancora avvenuto: se l'utente rinuncia la guardia deve tornare attiva.
        plugin.switching = false;

        if (window.confirm(label('confirm_compose').replace('$n', data.count))) {
            plugin.switchTo(data.to, true);
        }
    });

    rcmail.addEventListener('plugin.its_nextcloud_mbox.switch_failed', function () {
        plugin.switching = false;
        closeMenu();
    });

    rcmail.addEventListener('init', build);
})(window.its_nextcloud_mbox);
