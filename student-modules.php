<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';
require_student_cohort($conn);
$userId = (int) current_user_id();

$sql = "
    SELECT m.id AS module_id, m.module_number, m.title AS module_title,
           m.description AS module_description, m.status AS module_status,
           COUNT(DISTINCT a.id) AS activity_slots,
           COUNT(DISTINCT CASE WHEN a.status = 'published' AND aa.status = 'open' THEN a.id END) AS released_count,
           COUNT(DISTINCT CASE WHEN a.status = 'published' AND latest.faculty_decision = 'approved' THEN a.id END) AS approved_count
    FROM student_enrollments se
    INNER JOIN classes c ON c.id = se.class_id
    INNER JOIN modules m ON m.programme_id = c.programme_id
    LEFT JOIN activities a ON a.module_id = m.id
    LEFT JOIN activity_assignments aa ON aa.activity_id = a.id AND aa.class_id = c.id
    LEFT JOIN (
        SELECT s1.assignment_id, s1.student_user_id, s1.faculty_decision
        FROM submissions s1
        INNER JOIN (
            SELECT assignment_id, student_user_id, MAX(id) AS latest_id
            FROM submissions GROUP BY assignment_id, student_user_id
        ) s2 ON s2.latest_id = s1.id
    ) latest ON latest.assignment_id = aa.id AND latest.student_user_id = se.student_user_id
    WHERE se.student_user_id = ? AND se.status = 'active' AND c.status = 'active'
      AND m.status <> 'archived'
    GROUP BY m.id, m.module_number, m.title, m.description, m.status
    ORDER BY m.module_number
";
$stmt=$conn->prepare($sql); $stmt->bind_param('i',$userId); $stmt->execute();
$modules=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
$completed=0; $approvedTotal=0; $slotTotal=0;
foreach($modules as &$m){
    $slots=(int)$m['activity_slots']; $approved=(int)$m['approved_count'];
    $m['completed']=($slots===2 && $approved>=2);
    if($m['completed']) $completed++;
    $approvedTotal += min($approved,$slots); $slotTotal += $slots;
    $m['percent']=$slots>0?(int)round(min($approved,$slots)/$slots*100):0;
    $m['state']=$m['module_status']==='draft'?'Being prepared':($m['completed']?'Completed':((int)$m['released_count']>0?'In progress':'Not started'));
}
unset($m);
$overall=$modules?(int)round($completed/6*100):0;
function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>My Modules · AIraut</title><link rel="stylesheet" href="style.css"><style>
.modules-page{min-height:100vh;background:#faf9f5;color:#102a43;padding-bottom:70px}.modules-top{position:relative;z-index:20;background:#faf9f5;padding:24px 5vw;display:flex;align-items:center;justify-content:space-between;gap:20px;flex-wrap:wrap}.modules-top img{width:105px}.modules-links{display:flex;gap:22px;flex-wrap:wrap}.modules-links a{color:#102a43;text-decoration:none;font-weight:700}.modules-wrap{position:relative;z-index:1;max-width:1180px;margin:0 auto;padding:28px 5vw 45px}.eyebrow-v6{color:#008892;font-size:12px;font-weight:800;letter-spacing:3px}.modules-hero{padding:34px 0 28px;min-width:0}.modules-hero h1{font-size:clamp(38px,6vw,72px);line-height:1.08;overflow-wrap:normal;letter-spacing:-2px;margin:15px 0}.modules-hero h1 span{color:#008892}.modules-hero p{max-width:760px;color:#526477;line-height:1.7;font-size:17px}.summary{background:white;border:1px solid #e4e9e5;border-radius:18px;padding:24px;display:flex;gap:28px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin:20px 0 30px}.stat strong{display:block;font-size:28px}.stat small{color:#667788}.track{height:8px;background:#e9efed;border-radius:20px;overflow:hidden;margin-top:9px}.fill{height:100%;background:#008892}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.card-v6{background:#fff;border:1px solid #e4e9e5;border-radius:18px;padding:24px;display:flex;flex-direction:column;min-height:220px}.card-top,.card-meta{display:flex;justify-content:space-between;gap:12px;align-items:center}.number{color:#008892;font-weight:800;font-size:12px;letter-spacing:2px}.state{font-size:12px;background:#f1f5f3;padding:7px 11px;border-radius:30px}.card-v6 h2{margin:20px 0 8px;font-size:25px}.card-v6 p{color:#617486;line-height:1.6}.card-bottom{margin-top:auto}.card-meta{font-size:13px;color:#536678}.card-v6 a{display:inline-block;margin-top:15px;color:#008892;font-weight:800;text-decoration:none}.empty{background:white;border:1px dashed #cbd6d2;padding:30px;border-radius:16px;color:#526477}@media(max-width:700px){.modules-top{padding:18px 5vw}.modules-links{gap:14px}.modules-wrap{padding:24px 5vw 40px}.grid{grid-template-columns:1fr}.modules-hero{padding-top:24px}.modules-hero h1{letter-spacing:-1.2px}.card-v6{padding:20px}.card-top,.card-meta{align-items:flex-start;flex-wrap:wrap}}
</style>    <link rel="stylesheet" href="assets/css/airaut-design-system.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v7.css">
    <link rel="stylesheet" href="assets/css/airaut-experience-v8.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v9.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v10.css">
  <link rel="stylesheet" href="assets/css/airaut-experience-v11.css">
</head><body class="modules-page"><header class="modules-top"><a href="student-dashboard.php"><img src="assets/airaut-logo.png" alt="AIraut"></a><nav class="modules-links"><a href="student-dashboard.php">Dashboard</a><a href="student-activities.php">My Activities</a><a href="logout.php">Logout</a></nav></header><main class="modules-wrap"><section class="modules-hero"><div class="eyebrow-v6">YOUR FUTURE READINESS JOURNEY</div><h1>Six modules. <span>One readiness journey.</span></h1><p>Explore the five Future Readiness pillars and bring them together through a Capstone Project. Your faculty will release activities as your class progresses.</p></section>
<section class="summary"><div class="stat"><strong><?= $completed ?>/6</strong><small>Modules completed</small></div><div class="stat"><strong><?= $approvedTotal ?>/<?= $slotTotal ?></strong><small>Activities approved</small></div><div style="flex:1;min-width:180px"><div class="card-meta"><span>Overall module progress</span><strong><?= $overall ?>%</strong></div><div class="track"><div class="fill" style="width:<?= $overall ?>%"></div></div></div></section>
<?php if(!$modules): ?><div class="empty">Your modules will appear here once your active class is connected to the AIraut Future Readiness programme.</div><?php else: ?><section class="grid"><?php foreach($modules as $m): ?><article class="card-v6"><div class="card-top"><span class="number">MODULE <?= (int)$m['module_number'] ?></span><span class="state"><?= h($m['state']) ?></span></div><h2><?= h($m['module_title']) ?></h2><p><?= h($m['module_description'] ?: 'Build practical capabilities through real-world activities, reflection and guided experiences.') ?></p><div class="card-bottom"><div class="card-meta"><span><?= (int)$m['approved_count'] ?> of 2 activities approved</span><strong><?= (int)$m['percent'] ?>%</strong></div><div class="track"><div class="fill" style="width:<?= (int)$m['percent'] ?>%"></div></div><a href="student-module.php?module_id=<?= (int)$m['module_id'] ?>">Explore module →</a></div></article><?php endforeach; ?></section><?php endif; ?></main></body></html>
