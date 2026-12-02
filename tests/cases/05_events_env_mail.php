<?php
$tmp = fn() => tempnam(sys_get_temp_dir(), 'coi');
return [
    'event rules: completed events cannot record attendance' => function () {
        contains('closed', (string)event_recording_block(['event_name' => 'X', 'status' => 'Completed', 'event_date' => date('Y-m-d')]));
    },
    'event rules: ongoing event today allows recording' => function () {
        eq(null, event_recording_block(['event_name' => 'X', 'status' => 'Ongoing', 'event_date' => date('Y-m-d')]));
    },
    'event rules: future ongoing event is blocked' => function () {
        ok(event_recording_block(['event_name' => 'X', 'status' => 'Ongoing', 'event_date' => date('Y-m-d', strtotime('+3 days'))]) !== null);
    },
    'event rules: cannot mark a future event Completed' => function () {
        ok(event_status_block(['event_name' => 'X', 'event_date' => date('Y-m-d', strtotime('+2 days'))], 'Completed') !== null);
        eq(null, event_status_block(['event_name' => 'X', 'event_date' => date('Y-m-d', strtotime('-2 days'))], 'Completed'));
    },
    'event rules: recorded attendance blocks moving back to Upcoming' => function () {
        db()->exec("INSERT INTO attendance (event_id, student_id) VALUES (77, 1)");
        $msg = event_status_block(['id' => 77, 'event_name' => 'X', 'status' => 'Ongoing', 'event_date' => date('Y-m-d')], 'Upcoming');
        contains('already been recorded', (string)$msg);
    },
    '.env loader parses quotes/comments and real env wins' => function () use ($tmp) {
        $f = $tmp();
        file_put_contents($f, "# comment\nFOO_A=plain\nFOO_B=\"quoted value\"\nFOO_C='single'\nFOO_D=with=equals\n\nFOO_REAL=from_file\n");
        putenv('FOO_REAL=from_env');
        // env_load() is idempotent per process, so exercise the parser through a fresh interpreter.
        $code = 'require ' . var_export(ROOT . '/src/env.php', true) . '; env_load(' . var_export($f, true) . ');'
              . 'echo json_encode([env("FOO_A"), env("FOO_B"), env("FOO_C"), env("FOO_D"), env("FOO_REAL"), env("NOPE","dflt")]);';
        $out = shell_exec('FOO_REAL=from_env php -r ' . escapeshellarg($code));
        eq(['plain', 'quoted value', 'single', 'with=equals', 'from_env', 'dflt'], json_decode($out, true));
        unlink($f);
    },
    'env_bool() understands truthy strings' => function () {
        putenv('T_BOOL=yes'); ok(env_bool('T_BOOL'));
        putenv('T_BOOL=0');   ok(!env_bool('T_BOOL'));
        ok(!env_bool('T_UNSET_X'));
        ok(env_bool('T_UNSET_X', true));
    },
    'mail: header injection is neutralised' => function () {
        $raw = mail_build_message('a@x.com', "Evil\r\nBcc: x@y.com", 'b@x.com', "Hi\r\nBcc: z@y.com", '<p>x</p>', 'x');
        $head = explode("\r\n\r\n", $raw)[0];
        not_contains("\r\nBcc:", $head);
        contains('Subject: Hi Bcc: z@y.com', $head);
    },
    'mail: non-ASCII subjects are RFC 2047 encoded' => function () {
        contains('=?UTF-8?B?', mail_encode_header('Verification – Dasmariñas'));
    },
    'mail: SMTP conversation delivers an authenticated message' => function () {
        $out = tempnam(sys_get_temp_dir(), 'smtp');
        $port = 20000 + random_int(0, 9000);
        $proc = proc_open([PHP_BINARY, ROOT . '/tests/support/fake_smtp.php', (string)$port, $out], [], $pipes);
        usleep(400000);
        $sent = smtp_deliver('127.0.0.1', $port, 'none', 'user@x.com', 'pw', 'user@x.com', 'to@x.com',
            mail_build_message('user@x.com', 'App', 'to@x.com', 'Code', '<b>123456</b>', 'Code 123456'));
        proc_close($proc);
        $cap = json_decode(file_get_contents($out), true);
        unlink($out);
        ok(in_array('MAIL FROM:<user@x.com>', $cap['log'], true));
        ok(in_array('RCPT TO:<to@x.com>', $cap['log'], true));
        ok(in_array(base64_encode('user@x.com'), $cap['log'], true), 'AUTH username sent');
        contains('Subject: Code', $cap['data']);
    },
    'mail: unreachable server fails gracefully (returns false, no exception)' => function () {
        // MAIL_PORT 2525 has no listener in the test environment.
        eq(false, send_mail('to@example.com', 'Hello', '<p>x</p>'));
    },
    'mail: invalid recipient is rejected before any network call' => function () {
        eq(false, send_mail('not-an-email', 'Hello', '<p>x</p>'));
    },
];
