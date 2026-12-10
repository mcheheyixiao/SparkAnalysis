<?php

declare(strict_types=1);

namespace App\Services\Spark;

use App\Core\AppException;

final class SparkFetcher
{
    private SafeHttpClient $httpClient;
    private int $timeoutMs;
    private int $rawMaxBytes;
    private int $fullMaxBytes;

    public function __construct(
        ?SafeHttpClient $httpClient = null,
        int $timeoutMs = 10000,
        int $rawMaxBytes = 5242880,
        int $fullMaxBytes = 31457280
    ) {
        $this->httpClient = $httpClient ?? new SafeHttpClient();
        $this->timeoutMs = max(1000, $timeoutMs);
        $this->rawMaxBytes = max(1024, $rawMaxBytes);
        $this->fullMaxBytes = max(1024, $fullMaxBytes);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchRawMetadata(string $code): array
    {
        $validCode = UrlParser::validateCode($code);
        $url = 'https://spark.lucko.me/' . $validCode . '?raw=1';
        $data = $this->httpClient->getJson($url, $this->timeoutMs, $this->rawMaxBytes);
        if ($data === []) {
            throw new AppException('SPARK_RESPONSE_INVALID', 'spark 原始数据为空');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchFullData(string $code): array
    {
        $validCode = UrlParser::validateCode($code);
        $url = 'https://spark.lucko.me/' . $validCode . '?raw=1&full=true';
        $fullTimeoutMs = min(120000, max(30000, $this->timeoutMs * 3));
        $data = $this->httpClient->getJson($url, $fullTimeoutMs, $this->fullMaxBytes);
        if ($data === []) {
            throw new AppException('SPARK_RESPONSE_INVALID', 'spark 完整数据为空');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $fullJson
     * @return array<string, mixed>
     */
    public function mergeRawAndFull(array $rawData, array $fullJson): array
    {
        $merged = $rawData;

        foreach ($fullJson as $key => $value) {
            if ($key === 'metadata' && is_array($value) && isset($merged['metadata']) && is_array($merged['metadata'])) {
                $merged['metadata'] = self::mergeAssoc($merged['metadata'], $value);
                continue;
            }

            if ($key === 'data' && is_array($value) && isset($merged['data']) && is_array($merged['data'])) {
                $merged['data'] = self::mergeAssoc($merged['data'], $value);
                continue;
            }

            if (!isset($merged[$key]) || $merged[$key] === [] || $merged[$key] === null) {
                $merged[$key] = $value;
                continue;
            }

            if (in_array($key, ['threads', 'entries', 'classSources', 'methodSources', 'lineSources', 'timeWindows'], true) && is_array($value) && $value !== []) {
                $merged[$key] = $value;
            }
        }

        return $merged;
    }

    /**
     * 严格按 lucko/spark proto3 JSON 结构判定报告类型，严禁使用 sources 作为 sampler 判据。
     *
     * @param array<string, mixed> $data
     * @return 'sampler'|'heap'|'health'|'unknown'
     */
    public static function detectReportType(array $data): string
    {
        $payload = isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
        $metadata = is_array($payload['metadata'] ?? null)
            ? $payload['metadata']
            : (is_array($data['metadata'] ?? null) ? $data['metadata'] : []);

        // 1. Sampler 判据：threads / *Sources / timeWindows 或 sampler 专属 metadata 字段
        $hasSamplerTrees = (isset($payload['threads']) && is_array($payload['threads']) && $payload['threads'] !== [])
            || (isset($payload['classSources']) && is_array($payload['classSources']))
            || (isset($payload['methodSources']) && is_array($payload['methodSources']))
            || (isset($payload['lineSources']) && is_array($payload['lineSources']))
            || (isset($payload['timeWindows']) && is_array($payload['timeWindows']));

        $hasSamplerMetadata = array_key_exists('samplerMode', $metadata)
            || array_key_exists('samplerEngine', $metadata)
            || array_key_exists('dataAggregator', $metadata)
            || array_key_exists('numberOfTicks', $metadata);

        if ($hasSamplerTrees || $hasSamplerMetadata) {
            return 'sampler';
        }

        // 2. Heap 判据：entries（或 data.entries）
        if (
            (isset($data['entries']) && is_array($data['entries']))
            || (isset($payload['entries']) && is_array($payload['entries']))
        ) {
            return 'heap';
        }

        // 若未含 entries 的 heap raw 元数据显式声明了 reportType/type=heap，优先于 health 回退
        $explicitType = self::extractExplicitReportType($data, $payload, $metadata);
        if ($explicitType === 'heap') {
            return 'heap';
        }

        // 3. Health 判据：metadata.generatedTime + platformStatistics / timeWindowStatistics / systemStatistics
        $hasGeneratedTime = isset($metadata['generatedTime']) || isset($payload['generatedTime']);
        $hasHealthStats = isset($metadata['platformStatistics'])
            || isset($metadata['systemStatistics'])
            || isset($payload['platformStatistics'])
            || isset($payload['timeWindowStatistics'])
            || isset($payload['systemStatistics']);

        if ($hasGeneratedTime && $hasHealthStats) {
            return 'health';
        }

        // 4. 显式 type 回退
        if ($explicitType !== null) {
            return $explicitType;
        }

        return 'unknown';
    }

    public static function shouldFetchFull(string $reportType): bool
    {
        return $reportType !== 'health';
    }

    /**
     * @param array<string, mixed> $data
     * @return array{platform: ?string, minecraftVersion: ?string, sparkVersion: ?string, serverBrand: ?string, sparkDataVersion: ?int, durationSeconds: ?int}
     */
    public static function extractServerSummary(array $data): array
    {
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $platformMeta = self::resolvePlatformMetadata($data, $metadata);

        $startTime = self::toIntOrNull($metadata['startTime'] ?? $data['startTime'] ?? null);
        $endTime = self::toIntOrNull($metadata['endTime'] ?? $data['endTime'] ?? null);
        $durationSeconds = null;
        if ($startTime !== null && $endTime !== null && $endTime >= $startTime) {
            $durationSeconds = (int) round(($endTime - $startTime) / 1000);
        } elseif (isset($metadata['durationSeconds']) && is_numeric($metadata['durationSeconds'])) {
            $durationSeconds = (int) round((float) $metadata['durationSeconds']);
        }

        return [
            'platform' => $platformMeta['name'],
            'minecraftVersion' => $platformMeta['minecraftVersion'],
            'sparkVersion' => $platformMeta['sparkVersion'],
            'serverBrand' => $platformMeta['brand'],
            'sparkDataVersion' => $platformMeta['sparkDataVersion'],
            'durationSeconds' => $durationSeconds,
        ];
    }

    /**
     * 优先从 metadata.platformMetadata 提取服务端与版本信息，避免把 sparkDataVersion(如 2) 当成 sparkVersion。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $metadata
     * @return array{type: string, name: ?string, version: ?string, minecraftVersion: ?string, sparkVersion: ?string, brand: ?string, sparkDataVersion: ?int}
     */
    public static function resolvePlatformMetadata(array $data, array $metadata): array
    {
        $pm = [];
        if (is_array($metadata['platformMetadata'] ?? null)) {
            $pm = $metadata['platformMetadata'];
        } elseif (is_array($data['platformMetadata'] ?? null)) {
            $pm = $data['platformMetadata'];
        } elseif (is_array($metadata['platform'] ?? null)) {
            $pm = $metadata['platform'];
        } elseif (is_array($data['platform'] ?? null)) {
            $pm = $data['platform'];
        }

        $rawType = $pm['type'] ?? $metadata['platformType'] ?? null;
        $type = match (true) {
            $rawType === 0 || (is_string($rawType) && strtoupper($rawType) === 'SERVER') => 'server',
            $rawType === 1 || (is_string($rawType) && strtoupper($rawType) === 'CLIENT') => 'client',
            $rawType === 2 || (is_string($rawType) && strtoupper($rawType) === 'PROXY') => 'proxy',
            is_string($rawType) && trim($rawType) !== '' => strtolower(trim($rawType)),
            default => 'unknown',
        };

        $name = self::nonEmptyString($pm['name'] ?? (is_string($metadata['platform'] ?? null) ? $metadata['platform'] : null));
        $version = self::nonEmptyString($pm['version'] ?? null);
        $mcVersion = self::nonEmptyString($pm['minecraftVersion'] ?? $metadata['minecraftVersion'] ?? null);
        $brand = self::nonEmptyString($pm['brand'] ?? $metadata['serverBrand'] ?? $metadata['brand'] ?? $name);

        $sparkDataVersion = self::toIntOrNull($pm['sparkDataVersion'] ?? $metadata['sparkDataVersion'] ?? $data['sparkDataVersion'] ?? null);
        $sparkVersion = null;

        $candidates = [
            $pm['sparkVersion'] ?? null,
            $metadata['sparkVersion'] ?? null,
            $data['sparkVersion'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }
            if (self::looksLikeFormatVersion($candidate)) {
                $sparkDataVersion ??= (int) $candidate;
                continue;
            }
            $str = self::nonEmptyString($candidate);
            if ($str !== null && $sparkVersion === null) {
                $sparkVersion = $str;
            }
        }

        if ($sparkVersion === null) {
            $sparkVersion = self::extractSparkVersionFromSources($metadata['sources'] ?? $data['sources'] ?? null);
        }

        return [
            'type' => $type,
            'name' => $name,
            'version' => $version,
            'minecraftVersion' => $mcVersion,
            'sparkVersion' => $sparkVersion,
            'brand' => $brand,
            'sparkDataVersion' => $sparkDataVersion,
        ];
    }

    private static function looksLikeFormatVersion(mixed $val): bool
    {
        if (is_int($val)) {
            return true;
        }
        if (is_string($val) && preg_match('/^\d{1,2}$/', trim($val)) === 1) {
            return true;
        }
        return false;
    }

    private static function extractSparkVersionFromSources(mixed $sources): ?string
    {
        if (!is_array($sources)) {
            return null;
        }
        if (isset($sources['spark']) && is_array($sources['spark'])) {
            return self::nonEmptyString($sources['spark']['version'] ?? null);
        }
        foreach ($sources as $key => $item) {
            if (is_string($key) && strtolower($key) === 'spark' && is_array($item)) {
                return self::nonEmptyString($item['version'] ?? null);
            }
            if (is_array($item) && strtolower((string) ($item['name'] ?? '')) === 'spark') {
                return self::nonEmptyString($item['version'] ?? null);
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $metadata
     * @return 'sampler'|'heap'|'health'|null
     */
    private static function extractExplicitReportType(array $data, array $payload, array $metadata): ?string
    {
        $candidates = [
            $data['reportType'] ?? null,
            $data['type'] ?? null,
            $payload['reportType'] ?? null,
            $payload['type'] ?? null,
            $metadata['reportType'] ?? null,
            $metadata['type'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $lower = strtolower(trim($candidate));
            if (in_array($lower, ['sampler', 'heap', 'health'], true)) {
                return $lower;
            }
        }

        return null;
    }

    /**
     * @param array<string|int, mixed> $base
     * @param array<string|int, mixed> $override
     * @return array<string|int, mixed>
     */
    private static function mergeAssoc(array $base, array $override): array
    {
        foreach ($override as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && !array_is_list($v) && !array_is_list($base[$k])) {
                $base[$k] = self::mergeAssoc($base[$k], $v);
            } elseif ($v !== null && $v !== []) {
                $base[$k] = $v;
            } elseif (!array_key_exists($k, $base)) {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : null;
    }

    private static function toIntOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) || (is_string($value) && is_numeric($value))) {
            return (int) $value;
        }
        return null;
    }
}
