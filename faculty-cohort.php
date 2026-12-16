<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('faculty');

$userId = (int) current_user_id();
$cohortCodeService = new CohortCodeService($conn);
$facultyJoiningCodes = $cohortCodeService->listForFacultyClasses($userId);

/*
 * Find the logged-in faculty member.
 * The actual schema links faculty users directly to classes
 * through faculty_assignments.
 */
$facultyName = '';
$facultyEmail = '';

$stmt = $conn->prepare(
    "SELECT full_name, email
     FROM users
     WHERE id = ? AND status = 'active'
     LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    exit('Unable to load faculty profile.');
}

$stmt->bind_param('i', $userId);
$stmt->execute();
$faculty = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$faculty) {
    http_response_code(404);
    exit('Faculty user not found or inactive.');
}

$facultyName = $faculty['full_name'];
$facultyEmail = $faculty['email'] ?? '';

/*
 * Find active classes assigned to this faculty user.
 */
$cohorts = [];

$sql = "
    SELECT DISTINCT
        c.id,
        c.name,
        c.academic_year,
        c.cohort_label,
        c.status
    FROM faculty_assignments fa
    INNER JOIN classes c ON c.id = fa.class_id
    WHERE fa.faculty_user_id = ?
      AND fa.status = 'active'
      AND c.status = 'active'
    ORDER BY c.name ASC, c.id ASC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    http_response_code(500);
    exit('Unable to load assigned classes.');
}

$stmt->bind_param('i', $userId);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $cohorts[] = $row;
}

$stmt->close();

$activeCohortCount = count($cohorts);
$cohortIds = array_map(
    static fn($cohort) => (int) $cohort['id'],
    $cohorts
);

/*
 * Load enrolled students and their assigned activity counts.
 * Use the actual student_enrollments and submissions schema.
 */
$learners = [];
$totalPendingReviews = 0;
$totalSubmissions = 0;
$totalReviewed = 0;

if ($cohortIds) {
    $placeholders = implode(
        ',',
        array_fill(0, count($cohortIds), '?')
    );

    $sql = "
        SELECT
            se.student_user_id AS student_id,
            se.class_id,
            c.name AS cohort_name,
            c.cohort_label,
            u.full_name AS student_name,
            u.email AS student_email,

            COUNT(DISTINCT aa.id) AS activity_count,

            COUNT(DISTINCT CASE
                WHEN s.status IN ('submitted', 'needs_revision',
                                  'resubmitted', 'reviewed')
                THEN s.id
            END) AS submission_count,

            COUNT(DISTINCT CASE
                WHEN s.status = 'reviewed'
                THEN s.id
            END) AS reviewed_count,

            COUNT(DISTINCT CASE
                WHEN s.status IN ('submitted', 'resubmitted')
                     AND (sf.id IS NULL OR sf.status <> 'published')
                THEN s.id
            END) AS pending_review_count

        FROM student_enrollments se
        INNER JOIN users u
            ON u.id = se.student_user_id
           AND u.status = 'active'
        INNER JOIN classes c
            ON c.id = se.class_id
        INNER JOIN faculty_assignments fa
            ON fa.class_id = c.id
           AND fa.faculty_user_id = ?
           AND fa.status = 'active'

        LEFT JOIN activity_assignments aa
            ON aa.class_id = c.id
           AND aa.status IN ('assigned', 'open')

        LEFT JOIN activities a
            ON a.id = aa.activity_id
           AND a.status = 'published'

        LEFT JOIN submissions s
            ON s.assignment_id = aa.id
           AND s.student_user_id = se.student_user_id

        LEFT JOIN submission_feedback sf
            ON sf.submission_id = s.id
           AND sf.status = 'published'

        WHERE se.status = 'active'
          AND c.status = 'active'
          AND c.id IN ($placeholders)

        GROUP BY
            se.student_user_id,
            se.class_id,
            c.name,
            c.cohort_label,
            u.full_name,
            u.email

        ORDER BY c.name ASC, u.full_name ASC
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        http_response_code(500);
        exit('Unable to load assigned learners.');
    }

    $types = 'i' . str_repeat('i', count($cohortIds));
    $params = array_merge([$userId], $cohortIds);

    $stmt->bind_param($types, ...$params);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $activityCount = (int) $row['activity_count'];
        $submissionCount = (int) $row['submission_count'];
        $reviewedCount = (int) $row['reviewed_count'];
        $pendingCount = (int) $row['pending_review_count'];

        $progress = $activityCount > 0
            ? min(100, (int) round(
                $submissionCount / $activityCount * 100
            ))
            : 0;

        if ($pendingCount > 0) {
            $statusLabel = 'Needs review';
            $statusClass = 'status-review';
        } elseif ($progress >= 70) {
            $statusLabel = 'On track';
            $statusClass = 'status-active';
        } elseif ($progress > 0) {
            $statusLabel = 'In progress';
            $statusClass = 'status-review';
        } else {
            $statusLabel = 'Not started';
            $statusClass = 'status-review';
        }

        $row['progress'] = $progress;
        $row['status_label'] = $statusLabel;
        $row['status_class'] = $statusClass;

        $learners[] = $row;

        $totalPendingReviews += $pendingCount;
        $totalSubmissions += $submissionCount;
        $totalReviewed += $reviewedCount;
    }

    $stmt->close();
}

