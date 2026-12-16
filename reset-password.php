<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$error = '';
$done = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['password_confirm'] ?? '');
    if (strlen($password) < 8) {
        $error = 'New password must be at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $authService = new AuthService($conn);
        if ($authService->resetPasswordWithToken($token, $password)) $done = true;
        else $error = 'This password reset link is invalid or has expired.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Choose New Password | AIraut</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="assets/css/airaut-design-system.css"><link rel="stylesheet" href="assets/css/airaut-experience-v11.css"></head>
<body style="background:#faf9f5;color:#102a43;">
<header class="platform-header"><a href="index.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a></header>
<main style="max-width:600px;margin:50px auto;padding:36px;background:#fffefa;border:1px solid #d9d5cb;">
    <p style="color:#008892;font-size:12px;font-weight:700;letter-spacing:3px;">ACCOUNT RECOVERY</p>
    <h1>Set a new password.</h1>
    <?php if ($done): ?>
        <div style="padding:15px;background:#eef7f6;border-left:3px solid #008892;margin:18px 0;">Your password has been updated successfully.</div>
        <p><a href="student-login.html" style="display:inline-block;padding:14px 22px;background:#102a43;color:#fff;text-decoration:none;font-weight:700;">Sign in now →</a></p>
    <?php elseif (!preg_match('/^[a-f0-9]{64}$/', $token)): ?>
        <div style="padding:15px;background:#fff7f4;border-left:3px solid #b35c4b;color:#7b3f34;margin:18px 0;">Invalid password reset token.</div>
    <?php else: ?>
        <?php if ($error !== ''): ?><div style="padding:15px;background:#fff7f4;border-left:3px solid #b35c4b;color:#7b3f34;margin:18px 0;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <form method="POST" action="reset-password.php" style="margin-top:22px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
            <div style="margin-bottom:18px;"><label for="password" style="display:block;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin-bottom:8px;">New Password (min. 8 characters)</label><input type="password" id="password" name="password" minlength="8" required style="width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit;"></div>
            <div style="margin-bottom:18px;"><label for="password_confirm" style="display:block;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin-bottom:8px;">Confirm Password</label><input type="password" id="password_confirm" name="password_confirm" minlength="8" required style="width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit;"></div>
            <button type="submit" style="width:100%;padding:15px 22px;border:1px solid #102a43;background:#102a43;color:#fff;font-weight:700;cursor:pointer;">Update Password →</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
