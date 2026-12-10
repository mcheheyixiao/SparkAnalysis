<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\AppException;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Http\Middleware\AdminAuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Services\Admin\AdminAuthService;
use App\Services\Admin\AuditLogService;
use App\Services\Admin\LogService;
use App\Services\Admin\PromptService;
use App\Services\Admin\SettingsService;
use App\Services\Ai\AiProviderFactory;
use App\Services\Ai\AiProviderInterface;
use App\Services\Ai\OpenAiCompatibleProvider;
use App\Services\Report\ReportRepository;
use App\Services\Report\ReportService;
use App\Support\Uuid;
use Throwable;

final class AdminApiController
{
    private Database $db;
    private AdminAuthService $authService;
    private ReportRepository $reportRepo;
    private ReportService $reportService;
    private SettingsService $settings;
    private PromptService $prompts;
    private LogService $logs;
    private AuditLogService $auditLogs;
    /** @var callable */
    private $aiProviderFactory;

    /**
     * @param (callable(string, string, string, int, string=): AiProviderInterface)|null $aiProviderFactory
     */
    public function __construct(
        ?Database $db = null,
        ?AdminAuthService $authService = null,
        ?ReportRepository $reportRepo = null,
        ?ReportService $reportService = null,
        ?SettingsService $settings = null,
        ?PromptService $prompts = null,
        ?LogService $logs = null,
        ?AuditLogService $auditLogs = null,
        ?callable $aiProviderFactory = null
    ) {
        $this->db = $db ?? Database::getInstance();
        $this->logs = $logs ?? new LogService($this->db);
        $this->auditLogs = $auditLogs ?? new AuditLogService($this->db);
        $this->authService = $authService ?? new AdminAuthService($this->db, $this->logs, $this->auditLogs);
        $this->settings = $settings ?? new SettingsService($this->db);
        $this->reportRepo = $reportRepo ?? new ReportRepository($this->db);
        $this->reportService = $reportService ?? new ReportService($this->reportRepo, $this->settings);
        $this->prompts = $prompts ?? new PromptService($this->db);
        $this->aiProviderFactory = $aiProviderFactory ?? static function (
            string $baseUrl,
            string $apiKey,
            string $model,
            int $timeoutMs,
            string $provider = 'deepseek'
        ): AiProviderInterface {
            return AiProviderFactory::create($provider, $baseUrl, $apiKey, $model, $timeoutMs);
        };
    }

    public function login(Request $request): Response
    {
        $body = $request->json();
        $username = isset($body['username']) && is_string($body['username']) ? $body['username'] : '';
        $password = isset($body['password']) && is_string($body['password']) ? $body['password'] : '';

        $result = $this->authService->login($username, $password, $request->clientIp());
        $isHttps = strtolower((string) ($request->header('x-forwarded-proto') ?? '')) === 'https'
            || strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on';
        $expires = time() + 7 * 86400;

        return Response::success($result)
            ->withCookie(AdminAuthMiddleware::COOKIE_NAME, $result['token'], $expires, '/', true, $isHttps, 'Lax')
            ->withCookie(CsrfMiddleware::COOKIE_NAME, $result['csrfToken'], $expires, '/', false, $isHttps, 'Lax');
    }

    public function logout(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $result = $this->authService->logout($admin['id'], $admin['username']);
        $isHttps = strtolower((string) ($request->header('x-forwarded-proto') ?? '')) === 'https'
            || strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on';

        return Response::success($result)
            ->withoutCookie(AdminAuthMiddleware::COOKIE_NAME, '/', true, $isHttps)
            ->withoutCookie(CsrfMiddleware::COOKIE_NAME, '/', false, $isHttps);
    }

    public function me(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        return Response::success($this->authService->getMe($admin['id']));
    }

