<?php
declare(strict_types=1);

if (!function_exists('airaut_load_env')) {
    function airaut_load_env(): void
    {
        static $loaded = false;
        if ($loaded) return;
        $loaded = true;

        $candidates = [
            dirname(__DIR__, 3) . '/.env',
            dirname(__DIR__, 2) . '/.env',
            dirname(__DIR__) . '/.env',
        ];

        foreach ($candidates as $envPath) {
            if (is_file($envPath) && is_readable($envPath)) {
                $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (!is_array($lines)) continue;
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || strpos($trimmed, '#') === 0 || strpos($trimmed, '=') === false) {
                        continue;
                    }
                    [$key, $val] = explode('=', $trimmed, 2);
                    $key = trim($key);
                    $val = trim($val);
                    if ((substr($val, 0, 1) === '"' && substr($val, -1) === '"') ||
                        (substr($val, 0, 1) === "'" && substr($val, -1) === "'")) {
                        $val = substr($val, 1, -1);
                    }
                    if ($key !== '' && getenv($key) === false) {
                        putenv($key . '=' . $val);
                        $_ENV[$key] = $val;
                    }
                }
                break;
            }
        }
    }
}
airaut_load_env();

if (!function_exists('airaut_config')) {
    function airaut_config(string $key, $default = null)
    {
        static $fileConfig = null;
        if ($fileConfig === null) {
            $prodFile = __DIR__ . '/production.php';
            // Discard stray output (such as a blank line before <?php in production.php):
            // it would be sent ahead of images and JSON and corrupt them.
            ob_start();
            try {
                $loaded = (is_file($prodFile) && is_readable($prodFile)) ? require $prodFile : [];
            } finally {
                ob_end_clean();
            }
            $fileConfig = is_array($loaded) ? $loaded : [];
        }

        $envMap = [
            'app_env' => 'APP_ENV',
            'app_url' => 'APP_URL',
            'app_key' => 'APP_KEY',
            'host' => 'AIRAUT_DB_HOST',
            'dbname' => 'AIRAUT_DB_NAME',
            'username' => 'AIRAUT_DB_USER',
            'password' => 'AIRAUT_DB_PASSWORD',
            'upload_dir' => 'AIRAUT_UPLOAD_DIR',
            'google_client_id' => 'GOOGLE_CLIENT_ID',
            'google_client_secret' => 'GOOGLE_CLIENT_SECRET',
            'google_redirect_uri' => 'GOOGLE_REDIRECT_URI',
            'captcha_provider' => 'CAPTCHA_PROVIDER',
            'turnstile_site_key' => 'TURNSTILE_SITE_KEY',
            'turnstile_secret_key' => 'TURNSTILE_SECRET_KEY',
            'mail_from_address' => 'MAIL_FROM_ADDRESS',
            'mail_from_name' => 'MAIL_FROM_NAME',
            'smtp_host' => 'SMTP_HOST',
            'smtp_port' => 'SMTP_PORT',
            'smtp_user' => 'SMTP_USER',
            'smtp_password' => 'SMTP_PASSWORD',
            'smtp_encryption' => 'SMTP_ENCRYPTION',
            'gemini_api_key' => 'GEMINI_API_KEY',
            'gemini_model' => 'GEMINI_MODEL',
            'gemini_daily_user_limit' => 'GEMINI_DAILY_USER_LIMIT',
        ];

        if (isset($envMap[$key])) {
            $envVal = getenv($envMap[$key]);
            if ($envVal !== false && $envVal !== '') {
                return $envVal;
            }
        }
        if (array_key_exists($key, $fileConfig) && $fileConfig[$key] !== '') {
            return $fileConfig[$key];
        }
        return $default;
    }
}
