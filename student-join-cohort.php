<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

$incomingStudentCode = CohortCodeService::normalizeCode((string)($_GET['code'] ?? ''));
if ($incomingStudentCode !== '') $_SESSION['pending_student_join_code'] = $incomingStudentCode;
require_role('student');
if (!empty($_SESSION['pending_student_join_code']) && $_SERVER['REQUEST_METHOD'] !== 'POST') $_GET['code'] = (string)$_SESSION['pending_student_join_code'];

$userId = (int) current_user_id();
$cohortCodeService = new CohortCodeService($conn);
$consentService = new ConsentService($conn);

$message = '';
$error = '';
$codeInputVal = CohortCodeService::normalizeCode((string)($_GET['code'] ?? ''));
$studentPhone = '';

$consentSummary = $consentService->getStudentConsentSummary($userId);
$needsConsent = !$consentSummary['complete'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $ip = airaut_client_ip();
    $limiter = new RateLimiter($conn);

    $codeInputVal = CohortCodeService::normalizeCode((string) ($_POST['joining_code'] ?? ''));
    $captchaInput = (string) ($_POST['captcha_code'] ?? '');
    $studentAck = isset($_POST['student_ack']) && $_POST['student_ack'] === '1';
    $guardianCoSigned = isset($_POST['guardian_cosigned']) && $_POST['guardian_cosigned'] === '1';
    $studentPhone = trim((string)($_POST['phone'] ?? ''));

    if ($limiter->isBlocked('student_' . $userId, $ip, 'join_cohort', 5, 15)) {
        $error = 'Too many joining-code attempts. Please wait 15 minutes before trying again.';
    } elseif (!ImageCaptcha::verify('join_cohort', $captchaInput)) {
        $limiter->record('student_' . $userId, $ip, 'join_cohort', false);
        $error = 'The security characters entered did not match or expired. Please enter the new image characters below.';
    } else {
        try {
            $request = $cohortCodeService->submitStudentJoinRequest(
                $userId,
                $codeInputVal,
                $studentPhone,
                $studentAck,
                $guardianCoSigned
            );
            $limiter->record('student_' . $userId, $ip, 'join_cohort', true);
            $message = 'Your request to join ' . $request['class_name'] . ' at ' . $request['institution_name'] . ' has been submitted. Your assigned faculty facilitator must approve it before you are enrolled.';
            $codeInputVal = '';
            unset($_SESSION['pending_student_join_code']);
            $consentSummary = $consentService->getStudentConsentSummary($userId);
            $needsConsent = !$consentSummary['complete'];
        } catch (Throwable $e) {
            $limiter->record('student_' . $userId, $ip, 'join_cohort', false);
            $error = $e->getMessage();
        }
    }
}

