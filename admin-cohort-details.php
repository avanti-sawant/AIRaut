<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('admin');

function cohort_detail_escape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$classId = filter_input(INPUT_GET, 'class_id', FILTER_VALIDATE_INT);
if (!$classId || $classId < 1) {
    http_response_code(400);
    exit('Invalid class ID. Please return to the cohort directory and select a cohort.');
}

// Detect the institution-code column used by this database. Some AIraut
// schema versions use `institution_code`; others use `code`.
$institutionColumns = [];
$columnsResult = $conn->query("SHOW COLUMNS FROM institutions");
if ($columnsResult) {
    while ($column = $columnsResult->fetch_assoc()) {
        $institutionColumns[] = $column['Field'];
    }
    $columnsResult->free();
}

if (in_array('institution_code', $institutionColumns, true)) {
    $institutionCodeSelect = 'i.institution_code';
    $institutionCodeGroupBy = 'i.institution_code';
} elseif (in_array('code', $institutionColumns, true)) {
    $institutionCodeSelect = 'i.code';
    $institutionCodeGroupBy = 'i.code';
} else {
    $institutionCodeSelect = "''";
    $institutionCodeGroupBy = 'i.name';
}

$sql = "
    SELECT
        c.id,
        c.name,
        c.academic_year,
        c.cohort_label,
        c.status,
        c.created_at,
        c.institution_id,
        c.programme_id,
        i.name AS institution_name,
        {$institutionCodeSelect} AS institution_code,
        p.name AS programme_name,
        COUNT(DISTINCT CASE
            WHEN se.status = 'active' THEN se.student_user_id
        END) AS active_student_count,
        COUNT(DISTINCT se.student_user_id) AS total_student_count
    FROM classes c
    INNER JOIN institutions i ON i.id = c.institution_id
    LEFT JOIN programmes p ON p.id = c.programme_id
    LEFT JOIN student_enrollments se ON se.class_id = c.id
    WHERE c.id = ?
    GROUP BY
        c.id, c.name, c.academic_year, c.cohort_label, c.status,
        c.created_at, c.institution_id, c.programme_id,
        i.name, {$institutionCodeGroupBy}, p.name
    LIMIT 1
";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    http_response_code(500);
    exit('Unable to load cohort details.');
}
$stmt->bind_param('i', $classId);
if (!$stmt->execute()) {
    $stmt->close();
    http_response_code(500);
    exit('Unable to load cohort details.');
}
$cohort = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$cohort) {
    http_response_code(404);
    exit('Cohort not found. It may have been removed.');
}

$students = [];
$studentSql = "
    SELECT u.id, u.full_name, u.email, se.status, se.enrolled_at
    FROM student_enrollments se
    INNER JOIN users u ON u.id = se.student_user_id
    WHERE se.class_id = ?
    ORDER BY u.full_name ASC
";
$studentStmt = $conn->prepare($studentSql);
if ($studentStmt) {
    $studentStmt->bind_param('i', $classId);
    if ($studentStmt->execute()) {
        $studentResult = $studentStmt->get_result();
        while ($row = $studentResult->fetch_assoc()) {
            $students[] = $row;
        }
    }
    $studentStmt->close();
}

$faculty = [];
$facultySql = "
    SELECT DISTINCT u.id, u.full_name, u.email, fa.status
    FROM faculty_assignments fa
    INNER JOIN users u ON u.id = fa.faculty_user_id
    WHERE fa.class_id = ?
    ORDER BY u.full_name ASC
