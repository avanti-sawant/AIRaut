<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

$user = api_require_auth($conn, ['institution']);
$instService = new InstitutionService($conn);
$institution = $instService->requireRepresentativeInstitution($user['id']);
$institutionId = (int) $institution['id'];

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'GET') {
    $cohorts = $instService->getInstitutionCohorts($institutionId, false);
    api_json(200, [
        'status' => 'ok',
        'data' => [
            'institution' => ['id' => $institutionId, 'name' => $institution['name']],
            'cohorts' => $cohorts,
        ],
    ]);
} elseif ($method === 'POST') {
    $body = api_read_json_body();
    try {
        $classId = $instService->createCohort(
            $institutionId,
            $user['id'],
            (string) ($body['name'] ?? ''),
            (int) ($body['programme_id'] ?? 0),
            (string) ($body['academic_year'] ?? ''),
            (string) ($body['cohort_label'] ?? ''),
            (string) ($body['status'] ?? 'active')
        );
        api_json(201, ['status' => 'ok', 'data' => ['cohort_id' => $classId]]);
    } catch (Throwable $e) {
        api_json(400, ['status' => 'error', 'code' => 'validation_error', 'message' => $e->getMessage()]);
    }
} elseif (in_array($method, ['PUT', 'PATCH'], true)) {
    $body = api_read_json_body();
    try {
        $updated = $instService->updateCohort(
            $institutionId,
            $user['id'],
            (int) ($body['class_id'] ?? 0),
            (string) ($body['name'] ?? ''),
            (string) ($body['academic_year'] ?? ''),
            (string) ($body['cohort_label'] ?? ''),
            (string) ($body['status'] ?? 'active')
        );
        api_json(200, ['status' => 'ok', 'data' => ['updated' => $updated]]);
    } catch (Throwable $e) {
        api_json(400, ['status' => 'error', 'code' => 'validation_error', 'message' => $e->getMessage()]);
    }
} else {
    api_json(405, ['status' => 'error', 'code' => 'method_not_allowed', 'message' => 'GET, POST, PUT, or PATCH required.']);
}