// Load student's active enrollments
$stmt = $conn->prepare(
    "SELECT c.id AS class_id, c.name AS class_name, c.academic_year, c.cohort_label,
            i.name AS institution_name, p.name AS programme_name, se.enrolled_at
     FROM student_enrollments se
     INNER JOIN classes c ON c.id = se.class_id AND c.status = 'active'
     INNER JOIN institutions i ON i.id = c.institution_id AND i.status = 'active'
     LEFT JOIN programmes p ON p.id = c.programme_id
     WHERE se.student_user_id = ? AND se.status = 'active'
     ORDER BY se.enrolled_at DESC"
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$activeEnrollments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Requests still waiting, and the latest one that was turned down
$stmt = $conn->prepare(
    "SELECT r.status, r.updated_at, c.name AS class_name, i.name AS institution_name
     FROM cohort_join_requests r
     INNER JOIN classes c ON c.id = r.class_id
     INNER JOIN institutions i ON i.id = r.institution_id
     WHERE r.student_user_id = ? AND r.status IN ('pending', 'rejected')
     ORDER BY r.updated_at DESC, r.id DESC"
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$joinRequests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$pendingRequests = array_values(array_filter($joinRequests, static fn(array $r): bool => $r['status'] === 'pending'));
$rejectedRequest = ($pendingRequests === [] && $joinRequests !== [] && $activeEnrollments === []) ? $joinRequests[0] : null;
$isWaiting = $pendingRequests !== [] && $activeEnrollments === [];

$isWelcome = isset($_GET['welcome']) && $_GET['welcome'] === '1';
function h_join($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Join a Cohort | AIraut</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v8.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
    <style>
        .join-wrap { max-width: 820px; margin: 44px auto; padding: 38px; background: #fffefa; border: 1px solid #d9d5cb; border-radius: 22px; color: #102a43; }
        .join-eyebrow { color: #008892; font-size: 12px; font-weight: 700; letter-spacing: 3px; text-transform: uppercase; }
        .join-wrap h1 { font-size: clamp(32px, 5vw, 48px); margin: 12px 0; letter-spacing: -1.5px; }
        .join-sub { color: #526777; font-size: 16px; line-height: 1.65; margin-bottom: 24px; }
        .join-field { margin-bottom: 18px; }
        .join-field label { display: block; font-size: 12px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; margin-bottom: 8px; }
        .code-input { width: 100%; box-sizing: border-box; padding: 16px 18px; border: 1px solid #102a43; background: #faf9f5; font-family: monospace; font-size: 20px; font-weight: 700; letter-spacing: 2px; text-transform: uppercase; }
        .consent-box { padding: 16px; border: 1px solid #cde4e2; background: #f4faf9; margin-bottom: 14px; font-size: 14px; line-height: 1.55; border-radius: 12px; }
        .consent-box.guardian { background: #fffaf0; border-color: #e6d5b8; }
        .consent-box label { display: flex; align-items: flex-start; gap: 10px; text-transform: none; letter-spacing: 0; font-weight: 500; cursor: pointer; }
        .consent-box input[type="checkbox"] { width: 17px; height: 17px; margin-top: 3px; flex-shrink: 0; }
        .captcha-box { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; padding: 14px; border: 1px solid #cde4e2; background: #f4faf9; border-radius: 14px; margin-bottom: 10px; }
        .captcha-box img { display: block; height: 68px; width: 210px; border: 1px solid #c5d6d4; border-radius: 8px; }
        .captcha-refresh { padding: 10px 16px; border: 1px solid #102a43; background: #fff; color: #102a43; font-size: 13px; font-weight: 700; cursor: pointer; border-radius: 99px; }
        .join-btn { width: 100%; padding: 16px 24px; border: 1px solid #102a43; background: #102a43; color: #fff; font-weight: 700; font-size: 15px; cursor: pointer; border-radius: 99px; margin-top: 6px; }
        .join-btn:hover { background: #008892; border-color: #008892; }
        .join-notice { padding: 16px 18px; border-left: 3px solid #008892; background: #eef7f6; margin: 18px 0; line-height: 1.6; }
        .join-error { padding: 16px 18px; border-left: 3px solid #b35c4b; background: #fff7f4; color: #7b3f34; margin: 18px 0; line-height: 1.6; }
        .enrolled-card { padding: 16px 20px; border: 1px solid #d9e2ec; background: #faf9f5; border-radius: 14px; margin-top: 12px; }
    </style>
</head>
<body style="background:#faf9f5;">
<?php $hasActiveEnrollment = !empty($activeEnrollments); ?>
<header class="platform-header">
    <a href="<?= $hasActiveEnrollment ? 'student-dashboard.php' : 'student-join-cohort.php' ?>" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a>
    <div class="platform-header-right">
        <span class="student-label">STUDENT</span>
        <?php if ($hasActiveEnrollment): ?>
            <a href="student-dashboard.php" class="back-link">Dashboard</a>
        <?php endif; ?>
        <a href="logout.php" class="back-link">Logout</a>
    </div>
</header>

<main class="join-wrap">
    <div class="join-eyebrow">COHORT ONBOARDING</div>
    <h1><?= $isWaiting ? 'Waiting for approval.' : 'Enter your cohort joining code.' ?></h1>
    <p class="join-sub">
        <?php if ($isWaiting): ?>
            Your request has been sent. You don't need to send it again. Your dashboard opens the next time you sign in after your facilitator approves it.
        <?php elseif ($isWelcome): ?>
            Your student account is ready. Use the cohort link shared by your assigned faculty facilitator to request access. Your enrollment begins only after faculty approval.
        <?php else: ?>
            Enter the cohort joining code shared by your assigned faculty facilitator (for example, <strong>AIR-7K9M-2P4X</strong>). Faculty approval is required before enrollment.
        <?php endif; ?>
    </p>

    <?php if ($message !== ''): ?>
        <div class="join-notice">
            <?= h_join($message) ?>

        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="join-error"><?= h_join($error) ?></div>
    <?php endif; ?>

    <?php foreach ($pendingRequests as $req): ?>
        <div class="enrolled-card" style="margin:0 0 18px;">
            <strong><?= h_join($req['class_name']) ?></strong> · Waiting for approval<br>
            <small style="color:#526777;"><?= h_join($req['institution_name']) ?> · Sent <?= h_join(date('j M Y', (int) strtotime((string) $req['updated_at']))) ?>. If this takes more than a few days, contact your facilitator.</small>
        </div>
    <?php endforeach; ?>

    <?php if ($rejectedRequest !== null): ?>
        <div class="join-error">Your request to join <strong><?= h_join($rejectedRequest['class_name']) ?></strong> was not approved. Contact your facilitator, or enter a code below to ask again.</div>
    <?php endif; ?>

    <?php if ($isWaiting): ?>
    <details<?= ($error !== '' || $codeInputVal !== '') ? ' open' : '' ?>>
        <summary style="cursor:pointer;font-weight:700;padding:12px 0;">Join a different cohort</summary>
    <?php endif; ?>
    <form method="POST" action="student-join-cohort.php" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= h_join(csrf_token()) ?>">

        <div class="join-field">
            <label for="joining_code">Faculty-shared Cohort Joining Code</label>
            <input type="text" id="joining_code" name="joining_code" class="code-input" maxlength="300" placeholder="AIR-XXXX-XXXX" value="<?= h_join($codeInputVal) ?>" required>
        </div>

        <div class="join-field">
            <label for="phone">Phone Number</label>
            <input type="tel" id="phone" name="phone" maxlength="40" placeholder="Enter your contact number" value="<?= h_join($studentPhone) ?>" required style="width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit;">
        </div>

        <?php if ($needsConsent): ?>
            <div class="consent-box">
                <label for="student_ack">
                    <input type="checkbox" id="student_ack" name="student_ack" value="1" <?= !empty($_POST['student_ack']) ? 'checked' : '' ?> required>
                    <span>
                        <strong>1. Student Privacy &amp; Data Processing Acknowledgement (Policy <?= h_join(ConsentService::CURRENT_POLICY_VERSION) ?>):</strong>
                        I understand that my learning reflections, uploaded activity work, and progress records will be processed by AIraut and shared with my assigned faculty and institution administrators for educational assessment.
                    </span>
                </label>
            </div>
            <div class="consent-box guardian">
                <label for="guardian_cosigned">
                    <input type="checkbox" id="guardian_cosigned" name="guardian_cosigned" value="1" <?= !empty($_POST['guardian_cosigned']) ? 'checked' : '' ?> required>
                    <span>
                        <strong>2. Parent / Guardian Authorization (Required for Learners Under 18):</strong>
                        My parent or legal guardian has reviewed this notice with me and authorizes AIraut and my institution to process my coursework and learning records under Policy <?= h_join(ConsentService::CURRENT_POLICY_VERSION) ?>. Your institution must also confirm this before you can submit work.
                    </span>
                </label>
            </div>
        <?php endif; ?>

        <div class="join-field">
            <label for="captcha_code">Security Verification (Type the 6 characters shown)</label>
            <div class="captcha-box">
                <img id="joinCaptchaImg" src="auth/captcha-image.php?purpose=join_cohort&amp;t=<?= time() ?>" alt="Security verification code image">
                <button type="button" class="captcha-refresh" id="joinRefreshBtn">↻ Refresh Image</button>
            </div>
            <input type="text" id="captcha_code" name="captcha_code" maxlength="8" autocomplete="off" autocapitalize="characters" placeholder="Enter the characters shown above" required style="width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid #d9d5cb;background:#faf9f5;font:inherit;">
        </div>

        <button type="submit" class="join-btn">Submit Join Request →</button>
    </form>
    <?php if ($isWaiting): ?>
    </details>
    <?php endif; ?>

    <?php if (!empty($activeEnrollments)): ?>
        <section style="margin-top:36px;padding-top:24px;border-top:1px solid #dedbd2;">
            <div class="join-eyebrow">YOUR ENROLLED COHORTS</div>
            <?php foreach ($activeEnrollments as $enr): ?>
                <div class="enrolled-card">
                    <strong><?= h_join($enr['class_name']) ?></strong>
                    <?php if (!empty($enr['programme_name'])): ?> · <?= h_join($enr['programme_name']) ?><?php endif; ?><br>
                    <small style="color:#526777;">Institution: <?= h_join($enr['institution_name']) ?> · Academic Year: <?= h_join($enr['academic_year'] ?? '—') ?></small>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>

<script>
const joinRefreshBtn = document.getElementById('joinRefreshBtn');
const joinCaptchaImg = document.getElementById('joinCaptchaImg');
const joinCaptchaInput = document.getElementById('captcha_code');
if (joinRefreshBtn && joinCaptchaImg) {
    joinRefreshBtn.addEventListener('click', function () {
        joinCaptchaImg.src = 'auth/captcha-image.php?purpose=join_cohort&t=' + Date.now();
        if (joinCaptchaInput) {
            joinCaptchaInput.value = '';
            joinCaptchaInput.focus();
        }
    });
}
</script>
</body>
</html>
