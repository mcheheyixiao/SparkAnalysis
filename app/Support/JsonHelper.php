<?php

declare(strict_types=1);

namespace App\Support;

final class JsonHelper
{
    public static function decode(?string $json, mixed $default = null): mixed
    {
        if ($json === null || $json === '') {
            return $default;
        }

        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $default;
        }

        return $decoded;
    }

    public static function encode(mixed $data, int $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES): string
    {
        $encoded = json_encode($data, $flags);
        return $encoded === false ? '{}' : $encoded;
    }

    /**
     * 尝试修复 AI 输出中的常见畸形 JSON（BOM、Markdown 代码块、尾随逗号）。
     */
    public static function repairAndDecode(string $raw): ?array
    {
        if ($raw === '') {
            return null;
        }

        $cleaned = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $cleaned = trim($cleaned);

        if (preg_match('/```json\s*([\s\S]*?)```/i', $cleaned, $m) === 1) {
            $cleaned = trim($m[1]);
        } elseif (preg_match('/```\s*([\s\S]*?)```/', $cleaned, $m) === 1) {
            $cleaned = trim($m[1]);
        }

        if (preg_match('/\{[\s\S]*\}/', $cleaned, $m) === 1) {
            $cleaned = $m[0];
        }

        $cleaned = preg_replace('/,(\s*[}\]])/', '$1', $cleaned) ?? $cleaned;

        $decoded = json_decode($cleaned, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return null;
        }

        return $decoded;
    }
}
