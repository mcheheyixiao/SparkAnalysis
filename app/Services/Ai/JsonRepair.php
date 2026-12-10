<?php

declare(strict_types=1);

namespace App\Services\Ai;

final class JsonRepair
{
    public static function repair(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $text = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $text = trim($text);

        if (preg_match('/```json\s*([\s\S]*?)```/i', $text, $m) === 1) {
            $text = trim($m[1]);
        } elseif (preg_match('/```\s*([\s\S]*?)```/', $text, $m) === 1) {
            $text = trim($m[1]);
        }

        $extracted = self::extractJsonObject($text);
        if ($extracted !== '') {
            $text = $extracted;
        }

        $text = self::sanitizeControlCharsAndTrailingCommas($text);

        return trim($text);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function decode(string $raw): ?array
    {
        $repaired = self::repair($raw);
        if ($repaired === '') {
            return null;
        }

        $decoded = json_decode($repaired, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        return $decoded;
    }

    private static function extractJsonObject(string $text): string
    {
        $start = strpos($text, '{');
        if ($start === false) {
            return '';
        }

        $len = strlen($text);
        $depth = 0;
        $inString = false;
        $escaped = false;

        for ($i = $start; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escaped = true;
                    continue;
                }
                if ($ch === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($ch === '"') {
                $inString = true;
                continue;
            }
            if ($ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, $start, $i - $start + 1);
                }
            }
        }

        $end = strrpos($text, '}');
        if ($end !== false && $end > $start) {
            return substr($text, $start, $end - $start + 1);
        }

        return substr($text, $start);
    }

    private static function sanitizeControlCharsAndTrailingCommas(string $json): string
    {
        $len = strlen($json);
        $out = '';
        $inString = false;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $json[$i];
            $ord = ord($ch);

            if ($inString) {
                if ($escaped) {
                    $out .= $ch;
                    $escaped = false;
                    continue;
                }
                if ($ch === '\\') {
                    $out .= $ch;
                    $escaped = true;
                    continue;
                }
                if ($ch === '"') {
                    $out .= $ch;
                    $inString = false;
                    continue;
                }
                if ($ch === "\n") {
                    $out .= '\\n';
                    continue;
                }
                if ($ch === "\r") {
                    $out .= '\\r';
                    continue;
                }
                if ($ch === "\t") {
                    $out .= '\\t';
                    continue;
                }
                if ($ord < 0x20 || $ord === 0x7F) {
                    continue;
                }
                $out .= $ch;
                continue;
            }

            if ($ch === '"') {
                $out .= $ch;
                $inString = true;
                continue;
            }

            if ($ord < 0x20 && $ch !== "\n" && $ch !== "\r" && $ch !== "\t" && $ch !== ' ') {
                continue;
            }
            if ($ord === 0x7F) {
                continue;
            }

            // 移除字符串外部的尾随逗号（如 ,} 或 ,]）
            if ($ch === ',') {
                $j = $i + 1;
                while ($j < $len && in_array($json[$j], [' ', "\t", "\r", "\n"], true)) {
                    $j++;
                }
                if ($j < $len && ($json[$j] === '}' || $json[$j] === ']')) {
                    continue;
                }
            }

            $out .= $ch;
        }

        return $out;
    }
}
