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
} elseif (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    // Cohorts are created and edited by AIraut admins only (same rule as the web pages).
    api_json(403, ['status' => 'error', 'code' => 'forbidden', 'message' => 'Cohorts are created and managed by AIraut Admin.']);
} else {
    api_json(405, ['status' => 'error', 'code' => 'method_not_allowed', 'message' => 'GET required.']);
}
