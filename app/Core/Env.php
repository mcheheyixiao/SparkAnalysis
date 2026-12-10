<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class Env
{
    private static bool $loaded = false;
    /** @var array<string, string> */
    private static array $vars = [];

    public static function load(string $filePath, bool $override = false): void
    {
        if (!is_file($filePath)) {
            self::$loaded = true;
            return;
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException("无法读取环境文件: {$filePath}");
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = trim(substr($trimmed, 7));
            }

            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $pos));
            if ($key === '') {
                continue;
            }

            $rawValue = trim(substr($trimmed, $pos + 1));
            $value = self::parseValue($rawValue);

            if ($override || (!array_key_exists($key, self::$vars) && getenv($key) === false && !isset($_ENV[$key]))) {
                self::$vars[$key] = $value;
                $_ENV[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        self::$loaded = true;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, self::$vars)) {
            return self::$vars[$key];
        }

        if (isset($_ENV[$key]) && is_string($_ENV[$key])) {
            return $_ENV[$key];
        }

        $val = getenv($key);
        if ($val !== false) {
            return $val;
        }

        return $default;
    }

    /**
     * 按优先级读取多个兼容键名（如 APP_JWT_SECRET 与旧版 JWT_SECRET）。
     *
     * @param list<string> $keys
     */
    public static function getFirst(array $keys, ?string $default = null): ?string
    {
        foreach ($keys as $key) {
            $val = self::get($key);
            if ($val !== null && $val !== '') {
                return $val;
            }
        }
        return $default;
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $val = self::get($key);
        if ($val === null || $val === '') {
            return $default;
        }
        $filtered = filter_var($val, FILTER_VALIDATE_INT);
        return $filtered !== false ? $filtered : $default;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $val = self::get($key);
        if ($val === null || $val === '') {
            return $default;
        }
        $lower = strtolower(trim($val));
        if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($lower, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
        return $default;
    }

    public static function require(string $key): string
    {
        $val = self::get($key);
        if ($val === null || $val === '') {
            throw new RuntimeException("缺少必需的环境变量: {$key}");
        }
        return $val;
    }

    public static function set(string $key, string $value): void
    {
        self::$vars[$key] = $value;
        $_ENV[$key] = $value;
        putenv("{$key}={$value}");
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    public static function reset(): void
    {
        foreach (array_keys(self::$vars) as $key) {
            unset($_ENV[$key]);
            putenv($key);
        }
        self::$vars = [];
        self::$loaded = false;
    }

    private static function parseValue(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $first = $raw[0];
        if (($first === '"' || $first === "'") && strlen($raw) >= 2 && str_ends_with($raw, $first)) {
            $inner = substr($raw, 1, -1);
            if ($first === '"') {
                return str_replace(['\\n', '\\r', '\\t', '\\"'], ["\n", "\r", "\t", '"'], $inner);
            }
            return $inner;
        }

        $commentPos = strpos($raw, ' #');
        if ($commentPos !== false) {
            return rtrim(substr($raw, 0, $commentPos));
        }

        return $raw;
    }
}
