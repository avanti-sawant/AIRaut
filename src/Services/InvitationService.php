<?php
declare(strict_types=1);

class InvitationService
{
    private mysqli $conn;
    private AuditLogger $audit;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
        $this->audit = new AuditLogger($conn);
    }

    public function createInvitation(
        int $institutionId,
        int $invitedByUserId,
        string $email,
        string $targetRole,
        ?int $classId = null,
        ?string $fullName = null,
        int $expiryHours = 168,
        bool $guardianAuthAttested = false
    ): array {
        $email = strtolower(trim($email));
        $targetRole = strtolower(trim($targetRole));
        $fullName = $fullName !== null ? trim($fullName) : null;
        $guardianFlag = ($targetRole === 'student' && $guardianAuthAttested) ? 1 : 0;

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Please enter a valid email address.');
        }
        if (!in_array($targetRole, ['student', 'faculty', 'institution'], true)) {
            throw new InvalidArgumentException('Invalid invitation role.');
        }

        $stmt = $this->conn->prepare("SELECT id, name FROM institutions WHERE id = ? AND status = 'active' LIMIT 1");
        $stmt->bind_param('i', $institutionId);
        $stmt->execute();
        $institution = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$institution) {
            throw new RuntimeException('Institution is not active or does not exist.');
        }

        if ($classId !== null && $classId > 0) {
            $stmt = $this->conn->prepare("SELECT id FROM classes WHERE id = ? AND institution_id = ? AND status = 'active' LIMIT 1");
            $stmt->bind_param('ii', $classId, $institutionId);
            $stmt->execute();
            $cls = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$cls) {
                throw new InvalidArgumentException('Selected cohort does not belong to your institution.');
            }
        } else {
            $classId = null;
        }

        $stmt = $this->conn->prepare(
            "UPDATE invitations SET status = 'expired'
             WHERE institution_id = ? AND email = ? AND target_role = ? AND status = 'pending' AND expires_at <= NOW()"
        );
        $stmt->bind_param('iss', $institutionId, $email, $targetRole);
        $stmt->execute();
        $stmt->close();

        $stmt = $this->conn->prepare(
            "SELECT id FROM invitations
             WHERE institution_id = ? AND email = ? AND target_role = ? AND status = 'pending' AND expires_at > NOW()
             LIMIT 1"
        );
        $stmt->bind_param('iss', $institutionId, $email, $targetRole);
        $stmt->execute();
        $dup = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($dup) {
            throw new RuntimeException('An active pending invitation already exists for this email and role.');
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(1, $expiryHours) * 3600);

        $stmt = $this->conn->prepare(
            "INSERT INTO invitations (institution_id, class_id, email, full_name, target_role, guardian_auth_attested, token_hash, invited_by_user_id, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $stmt->bind_param('iisssisis', $institutionId, $classId, $email, $fullName, $targetRole, $guardianFlag, $tokenHash, $invitedByUserId, $expiresAt);
        $stmt->execute();
        $inviteId = (int) $stmt->insert_id;
        $stmt->close();

        $this->audit->log($invitedByUserId, $institutionId, 'invitation.created', 'invitation', $inviteId, [
            'target_role' => $targetRole,
            'class_id' => $classId,
            'guardian_auth_attested' => (bool) $guardianFlag,
        ]);

        return [
            'id' => $inviteId,
            'token' => $rawToken,
            'email' => $email,
            'target_role' => $targetRole,
            'guardian_auth_attested' => (bool) $guardianFlag,
            'institution_name' => $institution['name'],
            'expires_at' => $expiresAt,
        ];
    }

    public function validateToken(string $rawToken): ?array
    {
        $rawToken = trim($rawToken);
        if (!preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
            return null;
        }
        $tokenHash = hash('sha256', $rawToken);

        $stmt = $this->conn->prepare(
            "SELECT inv.*, i.name AS institution_name, i.status AS institution_status, c.name AS class_name
             FROM invitations inv
             INNER JOIN institutions i ON i.id = inv.institution_id
             LEFT JOIN classes c ON c.id = inv.class_id
             WHERE inv.token_hash = ? LIMIT 1"
        );
        $stmt->bind_param('s', $tokenHash);
        $stmt->execute();
        $inv = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$inv) {
            return null;
        }
        if ($inv['status'] === 'pending' && strtotime((string) $inv['expires_at'] . ' UTC') <= time()) {
            $upd = $this->conn->prepare("UPDATE invitations SET status = 'expired' WHERE id = ? AND status = 'pending'");
            $invId = (int) $inv['id'];
            $upd->bind_param('i', $invId);
            $upd->execute();
            $upd->close();
            $inv['status'] = 'expired';
        }
        if ($inv['status'] !== 'pending' || $inv['institution_status'] !== 'active') {
            return null;
        }
        return $inv;
    }

    public function revokeInvitation(int $invitationId, int $institutionId, int $actorUserId): bool
    {
        $stmt = $this->conn->prepare(
            "UPDATE invitations SET status = 'revoked', revoked_at = NOW()
             WHERE id = ? AND institution_id = ? AND status = 'pending'"
        );
        $stmt->bind_param('ii', $invitationId, $institutionId);
        $stmt->execute();
        $affected = $stmt->affected_rows > 0;
        $stmt->close();
        if ($affected) {
            $this->audit->log($actorUserId, $institutionId, 'invitation.revoked', 'invitation', $invitationId);
        }
        return $affected;
    }

    public function listByInstitution(int $institutionId): array
    {
        $exp = $this->conn->prepare("UPDATE invitations SET status = 'expired' WHERE institution_id = ? AND status = 'pending' AND expires_at <= NOW()");
        $exp->bind_param('i', $institutionId);
        $exp->execute();
        $exp->close();

        $stmt = $this->conn->prepare(
            "SELECT inv.id, inv.email, inv.full_name, inv.target_role, inv.guardian_auth_attested, inv.status, inv.expires_at, inv.accepted_at, inv.created_at,
                    c.name AS class_name
             FROM invitations inv
             LEFT JOIN classes c ON c.id = inv.class_id
             WHERE inv.institution_id = ?
             ORDER BY inv.id DESC"
        );
        $stmt->bind_param('i', $institutionId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}
