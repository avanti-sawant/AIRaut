
<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('admin');

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$studentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$studentId || $studentId < 1) {
    http_response_code(400);
    exit('Invalid student ID.');
}

$stmt = $conn->prepare("
    SELECT
        u.id AS user_id,
        u.full_name,
        u.username AS student_code,
        u.email,
        u.status AS user_status,
        i.name AS institution_name,
        i.code AS institution_code,
        c.name AS class_name,
        c.academic_year,
        c.cohort_label,
        se.status AS enrollment_status,
        p.name AS programme_name
    FROM users u
    INNER JOIN user_roles ur ON ur.user_id = u.id
    INNER JOIN roles r ON r.id = ur.role_id
        AND r.code = 'student'
    LEFT JOIN student_enrollments se ON se.student_user_id = u.id
    LEFT JOIN classes c ON c.id = se.class_id
    LEFT JOIN institutions i ON i.id = c.institution_id
    LEFT JOIN programmes p ON p.id = c.programme_id
    WHERE u.id = ?
    LIMIT 1
");

$stmt->bind_param('i', $studentId);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$student) {
    http_response_code(404);
    exit('Student not found.');
}

$status = (
    $student['user_status'] === 'active'
    && $student['enrollment_status'] === 'active'
) ? 'Active' : 'Inactive';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Student Details | AIraut</title>
    <style>
        body {
            margin: 0;
            background: #faf9f5;
            color: #102a43;
            font-family: Arial, sans-serif;
        }
        main {
            max-width: 1100px;
            margin: 70px auto;
            padding: 24px;
        }
        .eyebrow {
            color: #008892;
            font-weight: bold;
            letter-spacing: 4px;
            text-transform: uppercase;
        }
        h1 {
            font-size: clamp(42px, 7vw, 76px);
            margin: 16px 0;
        }
        .card {
            margin-top: 32px;
            padding: 28px;
            border: 1px solid #d5dce0;
            background: #fffefa;
        }
        .details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 24px;
        }
        .label {
            color: #627d98;
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 2px;
            text-transform: uppercase;
        }
        .value {
            margin-top: 8px;
            font-size: 18px;
            overflow-wrap: anywhere;
        }
        a {
            color: #008892;
            font-weight: bold;
            text-decoration: none;
        }
        .back {
            display: inline-block;
            margin-top: 28px;
        }
        @media (max-width: 600px) {
            .details { grid-template-columns: 1fr; }
            main { margin: 30px auto; }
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
<main>
    <div class="eyebrow">System Management · Student Record</div>
    <h1><?= h($student['full_name']) ?>.</h1>
    <p>Student account and class enrollment details.</p>

    <section class="card">
        <div class="details">
            <div>
                <div class="label">User ID</div>
                <div class="value"><?= (int)$student['user_id'] ?></div>
            </div>
            <div>
                <div class="label">Student Code</div>
                <div class="value"><?= h($student['student_code'] ?? '—') ?></div>
            </div>
            <div>
                <div class="label">Status</div>
                <div class="value"><?= h($status) ?></div>
            </div>
            <div>
                <div class="label">Email</div>
                <div class="value"><?= h($student['email']) ?></div>
            </div>
            <div>
                <div class="label">Institution</div>
                <div class="value"><?= h($student['institution_name'] ?? 'Not assigned') ?></div>
            </div>
            <div>
                <div class="label">Institution Code</div>
                <div class="value"><?= h($student['institution_code'] ?? '—') ?></div>
            </div>
            <div>
                <div class="label">Class</div>
                <div class="value"><?= h($student['class_name'] ?? 'Not enrolled') ?></div>
            </div>
            <div>
                <div class="label">Programme</div>
                <div class="value"><?= h($student['programme_name'] ?? 'Not assigned') ?></div>
            </div>
            <div>
                <div class="label">Academic Year</div>
                <div class="value"><?= h($student['academic_year'] ?? '—') ?></div>
            </div>
            <div>
                <div class="label">Cohort Label</div>
                <div class="value"><?= h($student['cohort_label'] ?? '—') ?></div>
            </div>
        </div>
    </section>

    <a class="back" href="admin-students.php">← Back to Students</a>
</main>
</body>
</html>
