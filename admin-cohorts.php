
<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('admin');

$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| CREATE COHORT — STORED IN THE CLASSES TABLE
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();

    $name = trim($_POST['name'] ?? '');
    $institutionIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['institution_ids'] ?? [])), static fn($id) => $id > 0)));
    $capacityByInstitution = (array)($_POST['capacity_by_institution'] ?? []);
    $startByInstitution = (array)($_POST['start_date_by_institution'] ?? []);
    $endByInstitution = (array)($_POST['end_date_by_institution'] ?? []);
    $extendByInstitution = (array)($_POST['can_extend_by_institution'] ?? []);
    $programmeId = (int) ($_POST['programme_id'] ?? 0);
    $academicYear = trim($_POST['academic_year'] ?? '');
    $cohortLabel = trim($_POST['cohort_label'] ?? '');
    $status = $_POST['status'] ?? 'active';


    if ($name === '') $error = 'Cohort name is required.';
    elseif (!$institutionIds) $error = 'Select at least one institution.';
    elseif ($programmeId <= 0) $error = 'Please select a programme.';
    elseif ($academicYear === '') $error = 'Academic year is required.';
    elseif (!in_array($status, ['active', 'inactive'], true)) $error = 'Invalid cohort status.';
    else {
        $conn->begin_transaction();
        try {
            $created = 0;
            foreach ($institutionIds as $institutionId) {
                $check = $conn->prepare("SELECT id FROM institutions WHERE id = ? AND status = 'active' LIMIT 1");
                $check->bind_param('i', $institutionId); $check->execute();
                $exists = $check->get_result()->fetch_assoc(); $check->close();
                if (!$exists) throw new RuntimeException('One selected institution is unavailable.');
                $check = $conn->prepare("SELECT programme_id FROM institution_programmes WHERE institution_id = ? AND programme_id = ? AND status IN ('planned','active') LIMIT 1");
                $check->bind_param('ii', $institutionId, $programmeId); $check->execute();
                $programmeAllowed = (bool)$check->get_result()->fetch_assoc(); $check->close();
                if (!$programmeAllowed) throw new RuntimeException('The selected programme must be enabled for every selected institution.');
                $institutionCapacity = filter_var($capacityByInstitution[$institutionId] ?? null, FILTER_VALIDATE_INT);
                $institutionStart = trim((string)($startByInstitution[$institutionId] ?? ''));
                $institutionEnd = trim((string)($endByInstitution[$institutionId] ?? ''));
                $canExtend = isset($extendByInstitution[$institutionId]) ? 1 : 0;
                if ($institutionCapacity === false || $institutionCapacity < 1 || $institutionCapacity > 100000) throw new RuntimeException('Enter a valid capacity for each selected institution.');
                if ($institutionStart === '' || $institutionEnd === '' || !strtotime($institutionStart) || !strtotime($institutionEnd) || $institutionEnd < $institutionStart) throw new RuntimeException('Enter valid start and expiry dates for every selected institution.');
                $ins = $conn->prepare("INSERT INTO classes (institution_id, programme_id, name, academic_year, cohort_label, status, max_students, start_date, end_date, can_extend, created_by_admin_id) VALUES (?, ?, ?, ?, NULLIF(?, ''), ?, ?, ?, ?, ?, ?)");
                $adminId = (int) current_user_id();
                $ins->bind_param('iissssissii', $institutionId, $programmeId, $name, $academicYear, $cohortLabel, $status, $institutionCapacity, $institutionStart, $institutionEnd, $canExtend, $adminId);
                if (!$ins->execute()) throw new RuntimeException('Unable to allocate cohort to a selected institution.');
                $ins->close(); $created++;
            }
            $conn->commit();
            $message = 'Cohort allocated successfully to ' . $created . ' institution(s), with individual capacity and expiry controls.';
        } catch (Throwable $e) { $conn->rollback(); $error = $e->getMessage(); }
    }
}

/*
|--------------------------------------------------------------------------
| SUMMARY COUNTS
|--------------------------------------------------------------------------
*/
$activeCount = 0;
$inactiveCount = 0;
$totalCount = 0;

$result = $conn->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(status = 'active'), 0) AS active_count,
        COALESCE(SUM(status = 'inactive'), 0) AS inactive_count
    FROM classes
");

