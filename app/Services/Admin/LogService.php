<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Core\Database;
use App\Support\JsonHelper;
use App\Support\Uuid;
use Throwable;

final class LogService
{
    private const VALID_LEVELS = ['debug', 'info', 'warn', 'error'];

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * @param array<string, mixed> $context
     */
    public function write(string $level, string $module, string $message, array $context = []): void
    {
        $normalizedLevel = in_array($level, self::VALID_LEVELS, true) ? $level : 'info';
        $safeMessage = self::sanitizeText($message);
        $safeContext = $context !== [] ? self::sanitizeArray($context) : null;

        try {
            $this->db->execute(
                'INSERT INTO system_logs (id, level, module, message, context_json, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [
                    Uuid::v4(),
                    $normalizedLevel,
                    substr($module, 0, 64),
                    $safeMessage,
                    $safeContext !== null ? JsonHelper::encode($safeContext) : null,
                    gmdate('Y-m-d H:i:s'),
                ]
            );
        } catch (Throwable) {
            // 日志写入失败不应中断主请求流程
        }
    }

    /**
     * @param array{level?: ?string, module?: ?string, page?: int, pageSize?: int} $filters
     * @return array{total: int, logs: list<array<string, mixed>>, page: int, pageSize: int}
     */
    public function query(array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 50)));
        $offset = ($page - 1) * $pageSize;

        $where = [];
        $params = [];

        if (!empty($filters['level'])) {
            $where[] = 'level = ?';
            $params[] = (string) $filters['level'];
        }
        if (!empty($filters['module'])) {
            $where[] = 'module = ?';
            $params[] = (string) $filters['module'];
        }

        $whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';

        $total = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM system_logs{$whereSql}", $params);

        $rows = $this->db->fetchAll(
            "SELECT id, level, module, message, context_json, created_at FROM system_logs{$whereSql} ORDER BY created_at DESC LIMIT ? OFFSET ?",
            array_merge($params, [$pageSize, $offset])
        );

        $logs = array_map(static function (array $row): array {
            return [
                'id' => (string) $row['id'],
                'level' => (string) $row['level'],
                'module' => (string) $row['module'],
                'message' => (string) $row['message'],
                'context' => isset($row['context_json']) ? JsonHelper::decode((string) $row['context_json']) : null,
                'createdAt' => (string) $row['created_at'],
            ];
        }, $rows);

        return [
            'total' => $total,
            'logs' => $logs,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    public static function sanitizeText(string $text): string
    {
        $sanitized = preg_replace('/Bearer\s+\S+/i', 'Bearer ****', $text) ?? $text;
        $sanitized = preg_replace('/\bsk-[A-Za-z0-9_-]{8,}\b/', 'sk-****', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/("?(?:api_?key|apiKey|password|secret|token)"?\s*[:=]\s*"?)([^"\s,}]+)/i', '$1****', $sanitized) ?? $sanitized;
        return $sanitized;
    }

    /**
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    public static function sanitizeArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            // 放行计数型 *Tokens 整数/null 字段，避免误脱敏模型用量统计
            $isTokenCount = is_string($key)
                && (is_int($value) || $value === null)
                && preg_match('/^(input|output|max|total|prompt|completion)_?tokens$/i', $key) === 1;
            if (!$isTokenCount && is_string($key) && preg_match('/api[-_]?key|password|secret|token|authorization/i', $key) === 1) {
                $result[$key] = '****';
                continue;
            }
            if (is_array($value)) {
                $result[$key] = self::sanitizeArray($value);
                continue;
            }
            if (is_string($value)) {
                $result[$key] = self::sanitizeText($value);
                continue;
            }
            $result[$key] = $value;
        }
        return $result;
    }
}
