<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\AppException;
use App\Services\Admin\LogService;
use App\Support\JsonHelper;

final class OpenAiCompatibleProvider implements AiProviderInterface
{
    private string $baseUrl;
    private string $apiKey;
    private string $defaultModel;
    private int $defaultTimeoutMs;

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
        ?callable $transport = null
    ) {
        $this->baseUrl = trim($baseUrl);
        $this->apiKey = trim($apiKey);
        $this->defaultModel = trim($defaultModel);
        $this->defaultTimeoutMs = max(1000, $defaultTimeoutMs);
        $this->transport = $transport;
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

        $endpoint = self::resolveChatCompletionsUrl($baseUrl);
        $messages = $options['messages'] ?? [];
        if (!is_array($messages) || $messages === []) {
            throw new AppException('AI_ERROR', 'AI 请求缺少 messages');
        }

        $payload = [
            'model' => $model,
            'messages' => array_values($messages),
        ];
        if (isset($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        }
        if (isset($options['maxTokens'])) {
            $payload['max_tokens'] = max(1, (int) $options['maxTokens']);
        }
        if (isset($options['responseFormat']) && is_array($options['responseFormat'])) {
            $payload['response_format'] = $options['responseFormat'];
        }

        $payloadJson = JsonHelper::encode($payload);
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $apiKey,
        ];

        $hasResponseFormat = isset($payload['response_format']);
        $response = $this->dispatchRequest($endpoint, $headers, $payloadJson, $timeoutMs, $apiKey);
        $status = $response['status'];
        $body = $response['body'];

        if (($status === 400 || $status === 422) && $hasResponseFormat) {
            $upstreamMsg = $this->extractUpstreamError($body);
            if (self::isResponseFormatUnsupported($upstreamMsg) || self::isResponseFormatUnsupported($body)) {
                unset($payload['response_format']);
                $response = $this->dispatchRequest($endpoint, $headers, JsonHelper::encode($payload), $timeoutMs, $apiKey);
                $status = $response['status'];
                $body = $response['body'];
            }
        }

        if ($status < 200 || $status >= 300) {
            $upstreamMsg = $this->extractUpstreamError($body);
            $safeMsg = self::sanitizeSecret($upstreamMsg !== '' ? $upstreamMsg : "HTTP {$status}", $apiKey);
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
        $inputTokens = max(0, (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0));
        $outputTokens = max(0, (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0));
        $resolvedModel = trim((string) ($decoded['model'] ?? $model));
        $finishReason = isset($decoded['choices'][0]['finish_reason']) && is_string($decoded['choices'][0]['finish_reason'])
            ? $decoded['choices'][0]['finish_reason']
            : null;

        return [
            'content' => $content,
            'model' => $resolvedModel !== '' ? $resolvedModel : $model,
            'inputTokens' => $inputTokens,
            'outputTokens' => $outputTokens,
            'finishReason' => $finishReason,
        ];
    }

    public static function resolveChatCompletionsUrl(string $baseUrl): string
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
        if (str_ends_with($lower, '/chat/completions')) {
            return $trimmed;
        }
        if (preg_match('#/v\d+$#i', $trimmed) === 1) {
            return $trimmed . '/chat/completions';
        }
        return $trimmed . '/v1/chat/completions';
    }

    public static function sanitizeSecret(string $message, string $apiKey = ''): string
    {
        $clean = $message;
        if ($apiKey !== '') {
            $clean = str_replace($apiKey, '****', $clean);
        }
        $clean = LogService::sanitizeText($clean);
        $clean = preg_replace('/Authorization\s*:\s*Bearer\s+\S+/i', 'Authorization: Bearer ****', $clean) ?? $clean;
        $clean = preg_replace('/x-api-key\s*:\s*\S+/i', 'x-api-key: ****', $clean) ?? $clean;
        return mb_substr(trim($clean), 0, 400);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string}
     */
    private function dispatchRequest(
        string $endpoint,
        array $headers,
        string $payloadJson,
        int $timeoutMs,
        string $apiKey
    ): array {
        $response = $this->transport !== null
            ? ($this->transport)($endpoint, $headers, $payloadJson, $timeoutMs)
            : self::postCurl($endpoint, $headers, $payloadJson, $timeoutMs, $apiKey);

        $errno = (int) ($response['errno'] ?? 0);
        if ((defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT) || $errno === 28) {
            throw new AppException('AI_TIMEOUT', 'AI 接口请求超时');
        }
        if ($errno !== 0) {
            $err = self::sanitizeSecret((string) ($response['error'] ?? "curl error {$errno}"), $apiKey);
            throw new AppException('AI_ERROR', 'AI 接口网络调用失败: ' . $err);
        }

        return [
            'status' => (int) ($response['status'] ?? 0),
            'body' => (string) ($response['body'] ?? ''),
        ];
    }

    private static function isResponseFormatUnsupported(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        $lower = strtolower($text);
        foreach (['response_format', 'json_object', 'not supported', 'unsupported', 'unrecognized'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string, error: string, errno: int}
     */
    public static function postCurl(
        string $endpoint,
        array $headers,
        string $payloadJson,
        int $timeoutMs,
        string $apiKey
    ): array {
        if (!function_exists('curl_init')) {
            throw new AppException('INTERNAL_ERROR', '服务器未启用 cURL 扩展');
        }

        $ch = curl_init($endpoint);
        if ($ch === false) {
            throw new AppException('AI_ERROR', '初始化 AI HTTP 客户端失败');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payloadJson,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'SparkAIAnalyzer/2.0',
        ]);

        $rawBody = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = self::sanitizeSecret(curl_error($ch), $apiKey);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => is_string($rawBody) ? $rawBody : '',
            'error' => $error,
            'errno' => $errno,
        ];
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractContent(array $decoded): string
    {
        $content = $decoded['choices'][0]['message']['content'] ?? null;
        if (is_string($content)) {
            return trim($content);
        }
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $block) {
                if (is_array($block) && isset($block['text']) && is_string($block['text'])) {
                    $parts[] = $block['text'];
                }
            }
            return trim(implode("\n", $parts));
        }
        return '';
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
