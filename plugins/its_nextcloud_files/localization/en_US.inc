<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_files — English labels.
 */

$labels = [];

$labels['from_nextcloud'] = 'From Nextcloud';
// The two immediate save entries name the folder: $dir is the value of
// upload_dir, substituted at runtime.
$labels['save_to_nextcloud'] = 'Save to Nextcloud → $dir';
$labels['root_label'] = 'Nextcloud';

$labels['picker_title_attach'] = 'Attach from Nextcloud';
$labels['picker_title_save'] = 'Save to Nextcloud';
$labels['attach'] = 'Attach';
$labels['save_here'] = 'Save here';
$labels['cancel'] = 'Cancel';


// --- sharing ---
$labels['insert_link'] = 'Insert link';
$labels['share_title'] = 'Nextcloud share link';
$labels['share_password'] = 'Password';
// Asked as a date, not a number of days: it is the form Nextcloud's own UI uses.
$labels['share_expire_date'] = 'Expiry date';
$labels['share_existing_title'] = 'Existing shares';
$labels['share_mode_reuse'] = 'Reuse the existing link and update it with the settings below';
$labels['share_mode_new'] = 'Create a new link, leaving the existing one untouched';
// With several files selected the choice applies to ALL of them, and the text says so.
$labels['share_mode_reuse_multi'] = 'Where a file already has a link, reuse it and update it with the settings below; the others get a new one (applies to every selected file)';
$labels['share_mode_new_multi'] = 'Create a new link for each selected file, leaving the existing ones untouched';
// Selection bar in the picker: the selection spans folders.
$labels['selection_clear'] = 'Clear selection';
$labels['selection_show'] = 'Show list';
$labels['selection_hide'] = 'Hide list';
$labels['selection_remove'] = 'Remove from selection';
$labels['share_allow_edit'] = 'Allow editing the file';
$labels['share_perm_read'] = 'Read only';
$labels['share_perm_edit'] = 'Read and edit';
$labels['share_perm_drop'] = 'Upload only';

$messages = [];

$messages['loading'] = 'Loading...';
$messages['attaching'] = 'Downloading from Nextcloud...';
$messages['saving'] = 'Saving to Nextcloud...';

$messages['empty_folder'] = 'This folder is empty.';

// Saving attachments to Nextcloud.
$labels['save_attachments']      = 'Save attachments to Nextcloud';
$labels['save_all_to_nextcloud'] = 'Save all to Nextcloud → $dir';
$labels['save_choose_folder']    = 'Save to Nextcloud in...';
$labels['choose_attachments']    = 'Attachments to save';
$labels['select_all']            = 'all';
$labels['select_none']           = 'none';
$labels['rename']                = 'rename';
$labels['rename_hint']           = 'Change the name the file is saved under. Without an extension, the attachment\'s one is kept.';
$labels['new_folder']            = 'New folder';
$labels['new_folder_prompt']     = 'Name of the new folder';
$labels['conflict_title']        = 'Files already there';
$labels['conflict_rename']       = 'Keep both';
$labels['conflict_overwrite']    = 'Replace';
$labels['conflict_skip']         = 'Skip';
$messages['saved_many']          = '$n attachments saved to "$dir".';
$messages['saved_many_renamed']  = '$n under a different name, to avoid overwriting.';
$messages['save_some_failed']    = 'Not saved: $names.';
$messages['save_none_selected']  = 'Please choose at least one attachment to save.';
$messages['no_attachments']      = 'This message has no attachments.';
$messages['unnamed_attachment']  = 'unnamed attachment';
$messages['conflict_prompt']     = 'These already exist in "$dir": $names. What do you want to do?';
$messages['folder_created']      = 'Folder "$name" created.';
$messages['folder_missing_fallback'] = 'Folder "$dir" does not exist on Nextcloud: starting from the root.';
$messages['folder_exists']       = 'A folder named "$name" already exists.';
$messages['folder_name_invalid'] = 'Invalid folder name.';

