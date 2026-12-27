<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

$rawToken = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$invitationService = new InvitationService($conn);
$invitation = $rawToken !== '' ? $invitationService->validateToken($rawToken) : null;

$errorCode = trim((string) ($_GET['error'] ?? ''));
$errorMap = [
    'consent_required' => 'Student privacy acknowledgement and parent/guardian authorization are required before activating your student account.',
    'oauth_uninvited' => 'Google Sign-In could not be completed. Ensure your Google email matches this invitation and complete the required consent checkboxes first.',
    'oauth_unconfigured' => 'Google Sign-In is not configured on this server. Please register with email and password below.',
    'oauth_error' => 'Google Sign-In verification failed, expired, or was cancelled. Please try again.',
];
$error = $errorMap[$errorCode] ?? '';
$successMessage = '';

$isStudentInvite = $invitation && (($invitation['target_role'] ?? '') === 'student');
$schoolGuardianAttested = $isStudentInvite && !empty($invitation['guardian_auth_attested']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();

    // Re-validate invitation token and status server-side on every POST
    $invitation = $rawToken !== '' ? $invitationService->validateToken($rawToken) : null;
    $isStudentInvite = $invitation && (($invitation['target_role'] ?? '') === 'student');
    $schoolGuardianAttested = $isStudentInvite && !empty($invitation['guardian_auth_attested']);

    if (!$invitation) {
        unset($_SESSION['invite_consent_attestation']);
        $error = 'This invitation link is invalid, expired, or has already been used.';
    } else {
        $action = (string) ($_POST['action'] ?? 'local_invite');
        $ip = airaut_client_ip();
        $limiter = new RateLimiter($conn);

        $studentAck = isset($_POST['student_ack']) && $_POST['student_ack'] === '1';
        $guardianCoSigned = isset($_POST['guardian_cosigned']) && $_POST['guardian_cosigned'] === '1';

        if ($isStudentInvite && !$studentAck) {
            unset($_SESSION['invite_consent_attestation']);
            $error = 'Please read and check the Student Privacy & Data Processing Acknowledgement before continuing.';
        } elseif ($isStudentInvite && !$schoolGuardianAttested && !$guardianCoSigned) {
            unset($_SESSION['invite_consent_attestation']);
            $error = 'Parent/guardian authorization is required for learners under 18. Please confirm with your parent or guardian below, or ask your institution representative to record verified guardian authorization on file.';
        } elseif ($limiter->isBlocked((string) $invitation['email'], $ip, 'accept_invite', 5, 15)) {
            $error = 'Too many attempts. Please wait 15 minutes and try again.';
        } elseif (!ImageCaptcha::verify('accept_invite', (string) ($_POST['captcha_code'] ?? ''))) {
            $limiter->record((string) $invitation['email'], $ip, 'accept_invite', false);
            $error = 'The security characters entered did not match or expired. Please refresh the image and try again.';
        } elseif ($action === 'google_invite') {
            $limiter->record((string) $invitation['email'], $ip, 'accept_invite', true);
            // Bind consent attestation to exact invitation ID, token hash, and short 10-minute expiry
            $_SESSION['invite_consent_attestation'] = [
                'invitation_id' => (int) $invitation['id'],
                'token_hash' => hash('sha256', $rawToken),
                'student_acknowledged' => $studentAck,
                'guardian_cosigned' => $guardianCoSigned,
                'expires_at' => time() + 600,
            ];
            header('Location: ' . app_url('auth/google-login.php?invite_token=' . rawurlencode($rawToken)), true, 303);
            exit;
        } else {
                $fullName = trim((string) ($_POST['full_name'] ?? ''));
                $password = (string) ($_POST['password'] ?? '');
                $confirm = (string) ($_POST['password_confirm'] ?? '');

                if ($password !== $confirm) {
                    $error = 'Passwords do not match.';
                } else {
                    try {
                        $authService = new AuthService($conn);
                        $res = $authService->acceptInvitationLocal(
                            $rawToken,
                            $fullName,
                            $password,
                            $studentAck,
                            $guardianCoSigned
                        );
                        $limiter->record((string) $invitation['email'], $ip, 'accept_invite', true);

                        $verifyLink = full_app_url('verify-email.php?token=' . urlencode($res['verification_token']));
                        $emailBody = '<p>Welcome to <strong>AIraut</strong>!</p>'
                            . '<p>Please verify your email address to activate your account:</p>'
                            . '<p><a href="' . htmlspecialchars($verifyLink, ENT_QUOTES, 'UTF-8') . '">Verify my email address</a></p>';
                        $sent = MailerService::send($res['email'], 'Verify your AIraut account', $emailBody);

                        $successMessage = $sent
                            ? 'Invitation accepted! Check ' . $res['email'] . ' for your verification link before signing in.'
                            : 'Invitation accepted! Email delivery is not configured on this server; ask your administrator to verify or configure SMTP.';
                        $invitation = null;
                    } catch (Throwable $e) {
                        $limiter->record((string) $invitation['email'], $ip, 'accept_invite', false);
                        $error = $e->getMessage();
                    }
                }
        }
    }
}

