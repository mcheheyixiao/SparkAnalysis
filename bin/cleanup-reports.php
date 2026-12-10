<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Core/Autoload.php';

use App\Core\Database;
use App\Core\Env;
use App\Services\Admin\SettingsService;

$rootDir = dirname(__DIR__);
Env::load($rootDir . '/.env');

$days = null;
$dryRun = false;

foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--days=')) {
        $raw = substr($arg, 7);
        if (preg_match('/^\d+$/', $raw) !== 1) {
            fwrite(STDERR, "Invalid --days value: {$raw}\n");
            exit(1);
        }
        $days = (int) $raw;
    }
}

$db = Database::getInstance();
if ($days === null) {
    $settings = new SettingsService($db);
    $days = $settings->getInt('autoCleanupDays', 30);
}

if ($days < 0 || $days > 3650) {
    fwrite(STDERR, "Invalid days range: {$days}\n");
    exit(1);
}

$now = gmdate('Y-m-d H:i:s');
$cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));

if ($days === 0) {
    $matched = (int) $db->fetchColumn(
        'SELECT COUNT(*) FROM spark_reports WHERE expires_at IS NOT NULL AND expires_at < ?',
        [$now]
    );
    $deleted = 0;
    if (!$dryRun && $matched > 0) {
        $deleted = $db->execute(
            'DELETE FROM spark_reports WHERE expires_at IS NOT NULL AND expires_at < ?',
            [$now]
        );
    }
} else {
    $matched = (int) $db->fetchColumn(
        'SELECT COUNT(*) FROM spark_reports WHERE created_at < ? OR (expires_at IS NOT NULL AND expires_at < ?)',
        [$cutoff, $now]
    );
    $deleted = 0;
    if (!$dryRun && $matched > 0) {
        $deleted = $db->execute(
            'DELETE FROM spark_reports WHERE created_at < ? OR (expires_at IS NOT NULL AND expires_at < ?)',
            [$cutoff, $now]
        );
    }
}

$rateLimitCutoff = gmdate('Y-m-d H:i:s', time() - 86400);
$rateLimitsDeleted = 0;
if (!$dryRun) {
    $rateLimitsDeleted = $db->execute(
        'DELETE FROM rate_limits WHERE window_start < ?',
        [$rateLimitCutoff]
    );
}

echo sprintf(
    "[cleanup] days=%d dryRun=%s matched=%d deleted=%d rateLimitsDeleted=%d\n",
    $days,
    $dryRun ? 'true' : 'false',
    $matched,
    $deleted,
    $rateLimitsDeleted
);
