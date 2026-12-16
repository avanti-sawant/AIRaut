
<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_student_cohort($conn);
$userId = current_user_id();

/* =========================================================
   ASSIGNED ACTIVITIES
========================================================= */

$sql = "
    SELECT COUNT(DISTINCT aa.id) AS total
    FROM student_enrollments se
    INNER JOIN classes c ON c.id = se.class_id
    INNER JOIN activity_assignments aa ON aa.class_id = c.id
    INNER JOIN activities a ON a.id = aa.activity_id
    WHERE se.student_user_id = ?
      AND se.status = 'active'
      AND c.status = 'active'
      AND aa.status IN ('assigned', 'open')
      AND a.status = 'published'
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$totalActivities = (int) (
    $stmt->get_result()->fetch_assoc()['total'] ?? 0
);
$stmt->close();

/* =========================================================
   STUDENT SUBMISSIONS
========================================================= */

$sql = "
    SELECT COUNT(DISTINCT s.id) AS total
    FROM submissions s
    INNER JOIN activity_assignments aa
        ON aa.id = s.assignment_id
    INNER JOIN activities a
        ON a.id = aa.activity_id
    INNER JOIN student_enrollments se
        ON se.student_user_id = s.student_user_id
       AND se.class_id = aa.class_id
    INNER JOIN classes c
        ON c.id = se.class_id
    WHERE s.student_user_id = ?
      AND se.status = 'active'
      AND c.status = 'active'
      AND aa.status IN ('assigned', 'open')
      AND a.status = 'published'
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$totalSubmissions = (int) (
    $stmt->get_result()->fetch_assoc()['total'] ?? 0
);
$stmt->close();

/* =========================================================
   PUBLISHED FEEDBACK AND SCORES
========================================================= */

$sql = "
    SELECT
        COUNT(DISTINCT s.id) AS total_reviewed,
        AVG(sf.score) AS average_score
    FROM submissions s
    INNER JOIN submission_feedback sf
        ON sf.submission_id = s.id
       AND sf.status = 'published'
    INNER JOIN activity_assignments aa
        ON aa.id = s.assignment_id
    INNER JOIN activities a
        ON a.id = aa.activity_id
    INNER JOIN student_enrollments se
        ON se.student_user_id = s.student_user_id
       AND se.class_id = aa.class_id
    INNER JOIN classes c
        ON c.id = se.class_id
    WHERE s.student_user_id = ?
      AND se.status = 'active'
      AND c.status = 'active'
      AND aa.status IN ('assigned', 'open')
      AND a.status = 'published'
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$reviewStats = $stmt->get_result()->fetch_assoc();
$stmt->close();

$totalReviewed = (int) ($reviewStats['total_reviewed'] ?? 0);

$averageScore = ($reviewStats['average_score'] ?? null) !== null
    ? round((float) $reviewStats['average_score'], 2)
    : null;

/* =========================================================
   PROGRESS CALCULATIONS
========================================================= */

$journeyProgress = $totalActivities > 0
    ? min(100, (int) round(
        ($totalReviewed / $totalActivities) * 100
    ))
    : 0;

$completionProgress = $totalActivities > 0
    ? min(100, (int) round(
        ($totalSubmissions / $totalActivities) * 100
    ))
    : 0;

/*
 * Development-area tables are not present in the verified
 * local schema, so show the existing empty-state message.
 */
