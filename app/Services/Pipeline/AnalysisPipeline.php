<?php

declare(strict_types=1);

namespace App\Services\Pipeline;

use App\Core\AppException;
use App\Core\Database;
use App\Services\Admin\LogService;
use App\Services\Admin\SettingsService;
use App\Services\Ai\AiAnalysisService;
use App\Services\Report\ReportRepository;
use App\Services\Report\ReportService;
use App\Services\Spark\SparkFetcher;
use App\Services\Spark\SparkNormalizer;
use App\Services\Spark\SparkRuleAnalyzer;
use Throwable;

final class AnalysisPipeline
{
    private Database $db;
    private ReportRepository $repository;
    private SettingsService $settings;
    private ?SparkFetcher $fetcher;
    private SparkNormalizer $normalizer;
    private SparkRuleAnalyzer $ruleAnalyzer;
    private AiAnalysisService $aiService;
    private LogService $logs;

    public function __construct(
        ?Database $db = null,
        ?ReportRepository $repository = null,
        ?SettingsService $settings = null,
        ?SparkFetcher $fetcher = null,
        ?SparkNormalizer $normalizer = null,
        ?SparkRuleAnalyzer $ruleAnalyzer = null,
        ?AiAnalysisService $aiService = null,
        ?LogService $logs = null
    ) {
        $this->db = $db ?? Database::getInstance();
        $this->repository = $repository ?? new ReportRepository($this->db);
        $this->settings = $settings ?? new SettingsService($this->db);
        $this->fetcher = $fetcher;
        $this->normalizer = $normalizer ?? new SparkNormalizer();
        $this->ruleAnalyzer = $ruleAnalyzer ?? new SparkRuleAnalyzer();
        $this->aiService = $aiService ?? new AiAnalysisService($this->db, null, null, null, null, $this->settings);
        $this->logs = $logs ?? new LogService($this->db);
    }

