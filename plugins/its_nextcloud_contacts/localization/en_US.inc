<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_contacts — English labels (fallback locale).
 */

$labels = [];

$labels['sourcename'] = 'Nextcloud contacts';

$messages = [];

// --- Writing ---------------------------------------------------------------
// Contacts can be created and edited from Roundcube too, but not in every
// address book: Nextcloud decides which ones are writable, through their ACLs.
// These messages say what to do, not just what failed.

$messages['no_writable_book'] = 'There is no Nextcloud address book to write to: the ones you see '
    . 'are shared read-only. Create an address book of your own in Nextcloud, or ask whoever shared '
    . 'them for write permission.';

$messages['book_readonly'] = 'The address book "$book" is shared read-only: edit its contacts in '
    . 'Nextcloud, or use an address book of your own.';

// The two address books below are generated and managed by Nextcloud itself:
// they are always read-only for everyone, not just for this user. Using the
// same message as a shared book would send the user to ask for a permission
// that does not exist.
$messages['book_readonly_accounts'] = 'The address book "$book" is Nextcloud\'s own automatic '
    . 'directory of its user accounts: Nextcloud generates and maintains it, you cannot write to it '
    . 'either here or in Nextcloud. Pick an address book of your own to add someone.';

$messages['book_readonly_recent'] = 'The address book "$book" is generated automatically by '
    . 'Nextcloud from recently used contacts: you cannot write to it either here or in Nextcloud. '
    . 'Move the contact into an address book of your own to keep it.';

$messages['contact_gone'] = 'The contact is no longer in this address book: it may have been '
    . 'deleted, or moved elsewhere (even from here, in an earlier attempt). Reload the list.';

$messages['groups_in_nextcloud'] = 'Groups here are your Nextcloud address books: create, rename '
    . 'and delete them in Nextcloud.';

// Moving a contact between two of your own address books (by dragging it)
// works: see NextcloudAddressBook::add_to_group(). Only the failure cases here.
$messages['move_conflict'] = 'The destination address book already has a contact with the same '
    . 'file name: the move was not done. Try again, or move it from Nextcloud.';

$messages['remove_is_delete'] = 'A contact belongs to one address book only, so removing it from '
    . 'there means deleting it. Use Delete if that is what you want.';

// Label of the field that picks the target address book: it shows up in the
// contact form, where the source selector cannot reach.
$labels['nc_book'] = 'Nextcloud address book';

$messages['cache_stale'] = 'The local copy of your contacts was in an older format and has been '
    . 'refreshed: try saving again.';

// --- Add to contacts from a message ----------------------------------------


$messages['added_to_book'] = 'Contact added to "$book".';
$messages['adding_contact'] = 'Adding the contact...';
$messages['book_gone'] = 'The chosen address book is no longer writable: reload the page.';

$messages['already_in_book'] = 'This contact is already in the "$book" address book.';

// If the sender address does not arrive, say so: a command that does nothing
// without explaining why is indistinguishable from a fault.
$messages['no_sender'] = 'Could not read the sender address: please try again.';

$labels['where_to_save'] = 'Which address book should this contact go to?';
$labels['personal_book'] = 'Roundcube personal address book';
