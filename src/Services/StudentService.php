<?php
declare(strict_types=1);

class StudentService
{
    private mysqli $conn;
    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function getProgressSummary(int $userId): array
    {
        $stmt = $this->conn->prepare(
            "SELECT COUNT(DISTINCT aa.id) AS total
             FROM student_enrollments se
             INNER JOIN classes c ON c.id = se.class_id
             INNER JOIN activity_assignments aa ON aa.class_id = c.id
             INNER JOIN activities a ON a.id = aa.activity_id
             WHERE se.student_user_id = ? AND se.status = 'active' AND c.status = 'active'
               AND aa.status IN ('assigned', 'open', 'closed') AND a.status = 'published'"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $totalActivities = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
        $stmt->close();

        $stmt = $this->conn->prepare(
            "SELECT COUNT(DISTINCT aa.id) AS total
             FROM submissions s
             INNER JOIN activity_assignments aa ON aa.id = s.assignment_id
             INNER JOIN activities a ON a.id = aa.activity_id
             INNER JOIN student_enrollments se ON se.student_user_id = s.student_user_id AND se.class_id = aa.class_id
             INNER JOIN classes c ON c.id = se.class_id
             WHERE s.student_user_id = ? AND se.status = 'active' AND c.status = 'active'
               AND aa.status IN ('assigned', 'open', 'closed') AND a.status = 'published'"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $totalSubmissions = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
        $stmt->close();

        $stmt = $this->conn->prepare(
            "SELECT COUNT(DISTINCT aa.id) AS total_reviewed, AVG(sf.score) AS average_score
             FROM submissions s
             INNER JOIN submission_feedback sf ON sf.submission_id = s.id AND sf.status = 'published'
             INNER JOIN activity_assignments aa ON aa.id = s.assignment_id
             INNER JOIN activities a ON a.id = aa.activity_id
             INNER JOIN student_enrollments se ON se.student_user_id = s.student_user_id AND se.class_id = aa.class_id
             INNER JOIN classes c ON c.id = se.class_id
             WHERE s.student_user_id = ? AND se.status = 'active' AND c.status = 'active'
               AND aa.status IN ('assigned', 'open', 'closed') AND a.status = 'published'"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $reviewStats = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $totalReviewed = (int) ($reviewStats['total_reviewed'] ?? 0);
        $averageScore = ($reviewStats['average_score'] ?? null) !== null ? round((float) $reviewStats['average_score'], 2) : null;
        $journeyProgress = $totalActivities > 0 ? min(100, (int) round(($totalReviewed / $totalActivities) * 100)) : 0;
        $completionProgress = $totalActivities > 0 ? min(100, (int) round(($totalSubmissions / $totalActivities) * 100)) : 0;

        return [
            'total_activities' => $totalActivities,
            'total_submissions' => $totalSubmissions,
            'total_reviewed' => $totalReviewed,
            'average_score' => $averageScore,
            'journey_progress' => $journeyProgress,
            'completion_progress' => $completionProgress,
        ];
    }
}
