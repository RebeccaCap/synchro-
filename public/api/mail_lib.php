<?php
// Sending email through an SMTP mailbox, with no dependencies: builds a
// multipart MIME message and delivers it over a TLS connection.
//
// Settings come from synchro-private/config.php (see server/config.sample.php):
// smtp_host, smtp_port, smtp_user, smtp_password, mail_from, mail_from_name.

const SMTP_TIMEOUT_SECONDS = 10;

// ---------------------------------------------------------------------------
// Settings

// The mail settings, or [] when config.php is missing. Unlike config(), this
// never ends the request: a registration is already saved by the time we mail.
function mail_settings(): array
{
    $file = private_dir() . '/config.php';
    if (!is_file($file)) {
        return [];
    }
    $config = @include $file;
    return is_array($config) ? $config : [];
}

function mail_configured(array $settings): bool
{
    foreach (['smtp_host', 'smtp_user', 'smtp_password', 'mail_from'] as $key) {
        if (!is_string($settings[$key] ?? null) || trim($settings[$key]) === '') {
            return false;
        }
    }
    return filter_var($settings['mail_from'], FILTER_VALIDATE_EMAIL) !== false;
}

// ---------------------------------------------------------------------------
// Building the message

function mail_base64(string $bytes): string
{
    return chunk_split(base64_encode($bytes), 76, "\r\n");
}

// A header value that is safe to send: no line breaks, and RFC 2047 encoded
// (in chunks, at character boundaries) when it is not plain ASCII.
function mime_header_text(string $text): string
{
    $text = trim(preg_replace('/[\r\n]+/', ' ', $text) ?? '');
    if (preg_match('/^[\x20-\x7E]*$/', $text)) {
        return $text;
    }
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
    $words = [];
    $chunk = '';
    foreach ($chars as $char) {
        if (strlen($chunk) + strlen($char) > 42) {
            $words[] = $chunk;
            $chunk = '';
        }
        $chunk .= $char;
    }
    $words[] = $chunk;
    return implode("\r\n ", array_map(function ($word) {
        return '=?UTF-8?B?' . base64_encode($word) . '?=';
    }, $words));
}

function mime_address(string $address, string $name = ''): string
{
    $address = preg_replace('/[\r\n<>]+/', '', $address) ?? '';
    $name = trim(preg_replace('/[\r\n]+/', ' ', $name) ?? '');
    if ($name === '') {
        return $address;
    }
    if (preg_match('/^[\x20-\x7E]*$/', $name)) {
        $display = '"' . addcslashes($name, '"\\') . '"';
    } else {
        $display = mime_header_text($name);
    }
    return $display . ' <' . $address . '>';
}

function mail_domain(string $address): string
{
    $domain = substr(strrchr($address, '@') ?: '@localhost', 1);
    return preg_match('/^[A-Za-z0-9.-]+$/', $domain) ? $domain : 'localhost';
}

function mail_boundary(): string
{
    return '=_synchro_' . bin2hex(random_bytes(12));
}

// Builds the full message (headers and body). $mail keys: from, from_name,
// to, reply_to (optional), subject, text, html and attachments, a list of
// ['name' => ..., 'type' => ..., 'content' => ...].
function build_mime_message(array $mail, ?int $now = null): string
{
    $domain = mail_domain($mail['from']);
    $alternative = mail_boundary();
    $headers = [
        'Date: ' . gmdate('D, d M Y H:i:s', $now ?? time()) . ' +0000',
        'From: ' . mime_address($mail['from'], $mail['from_name'] ?? ''),
        'To: ' . mime_address($mail['to']),
        'Reply-To: ' . mime_address($mail['reply_to'] ?? $mail['from']),
        'Subject: ' . mime_header_text($mail['subject']),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Auto-Submitted: auto-generated',
    ];

    $body = "--{$alternative}\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . mail_base64($mail['text'])
        . "--{$alternative}\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . mail_base64($mail['html'])
        . "--{$alternative}--\r\n";

    $attachments = $mail['attachments'] ?? [];
    if (!$attachments) {
        $headers[] = "Content-Type: multipart/alternative; boundary=\"{$alternative}\"";
        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    $mixed = mail_boundary();
    $headers[] = "Content-Type: multipart/mixed; boundary=\"{$mixed}\"";
    $parts = "--{$mixed}\r\nContent-Type: multipart/alternative; boundary=\"{$alternative}\"\r\n\r\n{$body}";
    foreach ($attachments as $attachment) {
        $fileName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $attachment['name']);
        $parts .= "--{$mixed}\r\n"
            . "Content-Type: {$attachment['type']}; name=\"{$fileName}\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"{$fileName}\"\r\n\r\n"
            . mail_base64($attachment['content']);
    }
    $parts .= "--{$mixed}--\r\n";
    return implode("\r\n", $headers) . "\r\n\r\n" . $parts;
}

