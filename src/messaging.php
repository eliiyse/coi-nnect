<?php
require_once __DIR__ . '/auth.php';

const CHAT_MAX_BODY = 2000;
const CHAT_MAX_FILE = 5242880;
const CHAT_PER_MINUTE = 30;

function chat_dir(): string {
    return __DIR__ . '/../storage/messages/';
}

function chat_file_types(): array {
    $zip = ['application/zip', 'application/octet-stream'];
    return [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf'  => ['application/pdf'],
        'txt'  => ['text/plain'],
        'docx' => array_merge(['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], $zip),
        'xlsx' => array_merge(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], $zip),
        'pptx' => array_merge(['application/vnd.openxmlformats-officedocument.presentationml.presentation'], $zip),
    ];
}

function chat_ensure_schema(): bool {
    if (!empty($_SESSION['_msg_schema'])) return true;
    try {
        db()->exec('CREATE TABLE IF NOT EXISTS messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            sender_id INT UNSIGNED NOT NULL,
            recipient_id INT UNSIGNED NOT NULL,
            body TEXT NULL,
            attachment_name VARCHAR(160) NULL,
            attachment_file VARCHAR(80) NULL,
            attachment_mime VARCHAR(100) NULL,
            attachment_size INT UNSIGNED NULL,
            read_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_msg_recipient (recipient_id, read_at),
            KEY idx_msg_pair (sender_id, recipient_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
    } catch (Throwable $ex) {
        return false;
    }
    $_SESSION['_msg_schema'] = true;
    return true;
}

function chat_me(): int {
    return (int)($_SESSION['user_id'] ?? 0);
}

function chat_is_student(): bool {
    return ($_SESSION['role'] ?? '') === 'student';
}

function chat_user(int $id): ?array {
    return row('SELECT u.id, u.username, u.first_name, u.last_name, u.profile_photo, u.status, r.name role_name, r.label role_label
                FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$id]);
}

function chat_public(array $u): array {
    return [
        'id'       => (int)$u['id'],
        'name'     => full_name($u),
        'role'     => (string)$u['role_label'],
        'initials' => user_initials($u),
        'avatar'   => user_avatar_url($u),
        'active'   => ($u['status'] ?? 'Active') === 'Active',
    ];
}

function chat_pair_ok(?array $other): bool {
    if (!$other || (int)$other['id'] === chat_me()) return false;
    return true;
}

function chat_can_send_to(?array $other): bool {
    return chat_pair_ok($other) && ($other['status'] ?? '') === 'Active';
}

function chat_contacts(string $q = '', int $limit = 40): array {
    $sql = 'SELECT u.id, u.username, u.first_name, u.last_name, u.profile_photo, u.status, r.name role_name, r.label role_label
            FROM users u JOIN roles r ON r.id = u.role_id
            WHERE u.status = \'Active\' AND u.id <> ?';
    $params = [chat_me()];
    foreach (preg_split('/\s+/', trim($q), -1, PREG_SPLIT_NO_EMPTY) as $token) {
        $sql .= ' AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.username LIKE ?)';
        $like = '%' . $token . '%';
        array_push($params, $like, $like, $like);
    }
    $sql .= ' ORDER BY u.first_name, u.last_name LIMIT ' . max(1, min(100, $limit));
    return array_map('chat_public', rows($sql, $params));
}

function chat_format(array $m): array {
    $mime = (string)($m['attachment_mime'] ?? '');
    $out = [
        'id'         => (int)$m['id'],
        'mine'       => (int)$m['sender_id'] === chat_me(),
        'body'       => (string)($m['body'] ?? ''),
        'ts'         => strtotime($m['created_at']),
        'attachment' => null,
    ];
    if (!empty($m['attachment_file'])) {
        $out['attachment'] = [
            'name'  => (string)$m['attachment_name'],
            'size'  => (int)$m['attachment_size'],
            'url'   => u('messages/attachment.php?id=' . (int)$m['id']),
            'image' => strpos($mime, 'image/') === 0,
        ];
    }
    return $out;
}

function chat_unread_count(): int {
    if (!chat_ensure_schema()) return 0;
    try {
        return (int)scalar('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL', [chat_me()]);
    } catch (Throwable $ex) {
        return 0;
    }
}

function chat_threads(): array {
    $me = chat_me();
    $last = rows('SELECT m.* FROM messages m
                  JOIN (SELECT MAX(id) mid FROM messages WHERE sender_id = ? OR recipient_id = ?
                        GROUP BY CASE WHEN sender_id < recipient_id THEN sender_id ELSE recipient_id END,
                                 CASE WHEN sender_id < recipient_id THEN recipient_id ELSE sender_id END) x ON x.mid = m.id
                  ORDER BY m.id DESC LIMIT 100', [$me, $me]);
    if (!$last) return [];

    $unread = [];
    foreach (rows('SELECT sender_id, COUNT(*) c FROM messages WHERE recipient_id = ? AND read_at IS NULL GROUP BY sender_id', [$me]) as $r) {
        $unread[(int)$r['sender_id']] = (int)$r['c'];
    }

    $ids = [];
    foreach ($last as $m) {
        $ids[] = (int)$m['sender_id'] === $me ? (int)$m['recipient_id'] : (int)$m['sender_id'];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $users = [];
    foreach (rows('SELECT u.id, u.username, u.first_name, u.last_name, u.profile_photo, u.status, r.name role_name, r.label role_label
                   FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id IN (' . $marks . ')', $ids) as $u) {
        $users[(int)$u['id']] = $u;
    }

    $out = [];
    foreach ($last as $i => $m) {
        $other = $users[$ids[$i]] ?? null;
        if (!chat_pair_ok($other)) continue;
        $preview = trim((string)$m['body']);
        if ($preview === '' && !empty($m['attachment_file'])) $preview = 'Sent an attachment';
        $out[] = [
            'user'   => chat_public($other),
            'last'   => ['preview' => mb_substr($preview, 0, 90), 'ts' => strtotime($m['created_at']), 'mine' => (int)$m['sender_id'] === $me],
            'unread' => $unread[(int)$other['id']] ?? 0,
        ];
    }
    return $out;
}

function chat_thread(int $with, int $after = 0, int $before = 0, int $limit = 40): array {
    $me = chat_me();
    $pair = '((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))';
    $base = [$me, $with, $with, $me];
    $hasMore = false;

    if ($after > 0) {
        $list = rows('SELECT * FROM messages WHERE ' . $pair . ' AND id > ? ORDER BY id ASC LIMIT 200', array_merge($base, [$after]));
    } else {
        $sql = 'SELECT * FROM messages WHERE ' . $pair . ($before > 0 ? ' AND id < ?' : '') . ' ORDER BY id DESC LIMIT ' . ($limit + 1);
        $list = rows($sql, $before > 0 ? array_merge($base, [$before]) : $base);
        if (count($list) > $limit) {
            $hasMore = true;
            array_pop($list);
        }
        $list = array_reverse($list);
    }

    if ($after > 0 || $before === 0) {
        db()->prepare('UPDATE messages SET read_at = ? WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL')
            ->execute([date('Y-m-d H:i:s'), $me, $with]);
    }

    $seen = (int)scalar('SELECT COALESCE(MAX(id), 0) FROM messages WHERE sender_id = ? AND recipient_id = ? AND read_at IS NOT NULL', [$me, $with]);

    return [
        'messages' => array_map('chat_format', $list),
        'has_more' => $hasMore,
        'seen_id'  => $seen,
    ];
}

function chat_store_upload(array $f): array {
    if ($f['error'] === UPLOAD_ERR_NO_FILE) throw new RuntimeException('No file was selected.');
    if ($f['error'] !== UPLOAD_ERR_OK) {
        $tooBig = in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        throw new RuntimeException($tooBig ? 'The file is too large. The maximum is 5 MB.' : 'The file upload failed. Please try again.');
    }
    if ($f['size'] > CHAT_MAX_FILE) throw new RuntimeException('The file is too large. The maximum is 5 MB.');

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    $types = chat_file_types();
    if (!isset($types[$ext])) throw new RuntimeException('Allowed files: images, PDF, Word, Excel, PowerPoint and text.');

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = (string)finfo_file($finfo, $f['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, $types[$ext], true)) throw new RuntimeException('The file content does not match its extension.');

    $dir = chat_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        file_put_contents($dir . 'index.html', '');
    }

    $stored = date('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . $stored)) throw new RuntimeException('The file could not be saved.');

    $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename($f['name']));
    return [
        'file' => $stored,
        'name' => mb_substr($name !== '' ? $name : 'attachment.' . $ext, 0, 160),
        'mime' => $mime === 'application/octet-stream' || $mime === 'application/zip' ? $types[$ext][0] : $mime,
        'size' => (int)$f['size'],
    ];
}

function chat_send(int $to, string $body, ?array $file): array {
    $other = chat_user($to);
    if (!chat_can_send_to($other)) throw new RuntimeException('You cannot message this person.');

    $body = trim(str_replace("\r\n", "\n", $body));
    if (mb_strlen($body) > CHAT_MAX_BODY) throw new RuntimeException('Your message is too long. The maximum is ' . CHAT_MAX_BODY . ' characters.');
    $hasFile = $file && $file['error'] !== UPLOAD_ERR_NO_FILE;
    if ($body === '' && !$hasFile) throw new RuntimeException('Type a message or attach a file.');

    $me = chat_me();
    $recent = (int)scalar('SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at >= ?', [$me, date('Y-m-d H:i:s', time() - 60)]);
    if ($recent >= CHAT_PER_MINUTE) throw new RuntimeException('You are sending messages too quickly. Please wait a moment.');

    $att = $hasFile ? chat_store_upload($file) : null;
    $alreadyUnread = (int)scalar('SELECT COUNT(*) FROM messages WHERE sender_id = ? AND recipient_id = ? AND read_at IS NULL', [$me, $to]);

    try {
        db()->prepare('INSERT INTO messages (sender_id, recipient_id, body, attachment_name, attachment_file, attachment_mime, attachment_size, created_at)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$me, $to, $body !== '' ? $body : null, $att['name'] ?? null, $att['file'] ?? null, $att['mime'] ?? null, $att['size'] ?? null, date('Y-m-d H:i:s')]);
    } catch (Throwable $ex) {
        if ($att) @unlink(chat_dir() . $att['file']);
        throw new RuntimeException('Your message could not be sent. Please try again.');
    }
    $id = (int)db()->lastInsertId();

    if ($alreadyUnread === 0) {
        $preview = $body !== '' ? mb_substr($body, 0, 120) : 'Sent you an attachment.';
        notify(null, $to, 'New message from ' . full_name(current_user()), $preview, 'bi-chat-dots', 'messages/index.php?with=' . $me);
    }

    return chat_format(row('SELECT * FROM messages WHERE id = ?', [$id]));
}
