<?php
declare(strict_types=1);

/**
 * Manages student privacy acknowledgement and parent/guardian or institutional authorization
 * in `consent_records` for Grades 7-10 learners.
 */
class ConsentService
{
    public const CONSENT_STUDENT_ACK = 'student_privacy_acknowledgement';
    public const CONSENT_GUARDIAN_AUTH = 'guardian_institution_authorization';
    // The student's own statement that a guardian agreed. Kept for the record only:
    // it never satisfies the guardian authorization check.
    public const CONSENT_GUARDIAN_SELF_REPORTED = 'guardian_consent_student_reported';
    // Retained for backward compatibility with earlier V2 records
    public const CONSENT_LEGACY_STUDENT_DATA = 'student_data_processing';
    public const CURRENT_POLICY_VERSION = 'v2.0-2026';

    private mysqli $conn;
    private AuditLogger $audit;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
        $this->audit = new AuditLogger($conn);
    }

    public function hasConsentType(
        int $userId,
        string $consentType,
        string $policyVersion = self::CURRENT_POLICY_VERSION,
        array $acceptedStatuses = ['granted']
    ): bool {
        $stmt = $this->conn->prepare(
            "SELECT status
             FROM consent_records
             WHERE user_id = ? AND consent_type = ? AND policy_version = ?
             ORDER BY id DESC
             LIMIT 1"
        );
        $stmt->bind_param('iss', $userId, $consentType, $policyVersion);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null && in_array((string) ($row['status'] ?? ''), $acceptedStatuses, true);
    }

    public function hasStudentAcknowledgement(int $userId, string $policyVersion = self::CURRENT_POLICY_VERSION): bool
    {
        return $this->hasConsentType($userId, self::CONSENT_STUDENT_ACK, $policyVersion, ['granted']);
    }

    public function hasGuardianOrInstitutionAuthorization(int $userId, string $policyVersion = self::CURRENT_POLICY_VERSION): bool
    {
        return $this->hasConsentType($userId, self::CONSENT_GUARDIAN_AUTH, $policyVersion, ['granted', 'not_required']);
    }

    /**
     * Returns true only when BOTH student privacy acknowledgement AND parent/guardian
     * (or verified institutional) authorization are recorded for the current policy version.
     */
    public function hasRequiredStudentConsents(int $userId, string $policyVersion = self::CURRENT_POLICY_VERSION): bool
    {
        return $this->hasStudentAcknowledgement($userId, $policyVersion)
            && $this->hasGuardianOrInstitutionAuthorization($userId, $policyVersion);
    }

    /**
     * Backward-compatible alias used by submission and AI companion gates.
     */
    public function hasActiveConsent(
        int $userId,
        string $consentType = self::CONSENT_STUDENT_ACK,
        string $policyVersion = self::CURRENT_POLICY_VERSION
    ): bool {
        if ($consentType === self::CONSENT_STUDENT_ACK || $consentType === self::CONSENT_LEGACY_STUDENT_DATA) {
            return $this->hasRequiredStudentConsents($userId, $policyVersion);
        }
        return $this->hasConsentType($userId, $consentType, $policyVersion, ['granted']);
    }

    public function getStudentConsentSummary(int $userId, string $policyVersion = self::CURRENT_POLICY_VERSION): array
    {
        return [
            'student_acknowledged' => $this->hasStudentAcknowledgement($userId, $policyVersion),
            'guardian_authorized' => $this->hasGuardianOrInstitutionAuthorization($userId, $policyVersion),
            'complete' => $this->hasRequiredStudentConsents($userId, $policyVersion),
            'policy_version' => $policyVersion,
        ];
    }

    public function resolvePrimaryInstitutionId(int $userId): ?int
    {
        $stmt = $this->conn->prepare(
            "SELECT c.institution_id
             FROM student_enrollments se
             INNER JOIN classes c ON c.id = se.class_id
             WHERE se.student_user_id = ? AND se.status = 'active'
             ORDER BY se.id DESC
             LIMIT 1"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row && !empty($row['institution_id'])) {
            return (int) $row['institution_id'];
        }

        $stmt = $this->conn->prepare(
            "SELECT institution_id FROM institution_members WHERE user_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $mem = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return ($mem && !empty($mem['institution_id'])) ? (int) $mem['institution_id'] : null;
    }

    /**
     * Records a consent or authorization entry idempotently (avoids duplicate identical active rows).
     */
    public function recordConsent(
        int $userId,
        ?int $institutionId = null,
        string $consentType = self::CONSENT_STUDENT_ACK,
        string $policyVersion = self::CURRENT_POLICY_VERSION,
        string $status = 'granted',
        array $auditMeta = []
    ): int {
        if (!in_array($status, ['granted', 'withdrawn', 'not_required'], true)) {
            throw new InvalidArgumentException('Invalid consent status.');
        }

        // Prevent duplicate identical records when already in the requested status
        if ($status !== 'withdrawn' && $this->hasConsentType($userId, $consentType, $policyVersion, [$status])) {
            $existingStmt = $this->conn->prepare(
                "SELECT id FROM consent_records WHERE user_id = ? AND consent_type = ? AND policy_version = ? AND status = ? ORDER BY id DESC LIMIT 1"
            );
            $existingStmt->bind_param('isss', $userId, $consentType, $policyVersion, $status);
            $existingStmt->execute();
            $existing = $existingStmt->get_result()->fetch_assoc();
            $existingStmt->close();
            if ($existing) {
                return (int) $existing['id'];
            }
        }

        if ($institutionId === null) {
            $institutionId = $this->resolvePrimaryInstitutionId($userId);
        }

        if ($institutionId !== null) {
            $stmt = $this->conn->prepare(
                "INSERT INTO consent_records (user_id, institution_id, consent_type, policy_version, status, recorded_at)
                 VALUES (?, ?, ?, ?, ?, NOW())"
            );
            $stmt->bind_param('iisss', $userId, $institutionId, $consentType, $policyVersion, $status);
        } else {
            $stmt = $this->conn->prepare(
                "INSERT INTO consent_records (user_id, institution_id, consent_type, policy_version, status, recorded_at)
                 VALUES (?, NULL, ?, ?, ?, NOW())"
            );
            $stmt->bind_param('isss', $userId, $consentType, $policyVersion, $status);
        }

        $stmt->execute();
        $consentId = (int) $stmt->insert_id;
        $stmt->close();

        $this->audit->log($userId, $institutionId, 'consent.recorded', 'consent_record', $consentId, array_merge([
            'consent_type' => $consentType,
            'policy_version' => $policyVersion,
            'status' => $status,
        ], $auditMeta));

        return $consentId;
    }

    /**
     * Records student onboarding consents cleanly without fabricating guardian approval.
     */
    public function recordStudentOnboardingConsents(
        int $studentUserId,
        ?int $institutionId,
        bool $studentAcknowledged,
        bool $guardianCoSigned,
        bool $institutionAttestedOnFile,
        ?int $attestingActorUserId = null
    ): void {
        if ($studentAcknowledged) {
            $this->recordConsent(
                $studentUserId,
                $institutionId,
                self::CONSENT_STUDENT_ACK,
                self::CURRENT_POLICY_VERSION,
                'granted',
                ['source' => 'student_onboarding']
            );
        }

        if ($guardianCoSigned) {
            $this->recordConsent(
                $studentUserId,
                $institutionId,
                self::CONSENT_GUARDIAN_SELF_REPORTED,
                self::CURRENT_POLICY_VERSION,
                'granted',
                ['authorization_method' => 'student_reported_onboarding']
            );
        }

        if ($institutionAttestedOnFile) {
            $this->recordConsent(
                $studentUserId,
                $institutionId,
                self::CONSENT_GUARDIAN_AUTH,
                self::CURRENT_POLICY_VERSION,
                'granted',
                [
                    'authorization_method' => 'institution_verified_on_file',
                    'attested_by_user_id' => $attestingActorUserId,
                ]
            );
        }
    }
}