    public function changePassword(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $body = $request->json();

        $currentPassword = isset($body['currentPassword']) && is_string($body['currentPassword']) ? $body['currentPassword'] : '';
        $newPassword = isset($body['newPassword']) && is_string($body['newPassword']) ? $body['newPassword'] : '';
        $confirmPassword = isset($body['confirmPassword']) && is_string($body['confirmPassword']) ? $body['confirmPassword'] : '';

        return Response::success(
            $this->authService->changePassword($admin['id'], $currentPassword, $newPassword, $confirmPassword)
        );
    }

    public function dashboard(Request $request): Response
    {
        $this->requireAdminUser($request);

        $todayStart = gmdate('Y-m-d 00:00:00');
        $todayReports = (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM spark_reports WHERE created_at >= ?',
            [$todayStart]
        );
        $totalReports = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM spark_reports');
        $statusCounts = $this->reportRepo->countByStatus();

        $severityRows = $this->db->fetchAll(
            'SELECT severity, COUNT(*) AS cnt FROM analysis_results WHERE severity IS NOT NULL GROUP BY severity'
        );
        $severityCounts = [
            'normal' => 0,
            'low' => 0,
            'medium' => 0,
            'high' => 0,
            'critical' => 0,
        ];
        foreach ($severityRows as $row) {
            $sev = (string) ($row['severity'] ?? '');
            if (isset($severityCounts[$sev])) {
                $severityCounts[$sev] = (int) $row['cnt'];
            }
        }

        $recentReports = $this->reportService->listAdminReports(['page' => 1, 'pageSize' => 10])['reports'];
        $recentLogs = $this->logs->query(['page' => 1, 'pageSize' => 10])['logs'];

        return Response::success([
            'todayReports' => $todayReports,
            'totalReports' => $totalReports,
            'statusCounts' => $statusCounts,
            'severityCounts' => $severityCounts,
            'recentReports' => $recentReports,
            'recentLogs' => $recentLogs,
            'environment' => [
                'phpVersion' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'extensions' => [
                    'pdo_mysql' => extension_loaded('pdo_mysql'),
                    'curl' => extension_loaded('curl'),
                    'openssl' => extension_loaded('openssl'),
                    'mbstring' => extension_loaded('mbstring'),
                    'json' => extension_loaded('json'),
                ],
                'memoryLimit' => (string) ini_get('memory_limit'),
                'maxExecutionTime' => (int) ini_get('max_execution_time'),
                'databaseOk' => $this->db->ping(),
            ],
        ]);
    }

    public function listReports(Request $request): Response
    {
        $this->requireAdminUser($request);
        return Response::success($this->reportService->listAdminReports($request->query()));
    }

    public function getReport(Request $request): Response
    {
        $this->requireAdminUser($request);
        $reportId = (string) $request->param('id', '');
        return Response::success($this->reportService->getAdminDetail($reportId));
    }

    public function deleteReport(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $reportId = (string) $request->param('id', '');

        $this->reportService->deleteReport($reportId);
        $this->auditLogs->record($admin['id'], 'delete_report', 'spark_report', $reportId);

        return Response::success(['deleted' => true, 'id' => $reportId]);
    }

    public function cleanupReports(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $body = $request->json();

        Validator::assertAllowedKeys($body, ['olderThanDays', 'dryRun'], 'INVALID_REPORT_QUERY');

        if (array_key_exists('olderThanDays', $body) && !is_int($body['olderThanDays'])) {
            throw new AppException('INVALID_REPORT_QUERY', 'olderThanDays 必须为整数', $request->requestId());
        }
        if (array_key_exists('dryRun', $body) && !is_bool($body['dryRun'])) {
            throw new AppException('INVALID_REPORT_QUERY', 'dryRun 必须为布尔值', $request->requestId());
        }

        $olderThanDays = $body['olderThanDays'] ?? $this->settings->getInt('autoCleanupDays', 30);
        $dryRun = $body['dryRun'] ?? true;

        $result = $this->reportService->cleanupReports($olderThanDays, $dryRun);
        if (!$dryRun) {
            $this->auditLogs->record($admin['id'], 'cleanup_reports', 'spark_report', null, $result);
        }

        return Response::success($result);
    }

