<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('admin');

$message = '';
$error = '';

/* Add or approve/reject faculty: users + role mapping + institution membership. */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();

    $postAction = (string) ($_POST['action'] ?? 'create');
    if ($postAction === 'approve_faculty' || $postAction === 'reject_faculty') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        if ($targetUserId <= 0) {
            $error = 'Invalid facilitator ID.';
        } else {
            $newStatus = $postAction === 'approve_faculty' ? 'active' : 'disabled';
            $memStatus = $postAction === 'approve_faculty' ? 'active' : 'inactive';
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("UPDATE users SET status = ?, email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?");
                $stmt->bind_param('si', $newStatus, $targetUserId);
                $stmt->execute();
                $stmt->close();

                $stmt = $conn->prepare("UPDATE institution_members SET status = ? WHERE user_id = ? AND membership_role = 'faculty'");
                $stmt->bind_param('si', $memStatus, $targetUserId);
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                $message = $postAction === 'approve_faculty'
                    ? 'Facilitator approved and activated.'
                    : 'Facilitator registration rejected.';
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Unable to update facilitator status.';
            }
        }
    } else {

    $name = trim($_POST['name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $institutionId = (int) ($_POST['institution_id'] ?? 0);
    // The schema has no faculty_code column; store this unique code as users.username.
    $facultyCode = strtoupper(trim($_POST['faculty_code'] ?? ''));
    $status = $_POST['status'] ?? 'active';

    if ($name === '') {
        $error = 'Faculty name is required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must contain at least 8 characters.';
    } elseif ($institutionId <= 0) {
        $error = 'Please select an institution.';
    } elseif ($facultyCode === '' || strlen($facultyCode) > 80) {
        $error = 'Please enter a faculty code (up to 80 characters).';
    } elseif (!in_array($status, ['active', 'disabled'], true)) {
        $error = 'Invalid faculty status.';
    } else {
        try {
            // Check email and username/code uniqueness before starting the transaction.
            $stmt = $conn->prepare('SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1');
            $stmt->bind_param('ss', $email, $facultyCode);
            $stmt->execute();
            $existingUser = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($existingUser) {
                $error = 'A user with this email or faculty code already exists.';
            } else {
                $stmt = $conn->prepare("SELECT id FROM institutions WHERE id = ? AND status <> 'inactive' LIMIT 1");
                $stmt->bind_param('i', $institutionId);
                $stmt->execute();
                $institutionExists = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$institutionExists) {
                    $error = 'Selected institution was not found or is inactive.';
                } else {
                    // Resolve the role by its stable code rather than hard-coding role_id = 2.
                    $roleResult = $conn->query("SELECT id FROM roles WHERE code = 'faculty' LIMIT 1");
                    $facultyRole = $roleResult ? $roleResult->fetch_assoc() : null;
                    if (!$facultyRole) {
                        throw new RuntimeException('Faculty role is missing from the roles table.');
                    }
                    $facultyRoleId = (int) $facultyRole['id'];
                    $adminUserId = (int) current_user_id();
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    if ($passwordHash === false) {
                        throw new RuntimeException('Password hashing failed.');
                    }

                    $conn->begin_transaction();
                    try {
                        $stmt = $conn->prepare("INSERT INTO users (full_name, email, username, password_hash, status, email_verified_at) VALUES (?, ?, ?, ?, ?, NOW())");
                        $stmt->bind_param('sssss', $name, $email, $facultyCode, $passwordHash, $status);
                        $stmt->execute();
                        $userId = (int) $stmt->insert_id;
                        $stmt->close();

                        $stmt = $conn->prepare('INSERT INTO user_roles (user_id, role_id, assigned_by) VALUES (?, ?, ?)');
                        $stmt->bind_param('iii', $userId, $facultyRoleId, $adminUserId);
                        $stmt->execute();
                        $stmt->close();

                        $membershipStatus = $status === 'active' ? 'active' : 'inactive';
                        $stmt = $conn->prepare("INSERT INTO institution_members (institution_id, user_id, membership_role, status) VALUES (?, ?, 'faculty', ?)");
                        $stmt->bind_param('iis', $institutionId, $userId, $membershipStatus);
                        $stmt->execute();
                        $stmt->close();

                        $conn->commit();
                        $message = 'Faculty member added successfully.';
                    } catch (Throwable $e) {
                        $conn->rollback();
                        throw $e;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('AIraut admin-faculty create error: ' . $e->getMessage());
            if ($error === '') {
                $error = 'Unable to create the faculty member. Check the local PHP error log for details.';
            }
        }
    }
    }
}

/* Summary counts are based on users who hold the Faculty role. */
$activeCount = 0;
$inactiveCount = 0;
$totalCount = 0;
$summarySql = "SELECT COUNT(*) AS total,
    COALESCE(SUM(u.status = 'active'), 0) AS active_count,
    COALESCE(SUM(u.status IN ('disabled', 'locked', 'pending')), 0) AS inactive_count
    FROM users u
    INNER JOIN user_roles ur ON ur.user_id = u.id
    INNER JOIN roles r ON r.id = ur.role_id
    WHERE r.code = 'faculty'";
$summaryResult = $conn->query($summarySql);
if ($summaryResult) {
    $summary = $summaryResult->fetch_assoc();
    $totalCount = (int) ($summary['total'] ?? 0);
    $activeCount = (int) ($summary['active_count'] ?? 0);
    $inactiveCount = (int) ($summary['inactive_count'] ?? 0);
}

/* Institutions available in the add-faculty form. */
$institutions = [];
$result = $conn->query("SELECT id, name, code FROM institutions WHERE status <> 'inactive' ORDER BY name ASC");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $institutions[] = $row;
    }
}

/* Directory: the current schema stores faculty identity in users and links it via institution_members. */
$facultyMembers = [];
$sql = "SELECT
        u.id AS user_id,
        u.username AS faculty_code,
        u.status,
        u.full_name AS faculty_name,
        u.email AS faculty_email,
        i.name AS institution_name,
        COALESCE(i.code, '') AS institution_code,
        COUNT(DISTINCT CASE WHEN fa.status = 'active' THEN fa.class_id END) AS cohort_count,
        COUNT(DISTINCT CASE WHEN se.status = 'active' THEN se.student_user_id END) AS student_count
    FROM users u
    INNER JOIN user_roles ur ON ur.user_id = u.id
    INNER JOIN roles r ON r.id = ur.role_id AND r.code = 'faculty'
    LEFT JOIN institution_members im
        ON im.user_id = u.id AND im.membership_role = 'faculty'
    LEFT JOIN institutions i ON i.id = im.institution_id
    LEFT JOIN faculty_assignments fa ON fa.faculty_user_id = u.id AND fa.status = 'active'
    LEFT JOIN classes c ON c.id = fa.class_id AND c.institution_id = im.institution_id
    LEFT JOIN student_enrollments se ON se.class_id = c.id
    GROUP BY u.id, u.username, u.status, u.full_name, u.email, i.name, i.code
    ORDER BY u.id DESC";
$result = $conn->query($sql);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $facultyMembers[] = $row;
    }
}

