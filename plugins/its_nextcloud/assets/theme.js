// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * its_nextcloud — scelta del tema grafico.
 *
 * Le preferenze si salvano dentro un riquadro (iframe), ma il tema è un foglio di stile della pagina
 * intera: dopo il salvataggio il server chiede `parent.its_theme_reload` e la pagina si ricarica da sé,
 * così la scelta si vede subito. Nessuna chiamata di rete da qui.
 */

'use strict';

if (window.rcube_webmail) {
    rcube_webmail.prototype.its_theme_reload = function () {
        window.location.reload();
    };
}
