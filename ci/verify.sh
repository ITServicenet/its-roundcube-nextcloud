#!/bin/bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
#
# Sintassi, test unitari e controlli di igiene, dentro l'immagine ufficiale di Roundcube:
#
#     docker run --rm -v "$PWD:/src" -w /src --entrypoint bash roundcube/roundcubemail:1.7.7-apache ci/verify.sh

set -euo pipefail

cd "$(dirname "$0")/.."

fail=0

section() {
    printf '\n\033[1m=== %s ===\033[0m\n' "$1"
}

ok() {
    printf '  \033[32mok\033[0m   %s\n' "$1"
}

ko() {
    printf '  \033[31mKO\033[0m   %s\n' "$1"
    fail=1
}

# -----------------------------------------------------------------------------
section "Dipendenze"
# -----------------------------------------------------------------------------
# sabre/vobject non è nell'immagine di Roundcube: senza, i test di calendario e contatti non
# verificherebbero nulla. Si installa da ci/deps/composer.lock; con git come ripiego se il download
# del pacchetto è limitato (codeload.github.com risponde 429 agli IP che scaricano molto).
DEPS_DIR=ci/deps

# I percorsi sono relativi alla radice del repository: lo script ci si è già
# spostato sopra. In `php -r` __DIR__ non è la directory dello script, quindi
# comporlo da lì sarebbe sbagliato in modo silenzioso.
vobject_available() {
    php -r '
        foreach ([
            "/usr/src/roundcubemail/vendor/autoload.php",
            "ci/deps/vendor/autoload.php",
        ] as $a) {
            if (file_exists($a)) {
                require_once $a;
            }
        }

        exit(class_exists("Sabre\\VObject\\Reader") ? 0 : 1);
    ' 2>/dev/null
}

if vobject_available; then
    ok "sabre/vobject già disponibile (immagine o cache)"
else
    installed=0

    for attempt in 1 2 3; do
        echo "  installazione di sabre/vobject (tentativo $attempt)..."

        # `install` e non `require`: le versioni vengono dal lock committato,
        # quindi una pipeline di oggi usa le stesse di ieri.
        if composer install --no-interaction --no-progress --quiet --prefer-dist \
               --working-dir="$DEPS_DIR" 2>/dev/null \
           && vobject_available; then
            installed=1
            break
        fi

        # Dopo il primo tentativo fallito si aggiunge git: è quello che manca a
        # composer per usare il ripiego "da source" quando il dist è limitato.
        # Non fatale se non si può installare: si continua a ritentare il dist.
        if [ "$attempt" -eq 1 ] && ! command -v git > /dev/null 2>&1; then
            echo "  dist non disponibile: installo git per il ripiego da source..."
            apt-get update -qq > /dev/null 2>&1 \
                && apt-get install -y -qq --no-install-recommends git > /dev/null 2>&1 \
                && echo "  git disponibile" \
                || echo "  git non installabile: resta solo il dist"
        fi

        sleep $((attempt * 10))
    done

    if [ "$installed" -eq 1 ]; then
        ok "sabre/vobject installata in $DEPS_DIR/vendor"
    else
        ko "sabre/vobject non installabile"
        echo "       Il dist viene da codeload.github.com, che risponde 429 quando"
        echo "       l'IP del runner supera il limite anonimo, e il ripiego da"
        echo "       source richiede git."
        echo
        echo "       Rimedi, in ordine di preferenza:"
        echo "         - verificare che la cache di GitLab su $DEPS_DIR/vendor sia attiva:"
        echo "           dopo una sola esecuzione riuscita non si scarica più nulla;"
        echo "         - COMPOSER_AUTH con un token GitHub (limite molto più alto);"
        echo "         - un mirror Composer interno;"
        echo "         - git nell'immagine del job."
        echo
        echo "       La verifica si ferma qui di proposito: senza vobject i test del"
        echo "       calendario e dei contatti passerebbero senza verificare nulla."
        exit 1
    fi
fi

# -----------------------------------------------------------------------------
section "Sintassi"
# -----------------------------------------------------------------------------
count=0

while IFS= read -r f; do
    if ! php -l "$f" > /dev/null 2>&1; then
        ko "$f"
        php -l "$f" || true
    fi
    count=$((count + 1))
done < <(find plugins -type f \( -name '*.php' -o -name '*.inc' -o -name '*.dist' \) | sort)

[ "$count" -gt 0 ] || { ko "nessun file PHP trovato: percorso sbagliato?"; exit 1; }
ok "$count file senza errori di sintassi"

