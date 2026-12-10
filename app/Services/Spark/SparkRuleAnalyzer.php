<?php

declare(strict_types=1);

namespace App\Services\Spark;

final class SparkRuleAnalyzer
{
    public const OFFICIAL_COMMANDS = [
        'profiler_basic' => '/spark profiler --timeout 60',
        'profiler_ticks_over' => '/spark profiler --only-ticks-over 50 --timeout 120',
        'health_memory_network' => '/spark healthreport --memory --network',
        'heap_summary' => '/spark heapsummary',
    ];

    private const SEVERITY_RANK = [
        'normal' => 0,
        'low' => 1,
        'medium' => 2,
        'high' => 3,
        'critical' => 4,
    ];

    /**
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    public function analyze(array $normalized): array
    {
        $reportType = (string) ($normalized['reportType'] ?? 'unknown');
        $isClient = (($normalized['server']['platformType'] ?? '') === 'client');
        $health = is_array($normalized['health'] ?? null) ? $normalized['health'] : [];
        $tps = is_array($health['tps'] ?? null) ? $health['tps'] : [];
        $mspt = is_array($health['mspt'] ?? null) ? $health['mspt'] : [];
        $gc = is_array($health['gc'] ?? null) ? $health['gc'] : [];
        $memory = is_array($health['memory'] ?? null) ? $health['memory'] : [];
        $world = is_array($normalized['world'] ?? null) ? $normalized['world'] : [];
        $profiler = is_array($normalized['profiler'] ?? null) ? $normalized['profiler'] : [];
        $heap = is_array($normalized['heap'] ?? null) ? $normalized['heap'] : null;

        $jvmConfigAudit = (new JvmConfigAuditor())->audit($normalized);

        $severity = 'normal';
        $summaryParts = [];
        $evidence = [];
        $suspectedCauses = [];
        $limitations = is_array($normalized['limitations'] ?? null) ? $normalized['limitations'] : [];

        // 1. 运行时健康基线（TPS / MSPT）
        $tpsLatest = $this->toFloatOrNull($tps['latest'] ?? null);
        $tpsMean = $this->toFloatOrNull($tps['mean'] ?? null);
        $effectiveTps = $tpsLatest ?? $tpsMean;

        $msptMean = $this->toFloatOrNull($mspt['mean'] ?? null);
        $msptMedian = $this->toFloatOrNull($mspt['median'] ?? null);
        $msptP95 = $this->toFloatOrNull($mspt['p95'] ?? null);
        $msptSampleMax = $this->toFloatOrNull($mspt['sampleMax'] ?? null) ?? $this->toFloatOrNull($mspt['max'] ?? null);
        $msptHistoricalMax5m = $this->toFloatOrNull($mspt['historicalMax5m'] ?? null);
        $msptMax = $msptSampleMax;

        $runtimeState = $this->classifyRuntimeState($effectiveTps, $msptMean, $msptP95, $msptMax);

        if ($effectiveTps !== null) {
            if ($effectiveTps < 15.0) {
                $severity = $this->elevateSeverity($severity, 'critical');
                $summaryParts[] = sprintf('TPS 严重偏低（%.2f）', $effectiveTps);
            } elseif ($effectiveTps < 18.0) {
                $severity = $this->elevateSeverity($severity, 'high');
                $summaryParts[] = sprintf('TPS 明显下降（%.2f）', $effectiveTps);
            } elseif ($effectiveTps < 19.5) {
                $severity = $this->elevateSeverity($severity, 'medium');
                $summaryParts[] = sprintf('TPS 轻微波动（%.2f）', $effectiveTps);
            }

            $evidence[] = [
                'id' => 'ev-tps',
                'category' => 'health',
                'title' => sprintf('%s TPS 为 %.2f', $isClient ? '客户端集成服务端' : '服务端', $effectiveTps),
                'metric' => 'tps',
                'value' => round($effectiveTps, 2),
                'unit' => 'tps',
                'timeScope' => 'rolling',
                'confidence' => 'high',
                'detail' => $tpsMean !== null
                    ? sprintf('当前/最近 TPS %.2f，均值 %.2f（满分 20.0）%s。', $effectiveTps, $tpsMean, $isClient ? '；仅反映本地集成服务端逻辑帧率，渲染掉帧请结合渲染线程热点排查' : '')
                    : sprintf('当前 TPS %.2f（满分 20.0）%s。', $effectiveTps, $isClient ? '；仅反映本地集成服务端逻辑帧率' : ''),
                'rawPath' => 'health.tps',
            ];
        }

        if ($msptMean !== null || $msptMax !== null) {
            $baseMspt = $msptMean ?? $msptMedian ?? 0.0;
            if ($baseMspt >= 80.0 || ($msptMax !== null && $msptMax >= 500.0)) {
                $severity = $this->elevateSeverity($severity, 'critical');
                $summaryParts[] = 'MSPT 严重超标';
            } elseif ($baseMspt >= 50.0 || ($msptMax !== null && $msptMax >= 250.0)) {
                $severity = $this->elevateSeverity($severity, 'high');
                $summaryParts[] = 'MSPT 偏高';
            } elseif ($baseMspt >= 35.0 || ($msptMax !== null && $msptMax >= 120.0)) {
                $severity = $this->elevateSeverity($severity, 'medium');
                $summaryParts[] = '存在 MSPT 尖刺或轻度压力';
            } elseif ($msptMax !== null && $msptMax >= 80.0) {
                $severity = $this->elevateSeverity($severity, 'low');
                $summaryParts[] = '存在偶发 MSPT 尖刺';
            }

            $evidence[] = [
                'id' => 'ev-mspt',
                'category' => 'health',
                'title' => sprintf(
                    '%sMSPT 均值 %s ms，峰值 %s ms',
                    $isClient ? '集成服务端 ' : '',
                    $msptMean !== null ? number_format($msptMean, 2) : '未知',
                    $msptMax !== null ? number_format($msptMax, 2) : '未知'
                ),
                'metric' => 'mspt',
                'value' => $msptMean !== null ? round($msptMean, 2) : ($msptMax !== null ? round($msptMax, 2) : null),
                'unit' => 'ms',
                'timeScope' => 'rolling',
                'confidence' => 'high',
                'detail' => sprintf(
                    '平均 MSPT=%s ms，中位数=%s ms，P95=%s ms，最大=%s ms（50ms 为 20TPS 红线）。',
                    $msptMean !== null ? number_format($msptMean, 2) : 'N/A',
                    $msptMedian !== null ? number_format($msptMedian, 2) : 'N/A',
                    $msptP95 !== null ? number_format($msptP95, 2) : 'N/A',
                    $msptMax !== null ? number_format($msptMax, 2) : 'N/A'
                ),
                'rawPath' => 'health.mspt',
            ];
        }

        if ($msptHistoricalMax5m !== null && $msptHistoricalMax5m >= 100.0 && ($msptSampleMax === null || $msptSampleMax < 50.0)) {
            $evidence[] = [
                'id' => 'ev-mspt-historical-5m',
                'category' => 'health',
                'level' => 'info',
                'title' => sprintf(
                    '采样前 5 分钟历史 MSPT 峰值 %.2f ms（本次采样最高 %.2f ms）',
                    $msptHistoricalMax5m,
                    $msptSampleMax ?? 0.0
                ),
                'metric' => 'msptHistoricalMax5m',
                'value' => round($msptHistoricalMax5m, 2),
                'unit' => 'ms',
                'timeScope' => 'rolling',
                'confidence' => 'low',
                'detail' => sprintf(
                    '采样前 5 分钟历史峰值曾达 %.2f ms，但本次采样窗口最高仅 %.2f ms，属历史瞬时波动，不作为当前采样期尖刺依据。',
                    $msptHistoricalMax5m,
                    $msptSampleMax ?? 0.0
                ),
                'rawPath' => 'health.mspt.historicalMax5m',
            ];
        }

        // 2. 全树 topSelfMethods 线程热点与 sourceBreakdown 来源归因分析
        $hotSourceCandidates = [];
        $hasPluginOrModHotspot = false;
        $coveredCauseSources = [];
        $analyzedAnySelfMethods = false;

        if ($isClient) {
            $renderThread = $this->findThreadByType($profiler, 'render');
            $renderMethods = is_array($renderThread['topSelfMethods'] ?? null)
                ? $renderThread['topSelfMethods']
                : (is_array($profiler['renderSummary']['topSelfMethods'] ?? null) ? $profiler['renderSummary']['topSelfMethods'] : []);

            $serverThread = $this->findThreadByType($profiler, 'main');
            $serverMethods = is_array($serverThread['topSelfMethods'] ?? null)
                ? $serverThread['topSelfMethods']
                : (is_array($profiler['serverSummary']['topSelfMethods'] ?? null) ? $profiler['serverSummary']['topSelfMethods'] : []);

            if ($renderMethods === [] && $serverMethods === [] && is_array($profiler['topSelfMethods'] ?? null)) {
                $renderMethods = $profiler['topSelfMethods'];
            }

            if ($renderMethods !== []) {
                $analyzedAnySelfMethods = true;
                $this->collectThreadHotspots(
                    $renderMethods,
                    'ev-thread-self-',
                    '渲染线程热点',
                    'profiler.topSelfMethods',
                    true,
                    true,
                    6,
                    $severity,
                    $evidence,
                    $suspectedCauses,
                    $hotSourceCandidates,
                    $hasPluginOrModHotspot,
                    $coveredCauseSources
                );
            }

            if ($serverMethods !== []) {
                $analyzedAnySelfMethods = true;
                $this->collectThreadHotspots(
                    $serverMethods,
                    'ev-thread-server-self-',
                    '集成服务端线程热点',
                    'profiler.serverSummary.topSelfMethods',
                    true,
                    false,
                    4,
                    $severity,
                    $evidence,
                    $suspectedCauses,
                    $hotSourceCandidates,
                    $hasPluginOrModHotspot,
                    $coveredCauseSources
                );
            }

            $renderBreakdown = is_array($renderThread['sourceBreakdown'] ?? null)
                ? $renderThread['sourceBreakdown']
                : (is_array($profiler['renderSummary']['sourceBreakdown'] ?? null)
                    ? $profiler['renderSummary']['sourceBreakdown']
                    : (is_array($profiler['sourceBreakdown'] ?? null) ? $profiler['sourceBreakdown'] : []));
            $serverBreakdown = is_array($serverThread['sourceBreakdown'] ?? null)
                ? $serverThread['sourceBreakdown']
                : (is_array($profiler['serverSummary']['sourceBreakdown'] ?? null) ? $profiler['serverSummary']['sourceBreakdown'] : []);

            $this->collectSourceBreakdownEvidence(
                $renderBreakdown,
                'ev-source-render-',
                '渲染线程',
                'profiler.sourceBreakdown',
                true,
                $evidence,
                $suspectedCauses,
                $hotSourceCandidates,
                $hasPluginOrModHotspot,
                $coveredCauseSources
            );
            $this->collectSourceBreakdownEvidence(
                $serverBreakdown,
                'ev-source-server-',
                '集成服务端线程',
                'profiler.serverSummary.sourceBreakdown',
                true,
                $evidence,
                $suspectedCauses,
                $hotSourceCandidates,
                $hasPluginOrModHotspot,
                $coveredCauseSources
            );
        } else {
            $mainThread = $this->findMainThread($profiler);
            $topSelfMethods = is_array($mainThread['topSelfMethods'] ?? null)
                ? $mainThread['topSelfMethods']
                : (is_array($profiler['topSelfMethods'] ?? null) ? $profiler['topSelfMethods'] : []);

            if ($topSelfMethods !== []) {
                $analyzedAnySelfMethods = true;
                $this->collectThreadHotspots(
                    $topSelfMethods,
                    'ev-thread-self-',
                    '主线程热点',
                    'profiler.topSelfMethods',
                    false,
                    false,
                    8,
                    $severity,
                    $evidence,
                    $suspectedCauses,
                    $hotSourceCandidates,
                    $hasPluginOrModHotspot,
                    $coveredCauseSources
                );
            }

            $serverBreakdown = is_array($mainThread['sourceBreakdown'] ?? null)
                ? $mainThread['sourceBreakdown']
                : (is_array($profiler['sourceBreakdown'] ?? null) ? $profiler['sourceBreakdown'] : []);
            $this->collectSourceBreakdownEvidence(
                $serverBreakdown,
                'ev-source-',
                '主线程',
                'profiler.sourceBreakdown',
                false,
                $evidence,
                $suspectedCauses,
                $hotSourceCandidates,
                $hasPluginOrModHotspot,
                $coveredCauseSources
            );
        }

        if ($reportType === 'sampler' && $analyzedAnySelfMethods && !$hasPluginOrModHotspot) {
            $limitations[] = $isClient
                ? '渲染线程与集成服务端热点方法均属于原版 Minecraft/Java/加载器基础框架，未发现特定模组占据显著自身耗时；禁止仅凭模组列表猜测归因。'
                : '主线程全树热点方法均属于原版 Minecraft/Java/服务端基础框架，未发现特定插件或模组方法占据显著自身耗时；禁止仅凭插件列表猜测归因。';
        }

        // 3. GC 双口径与暂停频率分析
        $this->analyzeGc($gc, $severity, $summaryParts, $evidence, $suspectedCauses);

        // 4. 内存、分配速率与内存池分析
        $this->analyzeMemory($memory, $severity, $summaryParts, $evidence, $suspectedCauses);

        // 5. Heap 内存快照分析
        if ($heap !== null && !empty($heap['hasEntries'])) {
            $this->analyzeHeap($heap, $severity, $summaryParts, $evidence, $suspectedCauses);
        }

        // 6. 世界实体与热区分析
        $this->analyzeWorld($world, $severity, $summaryParts, $evidence, $suspectedCauses);

        // 7. JVM 与服务端配置审计摘要纳入证据
        $this->analyzeAuditChecks($jvmConfigAudit, $severity, $evidence, $suspectedCauses);

        // 限制疑似原因数量并重排 rank
        usort($suspectedCauses, static function (array $a, array $b): int {
            $confRank = ['high' => 3, 'medium' => 2, 'low' => 1];
            return ($confRank[$b['confidence']] ?? 0) <=> ($confRank[$a['confidence']] ?? 0);
        });
        $suspectedCauses = array_slice($suspectedCauses, 0, 5);
        foreach ($suspectedCauses as $i => &$cause) {
            $cause['rank'] = $i + 1;
        }
        unset($cause);

        if ($summaryParts === []) {
            $summaryParts[] = $severity === 'normal'
                ? '当前各项核心性能指标未见明显异常'
                : '检测到轻微性能或配置优化空间';
        }
        $summary = implode('；', array_unique($summaryParts));

        $recommendedCommands = $this->selectOfficialCommands($reportType, $runtimeState, $memory, $heap);

        $ruleCore = [
            'reportType' => $reportType,
            'runtimeState' => $runtimeState,
            'severity' => $severity,
            'summary' => $summary,
            'evidence' => $evidence,
            'suspectedCauses' => $suspectedCauses,
            'recommendedCommands' => $recommendedCommands,
            'limitations' => array_values(array_unique($limitations)),
            'heapAnalysis' => $heap,
            'jvmConfigAudit' => $jvmConfigAudit,
            'hotSourceCandidates' => $hotSourceCandidates,
        ];

        $diagnosis = (new DiagnosticBuilder())->build($normalized, $ruleCore);

        return $ruleCore + ['diagnosis' => $diagnosis];
    }

    /**
     * @param array<string, mixed> $gc
     * @param list<string> $summaryParts
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $suspectedCauses
     */
    private function analyzeGc(
        array $gc,
        string &$severity,
        array &$summaryParts,
        array &$evidence,
        array &$suspectedCauses
    ): void {
        $platformGc = is_array($gc['platform'] ?? null) ? $gc['platform'] : [];
        $systemGc = is_array($gc['system'] ?? null) ? $gc['system'] : [];

        $hasAbnormalGc = false;

        if (!empty($platformGc['collectors'])) {
            $scope = (string) ($platformGc['scope'] ?? 'post_startup');
            $totalCols = (int) ($platformGc['totalCollections'] ?? 0);
            $estTotalMs = (float) ($platformGc['estimatedTotalTimeMs'] ?? 0.0);
            $minFreqMs = $this->toFloatOrNull($platformGc['minAvgFrequencyMs'] ?? null);
            $maxAvgPause = 0.0;
            $hasOld = (bool) ($platformGc['hasOldGc'] ?? false);

            foreach ($platformGc['collectors'] as $col) {
                $maxAvgPause = max($maxAvgPause, (float) ($col['avgTimeMs'] ?? 0.0));
            }

            $isFrequent = $scope === 'sample' && $minFreqMs !== null && $minFreqMs > 0.0 && $minFreqMs < 3000.0 && $totalCols >= 5;
            $isLongPause = $maxAvgPause >= 100.0 || ($hasOld && $maxAvgPause >= 60.0);

            if ($isLongPause || ($hasOld && $scope === 'sample' && $totalCols >= 2)) {
                $hasAbnormalGc = true;
                $severity = $this->elevateSeverity($severity, $maxAvgPause >= 200.0 ? 'high' : 'medium');
                $summaryParts[] = sprintf('GC 暂停偏长（平均 %.1f ms）', $maxAvgPause);
            } elseif ($isFrequent) {
                $hasAbnormalGc = true;
                $severity = $this->elevateSeverity($severity, 'medium');
                $summaryParts[] = sprintf('采样期 GC 较频繁（平均间隔 %.0f ms）', $minFreqMs);
            }

            $evId = $scope === 'sample' ? 'ev-gc-sample' : 'ev-gc-post-startup';
            $evidence[] = [
                'id' => $evId,
                'category' => 'gc',
                'title' => sprintf(
                    '%s GC 共 %d 次，估算累计停顿 %.1f ms',
                    $scope === 'sample' ? '采样期' : '开服后',
                    $totalCols,
                    $estTotalMs
                ),
                'metric' => 'gc',
                'value' => $totalCols,
                'unit' => 'collections',
                'timeScope' => $scope,
                'confidence' => $hasAbnormalGc ? 'medium' : 'low',
                'detail' => sprintf(
                    '口径=%s；最大平均暂停=%.2f ms，最短平均间隔=%s ms，含老年代/Full GC=%s（总耗时按 次数×平均暂停 估算）。%s',
                    $scope,
                    $maxAvgPause,
                    $minFreqMs !== null ? number_format($minFreqMs, 0) : 'N/A',
                    $hasOld ? '是' : '否',
                    $hasAbnormalGc ? '' : '当前 GC 表现正常，不作为卡顿主要根因。'
                ),
                'rawPath' => 'health.gc.platform',
            ];

            if ($hasAbnormalGc) {
                $suspectedCauses[] = [
                    'rank' => count($suspectedCauses) + 1,
                    'name' => '垃圾回收 (GC) 停顿或频率偏高',
                    'category' => 'JVM',
                    'reason' => sprintf('平台统计(%s)显示平均停顿 %.1f ms%s。', $scope, $maxAvgPause, $minFreqMs !== null ? sprintf('，最短间隔 %.0f ms', $minFreqMs) : ''),
                    'confidence' => 'medium',
                    'evidenceIds' => [$evId],
                    'how_to_verify' => '结合内存分配速率与 JVM 启动参数，使用 /spark healthreport --memory --network 观察内存池与 GC 趋势。',
                ];
            }
        }

        if (!empty($systemGc['collectors'])) {
            $sysCols = (int) ($systemGc['totalCollections'] ?? 0);
            $sysEstMs = (float) ($systemGc['estimatedTotalTimeMs'] ?? 0.0);
            $evidence[] = [
                'id' => 'ev-gc-uptime',
                'category' => 'gc',
                'title' => sprintf('JVM 启动至今累计 GC %d 次（uptime 口径）', $sysCols),
                'metric' => 'gc_uptime',
                'value' => $sysCols,
                'unit' => 'collections',
                'timeScope' => 'uptime',
                'confidence' => 'low',
                'detail' => sprintf('systemStatistics.gc 为 JVM 启动至今累计值（估算累计停顿 %.1f ms），仅作背景参考，不可用于单次采样对比或单独判定当前卡顿。', $sysEstMs),
                'rawPath' => 'health.gc.system',
            ];
        }
    }

