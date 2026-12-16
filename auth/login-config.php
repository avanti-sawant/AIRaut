<?php
require_once __DIR__ . '/session.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$googleClientId = trim((string) airaut_config('google_client_id', ''));
$googleSecret = trim((string) airaut_config('google_client_secret', ''));

echo json_encode([
    'csrf_token' => csrf_token(),
    'google_oauth_enabled' => ($googleClientId !== '' && $googleSecret !== ''),
    'image_captcha_enabled' => true,
], JSON_UNESCAPED_SLASHES);
