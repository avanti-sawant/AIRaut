<?php
declare(strict_types=1);

class CaptchaVerifier
{
    public static function isProduction(): bool
    {
        return strtolower(trim((string) airaut_config('app_env', 'local'))) === 'production';
    }

    public static function isConfigured(): bool
    {
        return trim((string) airaut_config('turnstile_site_key', '')) !== ''
            && trim((string) airaut_config('turnstile_secret_key', '')) !== '';
    }

    public static function isMisconfiguredInProduction(): bool
    {
        return self::isProduction() && !self::isConfigured();
    }

    public static function isEnabled(): bool
    {
        return self::isConfigured();
    }

    public static function siteKey(): string
    {
        return (string) airaut_config('turnstile_site_key', '');
    }

    public static function verify(?string $token, string $remoteIp): bool
    {
        if (!self::isConfigured()) {
            if (self::isProduction()) {
                error_log('AIraut CRITICAL: Turnstile CAPTCHA keys are missing in APP_ENV=production. Failing closed.');
                return false;
            }
            return true;
        }

        $token = trim((string) $token);
        if ($token === '' || strlen($token) > 2048) {
            return false;
        }

        $payload = http_build_query([
            'secret' => (string) airaut_config('turnstile_secret_key', ''),
            'response' => $token,
            'remoteip' => $remoteIp,
        ]);

        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($raw) || $httpCode !== 200) {
            return false;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) && !empty($decoded['success']);
    }
}
