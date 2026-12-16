<?php
require_once __DIR__ . '/../src/bootstrap.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
    || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$maxIdleSeconds = 7200;
if (!empty($_SESSION['user_id']) && !empty($_SESSION['last_activity_at'])) {
    if ((time() - (int) $_SESSION['last_activity_at']) > $maxIdleSeconds) {
        $_SESSION = [];
        session_destroy();
        session_start();
    }
}
if (!empty($_SESSION['user_id'])) {
    $_SESSION['last_activity_at'] = time();
}

function app_base_path(): string
{
    static $base = null;
    if ($base !== null) return $base;
    $projectRoot = realpath(dirname(__DIR__));
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (!$projectRoot || !$docRoot) return $base = '';
    $root = str_replace('\\', '/', $docRoot);
    $project = str_replace('\\', '/', $projectRoot);
    if ($project === $root) return $base = '';
    if (strpos($project, rtrim($root, '/') . '/') !== 0) return $base = '';
    $relative = substr($project, strlen(rtrim($root, '/')) + 1);
    $segments = array_map('rawurlencode', explode('/', $relative));
    return $base = '/' . implode('/', $segments);
}

function app_url(string $path = ''): string
{
    return app_base_path() . '/' . ltrim($path, '/');
}

function full_app_url(string $path = ''): string
{
    $configured = rtrim((string) airaut_config('app_url', ''), '/');
    if ($configured !== '') return $configured . '/' . ltrim($path, '/');
    $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
               strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . app_url($path);
}

function require_login(): void
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
        header('Location: ' . app_url('student-login.html'), true, 303);
        exit;
    }
}

function require_role(string $required_role): void
{
    require_login();
    if (!hash_equals($required_role, (string) ($_SESSION['role'] ?? ''))) {
        http_response_code(403);
        exit('Access denied.');
    }
}

function current_user_id(): ?int { return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null; }
function current_user_role(): ?string { return isset($_SESSION['role']) ? (string) $_SESSION['role'] : null; }

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function require_csrf_token(): void
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($submittedToken) || $submittedToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid security token. Please refresh the page and try again.');
    }
}

function establish_authenticated_session(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['name'] = (string) $user['full_name'];
    $_SESSION['email'] = (string) $user['email'];
    $_SESSION['role'] = (string) $user['role'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['last_activity_at'] = time();
}

function role_dashboard_path(string $role): string
{
    $destinations = [
        'student' => 'student-dashboard.php',
        'faculty' => 'faculty-dashboard.php',
        'institution' => 'institution-dashboard.php',
        'admin' => 'admin-dashboard.php',
    ];
    return $destinations[$role] ?? 'student-login.html';
}

function student_has_active_enrollment(mysqli $conn, int $userId): bool
{
    $stmt = $conn->prepare(
        "SELECT se.id
         FROM student_enrollments se
         INNER JOIN classes c ON c.id = se.class_id AND c.status = 'active'
         INNER JOIN institutions i ON i.id = c.institution_id AND i.status = 'active'
         WHERE se.student_user_id = ? AND se.status = 'active'
         LIMIT 1"
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row !== null;
}

/**
 * Enforces mandatory active institution cohort enrollment for student users.
 * - Verifies authentication and 'student' role via require_role('student').
 * - Checks student_enrollments joined with active classes and active institutions.
 * - Redirects unenrolled students (HTTP 303) to student-join-cohort.php.
 * - Guards against redirect loops if invoked on student-join-cohort.php or auth/logout endpoints.
 */
function require_student_cohort(mysqli $conn): void
{
    require_role('student');

    $scriptName = basename((string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
    $exemptScripts = [
        'student-join-cohort.php',
        'logout.php',
        'verify-email.php',
        'google-callback.php',
        'google-login.php',
        'login.php',
    ];
    if (in_array($scriptName, $exemptScripts, true)) {
        return;
    }

    $userId = current_user_id();
    if ($userId === null || $userId <= 0 || !student_has_active_enrollment($conn, $userId)) {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Location: ' . app_url('student-join-cohort.php'), true, 303);
        exit;
    }
}
