<?php
declare(strict_types=1);

class InstitutionService
{
    private mysqli $conn;
    private AuditLogger $audit;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
        $this->audit = new AuditLogger($conn);
    }

    public function requireRepresentativeInstitution(int $userId): array
    {
        $stmt = $this->conn->prepare(
            "SELECT i.id, i.name, i.code, i.institution_type, i.contact_name, i.contact_email, i.status
             FROM institution_members im
             INNER JOIN institutions i ON i.id = im.institution_id
             WHERE im.user_id = ? AND im.membership_role = 'representative' AND im.status = 'active' AND i.status = 'active'
             ORDER BY im.id ASC LIMIT 1"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $inst = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$inst) {
            http_response_code(403);
            exit('No active institution is linked to this representative account.');
        }
        return $inst;
    }

    public function getAuthorizedProgrammes(int $institutionId): array
    {
        $stmt = $this->conn->prepare(
            "SELECT p.id, p.name, p.description, ip.status AS link_status
             FROM institution_programmes ip
             INNER JOIN programmes p ON p.id = ip.programme_id
             WHERE ip.institution_id = ? AND p.status = 'active' AND ip.status IN ('planned', 'active')
             ORDER BY p.name ASC"
        );
        $stmt->bind_param('i', $institutionId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    public function createCohort(int $institutionId, int $actorUserId, string $name, int $programmeId, string $academicYear, string $cohortLabel = '', string $status = 'active'): int
    {
        $name = trim($name);
        $academicYear = trim($academicYear);
        $cohortLabel = trim($cohortLabel);
        if ($name === '' || mb_strlen($name) > 120) throw new InvalidArgumentException('Cohort name is required.');
        if ($programmeId <= 0) throw new InvalidArgumentException('Please select an authorized programme.');
        if ($academicYear === '' || mb_strlen($academicYear) > 20) throw new InvalidArgumentException('Academic year is required.');
        if (!in_array($status, ['active', 'inactive'], true)) throw new InvalidArgumentException('Invalid cohort status.');

        $stmt = $this->conn->prepare(
            "SELECT ip.programme_id FROM institution_programmes ip
             INNER JOIN programmes p ON p.id = ip.programme_id
             WHERE ip.institution_id = ? AND ip.programme_id = ? AND p.status = 'active' AND ip.status IN ('planned', 'active')
             LIMIT 1"
        );
        $stmt->bind_param('ii', $institutionId, $programmeId);
        $stmt->execute();
        $authProg = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$authProg) throw new RuntimeException('Selected programme is not authorized for your institution.');

        $stmt = $this->conn->prepare(
            "INSERT INTO classes (institution_id, programme_id, name, academic_year, cohort_label, status)
             VALUES (?, ?, ?, ?, NULLIF(?, ''), ?)"
        );
        $stmt->bind_param('iissss', $institutionId, $programmeId, $name, $academicYear, $cohortLabel, $status);
        $stmt->execute();
        $classId = (int) $stmt->insert_id;
        $stmt->close();

        $this->audit->log($actorUserId, $institutionId, 'institution.cohort.created', 'class', $classId, ['name' => $name]);
        return $classId;
    }

    public function updateCohort(int $institutionId, int $actorUserId, int $classId, string $name, string $academicYear, string $cohortLabel, string $status): bool
    {
        $name = trim($name);
        $academicYear = trim($academicYear);
        $cohortLabel = trim($cohortLabel);
        if ($classId <= 0 || $name === '' || $academicYear === '' || !in_array($status, ['active', 'inactive', 'completed'], true)) {
            throw new InvalidArgumentException('Invalid cohort update fields.');
        }

        $stmt = $this->conn->prepare(
            "UPDATE classes SET name = ?, academic_year = ?, cohort_label = NULLIF(?, ''), status = ?
             WHERE id = ? AND institution_id = ?"
        );
        $stmt->bind_param('ssssii', $name, $academicYear, $cohortLabel, $status, $classId, $institutionId);
        $stmt->execute();
        $updated = $stmt->affected_rows > 0;
        $stmt->close();

        if ($updated) $this->audit->log($actorUserId, $institutionId, 'institution.cohort.updated', 'class', $classId);
        return $updated;
    }

    public function assignFacultyToCohort(int $institutionId, int $actorUserId, int $classId, int $facultyUserId): void
    {
        $stmt = $this->conn->prepare("SELECT id FROM classes WHERE id = ? AND institution_id = ? LIMIT 1");
        $stmt->bind_param('ii', $classId, $institutionId);
        $stmt->execute();
        $cls = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$cls) throw new RuntimeException('Cohort does not belong to your institution.');

        $stmt = $this->conn->prepare(
            "SELECT u.id FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id AND r.code = 'faculty'
             INNER JOIN institution_members im
                ON im.user_id = u.id AND im.institution_id = ? AND im.membership_role = 'faculty' AND im.status = 'active'
             WHERE u.id = ? AND u.status = 'active' LIMIT 1"
        );
        $stmt->bind_param('ii', $institutionId, $facultyUserId);
        $stmt->execute();
        $fac = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$fac) throw new RuntimeException('Selected faculty member is not active in your institution.');

        $stmt = $this->conn->prepare(
            "INSERT INTO faculty_assignments (class_id, faculty_user_id, status)
             VALUES (?, ?, 'active') ON DUPLICATE KEY UPDATE status = 'active', assigned_at = NOW()"
        );
        $stmt->bind_param('ii', $classId, $facultyUserId);
        $stmt->execute();
        $stmt->close();

        $this->audit->log($actorUserId, $institutionId, 'institution.faculty.assigned', 'class', $classId, ['faculty_user_id' => $facultyUserId]);
    }

    public function unassignFacultyFromCohort(int $institutionId, int $actorUserId, int $classId, int $facultyUserId): void
    {
        $stmt = $this->conn->prepare(
            "UPDATE faculty_assignments fa INNER JOIN classes c ON c.id = fa.class_id
             SET fa.status = 'inactive'
             WHERE fa.class_id = ? AND fa.faculty_user_id = ? AND c.institution_id = ?"
        );
        $stmt->bind_param('iii', $classId, $facultyUserId, $institutionId);
        $stmt->execute();
        $stmt->close();
        $this->audit->log($actorUserId, $institutionId, 'institution.faculty.unassigned', 'class', $classId, ['faculty_user_id' => $facultyUserId]);
    }

    public function updateStudentEnrollment(int $institutionId, int $actorUserId, int $classId, int $studentUserId, string $status): void
    {
        if (!in_array($status, ['active', 'completed', 'withdrawn'], true)) throw new InvalidArgumentException('Invalid enrollment status.');

        $stmt = $this->conn->prepare("SELECT id FROM classes WHERE id = ? AND institution_id = ? LIMIT 1");
        $stmt->bind_param('ii', $classId, $institutionId);
        $stmt->execute();
        $cls = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$cls) throw new RuntimeException('Cohort does not belong to your institution.');

        $stmt = $this->conn->prepare(
            "SELECT u.id FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id AND r.code = 'student'
             LEFT JOIN institution_members im
                ON im.user_id = u.id AND im.institution_id = ? AND im.membership_role = 'student' AND im.status = 'active'
             LEFT JOIN student_enrollments se ON se.student_user_id = u.id
             LEFT JOIN classes c2 ON c2.id = se.class_id AND c2.institution_id = ?
             WHERE u.id = ? AND (im.id IS NOT NULL OR c2.id IS NOT NULL) LIMIT 1"
        );
        $stmt->bind_param('iii', $institutionId, $institutionId, $studentUserId);
        $stmt->execute();
        $stu = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$stu) throw new RuntimeException('Student does not belong to your institution.');

        $stmt = $this->conn->prepare(
            "INSERT INTO student_enrollments (class_id, student_user_id, status)
             VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)"
        );
        $stmt->bind_param('iis', $classId, $studentUserId, $status);
        $stmt->execute();
        $stmt->close();

        $this->audit->log($actorUserId, $institutionId, 'institution.enrollment.updated', 'class', $classId, ['student_user_id' => $studentUserId, 'status' => $status]);
    }

    public function getInstitutionCohorts(int $institutionId, bool $activeOnly = false): array
    {
        $statusClause = $activeOnly ? "AND c.status = 'active'" : '';
        $sql = "SELECT
                    c.id AS cohort_id, c.name, c.academic_year, c.cohort_label, c.max_students, c.start_date, c.end_date,
                    COALESCE(NULLIF(c.cohort_label, ''), c.name) AS cohort_name,
                    c.status, c.programme_id, p.name AS programme_name,
                    (SELECT COUNT(DISTINCT se.student_user_id) FROM student_enrollments se WHERE se.class_id = c.id AND se.status = 'active') AS learner_count,
                    (SELECT COUNT(DISTINCT fa.faculty_user_id) FROM faculty_assignments fa WHERE fa.class_id = c.id AND fa.status = 'active') AS faculty_count,
                    (SELECT COUNT(DISTINCT aa.id) FROM activity_assignments aa WHERE aa.class_id = c.id AND aa.status IN ('assigned', 'open', 'closed')) AS active_activity_count,
                    (SELECT COUNT(DISTINCT CONCAT(s.student_user_id, ':', s.assignment_id))
                       FROM submissions s
                       INNER JOIN activity_assignments aa ON aa.id = s.assignment_id
                       INNER JOIN student_enrollments se ON se.class_id = aa.class_id AND se.student_user_id = s.student_user_id AND se.status = 'active'
                      WHERE aa.class_id = c.id AND aa.status IN ('assigned', 'open', 'closed') AND s.status IN ('submitted', 'resubmitted', 'reviewed')) AS completed_activity_count
                FROM classes c
                LEFT JOIN programmes p ON p.id = c.programme_id
                WHERE c.institution_id = ? {$statusClause}
                ORDER BY c.id DESC";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param('i', $institutionId);
        $stmt->execute();
        $cohorts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        foreach ($cohorts as &$cohort) {
            $learners = (int) $cohort['learner_count'];
            $activities = (int) $cohort['active_activity_count'];
            $completed = (int) $cohort['completed_activity_count'];
            $cohort['progress'] = ($learners > 0 && $activities > 0) ? min(100, (int) round(($completed / ($learners * $activities)) * 100)) : 0;
        }
        unset($cohort);
        return $cohorts;
    }

    public function getInstitutionFaculty(int $institutionId): array
    {
        $stmt = $this->conn->prepare(
            "SELECT DISTINCT u.id, u.full_name, u.email, u.username AS faculty_code, u.status
             FROM institution_members im
             INNER JOIN users u ON u.id = im.user_id
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id AND r.code = 'faculty'
             WHERE im.institution_id = ? AND im.membership_role = 'faculty' AND im.status = 'active'
             ORDER BY u.full_name ASC"
        );
        $stmt->bind_param('i', $institutionId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    public function getCohortFacultyAssignments(int $institutionId): array
    {
        $stmt = $this->conn->prepare(
            "SELECT fa.class_id, c.name AS class_name, u.id AS faculty_user_id, u.full_name AS faculty_name, u.email AS faculty_email
             FROM faculty_assignments fa
             INNER JOIN classes c ON c.id = fa.class_id
             INNER JOIN users u ON u.id = fa.faculty_user_id
             WHERE c.institution_id = ? AND fa.status = 'active'
             ORDER BY c.name ASC, u.full_name ASC"
        );
        $stmt->bind_param('i', $institutionId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}
