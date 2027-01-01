<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('institution');

$userId = (int) current_user_id();
$institutionService = new InstitutionService($conn);
$invitationService = new InvitationService($conn);
$cohortCodeService = new CohortCodeService($conn);
$consentService = new ConsentService($conn);

$institution = $institutionService->requireRepresentativeInstitution($userId);
$institutionId = (int) $institution['id'];
$institutionName = (string) ($institution['name'] ?? 'Your Institution');

$message = '';
$error = '';
$generatedInviteUrl = '';
$generatedJoiningUrl = '';
$generatedJoiningCode = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_cohort' || $action === 'update_cohort') {
            throw new RuntimeException('Cohorts are created and configured by AIraut Admin. Institutions can only view allocated cohorts.');
        } elseif ($action === 'generate_joining_code') {
            $classId = (int) ($_POST['class_id'] ?? 0);
            $expiryDays = (int) ($_POST['expiry_days'] ?? 30);
            $maxUsesRaw = trim((string) ($_POST['max_uses'] ?? ''));
            $maxUses = $maxUsesRaw !== '' ? (int) $maxUsesRaw : null;
            $label = trim((string) ($_POST['code_label'] ?? ''));

            $generatedJoiningCode = $cohortCodeService->createJoiningCode(
                $institutionId,
                $userId,
                $classId,
                $expiryDays,
                $maxUses,
                $label !== '' ? $label : null,
                'faculty'
            );
            $generatedJoiningUrl = full_app_url('faculty-join-cohort.php?code=' . urlencode($generatedJoiningCode['code']));
            $message = 'Facilitator access link generated for ' . $generatedJoiningCode['class_name'] . '. Share it with the assigned facilitator only.';
        } elseif ($action === 'revoke_joining_code') {
            $ok = $cohortCodeService->revokeCode((int) ($_POST['joining_code_id'] ?? 0), $institutionId, $userId);
            $message = $ok ? 'Cohort joining code revoked.' : 'Unable to revoke joining code.';
        } elseif ($action === 'send_invitation') {
            $targetRole = (string) ($_POST['target_role'] ?? 'faculty');
            if ($targetRole !== 'faculty') {
                throw new InvalidArgumentException('Institution representatives may invite faculty only. Students must request cohort access through a faculty-shared joining link.');
            }
            $classId = (int) ($_POST['class_id'] ?? 0);
            $guardianAttested = ($targetRole === 'student')
                && isset($_POST['guardian_auth_attested'])
                && $_POST['guardian_auth_attested'] === '1';

            $inv = $invitationService->createInvitation(
                $institutionId,
                $userId,
                (string) ($_POST['email'] ?? ''),
                $targetRole,
                $classId > 0 ? $classId : null,
                (string) ($_POST['full_name'] ?? ''),
                168,
                $guardianAttested
            );
            $inviteLink = full_app_url('accept-invite.php?token=' . urlencode($inv['token']));
            $html = '<p>You have been invited by <strong>' . htmlspecialchars($institutionName, ENT_QUOTES, 'UTF-8') . '</strong> to join <strong>AIraut</strong> as ' . htmlspecialchars($targetRole, ENT_QUOTES, 'UTF-8') . '.</p>'
                  . '<p><a href="' . htmlspecialchars($inviteLink, ENT_QUOTES, 'UTF-8') . '">Accept your AIraut invitation</a></p>';
            $sent = MailerService::send($inv['email'], 'Invitation to AIraut — ' . $institutionName, $html);
            $generatedInviteUrl = $inviteLink;
            $message = $sent
                ? 'Invitation emailed to ' . $inv['email'] . '.'
                : 'Invitation created for ' . $inv['email'] . '. Share the activation link below directly with the recipient.';
        } elseif ($action === 'revoke_invitation') {
            $ok = $invitationService->revokeInvitation((int) ($_POST['invitation_id'] ?? 0), $institutionId, $userId);
            $message = $ok ? 'Invitation revoked.' : 'Unable to revoke invitation.';
        } elseif ($action === 'assign_faculty') {
            $institutionService->assignFacultyToCohort(
                $institutionId,
                $userId,
                (int) ($_POST['class_id'] ?? 0),
                (int) ($_POST['faculty_user_id'] ?? 0)
            );
            $message = 'Faculty member assigned to cohort.';
        } elseif ($action === 'unassign_faculty') {
            $institutionService->unassignFacultyFromCohort(
                $institutionId,
                $userId,
                (int) ($_POST['class_id'] ?? 0),
                (int) ($_POST['faculty_user_id'] ?? 0)
            );
            $message = 'Faculty assignment removed.';
        } elseif ($action === 'update_enrollment') {
            throw new RuntimeException('Student enrollment decisions are managed by the assigned faculty facilitator.');
        } elseif ($action === 'record_guardian_authorization') {
            $targetStudentId = (int) ($_POST['student_user_id'] ?? 0);
            $chk = $conn->prepare(
                "SELECT u.id
                 FROM users u
                 INNER JOIN student_enrollments se ON se.student_user_id = u.id
                 INNER JOIN classes c ON c.id = se.class_id
                 WHERE u.id = ? AND c.institution_id = ?
                 LIMIT 1"
            );
            $chk->bind_param('ii', $targetStudentId, $institutionId);
            $chk->execute();
            $belongs = $chk->get_result()->fetch_assoc();
            $chk->close();
            if (!$belongs) {
                throw new RuntimeException('Selected student does not belong to your institution.');
            }
            $consentService->recordConsent(
                $targetStudentId,
                $institutionId,
                ConsentService::CONSENT_GUARDIAN_AUTH,
                ConsentService::CURRENT_POLICY_VERSION,
                'granted',
                ['authorization_method' => 'institution_verified_on_file', 'recorded_by_user_id' => $userId]
            );
            $message = 'Verified parent/guardian authorization recorded for student.';
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$cohorts = $institutionService->getInstitutionCohorts($institutionId, false);
$authorizedProgrammes = $institutionService->getAuthorizedProgrammes($institutionId);
$institutionFaculty = $institutionService->getInstitutionFaculty($institutionId);
$facultyAssignments = $institutionService->getCohortFacultyAssignments($institutionId);
$invitations = $invitationService->listByInstitution($institutionId);
$joiningCodes = $cohortCodeService->listByInstitution($institutionId);

$stmt = $conn->prepare(
    "SELECT DISTINCT u.id, u.full_name, u.email, u.username AS student_code, u.status AS user_status,
            c.id AS class_id, c.name AS class_name, se.status AS enrollment_status
     FROM classes c
     INNER JOIN student_enrollments se ON se.class_id = c.id
     INNER JOIN users u ON u.id = se.student_user_id
     WHERE c.institution_id = ?
     ORDER BY c.name ASC, u.full_name ASC"
);
$stmt->bind_param('i', $institutionId);
$stmt->execute();
$enrolledStudents = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

function h_inst($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Cohorts, Joining Codes &amp; People — <?= h_inst($institutionName) ?> | AIraut</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v8.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
    <style>
        .inst-wrap { max-width: 1240px; margin: 0 auto; padding: 36px 5vw 80px; color: #123454; }
        .inst-hero { padding: 36px 0 28px; border-bottom: 1px solid #d9ddd9; }
        .inst-eyebrow { color: #079db2; font-size: 12px; font-weight: 700; letter-spacing: 4px; text-transform: uppercase; }
        .inst-hero h1 { font-size: clamp(36px, 5vw, 62px); margin: 12px 0; letter-spacing: -2px; }
        .inst-panel { background: #fffefa; border: 1px solid #d9d5cb; padding: 28px; margin-top: 28px; }
        .inst-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 24px; }
        .inst-field { margin-bottom: 16px; }
        .inst-field label { display: block; font-size: 11px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; margin-bottom: 6px; color: #486581; }
        .inst-field input[type="text"], .inst-field input[type="email"], .inst-field input[type="number"], .inst-field select { width: 100%; box-sizing: border-box; padding: 12px 14px; border: 1px solid #cfd8dc; background: #fff; font: inherit; }
        .inst-btn { padding: 13px 20px; border: 1px solid #123454; background: #123454; color: #fff; font-weight: 700; cursor: pointer; }
        .inst-btn:hover { background: #079db2; border-color: #079db2; }
        .inst-btn.danger { background: #fff; color: #9c2c27; border-color: #9c2c27; padding: 7px 12px; font-size: 12px; }
        .inst-notice { margin-top: 20px; padding: 15px 18px; border-left: 3px solid #079db2; background: #e8f6f5; }
        .inst-error { margin-top: 20px; padding: 15px 18px; border-left: 3px solid #b35c4b; background: #fff7f4; color: #7b3f34; }
        .inst-table { width: 100%; border-collapse: collapse; margin-top: 14px; font-size: 14px; }
        .inst-table th, .inst-table td { text-align: left; padding: 12px 10px; border-bottom: 1px solid #e1e7eb; }
        .inst-table th { font-size: 11px; letter-spacing: 1.5px; text-transform: uppercase; color: #486581; }
        .invite-link-box { margin-top: 10px; padding: 10px; background: #fff; border: 1px solid #cde4e2; word-break: break-all; font-family: monospace; font-size: 13px; }
        .code-pill { font-family: monospace; font-size: 15px; font-weight: 800; color: #079db2; background: #eef7f6; padding: 5px 10px; border-radius: 6px; display: inline-block; }
        @media (max-width: 850px) { .inst-grid-2 { grid-template-columns: 1fr; } .inst-panel { overflow-x: auto; } }
    </style>
</head>
<body style="background:#fbfaf6;">
<header class="platform-header">
    <a href="institution-dashboard.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a>
    <div class="platform-header-right">
        <span class="platform-role">INSTITUTION</span>
        <a href="institution-dashboard.php" class="platform-back">← Dashboard</a>
        <a href="institution-progress.php" class="platform-back">Progress</a>
        <a href="logout.php" class="platform-back">Logout</a>
    </div>
</header>

<main class="inst-wrap">
    <section class="inst-hero">
        <div class="inst-eyebrow"><?= h_inst($institutionName) ?></div>
        <h1>Manage cohorts, joining codes &amp; people.</h1>
        <p style="color:#526777;">View the cohorts allocated to your institution, generate facilitator access links, invite faculty facilitators, and assign faculty to cohorts.</p>
    </section>

    <?php if ($message !== ''): ?>
        <div class="inst-notice">
            <?= h_inst($message) ?>
            <?php if ($generatedJoiningCode !== null): ?>
                <div class="invite-link-box">
                    <strong>New Facilitator Access Code:</strong> <span class="code-pill"><?= h_inst($generatedJoiningCode['code']) ?></span>
                    · Cohort: <?= h_inst($generatedJoiningCode['class_name']) ?>
                    · Expires: <?= h_inst($generatedJoiningCode['expires_at']) ?> UTC
                    <?php if ($generatedJoiningUrl !== ''): ?><br><strong>Facilitator link:</strong> <a href="<?= h_inst($generatedJoiningUrl) ?>" style="color:#008892;word-break:break-all;"><?= h_inst($generatedJoiningUrl) ?></a><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($generatedInviteUrl !== ''): ?>
                <div class="invite-link-box">Invitation URL: <?= h_inst($generatedInviteUrl) ?></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($error !== ''): ?><div class="inst-error"><?= h_inst($error) ?></div><?php endif; ?>

    <div class="inst-grid-2">
        <!-- ADMIN-ALLOCATED COHORTS: READ ONLY -->
        <section class="inst-panel">
            <div class="inst-eyebrow">STEP 1 · ADMIN ALLOCATION</div>
            <h2 style="margin:8px 0 16px;">Your allocated cohorts</h2>
            <p style="font-size:14px;color:#526777;line-height:1.65;">AIraut Admin creates cohorts, assigns them to your institution, and sets the student capacity and expiry date. You can view those allocations here; cohort creation, capacity and duration controls remain with Admin.</p>
            <p style="font-size:13px;color:#008892;font-weight:700;">Use the next step to generate a facilitator-only access link for an allocated cohort.</p>
            <?php if (!empty($cohorts)): ?>
            <ul class="inst-allocated-list" style="list-style:none;margin:16px 0 0;padding:0;display:grid;gap:10px;">
                <?php foreach ($cohorts as $ac): ?>
                    <li style="border:1px solid #dbe6ea;border-radius:12px;padding:12px 14px;font-size:14px;line-height:1.5;">
                        <strong><?= h_inst($ac['name']) ?></strong>
                        <span style="color:#526777;"> &middot; <?= h_inst($ac['academic_year']) ?> &middot; <?= h_inst(ucfirst((string) $ac['status'])) ?></span><br>
                        <span style="color:#526777;font-size:13px;">
                            Capacity <?= $ac['max_students'] !== null ? (int) $ac['max_students'] : 'not set' ?>
                            &middot; <?= (int) $ac['learner_count'] ?> enrolled
                            <?php if (!empty($ac['end_date'])): ?>&middot; Ends <?= h_inst((string) $ac['end_date']) ?><?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <p style="font-size:13px;color:#526777;">No cohorts have been allocated to your institution yet. Contact AIraut Admin.</p>
            <?php endif; ?>
        </section>

        <!-- GENERATE COHORT JOINING CODE -->
        <section class="inst-panel">
            <div class="inst-eyebrow">STEP 2 · FACILITATOR ACCESS LINKS</div>
            <h2 style="margin:8px 0 16px;">Generate a facilitator access link</h2>
            <p style="font-size:14px;color:#526777;margin-bottom:16px;">Generate a facilitator-only link for an Admin-allocated cohort. The assigned facilitator can use it to access the cohort and manage student approval requests.</p>
            <form method="POST" action="institution-cohort.php">
                <input type="hidden" name="csrf_token" value="<?= h_inst(csrf_token()) ?>">
                <input type="hidden" name="action" value="generate_joining_code">
                <div class="inst-field">
                    <label for="jc_class">Target Admin-Allocated Cohort</label>
                    <select id="jc_class" name="class_id" required>
                        <option value="">Select cohort</option>
                        <?php foreach ($cohorts as $c): if ($c['status'] !== 'active') continue; ?>
                            <option value="<?= (int) $c['cohort_id'] ?>"><?= h_inst($c['name']) ?> (<?= h_inst($c['academic_year']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="inst-field"><label for="jc_label">Code Label (optional)</label><input type="text" id="jc_label" name="code_label" maxlength="100" placeholder="e.g. Term 1 Student Intake"></div>
                <div class="inst-grid-2" style="gap:12px;">
                    <div class="inst-field"><label for="jc_expiry">Link Validity (Days)</label><input type="number" id="jc_expiry" name="expiry_days" min="1" max="365" value="30" required></div>
                    <div class="inst-field"><label for="jc_max">Maximum Facilitator Uses</label><input type="number" id="jc_max" name="max_uses" min="1" max="10000" placeholder="e.g. 60"></div>
                </div>
                <button type="submit" class="inst-btn">Generate Facilitator Link →</button>
            </form>
        </section>
    </div>

    <!-- ACTIVE & HISTORICAL JOINING CODES -->
    <section class="inst-panel">
        <div class="inst-eyebrow">COHORT JOINING CODES DIRECTORY</div>
        <h2 style="margin:8px 0 12px;">Issued facilitator access links (<?= count($joiningCodes) ?>)</h2>
        <?php if (empty($joiningCodes)): ?>
            <p style="color:#66809a;">No cohort joining codes generated yet.</p>
        <?php else: ?>
            <table class="inst-table">
                <thead><tr><th>Code</th><th>Cohort</th><th>Label</th><th>Usage</th><th>Expires (UTC)</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($joiningCodes as $jc): ?>
                    <tr>
                        <td><span class="code-pill"><?= h_inst($jc['code']) ?></span></td>
                        <td><strong><?= h_inst($jc['class_name']) ?></strong><?php if (!empty($jc['programme_name'])): ?><br><small style="color:#66809a;"><?= h_inst($jc['programme_name']) ?></small><?php endif; ?></td>
                        <td><?= h_inst($jc['label'] ?: '—') ?></td>
                        <td><?= (int) $jc['used_count'] ?><?= $jc['max_uses'] !== null ? ' / ' . (int) $jc['max_uses'] : ' (Unlimited)' ?></td>
                        <td><?= h_inst($jc['expires_at']) ?></td>
                        <td><?= h_inst(ucfirst((string) $jc['status'])) ?></td>
                        <td>
                            <?php if ($jc['status'] === 'active'): ?>
                                <form method="POST" action="institution-cohort.php" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?= h_inst(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="revoke_joining_code">
                                    <input type="hidden" name="joining_code_id" value="<?= (int) $jc['id'] ?>">
                                    <button type="submit" class="inst-btn danger">Revoke</button>
                                </form>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <div class="inst-grid-2">
        <!-- INVITE FACULTY / STAFF -->
        <section class="inst-panel">
            <div class="inst-eyebrow">FACULTY &amp; STAFF INVITATIONS</div>
            <h2 style="margin:8px 0 16px;">Invite faculty facilitator</h2>
            <p style="font-size:14px;color:#526777;margin-bottom:16px;">Faculty join via an institution-issued invitation link. Students submit requests through the student link shared by their assigned faculty facilitator. Only faculty can approve or reject those requests.</p>
            <form method="POST" action="institution-cohort.php">
                <input type="hidden" name="csrf_token" value="<?= h_inst(csrf_token()) ?>">
                <input type="hidden" name="action" value="send_invitation">
                <input type="hidden" name="target_role" value="faculty">
                <div class="inst-field"><label for="inv_name">Faculty Full Name (optional)</label><input type="text" id="inv_name" name="full_name" maxlength="160"></div>
                <div class="inst-field"><label for="inv_email">Faculty Email Address</label><input type="email" id="inv_email" name="email" maxlength="254" required></div>
                <button type="submit" class="inst-btn">Issue Faculty Invitation →</button>
            </form>
        </section>

        <!-- ASSIGN FACULTY TO COHORT -->
        <section class="inst-panel">
            <div class="inst-eyebrow">FACULTY ASSIGNMENTS</div>
            <h2 style="margin:8px 0 16px;">Assign faculty to cohorts</h2>
            <form method="POST" action="institution-cohort.php">
                <input type="hidden" name="csrf_token" value="<?= h_inst(csrf_token()) ?>">
                <input type="hidden" name="action" value="assign_faculty">
                <div class="inst-field">
                    <label for="fa_class">Cohort</label>
                    <select id="fa_class" name="class_id" required>
                        <option value="">Select cohort</option>
                        <?php foreach ($cohorts as $c): if ($c['status'] !== 'active') continue; ?>
                            <option value="<?= (int) $c['cohort_id'] ?>"><?= h_inst($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="inst-field">
                    <label for="fa_user">Institution Faculty</label>
                    <select id="fa_user" name="faculty_user_id" required>
                        <option value="">Select faculty member</option>
                        <?php foreach ($institutionFaculty as $f): ?>
                            <option value="<?= (int) $f['id'] ?>"><?= h_inst($f['full_name']) ?> (<?= h_inst($f['email']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="inst-btn">Assign Faculty</button>
            </form>
        </section>
    </div>

    <?php if (!empty($facultyAssignments)): ?>
        <section class="inst-panel">
            <div class="inst-eyebrow">ACTIVE FACULTY ASSIGNMENTS</div>
            <table class="inst-table">
                <thead><tr><th>Cohort</th><th>Faculty Member</th><th>Email</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($facultyAssignments as $fa): ?>
                    <tr>
                        <td><?= h_inst($fa['class_name']) ?></td>
                        <td><?= h_inst($fa['faculty_name']) ?></td>
                        <td><?= h_inst($fa['faculty_email']) ?></td>
                        <td>
                            <form method="POST" action="institution-cohort.php" style="display:inline;">
                                <input type="hidden" name="csrf_token" value="<?= h_inst(csrf_token()) ?>">
                                <input type="hidden" name="action" value="unassign_faculty">
                                <input type="hidden" name="class_id" value="<?= (int) $fa['class_id'] ?>">
                                <input type="hidden" name="faculty_user_id" value="<?= (int) $fa['faculty_user_id'] ?>">
                                <button type="submit" class="inst-btn danger">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <!-- INSTITUTION COHORTS DIRECTORY -->
    <section class="inst-panel">
        <div class="inst-eyebrow">YOUR INSTITUTION'S COHORTS</div>
        <h2 style="margin:8px 0 12px;">Cohorts (<?= count($cohorts) ?>)</h2>
        <?php if (empty($cohorts)): ?>
            <p style="color:#66809a;">No cohorts have been allocated to your institution yet.</p>
        <?php else: ?>
            <table class="inst-table">
                <thead><tr><th>Cohort</th><th>Programme</th><th>Year</th><th>Capacity</th><th>Validity</th><th>Faculty</th><th>Progress</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($cohorts as $c): ?>
                    <tr>
                        <td><strong><?= h_inst($c['name']) ?></strong><?php if (!empty($c['cohort_label'])): ?><br><small style="color:#66809a;"><?= h_inst($c['cohort_label']) ?></small><?php endif; ?></td>
                        <td><?= h_inst($c['programme_name'] ?: '—') ?></td>
                        <td style="white-space:nowrap;"><?= h_inst($c['academic_year'] ?: '—') ?></td>
                        <td><?= (int)$c['learner_count'] ?> / <?= $c['max_students'] !== null ? (int)$c['max_students'] : '—' ?></td>
                        <td><span style="white-space:nowrap;"><?= h_inst($c['start_date'] ?: '—') ?></span> – <span style="white-space:nowrap;"><?= h_inst($c['end_date'] ?: '—') ?></span></td>
                        <td><?= (int) $c['faculty_count'] ?></td>
                        <td><?= (int) $c['progress'] ?>%</td>
                        <td><?= h_inst(ucfirst((string) $c['status'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <!-- ISSUED INVITATIONS -->
    <?php if (!empty($invitations)): ?>
    <section class="inst-panel">
        <div class="inst-eyebrow">STAFF &amp; LEGACY INVITATION LOG</div>
        <h2 style="margin:8px 0 12px;">Issued invitations (<?= count($invitations) ?>)</h2>
        <table class="inst-table">
            <thead><tr><th>Email</th><th>Role</th><th>Cohort</th><th>Status</th><th>Expires (UTC)</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($invitations as $inv): ?>
                <tr>
                    <td><?= h_inst($inv['email']) ?></td>
                    <td><?= h_inst(ucfirst((string) $inv['target_role'])) ?></td>
                    <td><?= h_inst($inv['class_name'] ?: '—') ?></td>
                    <td><?= h_inst(ucfirst((string) $inv['status'])) ?></td>
                    <td><?= h_inst($inv['expires_at']) ?></td>
                    <td>
                        <?php if ($inv['status'] === 'pending'): ?>
                            <form method="POST" action="institution-cohort.php" style="display:inline;">
                                <input type="hidden" name="csrf_token" value="<?= h_inst(csrf_token()) ?>">
                                <input type="hidden" name="action" value="revoke_invitation">
                                <input type="hidden" name="invitation_id" value="<?= (int) $inv['id'] ?>">
                                <button type="submit" class="inst-btn danger">Revoke</button>
                            </form>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>

    <!-- ENROLLED STUDENTS -->
    <section class="inst-panel">
        <div class="inst-eyebrow">ENROLLED LEARNERS</div>
        <h2 style="margin:8px 0 12px;">Institution students (<?= count($enrolledStudents) ?>)</h2>
        <?php if (empty($enrolledStudents)): ?>
            <p style="color:#66809a;">No students enrolled in your cohorts yet.</p>
        <?php else: ?>
            <table class="inst-table">
                <thead><tr><th>Student</th><th>Email</th><th>Cohort</th><th>Enrollment</th><th>Guardian Auth</th><th>Manage</th></tr></thead>
                <tbody>
                <?php foreach ($enrolledStudents as $stu):
                    $stuConsent = $consentService->getStudentConsentSummary((int) $stu['id']);
                ?>
                    <tr>
                        <td><?= h_inst($stu['full_name']) ?></td>
                        <td><?= h_inst($stu['email']) ?></td>
                        <td><?= h_inst($stu['class_name']) ?></td>
                        <td><?= h_inst(ucfirst((string) $stu['enrollment_status'])) ?></td>
                        <td>
                            <?php if ($stuConsent['guardian_authorized']): ?>
                                <span style="color:#079db2;font-weight:700;">Verified</span>
                            <?php else: ?>
                                <span style="color:#b35c4b;font-weight:700;">Pending</span>
                                <form method="POST" action="institution-cohort.php" style="margin-top:6px;">
                                    <input type="hidden" name="csrf_token" value="<?= h_inst(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="record_guardian_authorization">
                                    <input type="hidden" name="student_user_id" value="<?= (int) $stu['id'] ?>">
                                    <button type="submit" class="inst-btn" style="padding:4px 9px;font-size:11px;">Verify On File</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td><span style="color:#66809a;font-size:12px;">Faculty approval controls enrollment</span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
