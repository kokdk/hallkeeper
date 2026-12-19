<?php
declare(strict_types=1);

// The owner's way back in without the hosting account: recovery code (made on the Permissions page) and a new password.
// With an owner_recovery line in config.php the setup_key from the same file works here too. A plain 404 when neither exists.
require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
owner_recovery_apply();
if (isset($_SESSION['uid']) || !owner_recovery_on()) not_found();

$err = $newCode = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass = (string)($_POST['password'] ?? '');
    if (!csrf_check(false)) $err = 'The security check was renewed or the session expired. Please try again.';
    elseif (strlen($pass) < 5) $err = 'The new password must be at least 5 characters.';
    elseif (strcasecmp($pass, STARTER_LOGIN) === 0) $err = 'The new password must differ from the starter password and the old one.';
    elseif ($pass !== (string)($_POST['password2'] ?? '')) $err = 'The new passwords you entered do not match.';
    else [$err, $newCode] = owner_recover((string)($_POST['code'] ?? ''), $pass);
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
    <title>Recover access — HallKeeper</title>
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
</head>
<body style="background-color: var(--bg);">

<div class="login-wrapper">
    <div class="login-card">
        <div class="login-logo"><span class="brand-icon" aria-hidden="true"><?= brand_icon_svg() ?></span></div>
        <h2 class="login-title">Recover access</h2>
        <p class="login-desc">For the site owner only</p>

        <?php if ($err): ?>
            <div class="alert alert-error" style="text-align: left;"><span>⚠️</span><span><?= e(t($err)) ?></span></div>
        <?php endif ?>

        <?php if ($newCode !== ''): ?>
        <div class="alert alert-success" style="text-align: left;">Your password was changed and you are signed in as the owner.</div>
    <?php recovery_code_box($newCode) ?>
        <?php if (owner_recovery_line() !== 0): ?><div class="alert alert-error" style="text-align: left;">Now remove the owner_recovery line from config.php.</div><?php endif ?>
        <a class="btn btn-primary" href="index.php">Continue</a>
        <?php else: ?>
        <form method="post" class="login-form" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <div class="form-group">
                <label class="form-label" for="code">Recovery code</label>
                <input type="text" id="code" name="code" class="form-control" autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus>
            </div>
            <div class="form-group">
                <label class="form-label" for="password">New password</label>
                <input type="password" id="password" name="password" class="form-control" autocomplete="new-password" minlength="5" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="password2">New password again</label>
                <input type="password" id="password2" name="password2" class="form-control" autocomplete="new-password" minlength="5" required>
            </div>
            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 24px;">
                <a href="login.php" style="font-size: 14px;">← Sign In</a>
                <button type="submit" class="btn btn-primary">Recover</button>
            </div>
        </form>
        <?php endif ?>
        <p class="login-lang"><?= lang_switcher() ?></p>
    </div>
</div>

</body>
</html>
