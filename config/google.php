<?php
/** Google OAuth client. Credentials come from .env (GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET). */
require_once __DIR__ . '/../src/env.php';

return [
    'client_id'     => getenv('GOOGLE_CLIENT_ID'),
    'client_secret' => getenv('GOOGLE_CLIENT_SECRET'),
];
