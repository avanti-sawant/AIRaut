<?php
declare(strict_types=1);

class RateLimiter
{
    private mysqli $conn;
    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function isBlocked(string $identifier, string $ipAddress, string $endpoint = 'login', int $maxAttempts = 5, int $windowMinutes = 15): bool
    {
        $idHash = hash('sha256', strtolower(trim($identifier)));
        try {
            $stmt = $this->conn->prepare(
                "SELECT
                    SUM(CASE WHEN identifier_hash = ? THEN 1 ELSE 0 END) AS id_failures,
                    SUM(CASE WHEN ip_address = ? THEN 1 ELSE 0 END) AS ip_failures
                 FROM login_attempts
                 WHERE endpoint = ?
                   AND succeeded = 0
                   AND attempted_at >= (NOW() - INTERVAL ? MINUTE)
                   AND (identifier_hash = ? OR ip_address = ?)"
            );
            if (!$stmt) return false;
            $stmt->bind_param('sssiss', $idHash, $ipAddress, $endpoint, $windowMinutes, $idHash, $ipAddress);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc() ?: [];
            $stmt->close();
            return ((int) ($row['id_failures'] ?? 0)) >= $maxAttempts || ((int) ($row['ip_failures'] ?? 0)) >= ($maxAttempts * 3);
        } catch (Throwable $e) {
            error_log('AIraut RateLimiter check warning: ' . $e->getMessage());
            return false;
        }
    }

    public function record(string $identifier, string $ipAddress, string $endpoint, bool $succeeded): void
    {
        $idHash = hash('sha256', strtolower(trim($identifier)));
        $succInt = $succeeded ? 1 : 0;
        try {
            $stmt = $this->conn->prepare(
                "INSERT INTO login_attempts (identifier_hash, ip_address, endpoint, attempted_at, succeeded)
                 VALUES (?, ?, ?, NOW(), ?)"
            );
            if ($stmt) {
                $stmt->bind_param('sssi', $idHash, $ipAddress, $endpoint, $succInt);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('AIraut RateLimiter record warning: ' . $e->getMessage());
        }
    }
}
