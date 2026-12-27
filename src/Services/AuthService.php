<?php
declare(strict_types=1);

class AuthService
{
    private mysqli $conn;
    private AuditLogger $audit;
    private InvitationService $invitations;
    private ConsentService $consent;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
        $this->audit = new AuditLogger($conn);
        $this->invitations = new InvitationService($conn);
        $this->consent = new ConsentService($conn);
    }

    public function authenticateLocal(string $email, string $password, string $requestedRole): array
    {
        $email = strtolower(trim($email));
        $requestedRole = strtolower(trim($requestedRole));

        $stmt = $this->conn->prepare(
            "SELECT u.id, u.full_name, u.email, u.password_hash, u.status, u.email_verified_at, u.auth_provider, r.code AS role
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE u.email = ? AND r.code = ? LIMIT 1"
        );
        $stmt->bind_param('ss', $email, $requestedRole);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$user || empty($user['password_hash']) || !password_verify($password, (string) $user['password_hash'])) {
            return ['ok' => false, 'error' => 'invalid'];
        }
        if ($user['status'] === 'pending' && empty($user['email_verified_at'])) {
            return ['ok' => false, 'error' => 'email_unverified'];
        }
        if ($user['status'] !== 'active') {
            return ['ok' => false, 'error' => 'inactive'];
        }
        if (empty($user['email_verified_at'])) {
            return ['ok' => false, 'error' => 'email_unverified'];
        }

        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            if ($newHash !== false) {
                $rehashStmt = $this->conn->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                $uid = (int) $user['id'];
                $rehashStmt->bind_param('si', $newHash, $uid);
                $rehashStmt->execute();
                $rehashStmt->close();
            }
        }

        $uid = (int) $user['id'];
        $upd = $this->conn->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
        $upd->bind_param('i', $uid);
        $upd->execute();
        $upd->close();

        $this->audit->log($uid, null, 'auth.login.local', 'user', $uid, ['role' => $user['role']]);
        return ['ok' => true, 'user' => $user];
    }

    /**
     * Self-service Student Email/Password registration.
     * Creates a pending/unverified student account and returns a single-use email verification token.
     * Does NOT assign any institution or cohort until the student verifies email and redeems a joining code.
     */
    public function registerStudentLocal(string $fullName, string $email, string $password): array
    {
        $fullName = trim($fullName);
        $email = strtolower(trim($email));

        if ($fullName === '' || mb_strlen($fullName) > 160) {
            throw new InvalidArgumentException('Please enter your full name (up to 160 characters).');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            throw new InvalidArgumentException('Please enter a valid email address.');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters long.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('Unable to secure password.');
        }

        $rStmt = $this->conn->prepare("SELECT id FROM roles WHERE code = 'student' LIMIT 1");
        $rStmt->execute();
        $roleRow = $rStmt->get_result()->fetch_assoc();
        $rStmt->close();
        if (!$roleRow) {
            throw new RuntimeException('Student role is not configured in the database.');
        }
        $studentRoleId = (int) $roleRow['id'];

        $this->conn->begin_transaction();
        try {
            $uStmt = $this->conn->prepare('SELECT id, status, email_verified_at FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
            $uStmt->bind_param('s', $email);
            $uStmt->execute();
            $existing = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();

            if ($existing) {
                throw new RuntimeException('An account with this email address already exists. Please sign in or reset your password.');
            }

            $smtpConfigured = trim((string) airaut_config('smtp_host', '')) !== '';
            $initialStatus = $smtpConfigured ? 'pending' : 'active';
            $ins = $this->conn->prepare(
                $smtpConfigured
                    ? "INSERT INTO users (full_name, email, password_hash, status, auth_provider) VALUES (?, ?, ?, 'pending', 'local')"
                    : "INSERT INTO users (full_name, email, password_hash, status, email_verified_at, auth_provider) VALUES (?, ?, ?, 'active', NOW(), 'local')"
            );
            $ins->bind_param('sss', $fullName, $email, $passwordHash);
            $ins->execute();
            $userId = (int) $ins->insert_id;
            $ins->close();

            $ur = $this->conn->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
            $ur->bind_param('ii', $userId, $studentRoleId);
            $ur->execute();
            $ur->close();

            $rawVerifyToken = bin2hex(random_bytes(32));
            $verifyHash = hash('sha256', $rawVerifyToken);
            $verifyExpires = gmdate('Y-m-d H:i:s', time() + 86400);

            $vt = $this->conn->prepare(
                'INSERT INTO email_verification_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)'
            );
            $vt->bind_param('iss', $userId, $verifyHash, $verifyExpires);
            $vt->execute();
            $vt->close();

            $this->conn->commit();
            $this->audit->log($userId, null, 'auth.student.registered_local', 'user', $userId);

            return [
                'user_id' => $userId,
                'email' => $email,
                'full_name' => $fullName,
                'verification_token' => $rawVerifyToken,
                'verification_required' => $smtpConfigured,
            ];
        } catch (Throwable $e) {
            $this->conn->rollback();
            throw $e;
        }
    }


    /**
     * Self-service Facilitator registration.
     * Creates a pending facilitator account linked to the selected institution for Admin review & approval.
     */
    public function registerFacilitatorLocal(string $fullName, string $email, string $password, int $institutionId): array
    {
        $fullName = trim($fullName);
        $email = strtolower(trim($email));

        if ($fullName === '' || mb_strlen($fullName) > 160) {
            throw new InvalidArgumentException('Please enter your full name (up to 160 characters).');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            throw new InvalidArgumentException('Please enter a valid email address.');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters long.');
        }
        if ($institutionId <= 0) {
            throw new InvalidArgumentException('Please select your institution.');
        }

        $instStmt = $this->conn->prepare("SELECT id, name FROM institutions WHERE id = ? AND status <> 'inactive' LIMIT 1");
        $instStmt->bind_param('i', $institutionId);
        $instStmt->execute();
        $instRow = $instStmt->get_result()->fetch_assoc();
        $instStmt->close();
        if (!$instRow) {
            throw new InvalidArgumentException('Selected institution was not found or is inactive.');
        }

        $rStmt = $this->conn->prepare("SELECT id FROM roles WHERE code = 'faculty' LIMIT 1");
        $rStmt->execute();
        $roleRow = $rStmt->get_result()->fetch_assoc();
        $rStmt->close();
        if (!$roleRow) {
            throw new RuntimeException('Facilitator role is not configured in the database.');
        }
        $facultyRoleId = (int) $roleRow['id'];

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('Unable to secure password.');
        }

        $this->conn->begin_transaction();
        try {
            $uStmt = $this->conn->prepare('SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
            $uStmt->bind_param('s', $email);
            $uStmt->execute();
            $existing = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();

            if ($existing) {
                throw new RuntimeException('An account with this email address already exists. Please sign in or reset your password.');
            }

            $facultyCode = 'FAC-' . strtoupper(bin2hex(random_bytes(3)));
            $ins = $this->conn->prepare(
                "INSERT INTO users (full_name, email, username, password_hash, status, email_verified_at, auth_provider)
                 VALUES (?, ?, ?, ?, 'pending', NOW(), 'local')"
            );
            $ins->bind_param('ssss', $fullName, $email, $facultyCode, $passwordHash);
            $ins->execute();
            $userId = (int) $ins->insert_id;
            $ins->close();

            $ur = $this->conn->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
            $ur->bind_param('ii', $userId, $facultyRoleId);
            $ur->execute();
            $ur->close();

            $im = $this->conn->prepare(
                "INSERT INTO institution_members (institution_id, user_id, membership_role, status)
                 VALUES (?, ?, 'faculty', 'inactive')"
            );
            $im->bind_param('ii', $institutionId, $userId);
            $im->execute();
            $im->close();

            $this->conn->commit();
            $this->audit->log($userId, $institutionId, 'auth.faculty.registered_local', 'user', $userId);

            return [
                'user_id' => $userId,
                'email' => $email,
                'full_name' => $fullName,
                'institution_name' => (string) $instRow['name'],
            ];
        } catch (Throwable $e) {
            $this->conn->rollback();
            throw $e;
        }
    }

    /**
     * Self-service Institution registration.
     * Creates a pending institution record and a pending institution representative account for Admin review & approval.
     */
    public function registerInstitutionLocal(
        string $institutionName,
        string $institutionType,
        string $contactName,
        string $email,
        string $password
    ): array {
        $institutionName = trim($institutionName);
        $institutionType = strtolower(trim($institutionType));
        $contactName = trim($contactName);
        $email = strtolower(trim($email));

        if ($institutionName === '' || mb_strlen($institutionName) > 200) {
            throw new InvalidArgumentException('Please enter the institution name (up to 200 characters).');
        }
        if (!in_array($institutionType, ['school', 'college', 'other'], true)) {
            $institutionType = 'college';
        }
        if ($contactName === '' || mb_strlen($contactName) > 160) {
            throw new InvalidArgumentException('Please enter the contact person full name.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            throw new InvalidArgumentException('Please enter a valid official email address.');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters long.');
        }

        $rStmt = $this->conn->prepare("SELECT id FROM roles WHERE code = 'institution' LIMIT 1");
        $rStmt->execute();
        $roleRow = $rStmt->get_result()->fetch_assoc();
        $rStmt->close();
        if (!$roleRow) {
            throw new RuntimeException('Institution role is not configured in the database.');
        }
        $instRoleId = (int) $roleRow['id'];

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('Unable to secure password.');
        }

        $this->conn->begin_transaction();
        try {
            $uStmt = $this->conn->prepare('SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
            $uStmt->bind_param('s', $email);
            $uStmt->execute();
            $existing = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();

            if ($existing) {
                throw new RuntimeException('An account with this email address already exists. Please sign in or reset your password.');
            }

            $instCode = 'INST-' . strtoupper(bin2hex(random_bytes(3)));
            $instIns = $this->conn->prepare(
                "INSERT INTO institutions (name, institution_type, code, contact_name, contact_email, status)
                 VALUES (?, ?, ?, ?, ?, 'pending')"
            );
            $instIns->bind_param('sssss', $institutionName, $institutionType, $instCode, $contactName, $email);
            $instIns->execute();
            $institutionId = (int) $instIns->insert_id;
            $instIns->close();

            $ins = $this->conn->prepare(
                "INSERT INTO users (full_name, email, password_hash, status, email_verified_at, auth_provider)
                 VALUES (?, ?, ?, 'pending', NOW(), 'local')"
            );
            $ins->bind_param('sss', $contactName, $email, $passwordHash);
            $ins->execute();
            $userId = (int) $ins->insert_id;
            $ins->close();

            $ur = $this->conn->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
            $ur->bind_param('ii', $userId, $instRoleId);
            $ur->execute();
            $ur->close();

            $im = $this->conn->prepare(
                "INSERT INTO institution_members (institution_id, user_id, membership_role, status)
                 VALUES (?, ?, 'representative', 'inactive')"
            );
            $im->bind_param('ii', $institutionId, $userId);
            $im->execute();
            $im->close();

            $this->conn->commit();
            $this->audit->log($userId, $institutionId, 'auth.institution.registered_local', 'institution', $institutionId);

            return [
                'user_id' => $userId,
                'institution_id' => $institutionId,
                'institution_name' => $institutionName,
                'email' => $email,
                'full_name' => $contactName,
            ];
        } catch (Throwable $e) {
            $this->conn->rollback();
            throw $e;
        }
    }

    /**
     * Issues a fresh single-use email verification token for an unverified pending account.
     * Invalidates any previous unused tokens for that user. Returns null if email does not match
     * an unverified pending account (to avoid account enumeration).
     */
    public function createResendVerificationToken(string $email): ?string
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $stmt = $this->conn->prepare(
            "SELECT id FROM users WHERE email = ? AND status = 'pending' AND email_verified_at IS NULL LIMIT 1"
        );
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$user) {
            return null;
        }

        $userId = (int) $user['id'];
        $rawToken = bin2hex(random_bytes(32));
        $hash = hash('sha256', $rawToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400);

        $this->conn->begin_transaction();
        try {
            // Invalidate previous unused verification tokens
            $inv = $this->conn->prepare('UPDATE email_verification_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL');
            $inv->bind_param('i', $userId);
            $inv->execute();
            $inv->close();

            $ins = $this->conn->prepare(
                'INSERT INTO email_verification_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)'
            );
            $ins->bind_param('iss', $userId, $hash, $expiresAt);
            $ins->execute();
            $ins->close();

            $this->conn->commit();
            $this->audit->log($userId, null, 'auth.verification.resent', 'user', $userId);
            return $rawToken;
        } catch (Throwable $e) {
            $this->conn->rollback();
            return null;
        }
    }

    private function assertSafeAccountForInvitation(int $userId, string $currentStatus, string $targetRole): void
    {
        if (in_array($currentStatus, ['disabled', 'locked'], true)) {
            throw new RuntimeException(
                'This account is currently disabled or locked. An administrator must explicitly reactivate the account before accepting an invitation.'
            );
        }

        $stmt = $this->conn->prepare(
            "SELECT r.code
             FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = ?"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (!empty($rows)) {
            $existingRoles = array_column($rows, 'code');
            if (!in_array($targetRole, $existingRoles, true)) {
                throw new RuntimeException(
                    'This email address is already registered under a different AIraut role and cannot be reassigned via invitation.'
                );
            }
        }
    }

    private function assertStudentConsentRequirements(
        array $invitation,
        bool $studentAcknowledged,
        bool $guardianCoSigned
    ): void {
        if (($invitation['target_role'] ?? '') !== 'student') {
            return;
        }
        $institutionAttested = !empty($invitation['guardian_auth_attested']);
        if (!$studentAcknowledged) {
            throw new InvalidArgumentException(
                'Student privacy acknowledgement is required before activating a student account.'
            );
        }
        if (!$guardianCoSigned && !$institutionAttested) {
            throw new InvalidArgumentException(
                'Parent/guardian authorization (either confirmed with your parent/guardian during onboarding or verified on file by your institution) is required before activating a student account.'
            );
        }
    }

    public function acceptInvitationLocal(
        string $rawToken,
        string $fullName,
        string $password,
        bool $studentAcknowledged = false,
        bool $guardianCoSigned = false
    ): array {
        $inv = $this->invitations->validateToken($rawToken);
        if (!$inv) {
            throw new RuntimeException('This invitation is invalid, expired, or has already been used.');
        }

        $fullName = trim($fullName);
        if ($fullName === '' || mb_strlen($fullName) > 160) {
            throw new InvalidArgumentException('Please enter your full name.');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters long.');
        }

        $targetRole = (string) $inv['target_role'];
        $this->assertStudentConsentRequirements($inv, $studentAcknowledged, $guardianCoSigned);

        $email = strtolower((string) $inv['email']);
        $institutionId = (int) $inv['institution_id'];
        $classId = !empty($inv['class_id']) ? (int) $inv['class_id'] : null;
        $invId = (int) $inv['id'];
        $institutionAttested = !empty($inv['guardian_auth_attested']);

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('Unable to secure password.');
        }

        $this->conn->begin_transaction();
        try {
            $lockStmt = $this->conn->prepare("SELECT id, status FROM invitations WHERE id = ? FOR UPDATE");
            $lockStmt->bind_param('i', $invId);
            $lockStmt->execute();
            $lockedInv = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();
            if (!$lockedInv || $lockedInv['status'] !== 'pending') {
                throw new RuntimeException('This invitation has already been accepted or revoked.');
            }

            $uStmt = $this->conn->prepare("SELECT id, status, auth_provider FROM users WHERE email = ? LIMIT 1 FOR UPDATE");
            $uStmt->bind_param('s', $email);
            $uStmt->execute();
            $existingUser = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();

            if ($existingUser) {
                $userId = (int) $existingUser['id'];
                $this->assertSafeAccountForInvitation($userId, (string) $existingUser['status'], $targetRole);
                $provider = $existingUser['auth_provider'] === 'google' ? 'both' : 'local';
                $upd = $this->conn->prepare("UPDATE users SET full_name = ?, password_hash = ?, auth_provider = ? WHERE id = ?");
                $upd->bind_param('sssi', $fullName, $passwordHash, $provider, $userId);
                $upd->execute();
                $upd->close();
            } else {
                $ins = $this->conn->prepare("INSERT INTO users (full_name, email, password_hash, status, auth_provider) VALUES (?, ?, ?, 'pending', 'local')");
                $ins->bind_param('sss', $fullName, $email, $passwordHash);
                $ins->execute();
                $userId = (int) $ins->insert_id;
                $ins->close();
            }

            $this->bindUserToInvitationContext($userId, $targetRole, $institutionId, $classId, (int) $inv['invited_by_user_id']);

            if ($targetRole === 'student') {
                $this->consent->recordStudentOnboardingConsents(
                    $userId,
                    $institutionId,
                    $studentAcknowledged,
                    $guardianCoSigned,
                    $institutionAttested,
                    (int) $inv['invited_by_user_id']
                );
            }

            $acc = $this->conn->prepare("UPDATE invitations SET status = 'accepted', accepted_at = NOW(), accepted_user_id = ? WHERE id = ?");
            $acc->bind_param('ii', $userId, $invId);
            $acc->execute();
            $acc->close();

            $rawVerifyToken = bin2hex(random_bytes(32));
            $verifyHash = hash('sha256', $rawVerifyToken);
            $verifyExpires = gmdate('Y-m-d H:i:s', time() + 86400);

            $vt = $this->conn->prepare("INSERT INTO email_verification_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)");
            $vt->bind_param('iss', $userId, $verifyHash, $verifyExpires);
            $vt->execute();
            $vt->close();

            $this->conn->commit();
            $this->audit->log($userId, $institutionId, 'invitation.accepted.local', 'invitation', $invId, ['role' => $targetRole]);

            return ['user_id' => $userId, 'email' => $email, 'verification_token' => $rawVerifyToken];
        } catch (Throwable $e) {
            $this->conn->rollback();
            throw $e;
        }
    }

    /**
     * Completes Google OAuth 2.0 / OIDC login or registration:
     * 1. Existing user linked by google_sub -> logs in (if active).
     * 2. Explicit invitation token (or matching pending invitation) -> accepts invitation with consent checks.
     * 3. Existing user matched by verified Google email -> safely links google_sub without changing role or institution.
     * 4. New student self-registration via Google ('student' pathway) -> creates active student account
     *    WITHOUT assigning any institution or cohort (student then enters cohort joining code).
     *    Elevated roles ('faculty', 'institution', 'admin') NEVER auto-register via Google.
     */
    public function authenticateOrAcceptWithGoogle(
        string $googleSub,
        string $googleEmail,
        bool $emailVerifiedByGoogle,
        string $googleName,
        ?string $inviteToken = null,
        ?array $consentAttestation = null,
        string $requestedRole = 'student'
    ): array {
        $googleSub = trim($googleSub);
        $googleEmail = strtolower(trim($googleEmail));
        $requestedRole = strtolower(trim($requestedRole));

        if ($googleSub === '' || !filter_var($googleEmail, FILTER_VALIDATE_EMAIL) || !$emailVerifiedByGoogle) {
            throw new RuntimeException('Google account email could not be verified.');
        }

        // 1. Existing user already linked via google_sub
        $stmt = $this->conn->prepare(
            "SELECT u.id, u.full_name, u.email, u.status, r.code AS role
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE u.google_sub = ? LIMIT 1"
        );
        $stmt->bind_param('s', $googleSub);
        $stmt->execute();
        $linkedUser = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($linkedUser) {
            if ($linkedUser['status'] !== 'active') {
                throw new RuntimeException('Your AIraut account is currently inactive.');
            }
            $uid = (int) $linkedUser['id'];
            $upd = $this->conn->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
            $upd->bind_param('i', $uid);
            $upd->execute();
            $upd->close();
            $this->audit->log($uid, null, 'auth.login.google', 'user', $uid);
            return $linkedUser;
        }

        // 2. Check explicit invitation token or matching pending invitation
        $inv = null;
        if ($inviteToken !== null && $inviteToken !== '') {
            $inv = $this->invitations->validateToken($inviteToken);
            if (!$inv || strtolower((string) $inv['email']) !== $googleEmail) {
                throw new RuntimeException('Your Google email does not match the institution invitation.');
            }
        } else {
            $stmt = $this->conn->prepare(
                "SELECT inv.*, i.status AS institution_status
                 FROM invitations inv
                 INNER JOIN institutions i ON i.id = inv.institution_id
                 WHERE inv.email = ? AND inv.status = 'pending' AND inv.expires_at > NOW() AND i.status = 'active'
                 ORDER BY inv.id DESC LIMIT 1"
            );
            $stmt->bind_param('s', $googleEmail);
            $stmt->execute();
            $inv = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }

        // 3. Check if user already exists by email (safe linking without role/institution escalation)
        $stmt = $this->conn->prepare(
            "SELECT u.id, u.full_name, u.email, u.status, u.auth_provider, r.code AS role
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE u.email = ? LIMIT 1"
        );
        $stmt->bind_param('s', $googleEmail);
        $stmt->execute();
        $existingUser = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existingUser && !$inv) {
            if ($existingUser['status'] !== 'active') {
                throw new RuntimeException('Your account is inactive. Contact your institution representative or administrator.');
            }
            $uid = (int) $existingUser['id'];
            $newProvider = $existingUser['auth_provider'] === 'local' ? 'both' : 'google';
            $upd = $this->conn->prepare(
                "UPDATE users SET google_sub = ?, auth_provider = ?, email_verified_at = COALESCE(email_verified_at, NOW()), last_login_at = NOW() WHERE id = ?"
            );
            $upd->bind_param('ssi', $googleSub, $newProvider, $uid);
            $upd->execute();
            $upd->close();
            $this->audit->log($uid, null, 'auth.google.linked_existing', 'user', $uid);
            return $existingUser;
        }

        // 4. Self-service Student registration via Google when no invitation exists
        if (!$inv) {
            if ($requestedRole !== 'student') {
                throw new RuntimeException('Access denied: Faculty, Institution, and Admin accounts require an authorized institution invitation.');
            }

            $rStmt = $this->conn->prepare("SELECT id FROM roles WHERE code = 'student' LIMIT 1");
            $rStmt->execute();
            $roleRow = $rStmt->get_result()->fetch_assoc();
            $rStmt->close();
            if (!$roleRow) {
                throw new RuntimeException('Student role is not configured in the database.');
            }
            $studentRoleId = (int) $roleRow['id'];
            $displayName = trim($googleName) !== '' ? mb_substr(trim($googleName), 0, 160) : $googleEmail;

            $this->conn->begin_transaction();
            try {
                $ins = $this->conn->prepare(
                    "INSERT INTO users (full_name, email, google_sub, auth_provider, status, email_verified_at, last_login_at)
                     VALUES (?, ?, ?, 'google', 'active', NOW(), NOW())"
                );
                $ins->bind_param('sss', $displayName, $googleEmail, $googleSub);
                $ins->execute();
                $userId = (int) $ins->insert_id;
                $ins->close();

                $ur = $this->conn->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
                $ur->bind_param('ii', $userId, $studentRoleId);
                $ur->execute();
                $ur->close();

                $this->conn->commit();
                $this->audit->log($userId, null, 'auth.student.registered_google', 'user', $userId);

                return [
                    'id' => $userId,
                    'full_name' => $displayName,
                    'email' => $googleEmail,
                    'role' => 'student',
                    'status' => 'active',
                ];
            } catch (Throwable $e) {
                $this->conn->rollback();
                throw $e;
            }
        }

        // 5. Invitation-based Google acceptance (for staff/faculty invites or legacy student invites)
        $invId = (int) $inv['id'];
        $institutionId = (int) $inv['institution_id'];
        $classId = !empty($inv['class_id']) ? (int) $inv['class_id'] : null;
        $targetRole = (string) $inv['target_role'];
        $displayName = trim((string) ($inv['full_name'] ?: $googleName ?: $googleEmail));
        $institutionAttested = !empty($inv['guardian_auth_attested']);

        $studentAcknowledged = false;
        $guardianCoSigned = false;
        if ($targetRole === 'student') {
            $tokenHashMatches = true;
            if ($inviteToken !== null && $inviteToken !== '') {
                $tokenHashMatches = hash_equals(
                    hash('sha256', $inviteToken),
                    (string) ($consentAttestation['token_hash'] ?? '')
                );
            }
            if (!is_array($consentAttestation)
                || (int) ($consentAttestation['invitation_id'] ?? 0) !== $invId
                || !$tokenHashMatches
                || (int) ($consentAttestation['expires_at'] ?? 0) <= time()) {
                throw new RuntimeException(
                    'Student privacy acknowledgement and parent/guardian authorization must be completed on the invitation page before activating your account.'
                );
            }
            $studentAcknowledged = !empty($consentAttestation['student_acknowledged']);
            $guardianCoSigned = !empty($consentAttestation['guardian_cosigned']);
            $this->assertStudentConsentRequirements($inv, $studentAcknowledged, $guardianCoSigned);
        }

        $this->conn->begin_transaction();
        try {
            $lock = $this->conn->prepare("SELECT id, status FROM invitations WHERE id = ? FOR UPDATE");
            $lock->bind_param('i', $invId);
            $lock->execute();
            $locked = $lock->get_result()->fetch_assoc();
            $lock->close();
            if (!$locked || $locked['status'] !== 'pending') {
                throw new RuntimeException('This invitation is no longer valid.');
            }

            if ($existingUser) {
                $userId = (int) $existingUser['id'];
                $this->assertSafeAccountForInvitation($userId, (string) $existingUser['status'], $targetRole);
                $newProvider = $existingUser['auth_provider'] === 'local' ? 'both' : 'google';
                $upd = $this->conn->prepare(
                    "UPDATE users SET google_sub = ?, auth_provider = ?, status = 'active', email_verified_at = COALESCE(email_verified_at, NOW()), last_login_at = NOW() WHERE id = ?"
                );
                $upd->bind_param('ssi', $googleSub, $newProvider, $userId);
                $upd->execute();
                $upd->close();
            } else {
                $ins = $this->conn->prepare(
                    "INSERT INTO users (full_name, email, google_sub, auth_provider, status, email_verified_at, last_login_at)
                     VALUES (?, ?, ?, 'google', 'active', NOW(), NOW())"
                );
                $ins->bind_param('sss', $displayName, $googleEmail, $googleSub);
                $ins->execute();
                $userId = (int) $ins->insert_id;
                $ins->close();
            }

            $this->bindUserToInvitationContext($userId, $targetRole, $institutionId, $classId, (int) $inv['invited_by_user_id']);

            if ($targetRole === 'student') {
                $this->consent->recordStudentOnboardingConsents(
                    $userId,
                    $institutionId,
                    $studentAcknowledged,
                    $guardianCoSigned,
                    $institutionAttested,
                    (int) $inv['invited_by_user_id']
                );
            }

            $acc = $this->conn->prepare("UPDATE invitations SET status = 'accepted', accepted_at = NOW(), accepted_user_id = ? WHERE id = ?");
            $acc->bind_param('ii', $userId, $invId);
            $acc->execute();
            $acc->close();

            $this->conn->commit();
            $this->audit->log($userId, $institutionId, 'invitation.accepted.google', 'invitation', $invId, ['role' => $targetRole]);

            return ['id' => $userId, 'full_name' => $displayName, 'email' => $googleEmail, 'role' => $targetRole, 'status' => 'active'];
        } catch (Throwable $e) {
            $this->conn->rollback();
            throw $e;
        }
    }

    private function bindUserToInvitationContext(int $userId, string $targetRole, int $institutionId, ?int $classId, int $invitedByUserId): void
    {
        $rStmt = $this->conn->prepare("SELECT id FROM roles WHERE code = ? LIMIT 1");
        $rStmt->bind_param('s', $targetRole);
        $rStmt->execute();
        $roleRow = $rStmt->get_result()->fetch_assoc();
        $rStmt->close();
        if (!$roleRow) {
            throw new RuntimeException('System role missing: ' . $targetRole);
        }
        $roleId = (int) $roleRow['id'];

        $ur = $this->conn->prepare("INSERT IGNORE INTO user_roles (user_id, role_id, assigned_by) VALUES (?, ?, ?)");
        $ur->bind_param('iii', $userId, $roleId, $invitedByUserId);
        $ur->execute();
        $ur->close();

        $im = $this->conn->prepare(
            "INSERT INTO institution_members (institution_id, user_id, membership_role, status)
             VALUES (?, ?, ?, 'active') ON DUPLICATE KEY UPDATE status = 'active'"
        );
        $membershipRole = $targetRole === 'institution' ? 'representative' : $targetRole;
        $im->bind_param('iis', $institutionId, $userId, $membershipRole);
        $im->execute();
        $im->close();

        if ($targetRole === 'student' && $classId !== null && $classId > 0) {
            $se = $this->conn->prepare(
                "INSERT INTO student_enrollments (class_id, student_user_id, status)
                 VALUES (?, ?, 'active') ON DUPLICATE KEY UPDATE status = 'active'"
            );
            $se->bind_param('ii', $classId, $userId);
            $se->execute();
            $se->close();
        }
    }

    public function verifyEmailToken(string $rawToken): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
            return false;
        }
        $hash = hash('sha256', $rawToken);
        $stmt = $this->conn->prepare(
            "SELECT evt.id, evt.user_id, u.status
             FROM email_verification_tokens evt
             INNER JOIN users u ON u.id = evt.user_id
             WHERE evt.token_hash = ? AND evt.used_at IS NULL AND evt.expires_at > NOW()
             LIMIT 1"
        );
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || in_array($row['status'], ['disabled', 'locked'], true)) {
            return false;
        }

        $tokenId = (int) $row['id'];
        $userId = (int) $row['user_id'];
        $this->conn->begin_transaction();
        try {
            $u1 = $this->conn->prepare("UPDATE email_verification_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL");
            $u1->bind_param('i', $tokenId);
            $u1->execute();
            $ok = $u1->affected_rows === 1;
            $u1->close();
            if (!$ok) {
                $this->conn->rollback();
                return false;
            }

            $u2 = $this->conn->prepare(
                "UPDATE users SET email_verified_at = NOW(), status = CASE WHEN status = 'pending' THEN 'active' ELSE status END WHERE id = ? AND status IN ('pending', 'active')"
            );
            $u2->bind_param('i', $userId);
            $u2->execute();
            $u2->close();
            $this->conn->commit();
            $this->audit->log($userId, null, 'auth.email.verified', 'user', $userId);
            return true;
        } catch (Throwable $e) {
            $this->conn->rollback();
            return false;
        }
    }

    public function createPasswordResetToken(string $email): ?string
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $stmt = $this->conn->prepare("SELECT id FROM users WHERE email = ? AND status = 'active' LIMIT 1");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$user) {
            return null;
        }

        $userId = (int) $user['id'];
        $rawToken = bin2hex(random_bytes(32));
        $hash = hash('sha256', $rawToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 3600);
        $ins = $this->conn->prepare("INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)");
        $ins->bind_param('iss', $userId, $hash, $expiresAt);
        $ins->execute();
        $ins->close();
        $this->audit->log($userId, null, 'auth.password_reset.requested', 'user', $userId);
        return $rawToken;
    }

    public function resetPasswordWithToken(string $rawToken, string $newPassword): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $rawToken) || strlen($newPassword) < 8) {
            return false;
        }
        $hash = hash('sha256', $rawToken);
        $stmt = $this->conn->prepare(
            "SELECT prt.id, prt.user_id
             FROM password_reset_tokens prt
             INNER JOIN users u ON u.id = prt.user_id
             WHERE prt.token_hash = ? AND prt.used_at IS NULL AND prt.expires_at > NOW() AND u.status = 'active'
             LIMIT 1"
        );
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return false;
        }

        $tokenId = (int) $row['id'];
        $userId = (int) $row['user_id'];
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            return false;
        }

        $this->conn->begin_transaction();
        try {
            $u1 = $this->conn->prepare("UPDATE password_reset_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL");
            $u1->bind_param('i', $tokenId);
            $u1->execute();
            $ok = $u1->affected_rows === 1;
            $u1->close();
            if (!$ok) {
                $this->conn->rollback();
                return false;
            }

            $u2 = $this->conn->prepare(
                "UPDATE users SET password_hash = ?, auth_provider = CASE WHEN auth_provider = 'google' THEN 'both' ELSE auth_provider END,
                 email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ? AND status = 'active'"
            );
            $u2->bind_param('si', $passwordHash, $userId);
            $u2->execute();
            $u2->close();
            $this->conn->commit();
            $this->audit->log($userId, null, 'auth.password_reset.completed', 'user', $userId);
            return true;
        } catch (Throwable $e) {
            $this->conn->rollback();
            return false;
        }
    }

    public function issueApiToken(int $userId, string $deviceLabel = 'mobile', int $ttlDays = 30): string
    {
        $raw = 'airaut_v2_' . bin2hex(random_bytes(28));
        $hash = hash('sha256', $raw);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(1, $ttlDays) * 86400);
        $deviceLabel = mb_substr(trim($deviceLabel), 0, 120);
        $stmt = $this->conn->prepare("INSERT INTO api_tokens (user_id, token_hash, device_label, expires_at) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('isss', $userId, $hash, $deviceLabel, $expiresAt);
        $stmt->execute();
        $stmt->close();
        return $raw;
    }

    public function resolveApiToken(string $rawToken): ?array
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '' || strlen($rawToken) > 128) {
            return null;
        }
        $hash = hash('sha256', $rawToken);
        $stmt = $this->conn->prepare(
            "SELECT t.id AS token_id, u.id AS user_id, u.full_name, u.email, u.status, r.code AS role
             FROM api_tokens t
             INNER JOIN users u ON u.id = t.user_id
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE t.token_hash = ? AND t.revoked_at IS NULL AND t.expires_at > NOW() AND u.status = 'active'
             LIMIT 1"
        );
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $tid = (int) $row['token_id'];
            $upd = $this->conn->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?');
            $upd->bind_param('i', $tid);
            $upd->execute();
            $upd->close();
        }
        return $row ?: null;
    }
}