$selectedFaculty = null;

if (isset($_GET['view'])) {
    $viewId = filter_var(
        $_GET['view'],
        FILTER_VALIDATE_INT
    );

    if ($viewId && $viewId > 0) {
        $stmt = $conn->prepare("
            SELECT
                u.id AS user_id,
                u.full_name,
                u.email,
                u.username AS faculty_code,
                u.status,
                i.name AS institution_name,
                i.code AS institution_code
            FROM users u
            INNER JOIN user_roles ur ON ur.user_id = u.id
            INNER JOIN roles r
                ON r.id = ur.role_id
                AND r.code = 'faculty'
            LEFT JOIN institution_members im
                ON im.user_id = u.id
                AND im.membership_role = 'faculty'
                AND im.status = 'active'
            LEFT JOIN institutions i
                ON i.id = im.institution_id
            WHERE u.id = ?
            LIMIT 1
        ");

        $stmt->bind_param('i', $viewId);
        $stmt->execute();
        $selectedFaculty = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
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

    <title>Faculty | AIraut Admin</title>

    <link
        rel="stylesheet"
        href="style.css"
    >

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
            justify-content: flex-end;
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

        .admin-search {
            min-width: 260px;
        }

        .admin-search input {
            width: 100%;
            box-sizing: border-box;
            padding: 11px 13px;
            border: 1px solid #d0d9dd;
            background: #ffffff;
            font: inherit;
            color: #163654;
            outline: none;
        }

        .admin-search input:focus {
            border-color: #1687a7;
        }

        .admin-status-badge.inactive {
            background: #eeeeec;
            color: #69747b;
        }

        .faculty-contact {
            display: block;
            margin-top: 5px;
            font-size: 12px;
            color: #7890a3;
        }

        @media (max-width: 800px) {

            .admin-form-grid {
                grid-template-columns: 1fr;
            }

            .admin-form-field.full {
                grid-column: auto;
            }

            .admin-section-heading {
                flex-direction: column;
                align-items: flex-start;
                gap: 20px;
            }

            .admin-search {
                width: 100%;
                min-width: 0;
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
                Faculty.
            </h1>

            <p class="platform-intro-text">
                Manage faculty access, assignments and participation
                across AIraut institutions.
            </p>

        </div>


        <button
            class="admin-primary-button"
            type="button"
            onclick="document.getElementById('addFacultyPanel').scrollIntoView({behavior:'smooth'})"
        >
            + Add Faculty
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
                <?= str_pad(
                    (string) $activeCount,
                    2,
                    '0',
                    STR_PAD_LEFT
                ) ?>
            </strong>

        </div>


        <div>

            <span>
                INACTIVE
            </span>

            <strong>
                <?= str_pad(
                    (string) $inactiveCount,
                    2,
                    '0',
                    STR_PAD_LEFT
                ) ?>
            </strong>

        </div>


        <div>

            <span>
                TOTAL
            </span>

            <strong>
                <?= str_pad(
                    (string) $totalCount,
                    2,
                    '0',
                    STR_PAD_LEFT
                ) ?>
            </strong>

        </div>

    </section>

<?php if ($selectedFaculty): ?>
    <section class="admin-form-panel">
        <p class="platform-eyebrow">Faculty Details</p>
        <h2><?= htmlspecialchars($selectedFaculty['full_name']) ?></h2>

        <p>
            <strong>Faculty code:</strong>
            <?= htmlspecialchars($selectedFaculty['faculty_code'] ?? '') ?>
        </p>

        <p>
            <strong>Email:</strong>
            <?= htmlspecialchars($selectedFaculty['email']) ?>
        </p>

        <p>
            <strong>Institution:</strong>
            <?= htmlspecialchars($selectedFaculty['institution_name'] ?? 'Not assigned') ?>
        </p>

        <p>
            <strong>Status:</strong>
            <?= htmlspecialchars($selectedFaculty['status']) ?>
        </p>

        <a class="admin-table-action" href="admin-faculty.php">
            Back to directory →
        </a>
    </section>
<?php elseif (isset($_GET['view'])): ?>
    <p class="admin-form-error">Faculty member not found.</p>
<?php endif; ?>

    <!-- FACULTY DIRECTORY -->

    <section class="admin-table-section">


        <div class="admin-section-heading admin-list-heading">

            <div>

                <p class="platform-eyebrow">
                    Faculty Directory
                </p>

                <h2>
                    All faculty.
                </h2>

            </div>


            <div class="admin-search">

                <input
                    type="search"
                    id="facultySearch"
                    placeholder="Search faculty..."
                    aria-label="Search faculty"
                >

            </div>

        </div>



        <div class="admin-table-wrap">

            <table class="admin-table">

                <thead>

                    <tr>

                        <th>
                            Faculty
                        </th>

                        <th>
                            Institution
                        </th>

                        <th>
                            Classes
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


                <tbody id="facultyTableBody">


                <?php if (count($facultyMembers) > 0): ?>


                    <?php foreach (
                        $facultyMembers as $faculty
                    ): ?>


                        <?php

                        $status = $faculty['status'];

                        $statusLabel = ucfirst($status);

                        $searchText = strtolower(
                            $faculty['faculty_name'] . ' ' .
                            $faculty['faculty_code'] . ' ' .
                            $faculty['faculty_email'] . ' ' .
                            $faculty['institution_name'] . ' ' .
                            ($faculty['institution_code'] ?? '') . ' ' .
                            $status
                        );

                        ?>


                        <tr
                            data-search="<?= htmlspecialchars(
                                $searchText
                            ) ?>"
                        >


                            <td>

                                <strong>
                                    <?= htmlspecialchars(
                                        $faculty['faculty_name']
                                    ) ?>
                                </strong>

                                <small>
                                    Faculty ID ·
                                    <?= htmlspecialchars(
                                        $faculty['faculty_code'] ?? 'Not set'
                                    ) ?>
                                </small>




                                <span class="faculty-contact">
                                    <?= htmlspecialchars(
                                        $faculty['faculty_email']
                                    ) ?>
                                </span>

                            </td>


                            <td>

                                <strong>
                                    <?= htmlspecialchars(
                                        $faculty['institution_name']
                                    ) ?>
                                </strong>

                                <small>
                                    <?= htmlspecialchars(
                                        ($faculty['institution_code'] ?? '')
                                    ) ?>
                                </small>

                            </td>


                            <td>

                                <?= str_pad(
                                    (string) (
                                        (int) $faculty['cohort_count']
                                    ),
                                    2,
                                    '0',
                                    STR_PAD_LEFT
                                ) ?>

                            </td>


                            <td>

                                <?= number_format(
                                    (int) $faculty['student_count']
                                ) ?>

                            </td>


                            <td>

                                <span
                                    class="admin-status-badge <?= htmlspecialchars(
                                        $status
                                    ) ?>"
                                >

                                    <?= htmlspecialchars(
                                        $statusLabel
                                    ) ?>

                                </span>

                            </td>


                           <td>
                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <a
                                        class="admin-table-action"
                                        href="admin-faculty.php?view=<?= (int) $faculty['user_id'] ?>"
                                    >
                                        View →
                                    </a>
                                    <?php if (($faculty['status'] ?? '') === 'pending'): ?>
                                        <form method="post" style="display:inline-flex;gap:6px;">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="user_id" value="<?= (int) $faculty['user_id'] ?>">
                                            <button type="submit" name="action" value="approve_faculty" class="admin-table-action" style="background:#008892;color:#fff;border-color:#008892;cursor:pointer;">Approve</button>
                                            <button type="submit" name="action" value="reject_faculty" class="admin-table-action" style="background:#fff7f4;color:#8a3b2b;border-color:#e6c2b8;cursor:pointer;">Reject</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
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

                            No faculty members match your search.

                        </td>

                    </tr>


                <?php else: ?>


                    <tr>

                        <td
                            colspan="6"
                            class="admin-empty-state"
                        >

                            No faculty members have been added yet.

                        </td>

                    </tr>


                <?php endif; ?>


                </tbody>

            </table>

        </div>

    </section>



    <!-- ADD FACULTY -->

    <section
        class="admin-form-panel"
        id="addFacultyPanel"
    >

        <div>

            <p class="platform-eyebrow">
                New Faculty
            </p>

            <h2>
                Add a faculty member.
            </h2>

            <p>
                Create faculty access and connect the member with
                an institution.
            </p>

        </div>


        <form
            method="POST"
            action="admin-faculty.php"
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


                <!-- NAME -->

                <div class="admin-form-field">

                    <label for="name">
                        Faculty Name
                    </label>

                    <input
                        type="text"
                        id="name"
                        name="name"
                        placeholder="e.g. Priya Sharma"
                        maxlength="150"
                        required
                    >

                </div>



                <!-- EMAIL -->

                <div class="admin-form-field">

                    <label for="email">
                        Email
                    </label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="faculty@example.com"
                        maxlength="190"
                        required
                    >

                </div>



                <!-- PASSWORD -->

                <div class="admin-form-field">

                    <label for="password">
                        Initial Password
                    </label>

                    <input
                        type="password"
                        id="password"
                        name="password"
                        placeholder="Minimum 8 characters"
                        minlength="8"
                        required
                    >

                </div>



                <!-- FACULTY CODE -->

                <div class="admin-form-field">

                    <label for="faculty_code">
                        Faculty Code
                    </label>

                    <input
                        type="text"
                        id="faculty_code"
                        name="faculty_code"
                        placeholder="e.g. FAC-002"
                        maxlength="50"
                        required
                    >

                </div>



                <!-- INSTITUTION -->

                <div class="admin-form-field">

                    <label for="institution_id">
                        Institution
                    </label>

                    <select
                        id="institution_id"
                        name="institution_id"
                        required
                    >

                        <option value="">
                            Select institution
                        </option>


                        <?php foreach (
                            $institutions as $institution
                        ): ?>

                            <option
                                value="<?= (int) $institution['id'] ?>"
                            >

                                <?= htmlspecialchars(
                                    $institution['name']
                                ) ?>

                                ·

                                <?= htmlspecialchars((string) ($institution['code'] ?? '')) ?>

                            </option>

                        <?php endforeach; ?>


                    </select>

                </div>





                <!-- STATUS -->

                <div class="admin-form-field full">

                    <label for="status">
                        Status
                    </label>

                    <select
                        id="status"
                        name="status"
                    >

                        <option value="active">
                            Active
                        </option>

                        <option value="disabled">
                            Disabled
                        </option>

                    </select>

                </div>


            </div>



            <div class="admin-form-actions">

                <button
                    type="submit"
                    class="admin-primary-button"
                >
                    Add Faculty →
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
        ADMIN · FACULTY
    </span>

</footer>



<script>

const searchInput =
    document.getElementById('facultySearch');

const rows =
    document.querySelectorAll(
        '#facultyTableBody tr[data-search]'
    );

const noResults =
    document.getElementById('noSearchResults');


if (searchInput) {

    searchInput.addEventListener(
        'input',
        function () {

            const query =
                this.value.toLowerCase().trim();

            let visibleRows = 0;


            rows.forEach(function (row) {

                const searchableText =
                    row.getAttribute(
                        'data-search'
                    ) || '';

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
                    visibleRows === 0 &&
                    query !== ''
                        ? ''
                        : 'none';

            }

        }
    );

}

</script>


</body>

</html>