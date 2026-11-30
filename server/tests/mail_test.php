<?php
// Checks for the calendar, confirmation email and SMTP code. No framework:
//   php server/tests/mail_test.php      (or: npm run test:php)
// Exits non-zero if any check fails.

require __DIR__ . '/../../public/api/confirmation_lib.php';

$failures = 0;
function check(bool $ok, string $label): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

function event(array $overrides = []): array
{
    return array_merge([
        'id' => 'test-event',
        'name' => 'Test Forum Session',
        'dateLabel' => '1–2 January 2099',
        'location' => 'Test City',
        'venue' => 'Test Venue',
        'sessions' => [['date' => '1 January', 'time' => 'From noon']],
        'startDate' => '2099-01-01',
        'endDate' => '2099-01-02T23:59:59+00:00',
        'calendar' => ['description' => 'A, B; C'],
    ], $overrides);
}

$now = new DateTimeImmutable('2026-01-01T00:00:00Z');
$registrant = ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com'];

echo "Calendar\n";
$ics = build_ics(event(), $now);
check(strpos($ics, "BEGIN:VCALENDAR\r\n") === 0 && substr($ics, -15) === "END:VCALENDAR\r\n", 'well-formed with CRLF endings');
check(strpos($ics, 'UID:test-event@synchroforum.eu') !== false, 'same UID as the website download');
check(strpos($ics, 'DTSTART;VALUE=DATE:20990101') !== false, 'all-day start');
check(strpos($ics, 'DTEND;VALUE=DATE:20990103') !== false, 'all-day end is exclusive');
check(strpos($ics, 'DESCRIPTION:A\\, B\\; C') !== false, 'escapes commas and semicolons');
check(strpos($ics, 'METHOD:PUBLISH') !== false, 'publishes the entry');

$timed = build_ics(event(['calendar' => ['start' => '2099-01-01T09:00:00+01:00', 'end' => '2099-01-01T17:30:00+01:00']]), $now);
check(strpos($timed, 'DTSTART:20990101T080000Z') !== false, 'timed start converted to UTC');
check(strpos($timed, 'DTEND:20990101T163000Z') !== false, 'timed end converted to UTC');

$long = build_ics(event(['calendar' => ['description' => str_repeat('é', 120)]]), $now);
$tooLong = array_filter(explode("\r\n", $long), function ($line) {
    return strlen($line) > 75;
});
check(!$tooLong, 'lines are folded to 75 octets');
check(strpos(str_replace("\r\n ", '', $long), str_repeat('é', 120)) !== false, 'folding does not split characters');
check(build_ics(event(['startDate' => 'soon', 'endDate' => '']), $now) === null, 'no dates, no entry');
check(strpos(google_calendar_url(event()), 'dates=20990101%2F20990103') !== false, 'Google link carries the dates');
check(strpos(outlook_calendar_url(event()), 'startdt=2099-01-01') !== false, 'Outlook link carries the dates');

echo "Confirmation email\n";
$c = build_confirmation(event(['name' => 'Forum <b>"One"</b>', 'emailMessage' => "Line one\nLine two"]), $registrant, $now);
check($c['subject'] === "You're registered: Forum <b>\"One\"</b>", 'subject names the event');
check(strpos($c['html'], '<b>') === false && strpos($c['html'], '&lt;b&gt;') !== false, 'HTML escapes event text');
check(strpos($c['html'], 'Line one<br>Line two') !== false, 'custom message keeps its line break');
check(strpos($c['text'], 'Hello Ada,') !== false, 'greets the registrant');
check(strpos($c['text'], 'Programme: 1 January: From noon') !== false, 'lists the programme');
check($c['ics'] !== null && $c['ics_name'] === 'Forum -b-One-b-.ics', 'attaches a safely named .ics');
$noDates = build_confirmation(event(['startDate' => '', 'endDate' => '']), $registrant, $now);
check($noDates['ics'] === null && strpos($noDates['html'], 'calendar.google.com') === false, 'without dates there is no calendar entry');