// File picker search.
$labels['search_placeholder']    = 'Search by name...';
$labels['search_scope_current']  = 'only in this folder';
$labels['search_results_home']   = 'Results across Nextcloud';
$labels['search_results_in']     = 'Results in "$dir"';
$labels['search_exit']           = 'back to browsing';
$messages['searching']           = 'Searching...';
$messages['search_no_results']   = 'No file matches your search.';
$messages['search_too_short']    = 'Please type at least $min characters to search.';
$messages['search_truncated']    = 'Only the first results are shown: narrow your search to see the rest.';
$messages['no_selection'] = 'Select at least one file.';
$messages['too_large'] = 'Too large to attach. You will be able to send it as a share link instead.';
$messages['not_writable'] = 'You do not have write permission on this folder.';

$messages['attached_ok'] = 'Attached $n file(s) from Nextcloud.';
$messages['saved_ok'] = '"$name" saved to Nextcloud.';
$messages['saved_renamed'] = 'A file with that name already existed: saved as "$name".';
$messages['save_failed'] = 'Could not save to Nextcloud.';


$messages['compose_expired'] = 'This draft is no longer available. Reload the page and try again.';

// --- sharing ---
$messages['sharing'] = 'Creating the share link...';
$messages['shared_ok'] = 'Inserted $n link(s) into the message.';
$messages['share_files_count'] = '$n files selected.';
$messages['share_files_count_one'] = '1 file selected.';
$messages['selection_count'] = '$n items selected';
$messages['selection_count_one'] = '1 item selected';

$messages['password_optional_hint'] = 'Optional: without one, anyone with the link can open it.';
$messages['password_required_hint'] = 'Required: this Nextcloud instance enforces a password on public links.';
$messages['password_min_hint'] = 'At least $n characters.';

$labels['password_generate'] = 'Generate';
$messages['password_generating'] = 'Generating password...';
$messages['password_generated'] = 'Password generated: give it to whoever receives the link, as it is not added to the message.';
$messages['password_checking'] = 'Checking the password...';
$messages['password_rejected'] = 'Password rejected by the instance: $reason';

$messages['password_rules_hint'] = 'Also: $rules.';
$messages['password_rule_upper_lower'] = 'upper and lower case';
$messages['password_rule_numeric'] = 'at least one digit';
$messages['password_rule_special'] = 'at least one special character';
$messages['password_rule_non_common'] = 'not among the most common passwords';
$messages['password_rule_breached'] = 'not found in breached password lists';

// Expiry as a date.
$messages['expire_suggested_hint'] = 'Prefilled with the Nextcloud default expiry. Clear the field for a link that never expires.';
$messages['expire_current_hint'] = 'This is the existing link\'s current expiry. Change it to update, or clear it to remove the expiry.';
$messages['expire_optional_date_hint'] = 'Optional. Clear the field for a link that never expires.';
$messages['expire_enforced_date_hint'] = 'This Nextcloud instance enforces an expiry, no later than $d.';

// Existing shares.
// Every attribute has its negative form: listing only the positive ones makes
// "no password" indistinguishable from "not reported".
$messages['share_has_password'] = 'password protected';
$messages['share_no_password'] = 'no password';
$messages['share_expires_on'] = 'expires on $d';
$messages['share_no_expiry'] = 'never expires';
$messages['share_allows_edit'] = 'editing allowed';
$messages['share_read_only'] = 'read only';
$messages['share_is_folder'] = 'folder';

// Folders: shareable with a link, not attachable to a message.
$messages['folders_share_only'] = 'Folders can be shared with a link, not attached to the message. '
    . 'Use "Insert link".';
$messages['folders_not_attached'] = '$n folders were not attached: use "Insert link" to share them.';

$messages['share_single_link_only'] = 'This Nextcloud instance allows a single link per file: '
    . 'the existing one is reused and updated with the settings below.';

