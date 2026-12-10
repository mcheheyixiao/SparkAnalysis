<?php

declare(strict_types=1);

namespace App\Services\Ai;

final class JsonRepair
{
    private static string $lastError = '';

    public static function lastError(): string
    {
        return self::$lastError;
    }

    public static function repair(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $text = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $text = trim($text);
        $text = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $text) ?? $text;
        $text = preg_replace('/^\s*<think>[\s\S]*$/i', '', $text) ?? $text;
        $text = trim($text);
        if ($text === '') {
            return '';
        }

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
        self::$lastError = '';
        $repaired = self::repair($raw);
        if ($repaired === '') {
            self::$lastError = 'empty_content';
            return null;
        }

        $decoded = json_decode($repaired, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded) && !array_is_list($decoded)) {
            return $decoded;
        }

        $firstError = json_last_error() !== JSON_ERROR_NONE
            ? json_last_error_msg()
            : 'decoded_not_assoc_array';

        $salvaged = self::salvageTruncatedJson($repaired);
        if ($salvaged !== null) {
            $decodedSalvaged = json_decode($salvaged, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decodedSalvaged) && !array_is_list($decodedSalvaged)) {
                return $decodedSalvaged;
            }
        }

        self::$lastError = $firstError;
        return null;
    }

    public static function salvageTruncatedJson(string $json): ?string
    {
        $work = rtrim($json);
        if ($work === '' || $work[0] !== '{') {
            return null;
        }

        $len = strlen($work);
        $inString = false;
        $escaped = false;
        /** @var list<string> $stack */
        $stack = [];

        for ($i = 0; $i < $len; $i++) {
            $ch = $work[$i];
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
            if ($ch === '{' || $ch === '[') {
                $stack[] = $ch;
                continue;
            }
            if ($ch === '}' && $stack !== [] && $stack[count($stack) - 1] === '{') {
                array_pop($stack);
                continue;
            }
            if ($ch === ']' && $stack !== [] && $stack[count($stack) - 1] === '[') {
                array_pop($stack);
            }
        }

        if ($stack === []) {
            return null;
        }

        if ($inString) {
            if ($escaped) {
                $work = substr($work, 0, -1);
            }
            $work = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\\\\u[0-9a-fA-F]{0,3}$/', '$1', $work) ?? $work;
            $work .= '"';
        }

        while (true) {
            $work = rtrim($work);
            $prev = $work;

            if ($work !== '' && ($work[-1] === ',' || $work[-1] === ':')) {
                $work = substr($work, 0, -1);
                continue;
            }

            if ($stack[count($stack) - 1] === '{') {
                $stripped = preg_replace('/([,{])\s*"(?:[^"\\\\]++|\\\\.)*+"\s*$/s', '$1', $work, 1);
                if (is_string($stripped) && $stripped !== $work) {
                    $work = $stripped;
                    continue;
                }
            }

            if ($work === $prev) {
                break;
            }
        }

        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $work .= $stack[$i] === '{' ? '}' : ']';
        }

        $decoded = json_decode($work, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        return $work;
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
