<?php
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/config/database.php';

require_role('student');

// Block direct POST submissions from students without an active institution cohort enrollment
$userId = (int) current_user_id();
if ($userId <= 0 || !student_has_active_enrollment($conn, $userId)) {
    http_response_code(403);
    exit('Active cohort enrollment is required before submitting work.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

require_csrf_token();

$userId = (int) current_user_id();

$consentService = new ConsentService($conn);
if (!$consentService->hasActiveConsent($userId)) {
    http_response_code(403);
    exit('Privacy consent acknowledgement is required before submitting work.');
}

$assignmentId = isset($_POST['assignment_id']) ? (int) $_POST['assignment_id'] : 0;
$response = trim((string) ($_POST['response'] ?? ''));

if ($assignmentId <= 0 || $response === '') {
    http_response_code(400);
    exit('Assignment and reflection are required.');
}

$sql = "
    SELECT aa.id
    FROM activity_assignments aa
    INNER JOIN classes c ON c.id = aa.class_id
    INNER JOIN student_enrollments se ON se.class_id = c.id
    INNER JOIN activities a ON a.id = aa.activity_id
    WHERE aa.id = ?
      AND se.student_user_id = ?
      AND se.status = 'active'
      AND c.status = 'active'
      AND aa.status = 'open'
      AND a.status = 'published'
    LIMIT 1
";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    http_response_code(500);
    exit('Unable to verify the assignment.');
}
$stmt->bind_param('ii', $assignmentId, $userId);
$stmt->execute();
$assignment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$assignment) {
    http_response_code(403);
    exit('This assignment is not available to you.');
}

$stmt = $conn->prepare("
    SELECT id, status, faculty_decision
    FROM submissions
    WHERE assignment_id = ? AND student_user_id = ?
    ORDER BY id DESC
    LIMIT 1
");
$stmt->bind_param('ii', $assignmentId, $userId);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();

$isResubmission = false;
if ($existing) {
    if (!in_array(($existing['faculty_decision'] ?? ''), ['needs_revision'], true) && ($existing['status'] ?? '') !== 'needs_revision') {
        header('Location: student-submit.php?assignment_id=' . $assignmentId . '&error=already_submitted');
        exit;
    }
    $isResubmission = true;
}

$fileReference = null;
$uploadedPath = null;
$hasFile = isset($_FILES['work_file']) && ($_FILES['work_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

if ($hasFile) {
    try {
        $storageManager = new StorageManager(__DIR__);
        $storedFile = $storageManager->storeSubmissionFile($_FILES['work_file']);
        $fileReference = $storedFile['file_reference'];
        $uploadedPath = $storedFile['physical_path'];
    } catch (InvalidArgumentException $validationError) {
        http_response_code(400);
        exit($validationError->getMessage());
    } catch (Throwable $storageError) {
        error_log('AIraut upload storage error: ' . $storageError->getMessage());
        http_response_code(500);
        exit('Unable to securely store the uploaded file. Please contact support.');
    }
}

try {
    $conn->begin_transaction();
    $status = $isResubmission ? 'resubmitted' : 'submitted';

    $stmt = $conn->prepare("
        INSERT INTO submissions (assignment_id, student_user_id, reflection_text, file_reference, status, submitted_at)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");
    $stmt->bind_param('iisss', $assignmentId, $userId, $response, $fileReference, $status);
    $stmt->execute();
    $submissionId = (int) $stmt->insert_id;
    $stmt->close();

    $pr = $conn->prepare("
        INSERT INTO progress_records (student_user_id, assignment_id, completion_status)
        VALUES (?, ?, 'submitted')
        ON DUPLICATE KEY UPDATE completion_status = 'submitted'
    ");
    $pr->bind_param('ii', $userId, $assignmentId);
    $pr->execute();
    $pr->close();

    $conn->commit();
    (new AuditLogger($conn))->log($userId, null, 'student.submission.created', 'submission', $submissionId, ['assignment_id' => $assignmentId]);
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    if ($uploadedPath !== null && is_file($uploadedPath)) {
        @unlink($uploadedPath);
    }
    error_log('AIraut submission error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to save your submission. Please try again.');
}

header('Location: student-submit.php?assignment_id=' . $assignmentId . '&submitted=1');
exit;
