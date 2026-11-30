<?php
// Calendar entries for an event: the .ics file and the Google/Outlook links.
// A PHP counterpart of src/components/form/calendar.js, so the confirmation
// email carries the same entry (and the same UID) as the website's download.
//
// By default the entry is all-day, covering startDate..endDate. If
// event.calendar.start / .end are ISO date-times (with offset) it is timed.

const ICS_MAX_LINE_OCTETS = 75;

// Normalised entry, or null when the event has no usable dates.
function calendar_entry(array $event): ?array
{
    $cfg = is_array($event['calendar'] ?? null) ? $event['calendar'] : [];
    $base = [
        'title' => (string) (($cfg['title'] ?? '') ?: ($event['name'] ?? '')),
        'description' => (string) ($cfg['description'] ?? ''),
        'location' => (string) (($cfg['location'] ?? '') ?: ($event['location'] ?? '')),
    ];
    $utc = new DateTimeZone('UTC');

    if (!empty($cfg['start']) && !empty($cfg['end'])) {
        try {
            return $base + [
                'all_day' => false,
                'start' => (new DateTimeImmutable((string) $cfg['start']))->setTimezone($utc),
                'end' => (new DateTimeImmutable((string) $cfg['end']))->setTimezone($utc),
            ];
        } catch (Exception $e) {
            // Fall through to the all-day dates.
        }
    }

    $first = substr((string) ($event['startDate'] ?? ''), 0, 10);
    $last = substr((string) (($event['endDate'] ?? '') ?: ($event['startDate'] ?? '')), 0, 10);
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $first, $utc);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $last, $utc);
    if (!$start || !$end) {
        return null;
    }
    // An all-day DTEND is exclusive.
    return $base + ['all_day' => true, 'start' => $start, 'end' => $end->modify('+1 day')];
}

function calendar_range(array $entry): array
{
    $format = $entry['all_day'] ? 'Ymd' : 'Ymd\THis\Z';
    return [$entry['start']->format($format), $entry['end']->format($format)];
}

function google_calendar_url(array $event): ?string
{
    $entry = calendar_entry($event);
    if (!$entry) {
        return null;
    }
    [$start, $end] = calendar_range($entry);
    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action' => 'TEMPLATE',
        'text' => $entry['title'],
        'dates' => $start . '/' . $end,
        'details' => $entry['description'],
        'location' => $entry['location'],
    ]);
}

function outlook_calendar_url(array $event): ?string
{
    $entry = calendar_entry($event);
    if (!$entry) {
        return null;
    }
    $format = $entry['all_day'] ? 'Y-m-d' : 'Y-m-d\TH:i:s.000\Z';
    return 'https://outlook.live.com/calendar/0/deeplink/compose?' . http_build_query([
        'path' => '/calendar/action/compose',
        'rru' => 'addevent',
        'subject' => $entry['title'],
        'body' => $entry['description'],
        'location' => $entry['location'],
        'allday' => $entry['all_day'] ? 'true' : 'false',
        'startdt' => $entry['start']->format($format),
        'enddt' => $entry['end']->format($format),
    ]);
}

function ics_escape(string $text): string
{
    return str_replace(["\r\n", "\r", "\n"], '\n', str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], $text));
}

// Folds a content line to at most 75 octets per physical line (RFC 5545 3.1),
// never splitting a multi-byte character.
function ics_fold(string $line): string
{
    $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) {
        return $line;
    }
    $out = '';
    $length = 0;
    foreach ($chars as $char) {
        $size = strlen($char);
        if ($length + $size > ICS_MAX_LINE_OCTETS) {
            $out .= "\r\n ";
            $length = 1;
        }
        $out .= $char;
        $length += $size;
    }
    return $out;
}

// iCalendar text for the event with CRLF line endings, or null without dates.
function build_ics(array $event, ?DateTimeImmutable $now = null): ?string
{
    $entry = calendar_entry($event);
    if (!$entry) {
        return null;
    }
    $now = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    [$start, $end] = calendar_range($entry);
    $dateProp = $entry['all_day'] ? ';VALUE=DATE' : '';
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//SynCHRO//Event registration//EN',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:' . $event['id'] . '@synchroforum.eu',
        'DTSTAMP:' . $now->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z'),
        "DTSTART{$dateProp}:{$start}",
        "DTEND{$dateProp}:{$end}",
        'SUMMARY:' . ics_escape($entry['title']),
    ];
    if ($entry['description'] !== '') {
        $lines[] = 'DESCRIPTION:' . ics_escape($entry['description']);
    }
    if ($entry['location'] !== '') {
        $lines[] = 'LOCATION:' . ics_escape($entry['location']);
    }
    $lines[] = 'END:VEVENT';
    $lines[] = 'END:VCALENDAR';
    return implode("\r\n", array_map('ics_fold', $lines)) . "\r\n";
}
