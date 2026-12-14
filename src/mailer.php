<?php
/**
 * Outgoing e-mail over SMTP - dependency-free (no PHPMailer / Composer needed).
 *
 * Supports STARTTLS (port 587), implicit TLS (port 465) and plain SMTP (local
 * test servers), with AUTH LOGIN / PLAIN. Configure it in .env (MAIL_*).
 *
 *   send_mail('to@example.com', 'Subject', '<p>HTML body</p>', 'Plain text body');
 */
require_once __DIR__ . '/../config/mail.php';

/** Strip CR/LF so user-influenced values can never inject extra SMTP/MIME headers. */
function mail_clean_header(string $v): string {
    return trim(preg_replace('/[\r\n\0]+/', ' ', $v));
}

function mail_encode_header(string $v): string {
    $v = mail_clean_header($v);
    return preg_match('/[^\x20-\x7E]/', $v) ? '=?UTF-8?B?' . base64_encode($v) . '?=' : $v;
}

/** Build the raw RFC 5322 message (multipart/alternative: text + HTML). */
function mail_build_message(string $from, string $fromName, string $to, string $subject, string $html, string $text): string {
    $boundary = 'b' . bin2hex(random_bytes(12));
    $eol = "\r\n";
    $h  = 'Date: ' . date('r') . $eol;
    $h .= 'From: ' . mail_encode_header($fromName) . ' <' . mail_clean_header($from) . '>' . $eol;
    $h .= 'To: <' . mail_clean_header($to) . '>' . $eol;
    $h .= 'Subject: ' . mail_encode_header($subject) . $eol;
    $h .= 'Message-ID: <' . bin2hex(random_bytes(10)) . '@coi-nnect.local>' . $eol;
    $h .= 'MIME-Version: 1.0' . $eol;
    $h .= 'Content-Type: multipart/alternative; boundary="' . $boundary . '"' . $eol . $eol;

    $part = function (string $type, string $body) use ($boundary, $eol): string {
        return '--' . $boundary . $eol
             . 'Content-Type: ' . $type . '; charset=UTF-8' . $eol
             . 'Content-Transfer-Encoding: base64' . $eol . $eol
             . chunk_split(base64_encode($body), 76, $eol);
    };
    return $h . $part('text/plain', $text) . $part('text/html', $html) . '--' . $boundary . '--' . $eol;
}

/** Read one (possibly multi-line) SMTP reply; returns [code, text]. */
function smtp_read($fp): array {
    $text = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') break;
    }
    return [(int)substr($text, 0, 3), trim($text)];
}

function smtp_cmd($fp, string $cmd, array $okCodes): string {
    fwrite($fp, $cmd . "\r\n");
    [$code, $text] = smtp_read($fp);
    if (!in_array($code, $okCodes, true)) {
        throw new RuntimeException('SMTP error after "' . (str_starts_with($cmd, 'AUTH') || strlen($cmd) > 60 ? substr($cmd, 0, 10) . '...' : $cmd) . '": ' . $text);
    }
    return $text;
}

/** Low-level SMTP delivery. Throws RuntimeException on any failure. */
function smtp_deliver(string $host, int $port, string $secure, string $user, string $pass, string $from, string $to, string $rawMessage, int $timeout = 15): void {
    $secure = strtolower($secure);
    $scheme = $secure === 'ssl' ? 'ssl://' : 'tcp://';
    $fp = @stream_socket_client($scheme . $host . ':' . $port, $errno, $errstr, $timeout);
    if (!$fp) throw new RuntimeException("Cannot connect to SMTP server $host:$port ($errstr)");
    stream_set_timeout($fp, $timeout);
    try {
        [$code, $text] = smtp_read($fp);
        if ($code !== 220) throw new RuntimeException('SMTP greeting failed: ' . $text);
        $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
        smtp_cmd($fp, $ehlo, [250]);
        if ($secure === 'tls') {
            smtp_cmd($fp, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Could not start TLS encryption with the SMTP server.');
            }
            smtp_cmd($fp, $ehlo, [250]);
        }
        if ($user !== '') {
            smtp_cmd($fp, 'AUTH LOGIN', [334]);
            smtp_cmd($fp, base64_encode($user), [334]);
            smtp_cmd($fp, base64_encode($pass), [235]);
        }
        smtp_cmd($fp, 'MAIL FROM:<' . mail_clean_header($from) . '>', [250]);
        smtp_cmd($fp, 'RCPT TO:<' . mail_clean_header($to) . '>', [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);
        // Dot-stuffing: a line starting with "." must be doubled.
        $data = preg_replace('/^\./m', '..', $rawMessage);
        fwrite($fp, $data . "\r\n.\r\n");
        [$code, $text] = smtp_read($fp);
        if ($code !== 250) throw new RuntimeException('Message rejected: ' . $text);
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

function send_mail(string $to, string $subject, string $html, string $text = ''): bool {
    if (MAIL_USERNAME === '' || MAIL_PASSWORD === '') {
        app_log('warning', 'Mail skipped: MAIL_USERNAME / MAIL_PASSWORD are not set in .env');
        return false;
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        app_log('warning', 'Mail skipped: invalid recipient address');
        return false;
    }
    try {
        $raw = mail_build_message(MAIL_USERNAME, MAIL_FROM_NAME, $to, $subject, $html,
                                  $text !== '' ? $text : trim(strip_tags($html)));
        smtp_deliver(MAIL_HOST, MAIL_PORT, MAIL_SECURE, MAIL_USERNAME, str_replace(' ', '', MAIL_PASSWORD), MAIL_USERNAME, $to, $raw);
        return true;
    } catch (Throwable $ex) {
        app_log('error', 'Mail failed: ' . $ex->getMessage());
        return false;
    }
}
