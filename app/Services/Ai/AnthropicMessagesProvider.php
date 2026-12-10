<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\AppException;
use App\Support\JsonHelper;

final class AnthropicMessagesProvider implements AiProviderInterface
{
    private const ANTHROPIC_VERSION = '2023-06-01';

    private string $baseUrl;
    private string $apiKey;
    private string $defaultModel;
    private int $defaultTimeoutMs;
    private string $providerName;

    /** @var (callable(string, list<string>, string, int): array{status: int, body: string, error?: ?string, errno?: int})|null */
    private $transport;

    /**
     * @param (callable(string, list<string>, string, int): array{status: int, body: string, error?: ?string, errno?: int})|null $transport
     */
    public function __construct(
        string $baseUrl = '',
        string $apiKey = '',
        string $defaultModel = '',
        int $defaultTimeoutMs = 60000,
        ?callable $transport = null,
        string $providerName = 'anthropic'
    ) {
        $this->baseUrl = trim($baseUrl);
        $this->apiKey = trim($apiKey);
        $this->defaultModel = trim($defaultModel);
        $this->defaultTimeoutMs = max(1000, $defaultTimeoutMs);
        $this->transport = $transport;
        $this->providerName = strtolower(trim($providerName));
    }

    public function chatCompletion(array $options): array
    {
        $baseUrl = trim((string) ($options['baseUrl'] ?? $this->baseUrl));
        $apiKey = trim((string) ($options['apiKey'] ?? $this->apiKey));
        $model = trim((string) ($options['model'] ?? $this->defaultModel));
        $timeoutMs = max(1000, (int) ($options['timeoutMs'] ?? $this->defaultTimeoutMs));

        if ($baseUrl === '' || $apiKey === '' || $model === '') {
            throw new AppException('AI_NOT_CONFIGURED', 'AI 服务尚未配置完整（缺少 Base URL、API Key 或模型）');
        }

        $endpoint = self::resolveMessagesUrl($baseUrl);
        $messages = $options['messages'] ?? [];
        if (!is_array($messages) || $messages === []) {
            throw new AppException('AI_ERROR', 'AI 请求缺少 messages');
        }

        [$systemText, $anthropicMessages] = $this->convertMessages($messages);
        if ($anthropicMessages === []) {
            throw new AppException('AI_ERROR', 'AI 请求缺少有效的 user/assistant 消息');
        }

        $payload = [
            'model' => $model,
            'max_tokens' => max(1, (int) ($options['maxTokens'] ?? 6144)),
            'messages' => $anthropicMessages,
        ];
        if ($systemText !== '') {
            $payload['system'] = $systemText;
        }
        if (isset($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        }

        $payloadJson = JsonHelper::encode($payload);
        $headers = $this->buildHeaders($endpoint, $apiKey);

        $response = $this->transport !== null
            ? ($this->transport)($endpoint, $headers, $payloadJson, $timeoutMs)
            : OpenAiCompatibleProvider::postCurl($endpoint, $headers, $payloadJson, $timeoutMs, $apiKey);

        $errno = (int) ($response['errno'] ?? 0);
        if ((defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT) || $errno === 28) {
            throw new AppException('AI_TIMEOUT', 'AI 接口请求超时');
        }
        if ($errno !== 0) {
            $err = OpenAiCompatibleProvider::sanitizeSecret((string) ($response['error'] ?? "curl error {$errno}"), $apiKey);
            throw new AppException('AI_ERROR', 'AI 接口网络调用失败: ' . $err);
        }

        $status = (int) ($response['status'] ?? 0);
        $body = (string) ($response['body'] ?? '');

        if ($status < 200 || $status >= 300) {
            $upstreamMsg = $this->extractUpstreamError($body);
            $safeMsg = OpenAiCompatibleProvider::sanitizeSecret($upstreamMsg !== '' ? $upstreamMsg : "HTTP {$status}", $apiKey);
            throw new AppException('AI_ERROR', "AI 接口返回异常状态 ({$status}): {$safeMsg}");
        }

        $decoded = JsonHelper::decode($body);
        if (!is_array($decoded)) {
            throw new AppException('AI_ERROR', 'AI 接口返回非合法 JSON 响应');
        }

        $content = $this->extractContent($decoded);
        if ($content === '') {
            throw new AppException('AI_ERROR', 'AI 接口返回内容为空');
        }

        $usage = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [];
        $inputTokens = max(0, (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0));
        $outputTokens = max(0, (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0));
        $resolvedModel = trim((string) ($decoded['model'] ?? $model));
        $stopReason = isset($decoded['stop_reason']) && is_string($decoded['stop_reason']) ? $decoded['stop_reason'] : null;
        $finishReason = $stopReason === 'max_tokens' ? 'length' : $stopReason;

        return [
            'content' => $content,
            'model' => $resolvedModel !== '' ? $resolvedModel : $model,
            'inputTokens' => $inputTokens,
            'outputTokens' => $outputTokens,
            'finishReason' => $finishReason,
        ];
    }

    public static function resolveMessagesUrl(string $baseUrl): string
    {
        $trimmed = rtrim(trim($baseUrl), '/');
        if ($trimmed === '') {
            throw new AppException('AI_NOT_CONFIGURED', 'AI Base URL 不能为空');
        }

        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new AppException('INVALID_ADMIN_INPUT', 'AI Base URL 格式无效');
        }

        $lower = strtolower($trimmed);
        if (str_ends_with($lower, '/messages')) {
            return $trimmed;
        }
        if (preg_match('#/v\d+$#i', $trimmed) === 1) {
            return $trimmed . '/messages';
        }
        return $trimmed . '/v1/messages';
    }

