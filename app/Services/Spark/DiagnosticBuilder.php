<?php

declare(strict_types=1);

namespace App\Services\Spark;

final class DiagnosticBuilder
{
    public const DIAGNOSTIC_VERSION = 2;

    /**
     * 生成确定性 DiagnosticReport，供前端展示与阶段 3 AI EvidenceGuard 强校验。
     *
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleCore
     * @return array<string, mixed>
     */
    public function build(array $normalized, array $ruleCore): array
    {
        $reportType = (string) ($normalized['reportType'] ?? 'unknown');
        $runtime = (string) ($ruleCore['runtimeState'] ?? 'unknown');
        $severity = (string) ($ruleCore['severity'] ?? 'normal');
        $evidence = is_array($ruleCore['evidence'] ?? null) ? array_values($ruleCore['evidence']) : [];
        $suspectedCauses = is_array($ruleCore['suspectedCauses'] ?? null) ? $ruleCore['suspectedCauses'] : [];
        $audit = is_array($ruleCore['jvmConfigAudit'] ?? null) ? $ruleCore['jvmConfigAudit'] : [];
        $hotSources = is_array($ruleCore['hotSourceCandidates'] ?? null) ? $ruleCore['hotSourceCandidates'] : [];
        $commands = is_array($ruleCore['recommendedCommands'] ?? null)
            ? array_values($ruleCore['recommendedCommands'])
            : [SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_basic']];

        $evidenceQuality = $this->evaluateEvidenceQuality($normalized, $reportType, $evidence);
        $localization = $this->evaluateLocalization($runtime, $hotSources, $suspectedCauses, $evidence);

        $headline = $this->buildHeadline($runtime, $severity, $evidenceQuality, (string) ($ruleCore['summary'] ?? ''));
        $actions = $this->buildActions($normalized, $ruleCore, $commands);
        $findings = $this->buildFindings($normalized, $ruleCore, $evidence, $actions, $runtime, $severity);

        $nextStep = $actions !== []
            ? (string) ($actions[0]['title'] ?? $commands[0] ?? '按建议复测采样')
            : ($commands[0] ?? SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_basic']);

        $samplingAdvice = $this->buildSamplingAdvice($reportType, $runtime, $evidenceQuality, $commands);

        return [
            'version' => self::DIAGNOSTIC_VERSION,
            'runtime' => $runtime,
            'localization' => $localization,
            'evidenceQuality' => $evidenceQuality,
            'headline' => $headline,
            'nextStep' => $nextStep,
            'evidence' => $evidence,
            'findings' => $findings,
            'actions' => $actions,
            'samplingAdvice' => $samplingAdvice,
        ];
    }

    /**
     * @param array<string, mixed> $normalized
     * @param list<array<string, mixed>> $evidence
     * @return 'sufficient'|'limited'|'missing'
     */
    private function evaluateEvidenceQuality(array $normalized, string $reportType, array $evidence): string
    {
        if ($evidence === []) {
            return 'missing';
        }

        $tps = $normalized['health']['tps']['latest'] ?? $normalized['health']['tps']['mean'] ?? null;
        $mspt = $normalized['health']['mspt']['mean'] ?? $normalized['health']['mspt']['max'] ?? null;
        $hasHealthBaseline = $tps !== null || $mspt !== null;

        if ($reportType === 'sampler') {
            $threads = $normalized['profiler']['threads'] ?? [];
            $hasTree = is_array($threads) && $threads !== [];
            $treeIncomplete = false;
            foreach ($threads as $t) {
                if (is_array($t) && !empty($t['treeIncomplete'])) {
                    $treeIncomplete = true;
                    break;
                }
            }
            if ($hasHealthBaseline && $hasTree && !$treeIncomplete) {
                return 'sufficient';
            }
            return ($hasHealthBaseline || $hasTree) ? 'limited' : 'missing';
        }

        if ($reportType === 'heap') {
            $hasEntries = !empty($normalized['heap']['hasEntries']);
            return $hasEntries ? ($hasHealthBaseline ? 'sufficient' : 'limited') : 'missing';
        }

        if ($reportType === 'health') {
            return $hasHealthBaseline ? 'limited' : 'missing';
        }

        return $hasHealthBaseline ? 'limited' : 'missing';
    }

    /**
     * @param array<string, float> $hotSources
     * @param list<array<string, mixed>> $suspectedCauses
     * @param list<array<string, mixed>> $evidence
     * @return 'anomaly'|'subsystem'|'source_candidate'|'unresolved'
     */
    private function evaluateLocalization(
        string $runtime,
        array $hotSources,
        array $suspectedCauses,
        array $evidence
    ): string {
        if ($hotSources !== []) {
            return 'source_candidate';
        }
        if ($suspectedCauses !== []) {
            return 'subsystem';
        }
        if ($runtime !== 'normal' && $runtime !== 'unknown' && $evidence !== []) {
            return 'anomaly';
        }
        return 'unresolved';
    }

    private function buildHeadline(string $runtime, string $severity, string $quality, string $summary): string
    {
        if ($quality === 'missing') {
            return '关键采样或健康指标缺失，暂无法确认性能瓶颈';
        }

        $prefix = match ($runtime) {
            'sustained_slowdown' => '服务器存在持续主线程负载偏高',
            'spikes' => '服务器平均运行平稳，但存在瞬时 MSPT 尖刺',
            'normal' => '服务器核心运行指标处于正常区间',
            default => '服务器性能状态待进一步采样确认',
        };

        if ($summary !== '' && $severity !== 'normal') {
            return "{$prefix}：{$summary}";
        }
        return $prefix;
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleCore
     * @param list<string> $commands
     * @return list<array<string, mixed>>
     */
    private function buildActions(array $normalized, array $ruleCore, array $commands): array
    {
        $actions = [];
        $priority = 1;

        $auditChecks = is_array($ruleCore['jvmConfigAudit']['checks'] ?? null)
            ? $ruleCore['jvmConfigAudit']['checks']
            : [];

        foreach ($auditChecks as $check) {
            if (!is_array($check) || !in_array($check['status'] ?? '', ['critical', 'warn'], true)) {
                continue;
            }
            $actions[] = [
                'id' => 'action-' . (string) ($check['id'] ?? 'audit-' . $priority),
                'priority' => $priority++,
                'title' => (string) ($check['title'] ?? '调整 JVM/服务端配置'),
                'appliesWhen' => sprintf('当前 %s 为 %s（建议 %s）', (string) ($check['key'] ?? ''), (string) ($check['actual'] ?? ''), (string) ($check['recommended'] ?? '')),
                'location' => (string) ($check['source'] ?? '服务器配置文件'),
                'steps' => [
                    '备份当前启动脚本或配置文件。',
                    (string) ($check['recommendation'] ?? '按建议调整对应参数。'),
                    '重启服务端并在高峰时段复测验证。',
                ],
                'risk' => ($check['status'] ?? '') === 'critical' ? 'high' : 'low',
                'rollback' => '恢复备份的原启动脚本或配置文件并重启服务端。',
                'retest' => $commands[0] ?? SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_basic'],
            ];
            if (count($actions) >= 3) {
                break;
            }
        }

        $hotChunks = is_array($normalized['world']['hotChunks'] ?? null) ? $normalized['world']['hotChunks'] : [];
        if ($hotChunks !== [] && (int) ($hotChunks[0]['totalEntities'] ?? 0) >= 80) {
            $c = $hotChunks[0];
            $actions[] = [
                'id' => 'action-world-hotchunk',
                'priority' => $priority++,
                'title' => sprintf('排查高密度实体区块（%s %d,%d）', (string) $c['world'], (int) $c['x'], (int) $c['z']),
                'appliesWhen' => sprintf('单区块实体数达 %d 个', (int) $c['totalEntities']),
                'location' => sprintf('世界 %s 区块 (%d, %d)', (string) $c['world'], (int) $c['x'], (int) $c['z']),
                'steps' => [
                    sprintf('传送至方块坐标 (%d, ~, %d) 附近排查密集刷怪塔或掉落物。', ((int) $c['x']) * 16, ((int) $c['z']) * 16),
                    '清理异常堆积实体并配置合理的生物密度/漏斗限制。',
                ],
                'risk' => 'medium',
                'rollback' => '清理前先记录坐标或备份区块文件，避免误删玩家养殖动物或展示实体。',
                'retest' => SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_basic'],
            ];
        }

        $runtime = (string) ($ruleCore['runtimeState'] ?? 'unknown');
        $retestCmd = $runtime === 'spikes'
            ? SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_ticks_over']
            : ($commands[0] ?? SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_basic']);

        $actions[] = [
            'id' => 'action-retest-spark',
            'priority' => $priority,
            'title' => '在负载时段采集规范 spark 报告用于前后对比',
            'appliesWhen' => '需要精确定位热点方法或验证优化前后效果时',
            'location' => '游戏内或服务端控制台',
            'steps' => [
                '在玩家反馈卡顿或高峰在线时段执行官方采样命令。',
                '等待采样自动结束并获取新的 spark 链接，使用报告对比功能核对前后差异。',
            ],
            'risk' => 'low',
            'rollback' => '采样为只读观测操作，无配置改动，无需回滚。',
            'retest' => $retestCmd,
        ];

        return $actions;
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleCore
     * @param list<array<string, mixed>> $evidence
     * @param list<array<string, mixed>> $actions
     * @return list<array<string, mixed>>
     */
    private function buildFindings(
        array $normalized,
        array $ruleCore,
        array $evidence,
        array $actions,
        string $runtime,
        string $severity
    ): array {
        $evIdsByCat = [];
        foreach ($evidence as $ev) {
            $cat = (string) ($ev['category'] ?? 'other');
            $evIdsByCat[$cat][] = (string) $ev['id'];
        }
        $actionIds = array_map(static fn (array $a): string => (string) $a['id'], $actions);

        $findings = [];

        $healthEvIds = $evIdsByCat['health'] ?? [];
        if ($healthEvIds !== [] || $runtime !== 'unknown') {
            $findings[] = [
                'id' => 'finding-runtime',
                'severity' => $severity,
                'title' => match ($runtime) {
                    'sustained_slowdown' => '服务器主线程持续超负荷',
                    'spikes' => '服务器存在瞬时卡顿尖刺',
                    'normal' => '服务器基础节奏正常',
                    default => '服务器基础健康指标不足',
                },
                'beginner' => match ($runtime) {
                    'sustained_slowdown' => '服务器每帧处理时间已经超过 50 毫秒红线或 TPS 明显掉落，玩家会直接感到方块回弹、怪物卡顿和延迟。',
                    'spikes' => '平时大多数时间流畅，但偶尔会突然卡顿一下（MSPT 尖刺），通常由瞬时存档、区块加载或特定周期任务触发。',
                    'normal' => '当前 TPS 接近 20 且每帧耗时处于安全区间，玩家通常不会遇到服务器端的持续卡顿。',
                    default => '当前报告缺少足够的 TPS/MSPT 数据，无法直接判断玩家是否正在经历卡顿。',
                },
                'professional' => (string) ($ruleCore['summary'] ?? ''),
                'evidenceIds' => $healthEvIds,
                'actionIds' => array_slice($actionIds, 0, 2),
            ];
        }

        $profilerEvIds = $evIdsByCat['profiler'] ?? [];
        if ($profilerEvIds !== []) {
            $findings[] = [
                'id' => 'finding-main-thread',
                'severity' => $severity,
                'title' => '主线程调用树自身耗时热点（全树索引）',
                'beginner' => '通过逐层拆解服务器主线程正在做的事情，定位到真正占用 CPU 时间最长的几个具体环节。',
                'professional' => '基于完整栈帧索引按 selfPercent 降序排查，已排除底层线程入口封装与休眠/park 等待帧。',
                'evidenceIds' => $profilerEvIds,
                'actionIds' => ['action-retest-spark'],
            ];
        }

        $gcEvIds = $evIdsByCat['gc'] ?? [];
        if ($gcEvIds !== []) {
            $hasSampleGc = in_array('ev-gc-sample', $gcEvIds, true);
            $findings[] = [
                'id' => 'finding-gc',
                'severity' => 'low',
                'title' => '垃圾回收（GC）双口径评估',
                'beginner' => 'Java 需要定期清理不再使用的内存。只有当清理停顿过长或过于频繁时，才会导致服务器瞬间卡住。',
                'professional' => $hasSampleGc
                    ? '已同时采集采样期增量 GC（platformStatistics.gc）与 JVM 启动累计 GC（systemStatistics.gc），并结合平均暂停与平均间隔综合评估。'
                    : '区分了平台开服后增量与 JVM 累计口径；若仅见 uptime 累计值，不能直接视为当前采样期内发生了 GC 卡顿。',
                'evidenceIds' => $gcEvIds,
                'actionIds' => $actionIds !== [] ? [$actionIds[0]] : [],
            ];
        }

        $memEvIds = array_merge($evIdsByCat['memory'] ?? [], $evIdsByCat['heap'] ?? []);
        if ($memEvIds !== []) {
            $findings[] = [
                'id' => 'finding-memory',
                'severity' => $severity === 'normal' ? 'low' : $severity,
                'title' => 'JVM 内存占用与分配压力',
                'beginner' => '查看服务器分到的内存是否快用满了，以及每秒钟产生多少临时数据需要清理。',
                'professional' => '全部字节指标均按 1 MiB = 1,048,576 B 精确换算，结合堆使用率、1 分钟分配速率与 Heap 直方图评估。',
                'evidenceIds' => $memEvIds,
                'actionIds' => ['action-retest-spark'],
            ];
        }

        $worldEvIds = $evIdsByCat['world'] ?? [];
        if ($worldEvIds !== []) {
            $findings[] = [
                'id' => 'finding-world',
                'severity' => 'medium',
                'title' => '世界实体与热区分布',
                'beginner' => '如果某个区域聚集了过多怪物、动物或掉落物，服务器每次更新位置和 AI 都会变慢。',
                'professional' => '已汇总全局实体分布与按区块聚集度排序的 Top 10 热区坐标。',
                'evidenceIds' => $worldEvIds,
                'actionIds' => in_array('action-world-hotchunk', $actionIds, true) ? ['action-world-hotchunk'] : [],
            ];
        }

        $cfgEvIds = array_merge($evIdsByCat['jvm'] ?? [], $evIdsByCat['config'] ?? []);
        if ($cfgEvIds !== []) {
            $findings[] = [
                'id' => 'finding-config',
                'severity' => 'low',
                'title' => 'JVM 启动参数与服务端配置审计',
                'beginner' => '检查启动参数和服务端视距/刷怪配置是否存在明显不合理的地方。',
                'professional' => '已审计 vmArgs 堆对齐、GC 参数、物理内存与 Swap 占用，以及 server.properties / Spigot / Paper / Bukkit 关键阈值。',
                'evidenceIds' => $cfgEvIds,
                'actionIds' => array_slice($actionIds, 0, 2),
            ];
        }

        return $findings;
    }

    /**
     * @param list<string> $commands
     * @return list<string>
     */
    private function buildSamplingAdvice(string $reportType, string $runtime, string $quality, array $commands): array
    {
        $advice = [];
        if ($runtime === 'spikes') {
            $advice[] = '针对偶发 MSPT 尖刺，请使用 `' . SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_ticks_over'] . '` 仅捕获超时卡顿帧，避免正常帧稀释热点。';
        }
        if ($reportType === 'health' || $quality !== 'sufficient') {
            $advice[] = '当前数据维度有限，请在负载时段运行 `' . SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_basic'] . '` 获取完整主线程调用树。';
        }
        foreach ($commands as $cmd) {
            $advice[] = '官方可用复测命令：`' . $cmd . '`';
        }
        return array_values(array_unique($advice));
    }
}
