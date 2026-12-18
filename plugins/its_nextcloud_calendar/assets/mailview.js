/**
 * its_nextcloud_calendar — controlla la posta quando si torna alla scheda.
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
 *
 * Roundcube controlla la posta con un timer (di serie ogni minuto), ma un browser
 * che tiene la scheda in secondo piano può rallentarlo o sospenderlo, e le risposte
 * degli invitati arrivate nel frattempo si applicherebbero solo alla richiesta
 * successiva. Qui, quando la scheda torna visibile o la finestra riprende il focus,
 * si fa subito lo stesso controllo del pulsante «Controlla nuovi messaggi»: sul
 * server è quello che applica le risposte nuove.
 *
 * Al massimo uno ogni 10 secondi, e mai mentre un'altra richiesta è in corso.
 *
 * Il limite parte dall'ULTIMO CONTROLLO FATTO QUI, non dal caricamento della pagina:
 * chi carica la posta, passa a Gmail per accettare e torna entro mezzo minuto deve
 * ricevere il controllo (con il limite contato dal caricamento il
 * ritorno veniva scartato). Gli eventi che il browser manda al caricamento stesso
 * (focus iniziale) si ignorano per i primi secondi: la pagina ha già appena letto la
 * posta.
 */
(function () {
    'use strict';

    if (!window.rcmail) {
        return;
    }

    var MIN_MS = 10000;
    var SETTLE_MS = 3000;
    var loadedAt = Date.now();
    var last = 0;

    function check() {
        if (document.hidden) {
            return;
        }

        var now = Date.now();

        if (now - loadedAt < SETTLE_MS || now - last < MIN_MS || rcmail.busy) {
            return;
        }

        last = now;
        rcmail.command('checkmail');
    }

    rcmail.addEventListener('init', function () {
        if (rcmail.task !== 'mail' || rcmail.env.framed || rcmail.env.extwin) {
            return;
        }

        document.addEventListener('visibilitychange', check);
        window.addEventListener('focus', check);
    });
})();