// Shown with MULTIPLE files selected together, when at least one of them
// already has several active links: there is no per-file control here to pick
// which one to reuse, only the option to add another link for the whole
// selection. With a single file selected, the user instead picks which
// existing link to reuse (see share_mode_reuse).
$messages['share_multiple_existing_hint'] = 'One or more files in this selection already have several active '
    . 'links: from here you can only create a new one for the whole selection. To choose which link to '
    . 'reuse, share files one at a time; to edit or revoke the existing ones, use Nextcloud.';

$messages['share_allow_edit_hint'] = 'Recipients will be able to edit the file, not just download it.';
$messages['share_perm_drop_hint'] = 'Recipients can upload files into the folder and cannot see what is already there. Folders only.';
// Reusing a password-protected link: the password cannot be read, so the sender could not
// give it to the recipient. Without a new password the link is not reused.
$messages['protected_not_reused'] = 'The existing link for "$name" is protected by a password that cannot be read, '
    . 'so it was not reused: a new one was created.';
$messages['share_password_will_change'] = 'reusing it will change the password';
$messages['share_protected_reuse_help'] = 'Links without a password are reused as they are. Password-protected links '
    . 'can be reused, but their password will be changed: enter the new one below.';
$messages['share_reuse_needs_password'] = 'Reusing this link will change its password (the current one cannot be read): '
    . 'enter the new one below, and anyone who already has the link will need it. '
    . 'Or choose "Create a new link".';
$messages['share_reuse_needs_password_no_new'] = 'Reusing this link will change its password (the current one cannot be '
    . 'read): enter the new one below, and anyone who already has the link will need it.';
$messages['perm_note_drop_not_allowed'] = '$name: this Nextcloud instance does not allow upload-only links. The link is read only.';
$messages['perm_note_drop_needs_folder'] = '$name is not a folder: upload-only applies to folders only. The link is read only.';
$messages['perm_note_drop_unknown_type'] = '$name: could not verify whether it is a folder. The link is read only.';

$messages['policy_multiple_links_disabled'] = 'This Nextcloud instance allows a single public link per file, '
    . 'so another one cannot be created.';

$messages['insert_failed'] = 'Could not insert the links into the message. Copy them from here:';
$messages['link_unknown_origin'] = 'The link for "$name" points to a different address than the configured one: '
    . 'the recipient may not be able to open it. Report this to your administrator.';

// Policy violations. Keys match the values returned by SharePolicy::validate().
$messages['policy_links_disabled'] = 'This Nextcloud instance does not allow public links.';
$messages['policy_password_required'] = 'This Nextcloud instance requires a password on public links.';
$messages['policy_password_too_short'] = 'The password is too short for this Nextcloud instance\'s rules.';
$messages['policy_expire_required'] = 'This Nextcloud instance requires an expiry date on public links.';
$messages['policy_expire_too_far'] = 'The expiry you set exceeds the maximum this Nextcloud instance allows.';

// --- large attachment ---
$labels['too_large_title'] = 'Attachment too large';
$labels['upload_and_share'] = 'Upload and share';

$messages['too_large_prompt'] = 'The selection is $size, over the $limit attachment limit. '
    . 'Upload the files to Nextcloud under "$dir" and insert a share link in the message instead?';
$messages['uploading_to_nextcloud'] = 'Uploading to Nextcloud...';
$messages['uploaded_shared_ok'] = 'Uploaded $n file(s) to "$dir" on Nextcloud and inserted the links.';
$messages['uploaded_not_shared'] = 'The files were uploaded to "$dir" on Nextcloud, but the links could not be '
    . 'created. Nothing was lost.';
$messages['upload_failed'] = 'Upload to Nextcloud failed.';
$messages['upload_rejected_by_server'] = 'The web server rejected the file as too large. '
    . 'The server upload limit needs raising.';
$messages['upload_too_large_for_php'] = 'The file exceeds PHP\'s upload limit ($size) and never reached the server. '
    . 'Report this to your administrator.';