$developmentAreas = [];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Progress — AIraut</title>
    <link rel="stylesheet" href="style.css">

    <style>
        .progress-page {
            min-height: 100vh;
            background: #faf9f5;
            color: #102a43;
        }

        .platform-header {
            width: 100%;
            padding: 38px 5vw;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-sizing: border-box;
        }

        .platform-logo img {
            width: 105px;
            display: block;
        }

        .platform-nav {
            display: flex;
            align-items: center;
            gap: 28px;
        }

        .platform-label {
            color: #008892;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 4px;
        }

        .back-link,
        .dashboard-link {
            color: #102a43;
            text-decoration: none;
            font-size: 15px;
            font-weight: 700;
        }

        .back-link:hover,
        .dashboard-link:hover {
            color: #008892;
        }

        .progress-intro {
            max-width: 1280px;
            margin: 0 auto;
            padding: 115px 5vw 120px;
        }

        .progress-eyebrow {
            color: #008892;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 4px;
            margin-bottom: 30px;
        }

        .progress-intro h1 {
            max-width: 950px;
            margin: 0;
            font-size: clamp(56px, 7vw, 94px);
            line-height: .94;
            letter-spacing: -4px;
            font-weight: 750;
        }

        .progress-intro h1 span {
            color: #008892;
        }

        .progress-intro p {
            max-width: 700px;
            margin-top: 35px;
            font-size: 19px;
            line-height: 1.65;
            color: #526777;
        }

        .progress-section {
            max-width: 1280px;
            margin: 0 auto;
            padding: 0 5vw 140px;
        }

        .section-heading {
            padding: 22px 0;
            border-top: 1px solid #dedbd2;
            border-bottom: 1px solid #dedbd2;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 30px;
        }

        .section-heading span:first-child {
            color: #008892;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 4px;
        }

        .section-heading span:last-child {
            color: #718096;
            font-size: 14px;
        }

        .progress-overview {
            display: grid;
            grid-template-columns: 1.1fr .9fr;
            border: 1px solid #d9d5cb;
            background: #fffefa;
            margin-top: 55px;
        }

        .overview-main {
            padding: 48px;
            border-right: 1px solid #dedbd2;
        }

        .overview-label {
            color: #008892;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 3px;
            margin-bottom: 22px;
        }

        .overview-main h2 {
            margin: 0;
            font-size: 42px;
            letter-spacing: -1.5px;
        }

        .overview-main p {
            max-width: 620px;
            margin: 15px 0 35px;
            color: #526777;
            font-size: 16px;
            line-height: 1.65;
        }

        .progress-track {
            width: 100%;
            height: 8px;
            background: #e8e6df;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: #008892;
            transition: width .3s ease;
        }

        .progress-number {
            display: flex;
            justify-content: space-between;
            margin-top: 13px;
            font-size: 13px;
            color: #718096;
        }

        .progress-number strong {
            color: #102a43;
        }

        .progress-stats {
            display: grid;
            grid-template-columns: 1fr 1fr;
        }

        .stat {
            padding: 42px 35px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .stat:nth-child(1),
        .stat:nth-child(2) {
            border-bottom: 1px solid #dedbd2;
        }

        .stat:nth-child(1),
        .stat:nth-child(3) {
            border-right: 1px solid #dedbd2;
        }

        .stat-label {
            color: #718096;
            font-size: 12px;
            margin-bottom: 10px;
        }

        .stat-value {
            font-size: 38px;
            font-weight: 750;
            letter-spacing: -1px;
        }

        .development-heading {
            margin-top: 90px;
        }

        .development-list {
            border-bottom: 1px solid #dedbd2;
        }

        .empty-state {
            padding: 45px 22px;
            color: #718096;
            line-height: 1.6;
        }

        .progress-callout {
            margin-top: 65px;
            padding: 45px 50px;
            background: #e5f5f4;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 40px;
        }

        .progress-callout h2 {
            margin: 0;
            font-size: 28px;
            letter-spacing: -.7px;
        }

        .progress-callout p {
            max-width: 750px;
            margin: 12px 0 0;
            color: #526777;
            font-size: 15px;
            line-height: 1.6;
        }

        .callout-mark {
            width: 65px;
            height: 65px;
            flex-shrink: 0;
            border: 1px solid #d4ad5b;
            border-radius: 50%;
            display: grid;
            place-items: center;
            color: #c79d4d;
            font-size: 25px;
        }

        .platform-footer {
            max-width: 1280px;
            margin: 0 auto;
            padding: 35px 5vw 45px;
            border-top: 1px solid #dedbd2;
            display: flex;
            justify-content: space-between;
            color: #718096;
            font-size: 14px;
            box-sizing: border-box;
        }

        .platform-footer strong {
            color: #102a43;
        }

        @media (max-width: 800px) {
            .platform-header {
                padding: 25px 24px;
            }

            .platform-label {
                display: none;
            }

            .progress-intro {
                padding: 80px 24px 90px;
            }

            .progress-intro h1 {
                font-size: clamp(48px, 14vw, 72px);
                letter-spacing: -3px;
            }

            .progress-section {
                padding: 0 24px 90px;
            }

            .progress-overview {
                grid-template-columns: 1fr;
            }

            .overview-main {
                border-right: none;
                border-bottom: 1px solid #dedbd2;
                padding: 32px 24px;
            }

            .overview-main h2 {
                font-size: 34px;
            }

            .stat {
                padding: 30px 20px;
            }

            .stat-value {
                font-size: 30px;
            }

            .progress-callout {
                padding: 32px 25px;
            }

            .callout-mark {
                display: none;
            }

            .platform-footer {
                padding: 30px 24px;
                flex-direction: column;
                gap: 15px;
            }

            .section-heading {
                align-items: flex-start;
                flex-direction: column;
                gap: 10px;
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
<div class="progress-page">

    <header class="platform-header">
        <a href="index.php" class="platform-logo">
            <img src="assets/airaut-logo.png" alt="AIraut">
        </a>

        <div class="platform-nav">
            <span class="platform-label">STUDENT</span>
            <a href="student-dashboard.php" class="back-link">
                ← Student Dashboard
            </a>
        </div>
    </header>

    <section class="progress-intro">
        <div class="progress-eyebrow">MY PROGRESS</div>

        <h1>See your <span>journey.</span></h1>

        <p>
            Your progress brings together the experiences,
            activities and development you are building along
            your readiness journey.
        </p>
    </section>

    <main class="progress-section">

        <div class="section-heading">
            <span>YOUR DEVELOPMENT</span>
            <span>A view of your journey so far</span>
        </div>

        <div class="progress-overview">

            <div class="overview-main">
                <div class="overview-label">OVERALL JOURNEY</div>

                <h2>
                    <?php if ($totalActivities === 0): ?>
                        Your journey is ready to begin.
                    <?php elseif ($totalReviewed === 0): ?>
                        Your journey is underway.
                    <?php else: ?>
                        Your journey is building through experience.
                    <?php endif; ?>
                </h2>

                <p>
                    Progress here is based on activities assigned
                    to you, your submissions and the reviews
                    completed by your faculty.
                </p>

                <div class="progress-track"
                     role="progressbar"
                     aria-valuenow="<?= $journeyProgress ?>"
                     aria-valuemin="0"
                     aria-valuemax="100">
                    <div class="progress-fill"
                         style="width: <?= $journeyProgress ?>%;"></div>
                </div>

                <div class="progress-number">
                    <span>Reviewed journey progress</span>
                    <strong><?= $journeyProgress ?>%</strong>
                </div>

                <div class="progress-number">
                    <span>Activity completion</span>
                    <strong><?= $completionProgress ?>%</strong>
                </div>
            </div>

            <div class="progress-stats">

                <div class="stat">
                    <div class="stat-label">EXPERIENCES</div>
                    <div class="stat-value"><?= $totalActivities ?></div>
                </div>

                <div class="stat">
                    <div class="stat-label">SUBMISSIONS</div>
                    <div class="stat-value"><?= $totalSubmissions ?></div>
                </div>

                <div class="stat">
                    <div class="stat-label">REVIEWED</div>
                    <div class="stat-value"><?= $totalReviewed ?></div>
                </div>

                <div class="stat">
                    <div class="stat-label">AVERAGE SCORE</div>
                    <div class="stat-value">
                        <?= $averageScore !== null
                            ? htmlspecialchars(number_format($averageScore, 2))
                            : '—' ?>
                    </div>
                </div>

            </div>
        </div>

        <div class="development-heading">
            <div class="section-heading">
                <span>FIVE C FRAMEWORK</span>
                <span>Evidence from your experiences</span>
            </div>
        </div>

        <div class="development-list">
            <?php if (count($developmentAreas) > 0): ?>
                <?php foreach ($developmentAreas as $area): ?>
                    <div class="empty-state">
                        <?= htmlspecialchars($area['name'] ?? '') ?>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="empty-state">
                    No development areas have been configured yet.
                </div>
            <?php endif; ?>
        </div>

        <div class="progress-callout">
            <div>
                <h2>Progress is more than a number.</h2>
                <p>
                    Your journey brings together what you submit,
                    what your faculty observes and how your work is
                    evaluated over time. Development-area progress
                    reflects the evidence currently connected to
                    your activities.
                </p>
            </div>

            <div class="callout-mark">+</div>
        </div>

    </main>

    <footer class="platform-footer">
        <div>
            <strong>AIraut</strong>
            — Future Readiness Development System
        </div>

        <a href="student-dashboard.php" class="dashboard-link">
            ← Student Dashboard
        </a>
    </footer>

</div>
</body>
</html>
