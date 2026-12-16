<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/Security/AuditLogger.php';
require_once __DIR__ . '/Security/RateLimiter.php';
require_once __DIR__ . '/Security/CaptchaVerifier.php';
require_once __DIR__ . '/Security/ImageCaptcha.php';
require_once __DIR__ . '/Security/StorageManager.php';
require_once __DIR__ . '/Services/MailerService.php';
require_once __DIR__ . '/Services/ConsentService.php';
require_once __DIR__ . '/Services/InvitationService.php';
require_once __DIR__ . '/Services/CohortCodeService.php';
require_once __DIR__ . '/Services/AuthService.php';
require_once __DIR__ . '/Services/InstitutionService.php';
require_once __DIR__ . '/Services/StudentService.php';
require_once __DIR__ . '/Services/FacultyService.php';
require_once __DIR__ . '/Services/GeminiCompanionService.php';

if (!function_exists('airaut_client_ip')) {
    function airaut_client_ip(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (in_array($remote, ['127.0.0.1', '::1'], true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
            $candidate = trim($parts[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
        return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '0.0.0.0';
    }
}
