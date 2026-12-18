<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Emilio Veronesi, ITServiceNet
/**
 * its_nextcloud_calendar — English labels (fallback locale).
 */

$labels = [];

// iTip message kind.
$labels['kind_request'] = 'Meeting invitation';
$labels['kind_update']  = 'Meeting updated';
$labels['kind_cancel']  = 'Meeting cancelled';
$labels['kind_reply']   = 'Reply to an invitation';
$labels['apply_reply']  = 'Update the attendee status';
$labels['kind_publish'] = 'Event';

// Details.
$labels['event_title']     = 'Title';
$labels['event_when']      = 'When';
$labels['event_where']     = 'Where';
$labels['event_organizer'] = 'Organizer';
$labels['event_attendees'] = 'Attendees';
$labels['all_day']         = 'all day';

// Participation status.
$labels['partstat_accepted']    = 'accepted';
$labels['partstat_declined']    = 'declined';
$labels['partstat_tentative']   = 'tentative';
$labels['partstat_needsaction'] = 'no reply yet';

// Actions.
$labels['accept']            = 'Accept';
$labels['tentative']         = 'Maybe';
$labels['decline']           = 'Decline';
$labels['save_only']         = 'Save to calendar';
$labels['remove']            = 'Remove from calendar';
$labels['choose_calendar']   = 'Calendar';
$labels['do_not_add']        = '— reply without adding —';
$labels['saving']            = 'Saving...';
$labels['loading_calendars'] = 'Loading calendars...';

// Preferences.
$labels['default_calendar']    = 'Default calendar for invitations';
$labels['no_default_calendar'] = '(ask every time)';

// Reply subjects.
$labels['reply_subject_accepted']  = 'Accepted';
$labels['reply_subject_declined']  = 'Declined';
$labels['reply_subject_tentative'] = 'Tentative';

$messages = [];

// Warning about the buttons the organizer's groupware puts in the message body:
// they point at THEIR server and only update their copy of the event.
$messages['organizer_links_warning'] = 'Note: the buttons inside the message lead to the server '
    . 'of whoever invited you and only update their calendar. '
    . 'Use the buttons below to reply and also save the event to yours. '
    . 'If you already used them, you can still add it here: no duplicate will be created.';

$messages['accepted_ok']  = 'Invitation accepted and saved to "$calendar".';
$messages['declined_ok']  = 'Invitation declined and updated in "$calendar".';
$messages['tentative_ok'] = 'Tentative reply saved to "$calendar".';
$messages['stored_ok']    = 'Event saved to "$calendar".';
// Nextcloud delivers its own copy of the invitation to the default calendar:
// when the user picks another one the second copy is avoided, and the user is told.
$messages['adopted_moved']    = 'It was already in "$from" (delivered by Nextcloud): moved here, no duplicate.';
$messages['adopted_replaced'] = 'It was already in "$from" (delivered by Nextcloud): there is now a single copy, here.';
$messages['adopted_kept']     = 'It was already in "$from" (delivered by Nextcloud) and stayed there: it could not be moved, so there is no duplicate.';
$messages['removed']      = 'Event removed from the calendar.';

// Reply received from an attendee (METHOD:REPLY): applied to the organizer's event.
$messages['applying_reply']        = 'Updating the attendee status...';
$messages['reply_applied']         = 'Status updated: $who replied "$status" (event in "$calendar").';
$messages['reply_unchanged']       = 'The status of $who in the event was already "$status".';
$messages['reply_outdated']        = 'A more recent reply from $who was already applied: the status does not change.';
$messages['reply_stale']           = 'This reply refers to an earlier version of the event: it was not applied.';
$messages['reply_occurrence']      = 'The reply is for a single occurrence of a recurring event: it was not applied.';
$messages['reply_not_invited']     = '$who is not among the attendees of the event: the reply was not applied.';
$messages['reply_not_found']       = 'This event was not found in your calendars: the reply was not applied.';
$messages['reply_not_organizer']   = 'You are not the organizer of this event: the reply is not applied.';
$messages['reply_no_uid']          = 'The reply does not say which event it refers to: it is not applied.';
$messages['reply_no_attendee']     ='The reply does not clearly say who is answering, or it is not an acceptance, a refusal or a tentative answer: it is not applied.';
$messages['reply_sender_mismatch'] = 'The sender of the message ($sender) is not the attendee who is replying ($attendee): the reply is not applied.';
$messages['reply_sent']   = 'The reply was sent to the organizer.';
$messages['reply_failed'] = 'WARNING: the reply to the organizer was NOT sent; in their calendar you are still awaiting a response.';

// Declining an invitation that was never accepted creates no event, so the
// calendar does not fill up with meetings the user is not attending.
$messages['answered_without_saving'] = 'Reply recorded without adding the event to the calendar.';
$messages['calendar_required']       = 'Please choose a destination calendar.';

$messages['no_writable_calendar'] = 'No writable calendar available on Nextcloud.';
$messages['calendar_not_found']   = 'The selected calendar is no longer available. Please try again.';
$messages['itip_not_found']       = 'The invitation can no longer be read from this message.';
$messages['invite_superseded']    = 'This invitation is superseded by a newer version: the calendar was left unchanged.';
$messages['invalid_request']      = 'Invalid request.';
$messages['save_failed']          = 'Could not save to the calendar.';

// Body of the replies sent to the organizer.
$messages['reply_body_accepted']  = 'I will attend "$summary".';
$messages['reply_body_declined']  = 'I will not be able to attend "$summary".';
$messages['reply_body_tentative'] = 'I may attend "$summary".';
