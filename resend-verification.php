<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

$prefillEmail = strtolower(trim((string) ($_GET['email'] ?? $_POST['email'] ?? '')));
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $ip = airaut_client_ip();
    $limiter = new RateLimiter($conn);

    if ($limiter->isBlocked($prefillEmail ?: $ip, $ip, 'resend_verify', 3, 15)) {
        $error = 'Too many verification requests. Please wait 15 minutes before trying again.';
    } elseif (!filter_var($prefillEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        $limiter->record($prefillEmail, $ip, 'resend_verify', true);
        $authService = new AuthService($conn);
        $rawToken = $authService->createResendVerificationToken($prefillEmail);
        if ($rawToken !== null) {
            $verifyLink = full_app_url('verify-email.php?token=' . urlencode($rawToken));
            $html = '<p>Please verify your email address to activate your <strong>AIraut</strong> account:</p>'
                  . '<p><a href="' . htmlspecialchars($verifyLink, ENT_QUOTES, 'UTF-8') . '">Verify my email address</a> (valid for 24 hours).</p>';
            MailerService::send($prefillEmail, 'Verify your AIraut account', $html);
        }
        $notice = 'If an unverified account matches that email address, a fresh verification link has been sent.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Resend Verification Email | AIraut</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
</head>
<body style="background:#faf9f5;color:#102a43;">
<header class="platform-header">
    <a href="index.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a>
    <div class="platform-header-right"><a href="student-login.html" class="platform-back">← Back to Sign In</a></div>
</header>
<main style="max-width:600px;margin:50px auto;padding:36px;background:#fffefa;border:1px solid #d9d5cb;border-radius:20px;">
    <p style="color:#008892;font-size:12px;font-weight:700;letter-spacing:3px;">EMAIL VERIFICATION</p>
    <h1 style="margin:10px 0 14px;">Resend verification link.</h1>
    <p style="color:#526777;line-height:1.6;">Enter the email address you used to register your AIraut account.</p>
    <?php if ($notice !== ''): ?><div style="padding:15px;background:#eef7f6;border-left:3px solid #008892;margin:18px 0;"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div style="padding:15px;background:#fff7f4;border-left:3px solid #b35c4b;color:#7b3f34;margin:18px 0;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="POST" action="resend-verification.php" style="margin-top:22px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div style="margin-bottom:18px;">
            <label for="email" style="display:block;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin-bottom:8px;">Email Address</label>
            <input type="email" id="email" name="email" value="<?= htmlspecialchars($prefillEmail, ENT_QUOTES, 'UTF-8') ?>" required style="width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit;">
        </div>
        <button type="submit" style="width:100%;padding:15px 22px;border:1px solid #102a43;background:#102a43;color:#fff;font-weight:700;cursor:pointer;">Send Verification Link →</button>
    </form>
</main>
</body>
</html>
