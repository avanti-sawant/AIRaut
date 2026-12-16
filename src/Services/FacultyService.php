<?php
declare(strict_types=1);

class FacultyService
{
    private mysqli $conn;
    private AuditLogger $audit;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
        $this->audit = new AuditLogger($conn);
    }

    public function assignOrReleaseActivity(int $facultyUserId, int $classId, int $activityId, string $customInstructions, string $supplementaryGuidance, bool $releaseNow): string
    {
        $stmt = $this->conn->prepare(
            "SELECT c.id, c.programme_id FROM classes c
             INNER JOIN faculty_assignments fa ON fa.class_id = c.id
             WHERE c.id = ? AND fa.faculty_user_id = ? AND fa.status = 'active' AND c.status = 'active' LIMIT 1"
        );
        $stmt->bind_param('ii', $classId, $facultyUserId);
        $stmt->execute();
        $classRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$classRow) throw new RuntimeException('Please choose a class assigned to you.');

        $classProgrammeId = (int) ($classRow['programme_id'] ?? 0);
        $stmt = $this->conn->prepare(
            "SELECT a.id, m.programme_id FROM activities a
             LEFT JOIN modules m ON m.id = a.module_id
             WHERE a.id = ? AND a.status = 'published' LIMIT 1"
        );
        $stmt->bind_param('i', $activityId);
        $stmt->execute();
        $actRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$actRow) throw new RuntimeException('Selected activity is not published.');
        if ($classProgrammeId > 0 && !empty($actRow['programme_id']) && (int) $actRow['programme_id'] !== $classProgrammeId) {
            throw new RuntimeException("Selected activity does not belong to this cohort's assigned programme.");
        }

        $stmt = $this->conn->prepare("SELECT id, status, released_at FROM activity_assignments WHERE activity_id = ? AND class_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->bind_param('ii', $activityId, $classId);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing && ($existing['status'] === 'open' || !empty($existing['released_at']))) {
            throw new RuntimeException('This activity has already been released. Its instructions are locked to preserve the version students received.');
        }

        $status = $releaseNow ? 'open' : 'assigned';
        if ($existing) {
            $existingId = (int) $existing['id'];
            $sql = "UPDATE activity_assignments SET custom_instructions = ?, supplementary_guidance = ?, status = ?, released_at = " . ($releaseNow ? 'NOW()' : 'NULL') . "
                    WHERE id = ? AND status = 'assigned' AND released_at IS NULL";
            $stmt = $this->conn->prepare($sql);
            $stmt->bind_param('sssi', $customInstructions, $supplementaryGuidance, $status, $existingId);
            $stmt->execute();
            $changed = $stmt->affected_rows > 0;
            $stmt->close();
            $this->audit->log($facultyUserId, null, $releaseNow ? 'faculty.activity.released' : 'faculty.activity.updated', 'activity_assignment', $existingId);
            return $changed ? ($releaseNow ? 'Assignment updated and released to students.' : 'Assignment saved (not released yet).') : 'No changes were made.';
        }

        $sql = "INSERT INTO activity_assignments (activity_id, class_id, assigned_by, custom_instructions, supplementary_guidance, status, released_at)
                VALUES (?, ?, ?, ?, ?, ?, " . ($releaseNow ? 'NOW()' : 'NULL') . ")";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param('iiisss', $activityId, $classId, $facultyUserId, $customInstructions, $supplementaryGuidance, $status);
        $stmt->execute();
        $newId = (int) $stmt->insert_id;
        $stmt->close();
        $this->audit->log($facultyUserId, null, $releaseNow ? 'faculty.activity.released' : 'faculty.activity.assigned', 'activity_assignment', $newId);
        return $releaseNow ? 'Activity released to students.' : 'Assignment saved (not released yet).';
    }
}
