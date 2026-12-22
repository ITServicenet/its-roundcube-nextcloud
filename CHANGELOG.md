# Changelog

## 1.0.3

Fixed: users whose Nextcloud login name differs from their account identifier (LDAP with UUID identifiers, sign-in
by email or alias) could not use their app password. After a successful test the plugin replaced the typed login
name with the identifier, and Nextcloud accepts an app password only with the name it was created with. The login
name is now used only to authenticate; the identifier is kept separately and used only in file paths.

If you were affected: a stored identifier in UUID form that Nextcloud rejected is removed automatically, and the
plugin tries once with the name derived from your email address. If your login name is different, type it in
*Settings → ITS Nextcloud* and save; there is no need to paste the app password again.

Documentation: how to show the webmail inside Nextcloud with the Roundcube Mail app, with screenshots of the app
password flow.

## 1.0.2

First public release: the five plugins, their unit tests, installation and configuration guides.

If you used an earlier build from ITServiceNet: the ITServiceNet colours are now off by default. Set
`$config['its_nextcloud']['branding'] = true;` to keep them.
