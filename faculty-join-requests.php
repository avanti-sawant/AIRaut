<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';
require_role('faculty');
$userId=(int)current_user_id(); $message=''; $error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf_token(); $requestId=(int)($_POST['request_id']??0); $decision=(string)($_POST['decision']??'');
    if ($requestId<1 || !in_array($decision,['approve','reject'],true)) $error='Invalid approval action.';
    else {
        $conn->begin_transaction();
        try {
            $q=$conn->prepare("SELECT r.id,r.class_id,r.institution_id,r.student_user_id,c.max_students,c.end_date FROM cohort_join_requests r INNER JOIN classes c ON c.id=r.class_id INNER JOIN faculty_assignments fa ON fa.class_id=c.id AND fa.faculty_user_id=? AND fa.status='active' WHERE r.id=? AND r.status='pending' AND c.status='active' FOR UPDATE");
            $q->bind_param('ii',$userId,$requestId); $q->execute(); $r=$q->get_result()->fetch_assoc(); $q->close();
            if (!$r) throw new RuntimeException('This request is no longer pending or you are not assigned to its cohort.');
            $classId=(int)$r['class_id']; $institutionId=(int)$r['institution_id']; $studentId=(int)$r['student_user_id'];
            if ($decision==='approve') {
                if (!empty($r['end_date']) && $r['end_date']<gmdate('Y-m-d')) throw new RuntimeException('This cohort has expired and cannot accept new students.');
                $count=$conn->prepare("SELECT COUNT(*) AS n FROM student_enrollments WHERE class_id=? AND status='active'"); $count->bind_param('i',$classId); $count->execute(); $n=(int)$count->get_result()->fetch_assoc()['n']; $count->close();
                if ($r['max_students']!==null && $n >= (int)$r['max_students']) throw new RuntimeException('The cohort has reached its Admin-defined student capacity.');
                $en=$conn->prepare("INSERT INTO student_enrollments(class_id,student_user_id,status) VALUES(?,?,'active') ON DUPLICATE KEY UPDATE status='active',enrolled_at=NOW()"); $en->bind_param('ii',$classId,$studentId); $en->execute(); $enrollmentId=(int)$en->insert_id; $en->close();
                $im=$conn->prepare("INSERT INTO institution_members(institution_id,user_id,membership_role,status) VALUES(?,?,'student','active') ON DUPLICATE KEY UPDATE status='active'"); $im->bind_param('ii',$institutionId,$studentId); $im->execute(); $im->close();
                $up=$conn->prepare("UPDATE cohort_join_requests SET status='accepted',reviewed_by_faculty_id=?,reviewed_at=NOW(),approved_enrollment_id=? WHERE id=? AND status='pending'"); $up->bind_param('iii',$userId,$enrollmentId,$requestId); $up->execute(); if(!$up->affected_rows) throw new RuntimeException('Request status changed; refresh and try again.'); $up->close();
                $message='Student approved and enrolled successfully.';
            } else {
                $up=$conn->prepare("UPDATE cohort_join_requests SET status='rejected',reviewed_by_faculty_id=?,reviewed_at=NOW() WHERE id=? AND status='pending'"); $up->bind_param('ii',$userId,$requestId); $up->execute(); $up->close(); $message='Student request rejected.';
            }
            $conn->commit();
        } catch(Throwable $e) { $conn->rollback(); $error=$e->getMessage(); }
    }
}
$q=$conn->prepare("SELECT r.id,r.student_full_name,r.student_email,r.student_phone,r.created_at,c.name AS cohort_name,c.max_students,(SELECT COUNT(*) FROM student_enrollments se WHERE se.class_id=c.id AND se.status='active') AS enrolled_count,i.name AS institution_name FROM cohort_join_requests r INNER JOIN classes c ON c.id=r.class_id INNER JOIN institutions i ON i.id=r.institution_id INNER JOIN faculty_assignments fa ON fa.class_id=c.id AND fa.faculty_user_id=? AND fa.status='active' WHERE r.status='pending' ORDER BY r.created_at ASC");
$q->bind_param('i',$userId); $q->execute(); $requests=$q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();
function hreq($v){return htmlspecialchars((string)($v??''),ENT_QUOTES,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Student Join Requests | AIraut</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="assets/css/airaut-design-system.css"><link rel="stylesheet" href="assets/css/airaut-experience-v11.css"><style>.req-wrap{max-width:1100px;margin:48px auto;padding:28px}.req-card{background:#fffefa;border:1px solid #d9d5cb;border-radius:16px;padding:20px;margin:14px 0}.req-actions{display:flex;gap:10px;margin-top:14px}.req-actions button{border:0;padding:11px 18px;border-radius:24px;background:#102a43;color:white;font-weight:700;cursor:pointer}.req-actions .reject{background:#8d5146}.notice{padding:14px;background:#eef7f6;border-left:3px solid #008892;margin:15px 0}.err{padding:14px;background:#fff7f4;border-left:3px solid #b35c4b;margin:15px 0}</style></head><body style="background:#faf9f5"><header class="platform-header"><a href="faculty-dashboard.php" class="platform-brand"><img src="assets/airaut-logo.png" alt="AIraut"></a><div class="platform-header-right"><span class="platform-role">FACULTY FACILITATOR</span><a class="platform-back" href="faculty-cohort.php">← My Cohorts</a></div></header><main class="req-wrap"><p class="platform-eyebrow">FACULTY APPROVAL</p><h1>Student join requests</h1><p style="color:#526777">Review requests only for cohorts assigned to you. Approval enrolls the student; rejection denies cohort access.</p><?php if($message):?><div class="notice"><?=hreq($message)?></div><?php endif;?><?php if($error):?><div class="err"><?=hreq($error)?></div><?php endif;?><?php if(!$requests):?><div class="req-card">There are no pending student requests for your assigned cohorts.</div><?php endif;?><?php foreach($requests as $r):?><article class="req-card"><h2><?=hreq($r['student_full_name'])?></h2><p><?=hreq($r['student_email'])?> · <?=hreq($r['student_phone'])?></p><p><strong>Cohort:</strong> <?=hreq($r['cohort_name'])?> · <?=hreq($r['institution_name'])?></p><p><strong>Capacity:</strong> <?= (int)$r['enrolled_count']?> / <?= $r['max_students']===null?'No limit':(int)$r['max_students']?></p><small>Requested: <?=hreq($r['created_at'])?></small><div class="req-actions"><form method="post"><input type="hidden" name="csrf_token" value="<?=hreq(csrf_token())?>"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><button name="decision" value="approve">Approve &amp; Enroll</button></form><form method="post"><input type="hidden" name="csrf_token" value="<?=hreq(csrf_token())?>"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><button class="reject" name="decision" value="reject">Reject</button></form></div></article><?php endforeach;?></main></body></html>