    public function getAiSettings(Request $request): Response
    {
        $this->requireAdminUser($request);
        $row = $this->db->fetchOne('SELECT * FROM ai_settings ORDER BY updated_at DESC LIMIT 1');

        return Response::success($this->formatAiSettings($row));
    }

    public function updateAiSettings(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $body = $request->json();

        $allowed = ['provider', 'baseUrl', 'apiKey', 'model', 'temperature', 'maxTokens', 'timeoutMs', 'enabled'];
        Validator::assertAllowedKeys($body, $allowed, 'INVALID_ADMIN_INPUT');

        $existing = $this->db->fetchOne('SELECT * FROM ai_settings ORDER BY updated_at DESC LIMIT 1');

        $provider = array_key_exists('provider', $body)
            ? trim((string) $body['provider'])
            : (string) ($existing['provider'] ?? 'deepseek');
        $baseUrl = array_key_exists('baseUrl', $body)
            ? trim((string) $body['baseUrl'])
            : (string) ($existing['base_url'] ?? 'https://api.deepseek.com');
        $model = array_key_exists('model', $body)
            ? trim((string) $body['model'])
            : (string) ($existing['model'] ?? 'deepseek-v4-pro');
        $temperature = array_key_exists('temperature', $body)
            ? $body['temperature']
            : (float) ($existing['temperature'] ?? 0.30);
        $maxTokens = array_key_exists('maxTokens', $body)
            ? $body['maxTokens']
            : (int) ($existing['max_tokens'] ?? 6144);
        $timeoutMs = array_key_exists('timeoutMs', $body)
            ? $body['timeoutMs']
            : (int) ($existing['timeout_ms'] ?? 90000);
        $enabled = array_key_exists('enabled', $body)
            ? $body['enabled']
            : ((int) ($existing['enabled'] ?? 0) === 1);

        if ($provider === '' || mb_strlen($provider) > 32) {
            throw new AppException('INVALID_ADMIN_INPUT', 'provider 长度必须在 1 到 32 之间', $request->requestId());
        }
        AiProviderFactory::validateBaseUrl($provider, $baseUrl, $model);
        if (mb_strlen($baseUrl) > 512) {
            throw new AppException('INVALID_ADMIN_INPUT', 'baseUrl 长度不能超过 512', $request->requestId());
        }
        if ($model === '' || mb_strlen($model) > 128) {
            throw new AppException('INVALID_ADMIN_INPUT', 'model 长度必须在 1 到 128 之间', $request->requestId());
        }
        if ((!is_int($temperature) && !is_float($temperature)) || $temperature < 0.0 || $temperature > 2.0) {
            throw new AppException('INVALID_ADMIN_INPUT', 'temperature 必须在 0 到 2 之间', $request->requestId());
        }
        if (!is_int($maxTokens) || $maxTokens < 128 || $maxTokens > 128000) {
            throw new AppException('INVALID_ADMIN_INPUT', 'maxTokens 必须在 128 到 128000 之间', $request->requestId());
        }
        if (!is_int($timeoutMs) || $timeoutMs < 5000 || $timeoutMs > 180000) {
            throw new AppException('INVALID_ADMIN_INPUT', 'timeoutMs 必须在 5000 到 180000 之间', $request->requestId());
        }
        if (!is_bool($enabled)) {
            throw new AppException('INVALID_ADMIN_INPUT', 'enabled 必须为布尔值', $request->requestId());
        }

        $apiKeyEncrypted = (string) ($existing['api_key_encrypted'] ?? '');
        $apiKeyUpdated = false;
        if (array_key_exists('apiKey', $body)) {
            if (!is_string($body['apiKey'])) {
                throw new AppException('INVALID_ADMIN_INPUT', 'apiKey 必须为字符串', $request->requestId());
            }
            $newKey = trim($body['apiKey']);
            if ($newKey !== '') {
                $apiKeyEncrypted = Crypto::encryptApiKey($newKey);
                $apiKeyUpdated = true;
            }
        }

        if ($enabled && $apiKeyEncrypted === '') {
            throw new AppException('INVALID_ADMIN_INPUT', '启用 AI 服务前必须配置 API Key', $request->requestId());
        }

        $now = gmdate('Y-m-d H:i:s');
        if ($existing !== null) {
            $id = (string) $existing['id'];
            $this->db->execute(
                'UPDATE ai_settings
                 SET provider = ?, base_url = ?, api_key_encrypted = ?, model = ?, temperature = ?, max_tokens = ?, timeout_ms = ?, enabled = ?, updated_at = ?
                 WHERE id = ?',
                [
                    $provider,
                    $baseUrl,
                    $apiKeyEncrypted,
                    $model,
                    round((float) $temperature, 2),
                    $maxTokens,
                    $timeoutMs,
                    $enabled ? 1 : 0,
                    $now,
                    $id,
                ]
            );
        } else {
            $id = Uuid::v4();
            $this->db->execute(
                'INSERT INTO ai_settings (id, provider, base_url, api_key_encrypted, model, temperature, max_tokens, timeout_ms, enabled, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $id,
                    $provider,
                    $baseUrl,
                    $apiKeyEncrypted,
                    $model,
                    round((float) $temperature, 2),
                    $maxTokens,
                    $timeoutMs,
                    $enabled ? 1 : 0,
                    $now,
                    $now,
                ]
            );
        }