// ---------------------------------------------------------------------------
// Delivery

// Reads one (possibly multi-line) SMTP reply. Returns [code, text].
function smtp_read($socket): array
{
    $text = '';
    do {
        $line = fgets($socket, 1024);
        if ($line === false) {
            throw new RuntimeException('The mail server stopped responding.');
        }
        $text .= $line;
    } while (strlen($line) >= 4 && $line[3] === '-');
    return [(int) substr($text, 0, 3), trim($text)];
}

function smtp_expect($socket, array $codes): string
{
    [$code, $text] = smtp_read($socket);
    if (!in_array($code, $codes, true)) {
        throw new RuntimeException('Unexpected reply from the mail server: ' . $text);
    }
    return $text;
}

function smtp_command($socket, string $command, array $codes): string
{
    fwrite($socket, $command . "\r\n");
    return smtp_expect($socket, $codes);
}

// Sends $message (from build_mime_message) through the configured mailbox.
// Port 465 uses TLS from the start, anything else upgrades with STARTTLS;
// 'smtp_encryption' => 'none' (for tests only) skips TLS. Throws
// RuntimeException on any failure.
function smtp_deliver(array $settings, string $from, string $to, string $message): void
{
    $host = (string) $settings['smtp_host'];
    $port = (int) ($settings['smtp_port'] ?? 465);
    $mode = (string) ($settings['smtp_encryption'] ?? ($port === 465 ? 'ssl' : 'tls'));

    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
    ]]);
    $socket = @stream_socket_client(
        ($mode === 'ssl' ? 'ssl' : 'tcp') . "://{$host}:{$port}",
        $errno,
        $errstr,
        SMTP_TIMEOUT_SECONDS,
        STREAM_CLIENT_CONNECT,
        $context
    );
    if (!$socket) {
        throw new RuntimeException("Could not connect to the mail server ({$errstr}).");
    }
    stream_set_timeout($socket, SMTP_TIMEOUT_SECONDS);

    try {
        $hello = 'EHLO ' . mail_domain($from);
        smtp_expect($socket, [220]);
        smtp_command($socket, $hello, [250]);
        if ($mode === 'tls') {
            smtp_command($socket, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Could not start a secure connection to the mail server.');
            }
            smtp_command($socket, $hello, [250]);
        }
        smtp_command($socket, 'AUTH LOGIN', [334]);
        smtp_command($socket, base64_encode((string) $settings['smtp_user']), [334]);
        smtp_command($socket, base64_encode((string) $settings['smtp_password']), [235]);
        smtp_command($socket, 'MAIL FROM:<' . $from . '>', [250]);
        smtp_command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_command($socket, 'DATA', [354]);
        // Dot-stuff lines that start with ".", and end the data with a lone ".".
        $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $message));
        fwrite($socket, str_replace("\n", "\r\n", rtrim($data, "\n")) . "\r\n.\r\n");
        smtp_expect($socket, [250]);
        @fwrite($socket, "QUIT\r\n");
    } finally {
        fclose($socket);
    }
}
