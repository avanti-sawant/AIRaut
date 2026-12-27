<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    header('Location: ' . app_url(role_dashboard_path((string) $_SESSION['role'])), true, 303);
    exit;
}

$allowedRoles = ['student', 'faculty', 'institution'];
$role = strtolower(trim((string) ($_POST['role'] ?? $_GET['role'] ?? 'student')));
if (!in_array($role, $allowedRoles, true)) {
    $role = 'student';
}

$error = '';
$successMessage = '';
$submittedRole = $role;

$fullNameVal = '';
$emailVal = '';
$institutionIdVal = 0;
$institutionNameVal = '';
$institutionTypeVal = 'college';

$institutions = [];
$instRes = $conn->query("SELECT id, name, code FROM institutions WHERE status <> 'inactive' ORDER BY name ASC");
if ($instRes) {
    while ($row = $instRes->fetch_assoc()) {
        $institutions[] = $row;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $ip = airaut_client_ip();
    $limiter = new RateLimiter($conn);

    $fullNameVal = trim((string) ($_POST['full_name'] ?? ''));
    $emailVal = strtolower(trim((string) ($_POST['email'] ?? '')));
    $institutionIdVal = (int) ($_POST['institution_id'] ?? 0);
    $institutionNameVal = trim((string) ($_POST['institution_name'] ?? ''));
    $institutionTypeVal = strtolower(trim((string) ($_POST['institution_type'] ?? 'college')));
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['password_confirm'] ?? '');
    $captchaInput = (string) ($_POST['captcha_code'] ?? '');

    if ($limiter->isBlocked($emailVal ?: $ip, $ip, 'self_register', 5, 15)) {
        $error = 'Too many registration attempts. Please wait 15 minutes and try again.';
    } elseif (!ImageCaptcha::verify('register', $captchaInput)) {
        $limiter->record($emailVal ?: $ip, $ip, 'self_register', false);
        $error = 'Security verification characters did not match. Please try again.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $authService = new AuthService($conn);
            if ($role === 'student') {
                $res = $authService->registerStudentLocal($fullNameVal, $emailVal, $password);
                $limiter->record($emailVal, $ip, 'self_register', true);
                $submittedRole = 'student';
                if ($res['verification_required']) {
                    $verifyLink = full_app_url('verify-email.php?token=' . urlencode($res['verification_token']));
                    $emailBody = '<p>Welcome to <strong>AIraut</strong>!</p>'
                        . '<p>Please verify your email address to activate your account:</p>'
                        . '<p><a href="' . htmlspecialchars($verifyLink, ENT_QUOTES, 'UTF-8') . '">Verify my email address</a> (valid for 24 hours).</p>';
                    $sent = MailerService::send($res['email'], 'Verify your AIraut account', $emailBody);
                    $successMessage = $sent
                        ? 'Account created. Check ' . $res['email'] . ' for a verification link and open it before signing in. You can then enter your cohort joining code.'
                        : 'Account created, but we could not send your verification email. Use "Resend verification link" on the sign-in page to try again.';
                } else {
                    $successMessage = 'Account created. Sign in and enter your cohort joining code to submit your enrollment request for facilitator approval.';
                }
            } elseif ($role === 'faculty') {
                $res = $authService->registerFacilitatorLocal($fullNameVal, $emailVal, $password, $institutionIdVal);
                $limiter->record($emailVal, $ip, 'self_register', true);
                $submittedRole = 'faculty';
                $successMessage = 'Registration submitted for review. Your facilitator account will be active once approved by the administrator.';
            } else {
                $res = $authService->registerInstitutionLocal($institutionNameVal, $institutionTypeVal, $fullNameVal, $emailVal, $password);
                $limiter->record($emailVal, $ip, 'self_register', true);
                $submittedRole = 'institution';
                $successMessage = 'Registration submitted for review. Your institution account will be active once approved by the administrator.';
            }
            $fullNameVal = '';
            $emailVal = '';
            $institutionIdVal = 0;
            $institutionNameVal = '';
        } catch (Throwable $e) {
            $limiter->record($emailVal ?: $ip, $ip, 'self_register', false);
            $error = $e->getMessage();
        }
    }
}

