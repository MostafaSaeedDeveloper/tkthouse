<?php

return [
    'check_in' => 'Check-in', 'check_in_button' => 'Check In', 'check_out_button' => 'Check Out',
    // "Check-out" is an administrative reset of the previous check-in, NOT a departure.
    'reset' => 'Check-out (Reset)', 'status_update' => 'Status Updated',
    'confirm_title' => 'Reset Previous Check-in?',
    'confirm_text' => 'This will clear the current Check-in status so the ticket can be checked in again. The previous entry will remain in the history. Please confirm the ticket is eligible for another entry.',
    'confirm_cancel' => 'Cancel', 'confirm_ok' => 'Confirm Check-out',
    'state' => ['ready' => 'Ready for Check-in', 'inside' => 'Already Checked In', 'canceled' => 'Entry Denied'],
    'validity' => 'Validity', 'valid' => 'Valid', 'invalid' => 'Canceled / Refunded',
    'last_check_in' => 'Last Check-in', 'last_reset' => 'Last Check-out (Reset)', 'total_check_ins' => 'Total Check-ins',
    'previous_check_in' => 'Previous Check-in', 'check_in_by' => 'by',
    'entry_history' => 'Entry History', 'no_history' => 'No entry history yet',
    'reset_ok' => 'Check-in cleared. The ticket is ready for Check-in.', 'not_inside' => 'This ticket is not checked in — nothing to reset.',
    'already_checked_in' => 'ALREADY CHECKED IN', 'canceled_denied' => 'ENTRY DENIED — this ticket is canceled and cannot be checked in.',
];
