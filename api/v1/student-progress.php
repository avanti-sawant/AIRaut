<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    api_json(405, ['status' => 'error', 'code' => 'method_not_allowed', 'message' => 'GET required.']);
}

$user = api_require_auth($conn, ['student']);
if (!student_has_active_enrollment($conn, (int) $user['id'])) {
    api_json(403, ['status' => 'error', 'code' => 'cohort_required', 'message' => 'Active cohort enrollment is required before accessing student progress.']);
}
$service = new StudentService($conn);
$summary = $service->getProgressSummary($user['id']);

api_json(200, ['status' => 'ok', 'data' => $summary]);
