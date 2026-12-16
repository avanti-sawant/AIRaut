<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

$token = trim((string) ($_GET['token'] ?? ''));
$authService = new AuthService($conn);
$verified = $token !== '' && $authService->verifyEmailToken($token);
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Email Verification | AIraut</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="assets/css/airaut-design-system.css"><link rel="stylesheet" href="assets/css/airaut-experience-v11.css"></head>
<body style="background:#faf9f5;color:#102a43;">
<header class="platform-header"><a href="index.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a></header>
<main style="max-width:640px;margin:60px auto;padding:36px;background:#fffefa;border:1px solid #d9d5cb;">
    <p style="color:#008892;font-size:12px;font-weight:700;letter-spacing:3px;">ACCOUNT VERIFICATION</p>
    <?php if ($verified): ?>
        <h1>Email verified.</h1>
        <p style="color:#526777;line-height:1.6;">Your email address has been verified and your AIraut account is active.</p>
        <p style="margin-top:24px;"><a href="student-login.html" style="display:inline-block;padding:14px 22px;background:#102a43;color:#fff;text-decoration:none;font-weight:700;">Sign in to AIraut →</a></p>
    <?php else: ?>
        <h1>Verification link invalid or expired.</h1>
        <p style="color:#526777;line-height:1.6;">This verification link may have already been used or expired.</p>
        <p style="margin-top:24px;"><a href="student-login.html" style="color:#008892;font-weight:700;">← Return to Sign In</a></p>
    <?php endif; ?>
</main>
</body>
</html>
