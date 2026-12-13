<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';

secure_start();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    audit('logout', 'users');
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

header('Location: login.php');
exit;
