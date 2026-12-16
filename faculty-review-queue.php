<?php

require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('faculty');

$userId = current_user_id();

/*
|--------------------------------------------------------------------------
| LOAD SUBMISSIONS FOR THE LOGGED-IN FACULTY MEMBER
|--------------------------------------------------------------------------
| Uses the current AIraut database structure.
| Faculty access is checked through faculty_assignments.
| Student access is checked through student_enrollments.
| Published feedback marks a submission as reviewed.
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT DISTINCT
        s.id AS submission_id,
        s.reflection_text,
        s.file_reference,
        s.submitted_at,
        s.status AS submission_status,

        a.id AS activity_id,
        a.title AS activity_title,
        a.objective AS activity_description,
        a.activity_type,

        u.id AS student_id,
        u.full_name AS student_name,

        sf.review_id

    FROM submissions s

    INNER JOIN activity_assignments aa
        ON aa.id = s.assignment_id

    INNER JOIN activities a
        ON a.id = aa.activity_id

    INNER JOIN users u
        ON u.id = s.student_user_id

    INNER JOIN student_enrollments se
        ON se.student_user_id = s.student_user_id
       AND se.class_id = aa.class_id
       AND se.status = 'active'

    INNER JOIN classes c
        ON c.id = aa.class_id
       AND c.status = 'active'

    INNER JOIN faculty_assignments fa
        ON fa.class_id = c.id
       AND fa.faculty_user_id = ?
       AND fa.status = 'active'

    LEFT JOIN (
        SELECT
            submission_id,
            MAX(id) AS review_id
        FROM submission_feedback
        WHERE status = 'published'
        GROUP BY submission_id
    ) sf
        ON sf.submission_id = s.id

    WHERE s.status IN (
        'submitted',
        'needs_revision',
        'resubmitted',
        'reviewed'
    )
      AND a.status = 'published'
      AND s.faculty_decision = 'pending'
      AND aa.status IN (
        'assigned',
        'open',
        'closed'
    )

    ORDER BY
        CASE
            WHEN sf.review_id IS NULL THEN 0
            ELSE 1
        END ASC,
        s.submitted_at DESC,
        s.id DESC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('Faculty submissions query preparation failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load student submissions. Please try again later.');
}

$stmt->bind_param('i', $userId);
$stmt->execute();

$submissions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt->close();

/*
|--------------------------------------------------------------------------
| SUBMISSION COUNTS
|--------------------------------------------------------------------------
*/

$pendingCount = 0;
$reviewedCount = 0;

foreach ($submissions as $submission) {
    if (empty($submission['review_id'])) {
        $pendingCount++;
    } else {
        $reviewedCount++;
    }
}

