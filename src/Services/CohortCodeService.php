<?php
declare(strict_types=1);

/**
 * Manages institution-issued cohort joining codes and transactional student enrollment.
 */
class CohortCodeService
{
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private mysqli $conn;
    private AuditLogger $audit;
    private ConsentService $consent;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
        $this->audit = new AuditLogger($conn);
        $this->consent = new ConsentService($conn);
    }

    /**
     * Turns what people type or paste into AIR-XXXX-XXXX: any case, missing or
     * unusual dashes, spaces, no "AIR" prefix, or the whole join link.
     */
    public static function normalizeCode(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/[?&]code=([^&#\s]+)/i', $raw, $m)) {
            $raw = rawurldecode($m[1]);
        }
        $letters = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $raw));
        if (preg_match('/^(?:AIR)?([A-Z0-9]{4})([A-Z0-9]{4})$/', $letters, $m)) {
            return 'AIR-' . $m[1] . '-' . $m[2];
        }
        return strtoupper((string) preg_replace('/\s+/', '', $raw));
    }

    private function generateUniqueCodeString(): string
    {
        $alphabet = self::CODE_ALPHABET;
        $max = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $part1 = '';
            $part2 = '';
            for ($i = 0; $i < 4; $i++) {
                $part1 .= $alphabet[random_int(0, $max)];
                $part2 .= $alphabet[random_int(0, $max)];
            }
            $candidate = 'AIR-' . $part1 . '-' . $part2;

            $stmt = $this->conn->prepare('SELECT id FROM cohort_joining_codes WHERE code = ? LIMIT 1');
            $stmt->bind_param('s', $candidate);
            $stmt->execute();
            $exists = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$exists) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to generate a unique joining code. Please try again.');
    }

    /**
     * Generates a unique joining code for a specific cohort within the representative's institution.
     */
    public function createJoiningCode(
        int $institutionId,
        int $actorUserId,
        int $classId,
        int $expiryDays = 30,
        ?int $maxUses = null,
        ?string $label = null,
        string $codeType = 'student'
    ): array {
        if (!in_array($codeType, ['student', 'faculty'], true)) {
            throw new InvalidArgumentException('Invalid joining-link type.');
        }
        if ($classId <= 0) {
            throw new InvalidArgumentException('Please select a valid active cohort.');
        }
        if ($expiryDays < 1 || $expiryDays > 365) {
            throw new InvalidArgumentException('Expiry duration must be between 1 and 365 days.');
        }
        if ($maxUses !== null && ($maxUses < 1 || $maxUses > 10000)) {
            throw new InvalidArgumentException('Usage limit must be between 1 and 10,000 (or leave blank for unlimited).');
        }

        $label = $label !== null ? trim($label) : null;
        if ($label !== null && mb_strlen($label) > 100) {
            throw new InvalidArgumentException('Code label must be 100 characters or fewer.');
        }

        // Enforce institution ownership of the cohort
        $stmt = $this->conn->prepare(
            "SELECT c.id, c.name
             FROM classes c
             INNER JOIN institutions i ON i.id = c.institution_id
             WHERE c.id = ? AND c.institution_id = ? AND c.status = 'active' AND i.status = 'active'
             LIMIT 1"
        );
        $stmt->bind_param('ii', $classId, $institutionId);
        $stmt->execute();
        $cohort = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$cohort) {
            throw new RuntimeException('Selected cohort is inactive or does not belong to your institution.');
        }

        $code = $this->generateUniqueCodeString();
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($expiryDays * 86400));

        if ($maxUses !== null) {
            $stmt = $this->conn->prepare(
                "INSERT INTO cohort_joining_codes
                    (institution_id, class_id, code, label, max_uses, used_count, expires_at, status, created_by_user_id, code_type)
                 VALUES (?, ?, ?, NULLIF(?, ''), ?, 0, ?, 'active', ?, ?)"
            );
            $stmt->bind_param('iissisis', $institutionId, $classId, $code, $label, $maxUses, $expiresAt, $actorUserId, $codeType);
        } else {
            $stmt = $this->conn->prepare(
                "INSERT INTO cohort_joining_codes
                    (institution_id, class_id, code, label, max_uses, used_count, expires_at, status, created_by_user_id, code_type)
                 VALUES (?, ?, ?, NULLIF(?, ''), NULL, 0, ?, 'active', ?, ?)"
            );
            $stmt->bind_param('iisssis', $institutionId, $classId, $code, $label, $expiresAt, $actorUserId, $codeType);
        }

        $stmt->execute();
        $codeId = (int) $stmt->insert_id;
        $stmt->close();

        $this->audit->log($actorUserId, $institutionId, 'institution.cohort_code.created', 'cohort_joining_code', $codeId, [
            'class_id' => $classId,
            'max_uses' => $maxUses,
            'expires_at' => $expiresAt,
        ]);

        return [
            'id' => $codeId,
            'code' => $code,
            'class_id' => $classId,
            'class_name' => (string) $cohort['name'],
            'code_type' => $codeType,
            'max_uses' => $maxUses,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Revokes an active joining code strictly within the representative's institution.
     */
    public function revokeCode(int $codeId, int $institutionId, int $actorUserId): bool
    {
        $stmt = $this->conn->prepare(
            "UPDATE cohort_joining_codes
             SET status = 'revoked', revoked_by_user_id = ?, revoked_at = NOW()
             WHERE id = ? AND institution_id = ? AND status = 'active'"
        );
        $stmt->bind_param('iii', $actorUserId, $codeId, $institutionId);
        $stmt->execute();
        $affected = $stmt->affected_rows > 0;
        $stmt->close();

        if ($affected) {
            $this->audit->log($actorUserId, $institutionId, 'institution.cohort_code.revoked', 'cohort_joining_code', $codeId);
        }
        return $affected;
    }

    /**
     * Lists joining codes for an institution (auto-expiring overdue rows).
     */
    public function listByInstitution(int $institutionId): array
    {
        $exp = $this->conn->prepare(
            "UPDATE cohort_joining_codes
             SET status = 'expired'
             WHERE institution_id = ? AND status = 'active' AND expires_at <= UTC_TIMESTAMP()"
        );
        $exp->bind_param('i', $institutionId);
        $exp->execute();
        $exp->close();

        $stmt = $this->conn->prepare(
            "SELECT jc.id, jc.code, jc.label, jc.max_uses, jc.used_count, jc.expires_at, jc.status, jc.created_at,
                    c.id AS class_id, c.name AS class_name, p.name AS programme_name
             FROM cohort_joining_codes jc
             INNER JOIN classes c ON c.id = jc.class_id
             LEFT JOIN programmes p ON p.id = c.programme_id
             WHERE jc.institution_id = ?
             ORDER BY jc.id DESC"
        );
        $stmt->bind_param('i', $institutionId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * Lists active joining codes ONLY for cohorts assigned to the given faculty member (read-only distribution).
     */
    public function listForFacultyClasses(int $facultyUserId): array
    {
        $stmt = $this->conn->prepare(
            "SELECT jc.id, jc.code, jc.label, jc.max_uses, jc.used_count, jc.expires_at, jc.status,
                    c.id AS class_id, c.name AS class_name, i.name AS institution_name
             FROM cohort_joining_codes jc
             INNER JOIN classes c ON c.id = jc.class_id AND c.status = 'active'
             INNER JOIN institutions i ON i.id = jc.institution_id AND i.status = 'active'
             INNER JOIN faculty_assignments fa
                ON fa.class_id = c.id AND fa.faculty_user_id = ? AND fa.status = 'active'
             WHERE jc.code_type = 'faculty' AND jc.status = 'active'
               AND jc.expires_at > UTC_TIMESTAMP()
               AND (jc.max_uses IS NULL OR jc.used_count < jc.max_uses)
             ORDER BY c.name ASC, jc.id DESC"
        );
        $stmt->bind_param('i', $facultyUserId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * Atomically validates and redeems a joining code to enroll an authenticated student
     * into the associated institution and cohort.
     */
    public function redeemCodeForStudent(
        int $studentUserId,
        string $rawCode,
        bool $studentAcknowledged = false,
        bool $guardianCoSigned = false
    ): array {
        throw new RuntimeException('Direct student enrollment is disabled. Submit a join request for faculty approval.');
        $code = self::normalizeCode($rawCode);
        if ($code === '' || !preg_match('/^AIR-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code)) {
            throw new InvalidArgumentException('Invalid joining code format. Please enter the code in the format AIR-XXXX-XXXX.');
        }

        // Verify student account is active and email-verified
        $uStmt = $this->conn->prepare(
            "SELECT u.id, u.status, u.email_verified_at
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id AND r.code = 'student'
             WHERE u.id = ?
             LIMIT 1"
        );
        $uStmt->bind_param('i', $studentUserId);
        $uStmt->execute();
        $studentRow = $uStmt->get_result()->fetch_assoc();
        $uStmt->close();

        if (!$studentRow || $studentRow['status'] !== 'active' || empty($studentRow['email_verified_at'])) {
            throw new RuntimeException('Your student account must be active and email-verified before joining a cohort.');
        }

        $hasPriorConsent = $this->consent->hasRequiredStudentConsents($studentUserId);
        if (!$hasPriorConsent) {
            if (!$studentAcknowledged) {
                throw new InvalidArgumentException('Please check the Student Privacy & Data Processing Acknowledgement before joining a cohort.');
            }
            if (!$guardianCoSigned) {
                throw new InvalidArgumentException('Parent/guardian authorization is required for learners under 18 before joining a cohort.');
            }
        }

        $this->conn->begin_transaction();
        try {
            $stmt = $this->conn->prepare(
                "SELECT jc.id, jc.institution_id, jc.class_id, jc.code, jc.max_uses, jc.used_count, jc.expires_at, jc.status,
                        c.name AS class_name, c.status AS class_status,
                        i.name AS institution_name, i.status AS institution_status
                 FROM cohort_joining_codes jc
                 INNER JOIN classes c ON c.id = jc.class_id
                 INNER JOIN institutions i ON i.id = jc.institution_id
                 WHERE jc.code = ? AND jc.code_type = 'student'
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->bind_param('s', $code);
            $stmt->execute();
            $jc = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$jc) {
                throw new RuntimeException('The joining code you entered is invalid. Please check with your faculty or institution.');
            }

            $codeId = (int) $jc['id'];
            $institutionId = (int) $jc['institution_id'];
            $classId = (int) $jc['class_id'];

            if ($jc['status'] === 'revoked') {
                throw new RuntimeException('This joining code has been revoked by the institution.');
            }

            if ($jc['status'] === 'expired' || strtotime((string) $jc['expires_at'] . ' UTC') <= time()) {
                if ($jc['status'] === 'active') {
                    $expUpd = $this->conn->prepare("UPDATE cohort_joining_codes SET status = 'expired' WHERE id = ?");
                    $expUpd->bind_param('i', $codeId);
                    $expUpd->execute();
                    $expUpd->close();
                }
                throw new RuntimeException('This joining code has expired. Please request a current code from your faculty.');
            }

            if ($jc['status'] !== 'active') {
                throw new RuntimeException('This joining code is no longer active.');
            }

            if ($jc['institution_status'] !== 'active' || $jc['class_status'] !== 'active') {
                throw new RuntimeException('The institution or cohort for this code is not currently active.');
            }

            if ($jc['max_uses'] !== null && (int) $jc['used_count'] >= (int) $jc['max_uses']) {
                throw new RuntimeException('This joining code has reached its maximum student usage limit.');
            }

            // Prevent duplicate active enrollment in the same cohort
            $dupStmt = $this->conn->prepare(
                "SELECT id, status FROM student_enrollments WHERE class_id = ? AND student_user_id = ? LIMIT 1 FOR UPDATE"
            );
            $dupStmt->bind_param('ii', $classId, $studentUserId);
            $dupStmt->execute();
            $existingEnrollment = $dupStmt->get_result()->fetch_assoc();
            $dupStmt->close();

            if ($existingEnrollment && $existingEnrollment['status'] === 'active') {
                throw new RuntimeException('You are already enrolled in ' . $jc['class_name'] . '.');
            }

            // Link student to institution
            $im = $this->conn->prepare(
                "INSERT INTO institution_members (institution_id, user_id, membership_role, status)
                 VALUES (?, ?, 'student', 'active')
                 ON DUPLICATE KEY UPDATE status = 'active'"
            );
            $im->bind_param('ii', $institutionId, $studentUserId);
            $im->execute();
            $im->close();

            // Enroll student in cohort
            $se = $this->conn->prepare(
                "INSERT INTO student_enrollments (class_id, student_user_id, status)
                 VALUES (?, ?, 'active')
                 ON DUPLICATE KEY UPDATE status = 'active', enrolled_at = NOW()"
            );
            $se->bind_param('ii', $classId, $studentUserId);
            $se->execute();
            $se->close();

            // Increment usage counter and log redemption
            $upd = $this->conn->prepare('UPDATE cohort_joining_codes SET used_count = used_count + 1 WHERE id = ?');
            $upd->bind_param('i', $codeId);
            $upd->execute();
            $upd->close();

            $red = $this->conn->prepare(
                'INSERT IGNORE INTO cohort_code_redemptions (joining_code_id, student_user_id, class_id) VALUES (?, ?, ?)'
            );
            $red->bind_param('iii', $codeId, $studentUserId, $classId);
            $red->execute();
            $red->close();

            if (!$hasPriorConsent) {
                $this->consent->recordStudentOnboardingConsents(
                    $studentUserId,
                    $institutionId,
                    $studentAcknowledged,
                    $guardianCoSigned,
                    false,
                    null
                );
            }

            $this->conn->commit();

            $this->audit->log($studentUserId, $institutionId, 'student.cohort.joined', 'class', $classId, [
                'joining_code_id' => $codeId,
            ]);

            return [
                'institution_id' => $institutionId,
                'institution_name' => (string) $jc['institution_name'],
                'class_id' => $classId,
                'class_name' => (string) $jc['class_name'],
            ];
        } catch (Throwable $e) {
            $this->conn->rollback();
            throw $e;
        }
    }

    /** Create a pending student request. This deliberately does not enroll the student. */
    public function submitStudentJoinRequest(int $studentUserId, string $rawCode, string $phone, bool $studentAcknowledged = false, bool $guardianCoSigned = false): array
    {
        $code = self::normalizeCode($rawCode);
        $phone = trim($phone);
        if (!preg_match('/^AIR-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code)) throw new InvalidArgumentException('That joining code is not complete. It should look like AIR-7K9M-2P4X. Copy it again from your facilitator, or paste the whole link.');
        if ($phone === '' || mb_strlen($phone) > 40) throw new InvalidArgumentException('Enter a valid contact number.');
        $stmt = $this->conn->prepare("SELECT u.full_name,u.email,u.status,u.email_verified_at FROM users u INNER JOIN user_roles ur ON ur.user_id=u.id INNER JOIN roles r ON r.id=ur.role_id AND r.code='student' WHERE u.id=? LIMIT 1");
        $stmt->bind_param('i',$studentUserId); $stmt->execute(); $student=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$student || $student['status'] !== 'active' || empty($student['email_verified_at'])) throw new RuntimeException('Your student account must be active and email-verified.');
        $hasConsent=$this->consent->hasRequiredStudentConsents($studentUserId);
        if (!$hasConsent && (!$studentAcknowledged || !$guardianCoSigned)) throw new InvalidArgumentException('Please complete the required student and parent/guardian acknowledgements.');
        $stmt=$this->conn->prepare("SELECT jc.id,jc.institution_id,jc.class_id,jc.expires_at,jc.status,jc.max_uses,jc.used_count,c.name,c.max_students,c.start_date,c.end_date,i.name AS institution_name,i.status AS institution_status FROM cohort_joining_codes jc INNER JOIN classes c ON c.id=jc.class_id INNER JOIN institutions i ON i.id=jc.institution_id WHERE jc.code=? AND jc.code_type='student' LIMIT 1");
        $stmt->bind_param('s',$code); $stmt->execute(); $cohort=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$cohort || $cohort['status']!=='active' || $cohort['institution_status']!=='active' || strtotime((string)$cohort['expires_at'].' UTC')<=time() || ($cohort['start_date'] && $cohort['start_date'] > gmdate('Y-m-d')) || ($cohort['end_date'] && $cohort['end_date'] < gmdate('Y-m-d'))) throw new RuntimeException('This cohort link is invalid or expired.');
        if ($cohort['max_uses'] !== null && (int)$cohort['used_count'] >= (int)$cohort['max_uses']) throw new RuntimeException('This cohort request link has reached its usage limit.');
        $classId=(int)$cohort['class_id']; $institutionId=(int)$cohort['institution_id']; $codeId=(int)$cohort['id'];
        $stmt=$this->conn->prepare("SELECT id FROM faculty_assignments WHERE class_id=? AND status='active' LIMIT 1");
        $stmt->bind_param('i',$classId); $stmt->execute(); $hasFaculty=(bool)$stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$hasFaculty) throw new RuntimeException('A facilitator has not yet been assigned to this cohort. Please contact your institution.');
        $stmt=$this->conn->prepare("SELECT id FROM student_enrollments WHERE class_id=? AND student_user_id=? AND status='active' LIMIT 1");
        $stmt->bind_param('ii',$classId,$studentUserId); $stmt->execute(); $already=(bool)$stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($already) throw new RuntimeException('You are already enrolled in this cohort.');
        $stmt=$this->conn->prepare("SELECT id,status FROM cohort_join_requests WHERE class_id=? AND student_user_id=? LIMIT 1");
        $stmt->bind_param('ii',$classId,$studentUserId); $stmt->execute(); $prior=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($prior && $prior['status']==='pending') throw new RuntimeException('Your request is already awaiting faculty approval.');
        if ($prior) {
            $stmt=$this->conn->prepare("UPDATE cohort_join_requests SET joining_code_id=?,student_full_name=?,student_email=?,student_phone=?,status='pending',reviewed_by_faculty_id=NULL,reviewed_at=NULL,updated_at=NOW() WHERE id=?");
            $rid=(int)$prior['id']; $full=(string)$student['full_name']; $email=(string)$student['email']; $stmt->bind_param('isssi',$codeId,$full,$email,$phone,$rid);
        } else {
            $stmt=$this->conn->prepare("INSERT INTO cohort_join_requests (institution_id,class_id,joining_code_id,student_user_id,student_full_name,student_email,student_phone,roll_number,grade_class,division,guardian_name,guardian_contact,student_acknowledged,guardian_cosigned,status) VALUES (?,?,?,?,?,?,?,'','','','','',?,?,'pending')");
            $full=(string)$student['full_name']; $email=(string)$student['email']; $ack=$hasConsent?1:($studentAcknowledged?1:0); $guardian=$hasConsent?1:($guardianCoSigned?1:0);
            $stmt->bind_param('iiiisssii',$institutionId,$classId,$codeId,$studentUserId,$full,$email,$phone,$ack,$guardian);
        }
        if (!$stmt->execute()) { $err=$stmt->error; $stmt->close(); throw new RuntimeException('Unable to submit your request: '.$err); }
        $stmt->close();
        $use=$this->conn->prepare("UPDATE cohort_joining_codes SET used_count=used_count+1 WHERE id=? AND status='active' AND (max_uses IS NULL OR used_count < max_uses)");
        $use->bind_param('i',$codeId); $use->execute(); $used=$use->affected_rows; $use->close();
        if (!$used) throw new RuntimeException('This cohort request link has reached its usage limit.');
        if (!$hasConsent) $this->consent->recordStudentOnboardingConsents($studentUserId,$institutionId,$studentAcknowledged,$guardianCoSigned,false,null);
        $this->audit->log($studentUserId,$institutionId,'student.cohort.join_requested','class',$classId,['joining_code_id'=>$codeId]);
        return ['class_name'=>(string)$cohort['name'],'institution_name'=>(string)$cohort['institution_name']];
    }

    /** Facilitators may distribute student request links only for cohorts assigned to them. */
    public function createStudentLinkForFaculty(int $facultyUserId, int $classId, int $expiryDays = 30, ?int $maxUses = null): array
    {
        $stmt=$this->conn->prepare("SELECT c.institution_id FROM classes c INNER JOIN faculty_assignments fa ON fa.class_id=c.id AND fa.faculty_user_id=? AND fa.status='active' WHERE c.id=? AND c.status='active' LIMIT 1");
        $stmt->bind_param('ii',$facultyUserId,$classId); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$row) throw new RuntimeException('You can create student links only for cohorts assigned to you.');
        return $this->createJoiningCode((int)$row['institution_id'],$facultyUserId,$classId,$expiryDays,$maxUses,'Student join request link','student');
    }

    /** Redeem a facilitator-only code and assign the authenticated facilitator to its cohort. */
    public function redeemFacultyCode(int $facultyUserId, string $rawCode): array
    {
        $code = self::normalizeCode($rawCode);
        if (!preg_match('/^AIR-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code)) throw new InvalidArgumentException('Enter a valid facilitator link code.');
        $this->conn->begin_transaction();
        try {
            $stmt = $this->conn->prepare("SELECT jc.id, jc.institution_id, jc.class_id, jc.expires_at, jc.status, jc.max_uses, jc.used_count, c.name AS class_name, c.start_date, c.end_date, i.name AS institution_name, i.status AS institution_status FROM cohort_joining_codes jc INNER JOIN classes c ON c.id=jc.class_id INNER JOIN institutions i ON i.id=jc.institution_id WHERE jc.code=? AND jc.code_type='faculty' FOR UPDATE");
            $stmt->bind_param('s', $code); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$row || $row['status'] !== 'active' || $row['institution_status'] !== 'active' || strtotime((string)$row['expires_at'].' UTC') <= time() || $row['institution_id'] === null) throw new RuntimeException('This facilitator link is invalid, expired, or revoked.');
            $today=gmdate('Y-m-d');
            if ((!empty($row['start_date']) && $row['start_date']>$today) || (!empty($row['end_date']) && $row['end_date']<$today)) throw new RuntimeException('This cohort is outside its Admin-defined active duration.');
            if ($row['max_uses'] !== null && (int)$row['used_count'] >= (int)$row['max_uses']) throw new RuntimeException('This facilitator link has reached its usage limit.');
            $stmt = $this->conn->prepare("SELECT id FROM users WHERE id=? AND status='active' LIMIT 1");
            $stmt->bind_param('i', $facultyUserId); $stmt->execute(); $validUser = (bool)$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$validUser) throw new RuntimeException('Your account is not active.');
            $stmt = $this->conn->prepare("INSERT INTO faculty_assignments (class_id, faculty_user_id, status) VALUES (?, ?, 'active') ON DUPLICATE KEY UPDATE status='active', assigned_at=NOW()");
            $classId=(int)$row['class_id']; $stmt->bind_param('ii', $classId, $facultyUserId); $stmt->execute(); $stmt->close();
            $stmt = $this->conn->prepare("INSERT INTO institution_members (institution_id,user_id,membership_role,status) VALUES (?,?,'faculty','active') ON DUPLICATE KEY UPDATE status='active'");
            $institutionId=(int)$row['institution_id']; $stmt->bind_param('ii', $institutionId, $facultyUserId); $stmt->execute(); $stmt->close();
            $stmt = $this->conn->prepare("UPDATE cohort_joining_codes SET used_count=used_count+1 WHERE id=?");
            $codeId=(int)$row['id']; $stmt->bind_param('i',$codeId); $stmt->execute(); $stmt->close();
            $this->conn->commit();
            $this->audit->log($facultyUserId,$institutionId,'faculty.cohort.joined','class',$classId,['joining_code_id'=>$codeId]);
            return ['class_id'=>$classId,'class_name'=>(string)$row['class_name'],'institution_name'=>(string)$row['institution_name']];
        } catch (Throwable $e) { $this->conn->rollback(); throw $e; }
    }

}
