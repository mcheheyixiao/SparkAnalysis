<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\AppException;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\SseStream;
use App\Http\Middleware\RateLimitMiddleware;
use App\Services\Admin\LogService;
use App\Services\Admin\SettingsService;
use App\Services\Pipeline\AnalysisPipeline;
use App\Services\Report\ReportComparisonService;
use App\Services\Report\ReportRepository;
use App\Services\Report\ReportService;
use App\Services\Spark\UrlParser;
use App\Support\Uuid;
use PDO;
use Throwable;

final class PublicApiController
{
    private const MAX_ANALYZE_BODY_BYTES = 1024;
    private const SSE_POLL_INTERVAL_US = 500000;
    private const SSE_HEARTBEAT_SECONDS = 15;

    private ?Database $db;
    private ?ReportRepository $repository;
    private ?ReportService $reportService;
    private ?ReportComparisonService $comparisonService;
    private ?SettingsService $settings;
    private ?RateLimitMiddleware $rateLimiter;
    private ?AnalysisPipeline $pipeline;
    /** @var callable(): SseStream */
    private $sseFactory;
    private int $maxPollSeconds;

    /**
     * @param (callable(): SseStream)|null $sseFactory
     */
    public function __construct(
        ?Database $db = null,
        ?ReportRepository $repository = null,
        ?ReportService $reportService = null,
        ?ReportComparisonService $comparisonService = null,
        ?SettingsService $settings = null,
        ?RateLimitMiddleware $rateLimiter = null,
        ?AnalysisPipeline $pipeline = null,
        ?callable $sseFactory = null,
        int $maxPollSeconds = 180
    ) {
        $this->db = $db;
        $this->settings = $settings;
        $this->repository = $repository;
        $this->reportService = $reportService;
        $this->comparisonService = $comparisonService;
        $this->rateLimiter = $rateLimiter;
        $this->pipeline = $pipeline;
        $this->sseFactory = $sseFactory ?? static fn (): SseStream => new SseStream();
        $this->maxPollSeconds = max(1, $maxPollSeconds);
    }

    private function db(): Database
    {
        return $this->db ??= Database::getInstance();
    }

    private function settings(): SettingsService
    {
        return $this->settings ??= new SettingsService($this->db());
    }

    private function repository(): ReportRepository
    {
        return $this->repository ??= new ReportRepository($this->db());
    }

    private function reportService(): ReportService
    {
        return $this->reportService ??= new ReportService($this->repository(), $this->settings());
    }

    private function comparisonService(): ReportComparisonService
    {
        return $this->comparisonService ??= new ReportComparisonService($this->repository());
    }

    private function rateLimiter(): RateLimitMiddleware
    {
        return $this->rateLimiter ??= new RateLimitMiddleware($this->db(), $this->settings());
    }

    private function pipeline(): AnalysisPipeline
    {
        return $this->pipeline ??= new AnalysisPipeline($this->db(), $this->repository(), $this->settings());
    }

    public function analyze(Request $request): Response
    {
        if (strlen($request->rawBody()) > self::MAX_ANALYZE_BODY_BYTES) {
            throw new AppException('PAYLOAD_TOO_LARGE', '请求体不能超过 1KB', $request->requestId());
        }

        $body = $request->json(self::MAX_ANALYZE_BODY_BYTES);
        $url = isset($body['url']) && is_string($body['url']) ? trim($body['url']) : '';
        if ($url === '') {
            throw new AppException('INVALID_SPARK_URL', '请提供有效的 spark 报告链接', $request->requestId());
        }

        $ipHash = Crypto::hashIp($request->clientIp());
        $this->rateLimiter()->checkPerMinute($ipHash);

        $parsed = UrlParser::parse($url);
        $reuseEnabled = $this->settings()->getBool('reuseCompletedReport', true);
        $reuseTtl = $this->settings()->getInt('reuseReportTtlSeconds', 3600);

        if ($reuseEnabled && $reuseTtl > 0) {
            $reusable = $this->repository()->findReusableCompleted($parsed['code'], $reuseTtl);
            if ($reusable !== null) {
                return Response::success([
                    'reportId' => (string) $reusable['id'],
                    'status' => (string) $reusable['status'],
                    'sparkCode' => $parsed['code'],
                    'reused' => true,
                    'reuseReason' => 'cached_within_ttl',
                ], 201);
            }
        }

        $this->rateLimiter()->checkPerDay($ipHash);
        $result = $this->reportService()->submitAnalysis($url, $ipHash);

        return Response::success($result, 201);
    }

    public function stream(Request $request): Response
    {
        $reportId = (string) $request->param('id', '');
        if (!Uuid::isValid($reportId)) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在', $request->requestId());
        }

        $row = $this->repository()->findById($reportId);
        if ($row === null) {
            throw new AppException('REPORT_NOT_FOUND', '报告不存在', $request->requestId());
        }

        $sse = ($this->sseFactory)();
        $sse->begin();

        $status = (string) ($row['status'] ?? '');
        if ($status === 'completed') {
            $this->emitCompleted($sse, $reportId);
            return Response::streamed();
        }
        if ($status === 'failed') {
            $this->emitFailed($sse, $reportId, $row);
            return Response::streamed();
        }

        $lockName = 'spark_report_' . $reportId;
        $driver = (string) $this->db()->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        $useMysqlLock = $driver === 'mysql';
        $hasMysqlLock = $useMysqlLock ? $this->db()->acquireLock($lockName, 0) : false;