$roleMeta = [
    'student' => [
        'eyebrow' => 'STUDENT ACCOUNT',
        'title' => 'Create account.',
        'submit' => 'Create Account →',
        'name_label' => 'Full Name',
        'name_placeholder' => 'Enter your full name',
        'email_label' => 'Email Address',
        'email_placeholder' => 'Enter your email address',
    ],
    'faculty' => [
        'eyebrow' => 'FACILITATOR ACCOUNT',
        'title' => 'Create account.',
        'submit' => 'Create Account →',
        'name_label' => 'Full Name',
        'name_placeholder' => 'Enter your full name',
        'email_label' => 'Work Email Address',
        'email_placeholder' => 'Enter your institutional email',
    ],
    'institution' => [
        'eyebrow' => 'INSTITUTION ACCOUNT',
        'title' => 'Create account.',
        'submit' => 'Create Account →',
        'name_label' => 'Representative Full Name',
        'name_placeholder' => 'Enter contact person name',
        'email_label' => 'Official Email Address',
        'email_placeholder' => 'Enter official institution email',
    ],
];
$meta = $roleMeta[$role];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account | AIraut</title>
    <link rel="stylesheet" href="style.css">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: #faf9f5;
            color: #102a43;
            font-family: 'DM Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
        }
        .reg-topbar {
            width: 100%;
            background: #fffefa;
            border-bottom: 1px solid #e3e0d7;
            padding: 16px 5vw;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }
        .reg-topbar-brand {
            display: inline-flex;
            align-items: center;
            text-decoration: none;
        }
        .reg-topbar-brand img {
            height: 44px;
            width: auto;
            display: block;
        }
        .reg-topbar-back {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 18px;
            border: 1px solid #d5d1c6;
            border-radius: 99px;
            background: #ffffff;
            color: #102a43;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none;
            transition: background .2s ease, color .2s ease, border-color .2s ease;
        }
        .reg-topbar-back:hover {
            background: #102a43;
            border-color: #102a43;
            color: #ffffff;
        }
        .reg-container {
            max-width: 580px;
            margin: 40px auto 64px;
            padding: 0 20px;
        }
        .reg-card {
            background: #fffefa;
            border: 1px solid #dcd8ce;
            border-radius: 20px;
            padding: 36px 38px;
            box-shadow: 0 14px 36px rgba(16, 42, 67, 0.05);
        }
        .reg-tabs {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 6px;
            padding: 5px;
            background: #f2f0e8;
            border: 1px solid #e2dfd5;
            border-radius: 99px;
            margin-bottom: 26px;
        }
        .reg-tab {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 9px 12px;
            border-radius: 99px;
            font-size: 13px;
            font-weight: 700;
            color: #526777;
            text-decoration: none;
            transition: background .2s ease, color .2s ease;
        }
        .reg-tab:hover {
            color: #102a43;
        }
        .reg-tab.active {
            background: #102a43;
            color: #ffffff;
        }
        .reg-eyebrow {
            color: #008892;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 2.5px;
            text-transform: uppercase;
            margin-bottom: 6px;
        }
        .reg-card h1 {
            margin: 0 0 24px;
            font-size: 32px;
            line-height: 1.15;
            letter-spacing: -0.8px;
            color: #102a43;
        }
        .reg-field {
            margin-bottom: 16px;
        }
        .reg-field label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.4px;
            text-transform: uppercase;
            color: #243b53;
            margin-bottom: 7px;
        }
        .reg-field input,
        .reg-field select {
            width: 100%;
            height: 46px;
            padding: 10px 14px;
            border: 1px solid #d5d1c6;
            border-radius: 12px;
            background: #faf9f5;
            color: #102a43;
            font-family: inherit;
            font-size: 15px;
            outline: none;
            transition: border-color .2s ease, background .2s ease;
        }
        .reg-field input:focus,
        .reg-field select:focus {
            border-color: #008892;
            background: #ffffff;
        }
        .reg-row-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .pw-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }
        .pw-wrap input {
            padding-right: 68px;
        }
        .pw-toggle {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            color: #008892;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            padding: 4px 6px;
        }
        .captcha-row {
            display: grid;
            grid-template-columns: auto 1fr;
            gap: 12px;
            align-items: center;
        }
        .captcha-media {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 10px 6px 6px;
            border: 1px solid #d5e4e2;
            background: #f4faf9;
            border-radius: 12px;
        }
        .captcha-media img {
            display: block;
            height: 44px;
            width: 148px;
            border-radius: 8px;
            border: 1px solid #c5d6d4;
        }
        .captcha-refresh {
            border: 1px solid #cfd8dc;
            background: #ffffff;
            color: #102a43;
            width: 34px;
            height: 34px;
            border-radius: 50%;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .captcha-refresh:hover {
            background: #102a43;
            border-color: #102a43;
            color: #ffffff;
        }
        .reg-submit {
            width: 100%;
            height: 48px;
            margin-top: 8px;
            border: 0;
            border-radius: 99px;
            background: #008892;
            color: #ffffff;
            font-family: inherit;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            transition: background .2s ease;
        }
        .reg-submit:hover {
            background: #006d75;
        }
        .reg-notice {
            padding: 16px 18px;
            border: 1px solid #b8dedb;
            background: #eaf6f5;
            color: #102a43;
            border-radius: 12px;
            font-size: 14px;
            line-height: 1.55;
            margin-bottom: 18px;
        }
        .reg-error {
            padding: 14px 16px;
            border: 1px solid #e6c2b8;
            background: #fff6f3;
            color: #8a3b2b;
            border-radius: 12px;
            font-size: 14px;
            line-height: 1.5;
            margin-bottom: 18px;
        }
        .reg-foot {
            margin-top: 20px;
            text-align: center;
            font-size: 14px;
            color: #627d98;
        }
        .reg-foot a {
            color: #008892;
            font-weight: 700;
            text-decoration: none;
        }
        .reg-foot a:hover {
            text-decoration: underline;
        }
        @media (max-width: 600px) {
            .reg-card { padding: 26px 20px; }
            .reg-row-2 { grid-template-columns: 1fr; gap: 0; }
            .captcha-row { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<header class="reg-topbar">
    <a href="index.php" class="reg-topbar-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a>
    <a href="student-login.html?role=<?= urlencode($role) ?>" class="reg-topbar-back">← Back to Sign In</a>
</header>

<main class="reg-container">
    <div class="reg-card">
        <div class="reg-tabs" role="tablist" aria-label="Account pathway">
            <a href="register.php?role=student" class="reg-tab <?= $role === 'student' ? 'active' : '' ?>">Student</a>
            <a href="register.php?role=faculty" class="reg-tab <?= $role === 'faculty' ? 'active' : '' ?>">Facilitator</a>
            <a href="register.php?role=institution" class="reg-tab <?= $role === 'institution' ? 'active' : '' ?>">Institution</a>
        </div>

        <div class="reg-eyebrow"><?= htmlspecialchars($meta['eyebrow'], ENT_QUOTES, 'UTF-8') ?></div>
        <h1><?= htmlspecialchars($meta['title'], ENT_QUOTES, 'UTF-8') ?></h1>

        <?php if ($successMessage !== ''): ?>
            <div class="reg-notice"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></div>
            <a href="student-login.html?role=<?= urlencode($submittedRole) ?>" class="reg-submit" style="display:flex;align-items:center;justify-content:center;text-decoration:none;">Go to Sign In →</a>
        <?php else: ?>
            <?php if ($error !== ''): ?>
                <div class="reg-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <form method="POST" action="register.php?role=<?= urlencode($role) ?>" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="role" value="<?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>">

                <?php if ($role === 'institution'): ?>
                    <div class="reg-field">
                        <label for="institution_name">Institution Name</label>
                        <input type="text" id="institution_name" name="institution_name" maxlength="200" placeholder="Enter school or college name" value="<?= htmlspecialchars($institutionNameVal, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="reg-field">
                        <label for="institution_type">Institution Type</label>
                        <select id="institution_type" name="institution_type">
                            <option value="college" <?= $institutionTypeVal === 'college' ? 'selected' : '' ?>>College / University</option>
                            <option value="school" <?= $institutionTypeVal === 'school' ? 'selected' : '' ?>>School</option>
                            <option value="other" <?= $institutionTypeVal === 'other' ? 'selected' : '' ?>>Other</option>
                        </select>
                    </div>
                <?php endif; ?>

                <div class="reg-field">
                    <label for="full_name"><?= htmlspecialchars($meta['name_label'], ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" id="full_name" name="full_name" maxlength="160" placeholder="<?= htmlspecialchars($meta['name_placeholder'], ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($fullNameVal, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>

                <div class="reg-field">
                    <label for="email"><?= htmlspecialchars($meta['email_label'], ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="email" id="email" name="email" maxlength="254" placeholder="<?= htmlspecialchars($meta['email_placeholder'], ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($emailVal, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>

                <?php if ($role === 'faculty'): ?>
                    <div class="reg-field">
                        <label for="institution_id">Institution</label>
                        <select id="institution_id" name="institution_id" required>
                            <option value="">Select your institution</option>
                            <?php foreach ($institutions as $inst): ?>
                                <option value="<?= (int) $inst['id'] ?>" <?= $institutionIdVal === (int) $inst['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string) $inst['name'], ENT_QUOTES, 'UTF-8') ?><?= !empty($inst['code']) ? ' · ' . htmlspecialchars((string) $inst['code'], ENT_QUOTES, 'UTF-8') : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div class="reg-row-2">
                    <div class="reg-field">
                        <label for="password">Password</label>
                        <div class="pw-wrap">
                            <input type="password" id="password" name="password" minlength="8" autocomplete="new-password" placeholder="Min. 8 characters" required>
                            <button type="button" class="pw-toggle" data-target="password">Show</button>
                        </div>
                    </div>

                    <div class="reg-field">
                        <label for="password_confirm">Confirm Password</label>
                        <div class="pw-wrap">
                            <input type="password" id="password_confirm" name="password_confirm" minlength="8" autocomplete="new-password" placeholder="Re-enter password" required>
                            <button type="button" class="pw-toggle" data-target="password_confirm">Show</button>
                        </div>
                    </div>
                </div>

                <div class="reg-field">
                    <label for="captcha_code">Security Verification</label>
                    <div class="captcha-row">
                        <div class="captcha-media">
                            <img id="captchaImg" src="auth/captcha-image.php?purpose=register&amp;t=<?= time() ?>" alt="Verification code">
                            <button type="button" class="captcha-refresh" id="refreshCaptchaBtn" title="Refresh image" aria-label="Refresh verification image">↻</button>
                        </div>
                        <input type="text" id="captcha_code" name="captcha_code" maxlength="8" autocomplete="off" autocapitalize="characters" placeholder="Enter characters" required>
                    </div>
                </div>

                <button type="submit" class="reg-submit"><?= htmlspecialchars($meta['submit'], ENT_QUOTES, 'UTF-8') ?></button>
            </form>

            <div class="reg-foot">
                Already have an account? <a href="student-login.html?role=<?= urlencode($role) ?>">Sign in</a>
            </div>
        <?php endif; ?>
    </div>
</main>

<script>
document.querySelectorAll('.pw-toggle').forEach(btn => {
    btn.addEventListener('click', () => {
        const field = document.getElementById(btn.dataset.target);
        const hidden = field.type === 'password';
        field.type = hidden ? 'text' : 'password';
        btn.textContent = hidden ? 'Hide' : 'Show';
    });
});
const refreshBtn = document.getElementById('refreshCaptchaBtn');
const captchaImg = document.getElementById('captchaImg');
const captchaInput = document.getElementById('captcha_code');
if (refreshBtn && captchaImg) {
    refreshBtn.addEventListener('click', () => {
        captchaImg.src = 'auth/captcha-image.php?purpose=register&t=' + Date.now();
        if (captchaInput) { captchaInput.value = ''; captchaInput.focus(); }
    });
}
</script>
</body>
</html>
