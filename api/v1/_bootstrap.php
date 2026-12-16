<?php
declare(strict_types=1);

require_once __DIR__ . '/../../auth/session.php';
require_once __DIR__ . '/../../config/database.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

function api_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_require_auth(mysqli $conn, ?array $allowedRoles = null): array
{
    $authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $isBearer = false;

    if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) {
        $isBearer = true;
        $authService = new AuthService($conn);
        $tokenUser = $authService->resolveApiToken(trim($m[1]));
        if (!$tokenUser) {
            api_json(401, ['status' => 'error', 'code' => 'invalid_token', 'message' => 'Invalid or expired API token.']);
        }
        $user = [
            'id' => (int) $tokenUser['user_id'],
            'full_name' => (string) $tokenUser['full_name'],
            'email' => (string) $tokenUser['email'],
            'role' => (string) $tokenUser['role'],
        ];
    } elseif (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
        $user = [
            'id' => (int) $_SESSION['user_id'],
            'full_name' => (string) ($_SESSION['name'] ?? ''),
            'email' => (string) ($_SESSION['email'] ?? ''),
            'role' => (string) $_SESSION['role'],
        ];
    } else {
        api_json(401, ['status' => 'error', 'code' => 'unauthenticated', 'message' => 'Authentication required.']);
    }

    if (!$isBearer) {
        api_require_csrf_for_session();
    }

    if ($allowedRoles !== null && !in_array($user['role'], $allowedRoles, true)) {
        api_json(403, ['status' => 'error', 'code' => 'forbidden', 'message' => 'Insufficient role permissions.']);
    }

    return $user;
}

function api_require_csrf_for_session(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $submittedToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    if (
        !is_string($sessionToken) || $sessionToken === '' ||
        !is_string($submittedToken) || $submittedToken === '' ||
        !hash_equals($sessionToken, $submittedToken)
    ) {
        api_json(403, [
            'status' => 'error',
            'code' => 'csrf_failed',
            'message' => 'A valid X-CSRF-Token header is required for session-authenticated state-changing requests.',
        ]);
    }
}

function api_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return $_POST;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}
