<?php
ob_start();
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/../config/database.php';

function login_redirect(string $path): never
{
    header('Location: ' . app_url($path), true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    login_redirect('student-login.html');
}

require_csrf_token();

if (!ImageCaptcha::verify('login', (string)($_POST['captcha_code'] ?? ''))) {
    login_redirect('student-login.html?error=captcha&role=' . rawurlencode((string)($_POST['role'] ?? 'student'))
        . '&email=' . rawurlencode(trim((string)($_POST['email'] ?? ''))));
}

$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$password = (string) ($_POST['password'] ?? '');
$requestedRole = strtolower(trim((string) ($_POST['role'] ?? '')));
$allowedRoles = ['student', 'faculty', 'institution', 'admin'];
$ip = airaut_client_ip();

if (!in_array($requestedRole, $allowedRoles, true)) {
    login_redirect('student-login.html?error=role_required');
}
if ($email === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    login_redirect('student-login.html?error=invalid&role=' . rawurlencode($requestedRole));
}

$limiter = new RateLimiter($conn);
if ($limiter->isBlocked($email, $ip, 'login', 5, 15)) {
    login_redirect('student-login.html?error=rate_limited&role=' . rawurlencode($requestedRole) . '&email=' . rawurlencode($email));
}

$authService = new AuthService($conn);
$result = $authService->authenticateLocal($email, $password, $requestedRole);

if (!$result['ok']) {
    $limiter->record($email, $ip, 'login', false);
    $errCode = (string) ($result['error'] ?? 'invalid');
    login_redirect('student-login.html?error=' . rawurlencode($errCode) . '&role=' . rawurlencode($requestedRole) . '&email=' . rawurlencode($email));
}

$limiter->record($email, $ip, 'login', true);
$user = $result['user'];
establish_authenticated_session($user);

if ($user['role'] === 'faculty' && !empty($_SESSION['pending_faculty_join_code'])) {
    login_redirect('faculty-join-cohort.php?code=' . rawurlencode((string)$_SESSION['pending_faculty_join_code']));
}

// A join link opened before signing in only matters to students who have no cohort yet.
if ($user['role'] === 'student' && !student_has_active_enrollment($conn, (int) $user['id'])) {
    $pendingCode = (string) ($_SESSION['pending_student_join_code'] ?? '');
    login_redirect('student-join-cohort.php' . ($pendingCode !== '' ? '?code=' . rawurlencode($pendingCode) : ''));
}

login_redirect(role_dashboard_path((string) $user['role']));