if ($result) {
    $summary = $result->fetch_assoc() ?: [];

    $totalCount = (int) ($summary['total'] ?? 0);
    $activeCount = (int) ($summary['active_count'] ?? 0);
    $inactiveCount = (int) ($summary['inactive_count'] ?? 0);
}

/*
|--------------------------------------------------------------------------
| LOAD INSTITUTIONS
|--------------------------------------------------------------------------
*/
$institutions = [];

// Support the institution-code column used by the current database schema.
// The allowlist prevents arbitrary SQL identifiers from being interpolated.
$institutionCodeColumn = 'institution_code';
$institutionColumnsResult = $conn->query("SHOW COLUMNS FROM institutions");
$institutionColumnNames = [];
if ($institutionColumnsResult) {
    while ($column = $institutionColumnsResult->fetch_assoc()) {
        $institutionColumnNames[] = $column['Field'];
    }
    $institutionColumnsResult->free();
}
if (!in_array('institution_code', $institutionColumnNames, true)) {
    if (in_array('code', $institutionColumnNames, true)) {
        $institutionCodeColumn = 'code';
    } else {
        $institutionCodeColumn = '';
    }
}

$institutionCodeSelect = $institutionCodeColumn !== ''
    ? "`{$institutionCodeColumn}` AS institution_code"
    : "'' AS institution_code";
$institutionCodeDirectorySelect = $institutionCodeColumn !== ''
    ? "i.`{$institutionCodeColumn}` AS institution_code"
    : "'' AS institution_code";
$institutionCodeGroupBy = $institutionCodeColumn !== ''
    ? "i.`{$institutionCodeColumn}`"
    : "i.name";

$result = $conn->query("
    SELECT id, name, {$institutionCodeSelect}
    FROM institutions
    WHERE status = 'active'
    ORDER BY name ASC
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $institutions[] = $row;
    }
}


/*
|--------------------------------------------------------------------------
| LOAD PROGRAMMES
|--------------------------------------------------------------------------
*/
$programmes = [];

$result = $conn->query("
    SELECT id, name
    FROM programmes
    WHERE status = 'active'
    ORDER BY name ASC
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $programmes[] = $row;
    }
}

/*
|--------------------------------------------------------------------------
| LOAD COHORT DIRECTORY FROM CLASSES
|--------------------------------------------------------------------------
*/
$cohorts = [];

$sql = "
    SELECT
        c.id,
        c.name,
        c.academic_year,
        c.cohort_label,
        c.status,
        c.max_students,
        c.start_date,
        c.end_date,
        i.name AS institution_name,
        {$institutionCodeDirectorySelect},
        p.name AS programme_name,
        COUNT(DISTINCT CASE
            WHEN se.status = 'active'
            THEN se.student_user_id
        END) AS student_count
    FROM classes c
    INNER JOIN institutions i
        ON i.id = c.institution_id
    LEFT JOIN programmes p
        ON p.id = c.programme_id
    LEFT JOIN student_enrollments se
        ON se.class_id = c.id
    GROUP BY
        c.id,
        c.name,
        c.academic_year,
        c.cohort_label,
        c.status,
        c.max_students,
        c.start_date,
        c.end_date,
        i.name,
        {$institutionCodeGroupBy},
        p.name

ORDER BY c.id DESC
";

$result = $conn->query($sql);

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $cohorts[] = $row;
    }
}

