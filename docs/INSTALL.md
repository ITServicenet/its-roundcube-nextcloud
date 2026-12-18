# Installation

Two ways: on an existing Roundcube, or with the official Roundcube Docker image. Then
[configure](CONFIGURATION.md) the plugins.

## A. Existing Roundcube

Replace `/path/to/roundcube` with your installation directory.

```bash
git clone https://github.com/ITServicenet/its-roundcube-nextcloud.git
cp -r its-roundcube-nextcloud/plugins/its_nextcloud* /path/to/roundcube/plugins/

cd /path/to/roundcube
composer require "sabre/vobject:^4.2"
```

Enable the plugins in `config/config.inc.php`, **adding** them to the list you already have:

```php
$config['plugins'] = array_merge($config['plugins'] ?? [], [
    'its_nextcloud',            // core: list it first
    'its_nextcloud_files',
    'its_nextcloud_calendar',
    'its_nextcloud_contacts',
    'its_nextcloud_mbox',       // optional; if you use managesieve, list it before this one
]);
```

Copy only the plugins you want: `its_nextcloud` is required by `_files`, `_calendar` and `_contacts`.

## B. Official Docker image

`compose.yaml`, next to the cloned repository. Replace the mail server names.

```yaml
services:
  roundcube:
    image: roundcube/roundcubemail:1.7.7-apache
    ports:
      - "127.0.0.1:8080:80"
    environment:
      ROUNDCUBEMAIL_DEFAULT_HOST: ssl://imap.example.org
      ROUNDCUBEMAIL_DEFAULT_PORT: "993"
      ROUNDCUBEMAIL_SMTP_SERVER: tls://smtp.example.org
      ROUNDCUBEMAIL_SMTP_PORT: "587"
      ROUNDCUBEMAIL_PLUGINS: its_nextcloud,its_nextcloud_files,its_nextcloud_calendar,its_nextcloud_contacts,its_nextcloud_mbox
      ROUNDCUBEMAIL_COMPOSER_PLUGINS: "sabre/vobject:^4.2"
      # A random string of 24 characters. Keep it: saved app passwords are encrypted with it.
      ROUNDCUBEMAIL_DES_KEY: change-me-24-characters!
    volumes:
      - ./its-roundcube-nextcloud/plugins/its_nextcloud:/var/www/html/plugins/its_nextcloud:ro
      - ./its-roundcube-nextcloud/plugins/its_nextcloud_files:/var/www/html/plugins/its_nextcloud_files:ro
      - ./its-roundcube-nextcloud/plugins/its_nextcloud_calendar:/var/www/html/plugins/its_nextcloud_calendar:ro
      - ./its-roundcube-nextcloud/plugins/its_nextcloud_contacts:/var/www/html/plugins/its_nextcloud_contacts:ro
      - ./its-roundcube-nextcloud/plugins/its_nextcloud_mbox:/var/www/html/plugins/its_nextcloud_mbox:ro
      - ./nextcloud.inc.php:/var/roundcube/config/nextcloud.inc.php:ro
      - db:/var/roundcube/db

volumes:
  db:
```

`nextcloud.inc.php`:

```php
<?php
$config['its_nextcloud'] = [
    'base_url' => 'https://nextcloud.example.org',
];
```

```bash
docker compose up -d
```

The first start downloads `sabre/vobject`, so the container needs internet access. The image also warns that
`/var/www/html` is not empty: that is expected with the mounted plugins. This example uses SQLite; for
production choose a database as described in the
[image documentation](https://hub.docker.com/r/roundcube/roundcubemail) and put a TLS reverse proxy in front.

## First use

1. In Nextcloud: *Personal settings → Security → Devices & sessions*, create a new **app password**.
2. In Roundcube: *Settings → ITS Nextcloud*, paste it and save. The page reports whether Nextcloud accepted it.

By default the Nextcloud user name is the part of the mail address before `@`; each user can change it on the same page.