    /**
     * @param array<string, mixed> $memory
     * @param list<string> $summaryParts
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $suspectedCauses
     */
    private function analyzeMemory(
        array $memory,
        string &$severity,
        array &$summaryParts,
        array &$evidence,
        array &$suspectedCauses
    ): void {
        $heapUsage = $this->toFloatOrNull($memory['heap']['usagePercent'] ?? null);
        $heapUsedMB = $this->toFloatOrNull($memory['heap']['usedMB'] ?? null);
        $heapMaxMB = $this->toFloatOrNull($memory['heap']['maxMB'] ?? null);

        if ($heapUsage !== null && $heapUsedMB !== null && $heapMaxMB !== null) {
            $conf = $heapUsage >= 90.0 ? 'high' : ($heapUsage >= 80.0 ? 'medium' : 'low');
            if ($heapUsage >= 92.0) {
                $severity = $this->elevateSeverity($severity, 'high');
                $summaryParts[] = sprintf('堆内存占用极高（%.1f%%）', $heapUsage);
            } elseif ($heapUsage >= 85.0) {
                $severity = $this->elevateSeverity($severity, 'medium');
                $summaryParts[] = sprintf('堆内存占用偏高（%.1f%%）', $heapUsage);
            }

            $evidence[] = [
                'id' => 'ev-memory-heap',
                'category' => 'memory',
                'title' => sprintf('JVM 堆内存占用 %.1f%%（%.1f / %.1f MB）', $heapUsage, $heapUsedMB, $heapMaxMB),
                'metric' => 'heapUsagePercent',
                'value' => round($heapUsage, 2),
                'unit' => '%',
                'timeScope' => 'instant',
                'confidence' => $conf,
                'detail' => sprintf('已用 %.2f MB，最大 %.2f MB（按 1 MiB = 1048576 字节精确换算）。', $heapUsedMB, $heapMaxMB),
                'rawPath' => 'health.memory.heap',
            ];

            if ($heapUsage >= 88.0) {
                $suspectedCauses[] = [
                    'rank' => count($suspectedCauses) + 1,
                    'name' => 'JVM 堆内存接近上限',
                    'category' => '内存',
                    'reason' => sprintf('堆内存使用率已达 %.1f%%，剩余空间紧张可能引发频繁 Old GC。', $heapUsage),
                    'confidence' => $conf,
                    'evidenceIds' => ['ev-memory-heap'],
                    'how_to_verify' => '在内存高占用时执行 /spark heapsummary 查看主要驻留对象类型。',
                ];
            }
        }

        $allocMbs = $this->toFloatOrNull($memory['allocMBSLast1m'] ?? null);
        if ($allocMbs !== null && $allocMbs > 0.0) {
            $allocHigh = $allocMbs >= 800.0;
            if ($allocHigh) {
                $severity = $this->elevateSeverity($severity, 'medium');
                $summaryParts[] = sprintf('内存分配速率较高（%.1f MB/s）', $allocMbs);
            }
            $evidence[] = [
                'id' => 'ev-alloc-rate',
                'category' => 'memory',
                'title' => sprintf('近 1 分钟内存分配速率 %.1f MB/s', $allocMbs),
                'metric' => 'allocMBSLast1m',
                'value' => round($allocMbs, 2),
                'unit' => 'MB/s',
                'timeScope' => 'rolling',
                'confidence' => $allocHigh ? 'medium' : 'low',
                'detail' => sprintf('每分钟分配约 %.1f MB/s 短生命周期或常驻对象，分配速率过高会增加年轻代回收压力。', $allocMbs),
                'rawPath' => 'health.memory.allocMBSLast1m',
            ];
        }
    }

