<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\Core\AppException;
use App\Services\Admin\SettingsService;
use App\Services\Spark\UrlParser;
use App\Support\JsonHelper;
use App\Support\Uuid;

final class ReportService
{
    public const STAGE_MESSAGES = [
        'queued' => '等待分析任务开始',
        'fetching_spark' => '正在读取 spark 报告',
        'normalizing' => '正在整理性能数据',
        'rule_analyzing' => '正在进行规则预分析',
        'building_prompt' => '正在构建 AI 分析上下文',
        'calling_ai' => '正在调用 AI 生成诊断报告',
        'saving_result' => '正在保存分析结果',
        'completed' => '分析完成',
        'failed' => '分析失败',
    ];

    private ReportRepository $repository;
    private ?SettingsService $settings;

    public function __construct(?ReportRepository $repository = null, ?SettingsService $settings = null)
    {
        $this->repository = $repository ?? new ReportRepository();
        $this->settings = $settings;
    }

    /**
     * @return array{reportId: string, status: string, sparkCode: string, reused: bool, reuseReason: ?string}
     */
    public function submitAnalysis(string $url, string $clientIpHash): array
    {
        $parsed = UrlParser::parse($url);
        $code = $parsed['code'];

        $reuseEnabled = $this->settings !== null ? $this->settings->getBool('reuseCompletedReport', true) : true;
        $reuseTtl = $this->settings !== null ? $this->settings->getInt('reuseReportTtlSeconds', 3600) : 3600;
        $cleanupDays = $this->settings !== null ? $this->settings->getInt('autoCleanupDays', 30) : 30;

        if ($reuseEnabled && $reuseTtl > 0) {
            $reusable = $this->repository->findReusableCompleted($code, $reuseTtl);
            if ($reusable !== null) {
                return [
                    'reportId' => (string) $reusable['id'],
                    'status' => (string) $reusable['status'],
                    'sparkCode' => $code,
                    'reused' => true,
                    'reuseReason' => 'cached_within_ttl',
                ];
            }
        }

        $expiresAt = $cleanupDays > 0
            ? gmdate('Y-m-d H:i:s', time() + ($cleanupDays * 86400))
            : null;

        $created = $this->repository->createPending([
            'sparkCode' => $code,
            'sparkUrl' => $parsed['normalizedUrl'],
            'clientIpHash' => $clientIpHash,
            'expiresAt' => $expiresAt,
        ]);

        return [
            'reportId' => (string) $created['id'],
            'status' => (string) $created['status'],
            'sparkCode' => $code,
            'reused' => false,
            'reuseReason' => null,
        ];
    }

    /**
     * @return array{reportId: string, status: string, progress: int, stage: ?string, message: string}
     */
    public function getStatus(string $reportId): array
    {
        if (!Uuid::isValid($reportId)) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }

