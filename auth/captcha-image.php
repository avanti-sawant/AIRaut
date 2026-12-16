<?php
require_once __DIR__ . '/session.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
header('X-Content-Type-Options: nosniff');

$purpose = ImageCaptcha::normalizePurpose((string) ($_GET['purpose'] ?? 'register'));
$code = ImageCaptcha::generateChallenge($purpose);
ImageCaptcha::renderPng($code);
exit;
