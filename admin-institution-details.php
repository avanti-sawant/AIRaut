<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';
require_role('admin');

$institutionId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$institutionId || $institutionId < 1) {
    http_response_code(400);
    exit('Invalid institution ID. Please return to the institution directory.');
}

$stmt = $conn->prepare('SELECT id, name, institution_type, code, contact_name, contact_email, status, created_at, updated_at FROM institutions WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $institutionId);
$stmt->execute();
$institution = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$institution) {
    http_response_code(404);
    exit('Institution not found. It may have been removed.');
}

$counts = ['classes' => 0, 'students' => 0, 'programmes' => 0, 'members' => 0];
$stmt = $conn->prepare('SELECT COUNT(*) AS total FROM classes WHERE institution_id = ?');
$stmt->bind_param('i', $institutionId); $stmt->execute();
$counts['classes'] = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0); $stmt->close();
$stmt = $conn->prepare("SELECT COUNT(DISTINCT se.student_user_id) AS total FROM classes c INNER JOIN student_enrollments se ON se.class_id = c.id WHERE c.institution_id = ? AND se.status = 'active'");
$stmt->bind_param('i', $institutionId); $stmt->execute();
$counts['students'] = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0); $stmt->close();
$stmt = $conn->prepare('SELECT COUNT(DISTINCT ip.programme_id) AS total FROM institution_programmes ip WHERE ip.institution_id = ?');
$stmt->bind_param('i', $institutionId); $stmt->execute();
$counts['programmes'] = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0); $stmt->close();
$stmt = $conn->prepare("SELECT COUNT(*) AS total FROM institution_members WHERE institution_id = ? AND status = 'active'");
$stmt->bind_param('i', $institutionId); $stmt->execute();
$counts['members'] = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0); $stmt->close();

function e($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }
$status = ucfirst((string)$institution['status']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($institution['name']) ?> | AIraut Admin</title>
<link rel="stylesheet" href="style.css">
<style>
.detail-wrap{max-width:1120px;margin:48px auto;padding:0 28px 64px;color:#102a43}.detail-top{display:flex;justify-content:space-between;align-items:center;gap:20px;flex-wrap:wrap}.detail-eyebrow{letter-spacing:.16em;text-transform:uppercase;color:#008892;font-weight:700;font-size:13px}.detail-wrap h1{font-size:clamp(36px,5vw,60px);margin:12px 0}.detail-muted{color:#627d98}.detail-back{color:#008892;text-decoration:none;font-weight:700}.detail-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:28px 0}.detail-card,.detail-panel{border:1px solid #d9e2ec;background:#fff;padding:22px}.detail-card span{display:block;color:#627d98;font-size:13px}.detail-card strong{display:block;font-size:32px;margin-top:8px}.detail-panel{margin-top:18px}.detail-row{display:grid;grid-template-columns:200px 1fr;gap:16px;padding:13px 0;border-bottom:1px solid #e5eaf0}.detail-row:last-child{border-bottom:0}.detail-label{color:#627d98}.detail-value{overflow-wrap:anywhere}@media(max-width:700px){.detail-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.detail-row{grid-template-columns:1fr;gap:4px}}
</style>
    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v7.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v8.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v9.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v10.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
</head>
<body>
<header class="platform-header"><a href="admin-dashboard.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a><div class="platform-header-right"><span class="platform-role">ADMIN</span><a href="admin-dashboard.php" class="platform-back">Dashboard</a></div></header>
<main class="detail-wrap">
<div class="detail-top"><div><p class="detail-eyebrow">Institution details</p><h1><?= e($institution['name']) ?>.</h1><p class="detail-muted">Institution ID · <?= e($institution['code'] ?: ('AIR-' . str_pad((string)$institution['id'], 3, '0', STR_PAD_LEFT))) ?></p></div><a class="detail-back" href="admin-institutions.php">← Back to institutions</a></div>
<section class="detail-grid">
<div class="detail-card"><span>Classes</span><strong><?= $counts['classes'] ?></strong></div>
<div class="detail-card"><span>Active students</span><strong><?= $counts['students'] ?></strong></div>
<div class="detail-card"><span>Programmes</span><strong><?= $counts['programmes'] ?></strong></div>
<div class="detail-card"><span>Active members</span><strong><?= $counts['members'] ?></strong></div>
</section>
<section class="detail-panel"><h2>Institution information</h2>
<div class="detail-row"><div class="detail-label">Institution name</div><div class="detail-value"><?= e($institution['name']) ?></div></div>
<div class="detail-row"><div class="detail-label">Institution type</div><div class="detail-value"><?= e(ucfirst((string)$institution['institution_type'])) ?></div></div>
<div class="detail-row"><div class="detail-label">Contact person</div><div class="detail-value"><?= e($institution['contact_name'] ?: 'Not provided') ?></div></div>
<div class="detail-row"><div class="detail-label">Contact email</div><div class="detail-value"><?= e($institution['contact_email'] ?: 'Not provided') ?></div></div>
<div class="detail-row"><div class="detail-label">Status</div><div class="detail-value"><?= e($status) ?></div></div>
<div class="detail-row"><div class="detail-label">Created</div><div class="detail-value"><?= e($institution['created_at']) ?></div></div>
<div class="detail-row"><div class="detail-label">Last updated</div><div class="detail-value"><?= e($institution['updated_at']) ?></div></div>
</section>
</main>
</body>
</html>
