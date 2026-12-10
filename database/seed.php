<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Core/Autoload.php';

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Env;
use App\Services\Admin\SettingsService;
use App\Support\Uuid;

$rootDir = dirname(__DIR__);
Env::load($rootDir . '/.env');

$initSchema = in_array('--init-schema', $argv ?? [], true);
$db = Database::getInstance();

if ($initSchema) {
    $schemaPath = $rootDir . '/database/schema.sql';
    if (!is_file($schemaPath)) {
        fwrite(STDERR, "Schema file not found: {$schemaPath}\n");
        exit(1);
    }
    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        fwrite(STDERR, "Failed to read schema.sql\n");
        exit(1);
    }
    $sqlNoComments = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    $statements = array_filter(
        array_map('trim', explode(';', $sqlNoComments)),
        static fn (string $s): bool => $s !== ''
    );
    foreach ($statements as $stmt) {
        $db->pdo()->exec($stmt);
    }
    echo "[seed] Schema initialized.\n";
}

$now = gmdate('Y-m-d H:i:s');

// 1. Default admin user
$username = Env::get('DEFAULT_ADMIN_USERNAME', 'admin') ?? 'admin';
$password = Env::get('DEFAULT_ADMIN_PASSWORD', 'change_me_now') ?? 'change_me_now';

$existingAdmin = $db->fetchOne('SELECT id FROM admin_users WHERE username = ? LIMIT 1', [$username]);
if ($existingAdmin === null) {
    $db->execute(
        'INSERT INTO admin_users (id, username, password_hash, role, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)',
        [Uuid::v4(), $username, Crypto::hashPassword($password), 'superadmin', $now, $now]
    );
    echo "[seed] Admin user created: {$username}\n";
} else {
    echo "[seed] Admin user exists: {$username}\n";
}

// 2. Default 13 system settings
$settingsInserted = 0;
foreach (SettingsService::SCHEMA as $key => $spec) {
    $defaultVal = $spec['type'] === 'bool'
        ? ($spec['default'] ? 'true' : 'false')
        : (string) $spec['default'];

    $exists = $db->fetchOne('SELECT id FROM system_settings WHERE setting_key = ? LIMIT 1', [$key]);
    if ($exists === null) {
        $db->execute(
            'INSERT INTO system_settings (id, setting_key, setting_value, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
            [Uuid::v4(), $key, $defaultVal, $now, $now]
        );
        $settingsInserted++;
    }
}
echo "[seed] System settings ready (inserted {$settingsInserted}, total " . count(SettingsService::SCHEMA) . ").\n";

// 3. Default AI setting placeholder
$aiCount = (int) $db->fetchColumn('SELECT COUNT(*) FROM ai_settings');
if ($aiCount === 0) {
    $db->execute(
        'INSERT INTO ai_settings (id, provider, base_url, api_key_encrypted, model, temperature, max_tokens, timeout_ms, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)',
        [Uuid::v4(), 'deepseek', 'https://api.deepseek.com', '', 'deepseek-v4-pro', 0.30, 4096, 60000, $now, $now]
    );
    echo "[seed] Default AI setting created (disabled).\n";
} else {
    echo "[seed] AI setting exists.\n";
}

// 4. Default 5 prompt templates from Prompt/
$promptDir = $rootDir . '/Prompt';
$promptFiles = [
    ['name' => 'Default System Prompt', 'type' => 'system', 'file' => 'Default System Prompt.md'],
    ['name' => 'Default User Prompt', 'type' => 'user', 'file' => 'Default User Prompt.md'],
    ['name' => 'Default JSON Schema', 'type' => 'json_schema', 'file' => 'Default JSON Schema Prompt.md'],
    ['name' => 'Default Beginner Explanation', 'type' => 'beginner', 'file' => 'Default Beginner Explanation.md'],
    ['name' => 'Default Advanced Diagnosis', 'type' => 'advanced', 'file' => 'Default Advanced Diagnosis Prompt.md'],
];

foreach ($promptFiles as $item) {
    $filePath = $promptDir . '/' . $item['file'];
    if (!is_file($filePath)) {
        fwrite(STDERR, "[seed] Warning: Prompt file missing: {$filePath}\n");
        continue;
    }

    $content = trim((string) file_get_contents($filePath));
    $existing = $db->fetchOne(
        'SELECT id, content FROM prompt_templates WHERE type = ? AND is_default = 1 LIMIT 1',
        [$item['type']]
    );

    if ($existing === null) {
        $db->execute(
            'INSERT INTO prompt_templates (id, name, type, content, is_default, version, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 1, ?, ?)',
            [Uuid::v4(), $item['name'], $item['type'], $content, $now, $now]
        );
        echo "[seed] Prompt created: {$item['name']} ({$item['type']})\n";
    } elseif ((string) $existing['content'] !== $content) {
        $db->execute(
            'UPDATE prompt_templates SET name = ?, content = ?, version = version + 1, updated_at = ? WHERE id = ?',
            [$item['name'], $content, $now, (string) $existing['id']]
        );
        echo "[seed] Prompt updated: {$item['name']} ({$item['type']})\n";
    } else {
        echo "[seed] Prompt unchanged: {$item['name']} ({$item['type']})\n";
    }
}

echo "[seed] Done.\n";
