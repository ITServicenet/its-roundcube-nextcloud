<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud — English labels.
 *
 * Every user-visible string lives here. Error labels are keyed to the exception
 * hierarchy in lib/Exceptions.php.
 */

$labels = [];

$labels['section_title'] = 'ITS Nextcloud';

// Theme choice (Settings → User Interface). Only colours and font change.
$labels['theme_label']       = 'Theme';
$labels['theme_default']     = 'Server default';
$labels['theme_name_none']   = 'ITServiceNet classic';
$labels['theme_name_standard'] = 'Standard';
$labels['theme_name_its365']   = 'ITServiceNet 360 (blue and greys)';

// Description at the top of the page: what the integration does and where its
// effect shows up. List entries appear only if the matching plugin is installed.
$labels['intro_lead'] = 'These credentials connect Roundcube to your Nextcloud account. '
    . 'A single app password is used over WebDAV for files, CalDAV for calendars '
    . 'and CardDAV for address books.';

$labels['intro_files'] = 'Files (WebDAV): attach from Nextcloud or insert a share link, folders '
    . 'included. Received attachments can be saved to Nextcloud.';

$labels['intro_calendar'] = 'Calendars (CalDAV): reply to invitations (accept, decline, "maybe") '
    . 'choosing the Nextcloud calendar, including those shared with you for writing.';

$labels['intro_contacts'] = 'Contacts (CardDAV): Nextcloud address books are Roundcube sources '
    . '— suggested addresses while composing, and contacts you can also create and edit here. '
    . 'From a received message, choose right away which address book to save to.';

$labels['intro_credentials'] = 'The same app password covers every feature listed above: '
    . 'you enter it once, here. Revoking it in Nextcloud stops all of them.';

// Provenance of the integration. It goes at the bottom of the description because
// it answers a different question from "what is this page for": who provides it
// and who to ask. At the top it would compete with the instructions.
$labels['intro_vendor'] = 'ITS Nextcloud integration, developed and distributed by '
    . 'ITServiceNet.';

$labels['server'] = 'Nextcloud server';
$labels['nc_username'] = 'Nextcloud user';
$labels['nc_username_help'] = 'This is the username you use to sign in to Nextcloud, which may differ from your '
    . 'email address. If it matches the part of the address before the @ you can leave the field empty: that part '
    . 'will be used. Otherwise enter it here. After you test the connection the field shows the user Nextcloud '
    . 'recognised. If you change it, test the connection again: an app password belongs to a single account.';
$labels['status'] = 'Connection status';

$labels['apppassword'] = 'App password';
$labels['apppassword_placeholder'] = 'Paste the app password';
$labels['apppassword_saved'] = 'An app password is saved';
$labels['apppassword_help'] = 'Create one in Nextcloud under Settings → Security → Devices and sessions. '
    . 'It is shown only once, works with two-factor authentication, and you can revoke it at any time '
    . 'without changing your main password. Leave this field empty to keep the one already saved.';

$labels['verify'] = 'Test connection';
$labels['forget'] = 'Remove saved password';

$messages = [];

$messages['not_configured'] = 'The Nextcloud integration is not configured.';
$messages['session_expired'] = 'Your session has expired. Reload the page and try again.';

$messages['status_rejected'] = 'Nextcloud rejected the saved app password for the user "$user". '
    . 'It has not been deleted: check the Nextcloud user and press "Test connection", '
    . 'or paste a new app password.';
$messages['verify_ok'] = 'Connected to Nextcloud as $user.';
// The Nextcloud user may differ from the mailbox: that is a legitimate case, not a
// warning. We state what Nextcloud recognised, nothing more.
$messages['verify_alias'] = 'Connected to Nextcloud as "$nc" (signed in with "$login"). '
    . 'This is fine: your Nextcloud user and your email address may differ.';
$messages['verify_typed_alias'] = 'The app password works: Nextcloud answers as "$nc" (signed in with "$login"). '
    . 'Press Save to store it: the Nextcloud user will be set to "$nc".';
$messages['username_adopted'] = 'The Nextcloud user has been set to "$user", the one Nextcloud recognised.';
$messages['verify_auth_failed'] = 'Nextcloud rejected the credential. If two-factor authentication is enabled, '
    . 'you need an app password.';

// Distinct from the message above: no credential was sent, so there is nothing
// for Nextcloud to reject. Calling it a rejection points at the app password or
// at 2FA, when all that is needed is to save one here.
$messages['verify_missing_credential'] = 'There is no credential to test: paste the app password in the field '
    . 'above, then press Save.';

// Outcome for an app password just pasted and not yet saved: saying "it works"
// without saying it is not stored would suggest the job is done.
$messages['verify_typed_ok'] = 'The app password works: Nextcloud answers as $user. Press Save to store it.';
$messages['verify_typed_rejected'] = 'Nextcloud rejected the app password you pasted. Check that you copied it in '
    . 'full and that it was created on this Nextcloud server.';
$messages['verify_unreachable'] = 'Nextcloud did not respond. It may be offline, or the server address may be wrong.';
$messages['verify_failed'] = 'The connection test failed.';
$messages['verify_running'] = 'Testing the connection...';

$messages['apppassword_saved_ok'] = 'App password saved and verified.';
$messages['apppassword_saved_invalid'] = 'App password saved, but Nextcloud rejected it. Check that you copied it in full.';
$messages['forget_confirm'] = 'Remove the saved Nextcloud app password? You will have to enter it again to use '
    . 'files and calendars.';
$messages['forget_done'] = 'Saved Nextcloud password removed.';

// --- Errors, keyed to the exception hierarchy ------------------------------
$messages['error_generic'] = 'Nextcloud operation failed.';
$messages['error_not_configured'] = 'The Nextcloud integration is not configured.';
$messages['error_auth'] = 'Nextcloud rejected your credential. Check the Nextcloud user and the app password '
    . 'in Settings → ITS Nextcloud, then press "Test connection".';
$messages['error_credential_rejected'] = 'Nextcloud rejected the saved app password, which has not been deleted: '
    . 'check the Nextcloud user in Settings → ITS Nextcloud and press "Test connection", '
    . 'or paste a new app password.';
$messages['error_no_credential'] = 'No Nextcloud credential is configured. Add one in Settings → ITS Nextcloud.';
$messages['error_forbidden'] = 'You do not have permission for this item on Nextcloud.';
$messages['error_not_found'] = 'The item no longer exists on Nextcloud.';
$messages['error_conflict'] = 'The item was changed on Nextcloud in the meantime.';
$messages['error_quota'] = 'Your Nextcloud storage is full.';
$messages['error_unreachable'] = 'Nextcloud is not reachable right now. Your mail is unaffected.';
$messages['error_protocol'] = 'Nextcloud returned an unexpected response.';
$messages['error_invalid_path'] = 'Invalid file path.';
// $msg is Nextcloud's own message, already localised by the server: shown as is.
$messages['error_server_message'] = 'Nextcloud: $msg';

// Login page: what this webmail is, and who makes it.
$labels['login_tagline'] = 'Mail, calendar, contacts and files from your Nextcloud, in one place.';
$labels['login_site']    = 'Discover ITServiceNet';