$totalStudents = count($learners);

$totalProgress = 0;

foreach ($learners as $learner) {
    $totalProgress += (int) $learner['progress'];
}

$averageProgress = $totalStudents > 0
    ? (int) round($totalProgress / $totalStudents)
    : 0;

$cohortDisplayNames = [];

foreach ($cohorts as $cohort) {
    $label = $cohort['name'];

    if (!empty($cohort['cohort_label'])) {
        $label .= ' — ' . $cohort['cohort_label'];
    }

    $cohortDisplayNames[] = htmlspecialchars(
        $label,
        ENT_QUOTES,
        'UTF-8'
    );
}

$learnerSummaryLabel = $totalStudents === 1
    ? '1 learner'
    : $totalStudents . ' learners';
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        My Cohort | AIraut
    </title>

    <link
        rel="stylesheet"
        href="style.css"
    >

    <style>

        /* =========================================================
           FACULTY COHORT — LIVE BACKEND ADDITIONS
        ========================================================= */

        .cohort-empty {
            padding: 45px 0;
            color: #718096;
            font-size: 15px;
            line-height: 1.6;
        }

        .cohort-names {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .cohort-tag {
            display: inline-block;

            padding: 7px 12px;

            border: 1px solid #d9ddd9;

            background: #f5f8f7;

            color: #123454;

            font-size: 13px;

            line-height: 1.3;
        }

        .learner-empty {
            padding: 50px 25px;

            border-bottom: 1px solid #d9ddd9;

            color: #718096;

            text-align: center;

            font-size: 15px;
        }

        .learner-action.disabled {
            color: #a4adb5;
            pointer-events: none;
        }

        .learner-meta {
            margin-top: 7px;

            color: #7a8a98;

            font-size: 12px;

            line-height: 1.5;
        }

        .cohort-stat strong {
            display: block;
        }

        .status-review {
            color: #c88c1a;
        }

        @media (max-width: 850px) {

            .cohort-names {
                margin-top: 12px;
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


<!-- =========================================================
     HEADER
========================================================== -->

<header class="site-header">


    <a
        href="faculty-dashboard.php"
        class="brand"
    >

        <img
            src="assets/airaut-logo.png"
            alt="AIraut"
        >

    </a>


    <div class="header-right">


        <span class="role-label">
            FACULTY
        </span>


        <a
            href="faculty-dashboard.php"
            class="back-link"
        >
            ← Faculty Dashboard
        </a>


    </div>


</header>



<!-- =========================================================
     MAIN
========================================================== -->

<main>


    <!-- =====================================================
         PAGE HERO
    ====================================================== -->

    <section class="faculty-page-hero">
        <p><a href="faculty-distribute-cohort.php" style="display:inline-block;padding:11px 18px;margin-right:8px;background:#102a43;color:#fff;text-decoration:none;border-radius:99px;font-weight:700;">Share Student Join Link →</a> <a href="faculty-join-requests.php" style="display:inline-block;padding:11px 18px;background:#008892;color:#fff;text-decoration:none;border-radius:99px;font-weight:700;">Review Student Join Requests →</a></p>


        <div class="faculty-page-label">
            MY COHORT
        </div>


        <h1>

            Know your learners.<br>

            <span>
                Guide their journey.
            </span>

        </h1>


        <p>

            View your assigned learners, understand their participation,
            and follow their progress through the AIraut programme.

        </p>


    </section>



    <!-- =====================================================
         COHORT OVERVIEW
    ====================================================== -->

    <section class="cohort-overview">


        <div class="section-heading-row">


            <div>

                <span class="section-label">
                    COHORT
                </span>


                <?php if (
                    $activeCohortCount > 0
                ): ?>


                    <h2>

                        <?= implode(
                            ' · ',
                            $cohortDisplayNames
                        ) ?>

                    </h2>


                <?php else: ?>


                    <h2>
                        No active cohort assigned.
                    </h2>


                <?php endif; ?>


            </div>


            <span class="section-note">

                Current cohort overview

            </span>


        </div>



        <div class="cohort-summary">


            <div class="cohort-description">


                <?php if (
                    $activeCohortCount > 0
                ): ?>


                    <p>

                        Your assigned learners and their journey
                        through the AIraut programme.

                    </p>


                <?php else: ?>


                    <p>

                        No active cohort is currently assigned
                        to your faculty account.

                    </p>


                <?php endif; ?>


            </div>



            <div class="cohort-stat">


                <strong>
                    <?= $totalStudents ?>
                </strong>


                <span>
                    Students
                </span>


            </div>



            <div class="cohort-stat">


                <strong>
                    <?= $averageProgress ?>%
                </strong>


                <span>
                    Average Progress
                </span>


            </div>



            <div class="cohort-stat">


                <strong>
                    <?= $totalPendingReviews ?>
                </strong>


                <span>
                    Awaiting Review
                </span>


            </div>


        </div>


    </section>



    <!-- =====================================================
         COHORT JOINING CODES (READ-ONLY FOR DISTRIBUTION)
    ====================================================== -->
    <section class="learners-section" style="padding-bottom:20px;">
        <div class="section-heading-row">
            <div>
                <span class="section-label">STUDENT ONBOARDING CODES</span>
                <h2>Cohort joining codes</h2>
            </div>
            <span class="section-note">Share with students in your assigned cohorts</span>
        </div>
        <?php if (empty($facultyJoiningCodes)): ?>
            <div class="learner-empty" style="margin-top:24px;">
                No active joining codes have been generated for your cohorts yet. Your institution representative can generate them from the Institution Cohort portal.
            </div>
        <?php else: ?>
            <div style="margin-top:24px;overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;background:#fffefa;border:1px solid #d9ddd9;">
                    <thead>
                        <tr style="border-bottom:1px solid #d9ddd9;text-align:left;font-size:12px;letter-spacing:1.5px;text-transform:uppercase;color:#527396;">
                            <th style="padding:14px 16px;">Cohort</th>
                            <th style="padding:14px 16px;">Joining Code</th>
                            <th style="padding:14px 16px;">Label</th>
                            <th style="padding:14px 16px;">Usage</th>
                            <th style="padding:14px 16px;">Expires (UTC)</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($facultyJoiningCodes as $jc): ?>
                        <tr style="border-bottom:1px solid #e6eae8;">
                            <td style="padding:14px 16px;font-weight:700;"><?= htmlspecialchars($jc['class_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td style="padding:14px 16px;font-family:monospace;font-size:16px;font-weight:700;color:#0797a8;"><?= htmlspecialchars($jc['code'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td style="padding:14px 16px;"><?= htmlspecialchars($jc['label'] ?: '—', ENT_QUOTES, 'UTF-8') ?></td>
                            <td style="padding:14px 16px;"><?= (int) $jc['used_count'] ?><?= $jc['max_uses'] !== null ? ' / ' . (int) $jc['max_uses'] : ' (Unlimited)' ?></td>
                            <td style="padding:14px 16px;"><?= htmlspecialchars($jc['expires_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <!-- =====================================================
         LEARNERS
    ====================================================== -->

    <section class="learners-section">


        <div class="section-heading-row">


            <div>

                <span class="section-label">
                    LEARNERS
                </span>


                <h2>
                    Your students
                </h2>


            </div>


            <span class="section-note">

                <?= htmlspecialchars(
                    $learnerSummaryLabel
                ) ?>

            </span>


        </div>



        <div class="learner-list">


            <?php if (
                count($learners) > 0
            ): ?>


                <?php foreach (
                    $learners as
                    $index => $learner
                ): ?>


                    <article class="learner-row">


                        <!-- NUMBER -->

                        <div class="learner-number">

                            <?= str_pad(
                                (string) ($index + 1),
                                2,
                                '0',
                                STR_PAD_LEFT
                            ) ?>

                        </div>



                        <!-- STUDENT -->

                        <div class="learner-info">


                            <h3>

                                <?= htmlspecialchars(
                                    $learner['student_name']
                                ) ?>

                            </h3>


                            <p>

                                Student ·

                                <?= htmlspecialchars(
                                    $learner['cohort_name']
                                ) ?>

                            </p>


                            <?php if (
                                !empty(
                                    $learner['student_code']
                                )
                            ): ?>


                                <div class="learner-meta">

                                    <?= htmlspecialchars(
                                        $learner['student_code']
                                    ) ?>

                                </div>


                            <?php endif; ?>


                        </div>



                        <!-- PROGRESS -->

                        <div class="learner-progress">


                            <strong>

                                <?= (int) $learner['progress'] ?>%

                            </strong>


                            <span>
                                Progress
                            </span>


                        </div>



                        <!-- STATUS -->

                        <div
                            class="learner-status <?= htmlspecialchars(
                                $learner['status_class']
                            ) ?>"
                        >

                            <?= htmlspecialchars(
                                $learner['status_label']
                            ) ?>

                        </div>



                        <!-- ACTION -->

                        <a
                            href="faculty-student.php?student_id=<?= (int) $learner['student_id'] ?>"
                            class="learner-action"
                        >
                            View →
                        </a>


                    </article>


                <?php endforeach; ?>


            <?php else: ?>


                <div class="learner-empty">

                    No active learners are currently assigned
                    to your active cohort(s).

                </div>


            <?php endif; ?>


        </div>


    </section>



    <!-- =====================================================
         WHAT FACULTY CAN SEE
    ====================================================== -->

    <section class="cohort-support">


        <div class="support-intro">


            <span class="section-label">
                FACULTY VIEW
            </span>


            <h2>

                See where learners are<br>

                <span>
                    in their journey.
                </span>

            </h2>


            <p>

                Follow participation, progress and submitted work
                so you can guide learners at the right moments.

            </p>


        </div>



        <div class="support-list">


            <div class="support-row">


                <span>
                    01
                </span>


                <strong>
                    Participation
                </strong>


                <p>
                    See who is engaging with the programme.
                </p>


            </div>



            <div class="support-row">


                <span>
                    02
                </span>


                <strong>
                    Progress
                </strong>


                <p>

                    Understand how learners are moving through
                    their future readiness journey.

                </p>


            </div>



            <div class="support-row">


                <span>
                    03
                </span>


                <strong>
                    Student Work
                </strong>


                <p>
                    Review submitted activities and reflections.
                </p>


            </div>



            <div class="support-row">


                <span>
                    04
                </span>


                <strong>
                    Feedback
                </strong>


                <p>
                    Respond with feedback that supports development.
                </p>


            </div>


        </div>


    </section>



    <!-- =====================================================
         NEXT STEP
    ====================================================== -->

    <section class="faculty-next-section">


        <div>


            <span class="section-label">
                NEXT
            </span>


            <h2>
                Review student work.
            </h2>


            <p>

                See submitted activities and identify what
                needs your attention.

            </p>


        </div>


        <a
            href="faculty-submissions.php"
            class="next-action"
>
            Student Submissions →
        </a>


    </section>


</main>



<!-- =========================================================
     FOOTER
========================================================== -->

<footer class="site-footer">


    <div>

        <strong>
            AIraut
        </strong>


        <span>
            — Future Readiness Development System
        </span>


    </div>


    <a
        href="faculty-dashboard.php"
    >
        ← Faculty Dashboard
    </a>


</footer>
</body>

</html>