$totalCount = count($submissions);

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
        Review Queue — AIraut
    </title>

    <link
        rel="stylesheet"
        href="style.css"
    >


    <style>

        /* =========================================================
           AIraut — Review Queue
        ========================================================= */

        .page-shell {
            min-height: 100vh;

            background: #fbfaf7;

            color: #123454;
        }


        /* =========================================================
           HEADER
        ========================================================= */

        .page-header {
            width: 100%;

            padding: 42px 7.2vw 0;

            display: flex;

            align-items: center;

            justify-content: space-between;
        }

        .brand-logo {
            width: 150px;

            height: auto;

            display: block;
        }

        .header-right {
            display: flex;

            align-items: center;

            gap: 38px;

            font-weight: 600;

            font-size: 18px;
        }

        .role-label {
            color: #079db1;

            letter-spacing: 7px;

            font-size: 15px;

            font-weight: 700;
        }

        .back-link {
            color: #123454;

            text-decoration: none;

            transition: opacity 0.2s ease;
        }

        .back-link:hover {
            opacity: 0.6;
        }


        /* =========================================================
           HERO
        ========================================================= */

        .review-hero {
            padding: 64px 7.2vw 68px;

            border-bottom: 1px solid #d9ddd9;
        }

        .eyebrow {
            margin: 0 0 24px;

            color: #079db1;

            font-size: 15px;

            font-weight: 700;

            letter-spacing: 7px;
        }

        .hero-title {
            margin: 0;

            max-width: 900px;

            font-size:
                clamp(48px, 5.4vw, 78px);

            line-height: 1.02;

            letter-spacing: -4px;

            font-weight: 750;

            color: #123454;
        }

        .hero-title span {
            color: #079db1;
        }

        .hero-description {
            margin: 26px 0 0;

            max-width: 820px;

            font-size: 21px;

            line-height: 1.55;

            color: #52769d;
        }


        /* =========================================================
           SUBMISSIONS
        ========================================================= */

        .submissions-section {
            padding: 62px 7.2vw 0;
        }

        .section-heading {
            display: flex;

            justify-content: space-between;

            align-items: flex-end;

            gap: 40px;

            padding-bottom: 28px;

            border-bottom: 1px solid #d9ddd9;
        }

        .section-label {
            margin: 0;

            color: #079db1;

            font-size: 15px;

            font-weight: 700;

            letter-spacing: 7px;
        }

        .section-status {
            margin: 0;

            color: #52769d;

            font-size: 17px;
        }


        /* =========================================================
           SUBMISSION ROW
        ========================================================= */

        .submission-list {
            width: 100%;
        }

        .submission {
            display: grid;

            grid-template-columns:
                55px
                minmax(0, 1fr)
                180px
                145px;

            column-gap: 28px;

            align-items: center;

            min-height: 0;

            padding: 34px 0;

            border-bottom: 1px solid #d9ddd9;
        }

        .submission-number {
            color: #079db1;

            font-size: 17px;

            font-weight: 600;

            letter-spacing: 1px;
        }

        .submission-type {
            margin: 0 0 17px;

            color: #079db1;

            font-size: 14px;

            font-weight: 700;

            letter-spacing: 5px;
        }

        .submission-title {
            margin: 0 0 12px;

            color: #123454;

            font-size: 30px;

            line-height: 1.1;

            font-weight: 700;
        }

        .student-name {
            margin: 0 0 8px;

            color: #123454;

            font-size: 18px;

            font-weight: 600;
        }

        .submission-description {
            margin: 0;

            max-width: 680px;

            color: #52769d;

            font-size: 17px;

            line-height: 1.5;
        }

        .submission-status {
            font-size: 17px;

            font-weight: 600;

            text-align: left;
        }

        .submission-status.pending {
            color: #d89200;
        }

        .submission-status.reviewed {
            color: #079db1;
        }

        .review-link {
            justify-self: end;

            color: #123454;

            font-size: 17px;

            font-weight: 700;

            text-decoration: none;

            white-space: nowrap;

            transition:
                color 0.2s ease,
                transform 0.2s ease;
        }

        .review-link:hover {
            color: #079db1;

            transform: translateX(4px);
        }

        .review-link.disabled {
            color: #9aa8b5;

            pointer-events: none;
        }


        /* =========================================================
           EMPTY STATE
        ========================================================= */

        .empty-state {
            padding: 80px 20px;

            border-bottom: 1px solid #d9ddd9;

            text-align: center;
        }

        .empty-state h3 {
            margin: 0;

            color: #123454;

            font-size: 30px;
        }

        .empty-state p {
            max-width: 600px;

            margin: 15px auto 0;

            color: #52769d;

            font-size: 17px;

            line-height: 1.6;
        }


        /* =========================================================
           BOTTOM MESSAGE
        ========================================================= */

        .closing-section {
            padding: 170px 7.2vw 115px;

            border-bottom: 1px solid #d9ddd9;
        }

        .closing-label {
            margin: 0 0 28px;

            color: #079db1;

            font-size: 15px;

            font-weight: 700;

            letter-spacing: 7px;
        }

        .closing-title {
            margin: 0;

            max-width: 1000px;

            color: #123454;

            font-size:
                clamp(48px, 5.5vw, 88px);

            line-height: 0.98;

            letter-spacing: -3px;

            font-weight: 750;
        }

        .closing-title span {
            color: #079db1;
        }

        .closing-description {
            margin: 28px 0 0;

            max-width: 650px;

            color: #52769d;

            font-size: 19px;

            line-height: 1.55;
        }


        /* =========================================================
           FOOTER
        ========================================================= */

        .page-footer {
            padding: 42px 7.2vw 52px;

            display: flex;

            justify-content: space-between;

            align-items: center;

            gap: 30px;
        }

        .footer-brand {
            margin: 0;

            color: #123454;

            font-size: 17px;
        }

        .footer-brand strong {
            font-weight: 700;
        }

        .footer-link {
            color: #52769d;

            text-decoration: none;

            font-size: 17px;
        }

        .footer-link:hover {
            color: #079db1;
        }


        /* =========================================================
           RESPONSIVE
        ========================================================= */

        @media (max-width: 900px) {

            .page-header {
                padding: 30px 6vw 0;
            }

            .header-right {
                gap: 18px;

                font-size: 15px;
            }

            .role-label {
                font-size: 12px;

                letter-spacing: 4px;
            }

            .review-hero {
                padding: 44px 6vw 50px;
            }

            .submissions-section {
                padding: 46px 6vw 0;
            }

            .submission {
                grid-template-columns:
                    45px
                    minmax(0, 1fr);

                row-gap: 20px;

                padding: 38px 0;
            }

            .submission-status {
                grid-column: 2;
            }

            .review-link {
                grid-column: 2;

                justify-self: start;
            }

            .closing-section {
                padding: 120px 6vw 90px;
            }

            .page-footer {
                padding: 35px 6vw 45px;
            }

        }


        @media (max-width: 600px) {

            .brand-logo {
                width: 115px;
            }

            .header-right {
                gap: 10px;
            }

            .back-link {
                font-size: 14px;
            }

            .hero-title {
                font-size: 52px;

                letter-spacing: -2.5px;
            }

            .hero-description {
                font-size: 18px;
            }

            .section-heading {
                align-items: flex-start;

                flex-direction: column;

                gap: 14px;
            }

            .submission {
                grid-template-columns:
                    35px
                    minmax(0, 1fr);
            }

            .submission-title {
                font-size: 26px;
            }

            .submission-description {
                font-size: 16px;
            }

            .closing-title {
                font-size: 48px;
            }

            .page-footer {
                align-items: flex-start;

                flex-direction: column;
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

<main class="page-shell">


    <!-- =========================================================
         HEADER
    ========================================================= -->

    <header class="page-header">


        <a
            href="index.php"
            aria-label="AIraut home"
        >

            <img
                src="assets/airaut-logo.png"
                alt="AIraut"
                class="brand-logo"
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
         HERO
    ========================================================= -->

    <section class="review-hero">


        <p class="eyebrow">
            REVIEW &amp; FEEDBACK
        </p>


        <h1 class="hero-title">

            Review work awaiting your decision.<br>

            <span>
                Support their growth.
            </span>

        </h1>


        <p class="hero-description">

            Focus on submissions and resubmissions that are awaiting approval or a revision request.

        </p>


    </section>



    <!-- =========================================================
         SUBMISSIONS
    ========================================================= -->

    <section class="submissions-section">


        <div class="section-heading">


            <p class="section-label">
                SUBMISSIONS
            </p>


            <p class="section-status">

                <?php if ($pendingCount > 0): ?>

                    <?= $pendingCount ?>
                    awaiting your review

                <?php elseif ($totalCount > 0): ?>

                    No pending reviews

                <?php else: ?>

                    No submissions yet

                <?php endif; ?>

            </p>


        </div>



        <div class="submission-list">


            <?php if (
                empty($submissions)
            ): ?>


                <!-- EMPTY STATE -->

                <div class="empty-state">


                    <h3>
                        No student submissions yet.
                    </h3>


                    <p>

                        New submissions and resubmissions awaiting your decision will appear here.

                    </p>


                </div>


            <?php else: ?>


                <?php foreach (
                    $submissions as
                    $index => $submission
                ): ?>


                    <article class="submission">


                        <!-- NUMBER -->

                        <div class="submission-number">

                            <?= str_pad(
                                (string) ($index + 1),
                                2,
                                '0',
                                STR_PAD_LEFT
                            ) ?>

                        </div>



                        <!-- SUBMISSION -->

                        <div class="submission-main">


                            <p class="submission-type">

                                <?= htmlspecialchars(
                                    strtoupper(
                                        $submission['activity_type']
                                        ?? 'ACTIVITY'
                                    )
                                ) ?>

                            </p>


                            <h2 class="submission-title">

                                <?= htmlspecialchars(
                                    $submission['activity_title']
                                ) ?>

                            </h2>


                            <p class="student-name">

                                <?= htmlspecialchars(
                                    $submission['student_name']
                                ) ?>

                            </p>


                            <p class="submission-description">

                                <?= htmlspecialchars(
                                    $submission['activity_description']
                                    ??
                                    'Student submission available for review.'
                                ) ?>

                            </p>


                        </div>



                        <!-- STATUS -->

                        <?php if (
                            empty(
                                $submission['review_id']
                            )
                        ): ?>


                            <div class="submission-status pending">

                                Awaiting review

                            </div>


                        <?php else: ?>


                            <div class="submission-status reviewed">

                                Reviewed

                            </div>


                        <?php endif; ?>



                        <!-- REVIEW -->

                        <a
                            href="faculty-review.php?submission_id=<?= (int) $submission['submission_id'] ?>"
                            class="review-link"
                        >

                            <?= empty(
                                $submission['review_id']
                            )

                                ? 'Review →'

                                : 'View Review →'
                            ?>

                        </a>


                    </article>


                <?php endforeach; ?>


            <?php endif; ?>


        </div>


    </section>



    <!-- =========================================================
         CLOSING
    ========================================================= -->

    <section class="closing-section">


        <p class="closing-label">
            NEXT
        </p>


        <h2 class="closing-title">

            See student work and<br>

            give meaningful
            <span>
                feedback.
            </span>

        </h2>


        <p class="closing-description">

            Review submitted activities and reflections.

        </p>


    </section>



    <!-- =========================================================
         FOOTER
    ========================================================= -->

    <footer class="page-footer">


        <p class="footer-brand">

            <strong>
                AIraut
            </strong>

            — Future Readiness Development System

        </p>


        <a
            href="faculty-dashboard.php"
            class="footer-link"
        >

            ← Faculty Dashboard

        </a>


    </footer>


</main>
</body>

</html>