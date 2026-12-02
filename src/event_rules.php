<?php

function event_day(array $ev): string {
    return date('Y-m-d', strtotime($ev['event_date']));
}

function event_recording_block(array $ev): ?string {
    $name = $ev['event_name'] ?? 'This event';
    $day = event_day($ev);
    $today = date('Y-m-d');

    if ($ev['status'] === 'Completed') {
        return 'Recording is closed — "' . $name . '" is already Completed.';
    }
    if ($ev['status'] === 'Upcoming') {
        if ($day > $today) {
            return '"' . $name . '" is scheduled for ' . date('M j, Y', strtotime($day)) . '. Students can register now, but attendance can only be recorded once the event has started on the event day.';
        }
        return '"' . $name . '" is still Upcoming. Students can register now, but attendance can only be recorded once the event is started (Ongoing).';
    }
    if ($ev['status'] !== 'Ongoing') {
        return 'Attendance cannot be recorded for this event (' . $ev['status'] . ').';
    }
    if ($day > $today) {
        return '"' . $name . '" is scheduled for ' . date('M j, Y', strtotime($day)) . '. Attendance can only be recorded on or after the day of the event.';
    }
    return null;
}

function event_status_block(array $ev, string $newStatus, ?string $newDate = null): ?string {
    $name = $ev['event_name'] ?? 'This event';
    $date = ($newDate !== null && $newDate !== '') ? date('Y-m-d', strtotime($newDate)) : event_day($ev);
    $today = date('Y-m-d');

    if ($newStatus === 'Ongoing' && $date > $today) {
        return 'Registration can only be opened on the day of the event (' . date('M j, Y', strtotime($date)) . ').';
    }
    if ($newStatus === 'Completed' && $date > $today) {
        return '"' . $name . '" has not happened yet, so it cannot be marked as Completed.';
    }
    if (!empty($ev['id'])) {
        $recorded = (int)scalar('SELECT COUNT(*) FROM attendance WHERE event_id=?', [(int)$ev['id']]);
        if ($recorded > 0 && $newStatus === 'Upcoming' && ($ev['status'] ?? '') !== 'Upcoming') {
            return 'Attendance has already been recorded for "' . $name . '", so it cannot be moved back to Upcoming.';
        }
        if ($recorded > 0 && $date > $today) {
            return 'Attendance has already been recorded for "' . $name . '", so it cannot be scheduled for a future date.';
        }
    }
    return null;
}

function ensure_event_schema(): bool {
    static $done = false, $ok = false;
    if ($done) return $ok;
    $done = true;
    try {
        $exists = db()->query("SHOW COLUMNS FROM events LIKE 'requires_registration'")->fetch();
        if (!$exists) {
            db()->exec("ALTER TABLE events ADD COLUMN requires_registration TINYINT(1) NOT NULL DEFAULT 0");
            log_activity('System upgrade', 'System', 0, 'Added requires_registration column to events.');
        }
        $ok = true;
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

function event_requires_registration(array $ev): bool {
    return !empty($ev['requires_registration']);
}

function event_registration_block(array $ev, array $stu): ?string {
    if (!event_requires_registration($ev)) return null;
    $status = scalar('SELECT status FROM event_registrations WHERE event_id=? AND student_id=?', [(int)$ev['id'], (int)$stu['id']]);
    if ($status === 'Registered') return null;
    $name = $ev['event_name'] ?? 'This event';
    return trim($stu['first_name'] . ' ' . $stu['last_name']) . ' is not registered. "' . $name . '" requires registration first before attendance can be recorded.';
}