        if ($hasMysqlLock || (!$useMysqlLock && $this->repository()->acquireForProcessing($reportId))) {
            try {
                $latest = $this->repository()->findById($reportId);
                $latestStatus = (string) ($latest['status'] ?? '');
                if ($latestStatus === 'completed') {
                    $this->emitCompleted($sse, $reportId);
                    return Response::streamed();
                }
                if ($latestStatus === 'failed') {
                    $this->emitFailed($sse, $reportId, $latest ?? $row);
                    return Response::streamed();
                }

                $canProcess = !$useMysqlLock || $this->repository()->acquireForProcessing($reportId);
                if ($canProcess) {
                    $this->pipeline()->execute(
                        $reportId,
                        (string) $row['spark_code'],
                        static function (string $stage, int $progress, string $message) use ($sse, $reportId): void {
                            if ($stage === 'completed') {
                                return;
                            }
                            $sse->event('progress', [
                                'reportId' => $reportId,
                                'status' => 'processing',
                                'stage' => $stage,
                                'progress' => $progress,
                                'message' => $message,
                            ]);
                        }
                    );
                    $this->emitCompleted($sse, $reportId);
                    return Response::streamed();
                }
            } catch (Throwable $e) {
                $errorCode = $e instanceof AppException ? $e->errorCode : 'INTERNAL_ERROR';
                $sse->event('error', [
                    'reportId' => $reportId,
                    'status' => 'failed',
                    'errorCode' => $errorCode,
                    'errorMessage' => LogService::sanitizeText($e->getMessage()),
                ]);
                return Response::streamed();
            } finally {
                if ($hasMysqlLock) {
                    $this->db()->releaseLock($lockName);
                }
            }
        }

        $this->pollAndStream($sse, $reportId);
        return Response::streamed();
    }

    public function status(Request $request): Response
    {
        $reportId = (string) $request->param('id', '');
        return Response::success($this->reportService()->getStatus($reportId));
    }

    public function detail(Request $request): Response
    {
        $reportId = (string) $request->param('id', '');
        return Response::success($this->reportService()->getPublicDetail($reportId));
    }

    public function markdown(Request $request): Response
    {
        $reportId = (string) $request->param('id', '');
        $detail = $this->reportService()->getPublicDetail($reportId);

        if (($detail['status'] ?? '') !== 'completed') {
            throw new AppException('INVALID_REPORT_QUERY', '报告尚未完成，暂无法导出 Markdown', $request->requestId());
        }

        $markdown = (string) ($detail['markdownReport'] ?? '');
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($detail['sparkCode'] ?? '')) ?: $reportId;
        $filename = "spark-analysis-{$safeCode}.md";

        return new Response($markdown, 200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store',
        ]);
    }

    public function compare(Request $request): Response
    {
        $before = trim((string) $request->query('before', ''));
        $after = trim((string) $request->query('after', ''));

        if (!Uuid::isValid($before) || !Uuid::isValid($after) || $before === $after) {
            throw new AppException('INVALID_REPORT_QUERY', 'before 与 after 必须为两个不同的有效报告 UUID', $request->requestId());
        }

        return Response::success($this->comparisonService()->compare($before, $after));
    }

    private function pollAndStream(SseStream $sse, string $reportId): void
    {
        $lastStage = null;
        $lastProgress = -1;
        $startedAt = time();
        $lastHeartbeatAt = $startedAt;

        while (!$sse->isAborted() && (time() - $startedAt) < $this->maxPollSeconds) {
            $current = $this->repository()->findById($reportId);
            if ($current === null) {
                $sse->event('error', [
                    'reportId' => $reportId,
                    'status' => 'failed',
                    'errorCode' => 'REPORT_NOT_FOUND',
                    'errorMessage' => '报告不存在',
                ]);
                return;
            }

            $status = (string) ($current['status'] ?? '');
            $stage = isset($current['stage']) && is_string($current['stage']) ? $current['stage'] : null;
            $progress = (int) ($current['progress'] ?? 0);

            if ($status === 'completed') {
                $this->emitCompleted($sse, $reportId);
                return;
            }
            if ($status === 'failed') {
                $this->emitFailed($sse, $reportId, $current);
                return;
            }

            if ($stage !== $lastStage || $progress !== $lastProgress) {
                $sse->event('progress', [
                    'reportId' => $reportId,
                    'status' => $status,
                    'stage' => $stage,
                    'progress' => $progress,
                    'message' => ReportService::messageForStage($stage, $status),
                ]);
                $lastStage = $stage;
                $lastProgress = $progress;
                $lastHeartbeatAt = time();
            } elseif ((time() - $lastHeartbeatAt) >= self::SSE_HEARTBEAT_SECONDS) {
                $sse->heartbeat('ping');
                $lastHeartbeatAt = time();
            }

            usleep(self::SSE_POLL_INTERVAL_US);
        }
    }

    private function emitCompleted(SseStream $sse, string $reportId): void
    {
        $sse->event('completed', [
            'reportId' => $reportId,
            'status' => 'completed',
            'stage' => 'completed',
            'progress' => 100,
            'message' => ReportService::messageForStage('completed', 'completed'),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function emitFailed(SseStream $sse, string $reportId, array $row): void
    {
        $sse->event('error', [
            'reportId' => $reportId,
            'status' => 'failed',
            'errorCode' => (string) ($row['error_code'] ?? 'INTERNAL_ERROR'),
            'errorMessage' => (string) ($row['error_message'] ?? '分析失败'),
        ]);
    }
}
