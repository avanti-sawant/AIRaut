<?php
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/../config/database.php';

function oauth_fail(string $code, ?string $inviteToken = null, string $role = 'student'): never
{
    unset($_SESSION['google_oauth'], $_SESSION['invite_consent_attestation']);
    if ($inviteToken !== null && preg_match('/^[a-f0-9]{64}$/', $inviteToken)) {
        header('Location: ' . app_url('accept-invite.php?token=' . rawurlencode($inviteToken) . '&error=' . rawurlencode($code)), true, 303);
        exit;
    }
    header('Location: ' . app_url('student-login.html?error=' . rawurlencode($code) . '&role=' . rawurlencode($role)), true, 303);
    exit;
}

$oauthSession = $_SESSION['google_oauth'] ?? null;
$consentAttestation = $_SESSION['invite_consent_attestation'] ?? null;
unset($_SESSION['google_oauth'], $_SESSION['invite_consent_attestation']);

$inviteToken = is_array($oauthSession) && !empty($oauthSession['invite_token'])
    ? (string) $oauthSession['invite_token']
    : null;
$requestedRole = is_array($oauthSession) && !empty($oauthSession['requested_role'])
    ? (string) $oauthSession['requested_role']
    : 'student';

if (!empty($_GET['error'])) {
    oauth_fail('oauth_error', $inviteToken, $requestedRole);
}

if (!is_array($oauthSession)
    || empty($oauthSession['state'])
    || empty($oauthSession['nonce'])
    || (time() - (int) ($oauthSession['created_at'] ?? 0)) > 600) {
    oauth_fail('oauth_error', $inviteToken, $requestedRole);
}

$state = (string) ($_GET['state'] ?? '');
$code = (string) ($_GET['code'] ?? '');
if ($state === '' || $code === '' || !hash_equals((string) $oauthSession['state'], $state)) {
    oauth_fail('oauth_error', $inviteToken, $requestedRole);
}

$clientId = trim((string) airaut_config('google_client_id', ''));
$clientSecret = trim((string) airaut_config('google_client_secret', ''));
$redirectUri = trim((string) airaut_config('google_redirect_uri', '')) ?: full_app_url('auth/google-callback.php');
if ($clientId === '' || $clientSecret === '') {
    oauth_fail('oauth_unconfigured', $inviteToken, $requestedRole);
}

$tokenCh = curl_init('https://oauth2.googleapis.com/token');
curl_setopt_array($tokenCh, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'code' => $code,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code',
        'code_verifier' => (string) ($oauthSession['code_verifier'] ?? ''),
    ]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => true,
]);
$tokenRaw = curl_exec($tokenCh);
$tokenHttp = (int) curl_getinfo($tokenCh, CURLINFO_HTTP_CODE);
curl_close($tokenCh);
if (!is_string($tokenRaw) || $tokenHttp !== 200) {
    oauth_fail('oauth_error', $inviteToken, $requestedRole);
}

$tokenData = json_decode($tokenRaw, true);
$idToken = (string) ($tokenData['id_token'] ?? '');
if ($idToken === '') {
    oauth_fail('oauth_error', $inviteToken, $requestedRole);
}

$verifyCh = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken));
curl_setopt_array($verifyCh, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => true]);
$claimsRaw = curl_exec($verifyCh);
$claimsHttp = (int) curl_getinfo($verifyCh, CURLINFO_HTTP_CODE);
curl_close($verifyCh);
if (!is_string($claimsRaw) || $claimsHttp !== 200) {
    oauth_fail('oauth_error', $inviteToken, $requestedRole);
}

$claims = json_decode($claimsRaw, true);
$aud = (string) ($claims['aud'] ?? '');
$iss = (string) ($claims['iss'] ?? '');
$sub = (string) ($claims['sub'] ?? '');
$exp = (int) ($claims['exp'] ?? 0);
$returnedNonce = (string) ($claims['nonce'] ?? '');
$expectedNonce = (string) ($oauthSession['nonce'] ?? '');
$email = (string) ($claims['email'] ?? '');
$emailVerified = ($claims['email_verified'] ?? false) === true || ($claims['email_verified'] ?? '') === 'true';
$name = (string) ($claims['name'] ?? '');

if (!hash_equals($clientId, $aud)
    || !in_array($iss, ['https://accounts.google.com', 'accounts.google.com'], true)
    || $sub === ''
    || $exp <= time()
    || $expectedNonce === ''
    || $returnedNonce === ''
    || !hash_equals($expectedNonce, $returnedNonce)) {
    oauth_fail('oauth_error', $inviteToken, $requestedRole);
}

try {
    $authService = new AuthService($conn);
    $user = $authService->authenticateOrAcceptWithGoogle(
        $sub,
        $email,
        $emailVerified,
        $name,
        $inviteToken,
        is_array($consentAttestation) ? $consentAttestation : null,
        $requestedRole
    );
    establish_authenticated_session($user);
if (($user['role'] ?? '') === 'student' && !empty($_SESSION['pending_student_join_code'])) {
    header('Location: ' . app_url('student-join-cohort.php?code=' . rawurlencode((string)$_SESSION['pending_student_join_code'])), true, 303);
    exit;
}
if (($user['role'] ?? '') === 'faculty' && !empty($_SESSION['pending_faculty_join_code'])) {
    header('Location: ' . app_url('faculty-join-cohort.php?code=' . rawurlencode((string)$_SESSION['pending_faculty_join_code'])), true, 303);
    exit;
}

    if ($user['role'] === 'student' && !student_has_active_enrollment($conn, (int) $user['id'])) {
        header('Location: ' . app_url('student-join-cohort.php?welcome=1'), true, 303);
        exit;
    }

    header('Location: ' . app_url(role_dashboard_path((string) $user['role'])), true, 303);
    exit;
} catch (Throwable $e) {
    error_log('AIraut Google OAuth authorization notice: ' . $e->getMessage());
    $msgLower = strtolower($e->getMessage());
    $errCode = (str_contains($msgLower, 'consent') || str_contains($msgLower, 'guardian') || str_contains($msgLower, 'acknowledgement'))
        ? 'consent_required'
        : 'oauth_uninvited';
    oauth_fail($errCode, $inviteToken, $requestedRole);
}
