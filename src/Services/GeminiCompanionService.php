<?php
declare(strict_types=1);

class GeminiCompanionService
{
    private mysqli $conn;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
    }

    public function isConfigured(): bool
    {
        return trim((string) airaut_config('gemini_api_key', '')) !== '';
    }

    public function getRemainingDailyQuota(int $userId): int
    {
        $limit = max(1, (int) airaut_config('gemini_daily_user_limit', 25));
        $stmt = $this->conn->prepare("SELECT COUNT(*) AS used FROM ai_companion_logs WHERE user_id = ? AND created_at >= CURDATE()");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $used = (int) ($stmt->get_result()->fetch_assoc()['used'] ?? 0);
        $stmt->close();
        return max(0, $limit - $used);
    }

    public function askCompanion(int $userId, string $studentPrompt, ?int $moduleId = null, ?int $institutionId = null): array
    {
        if (!$this->isConfigured()) {
            return [
                'ok' => false,
                'code' => 'not_configured',
                'message' => 'The AI Learning Companion is not configured on this server (GEMINI_API_KEY required).',
            ];
        }

        $cleanPrompt = trim($studentPrompt);
        if ($cleanPrompt === '' || mb_strlen($cleanPrompt) > 1500) {
            return [
                'ok' => false,
                'code' => 'invalid_prompt',
                'message' => 'Please enter a reflection prompt between 1 and 1,500 characters.',
            ];
        }

        $consentService = new ConsentService($this->conn);
        if (!$consentService->hasActiveConsent($userId)) {
            return [
                'ok' => false,
                'code' => 'consent_required',
                'message' => 'Student privacy consent acknowledgement is required before using the AI Learning Companion.',
            ];
        }

        if ($institutionId === null) {
            $institutionId = $consentService->resolvePrimaryInstitutionId($userId);
        }

        $limit = max(1, (int) airaut_config('gemini_daily_user_limit', 25));
        $model = (string) airaut_config('gemini_model', 'gemini-2.5-flash');

        $reservedLogId = 0;
        $this->conn->begin_transaction();
        try {
            $lockStmt = $this->conn->prepare("SELECT id FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
            $lockStmt->bind_param('i', $userId);
            $lockStmt->execute();
            $activeUser = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();

            if (!$activeUser) {
                $this->conn->rollback();
                return ['ok' => false, 'code' => 'unauthorized', 'message' => 'Account is not active.'];
            }

            $countStmt = $this->conn->prepare("SELECT COUNT(*) AS used FROM ai_companion_logs WHERE user_id = ? AND created_at >= CURDATE()");
            $countStmt->bind_param('i', $userId);
            $countStmt->execute();
            $used = (int) ($countStmt->get_result()->fetch_assoc()['used'] ?? 0);
            $countStmt->close();

            if ($used >= $limit) {
                $this->conn->rollback();
                return [
                    'ok' => false,
                    'code' => 'quota_exceeded',
                    'message' => 'You have reached your daily AI Learning Companion message limit. Please try again tomorrow.',
                ];
            }

            $ins = $this->conn->prepare(
                "INSERT INTO ai_companion_logs (user_id, institution_id, module_id, prompt_tokens, response_tokens, model_name, safety_flagged)
                 VALUES (?, ?, ?, 0, 0, ?, 0)"
            );
            $ins->bind_param('iiis', $userId, $institutionId, $moduleId, $model);
            $ins->execute();
            $reservedLogId = (int) $ins->insert_id;
            $ins->close();

            $this->conn->commit();
        } catch (Throwable $e) {
            try { $this->conn->rollback(); } catch (Throwable $ignored) {}
            error_log('AIraut Gemini quota reservation error: ' . $e->getMessage());
            return ['ok' => false, 'code' => 'service_error', 'message' => 'Unable to process AI companion request.'];
        }

        $redacted = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[redacted-email]', $cleanPrompt);
        $redacted = preg_replace('/\b(?:\+?\d[\s-]?){8,14}\b/', '[redacted-number]', (string) $redacted);

        $apiKey = (string) airaut_config('gemini_api_key', '');
        $systemInstruction =
            'You are the AIraut Learning Companion for school students. ' .
            'Encourage curiosity, critical thinking, confidence, communication, creativity, and collaboration. ' .
            'Use Socratic questions and supportive hints rather than writing assignment answers for the student. ' .
            'Keep language clear, respectful, age-appropriate for K-12 learners, and never ask for personal information.';

        $payload = json_encode([
            'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $redacted]]]],
            'generationConfig' => ['temperature' => 0.6, 'maxOutputTokens' => 512],
        ]);

        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
        if ($ch === false) {
            $this->releaseQuotaSlot($reservedLogId);
            return ['ok' => false, 'code' => 'transport_error', 'message' => 'Unable to reach AI companion service.'];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $rawResponse = curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($rawResponse) || $httpStatus !== 200) {
            error_log('AIraut GeminiCompanionService upstream HTTP status: ' . $httpStatus);
            $this->releaseQuotaSlot($reservedLogId);
            return ['ok' => false, 'code' => 'upstream_error', 'message' => 'The AI Learning Companion is temporarily unavailable.'];
        }

        $data = json_decode($rawResponse, true);
        $replyText = trim((string) ($data['candidates'][0]['content']['parts'][0]['text'] ?? ''));
        $promptTokens = (int) ($data['usageMetadata']['promptTokenCount'] ?? 0);
        $responseTokens = (int) ($data['usageMetadata']['candidatesTokenCount'] ?? 0);
        $finishReason = (string) ($data['candidates'][0]['finishReason'] ?? '');
        $safetyFlagged = in_array($finishReason, ['SAFETY', 'RECITATION', 'BLOCKLIST'], true) ? 1 : 0;

        $upd = $this->conn->prepare(
            "UPDATE ai_companion_logs
             SET prompt_tokens = ?, response_tokens = ?, safety_flagged = ?
             WHERE id = ?"
        );
        $upd->bind_param('iiii', $promptTokens, $responseTokens, $safetyFlagged, $reservedLogId);
        $upd->execute();
        $upd->close();

        if ($safetyFlagged === 1 || $replyText === '') {
            return [
                'ok' => false,
                'code' => 'safety_filtered',
                'message' => 'Your question could not be answered within student safety guidelines. Please rephrase your learning question.',
            ];
        }

        return [
            'ok' => true,
            'reply' => $replyText,
            'remaining_quota' => $this->getRemainingDailyQuota($userId),
        ];
    }

    private function releaseQuotaSlot(int $logId): void
    {
        if ($logId <= 0) return;
        try {
            $del = $this->conn->prepare('DELETE FROM ai_companion_logs WHERE id = ?');
            $del->bind_param('i', $logId);
            $del->execute();
            $del->close();
        } catch (Throwable $e) {
            error_log('AIraut Gemini releaseQuotaSlot warning: ' . $e->getMessage());
        }
    }
}
