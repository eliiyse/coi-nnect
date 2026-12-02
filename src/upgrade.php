<?php
/* COI-Nnect v1.1 schema auto-upgrade.
   Adds security-question support to the users table the first time it is
   needed, and converts seeded PLAIN: answers to bcrypt. Safe to call on
   every request — returns false if the database user cannot alter the
   table (the calling page then falls back gracefully). */

require_once __DIR__ . '/auth.php';

function normalize_answer(string $a): string { return mb_strtolower(trim($a)); }

function ensure_security_schema(): bool {
    static $done = false, $ok = false;
    if ($done) return $ok;
    $done = true;
    try {
        $exists = db()->query("SHOW COLUMNS FROM users LIKE 'sec_question'")->fetch();
        if (!$exists) {
            db()->exec("ALTER TABLE users
                        ADD COLUMN sec_question VARCHAR(160) NULL AFTER email,
                        ADD COLUMN sec_answer   VARCHAR(255) NULL AFTER sec_question");
            /* Give existing accounts a demo question (answer is auto-hashed below). */
            db()->prepare("UPDATE users SET sec_question = ?, sec_answer = 'PLAIN:College of Informatics'")
               ->execute(['What is the name of your college?']);
            log_activity('System upgrade', 'System', 0, 'Added security-question columns to users.');
        }
        /* Convert any PLAIN: seeded answers to bcrypt (same pattern as demo passwords). */
        foreach (rows("SELECT id, sec_answer FROM users WHERE sec_answer LIKE 'PLAIN:%'") as $r) {
            db()->prepare('UPDATE users SET sec_answer = ? WHERE id = ?')
               ->execute([password_hash(normalize_answer(substr($r['sec_answer'], 6)), PASSWORD_DEFAULT), $r['id']]);
        }
        $ok = true;
    } catch (Throwable $e) {
        $ok = false; /* columns unavailable — callers must degrade gracefully */
    }
    return $ok;
}

function ensure_profile_photo_schema(): bool {
    static $done = false, $ok = false;
    if ($done) return $ok;
    $done = true;
    try {
        $exists = db()->query("SHOW COLUMNS FROM users LIKE 'profile_photo'")->fetch();
        if (!$exists) db()->exec("ALTER TABLE users ADD COLUMN profile_photo VARCHAR(255) NULL AFTER last_name");
        $ok = true;
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}
