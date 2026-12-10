<?php

declare(strict_types=1);

namespace App\Services\Ai;

final class AiProviderFactory
{
    public static function shouldUseAnthropicMessages(string $providerName, string $baseUrl, string $model): bool
    {
        $normalizedProvider = strtolower(trim($providerName));
        if ($normalizedProvider === 'anthropic') {
            return true;
        }

        $trimmedUrl = strtolower(rtrim(trim($baseUrl), '/'));
        if ($trimmedUrl !== '' && str_ends_with($trimmedUrl, '/messages')) {
            return true;
        }

        $isCommandCode = $normalizedProvider === 'commandcode' || str_contains($trimmedUrl, 'commandcode.ai');
        if ($isCommandCode && str_contains(strtolower($model), 'claude')) {
            return true;
        }

        return false;
    }

    /**
     * @param (callable(string, list<string>, string, int): array{status: int, body: string, error?: ?string, errno?: int})|null $transport
     */
    public static function create(
        string $providerName,
        string $baseUrl,
        string $apiKey,
        string $model,
        int $timeoutMs = 60000,
        ?callable $transport = null
    ): AiProviderInterface {
        if (self::shouldUseAnthropicMessages($providerName, $baseUrl, $model)) {
            return new AnthropicMessagesProvider($baseUrl, $apiKey, $model, $timeoutMs, $transport, $providerName);
        }

        return new OpenAiCompatibleProvider($baseUrl, $apiKey, $model, $timeoutMs, $transport);
    }

    public static function validateBaseUrl(string $providerName, string $baseUrl, string $model = ''): string
    {
        if (self::shouldUseAnthropicMessages($providerName, $baseUrl, $model)) {
            return AnthropicMessagesProvider::resolveMessagesUrl($baseUrl);
        }

        return OpenAiCompatibleProvider::resolveChatCompletionsUrl($baseUrl);
    }
}