function cohort_escape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Cohorts | AIraut Admin</title>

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
            background: #fff;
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
            background: #fff;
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

        .cohort-date {
            display: block;
            margin-top: 5px;
            font-size: 12px;
            color: #7890a3;
        }

        @media (max-width: 800px) {
            .admin-form-grid {
                grid-template-columns: 1fr;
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

<header class="platform-header">
    <a href="admin-dashboard.php" class="platform-brand">
        <img src="assets/airaut-logo.png" alt="AIraut">
    </a>

    <div class="platform-header-right">
        <span class="platform-role">ADMIN</span>
        <a href="admin-dashboard.php" class="platform-back">
            Dashboard
        </a>
    </div>
</header>

<main class="platform-page admin-list-page">

    <section class="platform-intro">
        <div>
            <p class="platform-eyebrow">System Management</p>
            <h1>Cohorts.</h1>
            <p class="platform-intro-text">
                Create, organise and manage student cohorts across
                AIraut institutions.
            </p>
        </div>

        <button
            class="admin-primary-button"
            type="button"
            onclick="document.getElementById('createCohortPanel').scrollIntoView({behavior:'smooth'})"
        >
            + Create Cohort
        </button>
    </section>

    <?php if ($message !== ''): ?>
        <div class="admin-form-message">
            <?= cohort_escape($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="admin-form-error">
            <?= cohort_escape($error) ?>
        </div>
    <?php endif; ?>

    <section class="admin-list-summary">
        <div>
            <span>ACTIVE</span>
            <strong>
                <?= str_pad((string) $activeCount, 2, '0', STR_PAD_LEFT) ?>
            </strong>
        </div>

        <div>
            <span>INACTIVE</span>
            <strong>
                <?= str_pad((string) $inactiveCount, 2, '0', STR_PAD_LEFT) ?>
            </strong>
        </div>

        <div>
            <span>TOTAL</span>
            <strong>
                <?= str_pad((string) $totalCount, 2, '0', STR_PAD_LEFT) ?>
            </strong>
        </div>
    </section>

    <section class="admin-table-section">
        <div class="admin-section-heading admin-list-heading">
            <div>
                <p class="platform-eyebrow">Cohort Directory</p>
                <h2>All cohorts.</h2>
            </div>

            <div class="admin-search">
                <input
                    type="search"
                    id="cohortSearch"
                    placeholder="Search cohorts..."
                    aria-label="Search cohorts"
                >
            </div>
        </div>

        <div class="admin-table-wrap">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Cohort</th>
                        <th>Institution</th>
                        <th>Programme</th>
                        <th>Capacity</th>
                        <th>Validity</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>

                <tbody id="cohortTableBody">
                <?php if (count($cohorts) > 0): ?>

                    <?php foreach ($cohorts as $cohort): ?>
                        <?php
                        $status = (string) $cohort['status'];

                        $searchText = strtolower(
                            $cohort['name'] . ' ' .
                            ($cohort['institution_name'] ?? '') . ' ' .
                            ($cohort['institution_code'] ?? '') . ' ' .
                            ($cohort['programme_name'] ?? '') . ' ' .
                            ($cohort['cohort_label'] ?? '') . ' ' .
                            ($cohort['academic_year'] ?? '') . ' ' .
                            $status
                        );
                        ?>

                        <tr data-search="<?= cohort_escape($searchText) ?>">
                            <td>
                                <strong>
                                    <?= cohort_escape($cohort['name']) ?>
                                </strong>

                                <small>
                                    Class ID · CLS-<?= str_pad(
                                        (string) $cohort['id'],
                                        3,
                                        '0',
                                        STR_PAD_LEFT
                                    ) ?>
                                </small>

                                <span class="cohort-date">
                                    <?= cohort_escape($cohort['academic_year']) ?>
                                    <?php if (!empty($cohort['cohort_label'])): ?>
                                        · <?= cohort_escape($cohort['cohort_label']) ?>
                                    <?php endif; ?>
                                </span>
                            </td>

                            <td>
                                <strong>
                                    <?= cohort_escape($cohort['institution_name']) ?>
                                </strong>
                                <small>
                                    <?= cohort_escape($cohort['institution_code']) ?>
                                </small>
                            </td>

                            <td>
                                <?php if (!empty($cohort['programme_name'])): ?>
                                    <strong>
                                        <?= cohort_escape($cohort['programme_name']) ?>
                                    </strong>

                                <?php else: ?>
                                    <span>No programme</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= number_format((int) $cohort['student_count']) ?> / <?= $cohort['max_students'] !== null ? number_format((int)$cohort['max_students']) : '—' ?>
                            </td>
                            <td>
                                <?= cohort_escape($cohort['start_date'] ?: '—') ?> – <?= cohort_escape($cohort['end_date'] ?: '—') ?>
                            </td>

                            <td>
                                <span class="admin-status-badge <?= cohort_escape($status) ?>">
                                    <?= cohort_escape(ucfirst($status)) ?>
                                </span>
                            </td>

                            <td>
                                <a
                                    class="admin-table-action"
                                    href="admin-cohort-details.php?class_id=<?= (int) $cohort['id'] ?>"
                                    aria-label="View details for <?= cohort_escape($cohort['name']) ?>"
                                >
                                    View →
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="noSearchResults" style="display:none;">
                        <td colspan="7" class="admin-empty-state">
                            No cohorts match your search.
                        </td>
                    </tr>

                <?php else: ?>
                    <tr>
                        <td colspan="7" class="admin-empty-state">
                            No cohorts have been created yet.
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="admin-form-panel" id="createCohortPanel">
        <div>
            <p class="platform-eyebrow">New Cohort</p>
            <h2>Create a new cohort.</h2>
            <p>
                Connect a cohort with an institution and AIraut
                programme, then assign its academic year and cohort label.
            </p>
        </div>

        <form method="POST" action="admin-cohorts.php">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= cohort_escape(csrf_token()) ?>"
            >

            <div class="admin-form-grid">

                <div class="admin-form-field">
                    <label for="name">Cohort Name</label>
                    <input
                        type="text"
                        id="name"
                        name="name"
                        placeholder="e.g. Future Ready Cohort 2026"
                        maxlength="150"
                        required
                    >
                </div>

                <div class="admin-form-field">
                    <label>Institutions &amp; per-institution allocation</label>
                    <div style="border:1px solid #d9d5cb;padding:12px;max-height:260px;overflow:auto;background:#fffefa;">
                        <?php foreach ($institutions as $institution): ?>
                            <div style="padding:12px 0;border-bottom:1px solid #eee;">
                                <label style="display:flex;gap:8px;align-items:center;font-weight:700;margin-bottom:8px;">
                                    <input type="checkbox" name="institution_ids[]" value="<?= (int)$institution['id'] ?>">
                                    <?= cohort_escape($institution['name']) ?><?php if (!empty($institution['institution_code'])): ?> · <?= cohort_escape($institution['institution_code']) ?><?php endif; ?>
                                </label>
                                <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;">
                                    <label style="font-size:11px;">Capacity<input type="number" name="capacity_by_institution[<?= (int)$institution['id'] ?>]" min="1" max="100000" value="55" aria-label="Student capacity for <?= cohort_escape($institution['name']) ?>"></label>
                                    <label style="font-size:11px;">Start date<input type="date" name="start_date_by_institution[<?= (int)$institution['id'] ?>]"></label>
                                    <label style="font-size:11px;">Expiry date<input type="date" name="end_date_by_institution[<?= (int)$institution['id'] ?>]"></label>
                                </div>
                                <label style="font-size:12px;margin-top:6px;"><input type="checkbox" name="can_extend_by_institution[<?= (int)$institution['id'] ?>]" value="1"> Duration can be extended</label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <small style="color:#66809a;">Select institutions and set a separate capacity, start date, expiry date and extension permission for each one.</small>
                </div>

                <div class="admin-form-field">
                    <label for="programme_id">Programme</label>
                    <select id="programme_id" name="programme_id" required>
                        <option value="">Select programme</option>

                        <?php foreach ($programmes as $programme): ?>
                            <option value="<?= (int) $programme['id'] ?>">
                                <?= cohort_escape($programme['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="admin-form-field">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="active" selected>Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>

                <div class="admin-form-field">
                    <label for="academic_year">Academic Year</label>
                    <input
                        type="text"
                        id="academic_year"
                        name="academic_year"
                        placeholder="e.g. 2026-2027"
                        maxlength="20"
                        required
                    >
                </div>

                <div class="admin-form-field">
                    <label for="cohort_label">Cohort Label (optional)</label>
                    <input
                        type="text"
                        id="cohort_label"
                        name="cohort_label"
                        placeholder="e.g. Future Ready Cohort"
                        maxlength="100"
                    >
                </div>

            </div>

            <div class="admin-form-actions">
                <button
                    type="submit"
                    class="admin-primary-button"
                >
                    Create Cohort →
                </button>
            </div>
        </form>
    </section>

</main>

<footer class="platform-footer">
    <div>
        <strong>AIraut</strong>
        <span>Future Readiness Development System</span>
    </div>

    <span>ADMIN · COHORTS</span>
</footer>

<script>
const searchInput = document.getElementById('cohortSearch');
const rows = document.querySelectorAll('#cohortTableBody tr[data-search]');
const noResults = document.getElementById('noSearchResults');

if (searchInput) {
    searchInput.addEventListener('input', function () {
        const query = this.value.toLowerCase().trim();
        let visibleRows = 0;

        rows.forEach(function (row) {
            const searchableText = row.getAttribute('data-search') || '';
            const matches = searchableText.includes(query);

            row.style.display = matches ? '' : 'none';

            if (matches) {
                visibleRows++;
            }
        });

        if (noResults) {
            noResults.style.display =
                visibleRows === 0 && query !== '' ? '' : 'none';
        }
    });
}
</script>

</body>
</html>
