<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    api_json(405, ['status' => 'error', 'code' => 'method_not_allowed', 'message' => 'POST required.']);
}

$user = api_require_auth($conn, ['student', 'faculty']);
if ($user['role'] === 'student' && !student_has_active_enrollment($conn, (int) $user['id'])) {
    api_json(403, ['status' => 'error', 'code' => 'cohort_required', 'message' => 'Active cohort enrollment is required before using the AI Learning Companion.']);
}
$body = api_read_json_body();
$prompt = (string) ($body['prompt'] ?? '');
$moduleId = isset($body['module_id']) ? (int) $body['module_id'] : null;

$companion = new GeminiCompanionService($conn);
$result = $companion->askCompanion($user['id'], $prompt, $moduleId ?: null, null);

if (!$result['ok']) {
    $code = (string) ($result['code'] ?? 'error');
    $status = match ($code) {
        'quota_exceeded' => 429,
        'not_configured' => 503,
        'consent_required', 'unauthorized' => 403,
        default => 400,
    };
    api_json($status, ['status' => 'error', 'code' => $code, 'message' => $result['message']]);
}

api_json(200, ['status' => 'ok', 'data' => $result]);