    /**
     * @param array<string, mixed> $heap
     * @param list<string> $summaryParts
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $suspectedCauses
     */
    private function analyzeHeap(
        array $heap,
        string &$severity,
        array &$summaryParts,
        array &$evidence,
        array &$suspectedCauses
    ): void {
        $totalMB = (float) ($heap['totalMB'] ?? 0.0);
        $totalInstances = (int) ($heap['totalInstances'] ?? 0);
        $suspects = is_array($heap['leakSuspects'] ?? null) ? $heap['leakSuspects'] : [];
        $topEntries = is_array($heap['topEntries'] ?? null) ? $heap['topEntries'] : [];

        if ($totalMB > 0.0) {
            $evidence[] = [
                'id' => 'ev-heap-summary',
                'category' => 'heap',
                'title' => sprintf('Heap 快照总计 %.2f MB（%d 个对象实例）', $totalMB, $totalInstances),
                'metric' => 'heapTotalMB',
                'value' => round($totalMB, 2),
                'unit' => 'MB',
                'timeScope' => 'instant',
                'confidence' => 'high',
                'detail' => '统计来自 spark HeapData.entries 内存直方图。',
                'rawPath' => 'heap.totalMB',
            ];
        }

        foreach (array_slice($suspects !== [] ? $suspects : $topEntries, 0, 3) as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $pct = (float) ($entry['percent'] ?? 0.0);
            $sizeMB = (float) ($entry['sizeMB'] ?? 0.0);
            $type = (string) ($entry['displayType'] ?? $entry['type'] ?? 'unknown');
            $risk = $entry['leakRisk'] ?? null;

            if ($risk === 'high' && $pct >= 15.0) {
                $severity = $this->elevateSeverity($severity, 'medium');
                $summaryParts[] = sprintf('堆内存集中于高风险对象 %s', $type);
            }

            $evId = 'ev-heap-' . ($idx + 1);
            $evidence[] = [
                'id' => $evId,
                'category' => 'heap',
                'title' => sprintf('Heap 大户 %s 占 %.2f%%（%.2f MB）', $type, $pct, $sizeMB),
                'metric' => 'heapEntryPercent',
                'value' => round($pct, 2),
                'unit' => '%',
                'timeScope' => 'instant',
                'confidence' => $pct >= 15.0 ? 'medium' : 'low',
                'detail' => sprintf(
                    '实例数=%d，占用=%.2f MB（%.2f%%）%s。',
                    (int) ($entry['instances'] ?? 0),
                    $sizeMB,
                    $pct,
                    is_string($entry['leakReason'] ?? null) ? '；风险提示：' . $entry['leakReason'] : ''
                ),
                'rawPath' => 'heap.topEntries[' . $idx . ']',
            ];

            if ($risk !== null && $pct >= 10.0) {
                $suspectedCauses[] = [
                    'rank' => count($suspectedCauses) + 1,
                    'name' => "内存对象堆积嫌疑: {$type}",
                    'category' => '内存',
                    'reason' => sprintf('%s 占用堆快照 %.2f%%（%.2f MB），%s。', $type, $pct, $sizeMB, (string) ($entry['leakReason'] ?? '需核查对象生命周期')),
                    'confidence' => 'low',
                    'evidenceIds' => [$evId],
                    'how_to_verify' => 'Heap 直方图仅显示对象占比而非完整引用链，建议在不同时间点再次运行 /spark heapsummary 观察该类实例数是否持续单调增长。',
                ];
            }
        }
    }

