<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}

verify_csrf_or_abort();
start_app_session();

$user = current_user();
if ($user) {
    log_audit(db(), (int) $user['id'], 'user', (int) $user['id'], 'logout');
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
}
session_destroy();

set_flash('info', 'You have been signed out.');
redirect('/login.php');
