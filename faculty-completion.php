<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';
require_role('faculty');

$userId = (int) current_user_id();
$sql = "
    SELECT
        c.id AS class_id,
        c.name AS class_name,
        u.id AS student_id,
        u.full_name AS student_name,
        m.id AS module_id,
        m.module_number,
        m.title AS module_title,
        COUNT(DISTINCT CASE
            WHEN a.status = 'published'
             AND aa.status IN ('open','closed')
             AND aa.released_at IS NOT NULL
            THEN a.id END) AS released_activity_count,
        COUNT(DISTINCT CASE
            WHEN a.status = 'published'
             AND aa.status IN ('open','closed')
             AND aa.released_at IS NOT NULL
             AND s.faculty_decision = 'approved'
            THEN a.id END) AS approved_activity_count
    FROM faculty_assignments fa
    INNER JOIN classes c
        ON c.id = fa.class_id AND c.status = 'active'
    INNER JOIN student_enrollments se
        ON se.class_id = c.id AND se.status = 'active'
    INNER JOIN users u
        ON u.id = se.student_user_id AND u.status = 'active'
    CROSS JOIN modules m
    LEFT JOIN activities a
        ON a.module_id = m.id
    LEFT JOIN activity_assignments aa
        ON aa.activity_id = a.id
       AND aa.class_id = c.id
       AND aa.status IN ('open','closed')
       AND aa.released_at IS NOT NULL
    LEFT JOIN submissions s
        ON s.assignment_id = aa.id
       AND s.student_user_id = u.id
       AND s.faculty_decision = 'approved'
    WHERE fa.faculty_user_id = ?
      AND fa.status = 'active'
    GROUP BY c.id, c.name, u.id, u.full_name, m.id, m.module_number, m.title
    ORDER BY c.name, u.full_name, m.module_number
";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log('Faculty completion query preparation failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load module completion. Please try again later.');
}
$stmt->bind_param('i', $userId);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$learners = [];
$completedModules = 0;
foreach ($rows as $row) {
    $key = $row['class_id'] . ':' . $row['student_id'];
    if (!isset($learners[$key])) {
        $learners[$key] = [
            'class_name' => $row['class_name'],
            'student_name' => $row['student_name'],
            'modules' => [],
            'completed' => 0
        ];
    }
    $released = (int) $row['released_activity_count'];
    $approved = (int) $row['approved_activity_count'];
    $isComplete = ($released === 2 && $approved === 2);
    $status = $isComplete ? 'Completed' : (($released === 0) ? 'Not yet released' : (($approved > 0) ? 'In progress' : 'Awaiting submissions/review'));
    $learners[$key]['modules'][] = [
        'number' => (int) $row['module_number'],
        'title' => $row['module_title'],
        'released' => $released,
        'approved' => $approved,
        'status' => $status
    ];
    if ($isComplete) {
        $learners[$key]['completed']++;
        $completedModules++;
    }
}
function h_completion($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Module Completion | AIraut</title>
<link rel="stylesheet" href="style.css">
<style>
body{margin:0;background:#faf9f5;color:#102a43}.wrap{max-width:1180px;margin:auto;padding:36px 5vw 70px}.top{display:flex;justify-content:space-between;gap:16px;align-items:center}.top a{color:#087f78;text-decoration:none;font-weight:700}.eyebrow{margin-top:55px;color:#008892;font-size:12px;font-weight:800;letter-spacing:2.5px}.hero h1{font-size:clamp(38px,5vw,60px);margin:12px 0}.hero p{color:#5b6f80;line-height:1.7;max-width:760px}.summary{background:#fff;border:1px solid #e3e9e5;border-radius:16px;padding:22px;margin:24px 0}.summary strong{font-size:28px;color:#087f78}.learner{background:#fff;border:1px solid #e3e9e5;border-radius:16px;padding:22px;margin:16px 0}.learner-head{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap}.muted{color:#637789;font-size:14px}.modules{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-top:18px}.module{border:1px solid #e5ebe7;border-radius:12px;padding:15px}.module h3{margin:0 0 8px;font-size:16px}.status{font-size:13px;color:#087f78;font-weight:700}.empty{background:white;border:1px solid #e3e9e5;border-radius:14px;padding:24px;margin-top:20px}@media(max-width:700px){.modules{grid-template-columns:1fr}.wrap{padding:25px 5vw}}
</style>    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v7.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v8.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v9.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v10.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
</head>
<body><main class="wrap">
<nav class="top"><a href="faculty-dashboard.php">← Faculty dashboard</a><a href="logout.php">Logout</a></nav>
<section class="hero"><div class="eyebrow">MODULE COMPLETION</div><h1>Recognise demonstrated growth.</h1><p>A module is complete only when both of its activities have been released to the learner and explicitly approved by faculty. Draft or unreleased activities do not count as completed.</p></section>
<div class="summary"><strong><?= (int) $completedModules ?></strong><div>Module completions across your assigned learners</div><p class="muted">Completion is calculated from released assignments and faculty approval decisions.</p></div>
<?php if (!$learners): ?><div class="empty"><h2>No assigned learners yet</h2><p class="muted">Learners in your active assigned classes will appear here.</p></div><?php else: ?>
<?php foreach ($learners as $learner): ?>
<section class="learner"><div class="learner-head"><div><h2><?= h_completion($learner['student_name']) ?></h2><p class="muted"><?= h_completion($learner['class_name']) ?></p></div><strong><?= (int) $learner['completed'] ?>/6 modules completed</strong></div>
<div class="modules"><?php foreach ($learner['modules'] as $module): ?><article class="module"><h3><?= (int) $module['number'] ?>. <?= h_completion($module['title']) ?></h3><div class="status"><?= h_completion($module['status']) ?></div><p class="muted"><?= (int) $module['approved'] ?>/2 activities approved · <?= (int) $module['released'] ?>/2 released</p></article><?php endforeach; ?></div>
</section>
<?php endforeach; ?>
<?php endif; ?>
</main></body></html>