    /**
     * @param array<string, mixed> $world
     * @param list<string> $summaryParts
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $suspectedCauses
     */
    private function analyzeWorld(
        array $world,
        string &$severity,
        array &$summaryParts,
        array &$evidence,
        array &$suspectedCauses
    ): void {
        $totalEntities = $this->toIntOrNull($world['totalEntities'] ?? null);
        if ($totalEntities !== null && $totalEntities > 0) {
            $entityHigh = $totalEntities >= 3000;
            if ($entityHigh) {
                $severity = $this->elevateSeverity($severity, 'medium');
                $summaryParts[] = sprintf('世界实体总数偏高（%d）', $totalEntities);
            }

            $topEntStr = '';
            $entityCounts = is_array($world['entityCounts'] ?? null) ? $world['entityCounts'] : [];
            if ($entityCounts !== []) {
                $topSlices = [];
                foreach (array_slice($entityCounts, 0, 5, true) as $eType => $cnt) {
                    $topSlices[] = "{$eType}={$cnt}";
                }
                $topEntStr = '主要实体：' . implode(', ', $topSlices) . '。';
            }

            $evidence[] = [
                'id' => 'ev-world-entities',
                'category' => 'world',
                'title' => sprintf('已加载世界总实体数 %d', $totalEntities),
                'metric' => 'totalEntities',
                'value' => $totalEntities,
                'unit' => 'entities',
                'timeScope' => 'instant',
                'confidence' => $entityHigh ? 'medium' : 'low',
                'detail' => $topEntStr !== '' ? $topEntStr : '来自 platformStatistics.world 统计。',
                'rawPath' => 'world.totalEntities',
            ];
        }

        $hotChunks = is_array($world['hotChunks'] ?? null) ? $world['hotChunks'] : [];
        if ($hotChunks !== [] && is_array($hotChunks[0])) {
            $topChunk = $hotChunks[0];
            $cCount = (int) ($topChunk['totalEntities'] ?? 0);
            if ($cCount >= 80) {
                $severity = $this->elevateSeverity($severity, $cCount >= 200 ? 'high' : 'medium');
                $evId = 'ev-hotchunk-1';
                $evidence[] = [
                    'id' => $evId,
                    'category' => 'world',
                    'title' => sprintf('热点区块 (%s %d, %d) 聚集 %d 个实体', (string) $topChunk['world'], (int) $topChunk['x'], (int) $topChunk['z'], $cCount),
                    'metric' => 'chunkEntities',
                    'value' => $cCount,
                    'unit' => 'entities',
                    'timeScope' => 'instant',
                    'confidence' => 'high',
                    'detail' => sprintf(
                        '区块坐标 (%d, %d)（方块坐标约 %d, %d）实体密度异常偏高。',
                        (int) $topChunk['x'],
                        (int) $topChunk['z'],
                        ((int) $topChunk['x']) * 16,
                        ((int) $topChunk['z']) * 16
                    ),
                    'rawPath' => 'world.hotChunks[0]',
                ];
                $suspectedCauses[] = [
                    'rank' => count($suspectedCauses) + 1,
                    'name' => sprintf('局部区块实体密集（%s 区块 %d,%d）', (string) $topChunk['world'], (int) $topChunk['x'], (int) $topChunk['z']),
                    'category' => '实体',
                    'reason' => sprintf('单区块实体数高达 %d，常见于超大型刷怪塔、养殖场或掉落物堆积。', $cCount),
                    'confidence' => 'medium',
                    'evidenceIds' => [$evId],
                    'how_to_verify' => '前往该区块检查实体/掉落物数量，清理或限制聚集密度后复测。',
                ];
            }
        }
    }