echo "MIME message\n";
$mail = [
    'from' => 'events@example.com', 'from_name' => 'SynCHRO Forum', 'to' => 'ada@example.com',
    'subject' => "Hi\r\nBcc: attacker@example.com", 'text' => "Plain\r\n.dot line\r\n", 'html' => '<p>Hi</p>',
    'attachments' => [['name' => 'a b/c.ics', 'type' => 'text/calendar; charset=UTF-8; method=PUBLISH', 'content' => $ics]],
];
$message = build_mime_message($mail);
check(strpos($message, "\r\nBcc:") === false, 'subject cannot inject headers');
check(strpos($message, 'filename="a b_c.ics"') !== false, 'attachment name is sanitised');
check(strpos($message, 'Content-Type: multipart/mixed') !== false, 'multipart with attachment');
check(strpos(build_mime_message(['attachments' => []] + $mail), 'multipart/alternative; boundary') !== false, 'alternative only without attachments');
$unicode = build_mime_message(['subject' => str_repeat('Žluťoučký ', 12)] + $mail);
check(preg_match('/Subject: (=\?UTF-8\?B\?[^?]+\?=\r\n ?)+/', $unicode) === 1, 'non-ASCII subject is encoded in chunks');
check(max(array_map('strlen', explode("\r\n", $unicode))) <= 998, 'no overlong lines');

echo "SMTP delivery (fake local server)\n";
function fake_server(string $user, string $password): array
{
    $transcript = tempnam(sys_get_temp_dir(), 'smtp');
    $process = proc_open([PHP_BINARY, __DIR__ . '/fake_smtp.php', $transcript, $user, $password], [1 => ['pipe', 'w']], $pipes);
    $port = (int) trim((string) fgets($pipes[1]));
    return [$process, $pipes, $port, $transcript];
}
function finish(array $server): array
{
    [$process, $pipes, , $transcript] = $server;
    proc_close($process);
    $log = json_decode((string) file_get_contents($transcript), true) ?: [];
    @unlink($transcript);
    return $log;
}

$server = fake_server('events@example.com', 'secret');
$settings = ['smtp_host' => '127.0.0.1', 'smtp_port' => $server[2], 'smtp_encryption' => 'none',
    'smtp_user' => 'events@example.com', 'smtp_password' => 'secret'];
if ($server[2] === 0) {
    check(false, 'could not start the fake server (is local port binding allowed?)');
} else {
    smtp_deliver($settings, 'events@example.com', 'ada@example.com', $message);
    $log = finish($server);
    check($log['authenticated'] ?? false, 'logs in with the mailbox credentials');
    check(in_array('MAIL FROM:<events@example.com>', $log['commands'] ?? [], true), 'sets the envelope sender');
    check(in_array('RCPT TO:<ada@example.com>', $log['commands'] ?? [], true), 'sets the recipient');
    check(strpos($log['data'] ?? '', 'Subject: Hi Bcc: attacker@example.com') !== false, 'delivers the message');
    preg_match('/filename="a b_c.ics"\r\n\r\n(.+?)\r\n--/s', $log['data'] ?? '', $match);
    check(base64_decode($match[1] ?? '') === $ics, 'the attached .ics arrives intact');
}

$server = fake_server('events@example.com', 'secret');
$bad = ['smtp_password' => 'wrong'] + $settings;
$bad['smtp_port'] = $server[2];
$rejected = false;
try {
    smtp_deliver($bad, 'events@example.com', 'ada@example.com', $message);
} catch (RuntimeException $e) {
    $rejected = true;
}
finish($server);
check($rejected, 'a wrong password is reported as a failure');

$refused = false;
try {
    smtp_deliver(['smtp_host' => '127.0.0.1', 'smtp_port' => 1, 'smtp_encryption' => 'none'] + $settings, 'a@example.com', 'b@example.com', $message);
} catch (RuntimeException $e) {
    $refused = true;
}
check($refused, 'an unreachable server is reported as a failure');

echo "Settings\n";
check(!mail_configured([]), 'not configured without settings');
check(mail_configured(['smtp_host' => 'h', 'smtp_user' => 'u', 'smtp_password' => 'p', 'mail_from' => 'a@example.com']), 'configured with all settings');
check(!mail_configured(['smtp_host' => 'h', 'smtp_user' => 'u', 'smtp_password' => 'p', 'mail_from' => 'nonsense']), 'rejects an invalid sender address');

echo $failures ? "\n{$failures} check(s) failed\n" : "\nAll checks passed\n";
exit($failures ? 1 : 0);
