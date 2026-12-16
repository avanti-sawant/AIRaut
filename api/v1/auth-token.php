<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    api_json(405, ['status' => 'error', 'code' => 'method_not_allowed', 'message' => 'POST required.']);
}

$body = api_read_json_body();
$email = strtolower(trim((string) ($body['email'] ?? '')));
$password = (string) ($body['password'] ?? '');
$role = strtolower(trim((string) ($body['role'] ?? 'student')));
$deviceLabel = (string) ($body['device_label'] ?? 'mobile-app');
$ip = airaut_client_ip();

if (!in_array($role, ['student', 'faculty', 'institution', 'admin'], true) || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
    api_json(400, ['status' => 'error', 'code' => 'invalid_request', 'message' => 'Email, password, and valid role are required.']);
}

$limiter = new RateLimiter($conn);
if ($limiter->isBlocked($email, $ip, 'api_login', 5, 15)) {
    api_json(429, ['status' => 'error', 'code' => 'rate_limited', 'message' => 'Too many failed attempts. Try again in 15 minutes.']);
}

$authService = new AuthService($conn);
$res = $authService->authenticateLocal($email, $password, $role);
if (!$res['ok']) {
    $limiter->record($email, $ip, 'api_login', false);
    api_json(401, ['status' => 'error', 'code' => $res['error'] ?? 'invalid', 'message' => 'Authentication failed.']);
}

$limiter->record($email, $ip, 'api_login', true);
$user = $res['user'];
$token = $authService->issueApiToken((int) $user['id'], $deviceLabel, 30);

api_json(200, [
    'status' => 'ok',
    'data' => [
        'token_type' => 'Bearer',
        'access_token' => $token,
        'expires_in_days' => 30,
        'user' => [
            'id' => (int) $user['id'],
            'full_name' => (string) $user['full_name'],
            'email' => (string) $user['email'],
            'role' => (string) $user['role'],
        ],
    ],
]);