$googleEnabled = trim((string) airaut_config('google_client_id', '')) !== ''
    && trim((string) airaut_config('google_client_secret', '')) !== '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Accept Invitation | AIraut</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
    
    <style>
        .invite-shell{max-width:740px;margin:48px auto;padding:36px;background:#fffefa;border:1px solid #d9d5cb;color:#102a43}
        .invite-eyebrow{color:#008892;font-size:12px;font-weight:700;letter-spacing:3px;text-transform:uppercase}
        .invite-shell h1{font-size:38px;margin:12px 0;letter-spacing:-1px}
        .invite-meta{background:#eef7f6;border:1px solid #cde4e2;padding:18px 20px;margin:22px 0;font-size:15px;line-height:1.6}
        .invite-field{margin-bottom:18px}
        .invite-field label{display:block;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin-bottom:7px}
        .invite-field input[type="text"],.invite-field input[type="password"]{width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit}
        .consent-box{padding:16px;border:1px solid #cde4e2;background:#f4faf9;margin-bottom:16px;font-size:14px;line-height:1.55}
        .consent-box.guardian{background:#fffaf0;border-color:#e6d5b8}
        .consent-box label{display:flex;align-items:flex-start;gap:10px;text-transform:none;letter-spacing:0;font-weight:500;cursor:pointer}
        .consent-box input[type="checkbox"]{margin-top:4px;width:16px;height:16px;flex-shrink:0}
        .invite-btn{width:100%;padding:15px 22px;border:1px solid #102a43;background:#102a43;color:#fff;font-weight:700;cursor:pointer;font-size:15px}
        .invite-btn:hover{background:#008892;border-color:#008892}
        .invite-google-btn{width:100%;padding:14px 20px;border:1px solid #102a43;background:#fff;color:#102a43;font-weight:700;cursor:pointer;font-size:15px;margin-bottom:14px}
        .invite-google-btn:hover{background:#f2f7f7}
        .invite-notice{padding:16px;border-left:3px solid #008892;background:#eef7f6;margin:18px 0}
        .invite-error{padding:16px;border-left:3px solid #b35c4b;background:#fff7f4;color:#7b3f34;margin:18px 0}
    </style>
</head>
<body style="background:#faf9f5;">
<header class="platform-header"><a href="index.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a><div class="platform-header-right"><a href="student-login.html" class="platform-back">Sign in</a></div></header>
<main class="invite-shell">
    <div class="invite-eyebrow">INSTITUTION INVITATION</div>
    <h1>Join AIraut.</h1>
    <?php if ($successMessage !== ''): ?>
        <div class="invite-notice"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></div>
        <p><a href="student-login.html" style="color:#008892;font-weight:700;">Go to Sign In →</a></p>
    <?php elseif (!$invitation): ?>
        <div class="invite-error"><?= htmlspecialchars($error !== '' ? $error : 'This invitation link is invalid, expired, or has already been used. Please contact your institution representative.', ENT_QUOTES, 'UTF-8') ?></div>
        <p><a href="student-login.html" style="color:#008892;font-weight:700;">← Return to Sign In</a></p>
    <?php else: ?>
        <div class="invite-meta">
            <strong>Institution:</strong> <?= htmlspecialchars((string) $invitation['institution_name'], ENT_QUOTES, 'UTF-8') ?><br>
            <strong>Role:</strong> <?= htmlspecialchars(ucfirst((string) $invitation['target_role']), ENT_QUOTES, 'UTF-8') ?><br>
            <?php if (!empty($invitation['class_name'])): ?><strong>Assigned Cohort:</strong> <?= htmlspecialchars((string) $invitation['class_name'], ENT_QUOTES, 'UTF-8') ?><br><?php endif; ?>
            <strong>Invited Email:</strong> <?= htmlspecialchars((string) $invitation['email'], ENT_QUOTES, 'UTF-8') ?>
        </div>
        <?php if ($error !== ''): ?><div class="invite-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

        <form method="POST" action="accept-invite.php" id="inviteOnboardingForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($rawToken, ENT_QUOTES, 'UTF-8') ?>">

            <?php if ($isStudentInvite): ?>
                <div class="consent-box">
                    <label for="student_ack">
                        <input type="checkbox" id="student_ack" name="student_ack" value="1" <?= !empty($_POST['student_ack']) ? 'checked' : '' ?> required>
                        <span>
                            <strong>1. Student Privacy &amp; Data Processing Acknowledgement (Policy <?= htmlspecialchars(ConsentService::CURRENT_POLICY_VERSION, ENT_QUOTES, 'UTF-8') ?>):</strong>
                            I understand that my learning reflections, uploaded activity work, and progress records will be processed by AIraut and shared only with my assigned faculty and authorized representatives of <?= htmlspecialchars((string) $invitation['institution_name'], ENT_QUOTES, 'UTF-8') ?> for educational feedback.
                        </span>
                    </label>
                </div>

                <?php if ($schoolGuardianAttested): ?>
                    <div class="consent-box guardian">
                        <strong>2. Parent / Guardian Authorization (Verified by School):</strong>
                        <?= htmlspecialchars((string) $invitation['institution_name'], ENT_QUOTES, 'UTF-8') ?> has recorded that verified parent/guardian authorization is on file for your enrollment.
                    </div>
                <?php else: ?>
                    <div class="consent-box guardian">
                        <label for="guardian_cosigned">
                            <input type="checkbox" id="guardian_cosigned" name="guardian_cosigned" value="1" <?= !empty($_POST['guardian_cosigned']) ? 'checked' : '' ?> required>
                            <span>
                                <strong>2. Parent / Guardian Authorization (Required for Learners Under 18):</strong>
                                My parent or legal guardian has reviewed this invitation with me and authorizes AIraut and <?= htmlspecialchars((string) $invitation['institution_name'], ENT_QUOTES, 'UTF-8') ?> to process my coursework and learning records under Policy <?= htmlspecialchars(ConsentService::CURRENT_POLICY_VERSION, ENT_QUOTES, 'UTF-8') ?>. Your institution must also confirm this before you can submit work.
                            </span>
                        </label>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($googleEnabled): ?>
                <button type="submit" name="action" value="google_invite" class="invite-google-btn" formnovalidate>
                    Continue with Google (<?= htmlspecialchars((string) $invitation['email'], ENT_QUOTES, 'UTF-8') ?>) →
                </button>
                <p style="text-align:center;color:#66809a;font-size:13px;margin:14px 0 18px;">OR REGISTER WITH EMAIL &amp; PASSWORD</p>
            <?php endif; ?>

            <div class="invite-field"><label for="full_name">Full Name</label><input type="text" id="full_name" name="full_name" maxlength="160" value="<?= htmlspecialchars((string) ($_POST['full_name'] ?? $invitation['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required></div>
            <div class="invite-field"><label for="password">Create Password (min. 8 characters)</label><div style="position:relative"><input type="password" id="password" name="password" minlength="8" autocomplete="new-password" required><button type="button" class="toggle-password" data-target="password" style="position:absolute;right:10px;top:8px;border:0;background:transparent;color:#008892;font-weight:700;cursor:pointer">Show</button></div></div>
            <div class="invite-field"><label for="password_confirm">Confirm Password</label><div style="position:relative"><input type="password" id="password_confirm" name="password_confirm" minlength="8" autocomplete="new-password" required><button type="button" class="toggle-password" data-target="password_confirm" style="position:absolute;right:10px;top:8px;border:0;background:transparent;color:#008892;font-weight:700;cursor:pointer">Show</button></div></div>

            <div class="invite-field"><label for="captcha_code">Security Verification (Type the 6 characters shown)</label><div style="display:flex;align-items:center;gap:12px;margin-bottom:8px;flex-wrap:wrap;"><img id="inviteCaptchaImg" src="auth/captcha-image.php?purpose=accept_invite&amp;t=<?= time() ?>" alt="Security verification code" style="height:68px;width:210px;border:1px solid #c5d6d4;border-radius:8px;"><button type="button" id="refreshInviteCaptcha" class="invite-btn" style="width:auto;padding:10px 16px;">Refresh image</button></div><input type="text" id="captcha_code" name="captcha_code" maxlength="6" autocomplete="off" autocapitalize="characters" placeholder="Enter the characters shown above" required></div>
            <button type="submit" name="action" value="local_invite" class="invite-btn">Activate My Account →</button>
        </form>
    <?php endif; ?>
</main>
<script>
(() => {
    document.querySelectorAll('.toggle-password').forEach(btn => btn.addEventListener('click', () => { const field=document.getElementById(btn.dataset.target); const visible=field.type==='password'; field.type=visible?'text':'password'; btn.textContent=visible?'Hide':'Show'; }));
    const image = document.getElementById('inviteCaptchaImg');
    const button = document.getElementById('refreshInviteCaptcha');
    const input = document.getElementById('captcha_code');
    if (image && button) {
        button.addEventListener('click', () => {
            image.src = 'auth/captcha-image.php?purpose=accept_invite&t=' + Date.now();
            if (input) { input.value = ''; input.focus(); }
        });
    }
})();
</script>
</body>
</html>
