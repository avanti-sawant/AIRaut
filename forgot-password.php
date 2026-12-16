<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

$notice = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $captchaInput = (string) ($_POST['captcha_code'] ?? '');
    $ip = airaut_client_ip();
    $limiter = new RateLimiter($conn);

    if ($limiter->isBlocked($email ?: $ip, $ip, 'password_reset', 3, 15)) {
        $error = 'Too many password reset requests. Please try again in 15 minutes.';
    } elseif (!ImageCaptcha::verify('forgot_password', $captchaInput)) {
        $limiter->record($email ?: $ip, $ip, 'password_reset', false);
        $error = 'The security characters entered did not match or expired. Please try the new image below.';
    } else {
        $limiter->record($email ?: $ip, $ip, 'password_reset', true);
        $authService = new AuthService($conn);
        $rawToken = $authService->createPasswordResetToken($email);
        if ($rawToken !== null) {
            $resetUrl = full_app_url('reset-password.php?token=' . urlencode($rawToken));
            $html = '<p>A password reset was requested for your AIraut account.</p><p><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '">Reset your password</a> (valid for 1 hour).</p>';
            MailerService::send($email, 'Reset your AIraut password', $html);
        }
        $notice = 'If an active account matches that email address, password reset instructions have been sent.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Forgot Password | AIraut</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="assets/css/airaut-design-system.css"><link rel="stylesheet" href="assets/css/airaut-experience-v11.css"></head>
<body style="background:#faf9f5;color:#102a43;">
<header class="platform-header"><a href="index.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a><div class="platform-header-right"><a href="student-login.html" class="platform-back">← Back to Sign In</a></div></header>
<main style="max-width:600px;margin:50px auto;padding:36px;background:#fffefa;border:1px solid #d9d5cb;border-radius:20px;">
    <p style="color:#008892;font-size:12px;font-weight:700;letter-spacing:3px;">ACCOUNT RECOVERY</p>
    <h1 style="margin:10px 0 14px;">Reset your password.</h1>
    <?php if ($notice !== ''): ?><div style="padding:15px;background:#eef7f6;border-left:3px solid #008892;margin:18px 0;"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div style="padding:15px;background:#fff7f4;border-left:3px solid #b35c4b;color:#7b3f34;margin:18px 0;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="POST" action="forgot-password.php" style="margin-top:22px;" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div style="margin-bottom:18px;">
            <label for="email" style="display:block;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin-bottom:8px;">Email Address</label>
            <input type="email" id="email" name="email" required style="width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit;">
        </div>
        <div style="margin-bottom:18px;">
            <label for="captcha_code" style="display:block;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin-bottom:8px;">Security Verification (Type the 6 characters shown)</label>
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:12px;padding:12px;border:1px solid #cde4e2;background:#f4faf9;border-radius:12px;margin-bottom:8px;">
                <img id="fpCaptchaImg" src="auth/captcha-image.php?purpose=forgot_password&amp;t=<?= time() ?>" alt="Security verification code" style="height:68px;width:210px;border:1px solid #c5d6d4;border-radius:8px;">
                <button type="button" id="fpRefreshBtn" style="padding:9px 14px;border:1px solid #102a43;background:#fff;color:#102a43;font-size:13px;font-weight:700;cursor:pointer;border-radius:99px;">↻ Refresh</button>
            </div>
            <input type="text" id="captcha_code" name="captcha_code" maxlength="8" autocomplete="off" autocapitalize="characters" placeholder="Enter the characters shown above" required style="width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit;">
        </div>
        <button type="submit" style="width:100%;padding:15px 22px;border:1px solid #102a43;background:#102a43;color:#fff;font-weight:700;cursor:pointer;">Send Reset Link →</button>
    </form>
</main>
<script>
const fpBtn = document.getElementById('fpRefreshBtn');
const fpImg = document.getElementById('fpCaptchaImg');
if (fpBtn && fpImg) {
    fpBtn.addEventListener('click', function () {
        fpImg.src = 'auth/captcha-image.php?purpose=forgot_password&t=' + Date.now();
    });
}
</script>
</body>
</html>
