<?php
if (($_GET['passive'] ?? '') === '1') {
    define('SESSION_PASSIVE', true);
}
require_once __DIR__ . '/../../src/messaging.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function chat_json(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (empty($_SESSION['user_id'])) {
    chat_json(['ok' => false, 'message' => 'Please sign in again.'], 401);
}

chat_ensure_schema();

$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if (!$isPost) {
    session_write_close();
}

try {
    if ($isPost) {
        if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            chat_json(['ok' => false, 'message' => 'The file is too large. The maximum is 5 MB.'], 413);
        }
        verify_csrf();
        if ($action !== 'send') {
            chat_json(['ok' => false, 'message' => 'Unknown action.'], 400);
        }
        $message = chat_send((int)($_POST['to'] ?? 0), (string)($_POST['body'] ?? ''), $_FILES['file'] ?? null);
        chat_json(['ok' => true, 'message' => $message, 'unread_total' => chat_unread_count()]);
    }

    switch ($action) {
        case 'unread':
            chat_json(['ok' => true, 'unread_total' => chat_unread_count()]);

        case 'threads':
            chat_json(['ok' => true, 'threads' => chat_threads(), 'unread_total' => chat_unread_count()]);

        case 'contacts':
            chat_json(['ok' => true, 'contacts' => chat_contacts(trim((string)($_GET['q'] ?? '')))]);

        case 'thread':
            $with = (int)($_GET['with'] ?? 0);
            $other = chat_user($with);
            if (!chat_pair_ok($other)) {
                chat_json(['ok' => false, 'message' => 'Conversation not found.'], 404);
            }
            $data = chat_thread($with, (int)($_GET['after'] ?? 0), (int)($_GET['before'] ?? 0));
            chat_json(array_merge(['ok' => true, 'user' => chat_public($other), 'can_send' => chat_can_send_to($other), 'unread_total' => chat_unread_count()], $data));

        default:
            chat_json(['ok' => false, 'message' => 'Unknown action.'], 400);
    }
} catch (RuntimeException $ex) {
    chat_json(['ok' => false, 'message' => $ex->getMessage()], 422);
} catch (Throwable $ex) {
    error_log('Messaging error: ' . $ex->getMessage());
    chat_json(['ok' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}
