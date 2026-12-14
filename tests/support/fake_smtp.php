<?php
/** Minimal one-shot SMTP server used by the mailer test. Usage: php fake_smtp.php <port> <outfile> */
[$self, $port, $out] = $argv;
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $err);
if (!$srv) { fwrite(STDERR, $err); exit(1); }
$conn = stream_socket_accept($srv, 20);
$w = fn($s) => fwrite($conn, $s . "\r\n");
$w('220 fake ESMTP');
$log = []; $data = ''; $inData = false;
while (($line = fgets($conn)) !== false) {
    $line = rtrim($line, "\r\n");
    if ($inData) {
        if ($line === '.') { $inData = false; $w('250 queued'); continue; }
        $data .= $line . "\n"; continue;
    }
    $log[] = $line;
    $cmd = strtoupper(substr($line, 0, 4));
    if ($cmd === 'EHLO') $w('250 fake');
    elseif ($line === 'AUTH LOGIN') { $auth = 1; $w('334 VXNlcm5hbWU6'); }
    elseif (($auth ?? 0) === 1) { $auth = 2; $w('334 UGFzc3dvcmQ6'); }
    elseif (($auth ?? 0) === 2) { $auth = 3; $w('235 ok'); }
    elseif ($cmd === 'MAIL' || $cmd === 'RCPT') $w('250 ok');
    elseif ($cmd === 'DATA') { $w('354 go'); $inData = true; }
    elseif ($cmd === 'QUIT') { $w('221 bye'); break; }
    else $w('500 ?');
}
file_put_contents($out, json_encode(['log' => $log, 'data' => $data]));
