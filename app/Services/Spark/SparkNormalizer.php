<?php

declare(strict_types=1);

namespace App\Services\Spark;

final class SparkNormalizer
{
    public const SCHEMA_VERSION = 3;
    private const MAX_TREE_DEPTH = 128;
    private const MAX_INDEXED_NODES = 20000;
    private const MAX_UI_TREE_NODES_CORE = 800;
    private const MAX_UI_TREE_NODES_WORKER = 200;
    private const MAX_ACTIVE_INTERACTIVE_THREADS = 15;
    private const MAX_IDLE_THREAD_SUMMARIES = 30;

    private const GENERIC_SOURCES = [
        'minecraft',
        'forge',
        'neoforge',
        'fabric',
        'paper',
        'spigot',
        'java',
        'library',
        'unknown',
    ];

    private const LOADER_SOURCES = [
        'forge',
        'neoforge',
        'fabric',
        'paper',
        'spigot',
        'bukkit',
        'purpur',
        'sponge',
        'quilt',
    ];

    private const MIXIN_METHOD_PATTERN = '/^(?:handler|redirect|modifyArg|modifyArgs|modifyVariable|modifyConstant|modifyReturnValue|modifyExpressionValue|modifyReceiver|wrapOperation|wrapMethod|wrapWithCondition|localvar|overwrite)\$[a-z0-9]{4,8}\$([a-z0-9_.-]+?)\$/i';

    private const IDLE_METHOD_PREFIXES = [
        'jdk.internal.misc.Unsafe.park',
        'sun.misc.Unsafe.park',
        'java.util.concurrent.locks.LockSupport.park',
        'java.lang.Object.wait',
        'java.lang.Thread.sleep',
        'java.lang.Thread.onSpinWait',
        'io.netty.channel.epoll.Native.epollWait',
        'io.netty.channel.kqueue.Native.keventWait',
        'sun.nio.ch.EPoll.wait',
        'sun.nio.ch.WEPoll.wait',
        'sun.nio.ch.KQueue.poll',
        'sun.nio.ch.Net.poll',
        'sun.nio.ch.Net.accept',
        'sun.nio.ch.WindowsSelectorImpl$SubSelector.poll0',
        'sun.nio.ch.PollArrayWrapper.poll0',
        'sun.nio.ch.SocketDispatcher.read',
        'sun.nio.fs.WindowsNativeDispatcher.GetQueuedCompletionStatus',
        'sun.nio.fs.LinuxWatchService$Poller.poll',
        'sun.nio.fs.BSDWatchService$Poller.poll',
        'sun.nio.fs.UnixNativeDispatcher.read',
        'java.lang.ref.Reference.waitForReferencePendingList',
        'java.lang.ref.ReferenceQueue.remove',
        'jdk.internal.misc.Signal.dispatch',
        'java.net.PlainSocketImpl.socketAccept',
        'java.net.SocketInputStream.socketRead',
        'java.util.concurrent.SynchronousQueue.poll',
        'java.util.concurrent.LinkedBlockingQueue.take',
        'java.util.concurrent.ArrayBlockingQueue.take',
        'java.util.concurrent.DelayQueue.take',
    ];

