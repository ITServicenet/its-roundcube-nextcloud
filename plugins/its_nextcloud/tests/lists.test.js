// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

/**
 * Prova di assets/lists.js: trascinamento e doppio clic delle liste quando la pagina parte stretta.
 *
 * Il file non usa nessuna libreria: gira in un contesto isolato (`vm`) con un finto `window`, un finto
 * `document` e un finto `rcmail`, senza browser. Si esegue con Node (non è nel `ci/verify.sh`, che gira
 * nell'immagine di Roundcube e non ha Node):
 *
 *     docker run --rm -v "$PWD:/src:ro" -w /src node:22 node plugins/its_nextcloud/tests/lists.test.js
 *
 * Il comportamento vero, con Roundcube e un iframe che si allarga, si prova nel browser.
 */

'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '..', 'assets', 'lists.js'), 'utf8');

let passed = 0;
let failed = 0;

// `process.stdout.write` e non `console.log`: ci/verify.sh vieta console.log in ogni file .js del repository.
function say(text) {
    process.stdout.write(text + '\n');
}

function is(actual, expected, what) {
    if (JSON.stringify(actual) === JSON.stringify(expected)) {
        passed++;
        say('  ok   ' + what);
    } else {
        failed++;
        say('  KO   ' + what + '\n         atteso ' + JSON.stringify(expected) + ', ottenuto ' + JSON.stringify(actual));
    }
}

/** Un finto ambiente di pagina: larghezza modificabile, timer manuali, ascoltatori registrati. */
function page(options) {
    const opts = Object.assign({framed: false, width: 1904, withFolderList: true, withRcmail: true}, options);
    const win = {listeners: {}, timers: []};
    const doc = {listeners: [], documentElement: {clientWidth: opts.width}};
    const initHandlers = [];

    win.addEventListener = (type, fn) => {
        (win.listeners[type] = win.listeners[type] || []).push(fn);
    };
    win.setTimeout = (fn) => {
        win.timers.push(fn);

        return win.timers.length;
    };
    win.clearTimeout = (id) => {
        if (id) {
            win.timers[id - 1] = null;
        }
    };
    doc.addEventListener = (type, fn, capture) => {
        doc.listeners.push({type, fn, capture: !!capture});
    };

    const rc = {
        dblclick_time: 500,
        gui_objects: opts.withFolderList ? {folderlist: {}} : {},
        message_list: {draggable: true, dblclick_time: 500},
        contact_list: {draggable: opts.withFolderList, dblclick_time: 500},
        is_framed: () => opts.framed,
        addEventListener: (name, fn) => {
            if (name === 'init') {
                initHandlers.push(fn);
            }
        }
    };

    const ctx = {window: win, document: doc, setTimeout: win.setTimeout, clearTimeout: win.clearTimeout};
    ctx.window = Object.assign(ctx, win);

    if (opts.withRcmail) {
        ctx.rcmail = rc;
        ctx.window.rcmail = rc;
    }

    vm.runInNewContext(SOURCE, ctx);

    return {
        rc,
        doc,
        win: ctx,
        init: () => initHandlers.forEach((fn) => fn()),
        resize: (width) => {
            doc.documentElement.clientWidth = width;
            (ctx.listeners.resize || []).forEach((fn) => fn());
        },
        timers: () => {
            const due = ctx.timers.splice(0).filter(Boolean);
            due.forEach((fn) => fn());
        },
        mousedown: () => doc.listeners.filter((l) => l.type === 'mousedown').forEach((l) => l.fn()),
        elastic: (rcmail) => {
            // Quello che fa Elastic con una pagina «touch» quando prepara le liste.
            ['message_list', 'contact_list'].forEach((name) => {
                rcmail[name].draggable = false;
                rcmail[name].dblclick_time = 0;
            });
        }
    };
}

say('\n=== assets/lists.js ===');

// 1. Il caso reale: parte stretta, Elastic spegne le liste, poi la finestra si allarga.
{
    const p = page({width: 300});
    p.init();
    p.elastic(p.rc);
    is([p.rc.message_list.draggable, p.rc.message_list.dblclick_time], [false, 0], 'partenza stretta: Elastic ha spento la lista dei messaggi');
    p.resize(1904);
    p.timers();
    is([p.rc.message_list.draggable, p.rc.message_list.dblclick_time], [true, 500], 'poi larga: trascinamento e doppio clic tornano (500 ms come in Roundcube)');
    is([p.rc.contact_list.draggable, p.rc.contact_list.dblclick_time], [true, 500], 'e anche la lista dei contatti, che ha l\'elenco delle rubriche');
}

