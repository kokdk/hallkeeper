<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/passkey.php';

secure_start();
owner_recovery_apply();
$pk = pk_enabled();

if (isset($_SESSION['uid'])) {
    header('Location: index.php');
    exit;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check(false)) {
        $err = 'The security check was renewed or the session expired. Please try again.';
    } else {
        $identifier = trim((string)($_POST['identifier'] ?? ''));
        $password   = (string)($_POST['password'] ?? '');

        if ($identifier === '' || $password === '') {
            $err = 'Please enter your username / email and password.';
        } elseif (login($identifier, $password)) {
            header('Location: index.php');
            exit;
        } else {
            $err = 'Wrong username or password. Or too many attempts were made (you can try again in 15 minutes).';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <script>
    (function(){
        try {
            var saved = localStorage.getItem('hallkeeper_theme');
            if (!saved) {
                saved = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
            }
            document.documentElement.setAttribute('data-theme', saved);
        } catch(e) {}
    })();
    </script>
    <?= clean_url_js() ?>
    <title>Sign In — HallKeeper</title>
    <?= i18n_js_tag() ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="icon" type="image/svg+xml" href="favicon.svg?v=20g">
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="apple-touch-icon" href="apple-touch-icon.png">
    <meta name="theme-color" content="#4f46e5">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="HallKeeper">
    <link rel="stylesheet" href="style.css?v=<?= file_exists(__DIR__ . '/style.css') ? filemtime(__DIR__ . '/style.css') : '4.1' ?>">
    <script src="app.js?v=<?= file_exists(__DIR__ . '/app.js') ? filemtime(__DIR__ . '/app.js') : '4.1' ?>" defer></script>
    <?php if ($pk): ?><script src="passkey.js?v=<?= file_exists(__DIR__ . '/passkey.js') ? filemtime(__DIR__ . '/passkey.js') : '1' ?>" defer></script><?php endif ?>
</head>
<body style="background-color: var(--bg);">

<div class="login-wrapper">
    <div class="login-card">
        <div class="login-logo"><span class="brand-icon" aria-hidden="true"><?= brand_icon_svg() ?></span></div>
        <h2 class="login-title">Sign In</h2>
        <p class="login-desc">Continue to the Hall Management Panel</p>

        <?php if ($err): ?>
            <div class="alert alert-error" style="text-align: left;">
                <span>⚠️</span>
                <span><?= e(t($err)) ?></span>
            </div>
        <?php endif ?>

        <form method="post" class="login-form" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

            <div class="form-group">
                <label class="form-label" for="identifier">Username or Email</label>
                <input 
                    type="text" 
                    id="identifier" 
                    name="identifier" 
                    class="form-control" 
                    autocomplete="username<?= $pk ? ' webauthn' : '' ?>" 
                    placeholder="admin or email" 
                    required 
                    autofocus
                    value="<?= e($_POST['identifier'] ?? '') ?>"
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="password">Password</label>
                <input 
                    type="password" 
                    id="password" 
                    name="password" 
                    class="form-control" 
                    autocomplete="current-password" 
                    placeholder="Enter your password" 
                    required
                >
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 24px;">
                <a href="index.php" style="font-size: 14px;">← Browse the Site</a>
                <button type="submit" class="btn btn-primary" style="padding: 10px 24px;">
                    Sign In
                </button>
            </div>
        </form>
        <?php if ($pk): ?>
        <div class="pk-login" data-passkey hidden>
            <div class="pk-or">or</div>
            <button type="button" id="pkLogin" class="btn btn-secondary">🔑 Sign in with a passkey</button>
            <div id="pkMsg" class="alert alert-error" hidden></div>
        </div>
        <?php endif ?>
        <?php if (owner_recovery_on()): ?><p class="login-recover"><a href="recover.php">Site owner: recover access</a></p><?php endif ?>
        <p class="login-lang"><?= lang_switcher() ?></p>
    </div>
</div>

</body>
</html>