    /**
     * @param array<string, mixed> $rawData
     * @return array<string, mixed>
     */
    public function normalize(string $code, array $rawData, string $reportType = 'unknown'): array
    {
        $resolvedType = $reportType !== 'unknown' && $reportType !== ''
            ? $reportType
            : SparkFetcher::detectReportType($rawData);

        $metadata = is_array($rawData['metadata'] ?? null) ? $rawData['metadata'] : [];
        $platformStats = $this->resolveSection($rawData, $metadata, 'platformStatistics');
        $systemStats = $this->resolveSection($rawData, $metadata, 'systemStatistics');
        $serverConfigs = $this->resolveSection($rawData, $metadata, 'serverConfigurations');

        $platformMetadata = SparkFetcher::resolvePlatformMetadata($rawData, $metadata);
        $provenance = [];
        $limitations = [];

        $timing = $this->normalizeTiming($rawData, $metadata, $platformStats, $provenance);
        $onlineMode = $this->resolveOnlineMode($rawData, $metadata, $platformStats, $serverConfigs);
        $players = $this->normalizePlayers($platformStats, $rawData, $metadata);

        $server = [
            'platform' => $platformMetadata['name'],
            'platformType' => $platformMetadata['type'],
            'platformVersion' => $platformMetadata['version'],
            'minecraftVersion' => $platformMetadata['minecraftVersion'],
            'sparkVersion' => $platformMetadata['sparkVersion'],
            'serverBrand' => $platformMetadata['brand'],
            'sparkDataVersion' => $platformMetadata['sparkDataVersion'],
            'onlineMode' => $onlineMode,
            'players' => $players,
            'platformMetadata' => $platformMetadata,
        ];

        $windows = $this->normalizeWindows($rawData, $metadata, $timing['durationSeconds']);
        $tps = $this->normalizeTps($platformStats, $windows, $provenance);
        $mspt = $this->normalizeMspt($platformStats, $windows, $provenance);
        $memory = $this->normalizeMemory($platformStats, $systemStats, $provenance);
        $gc = $this->normalizeGc($platformStats, $systemStats, $resolvedType, $provenance);
        $ping = $this->normalizePing($platformStats, $provenance);
        $cpu = $this->normalizeCpu($systemStats, $provenance);
        $world = $this->normalizeWorld($platformStats, $provenance);
        $normalizedSystemStats = $this->normalizeSystemStatistics($systemStats, $cpu, $provenance);
        $parsedConfigs = $this->normalizeServerConfigurations($serverConfigs);

        $platformType = (string) ($platformMetadata['type'] ?? 'unknown');
        $profiler = $this->normalizeProfiler(
            $rawData,
            $metadata,
            $resolvedType,
            $windows,
            $provenance,
            $limitations,
            $platformType
        );

        $heap = null;
        if ($resolvedType === 'heap' || isset($rawData['entries']) || isset($rawData['data']['entries'])) {
            $heap = (new HeapAnalyzer())->analyze($rawData);
        }

        if ($tps['latest'] === null && $tps['mean'] === null && $mspt['mean'] === null) {
            $limitations[] = '缺少 TPS 与 MSPT 指标，无法直接判定主线程是否发生卡顿。';
        }
        if ($resolvedType === 'sampler' && ($profiler['threads'] ?? []) === []) {
            $limitations[] = 'sampler 报告未包含线程采样树（可能未抓取 full 数据或采样为空）。';
        }
        if (($gc['platform']['collectors'] ?? []) === [] && ($gc['system']['collectors'] ?? []) === []) {
            $limitations[] = '缺少 GC 统计数据，无法评估垃圾回收暂停影响。';
        } elseif (($gc['platform']['collectors'] ?? []) === [] && ($gc['system']['collectors'] ?? []) !== []) {
            $limitations[] = '仅包含 JVM 启动至今累计 GC（uptime 口径），无法精确区分本次采样期内的 GC 增量。';
        }

        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'code' => $code,
            'reportType' => $resolvedType,
            'server' => $server,
            'timing' => $timing,
            'health' => [
                'tps' => $tps,
                'mspt' => $mspt,
                'memory' => $memory,
                'gc' => $gc,
                'ping' => $ping,
                'cpu' => $cpu,
            ],
            'world' => $world,
            'systemStatistics' => $normalizedSystemStats,
            'serverConfigurations' => $parsedConfigs,
            'metrics' => [
                'windows' => $windows,
            ],
            'profiler' => $profiler,
            'heap' => $heap,
            'metricProvenance' => $provenance,
            'limitations' => array_values(array_unique($limitations)),
        ];
    }

    public static function bytesToMB(int|float $bytes): float
    {
        return round((float) $bytes / 1048576.0, 2);
    }

    /**
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function resolveSection(array $rawData, array $metadata, string $key): array
    {
        if (is_array($metadata[$key] ?? null)) {
            return $metadata[$key];
        }
        if (is_array($rawData[$key] ?? null)) {
            return $rawData[$key];
        }
        return [];
    }

    /**
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $platformStats
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, mixed>
     */
    private function normalizeTiming(array $rawData, array $metadata, array $platformStats, array &$provenance): array
    {
        $startTime = $this->toIntOrNull($metadata['startTime'] ?? $rawData['startTime'] ?? null);
        $endTime = $this->toIntOrNull($metadata['endTime'] ?? $rawData['endTime'] ?? null);
        $generatedTime = $this->toIntOrNull($metadata['generatedTime'] ?? $rawData['generatedTime'] ?? null);

        $durationSeconds = null;
        if ($startTime !== null && $endTime !== null && $endTime >= $startTime) {
            $durationSeconds = round(($endTime - $startTime) / 1000.0, 2);
            $provenance['timing.durationSeconds'] = [
                'unit' => 's',
                'rawPath' => 'metadata.endTime - metadata.startTime',
                'timeScope' => 'sample',
                'estimated' => false,
            ];
        } elseif (isset($metadata['durationSeconds']) && is_numeric($metadata['durationSeconds'])) {
            $durationSeconds = round((float) $metadata['durationSeconds'], 2);
            $provenance['timing.durationSeconds'] = [
                'unit' => 's',
                'rawPath' => 'metadata.durationSeconds',
                'timeScope' => 'sample',
                'estimated' => false,
            ];
        }

        $uptimeRaw = $this->toFloatOrNull($platformStats['uptime'] ?? null);
        $uptimeSeconds = null;
        if ($uptimeRaw !== null && $uptimeRaw >= 0) {
            $uptimeSeconds = round($uptimeRaw / 1000.0, 2);
            $provenance['timing.uptimeSeconds'] = [
                'unit' => 's',
                'rawPath' => 'metadata.platformStatistics.uptime',
                'timeScope' => 'uptime',
                'estimated' => false,
            ];
        }

        return [
            'startTime' => $startTime,
            'endTime' => $endTime,
            'generatedTime' => $generatedTime,
            'durationSeconds' => $durationSeconds,
            'uptimeSeconds' => $uptimeSeconds,
        ];
    }

    /**
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $platformStats
     * @param array<string, mixed> $serverConfigs
     */
    private function resolveOnlineMode(array $rawData, array $metadata, array $platformStats, array $serverConfigs): ?bool
    {
        $candidates = [
            $platformStats['onlineMode'] ?? null,
            $metadata['onlineMode'] ?? null,
            $rawData['onlineMode'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if (is_bool($candidate)) {
                return $candidate;
            }
            if (is_string($candidate)) {
                $lower = strtolower(trim($candidate));
                if ($lower === 'true' || $lower === '1') {
                    return true;
                }
                if ($lower === 'false' || $lower === '0') {
                    return false;
                }
            }
            if (is_int($candidate)) {
                if ($candidate === 1) {
                    return true;
                }
                if ($candidate === 0) {
                    return false;
                }
            }
        }

        if (isset($serverConfigs['server.properties']) && is_string($serverConfigs['server.properties'])) {
            if (preg_match('/^\s*online-mode\s*=\s*(true|false)\s*$/mi', $serverConfigs['server.properties'], $m) === 1) {
                return strtolower($m[1]) === 'true';
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $platformStats
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $metadata
     * @return array{count: ?int, max: ?int}
     */
    private function normalizePlayers(array $platformStats, array $rawData, array $metadata): array
    {
        $players = $platformStats['players'] ?? $metadata['players'] ?? $rawData['players'] ?? null;
        if (is_array($players)) {
            return [
                'count' => $this->toIntOrNull($players['count'] ?? $players['online'] ?? null),
                'max' => $this->toIntOrNull($players['max'] ?? null),
            ];
        }
        if (is_int($players) || (is_string($players) && is_numeric($players))) {
            return [
                'count' => (int) $players,
                'max' => null,
            ];
        }

        return ['count' => null, 'max' => null];
    }

    /**
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $metadata
     * @return list<array<string, mixed>>
     */
    private function normalizeWindows(array $rawData, array $metadata, ?float $durationSeconds): array
    {
        $rawStats = $rawData['timeWindowStatistics'] ?? $metadata['timeWindowStatistics'] ?? null;
        $rawTimeWindows = $rawData['timeWindows'] ?? $metadata['timeWindows'] ?? null;

        $windows = [];
        if (is_array($rawStats) && $rawStats !== []) {
            $idx = 0;
            foreach ($rawStats as $key => $stat) {
                if (!is_array($stat)) {
                    continue;
                }
                $startTime = $this->toIntOrNull($stat['startTime'] ?? null);
                $endTime = $this->toIntOrNull($stat['endTime'] ?? null);
                $durationMs = $this->toFloatOrNull($stat['duration'] ?? null);
                if ($durationMs === null && $startTime !== null && $endTime !== null && $endTime >= $startTime) {
                    $durationMs = (float) ($endTime - $startTime);
                }

                $windows[] = [
                    'index' => $idx,
                    'id' => is_int($key) ? $key : $idx,
                    'ticks' => $this->toIntOrNull($stat['ticks'] ?? null),
                    'tps' => $this->toFloatOrNull($stat['tps'] ?? null),
                    'msptMedian' => $this->toFloatOrNull($stat['msptMedian'] ?? null),
                    'msptMax' => $this->toFloatOrNull($stat['msptMax'] ?? null),
                    'cpuProcess' => $this->toFloatOrNull($stat['cpuProcess'] ?? null),
                    'cpuSystem' => $this->toFloatOrNull($stat['cpuSystem'] ?? null),
                    'players' => $this->toNonNegativeIntOrNull($stat['players'] ?? null),
                    'entities' => $this->toNonNegativeIntOrNull($stat['entities'] ?? null),
                    'tileEntities' => $this->toNonNegativeIntOrNull($stat['tileEntities'] ?? null),
                    'chunks' => $this->toNonNegativeIntOrNull($stat['chunks'] ?? null),
                    'startTime' => $startTime,
                    'endTime' => $endTime,
                    'duration' => $durationMs,
                ];
                $idx++;
            }
            return $windows;
        }

        if (is_array($rawTimeWindows) && $rawTimeWindows !== []) {
            $count = count($rawTimeWindows);
            $perWindowMs = $durationSeconds !== null && $count > 0 ? round(($durationSeconds * 1000.0) / $count, 2) : null;
            foreach (array_values($rawTimeWindows) as $idx => $item) {
                $id = is_array($item) ? ($item['id'] ?? $idx) : $item;
                $windows[] = [
                    'index' => $idx,
                    'id' => is_numeric($id) ? (int) $id : $idx,
                    'ticks' => is_array($item) ? $this->toIntOrNull($item['ticks'] ?? null) : null,
                    'tps' => is_array($item) ? $this->toFloatOrNull($item['tps'] ?? null) : null,
                    'msptMedian' => is_array($item) ? $this->toFloatOrNull($item['msptMedian'] ?? null) : null,
                    'msptMax' => is_array($item) ? $this->toFloatOrNull($item['msptMax'] ?? null) : null,
                    'cpuProcess' => is_array($item) ? $this->toFloatOrNull($item['cpuProcess'] ?? null) : null,
                    'cpuSystem' => is_array($item) ? $this->toFloatOrNull($item['cpuSystem'] ?? null) : null,
                    'players' => is_array($item) ? $this->toIntOrNull($item['players'] ?? null) : null,
                    'entities' => is_array($item) ? $this->toIntOrNull($item['entities'] ?? null) : null,
                    'tileEntities' => is_array($item) ? $this->toIntOrNull($item['tileEntities'] ?? null) : null,
                    'chunks' => is_array($item) ? $this->toIntOrNull($item['chunks'] ?? null) : null,
                    'startTime' => is_array($item) ? $this->toIntOrNull($item['startTime'] ?? null) : null,
                    'endTime' => is_array($item) ? $this->toIntOrNull($item['endTime'] ?? null) : null,
                    'duration' => is_array($item) ? ($this->toFloatOrNull($item['duration'] ?? null) ?? $perWindowMs) : $perWindowMs,
                ];
            }
        }

        return $windows;
    }

    /**
     * @param array<string, mixed> $platformStats
     * @param list<array<string, mixed>> $windows
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, ?float>
     */
    private function normalizeTps(array $platformStats, array $windows, array &$provenance): array
    {
        $tps = is_array($platformStats['tps'] ?? null) ? $platformStats['tps'] : [];
        $last10s = $this->toFloatOrNull($tps['last10s'] ?? null);
        $last1m = $this->toFloatOrNull($tps['last1m'] ?? $tps['1m'] ?? null);
        $last5m = $this->toFloatOrNull($tps['last5m'] ?? $tps['5m'] ?? null);
        $last15m = $this->toFloatOrNull($tps['last15m'] ?? $tps['15m'] ?? null);

        $latest = $last1m ?? $last10s ?? $last5m ?? $last15m;
        $values = array_values(array_filter([$last1m, $last5m, $last15m], static fn (?float $v): bool => $v !== null));
        $mean = $values !== [] ? round(array_sum($values) / count($values), 4) : null;

        if ($latest !== null) {
            $provenance['health.tps'] = [
                'unit' => 'tps',
                'rawPath' => 'metadata.platformStatistics.tps',
                'timeScope' => 'rolling',
                'estimated' => false,
            ];
        } elseif ($windows !== []) {
            $winTps = array_values(array_filter(array_map(static fn (array $w): ?float => $w['tps'], $windows), static fn (?float $v): bool => $v !== null));
            if ($winTps !== []) {
                $lastVal = end($winTps);
                $latest = $lastVal !== false ? $lastVal : null;
                $mean = round(array_sum($winTps) / count($winTps), 4);
                $provenance['health.tps'] = [
                    'unit' => 'tps',
                    'rawPath' => 'timeWindowStatistics[].tps',
                    'timeScope' => 'sample',
                    'estimated' => false,
                ];
            }
        }

        return [
            'latest' => $latest !== null ? round($latest, 4) : null,
            'mean' => $mean,
            'last10s' => $last10s,
            'last1m' => $last1m,
            'last5m' => $last5m,
            'last15m' => $last15m,
        ];
    }

    /**
     * @param array<string, mixed> $platformStats
     * @param list<array<string, mixed>> $windows
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, mixed>
     */
    private function normalizeMspt(array $platformStats, array $windows, array &$provenance): array
    {
        $mspt = is_array($platformStats['mspt'] ?? null) ? $platformStats['mspt'] : [];
        $last1m = is_array($mspt['last1m'] ?? null) ? $mspt['last1m'] : [];
        $last5m = is_array($mspt['last5m'] ?? null) ? $mspt['last5m'] : [];

        $mean = $this->toFloatOrNull($last1m['mean'] ?? $last5m['mean'] ?? $mspt['mean'] ?? null);
        $median = $this->toFloatOrNull($last1m['median'] ?? $last5m['median'] ?? $mspt['median'] ?? null);
        $p95 = $this->toFloatOrNull($last1m['percentile95'] ?? $last5m['percentile95'] ?? $mspt['percentile95'] ?? $mspt['p95'] ?? null);
        $min = $this->toFloatOrNull($last1m['min'] ?? $last5m['min'] ?? $mspt['min'] ?? null);

        $sampleMaxCandidates = array_filter([
            $this->toFloatOrNull($last1m['max'] ?? null),
        ], static fn (?float $v): bool => $v !== null);

        $winMedians = [];
        foreach ($windows as $win) {
            if ($win['msptMedian'] !== null) {
                $winMedians[] = $win['msptMedian'];
            }
            if ($win['msptMax'] !== null) {
                $sampleMaxCandidates[] = $win['msptMax'];
            }
        }

        // 优先取采样窗口内峰值，避免采样前 5 分钟的历史峰值污染当前采样结果
        $sampleMax = $sampleMaxCandidates !== [] ? max($sampleMaxCandidates) : null;
        $historicalMax5m = $this->toFloatOrNull($last5m['max'] ?? null);
        $max = $sampleMax ?? $historicalMax5m ?? $this->toFloatOrNull($mspt['max'] ?? null);
        $windowMedianMean = $winMedians !== [] ? round(array_sum($winMedians) / count($winMedians), 4) : null;

        if ($mean !== null || $median !== null || $max !== null) {
            $provenance['health.mspt'] = [
                'unit' => 'ms',
                'rawPath' => 'metadata.platformStatistics.mspt',
                'timeScope' => 'rolling',
                'estimated' => false,
            ];
        }

        return [
            'mean' => $mean !== null ? round($mean, 4) : null,
            'median' => $median !== null ? round($median, 4) : null,
            'p95' => $p95 !== null ? round($p95, 4) : null,
            'max' => $max !== null ? round($max, 4) : null,
            'sampleMax' => $sampleMax !== null ? round($sampleMax, 4) : null,
            'historicalMax5m' => $historicalMax5m !== null ? round($historicalMax5m, 4) : null,
            'min' => $min !== null ? round($min, 4) : null,
            'windowMedianMean' => $windowMedianMean,
            'last1m' => $last1m !== [] ? $last1m : null,
            'last5m' => $last5m !== [] ? $last5m : null,
        ];
    }

    /**
     * @param array<string, mixed> $platformStats
     * @param array<string, mixed> $systemStats
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, mixed>
     */
    private function normalizeMemory(array $platformStats, array $systemStats, array &$provenance): array
    {
        $mem = is_array($platformStats['memory'] ?? null) ? $platformStats['memory'] : [];
        $heapRaw = is_array($mem['heap'] ?? null) ? $mem['heap'] : [];
        $nonHeapRaw = is_array($mem['nonHeap'] ?? null) ? $mem['nonHeap'] : [];

        $heap = $this->normalizeMemoryUsageBlock($heapRaw);
        $nonHeap = $this->normalizeMemoryUsageBlock($nonHeapRaw);

        $pools = [];
        $rawPools = is_array($mem['pools'] ?? null) ? $mem['pools'] : [];
        foreach ($rawPools as $poolName => $pool) {
            if (!is_array($pool)) {
                continue;
            }
            $used = $this->toIntOrNull($pool['used'] ?? null);
            $committed = $this->toIntOrNull($pool['committed'] ?? null);
            $max = $this->toIntOrNull($pool['max'] ?? null);
            $colUsed = $this->toIntOrNull($pool['collectionUsed'] ?? null);
            $colMax = $this->toIntOrNull($pool['collectionMax'] ?? null);

            $pools[] = [
                'name' => is_string($pool['name'] ?? null) ? $pool['name'] : (string) $poolName,
                'type' => is_string($pool['type'] ?? null) ? $pool['type'] : null,
                'used' => $used,
                'committed' => $committed,
                'max' => $max,
                'usedMB' => $used !== null ? self::bytesToMB($used) : null,
                'committedMB' => $committed !== null ? self::bytesToMB($committed) : null,
                'maxMB' => $max !== null && $max > 0 ? self::bytesToMB($max) : null,
                'usagePercent' => ($used !== null && $max !== null && $max > 0) ? round(($used / $max) * 100.0, 2) : null,
                'collectionUsed' => $colUsed,
                'collectionUsedMB' => $colUsed !== null ? self::bytesToMB($colUsed) : null,
                'collectionMax' => $colMax,
                'collectionMaxMB' => $colMax !== null && $colMax > 0 ? self::bytesToMB($colMax) : null,
            ];
        }

        $allocRate = is_array($mem['allocationRate'] ?? null)
            ? $mem['allocationRate']
            : (is_array($mem['allocRate'] ?? null)
                ? $mem['allocRate']
                : (is_array($heapRaw['allocationRate'] ?? null) ? $heapRaw['allocationRate'] : []));

        $allocBps1m = $this->toFloatOrNull($allocRate['last1m'] ?? $mem['allocBpsLast1m'] ?? $systemStats['memory']['allocBpsLast1m'] ?? null);
        $allocBps5m = $this->toFloatOrNull($allocRate['last5m'] ?? $mem['allocBpsLast5m'] ?? null);
        $allocBps15m = $this->toFloatOrNull($allocRate['last15m'] ?? $mem['allocBpsLast15m'] ?? null);

        if ($heap['used'] !== null || $pools !== []) {
            $provenance['health.memory'] = [
                'unit' => 'bytes/MB(1048576)',
                'rawPath' => 'metadata.platformStatistics.memory',
                'timeScope' => 'instant',
                'estimated' => false,
            ];
        }

        return [
            'heap' => $heap,
            'nonHeap' => $nonHeap,
            'pools' => $pools,
            'allocBpsLast1m' => $allocBps1m,
            'allocBpsLast5m' => $allocBps5m,
            'allocBpsLast15m' => $allocBps15m,
            'allocMBSLast1m' => $allocBps1m !== null ? self::bytesToMB($allocBps1m) : null,
            'allocMBSLast5m' => $allocBps5m !== null ? self::bytesToMB($allocBps5m) : null,
            'allocMBSLast15m' => $allocBps15m !== null ? self::bytesToMB($allocBps15m) : null,
        ];
    }

    /**
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function normalizeMemoryUsageBlock(array $block): array
    {
        $used = $this->toIntOrNull($block['used'] ?? null);
        $committed = $this->toIntOrNull($block['committed'] ?? null);
        $max = $this->toIntOrNull($block['max'] ?? null);

        return [
            'used' => $used,
            'committed' => $committed,
            'max' => $max,
            'usedMB' => $used !== null ? self::bytesToMB($used) : null,
            'committedMB' => $committed !== null ? self::bytesToMB($committed) : null,
            'maxMB' => ($max !== null && $max > 0) ? self::bytesToMB($max) : null,
            'usagePercent' => ($used !== null && $max !== null && $max > 0) ? round(($used / $max) * 100.0, 2) : null,
        ];
    }

    /**
     * 严格区分 platformStatistics.gc (sampler=sample, health/heap=post_startup) 与 systemStatistics.gc (uptime)。
     *
     * @param array<string, mixed> $platformStats
     * @param array<string, mixed> $systemStats
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, mixed>
     */
    private function normalizeGc(array $platformStats, array $systemStats, string $reportType, array &$provenance): array
    {
        $platformScope = $reportType === 'sampler' ? 'sample' : 'post_startup';
        $platformGcRaw = is_array($platformStats['gc'] ?? null) ? $platformStats['gc'] : [];
        $systemGcRaw = is_array($systemStats['gc'] ?? null) ? $systemStats['gc'] : [];

        $platformGc = $this->parseGcCollectors($platformGcRaw, $platformScope);
        $systemGc = $this->parseGcCollectors($systemGcRaw, 'uptime');

        if ($platformGc['collectors'] !== []) {
            $provenance['health.gc.platform'] = [
                'unit' => 'count/ms',
                'rawPath' => 'metadata.platformStatistics.gc',
                'timeScope' => $platformScope,
                'estimated' => true,
            ];
        }
        if ($systemGc['collectors'] !== []) {
            $provenance['health.gc.system'] = [
                'unit' => 'count/ms',
                'rawPath' => 'metadata.systemStatistics.gc',
                'timeScope' => 'uptime',
                'estimated' => true,
            ];
        }

        $primary = $platformGc['collectors'] !== [] ? $platformGc : $systemGc;

        return [
            'scope' => $primary['collectors'] !== [] ? $primary['scope'] : 'unknown',
            'collectors' => $primary['collectors'],
            'totalCollections' => $primary['totalCollections'],
            'estimatedTotalTimeMs' => $primary['estimatedTotalTimeMs'],
            'timeEstimated' => $primary['timeEstimated'],
            'hasOldGc' => $primary['hasOldGc'],
            'minAvgFrequencyMs' => $primary['minAvgFrequencyMs'],
            'platform' => $platformGc,
            'system' => $systemGc,
        ];
    }

    /**
     * @param array<string|int, mixed> $rawGc
     * @return array<string, mixed>
     */
    private function parseGcCollectors(array $rawGc, string $scope): array
    {
        $collectors = [];
        $totalCollections = 0;
        $estimatedTotalTimeMs = 0.0;
        $hasOldGc = false;
        $frequencies = [];

        foreach ($rawGc as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = is_string($entry['name'] ?? null) ? $entry['name'] : (string) $key;
            $total = $this->toIntOrNull($entry['total'] ?? $entry['collections'] ?? null) ?? 0;
            $avgTime = $this->toFloatOrNull($entry['avgTime'] ?? $entry['averageTimeMs'] ?? null) ?? 0.0;
            $avgFrequency = $this->toFloatOrNull($entry['avgFrequency'] ?? null);
            $estTotal = round($total * $avgTime, 2);

            $isOld = preg_match('/old|tenured|mark\s*sweep|full/i', $name) === 1;
            if ($isOld && $total > 0) {
                $hasOldGc = true;
            }

            $totalCollections += $total;
            $estimatedTotalTimeMs += $estTotal;
            if ($avgFrequency !== null && $avgFrequency > 0) {
                $frequencies[] = $avgFrequency;
            }

            $collectors[] = [
                'name' => $name,
                'total' => $total,
                'collections' => $total,
                'avgTime' => round($avgTime, 3),
                'avgTimeMs' => round($avgTime, 3),
                'avgFrequency' => $avgFrequency !== null ? round($avgFrequency, 2) : null,
                'avgFrequencyMs' => $avgFrequency !== null ? round($avgFrequency, 2) : null,
                'estimatedTotalTimeMs' => $estTotal,
                'timeEstimated' => true,
                'scope' => $scope,
                'isOldGen' => $isOld,
            ];
        }

        return [
            'scope' => $scope,
            'collectors' => $collectors,
            'totalCollections' => $totalCollections,
            'estimatedTotalTimeMs' => round($estimatedTotalTimeMs, 2),
            'timeEstimated' => true,
            'hasOldGc' => $hasOldGc,
            'minAvgFrequencyMs' => $frequencies !== [] ? round(min($frequencies), 2) : null,
        ];
    }

    /**
     * @param array<string, mixed> $platformStats
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, ?float>
     */
    private function normalizePing(array $platformStats, array &$provenance): array
    {
        $ping = is_array($platformStats['ping'] ?? null) ? $platformStats['ping'] : [];
        $bucket = is_array($ping['last15m'] ?? null) ? $ping['last15m'] : $ping;

        $result = [
            'min' => $this->toFloatOrNull($bucket['min'] ?? null),
            'median' => $this->toFloatOrNull($bucket['median'] ?? null),
            'percentile95' => $this->toFloatOrNull($bucket['percentile95'] ?? $bucket['p95'] ?? null),
            'max' => $this->toFloatOrNull($bucket['max'] ?? null),
            'mean' => $this->toFloatOrNull($bucket['mean'] ?? null),
        ];

        if ($result['mean'] !== null || $result['median'] !== null || $result['max'] !== null) {
            $provenance['health.ping'] = [
                'unit' => 'ms',
                'rawPath' => 'metadata.platformStatistics.ping',
                'timeScope' => 'rolling',
                'estimated' => false,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $systemStats
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, mixed>
     */
    private function normalizeCpu(array $systemStats, array &$provenance): array
    {
        $cpu = is_array($systemStats['cpu'] ?? null) ? $systemStats['cpu'] : [];
        $procRaw = is_array($cpu['processUsage'] ?? null) ? $cpu['processUsage'] : [];
        $sysRaw = is_array($cpu['systemUsage'] ?? null) ? $cpu['systemUsage'] : [];

        $processUsage = $this->normalizeCpuUsage($procRaw);
        $systemUsage = $this->normalizeCpuUsage($sysRaw);

        if ($processUsage['last1m'] !== null || $systemUsage['last1m'] !== null) {
            $provenance['health.cpu'] = [
                'unit' => 'percent(0-100)',
                'rawPath' => 'metadata.systemStatistics.cpu',
                'timeScope' => 'rolling',
                'estimated' => false,
            ];
        }

        return [
            'threads' => $this->toIntOrNull($cpu['threads'] ?? null),
            'modelName' => is_string($cpu['modelName'] ?? null) ? trim($cpu['modelName']) : null,
            'processUsage' => $processUsage,
            'systemUsage' => $systemUsage,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, ?float>
     */
    private function normalizeCpuUsage(array $raw): array
    {
        $convert = static function (mixed $v): ?float {
            if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
                return null;
            }
            $num = (float) $v;
            // spark proto 使用 0.0-1.0 比例表示 CPU 占用
            return $num <= 1.0 ? round($num * 100.0, 2) : round($num, 2);
        };

        return [
            'last10s' => $convert($raw['last10s'] ?? null),
            'last1m' => $convert($raw['last1m'] ?? null),
            'last5m' => $convert($raw['last5m'] ?? null),
            'last15m' => $convert($raw['last15m'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $platformStats
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, mixed>
     */
    private function normalizeWorld(array $platformStats, array &$provenance): array
    {
        $world = is_array($platformStats['world'] ?? null) ? $platformStats['world'] : [];
        if ($world === []) {
            return [
                'totalEntities' => null,
                'entityCounts' => [],
                'worlds' => [],
                'hotChunks' => [],
                'gameRules' => [],
                'dataPacks' => [],
            ];
        }

        $totalEntities = $this->toIntOrNull($world['totalEntities'] ?? null);
        $entityCounts = $this->normalizeIntMap($world['entityCounts'] ?? []);
        arsort($entityCounts);

        $worlds = [];
        $hotChunks = [];
        $gameRules = $this->normalizeGameRules($world['gameRules'] ?? []);

        foreach (($world['worlds'] ?? []) as $wKey => $w) {
            if (!is_array($w)) {
                continue;
            }
            $wName = is_string($w['name'] ?? null) ? $w['name'] : (string) $wKey;
            $wEntities = $this->toIntOrNull($w['totalEntities'] ?? null);
            $wChunks = $this->toIntOrNull($w['loadedChunks'] ?? null);
            $wEntityCounts = $this->normalizeIntMap($w['entityCounts'] ?? []);
            arsort($wEntityCounts);
            $wRules = $this->normalizeGameRules($w['gameRules'] ?? []);

            if (isset($w['regions']) && is_array($w['regions'])) {
                foreach ($w['regions'] as $region) {
                    if (!is_array($region)) {
                        continue;
                    }
                    $chunks = is_array($region['chunks'] ?? null) ? $region['chunks'] : [];
                    foreach ($chunks as $chunk) {
                        if (!is_array($chunk)) {
                            continue;
                        }
                        $cEntities = $this->toIntOrNull($chunk['totalEntities'] ?? null) ?? 0;
                        $cCounts = $this->normalizeIntMap($chunk['entityCounts'] ?? []);
                        if ($cEntities === 0 && $cCounts !== []) {
                            $cEntities = array_sum($cCounts);
                        }
                        arsort($cCounts);
                        $hotChunks[] = [
                            'world' => $wName,
                            'x' => $this->toIntOrNull($chunk['x'] ?? null) ?? 0,
                            'z' => $this->toIntOrNull($chunk['z'] ?? null) ?? 0,
                            'totalEntities' => $cEntities,
                            'entityCounts' => array_slice($cCounts, 0, 10, true),
                        ];
                    }
                }
            }

            $worlds[] = [
                'name' => $wName,
                'totalEntities' => $wEntities,
                'loadedChunks' => $wChunks,
                'entityCounts' => array_slice($wEntityCounts, 0, 15, true),
                'gameRules' => $wRules,
            ];
        }

        usort($hotChunks, static fn (array $a, array $b): int => $b['totalEntities'] <=> $a['totalEntities']);
        $hotChunks = array_slice($hotChunks, 0, 10);

        $dataPacks = [];
        foreach (($world['dataPacks'] ?? []) as $dp) {
            if (is_array($dp)) {
                $dataPacks[] = [
                    'name' => (string) ($dp['name'] ?? ''),
                    'description' => (string) ($dp['description'] ?? ''),
                    'source' => (string) ($dp['source'] ?? ''),
                ];
            } elseif (is_string($dp) && trim($dp) !== '') {
                $dataPacks[] = ['name' => trim($dp), 'description' => '', 'source' => ''];
            }
        }

        if ($totalEntities !== null || $worlds !== []) {
            $provenance['world'] = [
                'unit' => 'count',
                'rawPath' => 'metadata.platformStatistics.world',
                'timeScope' => 'instant',
                'estimated' => false,
            ];
        }

        return [
            'totalEntities' => $totalEntities,
            'entityCounts' => array_slice($entityCounts, 0, 30, true),
            'worlds' => $worlds,
            'hotChunks' => $hotChunks,
            'gameRules' => $gameRules,
            'dataPacks' => $dataPacks,
        ];
    }

    /**
     * @param array<string, mixed> $systemStats
     * @param array<string, mixed> $cpu
     * @param array<string, array<string, mixed>> $provenance
     * @return array<string, mixed>
     */
    private function normalizeSystemStatistics(array $systemStats, array $cpu, array &$provenance): array
    {
        $mem = is_array($systemStats['memory'] ?? null) ? $systemStats['memory'] : [];
        $physical = $this->normalizeMemCapacity($mem['physical'] ?? []);
        $swap = $this->normalizeMemCapacity($mem['swap'] ?? []);
        $disk = $this->normalizeMemCapacity($systemStats['disk'] ?? []);

        $osRaw = is_array($systemStats['os'] ?? null) ? $systemStats['os'] : [];
        $javaRaw = is_array($systemStats['java'] ?? null) ? $systemStats['java'] : [];
        $jvmRaw = is_array($systemStats['jvm'] ?? null) ? $systemStats['jvm'] : [];

        $vmArgsRaw = $javaRaw['vmArgs'] ?? null;
        $vmArgs = [];
        if (is_array($vmArgsRaw)) {
            foreach ($vmArgsRaw as $arg) {
                if (is_string($arg) && trim($arg) !== '') {
                    $vmArgs[] = trim($arg);
                }
            }
        } elseif (is_string($vmArgsRaw) && trim($vmArgsRaw) !== '') {
            $split = preg_split('/\s+/', trim($vmArgsRaw));
            $vmArgs = is_array($split) ? $split : [];
        }

        $uptimeRaw = $this->toFloatOrNull($systemStats['uptime'] ?? $jvmRaw['uptime'] ?? null);
        $uptimeSeconds = $uptimeRaw !== null && $uptimeRaw >= 0 ? round($uptimeRaw / 1000.0, 2) : null;

        if ($physical['total'] !== null || $vmArgs !== []) {
            $provenance['systemStatistics'] = [
                'unit' => 'bytes/MB(1048576)',
                'rawPath' => 'metadata.systemStatistics',
                'timeScope' => 'instant',
                'estimated' => false,
            ];
        }

        return [
            'cpu' => $cpu,
            'memory' => [
                'physical' => $physical,
                'swap' => $swap,
            ],
            'disk' => $disk,
            'os' => [
                'name' => is_string($osRaw['name'] ?? null) ? $osRaw['name'] : null,
                'version' => is_string($osRaw['version'] ?? null) ? $osRaw['version'] : null,
                'arch' => is_string($osRaw['arch'] ?? null) ? $osRaw['arch'] : null,
            ],
            'java' => [
                'version' => is_string($javaRaw['version'] ?? null) ? $javaRaw['version'] : null,
                'vendor' => is_string($javaRaw['vendor'] ?? null) ? $javaRaw['vendor'] : null,
                'vendorVersion' => is_string($javaRaw['vendorVersion'] ?? null) ? $javaRaw['vendorVersion'] : null,
                'vmName' => is_string($javaRaw['vmName'] ?? null) ? $javaRaw['vmName'] : null,
                'vmArgs' => $vmArgs,
            ],
            'jvm' => [
                'name' => is_string($jvmRaw['name'] ?? null) ? $jvmRaw['name'] : null,
                'vendor' => is_string($jvmRaw['vendor'] ?? null) ? $jvmRaw['vendor'] : null,
                'version' => is_string($jvmRaw['version'] ?? null) ? $jvmRaw['version'] : null,
                'uptimeSeconds' => $uptimeSeconds,
            ],
            'uptimeSeconds' => $uptimeSeconds,
        ];
    }

    /**
     * @param mixed $raw
     * @return array<string, mixed>
     */
    private function normalizeMemCapacity(mixed $raw): array
    {
        if (!is_array($raw)) {
            $raw = [];
        }
        $total = $this->toIntOrNull($raw['total'] ?? null);
        $free = $this->toIntOrNull($raw['free'] ?? null);
        $used = $this->toIntOrNull($raw['used'] ?? null);
        if ($used === null && $total !== null && $free !== null) {
            $used = max(0, $total - $free);
        }

        return [
            'total' => $total,
            'free' => $free,
            'used' => $used,
            'totalMB' => $total !== null ? self::bytesToMB($total) : null,
            'freeMB' => $free !== null ? self::bytesToMB($free) : null,
            'usedMB' => $used !== null ? self::bytesToMB($used) : null,
            'usagePercent' => ($used !== null && $total !== null && $total > 0) ? round(($used / $total) * 100.0, 2) : null,
        ];
    }

    /**
     * @param array<string, mixed> $serverConfigs
     * @return array<string, mixed>
     */
    private function normalizeServerConfigurations(array $serverConfigs): array
    {
        $result = [];
        foreach ($serverConfigs as $file => $content) {
            if (!is_string($file)) {
                continue;
            }
            $result[$file] = $content;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $metadata
     * @param list<array<string, mixed>> $windows
     * @param array<string, array<string, mixed>> $provenance
     * @param list<string> $limitations
     * @return array<string, mixed>
     */
    private function normalizeProfiler(
        array $rawData,
        array $metadata,
        string $reportType,
        array $windows,
        array &$provenance,
        array &$limitations,
        string $platformType = 'unknown'
    ): array {
        $rawMode = $metadata['samplerMode'] ?? $rawData['samplerMode'] ?? null;
        $mode = match (true) {
            $rawMode === 1 || (is_string($rawMode) && strtoupper($rawMode) === 'ALLOCATION') => 'allocation',
            $rawMode === 2 || (is_string($rawMode) && strtoupper($rawMode) === 'LOCK') => 'lock',
            default => 'execution',
        };

        $rawEngine = $metadata['samplerEngine'] ?? $rawData['samplerEngine'] ?? null;
        $engine = match (true) {
            $rawEngine === 0 || (is_string($rawEngine) && strtoupper($rawEngine) === 'JAVA') => 'java',
            $rawEngine === 1 || (is_string($rawEngine) && strtoupper($rawEngine) === 'ASYNC') => 'async',
            default => 'unknown',
        };

        $aggRaw = is_array($metadata['dataAggregator'] ?? null) ? $metadata['dataAggregator'] : [];
        $aggTypeRaw = $aggRaw['type'] ?? null;
        $aggType = match (true) {
            $aggTypeRaw === 0 || (is_string($aggTypeRaw) && strtoupper($aggTypeRaw) === 'SIMPLE') => 'simple',
            $aggTypeRaw === 1 || (is_string($aggTypeRaw) && strtoupper($aggTypeRaw) === 'TICKED') => 'ticked',
            default => 'unknown',
        };

        $numberOfTicks = $this->toIntOrNull($metadata['numberOfTicks'] ?? $aggRaw['numberOfIncludedTicks'] ?? null);
        $totalWindowTicks = 0;
        foreach ($windows as $win) {
            if ($win['ticks'] !== null) {
                $totalWindowTicks += $win['ticks'];
            }
        }
        $effectiveTicks = $totalWindowTicks > 0 ? $totalWindowTicks : ($numberOfTicks ?? 0);

        $intervalValue = $this->toIntOrNull($metadata['interval'] ?? $rawData['interval'] ?? null);
        $intervalUnit = $mode === 'allocation' ? 'bytes' : 'us';

        $declaredSources = $this->normalizeDeclaredSources($metadata['sources'] ?? $rawData['sources'] ?? []);

        if ($reportType !== 'sampler' && !isset($rawData['threads'])) {
            return [
                'mode' => $mode,
                'engine' => $engine,
                'primaryThreadRole' => $platformType === 'client' ? 'render' : 'main',
                'aggregation' => [
                    'type' => $aggType,
                    'threadGrouper' => $aggRaw['threadGrouper'] ?? null,
                    'tickLengthThreshold' => $this->toIntOrNull($aggRaw['tickLengthThreshold'] ?? null),
                    'numberOfIncludedTicks' => $this->toIntOrNull($aggRaw['numberOfIncludedTicks'] ?? null),
                ],
                'numberOfTicks' => $numberOfTicks,
                'interval' => ['value' => $intervalValue, 'unit' => $intervalUnit],
                'windows' => $windows,
                'threads' => [],
                'topSelfMethods' => [],
                'topInclusiveMethods' => [],
                'sources' => [],
                'sourceBreakdown' => [],
                'renderSummary' => null,
                'serverSummary' => null,
                'declaredSources' => $declaredSources,
            ];
        }

        $methodSources = is_array($rawData['methodSources'] ?? null) ? $rawData['methodSources'] : [];
        $lineSources = is_array($rawData['lineSources'] ?? null) ? $rawData['lineSources'] : [];
        $classSources = is_array($rawData['classSources'] ?? null) ? $rawData['classSources'] : [];

        $threadsRaw = is_array($rawData['threads'] ?? null) ? $rawData['threads'] : [];
        $threads = [];
        $renderThread = null;
        $serverMainThread = null;

        foreach ($threadsRaw as $threadRaw) {
            if (!is_array($threadRaw)) {
                continue;
            }
            $normalizedThread = $this->normalizeThread(
                $threadRaw,
                $mode,
                $effectiveTicks,
                $windows,
                $methodSources,
                $lineSources,
                $classSources,
                $platformType
            );
            $threads[] = $normalizedThread;

            if ($normalizedThread['treeIncomplete']) {
                $limitations[] = "线程 {$normalizedThread['name']} 调用树存在无效引用、循环或超深分支（>128层），部分分支已截断。";
            }
        }

        usort($threads, function (array $a, array $b) use ($platformType): int {
            $pa = $this->threadSortPriority($a, $platformType);
            $pb = $this->threadSortPriority($b, $platformType);
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            $va = (float) ($a['_activeValue'] ?? $a['totalValue'] ?? 0.0);
            $vb = (float) ($b['_activeValue'] ?? $b['totalValue'] ?? 0.0);
            if ($va !== $vb) {
                return $vb <=> $va;
            }
            return ((float) ($b['totalValue'] ?? 0.0)) <=> ((float) ($a['totalValue'] ?? 0.0));
        });

        $finalThreads = [];
        $activeWithTreeCount = 0;
        $idleKeptCount = 0;
        $omittedIdleThreadCount = 0;

        foreach ($threads as $t) {
            $isCore = $t['type'] === 'main' || $t['type'] === 'render';
            $isIdleOnly = !empty($t['idleOnly']);
            $isProfilerThread = !empty($t['isProfilerThread']);
            unset($t['_activeValue']);

            if ($isCore) {
                if (!$isIdleOnly) {
                    $activeWithTreeCount++;
                }
                if ($t['type'] === 'render' && $renderThread === null) {
                    $renderThread = $t;
                } elseif ($t['type'] === 'main' && $serverMainThread === null) {
                    $serverMainThread = $t;
                }
                $finalThreads[] = $t;
                continue;
            }

            if (!$isIdleOnly && $activeWithTreeCount < self::MAX_ACTIVE_INTERACTIVE_THREADS) {
                $activeWithTreeCount++;
                $finalThreads[] = $t;
                continue;
            }

            if ($isIdleOnly) {
                if ($idleKeptCount >= self::MAX_IDLE_THREAD_SUMMARIES) {
                    $omittedIdleThreadCount++;
                    continue;
                }
                $idleKeptCount++;
            }

            $finalThreads[] = [
                'name' => $t['name'],
                'type' => $t['type'],
                'totalValue' => $t['totalValue'],
                'activePercent' => $t['activePercent'],
                'idleOnly' => true,
                'isProfilerThread' => $isProfilerThread,
                'methodCount' => $t['methodCount'],
                'tree' => [],
                'topSelfMethods' => [],
                'topInclusiveMethods' => [],
                'sources' => [],
                'sourceBreakdown' => [],
            ];
        }
        $threads = $finalThreads;

        if ($platformType === 'client') {
            $primaryThreadRole = $renderThread !== null ? 'render' : 'main';
            if ($renderThread !== null && $renderThread['topSelfMethods'] !== []) {
                $primaryThread = $renderThread;
            } elseif ($serverMainThread !== null && $serverMainThread['topSelfMethods'] !== []) {
                $primaryThread = $serverMainThread;
            } else {
                $primaryThread = $renderThread ?? $serverMainThread ?? ($threads[0] ?? null);
            }
            $renderSummary = $renderThread !== null ? $this->buildThreadSummary($renderThread) : null;
            $serverSummary = $serverMainThread !== null ? $this->buildThreadSummary($serverMainThread) : null;
        } else {
            $primaryThreadRole = 'main';
            $primaryThread = $serverMainThread ?? ($threads[0] ?? null);
            $renderSummary = null;
            $serverSummary = null;
        }

        $mainTopSelf = $primaryThread !== null ? $primaryThread['topSelfMethods'] : [];
        $mainTopInclusive = $primaryThread !== null ? $primaryThread['topInclusiveMethods'] : [];
        $mainThreadSources = ($primaryThread !== null && !$primaryThread['treeIncomplete']) ? $primaryThread['sources'] : [];
        $mainThreadSourceBreakdown = ($primaryThread !== null && !$primaryThread['treeIncomplete']) ? $primaryThread['sourceBreakdown'] : [];

        $provenance['profiler'] = [
            'unit' => $mode === 'allocation' ? 'bytes' : 'ms',
            'rawPath' => 'threads[].children',
            'timeScope' => 'sample',
            'estimated' => false,
        ];

        $result = [
            'mode' => $mode,
            'engine' => $engine,
            'primaryThreadRole' => $primaryThreadRole,
            'aggregation' => [
                'type' => $aggType,
                'threadGrouper' => $aggRaw['threadGrouper'] ?? null,
                'tickLengthThreshold' => $this->toIntOrNull($aggRaw['tickLengthThreshold'] ?? null),
                'numberOfIncludedTicks' => $this->toIntOrNull($aggRaw['numberOfIncludedTicks'] ?? null),
            ],
            'numberOfTicks' => $numberOfTicks,
            'interval' => ['value' => $intervalValue, 'unit' => $intervalUnit],
            'windows' => $windows,
            'threads' => $threads,
            'topSelfMethods' => $mainTopSelf,
            'topInclusiveMethods' => $mainTopInclusive,
            'sources' => $mainThreadSources,
            'sourceBreakdown' => $mainThreadSourceBreakdown,
            'declaredSources' => $declaredSources,
            'omittedIdleThreadCount' => $omittedIdleThreadCount,
        ];

        if ($platformType === 'client') {
            $result['renderSummary'] = $renderSummary;
            $result['serverSummary'] = $serverSummary;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $threadRaw
     * @param list<array<string, mixed>> $windows
     * @param array<string, string> $methodSources
     * @param array<string, string> $lineSources
     * @param array<string, string> $classSources
     * @return array<string, mixed>
     */
    private function normalizeThread(
        array $threadRaw,
        string $mode,
        int $effectiveTicks,
        array $windows,
        array $methodSources,
        array $lineSources,
        array $classSources,
        string $platformType = 'unknown'
    ): array {
        $threadName = (string) ($threadRaw['name'] ?? 'Unknown thread');
        $lowerName = strtolower($threadName);
        if (preg_match('/^Render thread$/i', $threadName) === 1) {
            $threadType = 'render';
        } elseif (preg_match('/^Server thread$/i', $threadName) === 1 || str_contains($lowerName, 'server thread')) {
            $threadType = 'main';
        } elseif (preg_match('/^main$/i', $threadName) === 1) {
            $threadType = $platformType === 'client' ? 'render' : 'main';
        } else {
            $threadType = 'worker';
        }

        $windowCount = count($windows);
        $pool = is_array($threadRaw['children'] ?? null) ? array_values($threadRaw['children']) : [];
        $threadChildrenRefs = is_array($threadRaw['childrenRefs'] ?? null) ? $threadRaw['childrenRefs'] : null;

        // 判断是否使用 childrenRefs 节点池模式
        $usesRefPool = $threadChildrenRefs !== null;
        if (!$usesRefPool) {
            foreach ($pool as $item) {
                if (is_array($item) && isset($item['childrenRefs']) && is_array($item['childrenRefs'])) {
                    $usesRefPool = true;
                    break;
                }
            }
        }

        $treeIncomplete = false;
        $rootSpecs = [];
        if ($usesRefPool) {
            if ($threadChildrenRefs !== null) {
                $rootIndices = $threadChildrenRefs;
            } else {
                $referenced = [];
                foreach ($pool as $item) {
                    if (!is_array($item) || !is_array($item['childrenRefs'] ?? null)) {
                        continue;
                    }
                    foreach ($item['childrenRefs'] as $ref) {
                        if (is_int($ref) || (is_string($ref) && is_numeric($ref))) {
                            $referenced[(int) $ref] = true;
                        }
                    }
                }
                $rootIndices = [];
                foreach (array_keys($pool) as $idx) {
                    if (!isset($referenced[$idx])) {
                        $rootIndices[] = $idx;
                    }
                }
                if ($rootIndices === [] && $pool !== []) {
                    $rootIndices = [0];
                }
            }

            foreach ($rootIndices as $idx) {
                $intIdx = is_int($idx) || (is_string($idx) && is_numeric($idx)) ? (int) $idx : -1;
                if ($intIdx < 0 || !isset($pool[$intIdx]) || !is_array($pool[$intIdx])) {
                    $treeIncomplete = true;
                    continue;
                }
                $rootSpecs[] = ['node' => $pool[$intIdx], 'poolIdx' => $intIdx];
            }
        } else {
            foreach ($pool as $item) {
                if (is_array($item)) {
                    $rootSpecs[] = ['node' => $item, 'poolIdx' => null];
                }
            }
        }

        // 先计算线程总权重与各窗口总权重
        $threadTimes = $this->extractTimes($threadRaw, $windowCount);
        $threadTotalValue = array_sum($threadTimes);

        if ($threadTotalValue <= 0.0) {
            $computedThreadTimes = $windowCount > 0 ? array_fill(0, $windowCount, 0.0) : [0.0];
            foreach ($rootSpecs as $spec) {
                $nodeTimes = $this->extractTimes($spec['node'], $windowCount);
                foreach ($nodeTimes as $w => $val) {
                    $computedThreadTimes[$w] = ($computedThreadTimes[$w] ?? 0.0) + $val;
                }
            }
            $threadTimes = $computedThreadTimes;
            $threadTotalValue = array_sum($threadTimes);
        }

        $nextId = 1;
        $flatNodes = [];
        $indexTruncated = false;
        $sourceSelfSums = [];
        $nodePathFrames = [];

        $walk = function (
            array $rawNode,
            ?int $poolIdx,
            ?int $parentId,
            int $depth,
            array $activePoolIndices,
            array $pathFrames
        ) use (
            &$walk,
            &$nextId,
            &$flatNodes,
            &$indexTruncated,
            &$treeIncomplete,
            &$sourceSelfSums,
            &$nodePathFrames,
            $pool,
            $usesRefPool,
            $windowCount,
            $threadTimes,
            $threadTotalValue,
            $threadType,
            $mode,
            $effectiveTicks,
            $methodSources,
            $lineSources,
            $classSources
        ): array {
            if ($depth > self::MAX_TREE_DEPTH) {
                $treeIncomplete = true;
                return ['treeNode' => null, 'totalValue' => 0.0, 'times' => []];
            }

            $nodeId = $nextId++;
            $className = (string) ($rawNode['className'] ?? '');
            $methodName = (string) ($rawNode['methodName'] ?? '');
            $descriptor = (string) ($rawNode['methodDesc'] ?? $rawNode['descriptor'] ?? '');
            $lineNumber = $this->toIntOrNull($rawNode['lineNumber'] ?? null);
            if ($lineNumber !== null && $lineNumber <= 0) {
                $lineNumber = null;
            }

            $fullName = $className !== '' && $methodName !== ''
                ? "{$className}.{$methodName}"
                : ($methodName !== '' ? $methodName : ($className !== '' ? $className : 'unknown'));

            [$source, $sourceKind] = $this->resolveNodeSource(
                $rawNode,
                $className,
                $methodName,
                $descriptor,
                $lineNumber,
                $methodSources,
                $lineSources,
                $classSources
            );

            $nodeTimes = $this->extractTimes($rawNode, $windowCount);
            $totalValue = array_sum($nodeTimes);
            $totalPercent = $threadTotalValue > 0.0 ? round(($totalValue / $threadTotalValue) * 100.0, 2) : 0.0;

            $currentPathFrames = array_merge($pathFrames, [[
                'className' => $className,
                'methodName' => $methodName,
                'fullName' => $fullName,
                'shortName' => $this->formatShortMethodName($className, $methodName, $fullName),
                'source' => $source,
                'totalPercent' => $totalPercent,
            ]]);

            // 收集直接子节点（同时兼容 childrenRefs 池与内联 children）
            $childSpecs = [];
            if ($usesRefPool && isset($rawNode['childrenRefs']) && is_array($rawNode['childrenRefs'])) {
                foreach ($rawNode['childrenRefs'] as $ref) {
                    $refIdx = is_int($ref) || (is_string($ref) && is_numeric($ref)) ? (int) $ref : -1;
                    if ($refIdx < 0 || !isset($pool[$refIdx]) || !is_array($pool[$refIdx])) {
                        $treeIncomplete = true;
                        continue;
                    }
                    if (isset($activePoolIndices[$refIdx])) {
                        $treeIncomplete = true;
                        continue;
                    }
                    $childSpecs[] = ['node' => $pool[$refIdx], 'poolIdx' => $refIdx];
                }
            }
            if (isset($rawNode['children']) && is_array($rawNode['children']) && (!$usesRefPool || $poolIdx === null)) {
                foreach ($rawNode['children'] as $child) {
                    if (is_array($child)) {
                        $childSpecs[] = ['node' => $child, 'poolIdx' => null];
                    }
                }
            }

            $nextActive = $activePoolIndices;
            if ($poolIdx !== null) {
                $nextActive[$poolIdx] = true;
            }

            $childrenTotalValue = 0.0;
            $childrenTimesSum = array_fill(0, count($nodeTimes), 0.0);
            $childTreeNodes = [];

            foreach ($childSpecs as $cSpec) {
                $res = $walk($cSpec['node'], $cSpec['poolIdx'], $nodeId, $depth + 1, $nextActive, $currentPathFrames);
                if ($res['treeNode'] === null) {
                    continue;
                }
                $childrenTotalValue += $res['totalValue'];
                foreach ($res['times'] as $w => $cVal) {
                    $childrenTimesSum[$w] = ($childrenTimesSum[$w] ?? 0.0) + $cVal;
                }
                $childTreeNodes[] = $res['treeNode'];
            }

            $selfValue = max(0.0, $totalValue - $childrenTotalValue);
            $selfPercent = $threadTotalValue > 0.0 ? round(($selfValue / $threadTotalValue) * 100.0, 2) : 0.0;

            // 仅对服务端主线程折算 msPerTick，避免用 TPS tick 数误算渲染线程耗时
            $canCalcMsPerTick = $threadType === 'main' && $mode !== 'allocation' && $effectiveTicks > 0;
            $msPerTick = $canCalcMsPerTick ? round($totalValue / $effectiveTicks, 4) : null;
            $selfMsPerTick = $canCalcMsPerTick ? round($selfValue / $effectiveTicks, 4) : null;

            $windowWeights = [];
            if ($windowCount > 0 && count($nodeTimes) === $windowCount) {
                foreach ($nodeTimes as $wIdx => $wVal) {
                    $wThreadTotal = $threadTimes[$wIdx] ?? 0.0;
                    $wSelfVal = max(0.0, $wVal - ($childrenTimesSum[$wIdx] ?? 0.0));
                    $wValRounded = round($wVal, 3);
                    $wPct = $wThreadTotal > 0.0 ? round(($wVal / $wThreadTotal) * 100.0, 2) : 0.0;
                    $wSelfValRounded = round($wSelfVal, 3);
                    $wSelfPct = $wThreadTotal > 0.0 ? round(($wSelfVal / $wThreadTotal) * 100.0, 2) : 0.0;
                    if ($wValRounded > 0.0 || $wPct > 0.0 || $wSelfValRounded > 0.0 || $wSelfPct > 0.0) {
                        $windowWeights[] = [
                            'window' => $wIdx,
                            'value' => $wValRounded,
                            'percent' => $wPct,
                            'selfValue' => $wSelfValRounded,
                            'selfPercent' => $wSelfPct,
                        ];
                    }
                }
            }

            $isIdle = self::isIdleMethodName($fullName);
            if ($source !== 'unknown' && $selfPercent > 0.0) {
                $sourceSelfSums[$source] = ($sourceSelfSums[$source] ?? 0.0) + $selfPercent;
            }

            $nodeRecord = [
                'id' => $nodeId,
                'parentId' => $parentId,
                'depth' => $depth,
                'className' => $className,
                'methodName' => $methodName,
                'name' => $fullName,
                'source' => $source,
                'sourceKind' => $sourceKind,
                'totalPercent' => $totalPercent,
                'selfPercent' => $selfPercent,
                'totalValue' => round($totalValue, 3),
                'selfValue' => round($selfValue, 3),
                'isIdle' => $isIdle,
            ];
            if ($descriptor !== '') {
                $nodeRecord['descriptor'] = $descriptor;
            }
            if ($lineNumber !== null) {
                $nodeRecord['lineNumber'] = $lineNumber;
            }
            if ($msPerTick !== null) {
                $nodeRecord['msPerTick'] = $msPerTick;
            }
            if ($selfMsPerTick !== null) {
                $nodeRecord['selfMsPerTick'] = $selfMsPerTick;
            }

            if (count($flatNodes) < self::MAX_INDEXED_NODES) {
                $flatNodes[] = $nodeRecord;
                if (!$isIdle && $selfPercent > 0.0) {
                    $nodePathFrames[$nodeId] = $currentPathFrames;
                }
            } else {
                $indexTruncated = true;
            }

            usort($childTreeNodes, static fn (array $a, array $b): int => $b['totalPercent'] <=> $a['totalPercent']);

            $treeNode = [
                'id' => $nodeId,
                'name' => $fullName,
                'className' => $className,
                'methodName' => $methodName,
                'source' => $source,
                'sourceKind' => $sourceKind,
                'totalPercent' => $totalPercent,
                'selfPercent' => $selfPercent,
                'totalValue' => round($totalValue, 3),
                'selfValue' => round($selfValue, 3),
                'children' => $childTreeNodes,
            ];
            if ($parentId !== null) {
                $treeNode['parentId'] = $parentId;
            }
            if ($descriptor !== '') {
                $treeNode['descriptor'] = $descriptor;
            }
            if ($lineNumber !== null) {
                $treeNode['lineNumber'] = $lineNumber;
            }
            if ($msPerTick !== null) {
                $treeNode['msPerTick'] = $msPerTick;
            }
            if ($windowWeights !== []) {
                $treeNode['windowWeights'] = $windowWeights;
            }

            return [
                'treeNode' => $treeNode,
                'totalValue' => $totalValue,
                'times' => $nodeTimes,
            ];
        };

        $rawTrees = [];
        foreach ($rootSpecs as $spec) {
            $res = $walk($spec['node'], $spec['poolIdx'], null, 0, [], []);
            if ($res['treeNode'] !== null) {
                $rawTrees[] = $res['treeNode'];
            }
        }
        usort($rawTrees, static fn (array $a, array $b): int => $b['totalPercent'] <=> $a['totalPercent']);

        // 基于完整节点索引独立提取 topSelfMethods（排除根入口无自耗与 idle 阻塞方法）
        $nonIdleNodes = array_values(array_filter(
            $flatNodes,
            static fn (array $n): bool => !$n['isIdle'] && $n['selfPercent'] > 0.0
        ));
        $activeValue = 0.0;
        foreach ($nonIdleNodes as $n) {
            $activeValue += (float) $n['selfValue'];
        }
        $activePercent = $threadTotalValue > 0.0
            ? round(min(100.0, ($activeValue / $threadTotalValue) * 100.0), 2)
            : 0.0;
        $idleOnly = $nonIdleNodes === [] || $activePercent < 0.5;

        usort($nonIdleNodes, static fn (array $a, array $b): int => [$b['selfPercent'], $b['totalPercent']] <=> [$a['selfPercent'], $a['totalPercent']]);
        $topSelfMethods = array_slice($nonIdleNodes, 0, 20);
        foreach ($topSelfMethods as &$topMethod) {
            $frames = $nodePathFrames[$topMethod['id']] ?? [];
            $topMethod['attributionPath'] = $this->buildAttributionPath($frames, (float) $topMethod['selfPercent']);
        }
        unset($topMethod);

        $inclusiveSorted = $flatNodes;
        usort($inclusiveSorted, static fn (array $a, array $b): int => [$b['totalPercent'], $b['selfPercent']] <=> [$a['totalPercent'], $a['selfPercent']]);
        $topInclusiveMethods = array_slice($inclusiveSorted, 0, 15);

        $methodCount = count($flatNodes);
        $maxTreeNodes = ($threadType === 'main' || $threadType === 'render')
            ? self::MAX_UI_TREE_NODES_CORE
            : self::MAX_UI_TREE_NODES_WORKER;
        $prunedTree = $this->pruneInteractiveTree($rawTrees, $maxTreeNodes);

        $computedSources = $treeIncomplete
            ? ['sources' => [], 'sourceBreakdown' => []]
            : $this->computeTreeSourceMetrics($rawTrees, $sourceSelfSums, $nonIdleNodes);

        unset($flatNodes, $inclusiveSorted, $rawTrees, $nodePathFrames);

        return [
            'name' => $threadName,
            'type' => $threadType,
            'totalValue' => round($threadTotalValue, 3),
            'activePercent' => $activePercent,
            'idleOnly' => $idleOnly,
            'isProfilerThread' => $this->isProfilerSelfThread($threadName),
            '_activeValue' => round($activeValue, 3),
            'methodCount' => $methodCount,
            'indexedNodeCount' => $methodCount,
            'indexTruncated' => $indexTruncated,
            'truncated' => $indexTruncated || $methodCount > 30,
            'treeIncomplete' => $treeIncomplete,
            'topSelfMethods' => $topSelfMethods,
            'topInclusiveMethods' => $topInclusiveMethods,
            'sources' => $computedSources['sources'],
            'sourceBreakdown' => $computedSources['sourceBreakdown'],
            'tree' => $prunedTree,
        ];
    }

    /**
     * 严格按优先级解析节点来源：非通用 methodSources/lineSources -> Mixin 合成方法归因 -> 通用映射兜底 -> classSources -> explicit -> 包名兜底。
     *
     * @param array<string, mixed> $rawNode
     * @param array<string, string> $methodSources
     * @param array<string, string> $lineSources
     * @param array<string, string> $classSources
     * @return array{0: string, 1: 'mapping'|'mixin'|'explicit'|'package'}
     */
    private function resolveNodeSource(
        array $rawNode,
        string $className,
        string $methodName,
        string $descriptor,
        ?int $lineNumber,
        array $methodSources,
        array $lineSources,
        array $classSources
    ): array {
        $mappingFallback = null;

        if ($className !== '' && $methodName !== '') {
            $methodKeys = [
                "{$className};{$methodName};{$descriptor}",
                "{$className};{$methodName}",
            ];
            foreach ($methodKeys as $mKey) {
                if (isset($methodSources[$mKey]) && is_string($methodSources[$mKey]) && trim($methodSources[$mKey]) !== '') {
                    $src = trim($methodSources[$mKey]);
                    if (!$this->isGenericSource($src)) {
                        return [$src, 'mapping'];
                    }
                    $mappingFallback = [$src, 'mapping'];
                    break;
                }
            }
        }

        if ($className !== '' && $lineNumber !== null && $lineNumber > 0) {
            $lKey = "{$className};{$lineNumber}";
            if (isset($lineSources[$lKey]) && is_string($lineSources[$lKey]) && trim($lineSources[$lKey]) !== '') {
                $src = trim($lineSources[$lKey]);
                if (!$this->isGenericSource($src)) {
                    return [$src, 'mapping'];
                }
                $mappingFallback ??= [$src, 'mapping'];
            }
        }

        // classSources 常将宿主类标为原版或宿主模组，Mixin 合成方法优先归因至注入方 modid
        $mixinMod = $this->inferSourceFromMixinMethod($methodName);
        if ($mixinMod !== null) {
            return [$mixinMod, 'mixin'];
        }

        if ($mappingFallback !== null) {
            return $mappingFallback;
        }

        if ($className !== '' && isset($classSources[$className]) && is_string($classSources[$className]) && trim($classSources[$className]) !== '') {
            return [trim($classSources[$className]), 'mapping'];
        }

        if (isset($rawNode['source']) && is_string($rawNode['source']) && trim($rawNode['source']) !== '') {
            return [trim($rawNode['source']), 'explicit'];
        }

        return [$this->inferSourceFromPackage($className), 'package'];
    }

    private function isGenericSource(string $source): bool
    {
        return in_array(strtolower(trim($source)), self::GENERIC_SOURCES, true);
    }

    private function inferSourceFromMixinMethod(string $methodName): ?string
    {
        if ($methodName === '') {
            return null;
        }
        if (preg_match(self::MIXIN_METHOD_PATTERN, $methodName, $matches) !== 1) {
            return null;
        }
        $modid = strtolower(trim($matches[1]));
        if ($modid === '' || ctype_digit($modid)) {
            return null;
        }
        return $modid;
    }

    private function inferSourceFromPackage(string $className): string
    {
        if ($className === '') {
            return 'unknown';
        }
        $lower = strtolower($className);
        if (str_starts_with($lower, 'net.minecraft.') || str_starts_with($lower, 'com.mojang.')) {
            return 'minecraft';
        }
        if (
            str_starts_with($lower, 'java.')
            || str_starts_with($lower, 'javax.')
            || str_starts_with($lower, 'jdk.')
            || str_starts_with($lower, 'sun.')
            || str_starts_with($lower, 'com.sun.')
        ) {
            return 'java';
        }
        if (str_starts_with($lower, 'io.papermc.') || str_starts_with($lower, 'com.destroystokyo.paper.')) {
            return 'paper';
        }
        if (str_starts_with($lower, 'org.spigotmc.') || str_starts_with($lower, 'org.bukkit.')) {
            return 'spigot';
        }
        if (str_starts_with($lower, 'net.minecraftforge.') || str_starts_with($lower, 'cpw.mods.')) {
            return 'forge';
        }
        if (str_starts_with($lower, 'net.neoforged.')) {
            return 'neoforge';
        }
        if (str_starts_with($lower, 'net.fabricmc.')) {
            return 'fabric';
        }
        if (
            str_starts_with($lower, 'io.netty.')
            || str_starts_with($lower, 'it.unimi.')
            || str_starts_with($lower, 'com.google.')
            || str_starts_with($lower, 'org.apache.')
            || str_starts_with($lower, 'org.lwjgl.')
            || str_starts_with($lower, 'org.joml.')
        ) {
            return 'library';
        }

        return 'unknown';
    }

    public static function isIdleMethodName(string $fullName): bool
    {
        foreach (self::IDLE_METHOD_PREFIXES as $prefix) {
            if (str_starts_with($fullName, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function isProfilerSelfThread(string $threadName): bool
    {
        return preg_match('/^(?:spark-(?:java-sampler|async-sampler|monitoring-thread|worker-pool)|render-profiler-writer)/i', $threadName) === 1;
    }

    /**
     * @param array<string, mixed> $thread
     */
    private function threadSortPriority(array $thread, string $platformType): int
    {
        $type = (string) ($thread['type'] ?? 'worker');
        $primaryCore = $platformType === 'client' ? 'render' : 'main';
        $secondaryCore = $platformType === 'client' ? 'main' : 'render';
        if ($type === $primaryCore) {
            return 0;
        }
        if ($type === $secondaryCore) {
            return 1;
        }
        if (empty($thread['idleOnly'])) {
            return !empty($thread['isProfilerThread']) ? 3 : 2;
        }
        return 4;
    }

    /**
     * @param array<string, mixed> $node
     * @return list<float>
     */
    private function extractTimes(array $node, int $windowCount): array
    {
        if (isset($node['times']) && is_array($node['times']) && $node['times'] !== []) {
            $result = [];
            foreach (array_values($node['times']) as $v) {
                $result[] = is_numeric($v) ? (float) $v : 0.0;
            }
            return $result;
        }
        if (isset($node['time']) && is_numeric($node['time'])) {
            return [(float) $node['time']];
        }
        return $windowCount > 0 ? array_fill(0, $windowCount, 0.0) : [0.0];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private function pruneInteractiveTree(array $nodes, int $maxNodes): array
    {
        $filtered = $this->filterTreeBranches($nodes, 0);
        if ($filtered === [] || $maxNodes <= 0) {
            return [];
        }

        if ($this->countTreeNodes($filtered) <= $maxNodes) {
            return $filtered;
        }

        // 按 totalPercent 优先的预算裁剪，避免单条深分支耗尽核心或活跃线程节点配额
        $queue = new \SplPriorityQueue();
        $order = 0;
        foreach ($filtered as $root) {
            $queue->insert(
                ['node' => $root, 'depth' => 0],
                [(float) ($root['totalPercent'] ?? 0.0), (float) ($root['selfPercent'] ?? 0.0), 0, -($order++)]
            );
        }

        $selectedIds = [];
        while (!$queue->isEmpty() && count($selectedIds) < $maxNodes) {
            /** @var array{node: array<string, mixed>, depth: int} $entry */
            $entry = $queue->extract();
            $node = $entry['node'];
            $depth = $entry['depth'];
            $id = (int) ($node['id'] ?? 0);
            if ($id <= 0 || isset($selectedIds[$id])) {
                continue;
            }
            $selectedIds[$id] = true;

            foreach (($node['children'] ?? []) as $child) {
                if (!is_array($child)) {
                    continue;
                }
                $queue->insert(
                    ['node' => $child, 'depth' => $depth + 1],
                    [
                        (float) ($child['totalPercent'] ?? 0.0),
                        (float) ($child['selfPercent'] ?? 0.0),
                        -($depth + 1),
                        -($order++),
                    ]
                );
            }
        }

        return $this->rebuildSelectedTree($filtered, $selectedIds);
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private function filterTreeBranches(array $nodes, int $depth): array
    {
        if ($depth > 64) {
            return [];
        }

        $result = [];
        $limit = $depth === 0 ? 50 : 25;
        $count = 0;
        foreach ($nodes as $node) {
            if ($count >= $limit) {
                break;
            }
            if ($depth > 2 && ($node['totalPercent'] ?? 0.0) < 0.1 && ($node['selfPercent'] ?? 0.0) < 0.05) {
                continue;
            }
            $copy = $node;
            $copy['children'] = $this->filterTreeBranches($node['children'] ?? [], $depth + 1);
            $result[] = $copy;
            $count++;
        }
        return $result;
    }

    /**
     * @param list<array<string, mixed>> $nodes
     */
    private function countTreeNodes(array $nodes): int
    {
        $total = 0;
        foreach ($nodes as $node) {
            $total++;
            if (!empty($node['children']) && is_array($node['children'])) {
                $total += $this->countTreeNodes($node['children']);
            }
        }
        return $total;
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param array<int, true> $selectedIds
     * @return list<array<string, mixed>>
     */
    private function rebuildSelectedTree(array $nodes, array $selectedIds): array
    {
        $result = [];
        foreach ($nodes as $node) {
            $id = (int) ($node['id'] ?? 0);
            if (!isset($selectedIds[$id])) {
                continue;
            }
            $copy = $node;
            $copy['children'] = $this->rebuildSelectedTree($node['children'] ?? [], $selectedIds);
            $result[] = $copy;
        }
        return $result;
    }

    /**
     * 去除同来源祖先重叠后计算每个来源在线程中的覆盖占比与富信息分解。
     *
     * @param list<array<string, mixed>> $roots
     * @param array<string, float> $sourceSelfSums
     * @param list<array<string, mixed>> $nonIdleNodes
     * @return array{sources: list<array<string, mixed>>, sourceBreakdown: list<array<string, mixed>>}
     */
    private function computeTreeSourceMetrics(array $roots, array $sourceSelfSums, array $nonIdleNodes): array
    {
        $sourceTotal = [];

        $dfs = static function (array $node, array $seenSources) use (&$dfs, &$sourceTotal): void {
            $src = (string) ($node['source'] ?? 'unknown');
            $nextSeen = $seenSources;
            if ($src !== 'unknown' && !isset($seenSources[$src])) {
                $sourceTotal[$src] = ($sourceTotal[$src] ?? 0.0) + (float) ($node['totalPercent'] ?? 0.0);
                $nextSeen[$src] = true;
            }
            foreach (($node['children'] ?? []) as $child) {
                $dfs($child, $nextSeen);
            }
        };

        foreach ($roots as $root) {
            $dfs($root, []);
        }

        $methodsBySource = [];
        foreach ($nonIdleNodes as $node) {
            $src = (string) ($node['source'] ?? 'unknown');
            if ($src === 'unknown') {
                continue;
            }
            $shortName = $this->formatShortMethodName(
                (string) ($node['className'] ?? ''),
                (string) ($node['methodName'] ?? ''),
                (string) ($node['name'] ?? 'unknown')
            );
            $methodsBySource[$src][$shortName] = ($methodsBySource[$src][$shortName] ?? 0.0) + (float) ($node['selfPercent'] ?? 0.0);
        }

        $allNames = array_unique(array_merge(array_keys($sourceTotal), array_keys($sourceSelfSums)));
        $sources = [];
        $sourceBreakdown = [];

        foreach ($allNames as $name) {
            $inclusivePct = round($sourceTotal[$name] ?? 0.0, 2);
            $selfPct = round($sourceSelfSums[$name] ?? 0.0, 2);

            $sources[] = [
                'name' => $name,
                'totalPercent' => $inclusivePct,
                'selfPercent' => $selfPct,
            ];

            $methodMap = $methodsBySource[$name] ?? [];
            arsort($methodMap);
            $topMethods = [];
            foreach (array_slice($methodMap, 0, 3, true) as $mName => $mSelf) {
                $topMethods[] = [
                    'name' => $mName,
                    'selfPercent' => round((float) $mSelf, 2),
                ];
            }

            $sourceBreakdown[] = [
                'source' => $name,
                'name' => $name,
                'category' => $this->classifySourceCategory($name),
                'inclusivePercent' => $inclusivePct,
                'totalPercent' => $inclusivePct,
                'selfPercent' => $selfPct,
                'topMethods' => $topMethods,
            ];
        }

        usort($sources, static fn (array $a, array $b): int => [$b['selfPercent'], $b['totalPercent']] <=> [$a['selfPercent'], $a['totalPercent']]);
        usort($sourceBreakdown, static fn (array $a, array $b): int => [$b['selfPercent'], $b['inclusivePercent']] <=> [$a['selfPercent'], $a['inclusivePercent']]);

        return [
            'sources' => $sources,
            'sourceBreakdown' => $sourceBreakdown,
        ];
    }

    private function classifySourceCategory(string $source): string
    {
        $lower = strtolower(trim($source));
        if ($lower === 'minecraft') {
            return 'vanilla';
        }
        if (in_array($lower, self::LOADER_SOURCES, true)) {
            return 'loader';
        }
        if ($lower === 'java' || $lower === 'jvm') {
            return 'jvm';
        }
        if ($lower === 'library') {
            return 'library';
        }
        if ($lower === 'unknown' || $lower === '') {
            return 'unknown';
        }
        return 'mod_or_plugin';
    }

    /**
     * @param array<string, mixed> $thread
     * @return array<string, mixed>
     */
    private function buildThreadSummary(array $thread): array
    {
        $incomplete = !empty($thread['treeIncomplete']);
        return [
            'name' => $thread['name'],
            'totalValue' => $thread['totalValue'],
            'topSelfMethods' => $thread['topSelfMethods'] ?? [],
            'sources' => $incomplete ? [] : ($thread['sources'] ?? []),
            'sourceBreakdown' => $incomplete ? [] : ($thread['sourceBreakdown'] ?? []),
        ];
    }

    /**
     * @param list<array{className: string, methodName: string, fullName: string, shortName: string, source: string, totalPercent: float}> $frames
     */
    private function buildAttributionPath(array $frames, float $selfPercent): string
    {
        if ($frames === []) {
            return '';
        }

        $target = $frames[count($frames) - 1];
        $ancestors = array_slice($frames, 0, -1);

        $filtered = [];
        foreach ($ancestors as $frame) {
            if ($this->isBoilerplateFrame($frame['className'], $frame['methodName'])) {
                continue;
            }
            // 折叠与终点同名的紧邻重载/递归调用帧，避免路径末尾重复
            if ($frame['shortName'] === $target['shortName']) {
                continue;
            }
            $filtered[] = $frame;
        }

        $selectedUpstream = [];
        $count = count($filtered);
        if ($count <= 3) {
            $selectedUpstream = $filtered;
        } else {
            $pickedIndices = [];
            $entryIdx = 0;
            foreach ($filtered as $idx => $f) {
                if ($f['totalPercent'] < 99.5 || !$this->isGenericSource($f['source'])) {
                    $entryIdx = $idx;
                    break;
                }
            }
            $pickedIndices[$entryIdx] = true;

            $prevSource = $filtered[$entryIdx]['source'];
            for ($i = $entryIdx + 1; $i < $count - 1; $i++) {
                if (count($pickedIndices) >= 2) {
                    break;
                }
                $curSource = $filtered[$i]['source'];
                if ($curSource !== $prevSource && !$this->isGenericSource($curSource)) {
                    $pickedIndices[$i] = true;
                }
                $prevSource = $curSource;
            }

            $pickedIndices[$count - 1] = true;

            // 若仍不足 3 个上游帧，从紧邻热点的上层补足
            for ($i = $count - 2; $i >= 0 && count($pickedIndices) < 3; $i--) {
                $pickedIndices[$i] = true;
            }

            ksort($pickedIndices);
            $indices = array_slice(array_keys($pickedIndices), 0, 3);
            foreach ($indices as $idx) {
                $selectedUpstream[] = $filtered[$idx];
            }
        }

        $parts = [];
        foreach ($selectedUpstream as $frame) {
            $parts[] = sprintf('%s (%.1f%%)', $frame['shortName'], $frame['totalPercent']);
        }
        $parts[] = sprintf('%s (%.1f%%)', $target['shortName'], $selfPercent);

        return implode(' -> ', $parts);
    }

    private function isBoilerplateFrame(string $className, string $methodName): bool
    {
        $lowerClass = strtolower($className);
        foreach (['java.', 'javax.', 'jdk.', 'sun.', 'com.sun.'] as $prefix) {
            if (str_starts_with($lowerClass, $prefix)) {
                return true;
            }
        }
        if (str_contains($className, '$$Lambda') || str_starts_with(strtolower($methodName), 'lambda$')) {
            return true;
        }
        if (
            str_contains($lowerClass, 'reflect.')
            || str_contains($lowerClass, 'methodaccessor')
            || str_contains($lowerClass, 'directmethodhandleaccessor')
        ) {
            return true;
        }
        return false;
    }

    private function formatShortMethodName(string $className, string $methodName, string $fullName): string
    {
        if ($className === '') {
            return $fullName;
        }
        $cleanClass = $className;
        $lambdaPos = strpos($cleanClass, '$$Lambda');
        if ($lambdaPos !== false) {
            $cleanClass = substr($cleanClass, 0, $lambdaPos) . '$$Lambda';
        }
        $dotPos = strrpos($cleanClass, '.');
        $shortClass = $dotPos !== false ? substr($cleanClass, $dotPos + 1) : $cleanClass;
        return $methodName !== '' ? "{$shortClass}.{$methodName}" : $shortClass;
    }

    /**
     * @param mixed $rawSources
     * @return list<array{name: string, version: ?string, authors: ?string}>
     */
    private function normalizeDeclaredSources(mixed $rawSources): array
    {
        if (!is_array($rawSources)) {
            return [];
        }
        $list = [];
        foreach ($rawSources as $key => $item) {
            if (is_array($item)) {
                $name = is_string($item['name'] ?? null) ? $item['name'] : (is_string($key) ? $key : '');
                if ($name === '') {
                    continue;
                }
                $list[] = [
                    'name' => $name,
                    'version' => is_string($item['version'] ?? null) ? $item['version'] : null,
                    'authors' => is_string($item['authors'] ?? null) ? $item['authors'] : null,
                ];
            } elseif (is_string($item) && $item !== '') {
                $list[] = ['name' => $item, 'version' => null, 'authors' => null];
            }
        }
        return $list;
    }

    /**
     * @param mixed $raw
     * @return array<string, int>
     */
    private function normalizeIntMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $map = [];
        foreach ($raw as $k => $v) {
            if (is_string($k) && is_numeric($v)) {
                $map[$k] = (int) $v;
            }
        }
        return $map;
    }

    /**
     * @param mixed $raw
     * @return list<array{name: string, value: string}>
     */
    private function normalizeGameRules(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $rules = [];
        foreach ($raw as $k => $v) {
            if (is_array($v)) {
                $rules[] = [
                    'name' => (string) ($v['name'] ?? $k),
                    'value' => is_bool($v['value'] ?? null)
                        ? ($v['value'] ? 'true' : 'false')
                        : (string) ($v['value'] ?? ''),
                ];
            } elseif (is_string($k)) {
                $rules[] = [
                    'name' => $k,
                    'value' => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v,
                ];
            }
        }
        return $rules;
    }

    private function toIntOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) || (is_string($value) && is_numeric($value))) {
            return (int) $value;
        }
        return null;
    }

    private function toNonNegativeIntOrNull(mixed $value): ?int
    {
        $intVal = $this->toIntOrNull($value);
        return ($intVal !== null && $intVal >= 0) ? $intVal : null;
    }

    private function toFloatOrNull(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        return null;
    }
}
