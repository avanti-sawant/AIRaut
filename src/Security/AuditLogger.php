<?php
declare(strict_types=1);

class AuditLogger
{
    private mysqli $conn;
    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function log(?int $actorUserId, ?int $institutionId, string $action, ?string $entityType = null, ?int $entityId = null, array $metadata = []): void
    {
        try {
            $ip = function_exists('airaut_client_ip') ? airaut_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? null);
            $metaJson = !empty($metadata) ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            $stmt = $this->conn->prepare(
                "INSERT INTO audit_logs (actor_user_id, institution_id, action, entity_type, entity_id, ip_address, metadata)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            if ($stmt) {
                $stmt->bind_param('iississ', $actorUserId, $institutionId, $action, $entityType, $entityId, $ip, $metaJson);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('AIraut AuditLogger warning: ' . $e->getMessage());
        }
    }
}
