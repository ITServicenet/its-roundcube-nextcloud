# Plugin Roundcube di ITS per Nextcloud

*[Read in English](README.md)*

Plugin Roundcube che collegano la webmail a [Nextcloud](https://nextcloud.com): file, inviti di calendario e contatti,
più caselle aggiuntive nella stessa sessione. Nextcloud resta l'unico archivio di calendari, contatti e file: i plugin
non ne tengono una seconda copia autorevole.

Sviluppati da [ITServiceNet](https://itservicenet.net).

## I plugin

| Plugin | Cosa fa |
|---|---|
| [`its_nextcloud`](plugins/its_nextcloud) | **Core.** Credenziali Nextcloud per utente, client WebDAV/OCS/CalDAV/CardDAV e la pagina *Impostazioni → ITS Nextcloud*. Serve ai tre plugin qui sotto. |
| [`its_nextcloud_files`](plugins/its_nextcloud_files) | Sfogliare e cercare nel proprio Nextcloud dalla scrittura di un messaggio, allegare file, salvare gli allegati ricevuti, creare link pubblici per file e cartelle (permessi, password, scadenza) e riusare quelli esistenti. Le regole di condivisione del server vincono sempre. |
| [`its_nextcloud_calendar`](plugins/its_nextcloud_calendar) | Riconosce gli inviti `.ics` nella posta: accetta, accetta con riserva o rifiuta in un calendario Nextcloud personale o condiviso. Applica all'evento le risposte ricevute dagli invitati. |
| [`its_nextcloud_contacts`](plugins/its_nextcloud_contacts) | Le rubriche Nextcloud compaiono fra i contatti di Roundcube e nel completamento dei destinatari. Creare, modificare, eliminare e spostare contatti dove i permessi di Nextcloud lo consentono. |
| [`its_nextcloud_mbox`](plugins/its_nextcloud_mbox) | Più caselle IMAP/SMTP in una sessione, da scegliere sopra la colonna delle cartelle. Indipendente: non richiede il core né Nextcloud. |

## Requisiti

- Roundcube **1.7** (provato con 1.7.7), skin Elastic
- PHP 8.1 o successivo (provato con 8.4) con `curl`, `simplexml`, `json`, `mbstring`
- `sabre/vobject` ^4.2 per i plugin di calendario e contatti
- un server Nextcloud raggiungibile in HTTPS dal server di Roundcube

## Per cominciare

1. [Installazione](docs/INSTALL.md) (in inglese)
2. [Configurazione](docs/CONFIGURATION.md) (in inglese)

L'interfaccia è in italiano e inglese. I commenti nel codice e i file `config.inc.php.dist` sono in italiano.

## Test

Sintassi, test unitari e controlli girano nell'immagine ufficiale di Roundcube:

```bash
docker run --rm -v "$PWD:/src" -w /src --entrypoint bash roundcube/roundcubemail:1.7.7-apache ci/verify.sh
```

## Licenza

[AGPL-3.0-or-later](LICENSE). Copyright (C) 2026 Emilio Veronesi, ITServiceNet. Chi offre una versione modificata come
servizio in rete deve mettere il sorgente a disposizione degli utenti di quel servizio (AGPL, sezione 13).

Nextcloud e Roundcube sono marchi dei rispettivi titolari. Questo progetto non è affiliato né approvato da loro.
