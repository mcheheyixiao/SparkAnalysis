<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Core\Database;
use App\Support\JsonHelper;
use App\Support\Uuid;

final class AuditLogService
{
    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * @param array<string, mixed> $detail
     */
    public function record(
        string $adminUserId,
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        array $detail = []
    ): void {
        $safeDetail = $detail !== [] ? LogService::sanitizeArray($detail) : null;

        $this->db->execute(
            'INSERT INTO admin_audit_logs (id, admin_user_id, action, target_type, target_id, detail_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                Uuid::v4(),
                $adminUserId,
                substr($action, 0, 64),
                $targetType !== null ? substr($targetType, 0, 64) : null,
                $targetId !== null ? substr($targetId, 0, 64) : null,
                $safeDetail !== null ? JsonHelper::encode($safeDetail) : null,
                gmdate('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * @param array{adminUserId?: ?string, action?: ?string, page?: int, pageSize?: int} $filters
     * @return array{total: int, logs: list<array<string, mixed>>, page: int, pageSize: int}
     */
    public function query(array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 50)));
        $offset = ($page - 1) * $pageSize;

        $where = [];
        $params = [];

        if (!empty($filters['adminUserId'])) {
            $where[] = 'a.admin_user_id = ?';
            $params[] = (string) $filters['adminUserId'];
        }
        if (!empty($filters['action'])) {
            $where[] = 'a.action = ?';
            $params[] = (string) $filters['action'];
        }

        $whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';

        $total = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM admin_audit_logs a{$whereSql}", $params);

        $rows = $this->db->fetchAll(
            "SELECT a.id, a.admin_user_id, u.username AS admin_username, a.action, a.target_type, a.target_id, a.detail_json, a.created_at
             FROM admin_audit_logs a
             LEFT JOIN admin_users u ON u.id = a.admin_user_id{$whereSql}
             ORDER BY a.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pageSize, $offset])
        );

        $logs = array_map(static function (array $row): array {
            return [
                'id' => (string) $row['id'],
                'adminUserId' => (string) $row['admin_user_id'],
                'adminUsername' => $row['admin_username'] !== null ? (string) $row['admin_username'] : null,
                'action' => (string) $row['action'],
                'targetType' => $row['target_type'] !== null ? (string) $row['target_type'] : null,
                'targetId' => $row['target_id'] !== null ? (string) $row['target_id'] : null,
                'detail' => isset($row['detail_json']) ? JsonHelper::decode((string) $row['detail_json']) : null,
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
}