        $this->auditLogs->record($admin['id'], 'update_ai_settings', 'ai_settings', $id, [
            'provider' => $provider,
            'baseUrl' => $baseUrl,
            'model' => $model,
            'temperature' => round((float) $temperature, 2),
            'maxTokens' => $maxTokens,
            'timeoutMs' => $timeoutMs,
            'enabled' => $enabled,
            'apiKeyUpdated' => $apiKeyUpdated,
        ]);

        $updated = $this->db->fetchOne('SELECT * FROM ai_settings WHERE id = ? LIMIT 1', [$id]);
        return Response::success($this->formatAiSettings($updated));
    }

    public function testAiSettings(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $body = $request->json();
        Validator::assertAllowedKeys($body, ['provider', 'baseUrl', 'apiKey', 'model', 'timeoutMs'], 'INVALID_ADMIN_INPUT');

        $stored = $this->db->fetchOne('SELECT * FROM ai_settings ORDER BY updated_at DESC LIMIT 1');

        $providerName = isset($body['provider']) && is_string($body['provider']) && trim($body['provider']) !== ''
            ? trim($body['provider'])
            : trim((string) ($stored['provider'] ?? 'deepseek'));
        if ($providerName === '') {
            $providerName = 'deepseek';
        }
        $baseUrl = isset($body['baseUrl']) && is_string($body['baseUrl']) && trim($body['baseUrl']) !== ''
            ? trim($body['baseUrl'])
            : trim((string) ($stored['base_url'] ?? ''));
        $model = isset($body['model']) && is_string($body['model']) && trim($body['model']) !== ''
            ? trim($body['model'])
            : trim((string) ($stored['model'] ?? ''));
        $timeoutMs = isset($body['timeoutMs']) && is_int($body['timeoutMs'])
            ? max(5000, min(180000, $body['timeoutMs']))
            : max(5000, min(180000, (int) ($stored['timeout_ms'] ?? 90000)));

        $apiKey = isset($body['apiKey']) && is_string($body['apiKey']) ? trim($body['apiKey']) : '';
        if ($apiKey === '' && !empty($stored['api_key_encrypted'])) {
            try {
                $apiKey = Crypto::decryptApiKey((string) $stored['api_key_encrypted']);
            } catch (Throwable) {
                throw new AppException('AI_NOT_CONFIGURED', '已保存的 API Key 解密失败，请重新输入', $request->requestId());
            }
        }

        if ($baseUrl === '' || $apiKey === '' || $model === '') {
            throw new AppException('AI_NOT_CONFIGURED', '请提供完整的 Base URL、API Key 和模型名称', $request->requestId());
        }

        $startNs = hrtime(true);
        try {
            $provider = $this->buildAiProvider($providerName, $baseUrl, $apiKey, $model, $timeoutMs);
            $res = $provider->chatCompletion([
                'messages' => [
                    ['role' => 'user', 'content' => 'Reply with OK'],
                ],
                'model' => $model,
                'temperature' => 0.0,
                'maxTokens' => 16,
                'timeoutMs' => $timeoutMs,
            ]);
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $endpointProtocol = AiProviderFactory::shouldUseAnthropicMessages($providerName, $baseUrl, $model)
                ? 'anthropic_messages'
                : 'openai_chat_completions';

            $this->auditLogs->record($admin['id'], 'test_ai_settings', 'ai_settings', $stored['id'] ?? null, [
                'ok' => true,
                'model' => $res['model'],
                'latencyMs' => $latencyMs,
            ]);

            return Response::success([
                'ok' => true,
                'connected' => true,
                'latencyMs' => $latencyMs,
                'model' => $res['model'],
                'inputTokens' => $res['inputTokens'],
                'outputTokens' => $res['outputTokens'],
                'endpointProtocol' => $endpointProtocol,
            ]);
        } catch (Throwable $e) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $safeMsg = OpenAiCompatibleProvider::sanitizeSecret($e->getMessage(), $apiKey);
            $this->logs->write('warn', 'ai', 'AI 连通性测试失败: ' . $safeMsg, ['latencyMs' => $latencyMs]);

            $code = ($e instanceof AppException && in_array($e->errorCode, ['AI_TIMEOUT', 'AI_NOT_CONFIGURED', 'INVALID_ADMIN_INPUT'], true))
                ? $e->errorCode
                : 'AI_ERROR';

            throw new AppException($code, $safeMsg, $request->requestId(), ['latencyMs' => $latencyMs]);
        }
    }

    public function getSystemSettings(Request $request): Response
    {
        $this->requireAdminUser($request);
        return Response::success($this->settings->getAll());
    }

    public function updateSystemSettings(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $body = $request->json();

        $updated = $this->settings->update($body);
        $this->auditLogs->record($admin['id'], 'update_system_settings', 'system_settings', null, [
            'updatedKeys' => array_keys($body),
        ]);

        return Response::success($updated);
    }

    public function listPrompts(Request $request): Response
    {
        $this->requireAdminUser($request);
        $type = $request->query('type');
        $typeStr = is_string($type) && $type !== '' ? $type : null;

        return Response::success(['prompts' => $this->prompts->list($typeStr)]);
    }

    public function createPrompt(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $body = $request->json();
        Validator::assertAllowedKeys($body, ['name', 'type', 'content'], 'INVALID_PROMPT_INPUT');

        $created = $this->prompts->create($body);
        $this->auditLogs->record($admin['id'], 'create_prompt', 'prompt_template', (string) $created['id'], [
            'name' => $created['name'],
            'type' => $created['type'],
        ]);

        return Response::success(['prompt' => $created], 201);
    }

    public function getPrompt(Request $request): Response
    {
        $this->requireAdminUser($request);
        $id = (string) $request->param('id', '');
        return Response::success(['prompt' => $this->prompts->findById($id)]);
    }

    public function updatePrompt(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $id = (string) $request->param('id', '');
        $body = $request->json();
        Validator::assertAllowedKeys($body, ['name', 'content'], 'INVALID_PROMPT_INPUT');

        $updated = $this->prompts->update($id, $body);
        $this->auditLogs->record($admin['id'], 'update_prompt', 'prompt_template', $id, [
            'name' => $updated['name'],
            'version' => $updated['version'],
        ]);

        return Response::success(['prompt' => $updated]);
    }

    public function deletePrompt(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $id = (string) $request->param('id', '');

        $this->prompts->delete($id);
        $this->auditLogs->record($admin['id'], 'delete_prompt', 'prompt_template', $id);

        return Response::success(['deleted' => true, 'id' => $id]);
    }

    public function setDefaultPrompt(Request $request): Response
    {
        $admin = $this->requireAdminUser($request);
        $id = (string) $request->param('id', '');

        $updated = $this->prompts->setDefault($id);
        $this->auditLogs->record($admin['id'], 'set_default_prompt', 'prompt_template', $id, [
            'type' => $updated['type'],
        ]);

        return Response::success(['prompt' => $updated]);
    }

    public function listLogs(Request $request): Response
    {
        $this->requireAdminUser($request);

        $filters = [];
        if (is_string($request->query('level')) && $request->query('level') !== '') {
            $filters['level'] = (string) $request->query('level');
        }
        if (is_string($request->query('module')) && $request->query('module') !== '') {
            $filters['module'] = (string) $request->query('module');
        }
        if ($request->query('page') !== null) {
            $filters['page'] = (int) $request->query('page');
        }
        if ($request->query('pageSize') !== null) {
            $filters['pageSize'] = (int) $request->query('pageSize');
        }

        return Response::success($this->logs->query($filters));
    }

    public function listAuditLogs(Request $request): Response
    {
        $this->requireAdminUser($request);

        $filters = [];
        if (is_string($request->query('adminUserId')) && $request->query('adminUserId') !== '') {
            $filters['adminUserId'] = (string) $request->query('adminUserId');
        }
        if (is_string($request->query('action')) && $request->query('action') !== '') {
            $filters['action'] = (string) $request->query('action');
        }
        if ($request->query('page') !== null) {
            $filters['page'] = (int) $request->query('page');
        }
        if ($request->query('pageSize') !== null) {
            $filters['pageSize'] = (int) $request->query('pageSize');
        }

        return Response::success($this->auditLogs->query($filters));
    }

    /**
     * @return array{id: string, username: string, role: string}
     */
    private function requireAdminUser(Request $request): array
    {
        $admin = $request->attribute('adminUser');
        if (!is_array($admin) || empty($admin['id'])) {
            throw new AppException('UNAUTHORIZED', '请先登录', $request->requestId());
        }

        return [
            'id' => (string) $admin['id'],
            'username' => (string) ($admin['username'] ?? ''),
            'role' => (string) ($admin['role'] ?? 'admin'),
        ];
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function formatAiSettings(?array $row): array
    {
        if ($row === null) {
            return [
                'id' => null,
                'provider' => 'deepseek',
                'baseUrl' => 'https://api.deepseek.com',
                'hasApiKey' => false,
                'apiKeyMasked' => '',
                'model' => 'deepseek-v4-pro',
                'temperature' => 0.3,
                'maxTokens' => 6144,
                'timeoutMs' => 90000,
                'enabled' => false,
                'updatedAt' => null,
            ];
        }

        $encrypted = (string) ($row['api_key_encrypted'] ?? '');

        return [
            'id' => (string) $row['id'],
            'provider' => (string) $row['provider'],
            'baseUrl' => (string) $row['base_url'],
            'hasApiKey' => $encrypted !== '',
            'apiKeyMasked' => Crypto::maskApiKey($encrypted),
            'model' => (string) $row['model'],
            'temperature' => (float) $row['temperature'],
            'maxTokens' => (int) $row['max_tokens'],
            'timeoutMs' => (int) $row['timeout_ms'],
            'enabled' => (int) $row['enabled'] === 1,
            'updatedAt' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }

    private function buildAiProvider(
        string $providerName,
        string $baseUrl,
        string $apiKey,
        string $model,
        int $timeoutMs
    ): AiProviderInterface {
        $ref = new \ReflectionFunction(\Closure::fromCallable($this->aiProviderFactory));
        if ($ref->isVariadic() || $ref->getNumberOfParameters() >= 5) {
            return ($this->aiProviderFactory)($baseUrl, $apiKey, $model, $timeoutMs, $providerName);
        }

        return ($this->aiProviderFactory)($baseUrl, $apiKey, $model, $timeoutMs);
    }
}
