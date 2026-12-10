<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\Core\Database;
use App\Support\JsonHelper;
use App\Support\Uuid;

final class ReportRepository
{
    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * @param array{
     *   id?: string,
     *   sparkCode: string,
     *   sparkUrl: string,
     *   reportType?: string,
     *   clientIpHash: string,
     *   expiresAt?: ?string
     * } $data
     * @return array<string, mixed>
     */
    public function createPending(array $data): array
    {
        $id = $data['id'] ?? Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $reportType = (string) ($data['reportType'] ?? 'unknown');
        $expiresAt = $data['expiresAt'] ?? null;

        $this->db->execute(
            'INSERT INTO spark_reports (id, spark_code, spark_url, report_type, status, progress, stage, client_ip_hash, created_at, updated_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id,
                (string) $data['sparkCode'],
                (string) $data['sparkUrl'],
                $reportType,
                'pending',
                0,
                'queued',
                (string) $data['clientIpHash'],
                $now,
                $now,
                $expiresAt,
            ]
        );

        return $this->findById($id) ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM spark_reports WHERE id = ? LIMIT 1', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdWithAnalysis(string $id): ?array
    {
        $report = $this->findById($id);
        if ($report === null) {
            return null;
        }
        $analysis = $this->db->fetchOne(
            'SELECT * FROM analysis_results WHERE report_id = ? LIMIT 1',
            [$id]
        );
        $report['analysis_result'] = $analysis;
        return $report;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findReusableCompleted(string $sparkCode, int $ttlSeconds): ?array
    {
        if ($ttlSeconds <= 0) {
            return null;
        }

        $now = gmdate('Y-m-d H:i:s');
        $cutoff = gmdate('Y-m-d H:i:s', time() - $ttlSeconds);

        $row = $this->db->fetchOne(
            "SELECT sr.*
             FROM spark_reports sr
             INNER JOIN analysis_results ar ON ar.report_id = sr.id
             WHERE sr.spark_code = ?
               AND sr.status = 'completed'
               AND sr.completed_at IS NOT NULL
               AND sr.completed_at >= ?
               AND (sr.expires_at IS NULL OR sr.expires_at > ?)
             ORDER BY sr.completed_at DESC
             LIMIT 1",
            [$sparkCode, $cutoff, $now]
        );

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveByCode(string $sparkCode): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM spark_reports WHERE spark_code = ? AND status IN ('pending', 'processing') ORDER BY created_at DESC LIMIT 1",
            [$sparkCode]
        );
    }

    public function findNextPendingId(): ?string
    {
        $row = $this->db->fetchOne(
            "SELECT id FROM spark_reports WHERE status = 'pending' ORDER BY created_at ASC LIMIT 1"
        );
        return $row !== null ? (string) $row['id'] : null;
    }

    public function acquireForProcessing(string $id, int $staleLockSeconds = 300): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $staleCutoff = gmdate('Y-m-d H:i:s', time() - max(30, $staleLockSeconds));

        $affected = $this->db->execute(
            "UPDATE spark_reports
             SET status = 'processing',
                 locked_at = ?,
                 started_at = COALESCE(started_at, ?),
                 updated_at = ?
             WHERE id = ?
               AND (status = 'pending' OR (status = 'processing' AND locked_at IS NOT NULL AND locked_at < ?))",
            [$now, $now, $now, $id, $staleCutoff]
        );

