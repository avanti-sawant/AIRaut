<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

$incomingCode = CohortCodeService::normalizeCode((string)($_GET['code'] ?? $_POST['joining_code'] ?? ''));
if ($incomingCode !== '') $_SESSION['pending_faculty_join_code'] = $incomingCode;
require_role('faculty');
if (!empty($_SESSION['pending_faculty_join_code']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_GET['code'] = (string)$_SESSION['pending_faculty_join_code'];
}

$userId = (int) current_user_id();
$cohortCodeService = new CohortCodeService($conn);

$message = '';
$error = '';
$codeVal = CohortCodeService::normalizeCode((string) ($_GET['code'] ?? $_POST['joining_code'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    try {
        $joined = $cohortCodeService->redeemFacultyCode($userId, $codeVal);
        unset($_SESSION['pending_faculty_join_code']);
        $message = 'You have joined cohort "' . $joined['class_name'] . '" (' . $joined['institution_name'] . ') as a Faculty Facilitator.';
        $codeVal = '';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

function h_fj($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Join Cohort as Facilitator | AIraut</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
    <style>
        .fj-wrap { max-width: 680px; margin: 48px auto; padding: 36px; background: #fffefa; border: 1px solid #d9d5cb; border-radius: 18px; color: #102a43; }
        .fj-btn { width: 100%; padding: 15px 22px; background: #102a43; color: #fff; border: 1px solid #102a43; font-weight: 700; cursor: pointer; font-size: 15px; }
        .fj-btn:hover { background: #008892; border-color: #008892; }
    </style>
</head>
<body style="background:#faf9f5;">
<header class="platform-header">
    <a href="faculty-dashboard.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a>
    <div class="platform-header-right">
        <span class="platform-role">FACULTY FACILITATOR</span>
        <a href="faculty-cohort.php" class="platform-back">← My Cohort</a>
    </div>
</header>
<main class="fj-wrap">
    <p class="platform-eyebrow">FACILITATOR ONBOARDING</p>
    <h1 style="margin:10px 0 14px;">Join cohort as Facilitator.</h1>
    <p style="color:#526777;margin-bottom:22px;">Enter or confirm the Facilitator Join Code shared by your institution to manage student join requests and activities for this cohort.</p>

    <?php if ($message !== ''): ?>
        <div style="padding:15px;border-left:3px solid #008892;background:#eef7f6;margin-bottom:18px;"><?= h_fj($message) ?></div>
        <p><a href="faculty-cohort.php" style="color:#008892;font-weight:700;">Go to My Cohort &amp; Student Join Requests →</a></p>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div style="padding:15px;border-left:3px solid #b35c4b;background:#fff7f4;color:#7b3f34;margin-bottom:18px;"><?= h_fj($error) ?></div>
    <?php endif; ?>

    <form method="POST" action="faculty-join-cohort.php">
        <input type="hidden" name="csrf_token" value="<?= h_fj(csrf_token()) ?>">
        <div style="margin-bottom:18px;">
            <label for="joining_code" style="display:block;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin-bottom:8px;">Facilitator Join Code</label>
            <input type="text" id="joining_code" name="joining_code" value="<?= h_fj($codeVal) ?>" placeholder="AIR-XXXX-XXXX" required
                   style="width:100%;box-sizing:border-box;padding:15px;border:1px solid #102a43;font-family:monospace;font-size:20px;font-weight:700;text-transform:uppercase;">
        </div>
        <button type="submit" class="fj-btn">Join Cohort as Facilitator →</button>
    </form>
</main>
</body>
</html>