    /**
     * @param (callable(string, int, string): void)|null $onProgress
     * @return array<string, mixed>
     */
    public function execute(string $reportId, string $sparkCode, ?callable $onProgress = null): array
    {
        $emit = function (string $stage, int $progress, ?string $customMessage = null) use ($reportId, $onProgress): void {
            $message = $customMessage ?? ReportService::messageForStage($stage, 'processing');
            if ($stage !== 'completed') {
                $this->repository->updateProgress($reportId, $progress, $stage);
            }
            if ($onProgress !== null) {
                $onProgress($stage, $progress, $message);
            }
        };

        try {
            $saveRaw = $this->settings->getBool('saveRawSparkData', false);
            $saveNormalized = $this->settings->getBool('saveNormalizedSummary', true);
            $saveAiResult = $this->settings->getBool('saveAiResult', true);
            $fetchTimeoutMs = $this->settings->getInt('sparkFetchTimeoutMs', 10000);
            $rawMaxBytes = $this->settings->getInt('sparkRawMaxBytes', 5242880);
            $fullMaxBytes = $this->settings->getInt('sparkFullMaxBytes', 31457280);

            $fetcher = $this->fetcher ?? new SparkFetcher(null, $fetchTimeoutMs, $rawMaxBytes, $fullMaxBytes);

            // 1. 拉取 spark 数据
            $emit('fetching_spark', 15);
            $rawData = $fetcher->fetchRawMetadata($sparkCode);
            $reportType = SparkFetcher::detectReportType($rawData);
            $fullFetchFailed = false;
            $fullFailReason = null;

            if (SparkFetcher::shouldFetchFull($reportType)) {
                try {
                    $fullData = $fetcher->fetchFullData($sparkCode);
                    $rawData = $fetcher->mergeRawAndFull($rawData, $fullData);
                    $detectedAfterMerge = SparkFetcher::detectReportType($rawData);
                    if ($detectedAfterMerge !== 'unknown') {
                        $reportType = $detectedAfterMerge;
                    }
                } catch (Throwable $e) {
                    $fullFetchFailed = true;
                    $fullFailReason = LogService::sanitizeText($e->getMessage());
                    $this->logs->write('warn', 'pipeline', '拉取 spark full=true 数据失败，已降级继续分析: ' . $fullFailReason, [
                        'reportId' => $reportId,
                        'sparkCode' => $sparkCode,
                    ]);
                }
            }

            $serverSummary = SparkFetcher::extractServerSummary($rawData);

            // 2. 标准化数据结构
            $emit('normalizing', 30);
            $normalized = $this->normalizer->normalize($sparkCode, $rawData, $reportType);
            if ($fullFetchFailed) {
                $normalized['fullFetchFailed'] = true;
                $normalized['fullFailReason'] = $fullFailReason;
                $limitations = is_array($normalized['limitations'] ?? null) ? $normalized['limitations'] : [];
                $limitations[] = '完整采样数据（full=true）拉取失败，本次仅基于基础元数据与摘要分析：' . (string) $fullFailReason;
                $normalized['limitations'] = array_values(array_unique($limitations));
            }

            // 3. 规则引擎预分析
            $emit('rule_analyzing', 45);
            $ruleAnalysis = $this->ruleAnalyzer->analyze($normalized);

            // 4. 构建 AI Prompt 上下文
            $emit('building_prompt', 60);
            $builtPrompt = $this->aiService->buildPrompt($normalized, $ruleAnalysis, [
                'reportId' => $reportId,
                'sparkCode' => $sparkCode,
                'sparkUrl' => 'https://spark.lucko.me/' . $sparkCode,
                'debugInfo' => $fullFetchFailed ? [
                    'fullFetchFailed' => true,
                    'fullFailReason' => $fullFailReason,
                ] : null,
            ]);

            // 5. 调用 AI 诊断与反幻觉校验（异常时自动降级为纯规则兜底）
            $emit('calling_ai', 80);
            $aiOutcome = $this->aiService->analyze($normalized, $ruleAnalysis, [
                'reportId' => $reportId,
                'sparkCode' => $sparkCode,
                'sparkUrl' => 'https://spark.lucko.me/' . $sparkCode,
                'builtPrompt' => $builtPrompt,
            ]);

            // 6. 落库保存结果
            $emit('saving_result', 95);
            $this->repository->saveAnalysisResult($reportId, [
                'severity' => $aiOutcome['severity'],
                'summary' => $aiOutcome['summary'],
                'aiResultJson' => $saveAiResult ? $aiOutcome['aiResult'] : null,
                'markdownReport' => $aiOutcome['markdownReport'],
                'isFallback' => $aiOutcome['isFallback'],
                'model' => $aiOutcome['model'],
                'promptTemplateId' => $aiOutcome['promptTemplateId'],
                'promptVersion' => $aiOutcome['promptVersion'],
                'inputTokens' => $aiOutcome['inputTokens'],
                'outputTokens' => $aiOutcome['outputTokens'],
            ]);

            $this->repository->markCompleted($reportId, [
                'reportType' => (string) ($normalized['reportType'] ?? $reportType),
                'platform' => $serverSummary['platform'],
                'minecraftVersion' => $serverSummary['minecraftVersion'],
                'sparkVersion' => $serverSummary['sparkVersion'],
                'serverBrand' => $serverSummary['serverBrand'],
                'durationSeconds' => $serverSummary['durationSeconds'],
                'rawMetadataJson' => $saveRaw ? $rawData : null,
                'normalizedJson' => $saveNormalized ? $normalized : null,
                'ruleAnalysisJson' => $ruleAnalysis,
            ]);

            $emit('completed', 100, ReportService::messageForStage('completed', 'completed'));

            return [
                'reportId' => $reportId,
                'sparkCode' => $sparkCode,
                'reportType' => (string) ($normalized['reportType'] ?? $reportType),
                'severity' => $aiOutcome['severity'],
                'summary' => $aiOutcome['summary'],
                'isFallback' => $aiOutcome['isFallback'],
                'fullFetchFailed' => $fullFetchFailed,
                'fullFailReason' => $fullFailReason,
            ];
        } catch (Throwable $e) {
            $errorCode = $e instanceof AppException ? $e->errorCode : 'INTERNAL_ERROR';
            $errorMessage = LogService::sanitizeText($e->getMessage());
            $this->repository->markFailed($reportId, $errorCode, $errorMessage, [
                'exception' => $e::class,
                'sparkCode' => $sparkCode,
            ]);
            $this->logs->write('error', 'pipeline', "分析任务失败 [{$errorCode}]: {$errorMessage}", [
                'reportId' => $reportId,
                'sparkCode' => $sparkCode,
                'exception' => $e::class,
            ]);
            throw $e;
        }
    }
}
