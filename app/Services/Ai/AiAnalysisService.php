<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Crypto;
use App\Core\Database;
use App\Services\Admin\LogService;
use App\Services\Admin\SettingsService;
use App\Services\Report\MarkdownReportBuilder;
use Throwable;

final class AiAnalysisService
{
    private Database $db;
    private PromptBuilder $promptBuilder;
    private ?AiProviderInterface $provider;
    private MarkdownReportBuilder $markdownBuilder;
    private LogService $logs;
    private SettingsService $settings;

    public function __construct(
        ?Database $db = null,
        ?PromptBuilder $promptBuilder = null,
        ?AiProviderInterface $provider = null,
        ?MarkdownReportBuilder $markdownBuilder = null,
        ?LogService $logs = null,
        ?SettingsService $settings = null
    ) {
        $this->db = $db ?? Database::getInstance();
        $this->promptBuilder = $promptBuilder ?? new PromptBuilder();
        $this->provider = $provider;
        $this->markdownBuilder = $markdownBuilder ?? new MarkdownReportBuilder();
        $this->logs = $logs ?? new LogService($this->db);
        $this->settings = $settings ?? new SettingsService($this->db);
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function buildPrompt(array $normalized, array $ruleAnalysis, array $context = []): array
    {
        return $this->promptBuilder->build($normalized, $ruleAnalysis, $context);
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed> $context
     * @return array{
     *   severity: string,
     *   summary: string,
     *   aiResult: ?array<string, mixed>,
     *   markdownReport: string,
     *   isFallback: bool,
     *   model: ?string,
     *   promptTemplateId: ?string,
     *   promptVersion: ?int,
     *   inputTokens: ?int,
     *   outputTokens: ?int
     * }
     */
    public function analyze(array $normalized, array $ruleAnalysis, array $context = []): array
    {
        $ruleSeverity = (string) ($ruleAnalysis['severity'] ?? 'normal');
        $ruleHeadline = trim((string) ($ruleAnalysis['diagnosis']['headline'] ?? $ruleAnalysis['summary'] ?? ''));

        $builtPrompt = is_array($context['builtPrompt'] ?? null)
            ? $context['builtPrompt']
            : $this->promptBuilder->build($normalized, $ruleAnalysis, $context);

        $model = '';
        $temperature = 0.3;
        $maxTokens = 6144;
        $timeoutMs = $this->settings->getInt('aiTimeoutMs', 90000);
        $provider = $this->provider;

        if ($provider === null) {
            $row = $this->loadAiSettingsRow();
            if ($row === null || (int) ($row['enabled'] ?? 0) !== 1) {
                $this->logs->write('warn', 'ai', 'AI 未配置或未启用，已降级为纯规则报告', [
                    'reportCode' => $normalized['code'] ?? '',
                ]);
                return $this->fallbackResult($normalized, $ruleAnalysis, $ruleSeverity, $ruleHeadline, $builtPrompt);
            }

            $providerName = trim((string) ($row['provider'] ?? 'deepseek'));
            if ($providerName === '') {
                $providerName = 'deepseek';
            }
            $baseUrl = trim((string) ($row['base_url'] ?? ''));
            $model = trim((string) ($row['model'] ?? ''));
            $encryptedKey = (string) ($row['api_key_encrypted'] ?? '');

            if ($baseUrl === '' || $model === '' || $encryptedKey === '') {
                $this->logs->write('warn', 'ai', 'AI 配置项不完整，已降级为纯规则报告', [
                    'reportCode' => $normalized['code'] ?? '',
                ]);
                return $this->fallbackResult($normalized, $ruleAnalysis, $ruleSeverity, $ruleHeadline, $builtPrompt);
            }

            try {
                $apiKey = Crypto::decryptApiKey($encryptedKey);
            } catch (Throwable $e) {
                $this->logs->write('warn', 'ai', 'AI API Key 解密失败，已降级为纯规则报告: ' . $e->getMessage());
                return $this->fallbackResult($normalized, $ruleAnalysis, $ruleSeverity, $ruleHeadline, $builtPrompt);
            }

            if ($apiKey === '') {
                $this->logs->write('warn', 'ai', 'AI API Key 为空，已降级为纯规则报告');
                return $this->fallbackResult($normalized, $ruleAnalysis, $ruleSeverity, $ruleHeadline, $builtPrompt);
            }

            $temperature = isset($row['temperature']) ? (float) $row['temperature'] : 0.3;
            $rowMaxTokens = (int) ($row['max_tokens'] ?? 0);
            $maxTokens = $rowMaxTokens > 0 ? max(128, $rowMaxTokens) : 6144;
            $rowTimeout = (int) ($row['timeout_ms'] ?? 0);
            $timeoutMs = max(5000, $rowTimeout > 0 ? $rowTimeout : $timeoutMs);

            $provider = AiProviderFactory::create($providerName, $baseUrl, $apiKey, $model, $timeoutMs);
        }

        $inputTokens = null;
        $outputTokens = null;
        $resolvedModel = $model !== '' ? $model : null;
        $promptChars = mb_strlen((string) ($builtPrompt['systemPrompt'] ?? '')) + mb_strlen((string) ($builtPrompt['userPrompt'] ?? ''));
        $startNs = hrtime(true);

        try {
            $options = [
                'messages' => $builtPrompt['messages'],
                'temperature' => $temperature,
                'maxTokens' => $maxTokens,
                'timeoutMs' => $timeoutMs,
            ];
            if ($model !== '') {
                $options['model'] = $model;
            }
            if (!($provider instanceof AnthropicMessagesProvider)) {
                $options['responseFormat'] = ['type' => 'json_object'];
            }
            $completion = $provider->chatCompletion($options);

            $resolvedModel = trim((string) ($completion['model'] ?? $model));
            $inputTokens = (int) ($completion['inputTokens'] ?? 0);
            $outputTokens = (int) ($completion['outputTokens'] ?? 0);

            $rawContent = (string) ($completion['content'] ?? '');
            $decoded = JsonRepair::decode($rawContent);
            if ($decoded === null) {
                $safeContent = LogService::sanitizeText($rawContent);
                $this->logs->write('warn', 'ai', 'AI 输出 JSON 损坏无法解析，已降级为纯规则报告', [
                    'model' => $resolvedModel,
                    'reportCode' => $normalized['code'] ?? '',
                    'finishReason' => $completion['finishReason'] ?? null,
                    'outputTokens' => $outputTokens,
                    'contentLength' => mb_strlen($rawContent),
                    'jsonError' => JsonRepair::lastError(),
                    'contentHead' => mb_substr($safeContent, 0, 180),
                    'contentTail' => mb_substr($safeContent, -180),
                ]);
                return $this->fallbackResult(
                    $normalized,
                    $ruleAnalysis,
                    $ruleSeverity,
                    $ruleHeadline,
                    $builtPrompt,
                    $resolvedModel !== '' ? $resolvedModel : null,
                    $inputTokens,
                    $outputTokens
                );
            }

            $guarded = EvidenceGuard::validateAndNormalize($decoded, $normalized, $ruleAnalysis);
            $markdown = $this->markdownBuilder->buildFromAi($guarded, $normalized, $ruleAnalysis);

            return [
                'severity' => $ruleSeverity,
                'summary' => (string) ($guarded['one_sentence_summary'] ?? $ruleHeadline),
                'aiResult' => $guarded,
                'markdownReport' => $markdown,
                'isFallback' => false,
                'model' => $resolvedModel !== '' ? $resolvedModel : null,
                'promptTemplateId' => $builtPrompt['promptTemplateId'] ?? null,
                'promptVersion' => $builtPrompt['promptVersion'] ?? null,
                'inputTokens' => $inputTokens,
                'outputTokens' => $outputTokens,
            ];
        } catch (Throwable $e) {
            $logCtx = [
                'model' => $resolvedModel,
                'reportCode' => $normalized['code'] ?? '',
                'promptChars' => $promptChars,
                'timeoutMs' => $timeoutMs,
                'elapsedMs' => (int) round((hrtime(true) - $startNs) / 1_000_000),
            ];
            if ($e instanceof AppException && is_array($e->detail) && isset($e->detail['excerpt']) && is_string($e->detail['excerpt'])) {
                $logCtx['offendingText'] = mb_substr(LogService::sanitizeText($e->detail['excerpt']), 0, 200);
            }
            $this->logs->write('warn', 'ai', 'AI 诊断执行或校验异常，已降级为纯规则报告: ' . $e->getMessage(), $logCtx);
            return $this->fallbackResult(
                $normalized,
                $ruleAnalysis,
                $ruleSeverity,
                $ruleHeadline,
                $builtPrompt,
                $resolvedModel !== '' ? $resolvedModel : null,
                $inputTokens,
                $outputTokens
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadAiSettingsRow(): ?array
    {
        try {
            return $this->db->fetchOne('SELECT * FROM ai_settings ORDER BY updated_at DESC LIMIT 1');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed> $builtPrompt
     * @return array<string, mixed>
     */
    private function fallbackResult(
        array $normalized,
        array $ruleAnalysis,
        string $ruleSeverity,
        string $ruleHeadline,
        array $builtPrompt,
        ?string $model = null,
        ?int $inputTokens = null,
        ?int $outputTokens = null
    ): array {
        $markdown = $this->markdownBuilder->buildFallback($normalized, $ruleAnalysis);

        return [
            'severity' => $ruleSeverity,
            'summary' => $ruleHeadline !== '' ? $ruleHeadline : (string) ($ruleAnalysis['summary'] ?? '已完成规则预分析。'),
            'aiResult' => null,
            'markdownReport' => $markdown,
            'isFallback' => true,
            'model' => $model,
            'promptTemplateId' => $builtPrompt['promptTemplateId'] ?? null,
            'promptVersion' => $builtPrompt['promptVersion'] ?? null,
            'inputTokens' => $inputTokens,
            'outputTokens' => $outputTokens,
        ];
    }
}
