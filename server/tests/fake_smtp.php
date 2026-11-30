<?php
// A one-connection fake SMTP server for mail_test.php.
// Usage: php fake_smtp.php <transcript file> <user> <password>
// Prints its port on the first line of stdout, then serves one client and
// writes what it received to the transcript file as JSON.

[, $out, $user, $password] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
echo (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
fflush(STDOUT);

$conn = stream_socket_accept($server, 10);
$log = ['commands' => [], 'data' => '', 'user' => '', 'password' => '', 'authenticated' => false];
$send = function ($line) use ($conn) {
    fwrite($conn, $line . "\r\n");
};

$send('220 fake ESMTP');
$auth = '';
while ($conn && ($line = fgets($conn)) !== false) {
    $line = rtrim($line, "\r\n");
    if ($auth === 'user') {
        $log['user'] = base64_decode($line);
        $auth = 'password';
        $send('334 UGFzc3dvcmQ6');
        continue;
    }
    if ($auth === 'password') {
        $log['password'] = base64_decode($line);
        $auth = '';
        if ($log['user'] === $user && $log['password'] === $password) {
            $log['authenticated'] = true;
            $send('235 2.7.0 Authentication successful');
        } else {
            $send('535 5.7.8 Authentication failed');
        }
        continue;
    }
    $log['commands'][] = $line;
    $verb = strtoupper(substr($line, 0, 4));
    if ($verb === 'EHLO') {
        $send('250-fake');
        $send('250 AUTH LOGIN');
    } elseif ($line === 'AUTH LOGIN') {
        $auth = 'user';
        $send('334 VXNlcm5hbWU6');
    } elseif ($verb === 'DATA') {
        $send('354 go ahead');
        while (($row = fgets($conn)) !== false && rtrim($row, "\r\n") !== '.') {
            $log['data'] .= $row;
        }
        $send('250 queued');
    } elseif ($verb === 'QUIT') {
        $send('221 bye');
        break;
    } else {
        $send('250 ok');
    }
}
file_put_contents($out, json_encode($log));