        return $affected === 1;
    }

    public function updateProgress(string $id, int $progress, string $stage): void
    {
        $clamped = max(0, min(100, $progress));
        $now = gmdate('Y-m-d H:i:s');

        $this->db->execute(
            'UPDATE spark_reports SET progress = ?, stage = ?, updated_at = ? WHERE id = ?',
            [$clamped, substr($stage, 0, 64), $now, $id]
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function updateSparkMetadata(string $id, array $fields): void
    {
        $allowedMap = [
            'reportType' => 'report_type',
            'report_type' => 'report_type',
            'platform' => 'platform',
            'minecraftVersion' => 'minecraft_version',
            'minecraft_version' => 'minecraft_version',
            'sparkVersion' => 'spark_version',
            'spark_version' => 'spark_version',
            'serverBrand' => 'server_brand',
            'server_brand' => 'server_brand',
            'durationSeconds' => 'duration_seconds',
            'duration_seconds' => 'duration_seconds',
            'rawMetadataJson' => 'raw_metadata_json',
            'raw_metadata_json' => 'raw_metadata_json',
            'normalizedJson' => 'normalized_json',
            'normalized_json' => 'normalized_json',
            'ruleAnalysisJson' => 'rule_analysis_json',
            'rule_analysis_json' => 'rule_analysis_json',
        ];

        $sets = [];
        $params = [];

        foreach ($fields as $key => $val) {
            if (!isset($allowedMap[$key])) {
                continue;
            }
            $col = $allowedMap[$key];
            if (is_array($val)) {
                $val = JsonHelper::encode($val);
            }
            if ($col === 'platform' && is_string($val)) {
                $val = mb_substr($val, 0, 64);
            } elseif ($col === 'minecraft_version' && is_string($val)) {
                $val = mb_substr($val, 0, 32);
            } elseif ($col === 'spark_version' && is_string($val)) {
                $val = mb_substr($val, 0, 32);
            } elseif ($col === 'server_brand' && is_string($val)) {
                $val = mb_substr($val, 0, 128);
            }
            $sets[$col] = $val;
        }

        if ($sets === []) {
            return;
        }

        $sets['updated_at'] = gmdate('Y-m-d H:i:s');
        $clauses = [];
        foreach ($sets as $col => $val) {
            $clauses[] = "{$col} = ?";
            $params[] = $val;
        }
        $params[] = $id;

        $this->db->execute(
            'UPDATE spark_reports SET ' . implode(', ', $clauses) . ' WHERE id = ?',
            $params
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function markCompleted(string $id, array $metadata = []): void
    {
        if ($metadata !== []) {
            $this->updateSparkMetadata($id, $metadata);
        }

        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            "UPDATE spark_reports
             SET status = 'completed',
                 progress = 100,
                 stage = 'completed',
                 completed_at = ?,
                 locked_at = NULL,
                 updated_at = ?
             WHERE id = ?",
            [$now, $now, $id]
        );
    }

    public function markFailed(string $id, string $errorCode, string $errorMessage, mixed $errorDetail = null): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $detailJson = null;
        if ($errorDetail !== null) {
            $detailJson = is_string($errorDetail) ? $errorDetail : JsonHelper::encode($errorDetail);
        }

        $this->db->execute(
            "UPDATE spark_reports
             SET status = 'failed',
                 stage = 'failed',
                 error_code = ?,
                 error_message = ?,
                 error_detail_json = ?,
                 locked_at = NULL,
                 completed_at = ?,
                 updated_at = ?
             WHERE id = ?",
            [
                substr($errorCode, 0, 64),
                mb_substr($errorMessage, 0, 512),
                $detailJson,
                $now,
                $now,
                $id,
            ]
        );
    }

    /**
     * @param array{
     *   severity?: ?string,
     *   summary?: ?string,
     *   aiResultJson?: mixed,
     *   markdownReport?: ?string,
     *   isFallback?: bool,
     *   model?: ?string,
     *   promptTemplateId?: ?string,
     *   promptVersion?: ?int,
     *   inputTokens?: ?int,
     *   outputTokens?: ?int
     * } $data
     * @return array<string, mixed>
     */
    public function saveAnalysisResult(string $reportId, array $data): array
    {
        $aiJson = $data['aiResultJson'] ?? null;
        if (is_array($aiJson)) {
            $aiJson = JsonHelper::encode($aiJson);
        } elseif ($aiJson !== null && !is_string($aiJson)) {
            $aiJson = null;
        }

        $severity = isset($data['severity']) && is_string($data['severity'])
            ? substr($data['severity'], 0, 32)
            : null;
        $summary = isset($data['summary']) && is_string($data['summary'])
            ? mb_substr($data['summary'], 0, 512)
            : null;
        $markdown = isset($data['markdownReport']) && is_string($data['markdownReport'])
            ? $data['markdownReport']
            : null;
        $isFallback = !empty($data['isFallback']) ? 1 : 0;
        $model = isset($data['model']) && is_string($data['model'])
            ? substr($data['model'], 0, 128)
            : null;
        $promptTemplateId = isset($data['promptTemplateId']) && is_string($data['promptTemplateId'])
            ? substr($data['promptTemplateId'], 0, 64)
            : null;
        $promptVersion = isset($data['promptVersion']) ? (int) $data['promptVersion'] : null;
        $inputTokens = isset($data['inputTokens']) ? (int) $data['inputTokens'] : null;
        $outputTokens = isset($data['outputTokens']) ? (int) $data['outputTokens'] : null;

        // 先查后更/插，兼容 MySQL 8 与 SQLite
        $this->db->transaction(function (Database $db) use (
            $reportId,
            $severity,
            $summary,
            $aiJson,
            $markdown,
            $isFallback,
            $model,
            $promptTemplateId,
            $promptVersion,
            $inputTokens,
            $outputTokens
        ): void {
            $existing = $db->fetchOne('SELECT id FROM analysis_results WHERE report_id = ? LIMIT 1', [$reportId]);
            if ($existing !== null) {
                $db->execute(
                    'UPDATE analysis_results
                     SET severity = ?,
                         summary = ?,
                         ai_result_json = ?,
                         markdown_report = ?,
                         is_fallback = ?,
                         model = ?,
                         prompt_template_id = ?,
                         prompt_version = ?,
                         input_tokens = ?,
                         output_tokens = ?
                     WHERE report_id = ?',
                    [
                        $severity,
                        $summary,
                        $aiJson,
                        $markdown,
                        $isFallback,
                        $model,
                        $promptTemplateId,
                        $promptVersion,
                        $inputTokens,
                        $outputTokens,
                        $reportId,
                    ]
                );
            } else {
                $db->execute(
                    'INSERT INTO analysis_results
                     (id, report_id, severity, summary, ai_result_json, markdown_report, is_fallback, model, prompt_template_id, prompt_version, input_tokens, output_tokens, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        Uuid::v4(),
                        $reportId,
                        $severity,
                        $summary,
                        $aiJson,
                        $markdown,
                        $isFallback,
                        $model,
                        $promptTemplateId,
                        $promptVersion,
                        $inputTokens,
                        $outputTokens,
                        gmdate('Y-m-d H:i:s'),
                    ]
                );
            }
        });

        return $this->db->fetchOne('SELECT * FROM analysis_results WHERE report_id = ? LIMIT 1', [$reportId]) ?? [];
    }

    /**
     * @param array{
     *   status?: ?string,
     *   sparkCode?: ?string,
     *   severity?: ?string,
     *   reportType?: ?string,
     *   createdFrom?: ?string,
     *   createdTo?: ?string,
     *   page?: int,
     *   pageSize?: int,
     *   sortBy?: string,
     *   sortOrder?: string
     * } $filters
     * @return array{total: int, page: int, pageSize: int, rows: list<array<string, mixed>>}
     */
    public function listReports(array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 20)));
        $offset = ($page - 1) * $pageSize;

        $sortMap = [
            'createdAt' => 'sr.created_at',
            'completedAt' => 'sr.completed_at',
            'status' => 'sr.status',
            'reportType' => 'sr.report_type',
            'progress' => 'sr.progress',
        ];
        $sortCol = $sortMap[(string) ($filters['sortBy'] ?? 'createdAt')] ?? 'sr.created_at';
        $sortDir = strtolower((string) ($filters['sortOrder'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        $where = [];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = 'sr.status = ?';
            $params[] = (string) $filters['status'];
        }
        if (!empty($filters['sparkCode'])) {
            $where[] = 'sr.spark_code LIKE ?';
            $params[] = '%' . (string) $filters['sparkCode'] . '%';
        }
        if (!empty($filters['severity'])) {
            $where[] = 'ar.severity = ?';
            $params[] = (string) $filters['severity'];
        }
        if (!empty($filters['reportType'])) {
            $where[] = 'sr.report_type = ?';
            $params[] = (string) $filters['reportType'];
        }
        if (!empty($filters['createdFrom'])) {
            $where[] = 'sr.created_at >= ?';
            $params[] = (string) $filters['createdFrom'];
        }
        if (!empty($filters['createdTo'])) {
            $where[] = 'sr.created_at <= ?';
            $params[] = (string) $filters['createdTo'];
        }

        $whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $fromSql = 'FROM spark_reports sr LEFT JOIN analysis_results ar ON ar.report_id = sr.id';

        $total = (int) $this->db->fetchColumn("SELECT COUNT(*) {$fromSql}{$whereSql}", $params);

        $rows = $this->db->fetchAll(
            "SELECT sr.*,
                    ar.id AS ar_id,
                    ar.severity AS ar_severity,
                    ar.summary AS ar_summary,
                    ar.is_fallback AS ar_is_fallback,
                    ar.model AS ar_model,
                    ar.input_tokens AS ar_input_tokens,
                    ar.output_tokens AS ar_output_tokens,
                    ar.created_at AS ar_created_at
             {$fromSql}{$whereSql}
             ORDER BY {$sortCol} {$sortDir}
             LIMIT ? OFFSET ?",
            array_merge($params, [$pageSize, $offset])
        );

        return [
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'rows' => $rows,
        ];
    }

    public function deleteById(string $id): bool
    {
        return $this->db->transaction(static function (Database $db) use ($id): bool {
            $db->execute('DELETE FROM analysis_results WHERE report_id = ?', [$id]);
            $deleted = $db->execute('DELETE FROM spark_reports WHERE id = ?', [$id]);
            return $deleted > 0;
        });
    }

    /**
     * @return array{matched: int, deleted: int, matchedAnalysisResults: int, deletedAnalysisResults: int, dryRun: bool}
     */
    public function cleanup(int $olderThanDays = 30, bool $dryRun = true): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($olderThanDays * 86400));

        if ($olderThanDays === 0) {
            $condition = "status NOT IN ('pending', 'processing') AND expires_at IS NOT NULL AND expires_at < ?";
            $params = [$now];
        } else {
            $condition = "status NOT IN ('pending', 'processing') AND (created_at < ? OR (expires_at IS NOT NULL AND expires_at < ?))";
            $params = [$cutoff, $now];
        }

        $matched = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM spark_reports WHERE {$condition}", $params);
        $matchedAnalysis = (int) $this->db->fetchColumn(
            "SELECT COUNT(*) FROM analysis_results WHERE report_id IN (SELECT id FROM spark_reports WHERE {$condition})",
            $params
        );

        if ($dryRun || $matched === 0) {
            return [
                'matched' => $matched,
                'deleted' => 0,
                'matchedAnalysisResults' => $matchedAnalysis,
                'deletedAnalysisResults' => 0,
                'dryRun' => $dryRun,
            ];
        }

        return $this->db->transaction(static function (Database $db) use ($condition, $params, $matched, $matchedAnalysis): array {
            $deletedAnalysis = $db->execute(
                "DELETE FROM analysis_results WHERE report_id IN (SELECT id FROM spark_reports WHERE {$condition})",
                $params
            );
            $deletedReports = $db->execute("DELETE FROM spark_reports WHERE {$condition}", $params);

            return [
                'matched' => $matched,
                'deleted' => $deletedReports,
                'matchedAnalysisResults' => $matchedAnalysis,
                'deletedAnalysisResults' => $deletedAnalysis,
                'dryRun' => false,
            ];
        });
    }

    /**
     * @return array{pending: int, processing: int, completed: int, failed: int, lastJobStartedAt: ?string, lastJobCompletedAt: ?string}
     */
    public function countByStatus(): array
    {
        $rows = $this->db->fetchAll('SELECT status, COUNT(*) AS cnt FROM spark_reports GROUP BY status');
        $counts = [
            'pending' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0,
        ];
        foreach ($rows as $row) {
            $st = (string) ($row['status'] ?? '');
            if (isset($counts[$st])) {
                $counts[$st] = (int) $row['cnt'];
            }
        }

        $lastStarted = $this->db->fetchColumn('SELECT MAX(started_at) FROM spark_reports WHERE started_at IS NOT NULL');
        $lastCompleted = $this->db->fetchColumn('SELECT MAX(completed_at) FROM spark_reports WHERE completed_at IS NOT NULL');

        return $counts + [
            'lastJobStartedAt' => is_string($lastStarted) && $lastStarted !== '' ? $lastStarted : null,
            'lastJobCompletedAt' => is_string($lastCompleted) && $lastCompleted !== '' ? $lastCompleted : null,
        ];
    }
}
