<?php

declare(strict_types=1);

namespace App\Services\Ai;

interface AiProviderInterface
{
    /**
     * @param array{
     *   messages: list<array{role: string, content: string}>,
     *   model?: string,
     *   temperature?: float,
     *   maxTokens?: int,
     *   timeoutMs?: int,
     *   baseUrl?: string,
     *   apiKey?: string,
     *   responseFormat?: array<string, mixed>
     * } $options
     * @return array{content: string, model: string, inputTokens: int, outputTokens: int, finishReason?: ?string}
     */
    public function chatCompletion(array $options): array;
}
