<?php
// The confirmation email sent after someone registers to attend: event
// details, links to add it to a calendar, and the .ics file attached.

require_once __DIR__ . '/events_lib.php';
require_once __DIR__ . '/calendar_lib.php';
require_once __DIR__ . '/mail_lib.php';

const CONFIRMATION_SUBJECT = "You're registered: %s";
const CONFIRMATION_GREETING = 'Hello %s,';
const CONFIRMATION_INTRO = 'Thank you for registering for %s. Your place is confirmed.';
const CONFIRMATION_DATE_LABEL = 'Date';
const CONFIRMATION_VENUE_LABEL = 'Venue';
const CONFIRMATION_PROGRAMME_LABEL = 'Programme';
const CONFIRMATION_CALENDAR_INTRO = 'A calendar entry is attached to this email. You can also add the event to your calendar here:';
const CONFIRMATION_GOOGLE_LABEL = 'Google Calendar';
const CONFIRMATION_OUTLOOK_LABEL = 'Outlook';
const CONFIRMATION_CONTACT = 'If you have any questions, just reply to this email.';
const CONFIRMATION_SIGN_OFF = 'The SynCHRO team';

function h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Venue and place on one line, e.g. "Example Conference Centre, Example City".
function confirmation_venue(array $event): string
{
    return implode(', ', array_filter([(string) ($event['venue'] ?? ''), (string) ($event['location'] ?? '')], 'strlen'));
}

// The "Programme" lines, e.g. "1 January: From noon".
function confirmation_sessions(array $event): array
{
    $lines = [];
    foreach (($event['sessions'] ?? []) as $session) {
        $date = is_array($session) ? trim((string) ($session['date'] ?? '')) : '';
        $time = is_array($session) ? trim((string) ($session['time'] ?? '')) : '';
        if ($date !== '' || $time !== '') {
            $lines[] = $date !== '' && $time !== '' ? "{$date}: {$time}" : $date . $time;
        }
    }
    return $lines;
}

// Subject, plain-text and HTML bodies and the .ics for a registrant.
// Pure: nothing is sent here.
function build_confirmation(array $event, array $values, ?DateTimeImmutable $now = null): array
{
    $name = (string) $event['name'];
    $intro = sprintf(CONFIRMATION_INTRO, $name);
    $greeting = sprintf(CONFIRMATION_GREETING, (string) $values['first_name']);
    // Private to the server: events.json can set emailMessage; otherwise reuse the on-screen message.
    $note = trim((string) ($event['emailMessage'] ?? $event['successMessage'] ?? ''));

    $details = [];
    if (!empty($event['dateLabel'])) {
        $details[CONFIRMATION_DATE_LABEL] = [(string) $event['dateLabel']];
    }
    if (confirmation_venue($event) !== '') {
        $details[CONFIRMATION_VENUE_LABEL] = [confirmation_venue($event)];
    }
    if (confirmation_sessions($event)) {
        $details[CONFIRMATION_PROGRAMME_LABEL] = confirmation_sessions($event);
    }
    $detailsNote = trim((string) ($event['detailsNote'] ?? ''));

    $google = google_calendar_url($event);
    $outlook = outlook_calendar_url($event);
    $ics = build_ics($event, $now);

    // Plain text
    $text = [$greeting, '', $intro, ''];
    foreach ($details as $label => $lines) {
        $text[] = $label . ': ' . implode('; ', $lines);
    }
    if ($details) {
        $text[] = '';
    }
    foreach (array_filter([$note, $detailsNote], 'strlen') as $paragraph) {
        array_push($text, $paragraph, '');
    }
    if ($ics !== null) {
        array_push($text, CONFIRMATION_CALENDAR_INTRO, CONFIRMATION_GOOGLE_LABEL . ': ' . $google, CONFIRMATION_OUTLOOK_LABEL . ': ' . $outlook, '');
    }
    array_push($text, CONFIRMATION_CONTACT, '', CONFIRMATION_SIGN_OFF);

    // HTML
    $p = 'margin:0 0 16px;';
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#1a1a2e;max-width:560px">'
        . "<p style=\"{$p}\">" . h($greeting) . '</p>'
        . "<p style=\"{$p}\">" . h($intro) . '</p>';
    if ($details) {
        $html .= "<p style=\"{$p}\">";
        foreach ($details as $label => $lines) {
            $html .= '<strong>' . h($label) . ':</strong> ' . implode('<br>', array_map('h', $lines)) . '<br>';
        }
        $html .= '</p>';
    }
    foreach (array_filter([$note, $detailsNote], 'strlen') as $paragraph) {
        $html .= "<p style=\"{$p}\">" . str_replace(["\r\n", "\n"], '<br>', h($paragraph)) . '</p>';
    }
    if ($ics !== null) {
        $html .= "<p style=\"{$p}\">" . h(CONFIRMATION_CALENDAR_INTRO) . '<br>'
            . '<a href="' . h($google) . '">' . h(CONFIRMATION_GOOGLE_LABEL) . '</a> &middot; '
            . '<a href="' . h($outlook) . '">' . h(CONFIRMATION_OUTLOOK_LABEL) . '</a></p>';
    }
    $html .= "<p style=\"{$p}\">" . h(CONFIRMATION_CONTACT) . '</p>'
        . '<p style="margin:0">' . h(CONFIRMATION_SIGN_OFF) . '</p></div>';

    $title = calendar_entry($event)['title'] ?? $name;
    $fileName = trim(preg_replace('/[\\\\\/:*?"<>|]+/', '-', $title) ?? '') ?: $event['id'];

    return [
        'subject' => sprintf(CONFIRMATION_SUBJECT, $name),
        'text' => implode("\r\n", $text) . "\r\n",
        'html' => $html,
        'ics' => $ics,
        'ics_name' => $fileName . '.ics',
    ];
}

// Emails the confirmation to a registrant. Returns whether it was sent. It
// never throws: a registration must succeed even when the mail server is down.
function send_confirmation_email(array $event, array $values): bool
{
    $settings = mail_settings();
    if (!mail_configured($settings)) {
        return false;
    }
    try {
        $confirmation = build_confirmation($event, $values);
        $attachments = $confirmation['ics'] === null ? [] : [[
            'name' => $confirmation['ics_name'],
            'type' => 'text/calendar; charset=UTF-8; method=PUBLISH',
            'content' => $confirmation['ics'],
        ]];
        $message = build_mime_message([
            'from' => $settings['mail_from'],
            'from_name' => (string) ($settings['mail_from_name'] ?? ''),
            'to' => $values['email'],
            'subject' => $confirmation['subject'],
            'text' => $confirmation['text'],
            'html' => $confirmation['html'],
            'attachments' => $attachments,
        ]);
        smtp_deliver($settings, $settings['mail_from'], $values['email'], $message);
        return true;
    } catch (Throwable $e) {
        // No registrant details in the log, only what went wrong.
        error_log('SynCHRO confirmation email not sent: ' . $e->getMessage());
        return false;
    }
}