    /**
     * @param array<mixed> $messages
     * @return array{0: string, 1: list<array{role: string, content: string}>}
     */
    private function convertMessages(array $messages): array
    {
        $systemParts = [];
        $converted = [];

        foreach ($messages as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $role = strtolower(trim((string) ($msg['role'] ?? '')));
            $rawContent = (string) ($msg['content'] ?? '');
            if (trim($rawContent) === '') {
                continue;
            }

            if ($role === 'system') {
                $systemParts[] = trim($rawContent);
                continue;
            }

            if ($role !== 'user' && $role !== 'assistant') {
                continue;
            }

            $lastIdx = count($converted) - 1;
            if ($lastIdx >= 0 && $converted[$lastIdx]['role'] === $role) {
                $converted[$lastIdx]['content'] .= "\n\n" . $rawContent;
            } else {
                $converted[] = ['role' => $role, 'content' => $rawContent];
            }
        }

        // Anthropic Messages API 要求首条消息必须是 user
        if ($converted !== [] && $converted[0]['role'] !== 'user') {
            array_unshift($converted, ['role' => 'user', 'content' => '请根据上下文继续处理。']);
        }

        return [trim(implode("\n\n", $systemParts)), $converted];
    }

    /**
     * @return list<string>
     */
    private function buildHeaders(string $endpoint, string $apiKey): array
    {
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'anthropic-version: ' . self::ANTHROPIC_VERSION,
        ];

        $host = strtolower((string) (parse_url($endpoint, PHP_URL_HOST) ?? ''));
        $isCommandCode = $this->providerName === 'commandcode' || str_contains($host, 'commandcode.ai');
        $isAnthropic = str_contains($host, 'anthropic.com')
            || ($this->providerName === 'anthropic' && !str_contains($host, 'commandcode.ai'));

        if ($isCommandCode) {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        } elseif ($isAnthropic) {
            $headers[] = 'x-api-key: ' . $apiKey;
        } else {
            $headers[] = 'x-api-key: ' . $apiKey;
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractContent(array $decoded): string
    {
        $blocks = $decoded['content'] ?? null;
        if (!is_array($blocks)) {
            return '';
        }

        $parts = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? null;
            if (($type === null || $type === 'text') && isset($block['text']) && is_string($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    private function extractUpstreamError(string $body): string
    {
        $decoded = JsonHelper::decode($body);
        if (!is_array($decoded)) {
            return '';
        }
        $msg = $decoded['error']['message'] ?? $decoded['message'] ?? $decoded['error'] ?? '';
        return is_string($msg) ? trim($msg) : '';
    }
}
