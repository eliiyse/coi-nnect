<?php
require_once __DIR__ . '/../../src/messaging.php';
require_login();

$m = row('SELECT * FROM messages WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
$me = chat_me();
if (!$m || empty($m['attachment_file']) || ((int)$m['sender_id'] !== $me && (int)$m['recipient_id'] !== $me)) {
    http_response_code(404);
    exit('File not found.');
}

$path = chat_dir() . basename($m['attachment_file']);
if (!is_file($path)) {
    http_response_code(404);
    exit('File not found.');
}

session_write_close();

$mime = (string)$m['attachment_mime'];
$inline = in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true);
$ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$m['attachment_name']);

header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode((string)$m['attachment_name']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
readfile($path);
