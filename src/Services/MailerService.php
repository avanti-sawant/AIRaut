<?php
declare(strict_types=1);

/**
 * Transactional email service for AIraut V2.
 * - In production (APP_ENV=production), authenticated SMTP is mandatory; native mail() fallback is disabled.
 * - In local/dev environments, authenticated SMTP is used when configured, with optional mail() fallback.
 * - Never logs passwords, raw tokens, URLs, or email body contents.
 */
class MailerService
{
    public static function isProduction(): bool
    {
        return strtolower(trim((string) airaut_config('app_env', 'local'))) === 'production';
    }

    public static function isSenderConfigured(): bool
    {
        $from = trim((string) airaut_config('mail_from_address', ''));
        return $from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function isSmtpConfigured(): bool
    {
        $host = trim((string) airaut_config('smtp_host', ''));
        if ($host === '') {
            return false;
        }
        if (self::isProduction()) {
            return trim((string) airaut_config('smtp_user', '')) !== ''
                && (string) airaut_config('smtp_password', '') !== '';
        }
        return true;
    }

    public static function send(string $toEmail, string $subject, string $htmlBody, string $textBody = ''): bool
    {
        $toEmail = trim($toEmail);
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            error_log('AIraut MailerService: invalid recipient address format.');
            return false;
        }

        $cleanSubject = str_replace(["\r", "\n"], '', $subject);
        $fromAddress = trim((string) airaut_config('mail_from_address', ''));
        $fromName = str_replace(["\r", "\n", '"'], '', (string) airaut_config('mail_from_name', 'AIraut Platform'));

        if (!self::isSenderConfigured()) {
            error_log('AIraut MailerService: MAIL_FROM_ADDRESS is missing or invalid.');
            return false;
        }

        if (self::isProduction() && !self::isSmtpConfigured()) {
            error_log('AIraut MailerService [production error]: SMTP_HOST, SMTP_USER, and SMTP_PASSWORD must be configured. Refusing mail() fallback.');
            return false;
        }

        $boundary = 'airaut_' . bin2hex(random_bytes(8));
        $plain = $textBody !== '' ? $textBody : self::htmlToText($htmlBody);
        $msgDomain = parse_url((string) airaut_config('app_url', 'http://localhost'), PHP_URL_HOST) ?: 'airaut.local';

        $headers = [
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $msgDomain . '>',
            'MIME-Version: 1.0',
            'From: "' . $fromName . '" <' . $fromAddress . '>',
            'To: <' . $toEmail . '>',
            'Subject: ' . $cleanSubject,
            'Reply-To: ' . $fromAddress,
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$plain}\r\n"
              . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$htmlBody}\r\n--{$boundary}--";

        if (self::isSmtpConfigured()) {
            return self::sendViaSmtp($fromAddress, $toEmail, implode("\r\n", $headers) . "\r\n\r\n" . $body);
        }

        // Non-production local development fallback only
        $mailHeaders = array_filter($headers, static fn(string $h) => stripos($h, 'To:') !== 0 && stripos($h, 'Subject:') !== 0);
        $sent = @mail($toEmail, $cleanSubject, $body, implode("\r\n", $mailHeaders));
        if (!$sent) {
            error_log('AIraut MailerService [local]: native mail() delivery returned false.');
        }
        return $sent;
    }

    /** Plain-text version of an email: keeps link addresses and paragraph breaks. */
    private static function htmlToText(string $html): string
    {
        $text = (string) preg_replace('/<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)<\/a>/is', '$2: $1', $html);
        $text = (string) preg_replace('/<br\s*\/?>|<\/(p|div|li|h[1-6])>/i', "\n\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text)) . "\n";
    }

    private static function sendViaSmtp(string $fromAddress, string $toEmail, string $rawMessage): bool
    {
        $host = trim((string) airaut_config('smtp_host', ''));
        $port = (int) airaut_config('smtp_port', 587);
        $user = trim((string) airaut_config('smtp_user', ''));
        $pass = (string) airaut_config('smtp_password', '');
        $encryption = strtolower(trim((string) airaut_config('smtp_encryption', 'tls')));

        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            error_log('AIraut MailerService: invalid SMTP_ENCRYPTION setting.');
            return false;
        }
        if (self::isProduction() && $encryption === 'none') {
            error_log('AIraut MailerService [production error]: unencrypted SMTP_ENCRYPTION=none is disallowed in production.');
            return false;
        }

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);

        $fp = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            error_log("AIraut MailerService: SMTP connection failed to {$host}:{$port} (errno={$errno}).");
            return false;
        }
        stream_set_timeout($fp, 10);

        $expect = static function ($stream, array $codes): bool {
            $resp = '';
            while (($line = fgets($stream, 515)) !== false) {
                $resp .= $line;
                if (strlen($line) >= 4 && $line[3] === ' ') {
                    break;
                }
            }
            if ($resp === '') {
                return false;
            }
            $code = (int) substr($resp, 0, 3);
            return in_array($code, $codes, true);
        };

        $cmd = static function ($stream, string $command, array $codes) use ($expect): bool {
            if (@fwrite($stream, $command . "\r\n") === false) {
                return false;
            }
            return $expect($stream, $codes);
        };

        try {
            if (!$expect($fp, [220])) {
                throw new RuntimeException('SMTP server greeting rejected');
            }
            $ehloHost = preg_replace('/[^A-Za-z0-9.-]/', '', gethostname() ?: 'localhost') ?: 'localhost';
            if (!$cmd($fp, 'EHLO ' . $ehloHost, [250])) {
                throw new RuntimeException('SMTP EHLO failed');
            }
            if ($encryption === 'tls') {
                if (!$cmd($fp, 'STARTTLS', [220])) {
                    throw new RuntimeException('SMTP STARTTLS failed');
                }
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new RuntimeException('SMTP TLS negotiation failed');
                }
                if (!$cmd($fp, 'EHLO ' . $ehloHost, [250])) {
                    throw new RuntimeException('SMTP post-STARTTLS EHLO failed');
                }
            }
            if ($user !== '' || $pass !== '') {
                if (!$cmd($fp, 'AUTH LOGIN', [334])
                    || !$cmd($fp, base64_encode($user), [334])
                    || !$cmd($fp, base64_encode($pass), [235])) {
                    throw new RuntimeException('SMTP authentication rejected');
                }
            }
            if (!$cmd($fp, 'MAIL FROM:<' . $fromAddress . '>', [250])
                || !$cmd($fp, 'RCPT TO:<' . $toEmail . '>', [250, 251])
                || !$cmd($fp, 'DATA', [354])) {
                throw new RuntimeException('SMTP envelope rejected');
            }

            $dotStuffed = preg_replace('/^\./m', '..', $rawMessage);
            if (@fwrite($fp, $dotStuffed . "\r\n.\r\n") === false || !$expect($fp, [250])) {
                throw new RuntimeException('SMTP DATA transmission rejected');
            }
            @fwrite($fp, "QUIT\r\n");
            fclose($fp);
            return true;
        } catch (Throwable $e) {
            // Log only generic failure reason — never log credentials, tokens, or recipient PII
            error_log('AIraut MailerService: ' . $e->getMessage());
            @fclose($fp);
            return false;
        }
    }
}