        $row = $this->repository->findById($reportId);
        if ($row === null) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }

        $stage = isset($row['stage']) && is_string($row['stage']) ? $row['stage'] : null;
        $status = (string) $row['status'];

        return [
            'reportId' => (string) $row['id'],
            'status' => $status,
            'progress' => (int) ($row['progress'] ?? 0),
            'stage' => $stage,
            'message' => self::messageForStage($stage, $status),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublicDetail(string $reportId): array
    {
        if (!Uuid::isValid($reportId)) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }

        $row = $this->repository->findByIdWithAnalysis($reportId);
        if ($row === null) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }

        $status = (string) $row['status'];
        if ($status === 'pending' || $status === 'processing') {
            $stage = isset($row['stage']) && is_string($row['stage']) ? $row['stage'] : null;
            return [
                'reportId' => (string) $row['id'],
                'status' => $status,
                'progress' => (int) ($row['progress'] ?? 0),
                'stage' => $stage,
                'message' => self::messageForStage($stage, $status),
            ];
        }

        if ($status === 'failed') {
            return [
                'reportId' => (string) $row['id'],
                'status' => 'failed',
                'errorCode' => $row['error_code'] ?? 'INTERNAL_ERROR',
                'errorMessage' => $row['error_message'] ?? '分析失败',
                'createdAt' => $this->formatTimestamp($row['created_at'] ?? null),
            ];
        }

        $normalized = is_string($row['normalized_json'] ?? null)
            ? JsonHelper::decode($row['normalized_json'])
            : null;
        $ruleAnalysis = is_string($row['rule_analysis_json'] ?? null)
            ? JsonHelper::decode($row['rule_analysis_json'])
            : null;

        $analysis = is_array($row['analysis_result'] ?? null) ? $row['analysis_result'] : [];
        $aiResult = is_string($analysis['ai_result_json'] ?? null)
            ? JsonHelper::decode($analysis['ai_result_json'])
            : null;

        $markdownReport = isset($analysis['markdown_report']) && is_string($analysis['markdown_report'])
            ? MarkdownReportBuilder::normalizeMarkdownReport($analysis['markdown_report'])
            : '';

        if ($markdownReport === '' && is_array($ruleAnalysis)) {
            $markdownReport = (new MarkdownReportBuilder())->buildFallback(
                is_array($normalized) ? $normalized : [],
                $ruleAnalysis
            );
        }

        $diagnosis = is_array($ruleAnalysis['diagnosis'] ?? null) ? $ruleAnalysis['diagnosis'] : null;

        return [
            'reportId' => (string) $row['id'],
            'sparkCode' => (string) $row['spark_code'],
            'sparkUrl' => (string) $row['spark_url'],
            'reportType' => (string) ($row['report_type'] ?? 'unknown'),
            'status' => 'completed',
            'severity' => $analysis['severity'] ?? ($ruleAnalysis['severity'] ?? 'normal'),
            'summary' => $analysis['summary'] ?? ($ruleAnalysis['summary'] ?? ''),
            'markdownReport' => $markdownReport,
            'isFallback' => (bool) ($analysis['is_fallback'] ?? false),
            'createdAt' => $this->formatTimestamp($row['created_at'] ?? null),
            'completedAt' => $this->formatTimestamp($row['completed_at'] ?? null),
            'normalizedSummary' => $normalized,
            'ruleAnalysis' => $ruleAnalysis,
            'diagnosis' => $diagnosis,
            'aiResult' => is_array($aiResult) ? $aiResult : null,
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{total: int, page: int, pageSize: int, reports: list<array<string, mixed>>}
     */
    public function listAdminReports(array $query): array
    {
        $validStatuses = ['pending', 'processing', 'completed', 'failed'];
        $validSeverities = ['normal', 'low', 'medium', 'high', 'critical'];
        $validTypes = ['sampler', 'heap', 'health', 'unknown'];
        $validSorts = ['createdAt', 'completedAt', 'status', 'reportType', 'progress'];

        $filters = [];
        if (isset($query['status']) && $query['status'] !== '') {
            if (!in_array((string) $query['status'], $validStatuses, true)) {
                throw new AppException('INVALID_REPORT_QUERY', '无效的 status 筛选值');
            }
            $filters['status'] = (string) $query['status'];
        }
        if (isset($query['severity']) && $query['severity'] !== '') {
            if (!in_array((string) $query['severity'], $validSeverities, true)) {
                throw new AppException('INVALID_REPORT_QUERY', '无效的 severity 筛选值');
            }
            $filters['severity'] = (string) $query['severity'];
        }
        if (isset($query['reportType']) && $query['reportType'] !== '') {
            if (!in_array((string) $query['reportType'], $validTypes, true)) {
                throw new AppException('INVALID_REPORT_QUERY', '无效的 reportType 筛选值');
            }
            $filters['reportType'] = (string) $query['reportType'];
        }
        if (isset($query['sparkCode']) && $query['sparkCode'] !== '') {
            $filters['sparkCode'] = trim((string) $query['sparkCode']);
        }
        if (isset($query['createdFrom']) && $query['createdFrom'] !== '') {
            $filters['createdFrom'] = $this->normalizeDateFilter((string) $query['createdFrom'], 'createdFrom');
        }
        if (isset($query['createdTo']) && $query['createdTo'] !== '') {
            $filters['createdTo'] = $this->normalizeDateFilter((string) $query['createdTo'], 'createdTo');
        }

        if (isset($query['page'])) {
            $page = filter_var($query['page'], FILTER_VALIDATE_INT);
            if ($page === false || $page < 1) {
                throw new AppException('INVALID_REPORT_QUERY', 'page 必须为正整数');
            }
            $filters['page'] = $page;
        }
        if (isset($query['pageSize'])) {
            $pageSize = filter_var($query['pageSize'], FILTER_VALIDATE_INT);
            if ($pageSize === false || $pageSize < 1 || $pageSize > 100) {
                throw new AppException('INVALID_REPORT_QUERY', 'pageSize 必须在 1 到 100 之间');
            }
            $filters['pageSize'] = $pageSize;
        }
        if (isset($query['sortBy']) && $query['sortBy'] !== '') {
            if (!in_array((string) $query['sortBy'], $validSorts, true)) {
                throw new AppException('INVALID_REPORT_QUERY', '不支持的排序字段');
            }
            $filters['sortBy'] = (string) $query['sortBy'];
        }
        if (isset($query['sortOrder']) && $query['sortOrder'] !== '') {
            $order = strtolower((string) $query['sortOrder']);
            if ($order !== 'asc' && $order !== 'desc') {
                throw new AppException('INVALID_REPORT_QUERY', 'sortOrder 必须为 asc 或 desc');
            }
            $filters['sortOrder'] = $order;
        }

        $result = $this->repository->listReports($filters);
        $reports = [];
        foreach ($result['rows'] as $row) {
            $reports[] = [
                'id' => (string) $row['id'],
                'sparkCode' => (string) $row['spark_code'],
                'sparkUrl' => (string) $row['spark_url'],
                'reportType' => (string) ($row['report_type'] ?? 'unknown'),
                'status' => (string) $row['status'],
                'progress' => (int) ($row['progress'] ?? 0),
                'stage' => $row['stage'] ?? null,
                'platform' => $row['platform'] ?? null,
                'minecraftVersion' => $row['minecraft_version'] ?? null,
                'sparkVersion' => $row['spark_version'] ?? null,
                'serverBrand' => $row['server_brand'] ?? null,
                'durationSeconds' => isset($row['duration_seconds']) ? (int) $row['duration_seconds'] : null,
                'errorCode' => $row['error_code'] ?? null,
                'createdAt' => $this->formatTimestamp($row['created_at'] ?? null),
                'completedAt' => $this->formatTimestamp($row['completed_at'] ?? null),
                'analysisResult' => isset($row['ar_id']) && $row['ar_id'] !== null ? [
                    'severity' => $row['ar_severity'] ?? null,
                    'summary' => $row['ar_summary'] ?? null,
                    'isFallback' => (bool) ($row['ar_is_fallback'] ?? false),
                    'model' => $row['ar_model'] ?? null,
                    'inputTokens' => isset($row['ar_input_tokens']) ? (int) $row['ar_input_tokens'] : null,
                    'outputTokens' => isset($row['ar_output_tokens']) ? (int) $row['ar_output_tokens'] : null,
                ] : null,
            ];
        }

        return [
            'total' => $result['total'],
            'page' => $result['page'],
            'pageSize' => $result['pageSize'],
            'reports' => $reports,
        ];
    }

    /**
     * @return array{report: array<string, mixed>}
     */
    public function getAdminDetail(string $reportId): array
    {
        if (!Uuid::isValid($reportId)) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }

        $row = $this->repository->findByIdWithAnalysis($reportId);
        if ($row === null) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }

        $analysis = is_array($row['analysis_result'] ?? null) ? $row['analysis_result'] : null;

        return [
            'report' => [
                'id' => (string) $row['id'],
                'sparkCode' => (string) $row['spark_code'],
                'sparkUrl' => (string) $row['spark_url'],
                'reportType' => (string) ($row['report_type'] ?? 'unknown'),
                'status' => (string) $row['status'],
                'progress' => (int) ($row['progress'] ?? 0),
                'stage' => $row['stage'] ?? null,
                'platform' => $row['platform'] ?? null,
                'minecraftVersion' => $row['minecraft_version'] ?? null,
                'sparkVersion' => $row['spark_version'] ?? null,
                'serverBrand' => $row['server_brand'] ?? null,
                'durationSeconds' => isset($row['duration_seconds']) ? (int) $row['duration_seconds'] : null,
                'errorCode' => $row['error_code'] ?? null,
                'errorMessage' => $row['error_message'] ?? null,
                'errorDetailJson' => is_string($row['error_detail_json'] ?? null)
                    ? JsonHelper::decode($row['error_detail_json'])
                    : null,
                'clientIpHash' => (string) ($row['client_ip_hash'] ?? ''),
                'startedAt' => $this->formatTimestamp($row['started_at'] ?? null),
                'completedAt' => $this->formatTimestamp($row['completed_at'] ?? null),
                'createdAt' => $this->formatTimestamp($row['created_at'] ?? null),
                'expiresAt' => $this->formatTimestamp($row['expires_at'] ?? null),
                'rawMetadataJson' => is_string($row['raw_metadata_json'] ?? null)
                    ? JsonHelper::decode($row['raw_metadata_json'])
                    : null,
                'normalizedJson' => is_string($row['normalized_json'] ?? null)
                    ? JsonHelper::decode($row['normalized_json'])
                    : null,
                'ruleAnalysisJson' => is_string($row['rule_analysis_json'] ?? null)
                    ? JsonHelper::decode($row['rule_analysis_json'])
                    : null,
                'analysisResult' => $analysis !== null ? [
                    'severity' => $analysis['severity'] ?? null,
                    'summary' => $analysis['summary'] ?? null,
                    'aiResultJson' => is_string($analysis['ai_result_json'] ?? null)
                        ? JsonHelper::decode($analysis['ai_result_json'])
                        : null,
                    'markdownReport' => $analysis['markdown_report'] ?? null,
                    'isFallback' => (bool) ($analysis['is_fallback'] ?? false),
                    'model' => $analysis['model'] ?? null,
                    'promptTemplateId' => $analysis['prompt_template_id'] ?? null,
                    'promptVersion' => isset($analysis['prompt_version']) ? (int) $analysis['prompt_version'] : null,
                    'inputTokens' => isset($analysis['input_tokens']) ? (int) $analysis['input_tokens'] : null,
                    'outputTokens' => isset($analysis['output_tokens']) ? (int) $analysis['output_tokens'] : null,
                ] : null,
            ],
        ];
    }

    public function deleteReport(string $reportId): void
    {
        if (!Uuid::isValid($reportId)) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }

        if (!$this->repository->deleteById($reportId)) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在');
        }
    }

    /**
     * @return array{matched: int, deleted: int, matchedAnalysisResults: int, deletedAnalysisResults: int, dryRun: bool}
     */
    public function cleanupReports(int $olderThanDays = 30, bool $dryRun = true): array
    {
        if ($olderThanDays < 0 || $olderThanDays > 3650) {
            throw new AppException('INVALID_REPORT_QUERY', 'olderThanDays 必须在 0 到 3650 之间');
        }

        return $this->repository->cleanup($olderThanDays, $dryRun);
    }

    public static function messageForStage(?string $stage, string $status): string
    {
        if ($stage !== null && isset(self::STAGE_MESSAGES[$stage])) {
            return self::STAGE_MESSAGES[$stage];
        }
        return match ($status) {
            'pending' => self::STAGE_MESSAGES['queued'],
            'completed' => self::STAGE_MESSAGES['completed'],
            'failed' => self::STAGE_MESSAGES['failed'],
            default => '正在处理分析任务',
        };
    }

    private function normalizeDateFilter(string $value, string $field): string
    {
        $ts = strtotime($value);
        if ($ts === false) {
            throw new AppException('INVALID_REPORT_QUERY', "无效的日期格式: {$field}");
        }
        return gmdate('Y-m-d H:i:s', $ts);
    }

    private function formatTimestamp(mixed $ts): ?string
    {
        if (!is_string($ts) || trim($ts) === '') {
            return null;
        }
        if (str_contains($ts, 'T')) {
            return $ts;
        }
        $unix = strtotime($ts . ' UTC');
        return $unix !== false ? gmdate('Y-m-d\TH:i:s.000\Z', $unix) : $ts;
    }
}
