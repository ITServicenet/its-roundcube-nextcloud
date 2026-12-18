<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet

$labels   = [];
$messages = [];

// The ITS prefix marks it as a feature of the ITServiceNet product (like "ITS Nextcloud").
$labels['section_title'] = 'ITS Additional mailboxes';
$labels['form_title_add'] = 'Add a mailbox';
$labels['form_title_edit'] = 'Edit the mailbox';

$labels['col_label'] = 'Name';
$labels['col_email'] = 'Address';
$labels['col_server'] = 'IMAP server';
$labels['action_edit'] = 'Edit';
$labels['action_probe'] = 'Test';
$labels['action_delete'] = 'Delete';

$labels['field_label'] = 'Mailbox name';
$labels['field_name'] = 'Sender name';
$labels['field_email'] = 'Email address';
$labels['field_imap_uri'] = 'IMAP server';
$labels['field_imap_user'] = 'IMAP user';
$labels['field_imap_pass'] = 'IMAP password';
$labels['field_smtp_uri'] = 'SMTP server';
$labels['field_smtp_same'] = 'Use the IMAP user and password for SMTP';
$labels['field_smtp_user'] = 'SMTP user';
$labels['field_smtp_pass'] = 'SMTP password';
$labels['field_sieve_uri'] = 'Filters server (optional)';
$labels['field_sieve_off'] = 'Hide filters for this mailbox (its server does not offer them)';

$labels['button_save'] = 'Save the mailbox';
$labels['button_test'] = 'Test the connection';
$labels['button_add'] = '+ Add mailbox';
$labels['button_cancel'] = 'Cancel';

// Description at the top of the section, modelled on "ITS Nextcloud": what it is, how it works, how to
// write the server, who provides it. Plain text: no markup in localization files.
$messages['intro_lead'] = 'Add other mailboxes (another domain, a certified-mail PEC account) and use them from '
    . 'this same webmail, without signing out and in again.';
$messages['intro_switch'] = 'One mailbox at a time: pick which one to use from the switcher above the folders, and '
    . 'the page reloads on it. Your main mailbox, the one you sign in with, is always available; Nextcloud always '
    . 'opens that one.';
$messages['intro_send'] = 'Read and write from every mailbox: mail is sent through the server of the mailbox in use, '
    . 'with its identity and its signature. Filters and the Sent folder are those of that server too.';
$messages['intro_secure'] = 'Each mailbox has its own password, which you enter here once: it is stored encrypted on '
    . 'the server and never shown.';
$messages['intro_tls'] = 'How to write the server. ssl:// is a connection encrypted from the very first moment '
    . '(IMAPS on port 993, SMTPS on 465): it is the one to prefer. tls:// (STARTTLS, port 143 for IMAP and 587 for '
    . 'SMTP) starts in the clear and switches to encryption right after: use it only if your provider does not '
    . 'offer ssl://, because with tls:// a server that does not offer STARTTLS, or someone in the middle, can make '
    . 'IMAP carry on unencrypted.';
$messages['intro_vendor'] = 'ITS additional mailboxes, developed and distributed by ITServiceNet.';
$messages['count'] = 'Mailboxes added: $n of $max.';
$messages['empty'] = 'You have not added any mailbox yet.';

$messages['hint_imap_uri'] = 'Prefer ssl:// (IMAPS), for example ssl://mail.example.com:993. With tls:// (STARTTLS) the port is 143. Without a port: 993 for ssl://, 143 for tls://.';
$messages['hint_smtp_uri'] = 'Prefer ssl:// (SMTPS), for example ssl://smtp.example.com:465. With tls:// (STARTTLS) the port is 587. Without a port: 465 for ssl://, 587 for tls://.';
$messages['hint_sieve_off'] = 'Leave this off if the mailbox\'s server has filters: "Test the connection" tells you whether it does. It is only needed for a server that does not offer them, to avoid a connection error on the Filters page.';
$messages['hint_sieve_uri'] ='Leave empty to use the same server as the IMAP (tls://server:4190). Fill it in only if the filters are on another server or port, for example tls://sieve.example.com:4190. The IMAP user and password are used.';
// No fixed hint for the passwords: the field placeholder switches by itself between
// "required" (new mailbox) and "leave empty to keep the saved one" (edit).

$messages['password_keep'] = 'Leave empty to keep the saved one.';
$messages['password_required'] = 'Required for a new mailbox.';

$messages['working'] = 'Working...';
$messages['saved'] = 'Mailbox saved.';
$messages['deleted'] = 'Mailbox deleted.';
$messages['confirm_delete'] = 'Delete the mailbox and its saved credentials?';
$messages['session_expired'] = 'The session has expired: reload the page.';
$messages['check_fields'] = 'Check the highlighted fields.';
$messages['too_many_probes'] = 'Too many connection tests: try again in $s seconds.';

$messages['probe_ok'] = 'connection successful';
$messages['probe_connect'] = 'cannot connect to the server';
$messages['probe_tls'] = 'problem with the encrypted connection or the certificate';
$messages['probe_auth'] = 'user or password rejected';
$messages['probe_error'] = 'error';
$messages['probe_sieve_label'] = 'Filters';
$messages['probe_sieve_off'] = 'turned off for this mailbox';

// --- several tabs: the mailbox in use changed elsewhere
$messages['stale_title'] = 'The mailbox in use has changed';
$messages['stale_message'] = 'You switched mailbox in another tab: this page still shows the messages of the previous one and must not be used any more. Reload it to continue.';
$messages['stale_reload'] = 'Reload the page';

// --- sending: sender
$messages['sender_not_active'] = 'The sender must be the address of the mailbox in use ($email): pick the right identity, or switch mailbox from the selector above the folders.';
$messages['sender_of_other'] = 'This sender belongs to an added mailbox: to use it, switch to that mailbox from the selector above the folders.';

// --- mailbox switcher (mail screen)
$messages['switch_title'] = 'Switch mailbox';
$messages['main_label'] = 'Main';
$messages['switch_active'] = 'In use';
$messages['confirm_compose'] = 'There are $n messages being composed: switching mailbox will discard them. Continue?';
$messages['switch_failed'] = 'Cannot switch to the mailbox "$l": $r.';

$messages['err_required'] = 'Required field.';
$messages['err_too_long'] = 'Text too long.';
$messages['err_invalid'] = 'Invalid value.';
$messages['err_duplicate'] = 'An identical mailbox already exists.';
$messages['err_scheme'] = 'Put ssl:// or tls:// before the server.';
$messages['err_format'] = 'Invalid server address.';
$messages['err_host'] = 'Invalid server name.';
$messages['err_port'] = 'Invalid port (1-65535).';
$messages['err_not_allowed'] = 'This server is not among those allowed by the administrator.';
$messages['err_private'] = 'The server is on a private network or a reserved address (localhost, link-local): the administrator does not allow it.';
$messages['err_port_private'] = 'For a server on a private network the port must be a mail port: IMAP 143 or 993, SMTP 25, 465 or 587, filters 4190.';
$messages['err_unresolvable'] = 'The server name cannot be resolved.';
$messages['err_unreadable'] = 'The saved password can no longer be read: enter it again.';
$messages['err_limit'] = 'You have reached the maximum number of mailboxes.';
$messages['err_unknown'] = 'Mailbox not found.';