// 2. Una pagina che parte larga non viene toccata.
{
    const p = page({width: 1904});
    p.init();
    p.resize(1600);
    p.timers();
    is([p.rc.message_list.draggable, p.rc.message_list.dblclick_time], [true, 500], 'partenza larga: nulla da riaccendere, nulla cambia');
}

// 3. La finestra resta stretta: si lascia tutto com'è (è il comportamento voluto di Elastic).
{
    const p = page({width: 300});
    p.init();
    p.elastic(p.rc);
    p.resize(800);
    p.timers();
    is([p.rc.message_list.draggable, p.rc.message_list.dblclick_time], [false, 0], 'a 800 px (sotto 1024) le liste restano spente, come vuole Elastic');
    p.resize(1024);
    p.timers();
    is(p.rc.message_list.draggable, false, 'a 1024 px (il limite è «al più 1024») restano spente');
    p.resize(1025);
    p.timers();
    is(p.rc.message_list.draggable, true, 'a 1025 px si riaccendono');
}

// 4. Se si restringe di nuovo, si spengono solo le liste riaccese da noi.
{
    const p = page({width: 300});
    p.init();
    p.elastic(p.rc);
    p.resize(1904);
    p.timers();
    p.resize(600);
    p.timers();
    is([p.rc.message_list.draggable, p.rc.message_list.dblclick_time], [false, 0], 'di nuovo stretta: si spengono come farebbe Elastic');
    p.resize(1904);
    p.timers();
    is(p.rc.message_list.draggable, true, 'e di nuovo larga: tornano');
}

{
    const p = page({width: 1904});
    p.init();
    p.resize(600);
    p.timers();
    is(p.rc.message_list.draggable, true, 'una lista mai spenta non si spegne se la finestra si restringe (lo fa solo Elastic, al suo avvio)');
}

// 5. Senza resize: basta la pressione del mouse (cattura, prima della riga).
{
    const p = page({width: 300});
    p.init();
    p.elastic(p.rc);
    p.doc.documentElement.clientWidth = 1904;
    p.mousedown();
    is(p.rc.message_list.draggable, true, 'mousedown: si riaccende anche se l\'evento di resize non è mai arrivato');
    const md = p.doc.listeners.filter((l) => l.type === 'mousedown');
    is(md.map((l) => l.capture), [true], 'il mousedown è in fase di cattura (prima del gestore della riga)');
}

// 6. Rubrica senza elenco delle rubriche: la lista dei contatti non era trascinabile all'origine.
{
    const p = page({width: 300, withFolderList: false});
    p.init();
    p.elastic(p.rc);
    p.resize(1904);
    p.timers();
    is([p.rc.message_list.draggable, p.rc.contact_list.draggable], [true, false], 'senza elenco delle rubriche i contatti restano non trascinabili');
}

// 7. Riquadri incorporati e pagine senza rcmail.
{
    const p = page({width: 300, framed: true});
    p.init();
    p.elastic(p.rc);
    p.resize(1904);
    p.timers();
    is([p.rc.message_list.draggable, p.win.listeners.resize || null], [false, null], 'riquadro incorporato: non si registra nulla');
}

{
    let thrown = null;
    try {
        page({withRcmail: false});
    } catch (e) {
        thrown = String(e);
    }
    is(thrown, null, 'senza rcmail il file non fa nulla e non dà errori');
}

// 8. Valori inattesi.
{
    const p = page({width: 300});
    p.init();
    p.rc.message_list = null;
    p.rc.contact_list.draggable = 'forse';
    p.resize(1904);
    p.timers();
    is(p.rc.contact_list.draggable, 'forse', 'una lista assente o con `draggable` non booleano si ignora senza errori');
}

say('\n' + (failed === 0 ? passed + ' test superati.' : failed + ' test falliti, ' + passed + ' superati.'));
process.exit(failed === 0 ? 0 : 1);
