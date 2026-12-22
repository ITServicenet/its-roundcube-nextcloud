# Configuration

Everything goes in Roundcube's own configuration (`config/config.inc.php`, or a file in `/var/roundcube/config/` with
the Docker image). The plugins do **not** read a `config.inc.php` inside their directory.

Each plugin ships a `config.inc.php.dist` listing every option with its default and an explanation (in Italian).

Roundcube must have a `des_key` of 24 characters: app passwords and additional mailbox passwords are encrypted with it.

## Core: `its_nextcloud`

[All options](../plugins/its_nextcloud/config.inc.php.dist). Only `base_url` is required.

```php
$config['its_nextcloud'] = [
    'base_url' => 'https://nextcloud.example.org',
];
```

| Option | Default | Meaning |
|---|---|---|
| `base_url` | (required) | URL Roundcube uses to reach Nextcloud, without trailing slash |
| `public_url` | = `base_url` | URL the browser uses, when different |
| `auth_provider` | `apppass` | `apppass`: per-user app password. `session`: reuse the mail password (not with 2FA). `auto`: both |
| `username_mapping` | `strip_domain` | `strip_domain`, `as_is` or `prefs` (each user types it) |
| `upload_dir` | `its-rc-webmail` | Folder in the user's Nextcloud for saved attachments |
| `share_expire_days` | `30` | Default expiry of public links; `0` = none |
| `max_attach_bytes` | `26214400` | Above this size a share link is proposed instead of attaching |
| `theme` | (none) | `its365` enables the blue and grey theme; users can change it in *Settings → User interface* |
| `theme_locked` | `false` | Users cannot change the theme |
| `branding` | `false` | ITServiceNet colours, and on the login page a link to the address in `$config['skin_logo']['[link]']` |
| `verify_tls`, `allow_http` | `true`, `false` | Change only in a test environment: app passwords would travel unprotected |

## Calendar: `its_nextcloud_calendar`

[All options](../plugins/its_nextcloud_calendar/config.inc.php.dist). Works without configuration.

| Option | Default | Meaning |
|---|---|---|
| `its_nextcloud_calendar_reply_smtp` | `auto` | Send the reply by mail: `auto` (only to external organisers), `never`, `always` |
| `its_nextcloud_calendar_apply_replies` | `auto` | Apply attendee replies to your event: `auto`, `manual`, `never` |
| `its_nextcloud_calendar_local_domains` | `[]` | Mail domains served by the same Nextcloud |

## Contacts: `its_nextcloud_contacts`

[All options](../plugins/its_nextcloud_contacts/config.inc.php.dist). Works without configuration.

| Option | Default | Meaning |
|---|---|---|
| `autocomplete` | `true` | Include Nextcloud address books in recipient autocomplete |
| `default_book` | (first writable) | Name of the address book for new contacts |
| `cache_ttl` | `300` | Seconds the local copy is used before checking Nextcloud |

```php
$config['its_nextcloud_contacts'] = ['default_book' => 'Contacts'];
```

## Additional mailboxes: `its_nextcloud_mbox`

[All options](../plugins/its_nextcloud_mbox/config.inc.php.dist). By default users can only add servers with **public**
addresses.

| Option | Default | Meaning |
|---|---|---|
| `max_accounts` | `10` | Additional mailboxes per user |
| `default_imap`, `default_smtp` | (empty) | Suggested servers, e.g. `ssl://mail.example.org:993`, `tls://mail.example.org:587` |
| `allowed_hosts` | `[]` | If not empty, only these hosts, private networks included |
| `allow_private` | `false` | Also accept mail servers on private networks (mail ports only) |
| `unverified_tls_hosts` | `[]` | Hosts whose certificate is not verified (self-signed) |

```php
$config['its_nextcloud_mbox'] = ['allowed_hosts' => ['mail.example.org']];
```

## Nextcloud side

The plugins need nothing installed on Nextcloud (to open the webmail from inside it, see
[Webmail inside Nextcloud](INSTALL.md#webmail-inside-nextcloud-optional)). To stop Nextcloud from adding its own accept/decline buttons to invitation mails:

```bash
occ config:app:set dav invitation_link_recipients --value=no
```
