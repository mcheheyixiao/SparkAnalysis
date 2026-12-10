<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\AppException;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\Admin\SettingsService;

final class RateLimitMiddleware
{
    private Database $db;
    private SettingsService $settings;
    private ?int $perMinuteOverride;
    private ?int $perDayOverride;

    public function __construct(
        ?Database $db = null,
        ?SettingsService $settings = null,
        ?int $perMinuteOverride = null,
        ?int $perDayOverride = null
    ) {
        $this->db = $db ?? Database::getInstance();
        $this->settings = $settings ?? new SettingsService($this->db);
        $this->perMinuteOverride = $perMinuteOverride;
        $this->perDayOverride = $perDayOverride;
    }

    public function handle(Request $request, callable $next): Response
    {
        $ipHash = Crypto::hashIp($request->clientIp());
        $this->checkPerMinute($ipHash);
        return $next($request);
    }

    public function checkPerMinute(string $clientIpHash, ?int $limitOverride = null): void
    {
        $limit = $limitOverride ?? $this->perMinuteOverride ?? $this->settings->getInt('publicRateLimitPerMinute', 5);
        $limit = min(max($limit, 1), 100);

        $this->consumeFixedWindow("public_min:{$clientIpHash}", $limit, 60, '请求过于频繁，请稍后再试');
    }

    public function checkPerDay(string $clientIpHash, ?int $limitOverride = null): void
    {
        $limit = $limitOverride ?? $this->perDayOverride ?? $this->settings->getInt('publicRateLimitPerDay', 30);
        $limit = min(max($limit, 1), 1000);

        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $count = (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM spark_reports WHERE client_ip_hash = ? AND created_at >= ?',
            [$clientIpHash, $since]
        );

        if ($count >= $limit) {
            throw new AppException('RATE_LIMIT_EXCEEDED', '今日分析次数已达上限，请明天再试');
        }
    }

    public function consumeFixedWindow(string $rateKey, int $limit, int $windowSeconds, string $message): void
    {
        $nowTs = time();
        $nowStr = gmdate('Y-m-d H:i:s', $nowTs);

        $allowed = $this->db->transaction(function (Database $db) use ($rateKey, $limit, $windowSeconds, $nowTs, $nowStr): bool {
            $driver = (string) $db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $selectSql = $driver === 'mysql'
                ? 'SELECT hit_count, window_start FROM rate_limits WHERE rate_key = ? FOR UPDATE'
                : 'SELECT hit_count, window_start FROM rate_limits WHERE rate_key = ?';

            $row = $db->fetchOne($selectSql, [$rateKey]);
            if ($row === null) {
                $db->execute(
                    'INSERT INTO rate_limits (rate_key, hit_count, window_start, updated_at) VALUES (?, 1, ?, ?)',
                    [$rateKey, $nowStr, $nowStr]
                );
                return true;
            }

            $windowStartTs = strtotime((string) $row['window_start'] . ' UTC') ?: 0;
            if (($nowTs - $windowStartTs) >= $windowSeconds) {
                $db->execute(
                    'UPDATE rate_limits SET hit_count = 1, window_start = ?, updated_at = ? WHERE rate_key = ?',
                    [$nowStr, $nowStr, $rateKey]
                );
                return true;
            }

            $hitCount = (int) $row['hit_count'];
            if ($hitCount >= $limit) {
                return false;
            }

            $db->execute(
                'UPDATE rate_limits SET hit_count = hit_count + 1, updated_at = ? WHERE rate_key = ?',
                [$nowStr, $rateKey]
            );
            return true;
        });

        if (!$allowed) {
            throw new AppException('RATE_LIMIT_EXCEEDED', $message);
        }
    }
}
