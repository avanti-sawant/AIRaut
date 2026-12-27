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

/**
 * Signs the user out when their account is no longer active or has lost its role.
 * Called from config/database.php, so it runs on every page that uses the database.
 */
function end_session_if_account_inactive(mysqli $conn): void
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
        return;
    }
    $userId = (int) $_SESSION['user_id'];
    $role = (string) $_SESSION['role'];
    $stmt = $conn->prepare(
        "SELECT u.id FROM users u
         INNER JOIN user_roles ur ON ur.user_id = u.id
         INNER JOIN roles r ON r.id = ur.role_id
         WHERE u.id = ? AND u.status = 'active' AND r.code = ? LIMIT 1"
    );
    $stmt->bind_param('is', $userId, $role);
    $stmt->execute();
    $active = $stmt->get_result()->fetch_assoc() !== null;
    $stmt->close();
    if (!$active) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
}

/** Shows a readable error page with a way back, instead of a line of bare text. */
function airaut_error_page(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    $titles = [400 => 'Something isn\'t right.', 403 => 'You can\'t open this.', 404 => 'We couldn\'t find that.'];
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $role = current_user_role();
    $back = app_url($role !== null ? role_dashboard_path($role) : 'student-login.html');
    $label = $role !== null ? 'Go to my dashboard' : 'Go to sign in';
    $title = $titles[$status] ?? 'Something went wrong.';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . $h($title) . ' | AIraut</title>'
        . '<link rel="stylesheet" href="' . $h(app_url('style.css')) . '">'
        . '<link rel="stylesheet" href="' . $h(app_url('assets/css/airaut-design-system.css')) . '">'
        . '<link rel="stylesheet" href="' . $h(app_url('assets/css/airaut-experience-v11.css')) . '"></head>'
        . '<body style="background:#faf9f5;color:#102a43;"><header class="platform-header"><a href="' . $h($back) . '" class="platform-brand">'
        . '<img src="' . $h(app_url('assets/airaut-logo.png')) . '" alt="AIraut"></a></header>'
        . '<main style="max-width:600px;margin:50px auto;padding:36px;background:#fffefa;border:1px solid #d9d5cb;border-radius:20px;">'
        . '<h1 style="margin:0 0 14px;">' . $h($title) . '</h1><p style="line-height:1.6;margin:0 0 24px;">' . $h($message) . '</p>'
        . '<p><a href="' . $h($back) . '" style="color:#08776f;font-weight:700;">' . $h($label) . ' →</a></p></main></body></html>';
    exit;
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
        airaut_error_page(403, 'This page is for a different type of account.');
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