    /**
     * @param array<string, mixed> $audit
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $suspectedCauses
     */
    private function analyzeAuditChecks(
        array $audit,
        string &$severity,
        array &$evidence,
        array &$suspectedCauses
    ): void {
        $checks = is_array($audit['checks'] ?? null) ? $audit['checks'] : [];
        foreach ($checks as $check) {
            if (!is_array($check)) {
                continue;
            }
            $status = (string) ($check['status'] ?? 'info');
            if ($status !== 'warn' && $status !== 'critical') {
                continue;
            }
            if ($status === 'critical') {
                $severity = $this->elevateSeverity($severity, 'high');
            } elseif ($severity === 'normal') {
                $severity = $this->elevateSeverity($severity, 'low');
            }

            $evId = 'ev-audit-' . (string) ($check['id'] ?? 'check');
            $evidence[] = [
                'id' => $evId,
                'category' => (string) ($check['category'] ?? 'config'),
                'title' => (string) ($check['title'] ?? ''),
                'metric' => (string) ($check['key'] ?? ''),
                'value' => (string) ($check['actual'] ?? ''),
                'unit' => '',
                'timeScope' => 'config',
                'confidence' => $status === 'critical' ? 'high' : 'medium',
                'detail' => (string) ($check['description'] ?? '') . ' 建议：' . (string) ($check['recommendation'] ?? ''),
                'rawPath' => 'jvmConfigAudit.' . (string) ($check['id'] ?? ''),
            ];

            if ($status === 'critical') {
                $suspectedCauses[] = [
                    'rank' => count($suspectedCauses) + 1,
                    'name' => (string) ($check['title'] ?? 'JVM/配置严重风险'),
                    'category' => ($check['category'] ?? '') === 'jvm' ? 'JVM' : '未知',
                    'reason' => (string) ($check['description'] ?? ''),
                    'confidence' => 'high',
                    'evidenceIds' => [$evId],
                    'how_to_verify' => (string) ($check['recommendation'] ?? ''),
                ];
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $methods
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $suspectedCauses
     * @param array<string, float> $hotSourceCandidates
     * @param array<string, true> $coveredCauseSources
     */
    private function collectThreadHotspots(
        array $methods,
        string $evPrefix,
        string $roleLabel,
        string $rawPathPrefix,
        bool $isClient,
        bool $isRenderThread,
        int $limit,
        string &$severity,
        array &$evidence,
        array &$suspectedCauses,
        array &$hotSourceCandidates,
        bool &$hasPluginOrModHotspot,
        array &$coveredCauseSources
    ): void {
        foreach (array_slice($methods, 0, $limit) as $idx => $method) {
            if (!is_array($method)) {
                continue;
            }
            $selfPct = (float) ($method['selfPercent'] ?? 0.0);
            $totalPct = (float) ($method['totalPercent'] ?? $method['percent'] ?? 0.0);
            $name = (string) ($method['name'] ?? 'unknown');
            $source = (string) ($method['source'] ?? 'unknown');
            $sourceKind = (string) ($method['sourceKind'] ?? 'package');

            if ($selfPct < 2.0) {
                continue;
            }

            $isSpecificSource = !$this->isGenericSource($source);
            if ($isSpecificSource) {
                $hasPluginOrModHotspot = true;
                $hotSourceCandidates[$source] = ($hotSourceCandidates[$source] ?? 0.0) + $selfPct;
            }

            $confidence = $selfPct >= 10.0 ? 'high' : ($selfPct >= 4.0 ? 'medium' : 'low');
            if ($isRenderThread) {
                // 渲染线程持续满载绘制，阈值高于服务端主线程以免正常满帧误报 medium
                if ($selfPct >= 30.0) {
                    $severity = $this->elevateSeverity($severity, 'high');
                } elseif ($selfPct >= 18.0) {
                    $severity = $this->elevateSeverity($severity, 'medium');
                } elseif ($selfPct >= 8.0) {
                    $severity = $this->elevateSeverity($severity, 'low');
                }
            } else {
                if ($selfPct >= 25.0) {
                    $severity = $this->elevateSeverity($severity, 'high');
                } elseif ($selfPct >= 10.0) {
                    $severity = $this->elevateSeverity($severity, 'medium');
                }
            }

            $evId = $evPrefix . ($idx + 1);
            $attributionPath = trim((string) ($method['attributionPath'] ?? ''));
            $callPathStr = $attributionPath !== ''
                ? $attributionPath
                : (is_array($method['callPath'] ?? null)
                    ? implode(' -> ', array_slice($method['callPath'], -4))
                    : $name);

            $evidence[] = [
                'id' => $evId,
                'category' => 'profiler',
                'title' => sprintf('%s %s（自身占比 %.2f%%）', $roleLabel, $name, $selfPct),
                'metric' => 'selfPercent',
                'value' => round($selfPct, 2),
                'unit' => '%',
                'timeScope' => 'sample',
                'confidence' => $confidence,
                'detail' => sprintf(
                    '来源=%s(%s)，自身占比 %.2f%%，含子调用占比 %.2f%%%s，归因路径：%s。',
                    $source,
                    $sourceKind,
                    $selfPct,
                    $totalPct,
                    isset($method['selfMsPerTick']) && $method['selfMsPerTick'] !== null
                        ? sprintf('，自身耗时 %.3f ms/tick', (float) $method['selfMsPerTick'])
                        : '',
                    $callPathStr
                ),
                'rawPath' => "{$rawPathPrefix}[{$idx}]",
            ];

            if ($selfPct >= 5.0 || ($isSpecificSource && $selfPct >= 3.0)) {
                $causeCategory = $this->inferCauseCategory($name, $source, $isSpecificSource, $isClient);
                if ($isSpecificSource) {
                    $coveredCauseSources[strtolower($source)] = true;
                }
                $threadScope = $isRenderThread ? '渲染线程' : ($isClient ? '集成服务端线程' : '主线程');
                $suspectedCauses[] = [
                    'rank' => count($suspectedCauses) + 1,
                    'name' => $isSpecificSource ? "来源 {$source} {$threadScope}热点 ({$name})" : "{$threadScope}热点方法 {$name}",
                    'category' => $causeCategory,
                    'reason' => sprintf(
                        '%s全树自身占比达 %.2f%%（含子调用 %.2f%%）%s。',
                        $threadScope,
                        $selfPct,
                        $totalPct,
                        $attributionPath !== '' ? "，归因链：{$attributionPath}" : '，属于直接执行热点'
                    ),
                    'confidence' => $confidence,
                    'evidenceIds' => [$evId],
                    'how_to_verify' => $isClient
                        ? '核对调用归因链及对应模组/光影渲染设置，调整后在相同场景重新采样对比 selfPercent 变化。'
                        : '核对调用路径与对应配置/插件功能，并在调整后使用官方采样命令复测对比 selfPercent 变化。',
                ];
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $breakdown
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $suspectedCauses
     * @param array<string, float> $hotSourceCandidates
     * @param array<string, true> $coveredCauseSources
     */
    private function collectSourceBreakdownEvidence(
        array $breakdown,
        string $evPrefix,
        string $threadLabel,
        string $rawPathPrefix,
        bool $isClient,
        array &$evidence,
        array &$suspectedCauses,
        array &$hotSourceCandidates,
        bool &$hasPluginOrModHotspot,
        array &$coveredCauseSources
    ): void {
        $count = 0;
        foreach ($breakdown as $idx => $item) {
            if (!is_array($item) || ($item['category'] ?? '') !== 'mod_or_plugin') {
                continue;
            }
            $srcName = trim((string) ($item['source'] ?? $item['name'] ?? ''));
            if ($srcName === '') {
                continue;
            }
            $selfPct = (float) ($item['selfPercent'] ?? 0.0);
            $inclusivePct = (float) ($item['inclusivePercent'] ?? $item['totalPercent'] ?? 0.0);
            if ($selfPct < 3.0 && $inclusivePct < 10.0) {
                continue;
            }

            $hasPluginOrModHotspot = true;
            $hotSourceCandidates[$srcName] = max($hotSourceCandidates[$srcName] ?? 0.0, $selfPct);

            $topMethods = is_array($item['topMethods'] ?? null) ? $item['topMethods'] : [];
            $methodParts = [];
            foreach (array_slice($topMethods, 0, 3) as $m) {
                if (is_array($m) && isset($m['name'])) {
                    $methodParts[] = sprintf('%s (%.2f%%)', (string) $m['name'], (float) ($m['selfPercent'] ?? 0.0));
                }
            }
            $methodsStr = $methodParts !== [] ? implode('、', $methodParts) : '分散于多个调用栈';

            $slug = preg_replace('/[^a-z0-9_-]/i', '_', strtolower($srcName)) ?: (string) $idx;
            $evId = $evPrefix . $slug;
            $confidence = ($selfPct >= 8.0 || $inclusivePct >= 30.0) ? 'high' : (($selfPct >= 3.0 || $inclusivePct >= 15.0) ? 'medium' : 'low');

            $evidence[] = [
                'id' => $evId,
                'category' => 'profiler',
                'title' => sprintf('%s来源聚合 %s（自耗时 %.2f%%，含子调用 %.2f%%）', $threadLabel, $srcName, $selfPct, $inclusivePct),
                'metric' => 'sourceBreakdown',
                'value' => round($selfPct > 0.0 ? $selfPct : $inclusivePct, 2),
                'unit' => '%',
                'timeScope' => 'sample',
                'confidence' => $confidence,
                'detail' => sprintf(
                    '线程=%s，来源=%s，自身累计占比 %.2f%%，含子调用去重占比 %.2f%%，代表自耗时方法：%s。',
                    $threadLabel,
                    $srcName,
                    $selfPct,
                    $inclusivePct,
                    $methodsStr
                ),
                'rawPath' => "{$rawPathPrefix}[{$idx}]",
            ];

            $lowerSrc = strtolower($srcName);
            if (!isset($coveredCauseSources[$lowerSrc]) && ($selfPct >= 4.0 || $inclusivePct >= 20.0)) {
                $coveredCauseSources[$lowerSrc] = true;
                $suspectedCauses[] = [
                    'rank' => count($suspectedCauses) + 1,
                    'name' => "来源 {$srcName} 在{$threadLabel}累计开销较高",
                    'category' => $isClient ? '模组' : '插件',
                    'reason' => sprintf(
                        '按全树聚合统计，%s 在%s自身累计占比 %.2f%%（含子调用 %.2f%%），主要集中在 %s。',
                        $srcName,
                        $threadLabel,
                        $selfPct,
                        $inclusivePct,
                        $methodsStr
                    ),
                    'confidence' => $confidence === 'high' ? 'medium' : $confidence,
                    'evidenceIds' => [$evId],
                    'how_to_verify' => $isClient
                        ? "在相同测试场景对比调整或临时关闭 {$srcName} 相关功能后的采样结果，观察 selfPercent 与帧率变化。"
                        : "核查 {$srcName} 相关任务或配置，并在低峰期复测对比 selfPercent 与 MSPT 变化。",
                ];
            }

            $count++;
            if ($count >= 5) {
                break;
            }
        }
    }

    private function isGenericSource(string $source): bool
    {
        return in_array(
            strtolower(trim($source)),
            ['minecraft', 'java', 'library', 'paper', 'spigot', 'forge', 'neoforge', 'fabric', 'bukkit', 'purpur', 'unknown'],
            true
        );
    }

    /**
     * @param array<string, mixed> $profiler
     * @return array<string, mixed>
     */
    private function findThreadByType(array $profiler, string $type): array
    {
        $threads = is_array($profiler['threads'] ?? null) ? $profiler['threads'] : [];
        foreach ($threads as $thread) {
            if (is_array($thread) && ($thread['type'] ?? '') === $type) {
                return $thread;
            }
        }
        return [];
    }

    /**
     * @param array<string, mixed> $profiler
     * @return array<string, mixed>
     */
    private function findMainThread(array $profiler): array
    {
        $main = $this->findThreadByType($profiler, 'main');
        if ($main !== []) {
            return $main;
        }
        $threads = is_array($profiler['threads'] ?? null) ? $profiler['threads'] : [];
        return is_array($threads[0] ?? null) ? $threads[0] : [];
    }

    private function classifyRuntimeState(?float $tps, ?float $msptMean, ?float $msptP95, ?float $msptMax): string
    {
        if ($tps === null && $msptMean === null && $msptMax === null) {
            return 'unknown';
        }
        if (($tps !== null && $tps < 19.0) || ($msptMean !== null && $msptMean >= 45.0)) {
            return 'sustained_slowdown';
        }
        if (($msptMax !== null && $msptMax >= 100.0) || ($msptP95 !== null && $msptP95 >= 50.0)) {
            return 'spikes';
        }
        return 'normal';
    }

    private function inferCauseCategory(string $methodName, string $source, bool $isSpecificSource, bool $isClient = false): string
    {
        $lower = strtolower($methodName);
        if (str_contains($lower, 'entity') || str_contains($lower, 'pathfinder') || str_contains($lower, 'mob')) {
            return '实体';
        }
        if (str_contains($lower, 'chunk') || str_contains($lower, 'regionfile') || str_contains($lower, 'levelstorage')) {
            return '区块';
        }
        if (str_contains($lower, 'hopper') || str_contains($lower, 'redstone') || str_contains($lower, 'piston')) {
            return '红石';
        }
        if (str_contains($lower, 'sql') || str_contains($lower, 'jdbc') || str_contains($lower, 'hikari') || str_contains($lower, 'sqlite') || str_contains($lower, 'mysql')) {
            return '数据库';
        }
        if (str_contains($lower, 'netty') || str_contains($lower, 'socket') || str_contains($lower, 'packet')) {
            return '网络';
        }
        if ($isSpecificSource) {
            return $isClient ? '模组' : '插件';
        }
        return '未知';
    }

    /**
     * 仅返回官方真实存在的 spark 命令，严禁输出非法/虚构命令。
     *
     * @param array<string, mixed> $memory
     * @param array<string, mixed>|null $heap
     * @return list<string>
     */
    private function selectOfficialCommands(string $reportType, string $runtimeState, array $memory, ?array $heap): array
    {
        $commands = [];

        if ($runtimeState === 'spikes') {
            $commands[] = self::OFFICIAL_COMMANDS['profiler_ticks_over'];
            $commands[] = self::OFFICIAL_COMMANDS['profiler_basic'];
        } elseif ($reportType === 'health' || $reportType === 'unknown') {
            $commands[] = self::OFFICIAL_COMMANDS['profiler_basic'];
            $commands[] = self::OFFICIAL_COMMANDS['health_memory_network'];
        } else {
            $commands[] = self::OFFICIAL_COMMANDS['profiler_basic'];
            $commands[] = self::OFFICIAL_COMMANDS['profiler_ticks_over'];
        }

        $heapUsage = $this->toFloatOrNull($memory['heap']['usagePercent'] ?? null);
        if ($reportType === 'heap' || ($heap !== null && !empty($heap['hasEntries'])) || ($heapUsage !== null && $heapUsage >= 80.0)) {
            $commands[] = self::OFFICIAL_COMMANDS['heap_summary'];
        } else {
            $commands[] = self::OFFICIAL_COMMANDS['health_memory_network'];
        }

        return array_values(array_unique($commands));
    }

    private function elevateSeverity(string $current, string $candidate): string
    {
        return (self::SEVERITY_RANK[$candidate] ?? 0) > (self::SEVERITY_RANK[$current] ?? 0)
            ? $candidate
            : $current;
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
}
