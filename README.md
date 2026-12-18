# ITS Roundcube plugins for Nextcloud

*[Leggi in italiano](README.it.md)*

Roundcube plugins that connect a webmail to [Nextcloud](https://nextcloud.com): files, calendar invitations and
contacts, plus additional mailboxes in the same session. Nextcloud stays the only store for calendars, contacts and
files: the plugins keep no second authoritative copy.

Developed by [ITServiceNet](https://itservicenet.net).

## The plugins

| Plugin | What it does |
|---|---|
| [`its_nextcloud`](plugins/its_nextcloud) | **Core.** Per-user Nextcloud credentials, WebDAV/OCS/CalDAV/CardDAV clients and the *Settings → ITS Nextcloud* page. Required by the three plugins below. |
| [`its_nextcloud_files`](plugins/its_nextcloud_files) | Browse and search your Nextcloud from the compose window, attach files, save received attachments, create public share links for files and folders (permissions, password, expiry) and reuse existing ones. Server share policies always win. |
| [`its_nextcloud_calendar`](plugins/its_nextcloud_calendar) | Recognises `.ics` invitations in mail; accept, tentatively accept or decline into a personal or shared Nextcloud calendar. Applies replies received from attendees to your event. |
| [`its_nextcloud_contacts`](plugins/its_nextcloud_contacts) | Nextcloud address books appear in Roundcube contacts and recipient autocomplete. Create, edit, delete and move contacts where Nextcloud permissions allow it. |
| [`its_nextcloud_mbox`](plugins/its_nextcloud_mbox) | Several IMAP/SMTP mailboxes in one session, switching from the folder column. Independent: it does not need the core plugin or Nextcloud. |

## Requirements

- Roundcube **1.7** (tested with 1.7.7), skin Elastic
- PHP 8.1 or later (tested with 8.4) with `curl`, `simplexml`, `json`, `mbstring`
- `sabre/vobject` ^4.2 for the calendar and contacts plugins
- a Nextcloud server reachable over HTTPS from the Roundcube server

## Getting started

1. [Installation](docs/INSTALL.md)
2. [Configuration](docs/CONFIGURATION.md)

The user interface is available in English and Italian. Code comments and the `config.inc.php.dist` files are written
in Italian.

## Tests

Syntax, unit tests and hygiene checks run inside the official Roundcube image:

```bash
docker run --rm -v "$PWD:/src" -w /src --entrypoint bash roundcube/roundcubemail:1.7.7-apache ci/verify.sh
```

## License

[AGPL-3.0-or-later](LICENSE). Copyright (C) 2026 Emilio Veronesi, ITServiceNet. If you offer a modified version as a
network service, you must make its source available to the users of that service (AGPL section 13).

Nextcloud and Roundcube are trademarks of their respective owners. This project is not affiliated with or endorsed by
them.
