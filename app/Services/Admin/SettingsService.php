<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Core\AppException;
use App\Core\Database;
use App\Support\Uuid;

final class SettingsService
{
    /**
     * 系统设置严格白名单及类型/边界定义（共 13 项）。
     *
     * @var array<string, array{type: 'bool'|'int', default: bool|int, min?: int, max?: int}>
     */
    public const SCHEMA = [
        'saveRawSparkData' => ['type' => 'bool', 'default' => false],
        'saveNormalizedSummary' => ['type' => 'bool', 'default' => true],
        'saveAiResult' => ['type' => 'bool', 'default' => true],
        'autoCleanupDays' => ['type' => 'int', 'default' => 30, 'min' => 0, 'max' => 365],
        'sparkFetchTimeoutMs' => ['type' => 'int', 'default' => 10000, 'min' => 1000, 'max' => 60000],
        'sparkRawMaxBytes' => ['type' => 'int', 'default' => 5242880, 'min' => 1024, 'max' => 10485760],
        'sparkFullMaxBytes' => ['type' => 'int', 'default' => 31457280, 'min' => 1048576, 'max' => 52428800],
        'aiTimeoutMs' => ['type' => 'int', 'default' => 90000, 'min' => 5000, 'max' => 180000],
        'publicRateLimitPerMinute' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 100],
        'publicRateLimitPerDay' => ['type' => 'int', 'default' => 30, 'min' => 1, 'max' => 1000],
        'maxConcurrency' => ['type' => 'int', 'default' => 2, 'min' => 1, 'max' => 5],
        'reuseCompletedReport' => ['type' => 'bool', 'default' => true],
        'reuseReportTtlSeconds' => ['type' => 'int', 'default' => 3600, 'min' => 0, 'max' => 86400],
    ];

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function getString(string $key, string $default = ''): string
    {
        $row = $this->db->fetchOne(
            'SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1',
            [$key]
        );
        return $row !== null ? (string) $row['setting_value'] : $default;
    }

    public function getInt(string $key, ?int $default = null): int
    {
        $schemaDefault = self::SCHEMA[$key]['default'] ?? 0;
        $fallback = $default ?? (is_int($schemaDefault) ? $schemaDefault : 0);

        $raw = $this->getString($key, '');
        if ($raw === '' || preg_match('/^-?\d+$/', $raw) !== 1) {
            return $fallback;
        }
        return (int) $raw;
    }

    public function getBool(string $key, ?bool $default = null): bool
    {
        $schemaDefault = self::SCHEMA[$key]['default'] ?? false;
        $fallback = $default ?? (is_bool($schemaDefault) ? $schemaDefault : false);

        $raw = $this->getString($key, '');
        if ($raw === '') {
            return $fallback;
        }
        return $raw === 'true' || $raw === '1';
    }

    /**
     * @return array<string, bool|int>
     */
    public function getAll(): array
    {
        $result = [];
        foreach (self::SCHEMA as $key => $spec) {
            $result[$key] = $spec['default'];
        }

        $rows = $this->db->fetchAll('SELECT setting_key, setting_value FROM system_settings');
        foreach ($rows as $row) {
            $key = (string) $row['setting_key'];
            if (!isset(self::SCHEMA[$key])) {
                continue;
            }
            $result[$key] = $this->castStoredValue($key, (string) $row['setting_value']);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, bool|int>
     */
    public function update(array $updates): array
    {
        $normalized = [];

        foreach ($updates as $key => $value) {
            if (!is_string($key) || !isset(self::SCHEMA[$key])) {
                throw new AppException('INVALID_SETTINGS_KEY', '未知的配置项: ' . (string) $key);
            }

            $spec = self::SCHEMA[$key];
            if ($spec['type'] === 'bool') {
                if (!is_bool($value)) {
                    throw new AppException('INVALID_SETTINGS_INPUT', "配置项 {$key} 必须为布尔值");
                }
                $normalized[$key] = $value ? 'true' : 'false';
                continue;
            }

            if (!is_int($value)) {
                throw new AppException('INVALID_SETTINGS_INPUT', "配置项 {$key} 必须为整数");
            }
            $min = $spec['min'] ?? PHP_INT_MIN;
            $max = $spec['max'] ?? PHP_INT_MAX;
            if ($value < $min || $value > $max) {
                throw new AppException('INVALID_SETTINGS_INPUT', "配置项 {$key} 必须在 {$min} 到 {$max} 之间");
            }
            $normalized[$key] = (string) $value;
        }

        if ($normalized !== []) {
            $this->db->transaction(function (Database $db) use ($normalized): void {
                $now = gmdate('Y-m-d H:i:s');
                foreach ($normalized as $key => $strVal) {
                    $existing = $db->fetchOne(
                        'SELECT id FROM system_settings WHERE setting_key = ? LIMIT 1',
                        [$key]
                    );
                    if ($existing !== null) {
                        $db->execute(
                            'UPDATE system_settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?',
                            [$strVal, $now, $key]
                        );
                    } else {
                        $db->execute(
                            'INSERT INTO system_settings (id, setting_key, setting_value, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
                            [Uuid::v4(), $key, $strVal, $now, $now]
                        );
                    }
                }
            });
        }

        return $this->getAll();
    }

    private function castStoredValue(string $key, string $raw): bool|int
    {
        $spec = self::SCHEMA[$key];
        if ($spec['type'] === 'bool') {
            return $raw === 'true' || $raw === '1';
        }
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return (int) $raw;
        }
        return (int) $spec['default'];
    }
}
