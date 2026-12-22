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

1. In Nextcloud: *Personal settings → Security → Devices & sessions*, type a name (for example `Roundcube`) and
   choose *Create new app password*. Nextcloud may ask you to confirm your password. Copy the password: it is shown
   only once.

   ![Creating an app password in Nextcloud](images/nextcloud-app-password.jpg)

2. In Roundcube: *Settings → ITS Nextcloud*, paste it in *App password* and choose *Save*. The page reports whether
   Nextcloud accepted it, and the connection status shows the Nextcloud user it belongs to.

   ![The saved app password in the Roundcube settings](images/roundcube-nextcloud-settings.jpg)

By default the Nextcloud user name is the part of the mail address before `@`; each user can change it on the same page.

## Webmail inside Nextcloud (optional)

The plugins need no Nextcloud app. To open the webmail from inside Nextcloud, use the third-party app
[Roundcube Mail](https://apps.nextcloud.com/apps/mail_roundcube) (`mail_roundcube`), which shows Roundcube in a frame.

### 1. Serve Roundcube on the same domain as Nextcloud

For example at `https://cloud.example.org/webmail/`. With the Docker example above, add this to `environment` and
run `docker compose up -d` again:

```yaml
      ROUNDCUBEMAIL_REQUEST_PATH: /webmail
```

Then forward that path in the reverse proxy that serves Nextcloud. With nginx:

```nginx
location = /webmail {
    return 301 /webmail/;
}

location ^~ /webmail/ {
    proxy_pass http://127.0.0.1:8080/;   # the trailing slash removes /webmail from the request
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_buffering off;                 # new mail notifications
    client_max_body_size 30m;            # at least the attachment size limit of Roundcube
}
```

### 2. Install the app

In Nextcloud, as administrator, open *Apps*, search for *Roundcube Mail* and enable it. Or:

```bash
occ app:install mail_roundcube
```

### 3. Tell the app where Roundcube is

In the app's administration settings, or:

```bash
occ config:app:set mail_roundcube externalLocation --value="https://cloud.example.org/webmail"
```

No trailing slash and no port number. The Nextcloud server must be able to reach this address too: the app signs
users in from the server side.

Choose where the app takes the user's mail address from. **Set it explicitly**: if it is not set, the app uses the
e-mail address of the user's Nextcloud profile, and users without one only see "The email user id is not configured".

```bash
occ config:app:set mail_roundcube emailAddressChoice --value=userChosenEmail
```

`userChosenEmail`: each user types the address in the app's personal settings (step 4). The other values are
`userIdEmail` (the Nextcloud user id, plus a default domain), `userPreferencesEmail` (the profile address) and
`fixedSingleAddress`.

Set a time zone in the Roundcube configuration, for example `$config['timezone'] = 'Europe/Rome';`. Users coming from
Nextcloud never fill the Roundcube login form, so the default (`auto`) would fall back to the server time zone and
invitations would show the wrong time.

### 4. Sign in

With `userChosenEmail`, each user opens *Personal settings → RoundCube Integration*, types the mail address and the
mail password, and saves each field with the arrow button next to it. After that, the *RoundCube Web Mail* entry in
the Nextcloud menu opens the webmail already signed in.

If the mail server and Nextcloud share the same accounts, the app can sign users in without storing a password; the
other options are described in the [app's documentation](https://github.com/rotdrop/nextcloud-roundcube).
