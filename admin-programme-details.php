<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('admin');

function programme_escape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$programmeId = filter_input(
    INPUT_GET,
    'programme_id',
    FILTER_VALIDATE_INT
);

if (!$programmeId || $programmeId < 1) {
    http_response_code(400);
    exit('Invalid programme ID. Please return to the programme directory.');
}

$sql = "
    SELECT
        p.id,
        p.name,
        p.status,
        CONCAT('PRG-', LPAD(p.id, 3, '0')) AS programme_code,
        COUNT(DISTINCT CASE
            WHEN c.status = 'active' THEN c.institution_id
        END) AS institution_count,
        COUNT(DISTINCT CASE
            WHEN c.status = 'active' THEN c.id
        END) AS class_count,
        COUNT(DISTINCT CASE
            WHEN se.status = 'active' AND u.status = 'active'
            THEN se.student_user_id
        END) AS student_count
    FROM programmes p
    LEFT JOIN classes c ON c.programme_id = p.id
    LEFT JOIN student_enrollments se ON se.class_id = c.id
    LEFT JOIN users u ON u.id = se.student_user_id
    WHERE p.id = ?
    GROUP BY p.id, p.name, p.status
    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    http_response_code(500);
    exit('Unable to prepare the programme details query. Check your database schema.');
}

$stmt->bind_param('i', $programmeId);
$stmt->execute();

$result = $stmt->get_result();
$programme = $result->fetch_assoc();

$stmt->close();

if (!$programme) {
    http_response_code(404);
    exit('Programme not found.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= programme_escape($programme['name']) ?> | AIraut Admin
    </title>

    <link rel="stylesheet" href="style.css">

    <style>
        .programme-page {
            max-width: 1120px;
            margin: auto;
            padding: 48px 28px 72px;
        }

        .programme-heading {
            margin-bottom: 32px;
        }

        .programme-heading h1 {
            color: #163654;
            font-size: clamp(32px, 5vw, 56px);
            margin: 12px 0;
        }

        .programme-muted {
            color: #66809a;
        }

        .programme-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin: 32px 0;
        }

        .programme-stat,
        .programme-panel {
            background: #fff;
            border: 1px solid #d9dfe2;
            padding: 24px;
        }

        .programme-stat span {
            display: block;
            color: #66809a;
            margin-bottom: 12px;
        }

        .programme-stat strong {
            color: #163654;
            font-size: 30px;
        }

        .programme-panel {
            margin-top: 20px;
        }

        .programme-panel h2 {
            color: #163654;
            margin-top: 0;
        }

        .programme-row {
            display: grid;
            grid-template-columns: 200px minmax(0, 1fr);
            gap: 16px;
            padding: 16px 0;
            border-bottom: 1px solid #e1e7eb;
        }

        .programme-row:last-child {
            border-bottom: none;
        }

        .programme-label {
            color: #66809a;
        }

        .programme-status {
            display: inline-block;
            padding: 7px 12px;
            background: #e3f2eb;
            color: #008892;
            font-weight: 700;
            border-radius: 4px;
        }

        .programme-back {
            display: inline-block;
            margin-top: 24px;
            color: #008892;
            font-weight: 700;
            text-decoration: none;
        }

        .programme-back:hover {
            text-decoration: underline;
        }

        @media (max-width: 800px) {
            .programme-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 520px) {
            .programme-page {
                padding: 28px 16px;
            }

            .programme-row {
                grid-template-columns: 1fr;
                gap: 6px;
            }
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
    <a href="admin-dashboard.php" class="platform-brand">
        <img src="assets/airaut-logo.png" alt="AIraut">
    </a>

    <div class="platform-header-right">
        <span class="platform-role">ADMIN</span>
        <a href="admin-programmes.php" class="platform-back">
            Back to programmes
        </a>
    </div>
</header>

<main class="programme-page">

    <section class="programme-heading">
        <p class="platform-eyebrow">PROGRAMME DETAILS</p>

        <h1>
            <?= programme_escape($programme['name']) ?>
        </h1>

        <p class="programme-muted">
            Programme ID ·
            <?= programme_escape($programme['programme_code']) ?>
        </p>
    </section>

    <section class="programme-stats">

        <div class="programme-stat">
            <span>Active institutions</span>
            <strong>
                <?= (int) $programme['institution_count'] ?>
            </strong>
        </div>

        <div class="programme-stat">
            <span>Active classes</span>
            <strong>
                <?= (int) $programme['class_count'] ?>
            </strong>
        </div>

        <div class="programme-stat">
            <span>Active students</span>
            <strong>
                <?= (int) $programme['student_count'] ?>
            </strong>
        </div>

        <div class="programme-stat">
            <span>Programme status</span>
            <strong style="font-size: 23px;">
                <?= programme_escape(ucfirst($programme['status'])) ?>
            </strong>
        </div>

    </section>

    <section class="programme-panel">
        <h2>Programme information</h2>

        <div class="programme-row">
            <span class="programme-label">Programme name</span>
            <strong>
                <?= programme_escape($programme['name']) ?>
            </strong>
        </div>

        <div class="programme-row">
            <span class="programme-label">Programme code</span>
            <strong>
                <?= programme_escape($programme['programme_code']) ?>
            </strong>
        </div>

        <div class="programme-row">
            <span class="programme-label">Programme status</span>
            <span>
                <span class="programme-status">
                    <?= programme_escape(ucfirst($programme['status'])) ?>
                </span>
            </span>
        </div>

        <div class="programme-row">
            <span class="programme-label">Programme database ID</span>
            <span><?= (int) $programme['id'] ?></span>
        </div>
    </section>

    <a href="admin-programmes.php" class="programme-back">
        ← Back to Programmes
    </a>

</main>

<footer class="platform-footer">
    <div>
        <strong>AIraut</strong>
        <span>Future Readiness Development System</span>
    </div>

    <span>ADMIN · PROGRAMME DETAILS</span>
</footer>

</body>
</html>
