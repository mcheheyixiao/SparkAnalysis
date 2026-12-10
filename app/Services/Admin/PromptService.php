<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Core\AppException;
use App\Core\Database;
use App\Support\Uuid;

final class PromptService
{
    public const VALID_TYPES = ['system', 'user', 'json_schema', 'beginner', 'advanced'];

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $type = null): array
    {
        $sql = 'SELECT id, name, type, content, is_default, version, created_at, updated_at FROM prompt_templates';
        $params = [];

        if ($type !== null && $type !== '') {
            $this->assertValidType($type);
            $sql .= ' WHERE type = ?';
            $params[] = $type;
        }

        $sql .= ' ORDER BY type ASC, is_default DESC, created_at DESC';
        $rows = $this->db->fetchAll($sql, $params);

        return array_map([$this, 'formatRow'], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function findById(string $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, name, type, content, is_default, version, created_at, updated_at FROM prompt_templates WHERE id = ? LIMIT 1',
            [$id]
        );
        if ($row === null) {
            throw new AppException('REPORT_NOT_FOUND', 'Prompt 模板不存在');
        }

        return $this->formatRow($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDefaultByType(string $type): ?array
    {
        $this->assertValidType($type);
        $row = $this->db->fetchOne(
            'SELECT id, name, type, content, is_default, version, created_at, updated_at FROM prompt_templates WHERE type = ? AND is_default = 1 LIMIT 1',
            [$type]
        );

        return $row !== null ? $this->formatRow($row) : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $type = trim((string) ($data['type'] ?? ''));
        $content = (string) ($data['content'] ?? '');

        if ($name === '' || mb_strlen($name) > 128) {
            throw new AppException('INVALID_PROMPT_INPUT', '模板名称长度必须在 1 到 128 之间');
        }
        $this->assertValidType($type);
        if (trim($content) === '') {
            throw new AppException('INVALID_PROMPT_INPUT', '模板内容不能为空');
        }

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        $this->db->execute(
            'INSERT INTO prompt_templates (id, name, type, content, is_default, version, created_at, updated_at) VALUES (?, ?, ?, ?, 0, 1, ?, ?)',
            [$id, $name, $type, $content, $now, $now]
        );

        return $this->findById($id);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(string $id, array $data): array
    {
        $existing = $this->findById($id);

        $fields = [];
        $params = [];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '' || mb_strlen($name) > 128) {
                throw new AppException('INVALID_PROMPT_INPUT', '模板名称长度必须在 1 到 128 之间');
            }
            $fields[] = 'name = ?';
            $params[] = $name;
        }

        if (array_key_exists('content', $data)) {
            $content = (string) $data['content'];
            if (trim($content) === '') {
                throw new AppException('INVALID_PROMPT_INPUT', '模板内容不能为空');
            }
            $fields[] = 'content = ?';
            $params[] = $content;
        }

        if ($fields === []) {
            return $existing;
        }

        $fields[] = 'version = version + 1';
        $fields[] = 'updated_at = ?';
        $params[] = gmdate('Y-m-d H:i:s');
        $params[] = $id;

        $sql = 'UPDATE prompt_templates SET ' . implode(', ', $fields) . ' WHERE id = ?';
        $this->db->execute($sql, $params);

        return $this->findById($id);
    }

    public function delete(string $id): void
    {
        $tmpl = $this->findById($id);

        if ($tmpl['type'] === 'system' && $tmpl['isDefault'] === true) {
            $count = (int) $this->db->fetchColumn(
                "SELECT COUNT(*) FROM prompt_templates WHERE type = 'system' AND is_default = 1"
            );
            if ($count <= 1) {
                throw new AppException('FORBIDDEN', '不允许删除唯一的默认系统提示词模板');
            }
        }

        $this->db->execute('DELETE FROM prompt_templates WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setDefault(string $id): array
    {
        $tmpl = $this->findById($id);
        $now = gmdate('Y-m-d H:i:s');

        $this->db->transaction(static function (Database $db) use ($tmpl, $id, $now): void {
            $db->execute(
                'UPDATE prompt_templates SET is_default = 0, updated_at = ? WHERE type = ? AND is_default = 1',
                [$now, $tmpl['type']]
            );
            $db->execute(
                'UPDATE prompt_templates SET is_default = 1, updated_at = ? WHERE id = ?',
                [$now, $id]
            );
        });

        return $this->findById($id);
    }

    private function assertValidType(string $type): void
    {
        if (!in_array($type, self::VALID_TYPES, true)) {
            throw new AppException('INVALID_PROMPT_INPUT', '无效的 Prompt 模板类型');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'type' => (string) $row['type'],
            'content' => (string) $row['content'],
            'isDefault' => (int) $row['is_default'] === 1,
            'version' => (int) $row['version'],
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
    }
}
