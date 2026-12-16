<?php
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/../config/database.php';

$clientId = trim((string) airaut_config('google_client_id', ''));
$clientSecret = trim((string) airaut_config('google_client_secret', ''));
$redirectUri = trim((string) airaut_config('google_redirect_uri', '')) ?: full_app_url('auth/google-callback.php');

if ($clientId === '' || $clientSecret === '') {
    unset($_SESSION['invite_consent_attestation']);
    header('Location: ' . app_url('student-login.html?error=oauth_unconfigured'), true, 303);
    exit;
}

$ip = airaut_client_ip();
$limiter = new RateLimiter($conn);
if ($limiter->isBlocked($ip, $ip, 'google_oauth_start', 15, 15)) {
    header('Location: ' . app_url('student-login.html?error=rate_limited'), true, 303);
    exit;
}
$limiter->record($ip, $ip, 'google_oauth_start', true);

$requestedRole = strtolower(trim((string) ($_GET['role'] ?? 'student')));
if (!in_array($requestedRole, ['student', 'faculty', 'institution', 'admin'], true)) {
    $requestedRole = 'student';
}

$inviteToken = trim((string) ($_GET['invite_token'] ?? ''));
$invitationId = 0;

if ($inviteToken !== '') {
    if (!preg_match('/^[a-f0-9]{64}$/', $inviteToken)) {
        unset($_SESSION['invite_consent_attestation']);
        header('Location: ' . app_url('student-login.html?error=oauth_error'), true, 303);
        exit;
    }

    $invService = new InvitationService($conn);
    $inv = $invService->validateToken($inviteToken);
    if (!$inv) {
        unset($_SESSION['invite_consent_attestation']);
        header('Location: ' . app_url('accept-invite.php?token=' . rawurlencode($inviteToken) . '&error=oauth_error'), true, 303);
        exit;
    }
    $invitationId = (int) $inv['id'];

    if (($inv['target_role'] ?? '') === 'student') {
        $attestation = $_SESSION['invite_consent_attestation'] ?? null;
        $expectedHash = hash('sha256', $inviteToken);
        if (!is_array($attestation)
            || (int) ($attestation['invitation_id'] ?? 0) !== $invitationId
            || !hash_equals($expectedHash, (string) ($attestation['token_hash'] ?? ''))
            || (int) ($attestation['expires_at'] ?? 0) <= time()
            || empty($attestation['student_acknowledged'])
            || (empty($attestation['guardian_cosigned']) && empty($inv['guardian_auth_attested']))) {
            unset($_SESSION['invite_consent_attestation']);
            header('Location: ' . app_url('accept-invite.php?token=' . rawurlencode($inviteToken) . '&error=consent_required'), true, 303);
            exit;
        }
    }
} else {
    unset($_SESSION['invite_consent_attestation']);
}

$state = bin2hex(random_bytes(24));
$nonce = bin2hex(random_bytes(24));
$codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

$_SESSION['google_oauth'] = [
    'state' => $state,
    'nonce' => $nonce,
    'code_verifier' => $codeVerifier,
    'invite_token' => $inviteToken,
    'invitation_id' => $invitationId,
    'requested_role' => $requestedRole,
    'created_at' => time(),
];

$params = http_build_query([
    'client_id' => $clientId,
    'redirect_uri' => $redirectUri,
    'response_type' => 'code',
    'scope' => 'openid email profile',
    'state' => $state,
    'nonce' => $nonce,
    'code_challenge' => $codeChallenge,
    'code_challenge_method' => 'S256',
    'prompt' => 'select_account',
]);

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $params, true, 302);
exit;
