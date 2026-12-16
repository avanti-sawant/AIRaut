<?php
declare(strict_types=1);

/**
 * Self-contained server-side Image-Based Text CAPTCHA for AIraut V2.
 * - Generates 6-character distorted alphanumeric challenges (unambiguous charset).
 * - Stores ONLY a keyed HMAC hash + expiry + attempt count in $_SESSION (never exposes plaintext answer to client).
 * - Single-use: immediately invalidated upon verification or after 3 failed guesses on the same challenge.
 */
class ImageCaptcha
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 6;
    private const TTL_SECONDS = 300;
    private const MAX_CHALLENGE_GUESSES = 3;
    private const ALLOWED_PURPOSES = ['register', 'login', 'join_cohort', 'forgot_password', 'accept_invite'];

    public static function normalizePurpose(string $purpose): string
    {
        $purpose = strtolower(trim($purpose));
        return in_array($purpose, self::ALLOWED_PURPOSES, true) ? $purpose : 'register';
    }

    private static function secretKey(): string
    {
        $key = (string) airaut_config('app_key', '');
        if ($key === '') {
            $key = 'airaut-session-captcha-' . session_id();
        }
        return $key;
    }

    /**
     * Generates a fresh challenge for the given purpose and stores its HMAC digest in $_SESSION.
     * Returns the plaintext code ONLY to the server-side image renderer.
     */
    public static function generateChallenge(string $purpose): string
    {
        $purpose = self::normalizePurpose($purpose);
        $chars = self::ALPHABET;
        $maxIdx = strlen($chars) - 1;
        $code = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= $chars[random_int(0, $maxIdx)];
        }

        if (!isset($_SESSION['image_captcha']) || !is_array($_SESSION['image_captcha'])) {
            $_SESSION['image_captcha'] = [];
        }

        $_SESSION['image_captcha'][$purpose] = [
            'hash' => hash_hmac('sha256', $code, self::secretKey()),
            'expires_at' => time() + self::TTL_SECONDS,
            'attempts' => 0,
        ];

        return $code;
    }

    /**
     * Verifies a user-submitted answer for the given purpose.
     * Single-use: invalidates the challenge on match, expiry, or max guesses.
     */
    public static function verify(string $purpose, ?string $submittedAnswer): bool
    {
        $purpose = self::normalizePurpose($purpose);
        $record = $_SESSION['image_captcha'][$purpose] ?? null;

        if (!is_array($record) || empty($record['hash']) || empty($record['expires_at'])) {
            return false;
        }

        if ((int) $record['expires_at'] <= time()) {
            unset($_SESSION['image_captcha'][$purpose]);
            return false;
        }

        $clean = strtoupper(preg_replace('/\s+/', '', (string) $submittedAnswer));
        if ($clean === '' || strlen($clean) !== self::CODE_LENGTH) {
            self::recordFailedGuess($purpose);
            return false;
        }

        $submittedHash = hash_hmac('sha256', $clean, self::secretKey());
        if (!hash_equals((string) $record['hash'], $submittedHash)) {
            self::recordFailedGuess($purpose);
            return false;
        }

        // Single-use invalidation upon successful verification
        unset($_SESSION['image_captcha'][$purpose]);
        return true;
    }

    private static function recordFailedGuess(string $purpose): void
    {
        if (!isset($_SESSION['image_captcha'][$purpose])) {
            return;
        }
        $_SESSION['image_captcha'][$purpose]['attempts'] = (int) ($_SESSION['image_captcha'][$purpose]['attempts'] ?? 0) + 1;
        if ($_SESSION['image_captcha'][$purpose]['attempts'] >= self::MAX_CHALLENGE_GUESSES) {
            unset($_SESSION['image_captcha'][$purpose]);
        }
    }

    public static function invalidate(string $purpose): void
    {
        $purpose = self::normalizePurpose($purpose);
        unset($_SESSION['image_captcha'][$purpose]);
    }

    /**
     * Streams a distorted PNG image containing the generated alphanumeric challenge.
     */
    public static function renderPng(string $code): void
    {
        $width = 210;
        $height = 68;

        if (!function_exists('imagecreatetruecolor')) {
            // Fallback SVG distortion if GD extension is disabled
            header('Content-Type: image/svg+xml; charset=UTF-8');
            echo self::buildFallbackSvg($code, $width, $height);
            return;
        }

        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 244, 248, 247);
        imagefill($img, 0, 0, $bg);

        // Background interference grid & noise dots
        for ($i = 0; $i < 160; $i++) {
            $dotColor = imagecolorallocate($img, random_int(140, 205), random_int(165, 215), random_int(165, 215));
            imagesetpixel($img, random_int(0, $width - 1), random_int(0, $height - 1), $dotColor);
        }

        // Interference lines and arcs
        for ($i = 0; $i < 6; $i++) {
            $lineColor = imagecolorallocate($img, random_int(95, 165), random_int(145, 190), random_int(150, 195));
            imageline(
                $img,
                random_int(0, (int) ($width * 0.3)),
                random_int(0, $height - 1),
                random_int((int) ($width * 0.7), $width - 1),
                random_int(0, $height - 1),
                $lineColor
            );
        }
        for ($i = 0; $i < 3; $i++) {
            $arcColor = imagecolorallocate($img, random_int(110, 170), random_int(155, 195), random_int(155, 195));
            imagearc(
                $img,
                random_int(20, $width - 20),
                random_int(15, $height - 15),
                random_int(60, 140),
                random_int(25, 55),
                random_int(0, 180),
                random_int(180, 360),
                $arcColor
            );
        }

        // Render characters onto temporary layer, apply wave distortion, then composite
        $textLayer = imagecreatetruecolor($width, $height);
        imagefill($textLayer, 0, 0, $bg);

        $ttfFont = self::findSystemFont();
        $len = strlen($code);
        $stepX = (int) floor(($width - 36) / max(1, $len));

        for ($i = 0; $i < $len; $i++) {
            $char = $code[$i];
            $ink = imagecolorallocate($textLayer, random_int(14, 34), random_int(48, 86), random_int(76, 118));
            $x = 18 + ($i * $stepX) + random_int(-3, 3);

            if ($ttfFont !== null && function_exists('imagettftext')) {
                $fontSize = random_int(21, 25);
                $angle = random_int(-22, 22);
                $y = random_int(42, 52);
                imagettftext($textLayer, $fontSize, $angle, $x, $y, $ink, $ttfFont, $char);
            } else {
                // Built-in GD font scaled 2.5x onto glyph canvas with rotation
                $glyph = imagecreatetruecolor(22, 28);
                imagefill($glyph, 0, 0, $bg);
                imagestring($glyph, 5, 5, 5, $char, $ink);
                $scaled = imagescale($glyph, 28, 38);
                $rotated = imagerotate($scaled, random_int(-22, 22), $bg);
                $rw = imagesx($rotated);
                $rh = imagesy($rotated);
                $destY = (int) max(4, min($height - $rh - 4, ($height - $rh) / 2 + random_int(-6, 6)));
                imagecopy($textLayer, $rotated, $x - 4, $destY, 0, 0, $rw, $rh);
                imagedestroy($glyph);
                imagedestroy($scaled);
                imagedestroy($rotated);
            }
        }

        // Sinusoidal wave distortion across X and Y
        $phaseX = random_int(0, 628) / 100.0;
        $phaseY = random_int(0, 628) / 100.0;
        for ($x = 0; $x < $width; $x++) {
            for ($y = 0; $y < $height; $y++) {
                $srcX = (int) round($x + sin($y / 9.5 + $phaseX) * 2.4);
                $srcY = (int) round($y + cos($x / 13.0 + $phaseY) * 2.1);
                if ($srcX >= 0 && $srcX < $width && $srcY >= 0 && $srcY < $height) {
                    $rgb = imagecolorat($textLayer, $srcX, $srcY);
                    if ($rgb !== $bg) {
                        imagesetpixel($img, $x, $y, $rgb);
                    }
                }
            }
        }
        imagedestroy($textLayer);

        // Foreground slash line for additional OCR resistance
        $fgLine = imagecolorallocate($img, 7, 136, 146);
        imageline($img, random_int(8, 35), random_int(18, $height - 18), random_int($width - 35, $width - 8), random_int(18, $height - 18), $fgLine);

        header('Content-Type: image/png');
        imagepng($img);
        imagedestroy($img);
    }

    private static function findSystemFont(): ?string
    {
        $candidates = [
            'C:\Windows\Fonts\arialbd.ttf',
            'C:\Windows\Fonts\segoeui.ttf',
            'C:\Windows\Fonts\calibrib.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        ];
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }

    private static function buildFallbackSvg(string $code, int $width, int $height): string
    {
        $charsSvg = '';
        $step = (int) floor(($width - 36) / max(1, strlen($code)));
        for ($i = 0; $i < strlen($code); $i++) {
            $x = 20 + $i * $step;
            $y = random_int(40, 48);
            $rot = random_int(-20, 20);
            $ch = htmlspecialchars($code[$i], ENT_QUOTES, 'UTF-8');
            $charsSvg .= '<text x="' . $x . '" y="' . $y . '" font-family="monospace" font-size="26" font-weight="bold" fill="#123454" transform="rotate(' . $rot . ' ' . $x . ' ' . $y . ')">' . $ch . '</text>';
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '">'
             . '<rect width="100%" height="100%" fill="#f4f8f7"/>'
             . '<path d="M8 38 Q 105 14, 202 44" stroke="#078892" stroke-width="1.6" fill="none"/>'
             . '<path d="M12 22 Q 110 54, 198 20" stroke="#94b4bc" stroke-width="1.3" fill="none"/>'
             . $charsSvg . '</svg>';
    }
}
