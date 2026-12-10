<?php

declare(strict_types=1);

namespace App\Services\Spark;

final class HeapAnalyzer
{
    private const LEAK_PATTERNS = [
        ['pattern' => '/LevelChunk|ChunkHolder|RegionFile|AnvilChunk/i', 'risk' => 'high', 'reason' => '区块或区域文件对象大量驻留，常见于区块未卸载或异步加载堆积'],
        ['pattern' => '/Entity(?!Type)|TileEntity|BlockEntity|ServerPlayer|CraftPlayer/i', 'risk' => 'high', 'reason' => '实体、方块实体或玩家会话引用未及时释放，易引发内存膨胀'],
        ['pattern' => '/HashMap\$Node|ConcurrentHashMap\$Node|LinkedHashMap\$Entry|WeakHashMap\$Entry/i', 'risk' => 'medium', 'reason' => '集合节点占比较高，通常指向未设置淘汰上限的缓存容器'],
        ['pattern' => '/Cache|Session|Tracker|Registry|History|Snapshot/i', 'risk' => 'medium', 'reason' => '插件或模组缓存/会话管理类驻留较多，需核查清理机制'],
        ['pattern' => '/^(byte\[\]|char\[\]|\[B|\[C|java\.lang\.String)$/i', 'risk' => 'low', 'reason' => '原始字节/字符缓冲占比较高，可能受网络包、NBT 或日志缓冲影响'],
    ];

    /**
     * @param array<string, mixed> $rawData
     * @return array<string, mixed>
     */
    public function analyze(array $rawData): array
    {
        $entriesRaw = $rawData['entries'] ?? $rawData['data']['entries'] ?? [];
        if (!is_array($entriesRaw) || $entriesRaw === []) {
            return [
                'hasEntries' => false,
                'entryCount' => 0,
                'totalBytes' => 0,
                'totalMB' => 0.0,
                'totalInstances' => 0,
                'topEntries' => [],
                'packageBreakdown' => [],
                'leakSuspects' => [],
            ];
        }

        $parsed = [];
        $totalBytes = 0;
        $totalInstances = 0;

        foreach ($entriesRaw as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $type = trim((string) ($entry['type'] ?? 'unknown'));
            $size = max(0, (int) ($entry['size'] ?? 0));
            $instances = max(0, (int) ($entry['instances'] ?? 0));
            $order = (int) ($entry['order'] ?? ($idx + 1));

            $totalBytes += $size;
            $totalInstances += $instances;

            $displayType = $this->formatJvmType($type);
            $prefix = $this->extractPrefix($displayType);
            $leakInfo = $this->classifyLeakRisk($type, $displayType);

            $parsed[] = [
                'order' => $order,
                'type' => $type,
                'displayType' => $displayType,
                'instances' => $instances,
                'size' => $size,
                'sizeMB' => SparkNormalizer::bytesToMB($size),
                'prefix' => $prefix,
                'leakRisk' => $leakInfo['risk'],
                'leakReason' => $leakInfo['reason'],
            ];
        }

        usort($parsed, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);

        $topEntries = [];
        $prefixAgg = [];
        $leakSuspects = [];

        foreach ($parsed as $idx => $item) {
            $percent = $totalBytes > 0 ? round(($item['size'] / $totalBytes) * 100.0, 2) : 0.0;
            $instancePercent = $totalInstances > 0 ? round(($item['instances'] / $totalInstances) * 100.0, 2) : 0.0;

            $enriched = $item + [
                'percent' => $percent,
                'instancePercent' => $instancePercent,
            ];

            if ($idx < 30) {
                $topEntries[] = $enriched;
            }

            $prefix = $item['prefix'];
            if (!isset($prefixAgg[$prefix])) {
                $prefixAgg[$prefix] = [
                    'prefix' => $prefix,
                    'totalBytes' => 0,
                    'totalInstances' => 0,
                    'entryCount' => 0,
                ];
            }
            $prefixAgg[$prefix]['totalBytes'] += $item['size'];
            $prefixAgg[$prefix]['totalInstances'] += $item['instances'];
            $prefixAgg[$prefix]['entryCount']++;

            if ($item['leakRisk'] !== null && ($percent >= 2.0 || ($item['leakRisk'] === 'high' && $percent >= 0.5))) {
                $leakSuspects[] = $enriched;
            }
        }

        $packageBreakdown = array_values(array_map(static function (array $row) use ($totalBytes): array {
            return [
                'prefix' => $row['prefix'],
                'totalBytes' => $row['totalBytes'],
                'totalMB' => SparkNormalizer::bytesToMB($row['totalBytes']),
                'percent' => $totalBytes > 0 ? round(($row['totalBytes'] / $totalBytes) * 100.0, 2) : 0.0,
                'totalInstances' => $row['totalInstances'],
                'entryCount' => $row['entryCount'],
            ];
        }, $prefixAgg));

        usort($packageBreakdown, static fn (array $a, array $b): int => $b['totalBytes'] <=> $a['totalBytes']);

        return [
            'hasEntries' => true,
            'entryCount' => count($parsed),
            'totalBytes' => $totalBytes,
            'totalMB' => SparkNormalizer::bytesToMB($totalBytes),
            'totalInstances' => $totalInstances,
            'topEntries' => $topEntries,
            'packageBreakdown' => array_slice($packageBreakdown, 0, 20),
            'leakSuspects' => array_slice($leakSuspects, 0, 15),
        ];
    }

    private function formatJvmType(string $type): string
    {
        return match ($type) {
            '[B' => 'byte[]',
            '[C' => 'char[]',
            '[I' => 'int[]',
            '[J' => 'long[]',
            '[S' => 'short[]',
            '[Z' => 'boolean[]',
            '[F' => 'float[]',
            '[D' => 'double[]',
            default => (str_starts_with($type, '[L') && str_ends_with($type, ';'))
                ? substr($type, 2, -1) . '[]'
                : $type,
        };
    }

    private function extractPrefix(string $displayType): string
    {
        $clean = rtrim($displayType, '[]');
        if (!str_contains($clean, '.')) {
            return 'jvm.primitive';
        }
        $parts = explode('.', $clean);
        if (count($parts) >= 3) {
            return implode('.', array_slice($parts, 0, 3));
        }
        return implode('.', array_slice($parts, 0, 2));
    }

    /**
     * @return array{risk: ?string, reason: ?string}
     */
    private function classifyLeakRisk(string $rawType, string $displayType): array
    {
        foreach (self::LEAK_PATTERNS as $rule) {
            if (preg_match($rule['pattern'], $rawType) === 1 || preg_match($rule['pattern'], $displayType) === 1) {
                return ['risk' => $rule['risk'], 'reason' => $rule['reason']];
            }
        }
        return ['risk' => null, 'reason' => null];
    }
}