";
$facultyStmt = $conn->prepare($facultySql);
if ($facultyStmt) {
    $facultyStmt->bind_param('i', $classId);
    if ($facultyStmt->execute()) {
        $facultyResult = $facultyStmt->get_result();
        while ($row = $facultyResult->fetch_assoc()) {
            $faculty[] = $row;
        }
    }
    $facultyStmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= cohort_detail_escape($cohort['name']) ?> | AIraut Admin</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .cohort-detail-page { max-width: 1120px; margin: 0 auto; padding: 48px 28px 72px; }
        .cohort-detail-top { display:flex; justify-content:space-between; align-items:flex-start; gap:24px; flex-wrap:wrap; }
        .cohort-detail-top h1 { margin:0 0 12px; color:#163654; font-size:clamp(36px,5vw,64px); line-height:1.08; }
        .cohort-detail-muted { color:#66809a; margin:0; }
        .cohort-detail-stats { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:14px; margin:34px 0; }
        .cohort-detail-stat { padding:24px; border:1px solid #d9dfe2; background:#fff; }
        .cohort-detail-stat span { display:block; color:#66809a; margin-bottom:12px; }
        .cohort-detail-stat strong { display:block; color:#163654; font-size:32px; }
        .cohort-detail-panel { border:1px solid #d9dfe2; background:#fff; padding:28px; margin-top:22px; }
        .cohort-detail-panel h2 { margin:0 0 18px; color:#163654; font-size:25px; }
        .cohort-detail-row { display:grid; grid-template-columns:220px minmax(0,1fr); gap:16px; padding:14px 0; border-bottom:1px solid #e1e7eb; }
        .cohort-detail-row:last-child { border-bottom:0; }
        .cohort-detail-row .label { color:#66809a; }
        .cohort-detail-table { width:100%; border-collapse:collapse; }
        .cohort-detail-table th,.cohort-detail-table td { text-align:left; padding:14px 10px; border-bottom:1px solid #e1e7eb; vertical-align:top; }
        .cohort-detail-table th { color:#486581; font-size:12px; letter-spacing:1px; text-transform:uppercase; }
        .cohort-detail-badge { display:inline-block; padding:7px 10px; background:#e3f2eb; color:#008892; font-size:12px; font-weight:700; }
        .cohort-detail-badge.inactive,.cohort-detail-badge.withdrawn,.cohort-detail-badge.completed { background:#eeeeec; color:#69747b; }
        .cohort-detail-empty { color:#66809a; padding:18px 0; }
        @media(max-width:700px) {
            .cohort-detail-stats { grid-template-columns:repeat(2,minmax(0,1fr)); }
            .cohort-detail-row { grid-template-columns:1fr; gap:6px; }
            .cohort-detail-panel { padding:18px; overflow-x:auto; }
        }
    </style>
    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v7.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v8.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v9.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v10.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
</head>
<body>
<header class="platform-header">
    <a href="admin-dashboard.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a>
    <div class="platform-header-right">
        <span class="platform-role">ADMIN</span>
        <a href="admin-cohorts.php" class="platform-back">Back to cohorts</a>
    </div>
</header>
<main class="cohort-detail-page">
    <section class="cohort-detail-top">
        <div>
            <p class="platform-eyebrow">Cohort details</p>
            <h1><?= cohort_detail_escape($cohort['name']) ?>.</h1>
            <p class="cohort-detail-muted">
                Class ID · CLS-<?= str_pad((string) $cohort['id'], 3, '0', STR_PAD_LEFT) ?>
                <?php if (!empty($cohort['academic_year'])): ?> · <?= cohort_detail_escape($cohort['academic_year']) ?><?php endif; ?>
            </p>
        </div>
    </section>

    <section class="cohort-detail-stats">
        <div class="cohort-detail-stat"><span>Active students</span><strong><?= (int) $cohort['active_student_count'] ?></strong></div>
        <div class="cohort-detail-stat"><span>Total enrollments</span><strong><?= (int) $cohort['total_student_count'] ?></strong></div>
        <div class="cohort-detail-stat"><span>Assigned faculty</span><strong><?= count($faculty) ?></strong></div>
        <div class="cohort-detail-stat"><span>Status</span><strong style="font-size:24px"><?= cohort_detail_escape(ucfirst($cohort['status'])) ?></strong></div>
    </section>

    <section class="cohort-detail-panel">
        <h2>Cohort information</h2>
        <div class="cohort-detail-row"><span class="label">Cohort name</span><span><?= cohort_detail_escape($cohort['name']) ?></span></div>
        <div class="cohort-detail-row"><span class="label">Institution</span><span><?= cohort_detail_escape($cohort['institution_name']) ?><?php if (!empty($cohort['institution_code'])): ?> · <?= cohort_detail_escape($cohort['institution_code']) ?><?php endif; ?></span></div>
        <div class="cohort-detail-row"><span class="label">Programme</span><span><?= cohort_detail_escape($cohort['programme_name'] ?? 'No programme assigned') ?></span></div>
        <div class="cohort-detail-row"><span class="label">Academic year</span><span><?= cohort_detail_escape($cohort['academic_year'] ?? 'Not provided') ?></span></div>
        <div class="cohort-detail-row"><span class="label">Cohort label</span><span><?= cohort_detail_escape($cohort['cohort_label'] ?? 'Not provided') ?></span></div>
        <div class="cohort-detail-row"><span class="label">Created</span><span><?= cohort_detail_escape($cohort['created_at'] ?? 'Not available') ?></span></div>
    </section>

    <section class="cohort-detail-panel">
        <h2>Enrolled students</h2>
        <?php if ($students): ?>
            <table class="cohort-detail-table">
                <thead><tr><th>Student</th><th>Email</th><th>Status</th><th>Enrolled</th></tr></thead>
                <tbody>
                <?php foreach ($students as $student): ?>
                    <tr>
                        <td><?= cohort_detail_escape($student['full_name']) ?></td>
                        <td><?= cohort_detail_escape($student['email'] ?? 'Not provided') ?></td>
                        <td><span class="cohort-detail-badge <?= cohort_detail_escape($student['status']) ?>"><?= cohort_detail_escape(ucfirst($student['status'])) ?></span></td>
                        <td><?= cohort_detail_escape($student['enrolled_at'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="cohort-detail-empty">No students are enrolled in this cohort yet.</p>
        <?php endif; ?>
    </section>

    <section class="cohort-detail-panel">
        <h2>Assigned faculty</h2>
        <?php if ($faculty): ?>
            <table class="cohort-detail-table">
                <thead><tr><th>Faculty member</th><th>Email</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($faculty as $member): ?>
                    <tr>
                        <td><?= cohort_detail_escape($member['full_name']) ?></td>
                        <td><?= cohort_detail_escape($member['email'] ?? 'Not provided') ?></td>
                        <td><span class="cohort-detail-badge <?= cohort_detail_escape($member['status']) ?>"><?= cohort_detail_escape(ucfirst($member['status'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="cohort-detail-empty">No faculty members are assigned to this cohort yet.</p>
        <?php endif; ?>
    </section>
</main>
<footer class="platform-footer">
    <div><strong>AIraut</strong><span>Future Readiness Development System</span></div>
    <span>ADMIN · COHORT DETAILS</span>
</footer>
</body>
</html>
