<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';
require_role('admin');

$message = '';
$error = '';

/*
 * Current schema:
 * institutions, programmes, classes, student_enrollments, users,
 * activity_assignments, submissions and submission_feedback.
 * The legacy cohorts/students/reviews tables do not exist.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $postAction = (string) ($_POST['action'] ?? '');
    if ($postAction === 'approve_institution' || $postAction === 'reject_institution') {
        $targetInstId = (int) ($_POST['institution_id'] ?? 0);
        if ($targetInstId <= 0) {
            $error = 'Invalid institution ID.';
        } else {
            $newInstStatus = $postAction === 'approve_institution' ? 'active' : 'inactive';
            $newUserStatus = $postAction === 'approve_institution' ? 'active' : 'disabled';
            $newMemStatus = $postAction === 'approve_institution' ? 'active' : 'inactive';
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare('UPDATE institutions SET status = ? WHERE id = ?');
                $stmt->bind_param('si', $newInstStatus, $targetInstId);
                $stmt->execute();
                $stmt->close();

                $stmt = $conn->prepare(
                    "UPDATE users u
                     INNER JOIN institution_members im ON im.user_id = u.id
                     SET u.status = ?, u.email_verified_at = COALESCE(u.email_verified_at, NOW()), im.status = ?
                     WHERE im.institution_id = ? AND im.membership_role = 'representative'"
                );
                $stmt->bind_param('ssi', $newUserStatus, $newMemStatus, $targetInstId);
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                $message = $postAction === 'approve_institution'
                    ? 'Institution and representative account approved and activated.'
                    : 'Institution registration rejected.';
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Unable to update institution status.';
            }
        }
    } elseif ($postAction === 'invite_representative') {
        try {
            $institutionId = (int)($_POST['institution_id'] ?? 0);
            $email = trim((string)($_POST['representative_email'] ?? ''));
            $fullName = trim((string)($_POST['representative_name'] ?? ''));
            $invitation = (new InvitationService($conn))->createInvitation($institutionId, (int)current_user_id(), $email, 'institution', null, $fullName, 168);
            $url = full_app_url('accept-invite.php?token=' . urlencode($invitation['token']));
            $body = '<p>You have been invited to manage <strong>' . htmlspecialchars($invitation['institution_name'], ENT_QUOTES, 'UTF-8') . '</strong> on AIraut.</p><p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Accept institution invitation</a></p>';
            $sent = MailerService::send($email, 'AIraut Institution Representative Invitation', $body);
            $message = $sent ? 'Institution invitation emailed to ' . $email . '.' : 'Invitation created. Email delivery is not configured; share this link securely: ' . $url;
        } catch (Throwable $e) { $error = $e->getMessage(); }
    } else {

    $name = trim($_POST['name'] ?? '');
    $code = strtoupper(trim($_POST['code'] ?? ''));
    $contactName = trim($_POST['contact_name'] ?? '');
    $contactEmail = trim($_POST['contact_email'] ?? '');
    $status = $_POST['status'] ?? 'pending';

    if ($name === '' || $code === '') {
        $error = 'Institution name and institution code are required.';
    } elseif (!in_array($status, ['active', 'pending', 'inactive'], true)) {
        $error = 'Invalid institution status.';
    } elseif ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid contact email.';
    } else {
        $stmt = $conn->prepare("SELECT id FROM institutions WHERE code = ? LIMIT 1");
        $stmt->bind_param('s', $code);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            $error = 'An institution with this code already exists.';
        } else {
            $stmt = $conn->prepare("
                INSERT INTO institutions (name, code, contact_name, contact_email, status)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->bind_param('sssss', $name, $code, $contactName, $contactEmail, $status);
            if ($stmt->execute()) {
                $message = 'Institution added successfully.';
            } else {
                $error = 'Unable to add the institution.';
            }
            $stmt->close();
        }
    }
    }
}

$activeCount = 0;
$onboardingCount = 0;
$totalCount = 0;
$result = $conn->query("
    SELECT COUNT(*) AS total,
           COALESCE(SUM(status = 'active'), 0) AS active_count,
           COALESCE(SUM(status = 'pending'), 0) AS onboarding_count
    FROM institutions
");
if ($result) {
    $summary = $result->fetch_assoc();
    $totalCount = (int)($summary['total'] ?? 0);
    $activeCount = (int)($summary['active_count'] ?? 0);
    $onboardingCount = (int)($summary['onboarding_count'] ?? 0);
}

$institutions = [];
$sql = "
    SELECT i.id, i.name, i.code, i.contact_name, i.contact_email, i.status, i.created_at,
           COUNT(DISTINCT CASE WHEN c.status = 'active' THEN c.id END) AS cohort_count,
           COUNT(DISTINCT CASE
               WHEN se.status = 'active' AND u.status = 'active' THEN se.student_user_id
           END) AS student_count
    FROM institutions i
    LEFT JOIN classes c ON c.institution_id = i.id
    LEFT JOIN student_enrollments se ON se.class_id = c.id
    LEFT JOIN users u ON u.id = se.student_user_id
    GROUP BY i.id, i.name, i.code, i.contact_name, i.contact_email, i.status, i.created_at
    ORDER BY i.created_at DESC
";
$result = $conn->query($sql);
if ($result) {
    while ($row = $result->fetch_assoc()) $institutions[] = $row;
}
?>


<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Institutions | AIraut Admin</title>

    <link rel="stylesheet" href="style.css">

    <style>

        .admin-form-panel {
            margin-top: 42px;
            padding: 32px;
            border: 1px solid #d9dfe2;
            background: #fafaf8;
        }

        .admin-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
            margin-top: 24px;
        }

        .admin-form-field {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .admin-form-field.full {
            grid-column: 1 / -1;
        }

        .admin-form-field label {
            font-size: 12px;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            color: #486581;
            font-weight: 700;
        }

        .admin-form-field input,
        .admin-form-field select {
            width: 100%;
            box-sizing: border-box;
            padding: 13px 14px;
            border: 1px solid #cfd8dc;
            background: #ffffff;
            color: #163654;
            font: inherit;
            outline: none;
        }

        .admin-form-field input:focus,
        .admin-form-field select:focus {
            border-color: #1687a7;
        }

        .admin-form-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 14px;
            margin-top: 24px;
        }

        .admin-form-message {
            margin-top: 20px;
            padding: 13px 16px;
            border-left: 3px solid #1ca58d;
            background: #f2faf7;
            color: #245b50;
        }

        .admin-form-error {
            margin-top: 20px;
            padding: 13px 16px;
            border-left: 3px solid #b35c4b;
            background: #fff7f4;
            color: #7b3f34;
        }

        .admin-empty-state {
            padding: 50px 24px;
            text-align: center;
            color: #66809a;
        }

        .admin-table-search {
            min-width: 260px;
        }

        .admin-table-search input {
            width: 100%;
            box-sizing: border-box;
            padding: 11px 13px;
            border: 1px solid #d0d9dd;
            background: #ffffff;
            font: inherit;
            color: #163654;
            outline: none;
        }

        .admin-table-search input:focus {
            border-color: #1687a7;
        }

        .admin-status-badge.inactive {
            background: #eeeeec;
            color: #69747b;
        }

        @media (max-width: 800px) {

            .admin-form-grid {
                grid-template-columns: 1fr;
            }

            .admin-form-field.full {
                grid-column: auto;
            }

            .admin-list-heading {
                gap: 20px;
                flex-direction: column;
                align-items: flex-start;
            }

            .admin-table-search {
                width: 100%;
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


<!-- HEADER -->

<header class="platform-header">

    <a
        href="admin-dashboard.php"
        class="platform-brand"
    >
        <img
            src="assets/airaut-logo.png"
            alt="AIraut"
        >
    </a>


    <div class="platform-header-right">

        <span class="platform-role">
            ADMIN
        </span>

        <a
            href="admin-dashboard.php"
            class="platform-back"
        >
            Dashboard
        </a>

    </div>

</header>



<!-- MAIN -->

<main class="platform-page admin-list-page">


    <!-- PAGE INTRO -->

    <section class="platform-intro">

        <div>

            <p class="platform-eyebrow">
                System Management
            </p>

            <h1>
                Institutions.
            </h1>

            <p class="platform-intro-text">
                Manage institutions using AIraut and oversee their
                programme participation.
            </p>

        </div>


        <button
            class="admin-primary-button"
            type="button"
            onclick="document.getElementById('addInstitutionPanel').scrollIntoView({behavior:'smooth'})"
        >
            + Add Institution
        </button>

    </section>



    <!-- MESSAGES -->

    <?php if ($message): ?>

        <div class="admin-form-message">
            <?= htmlspecialchars($message) ?>
        </div>

    <?php endif; ?>


    <?php if ($error): ?>

        <div class="admin-form-error">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>



    <!-- SUMMARY -->

    <section class="admin-list-summary">

        <div>

            <span>
                ACTIVE
            </span>

            <strong>
                <?= str_pad((string) $activeCount, 2, '0', STR_PAD_LEFT) ?>
            </strong>

        </div>


        <div>

            <span>
                PENDING
            </span>

            <strong>
                <?= str_pad((string) $onboardingCount, 2, '0', STR_PAD_LEFT) ?>
            </strong>

        </div>


        <div>

            <span>
                TOTAL
            </span>

            <strong>
                <?= str_pad((string) $totalCount, 2, '0', STR_PAD_LEFT) ?>
            </strong>

        </div>

    </section>



    <!-- INSTITUTION LIST -->

    <section class="admin-table-section">


        <div class="admin-section-heading admin-list-heading">

            <div>

                <p class="platform-eyebrow">
                    Institution Directory
                </p>

                <h2>
                    All institutions.
                </h2>

            </div>


            <div class="admin-table-search">

                <input
                    type="search"
                    id="institutionSearch"
                    placeholder="Search institutions..."
                    aria-label="Search institutions"
                >

            </div>

        </div>



        <div class="admin-table-wrap">

            <table class="admin-table">

                <thead>

                    <tr>

                        <th>
                            Institution
                        </th>

                        <th>
                            Contact
                        </th>

                        <th>
                            Cohorts
                        </th>

                        <th>
                            Students
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                        </th>

                    </tr>

                </thead>


                <tbody id="institutionTableBody">

                <?php if (count($institutions) > 0): ?>

                    <?php foreach ($institutions as $institution): ?>

                        <?php

                        $status = $institution['status'];

                        $statusLabel = ucfirst($status);

                        $statusClass = $status;

                        $searchText = strtolower(
                            $institution['name'] . ' ' .
                            $institution['code'] . ' ' .
                            ($institution['contact_name'] ?? '') . ' ' .
                            ($institution['contact_email'] ?? '') . ' ' .
                            $status
                        );

                        ?>

                        <tr
                            data-search="<?= htmlspecialchars($searchText) ?>"
                        >

                            <td>

                                <strong>
                                    <?= htmlspecialchars($institution['name']) ?>
                                </strong>

                                <small>
                                    Institution ID ·
                                    <?= htmlspecialchars($institution['code']) ?>
                                </small>

                            </td>


                            <td>

                                <?php if (!empty($institution['contact_name'])): ?>

                                    <strong>
                                        <?= htmlspecialchars($institution['contact_name']) ?>
                                    </strong>

                                <?php else: ?>

                                    <span>
                                        —
                                    </span>

                                <?php endif; ?>


                                <?php if (!empty($institution['contact_email'])): ?>

                                    <small>
                                        <?= htmlspecialchars($institution['contact_email']) ?>
                                    </small>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?= str_pad(
                                    (string) ((int) $institution['cohort_count']),
                                    2,
                                    '0',
                                    STR_PAD_LEFT
                                ) ?>

                            </td>


                            <td>

                                <?= number_format(
                                    (int) $institution['student_count']
                                ) ?>

                            </td>


                            <td>

                                <span
                                    class="admin-status-badge <?= htmlspecialchars($statusClass) ?>"
                                >
                                    <?= htmlspecialchars($statusLabel) ?>
                                </span>

                            </td>


                            <td>

                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <a
                                        class="admin-table-action"
                                        href="admin-institution-details.php?id=<?= (int) $institution['id'] ?>"
                                        aria-label="View <?= htmlspecialchars($institution['name'], ENT_QUOTES, 'UTF-8') ?> details"
                                    >
                                        <span>View</span><span aria-hidden="true">→</span>
                                    </a>
                                    <?php if (($institution['status'] ?? '') === 'pending'): ?>
                                        <form method="post" style="display:inline-flex;gap:6px;">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="institution_id" value="<?= (int) $institution['id'] ?>">
                                            <button type="submit" name="action" value="approve_institution" class="admin-table-action" style="background:#008892;color:#fff;border-color:#008892;cursor:pointer;">Approve</button>
                                            <button type="submit" name="action" value="reject_institution" class="admin-table-action" style="background:#fff7f4;color:#8a3b2b;border-color:#e6c2b8;cursor:pointer;">Reject</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                                <?php if ($institution['status'] === 'active'): ?>
                                    <form method="post" style="margin-top:10px;display:grid;gap:6px;max-width:230px;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>">
                                        <input type="hidden" name="action" value="invite_representative">
                                        <input type="hidden" name="institution_id" value="<?= (int)$institution['id'] ?>">
                                        <input type="text" name="representative_name" placeholder="Representative name" value="<?= htmlspecialchars((string)($institution['contact_name']??''),ENT_QUOTES,'UTF-8') ?>">
                                        <input type="email" name="representative_email" placeholder="Representative email" value="<?= htmlspecialchars((string)($institution['contact_email']??''),ENT_QUOTES,'UTF-8') ?>" required>
                                        <button type="submit" class="admin-table-action">Invite representative</button>
                                    </form>
                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>


                    <tr
                        id="noSearchResults"
                        style="display:none;"
                    >

                        <td
                            colspan="6"
                            class="admin-empty-state"
                        >
                            No institutions match your search.
                        </td>

                    </tr>


                <?php else: ?>

                    <tr>

                        <td
                            colspan="6"
                            class="admin-empty-state"
                        >

                            No institutions have been added yet.

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>



    <!-- ADD INSTITUTION -->

    <section
        class="admin-form-panel"
        id="addInstitutionPanel"
    >

        <div>

            <p class="platform-eyebrow">
                New Institution
            </p>

            <h2>
                Bring another institution onto AIraut.
            </h2>

            <p>
                Add an institution to begin setting up its cohorts,
                faculty and students.
            </p>

        </div>


        <form
            method="POST"
            action="admin-institutions.php"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(
                    csrf_token(),
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
            >


            <div class="admin-form-grid">


                <div class="admin-form-field">

                    <label for="name">
                        Institution Name
                    </label>

                    <input
                        type="text"
                        id="name"
                        name="name"
                        placeholder="e.g. AIraut Demo Institution"
                        required
                    >

                </div>



                <div class="admin-form-field">

                    <label for="code">
                        Institution Code
                    </label>

                    <input
                        type="text"
                        id="code"
                        name="code"
                        placeholder="e.g. AIR-001"
                        maxlength="50"
                        required
                    >

                </div>



                <div class="admin-form-field">

                    <label for="contact_name">
                        Contact Name
                    </label>

                    <input
                        type="text"
                        id="contact_name"
                        name="contact_name"
                        placeholder="Primary contact"
                    >

                </div>



                <div class="admin-form-field">

                    <label for="contact_email">
                        Contact Email
                    </label>

                    <input
                        type="email"
                        id="contact_email"
                        name="contact_email"
                        placeholder="contact@example.com"
                    >

                </div>



                <div class="admin-form-field full">

                    <label for="status">
                        Status
                    </label>

                    <select
                        id="status"
                        name="status"
                    >

                        <option value="pending">
                            Pending
                        </option>

                        <option value="active">
                            Active
                        </option>

                        <option value="inactive">
                            Inactive
                        </option>

                    </select>

                </div>


            </div>


            <div class="admin-form-actions">

                <button
                    type="submit"
                    class="admin-primary-button"
                >
                    Add Institution →
                </button>

            </div>

        </form>

    </section>



</main>



<!-- FOOTER -->

<footer class="platform-footer">

    <div>

        <strong>
            AIraut
        </strong>

        <span>
            Future Readiness Development System
        </span>

    </div>


    <span>
        ADMIN · INSTITUTIONS
    </span>

</footer>



<script>

const searchInput = document.getElementById('institutionSearch');

const rows = document.querySelectorAll(
    '#institutionTableBody tr[data-search]'
);

const noResults = document.getElementById(
    'noSearchResults'
);


if (searchInput) {

    searchInput.addEventListener('input', function () {

        const query = this.value
            .toLowerCase()
            .trim();

        let visibleRows = 0;

        rows.forEach(function (row) {

            const searchableText =
                row.getAttribute('data-search') || '';

            const matches =
                searchableText.includes(query);

            row.style.display =
                matches ? '' : 'none';

            if (matches) {
                visibleRows++;
            }

        });


        if (noResults) {

            noResults.style.display =
                visibleRows === 0 && query !== ''
                    ? ''
                    : 'none';

        }

    });

}

</script>


</body>

</html>