# -----------------------------------------------------------------------------
section "Test unitari"
# -----------------------------------------------------------------------------
# Nessuna rete, nessuna mailbox, nessun Nextcloud.
total=0

for suite in plugins/*/tests/run.php; do
    [ -f "$suite" ] || continue

    name=$(basename "$(dirname "$(dirname "$suite")")")

    if out=$(php "$suite" 2>&1); then
        n=$(printf '%s' "$out" | grep -oE '[0-9]+ test superati' | grep -oE '[0-9]+' || echo '?')
        ok "$name: $n test"
        [ "$n" = '?' ] || total=$((total + n))
    else
        ko "$name"
        printf '%s\n' "$out" | tail -25 | sed 's/^/       /'
    fi
done

[ "$total" -gt 0 ] && ok "totale: $total test"

# -----------------------------------------------------------------------------
section "Versione dei plugin"
# -----------------------------------------------------------------------------
# Roundcube mostra in Impostazioni > Informazioni > Plugin il campo `version` del
# composer.json di ogni plugin. Senza, la colonna resta vuota e davanti a un
# comportamento inatteso non si sa quale rilascio sta girando. I quattro plugin si
# rilasciano insieme (un solo tag), quindi hanno tutti la stessa versione.
versions=''

for f in plugins/its_*/composer.json; do
    v=$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["version"] ?? "";' "$f")

    if [ -z "$v" ]; then
        ko "$f: manca \"version\""
    else
        versions="$versions$v"$'\n'
    fi
done

n=$(printf '%s' "$versions" | sort -u | grep -c . || true)

if [ "$n" -eq 1 ]; then
    ok "versione unica nei plugin: $(printf '%s' "$versions" | sort -u)"
elif [ "$n" -gt 1 ]; then
    ko "versioni diverse fra i plugin: $(printf '%s' "$versions" | sort -u | tr '\n' ' ')"
fi

# -----------------------------------------------------------------------------
section "Igiene del sorgente"
# -----------------------------------------------------------------------------
# Ciascun controllo corrisponde a un difetto reale.

# $1 descrizione, $2 comando che NON deve produrre output.
check() {
    local out
    out=$(eval "$2" 2>/dev/null || true)

    if [ -n "$out" ]; then
        ko "$1"
        printf '%s\n' "$out" | sed 's/^/       /'
    else
        ok "$1"
    fi
}

# I file di backup nel document root erano scaricabili via HTTP.
check "nessun file di backup" \
    "find plugins -type f \\( -name '*_orig*' -o -name '*_original*' -o -name '*_originale*' -o -name '*.bak' -o -name '*.orig' -o -name '*.save' \\)"

# config.inc.php contiene credenziali: nel repo ci va solo il .dist.
check "nessun config.inc.php nei plugin" \
    "find plugins -name 'config.inc.php'"

# I log devono passare da rcube::write_log, che rispetta la configurazione di
# logging dell'installazione. Il secondo grep scarta i COMMENTI: nel codice c'è
# un commento che spiega di non usare error_log(), e un controllo che lo segnala
# insegnerebbe solo a ignorare l'esito.
check "nessuna chiamata a error_log()" \
    "grep -rnE '(^|[^_[:alnum:]])error_log\\(' plugins --include='*.php' | grep -vE ':[0-9]+:[[:space:]]*(\\*|//|#)'"

# Debug dimenticato negli asset.
check "nessun console.log negli asset" \
    "grep -rn 'console\\.log(' plugins --include='*.js'"

# Il browser non parla mai direttamente con Nextcloud: tutte le chiamate passano
# dal server (principio P2 dell'architettura).
check "nessuna chiamata diretta a Nextcloud dal JS" \
    "grep -rnE 'fetch\\(|XMLHttpRequest' plugins --include='*.js' | grep -E '/ocs/|/remote\\.php/'"

# Nessuna credenziale vera nel codice: questa è la forma delle app-password di Nextcloud.
check "nessuna app-password nel sorgente" \
    "grep -rnE '[A-Za-z0-9]{5}-[A-Za-z0-9]{5}-[A-Za-z0-9]{5}-[A-Za-z0-9]{5}-[A-Za-z0-9]{5}' plugins docs"

# -----------------------------------------------------------------------------
printf '\n'

if [ "$fail" -eq 0 ]; then
    printf '\033[32mverifica superata\033[0m\n'
    exit 0
fi

printf '\033[31mverifica FALLITA\033[0m\n'
exit 1
