<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\Services\Spark\SparkRuleAnalyzer;

final class MarkdownReportBuilder
{
    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed>|null $aiResult
     */
    public function build(array $normalized, array $ruleAnalysis, ?array $aiResult = null): string
    {
        if ($aiResult !== null && $aiResult !== []) {
            return $this->buildFromAi($aiResult, $normalized, $ruleAnalysis);
        }
        return $this->buildFallback($normalized, $ruleAnalysis);
    }

    /**
     * @param array<string, mixed> $aiResult
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     */
    public function buildFromAi(array $aiResult, array $normalized, array $ruleAnalysis): string
    {
        $lines = [];
        $summary = trim((string) ($aiResult['one_sentence_summary'] ?? $ruleAnalysis['summary'] ?? ''));
        $severity = (string) ($ruleAnalysis['severity'] ?? $aiResult['severity'] ?? 'normal');

        $lines[] = '# 总结';
        $lines[] = '';
        $lines[] = sprintf('**严重程度**：`%s`', $severity);
        $lines[] = $summary !== '' ? $summary : '已完成 spark 报告结构化分析。';
        $lines[] = '';

        $beginner = trim((string) ($aiResult['beginner_explanation'] ?? ''));
        if ($beginner !== '') {
            $lines[] = '## 小白解释';
            $lines[] = '';
            $lines[] = $beginner;
            $lines[] = '';
        }

        $keyEvidence = is_array($aiResult['key_evidence'] ?? null) ? $aiResult['key_evidence'] : [];
        if ($keyEvidence !== []) {
            $lines[] = '## 关键证据（AI 结构化提取）';
            $lines[] = '';
            foreach ($keyEvidence as $ev) {
                if (!is_array($ev)) {
                    continue;
                }
                $lines[] = sprintf(
                    '- **[%s] %s**：%s',
                    (string) ($ev['confidence'] ?? 'low'),
                    (string) ($ev['title'] ?? ''),
                    (string) ($ev['explanation'] ?? '')
                );
            }
            $lines[] = '';
        }

        $causes = is_array($aiResult['suspected_causes'] ?? null) ? $aiResult['suspected_causes'] : [];
        if ($causes !== []) {
            $lines[] = '## 疑似原因';
            $lines[] = '';
            foreach ($causes as $cause) {
                if (!is_array($cause)) {
                    continue;
                }
                $lines[] = sprintf(
                    '%d. **%s**（分类：%s，置信度：`%s`）：%s',
                    (int) ($cause['rank'] ?? 1),
                    (string) ($cause['name'] ?? ''),
                    (string) ($cause['category'] ?? '未知'),
                    (string) ($cause['confidence'] ?? 'low'),
                    (string) ($cause['reason'] ?? '')
                );
                if (!empty($cause['how_to_verify'])) {
                    $lines[] = '   - 验证方式：' . (string) $cause['how_to_verify'];
                }
            }
            $lines[] = '';
        }

        $fixPlan = is_array($aiResult['fix_plan'] ?? null) ? $aiResult['fix_plan'] : [];
        if ($fixPlan !== []) {
            $lines[] = '## 修复建议';
            $lines[] = '';
            foreach ($fixPlan as $step) {
                if (!is_array($step)) {
                    continue;
                }
                $lines[] = sprintf(
                    '%d. **%s**（难度：`%s`，风险：`%s`）— %s',
                    (int) ($step['priority'] ?? 1),
                    (string) ($step['action'] ?? ''),
                    (string) ($step['difficulty'] ?? 'medium'),
                    (string) ($step['risk'] ?? 'low'),
                    (string) ($step['expected_effect'] ?? '')
                );
            }
            $lines[] = '';
        }

        $this->appendVerifiedFactsSection($lines, $normalized, $ruleAnalysis);
        $this->appendCallStackSection($lines, $normalized);
        $this->appendAuditSection($lines, $normalized, $ruleAnalysis);
        $this->appendCommandsAndLimitations($lines, $ruleAnalysis, $aiResult);

        return self::normalizeMarkdownReport(implode("\n", $lines));
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     */
    public function buildFallback(array $normalized, array $ruleAnalysis): string
    {
        $lines = [];
        $severity = (string) ($ruleAnalysis['severity'] ?? 'normal');
        $summary = (string) ($ruleAnalysis['summary'] ?? '已完成规则预分析。');
        $diagnosis = is_array($ruleAnalysis['diagnosis'] ?? null) ? $ruleAnalysis['diagnosis'] : [];

        $lines[] = '# 总结（规则兜底诊断）';
        $lines[] = '';
        $lines[] = '> 本报告使用后端规则引擎生成，所有数值均直接来自 spark 报告已核验字段。';
        $lines[] = '';
        $lines[] = sprintf('**严重程度**：`%s`', $severity);
        $lines[] = sprintf('**诊断结论**：%s', (string) ($diagnosis['headline'] ?? $summary));
        $lines[] = '';

        $findings = is_array($diagnosis['findings'] ?? null) ? $diagnosis['findings'] : [];
        if ($findings !== []) {
            $lines[] = '## 小白解释与诊断发现';
            $lines[] = '';
            foreach ($findings as $finding) {
                if (!is_array($finding)) {
                    continue;
                }
                $lines[] = sprintf('### %s', (string) ($finding['title'] ?? ''));
                if (!empty($finding['beginner'])) {
                    $lines[] = '- **白话解释**：' . (string) $finding['beginner'];
                }
                if (!empty($finding['professional'])) {
                    $lines[] = '- **技术说明**：' . (string) $finding['professional'];
                }
                $lines[] = '';
            }
        }

        $causes = is_array($ruleAnalysis['suspectedCauses'] ?? null) ? $ruleAnalysis['suspectedCauses'] : [];
        if ($causes !== []) {
            $lines[] = '## 疑似原因';
            $lines[] = '';
            foreach ($causes as $cause) {
                if (!is_array($cause)) {
                    continue;
                }
                $lines[] = sprintf(
                    '%d. **%s**（分类：%s，置信度：`%s`）：%s',
                    (int) ($cause['rank'] ?? 1),
                    (string) ($cause['name'] ?? ''),
                    (string) ($cause['category'] ?? '未知'),
                    (string) ($cause['confidence'] ?? 'low'),
                    (string) ($cause['reason'] ?? '')
                );
            }
            $lines[] = '';
        }

        $this->appendVerifiedFactsSection($lines, $normalized, $ruleAnalysis);
        $this->appendCallStackSection($lines, $normalized);
        $this->appendAuditSection($lines, $normalized, $ruleAnalysis);

        $isClient = ($normalized['server']['platformType'] ?? '') === 'client';
        $actions = is_array($diagnosis['actions'] ?? null) ? $diagnosis['actions'] : [];
        if ($actions !== []) {
            $lines[] = '## 行动建议';
            $lines[] = '';
            foreach ($actions as $action) {
                if (!is_array($action)) {
                    continue;
                }
                $lines[] = sprintf(
                    '%d. **%s**（位置：%s，风险：`%s`）',
                    (int) ($action['priority'] ?? 1),
                    (string) ($action['title'] ?? ''),
                    (string) ($action['location'] ?? ($isClient ? '客户端' : '服务端')),
                    (string) ($action['risk'] ?? 'low')
                );
                foreach (($action['steps'] ?? []) as $step) {
                    $lines[] = '   - ' . (string) $step;
                }
                if (!empty($action['rollback'])) {
                    $lines[] = '   - 回滚方式：' . (string) $action['rollback'];
                }
            }
            $lines[] = '';
        }

        $this->appendCommandsAndLimitations($lines, $ruleAnalysis, null);

        return self::normalizeMarkdownReport(implode("\n", $lines));
    }

    public static function normalizeMarkdownReport(string $markdown): string
    {
        $clean = str_replace(["\r\n", "\r"], "\n", trim($markdown));
        // 防止意外透出整段原始 AI JSON
        if (str_starts_with($clean, '{') && str_ends_with($clean, '}')) {
            return "# 分析报告\n\n报告内容格式异常，请查看结构化诊断摘要。";
        }
        $clean = preg_replace('/```json\s*\{[\s\S]*?\}\s*```/i', '', $clean) ?? $clean;
        $clean = preg_replace("/\n{3,}/", "\n\n", $clean) ?? $clean;
        return trim($clean);
    }

    /**
     * @param list<string> $lines
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     */
    private function appendVerifiedFactsSection(array &$lines, array $normalized, array $ruleAnalysis): void
    {
        $server = is_array($normalized['server'] ?? null) ? $normalized['server'] : [];
        $timing = is_array($normalized['timing'] ?? null) ? $normalized['timing'] : [];
        $health = is_array($normalized['health'] ?? null) ? $normalized['health'] : [];
        $isClient = ($server['platformType'] ?? '') === 'client';

        $lines[] = '## 已核验基础运行数据';
        $lines[] = '';
        $lines[] = sprintf(
            '- **%s**：%s / MC %s / spark %s（数据格式 v%s）',
            $isClient ? '客户端与版本' : '服务端与版本',
            (string) ($server['platform'] ?? '未知'),
            (string) ($server['minecraftVersion'] ?? '未知'),
            (string) ($server['sparkVersion'] ?? '未知'),
            (string) ($server['sparkDataVersion'] ?? '-')
        );
        if (isset($timing['durationSeconds']) && $timing['durationSeconds'] !== null) {
            $lines[] = sprintf('- **采样时长**：%.2f 秒', (float) $timing['durationSeconds']);
        }

        $tps = $health['tps'] ?? [];
        if (($tps['latest'] ?? null) !== null || ($tps['mean'] ?? null) !== null) {
            $lines[] = sprintf(
                '- **TPS**：最新 %s / 均值 %s',
                isset($tps['latest']) ? number_format((float) $tps['latest'], 2) : 'N/A',
                isset($tps['mean']) ? number_format((float) $tps['mean'], 2) : 'N/A'
            );
        }

        $mspt = $health['mspt'] ?? [];
        if (($mspt['mean'] ?? null) !== null || ($mspt['max'] ?? null) !== null) {
            $sampleMax = isset($mspt['sampleMax']) && is_numeric($mspt['sampleMax']) ? (float) $mspt['sampleMax'] : null;
            $histMax5m = isset($mspt['historicalMax5m']) && is_numeric($mspt['historicalMax5m']) ? (float) $mspt['historicalMax5m'] : null;
            $peakDisplay = $sampleMax !== null ? $sampleMax : (isset($mspt['max']) ? (float) $mspt['max'] : null);
            $peakSuffix = '';
            if ($histMax5m !== null && $histMax5m >= 100.0 && $sampleMax !== null && $sampleMax < 50.0) {
                $peakSuffix = sprintf('（采样期峰值，采样前 5m 历史峰值 %s ms）', number_format($histMax5m, 2));
            }
            $lines[] = sprintf(
                '- **MSPT**：均值 %s ms / 中位数 %s ms / P95 %s ms / 峰值 %s ms%s',
                isset($mspt['mean']) ? number_format((float) $mspt['mean'], 2) : 'N/A',
                isset($mspt['median']) ? number_format((float) $mspt['median'], 2) : 'N/A',
                isset($mspt['p95']) ? number_format((float) $mspt['p95'], 2) : 'N/A',
                $peakDisplay !== null ? number_format($peakDisplay, 2) : 'N/A',
                $peakSuffix
            );
        }

        $heap = $health['memory']['heap'] ?? [];
        if (($heap['usedMB'] ?? null) !== null && ($heap['maxMB'] ?? null) !== null) {
            $lines[] = sprintf(
                '- **堆内存**：%.2f MB / %.2f MB（%.1f%%）',
                (float) $heap['usedMB'],
                (float) $heap['maxMB'],
                (float) ($heap['usagePercent'] ?? 0.0)
            );
        }

        $gcPlat = $health['gc']['platform'] ?? [];
        if (!empty($gcPlat['collectors'])) {
            $lines[] = sprintf(
                '- **GC（%s 口径）**：共 %d 次，估算总停顿 %.1f ms',
                (string) ($gcPlat['scope'] ?? 'unknown'),
                (int) ($gcPlat['totalCollections'] ?? 0),
                (float) ($gcPlat['estimatedTotalTimeMs'] ?? 0.0)
            );
        }

        $gcSys = $health['gc']['system'] ?? [];
        if (!empty($gcSys['collectors'])) {
            $lines[] = sprintf(
                '- **GC（uptime 累计口径）**：共 %d 次，估算总停顿 %.1f ms',
                (int) ($gcSys['totalCollections'] ?? 0),
                (float) ($gcSys['estimatedTotalTimeMs'] ?? 0.0)
            );
        }

        $lines[] = '';
    }

    /**
     * @param list<string> $lines
     * @param array<string, mixed> $normalized
     */
    private function appendCallStackSection(array &$lines, array $normalized): void
    {
        $profiler = is_array($normalized['profiler'] ?? null) ? $normalized['profiler'] : [];
        $isClient = ($normalized['server']['platformType'] ?? '') === 'client';

        $sourceBreakdown = is_array($profiler['sourceBreakdown'] ?? null) ? $profiler['sourceBreakdown'] : [];
        if ($isClient && $sourceBreakdown === []) {
            $sourceBreakdown = is_array($profiler['renderSummary']['sourceBreakdown'] ?? null)
                ? $profiler['renderSummary']['sourceBreakdown']
                : (is_array($profiler['serverSummary']['sourceBreakdown'] ?? null) ? $profiler['serverSummary']['sourceBreakdown'] : []);
        }
        if ($sourceBreakdown !== []) {
            $lines[] = '## 模组 / 插件开销排行（Top 10）';
            $lines[] = '';
            $lines[] = '| 排名 | 来源 | 类型 | 含子调用占比 | 自身占比 | 代表方法 |';
            $lines[] = '|---:|---|---|---:|---:|---|';
            foreach (array_slice($sourceBreakdown, 0, 10) as $idx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $srcName = str_replace('|', '/', (string) ($item['name'] ?? $item['source'] ?? 'unknown'));
                $catLabel = $this->formatSourceCategory((string) ($item['category'] ?? 'unknown'));
                $inclusive = (float) ($item['inclusivePercent'] ?? $item['totalPercent'] ?? 0.0);
                $self = (float) ($item['selfPercent'] ?? 0.0);
                $topMethods = is_array($item['topMethods'] ?? null) ? $item['topMethods'] : [];
                $methodParts = [];
                foreach (array_slice($topMethods, 0, 3) as $tm) {
                    if (!is_array($tm)) {
                        continue;
                    }
                    $mName = str_replace('|', '/', (string) ($tm['name'] ?? 'unknown'));
                    $methodParts[] = sprintf('`%s` (%.2f%%)', $mName, (float) ($tm['selfPercent'] ?? 0.0));
                }
                $lines[] = sprintf(
                    '| %d | `%s` | %s | %.2f%% | %.2f%% | %s |',
                    $idx + 1,
                    $srcName,
                    $catLabel,
                    $inclusive,
                    $self,
                    $methodParts !== [] ? implode(', ', $methodParts) : '-'
                );
            }
            $lines[] = '';
        }

        if ($isClient) {
            $renderTop = is_array($profiler['renderSummary']['topSelfMethods'] ?? null)
                ? $profiler['renderSummary']['topSelfMethods']
                : [];
            $serverTop = is_array($profiler['serverSummary']['topSelfMethods'] ?? null)
                ? $profiler['serverSummary']['topSelfMethods']
                : [];
            $fallbackTop = is_array($profiler['topSelfMethods'] ?? null) ? $profiler['topSelfMethods'] : [];

            if ($renderTop !== [] || $serverTop !== [] || $fallbackTop !== []) {
                $lines[] = '## 渲染线程 / 集成服务端耗时热点';
                $lines[] = '';
                if ($renderTop !== []) {
                    $lines[] = '### Render thread（渲染线程 Top 5）';
                    $lines[] = '';
                    $this->appendTopSelfMethodLines($lines, $renderTop);
                    $lines[] = '';
                }
                if ($serverTop !== []) {
                    $lines[] = '### Server thread（集成服务端 Top 5）';
                    $lines[] = '';
                    $this->appendTopSelfMethodLines($lines, $serverTop);
                    $lines[] = '';
                }
                if ($renderTop === [] && $serverTop === [] && $fallbackTop !== []) {
                    $this->appendTopSelfMethodLines($lines, $fallbackTop);
                    $lines[] = '';
                }
            }
        } else {
            $topSelf = is_array($profiler['topSelfMethods'] ?? null) ? $profiler['topSelfMethods'] : [];
            if ($topSelf !== []) {
                $lines[] = '## 主线程自身耗时热点（全树索引 Top 5）';
                $lines[] = '';
                $this->appendTopSelfMethodLines($lines, $topSelf);
                $lines[] = '';
            }
        }

        $heapTop = $normalized['heap']['topEntries'] ?? [];
        if (is_array($heapTop) && $heapTop !== []) {
            $lines[] = '## Heap 内存对象 Top 5';
            $lines[] = '';
            foreach (array_slice($heapTop, 0, 5) as $idx => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $lines[] = sprintf(
                    '%d. `%s` — %.2f MB（%.2f%%，%d 实例）',
                    $idx + 1,
                    (string) ($entry['displayType'] ?? $entry['type'] ?? 'unknown'),
                    (float) ($entry['sizeMB'] ?? 0.0),
                    (float) ($entry['percent'] ?? 0.0),
                    (int) ($entry['instances'] ?? 0)
                );
            }
            $lines[] = '';
        }
    }

    /**
     * @param list<string> $lines
     * @param list<mixed> $methods
     */
    private function appendTopSelfMethodLines(array &$lines, array $methods): void
    {
        foreach (array_slice($methods, 0, 5) as $idx => $m) {
            if (!is_array($m)) {
                continue;
            }
            $lines[] = sprintf(
                '%d. `%s` — 自身占比 **%.2f%%**（含子调用 %.2f%%，来源：%s）',
                $idx + 1,
                (string) ($m['name'] ?? 'unknown'),
                (float) ($m['selfPercent'] ?? 0.0),
                (float) ($m['totalPercent'] ?? 0.0),
                (string) ($m['source'] ?? 'unknown')
            );
            $attrPath = trim((string) ($m['attributionPath'] ?? ''));
            if ($attrPath !== '') {
                $lines[] = '   - 调用归因：`' . $attrPath . '`';
            }
        }
    }

    private function formatSourceCategory(string $category): string
    {
        return match ($category) {
            'mod_or_plugin' => '模组/插件',
            'vanilla' => '原版',
            'loader' => '加载器',
            'jvm' => 'JVM',
            'library' => '依赖库',
            default => '未归类',
        };
    }

    /**
     * @param list<string> $lines
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     */
    private function appendAuditSection(array &$lines, array $normalized, array $ruleAnalysis): void
    {
        $isClient = ($normalized['server']['platformType'] ?? '') === 'client';
        $sys = is_array($normalized['systemStatistics'] ?? null) ? $normalized['systemStatistics'] : [];
        $java = is_array($sys['java'] ?? null) ? $sys['java'] : [];
        $jvm = is_array($sys['jvm'] ?? null) ? $sys['jvm'] : [];
        $health = is_array($normalized['health'] ?? null) ? $normalized['health'] : [];
        $mem = is_array($health['memory'] ?? null) ? $health['memory'] : [];
        $heap = is_array($mem['heap'] ?? null) ? $mem['heap'] : [];
        $gc = is_array($health['gc'] ?? null) ? $health['gc'] : [];
        $audit = is_array($ruleAnalysis['jvmConfigAudit'] ?? null) ? $ruleAnalysis['jvmConfigAudit'] : [];
        $summary = is_array($audit['summary'] ?? null) ? $audit['summary'] : [];
        $checks = is_array($audit['checks'] ?? null) ? $audit['checks'] : [];

        $lines[] = $isClient ? '## JVM 与运行配置审计摘要' : '## JVM 与服务端配置审计摘要';
        $lines[] = '';
        $lines[] = '### JVM 运行环境与内存概况';
        $lines[] = '';

        $javaVersion = trim((string) ($java['version'] ?? $summary['javaVersion'] ?? ''));
        $javaVendor = trim((string) ($java['vendor'] ?? $jvm['vendor'] ?? ''));
        $vmName = trim((string) ($java['vmName'] ?? $jvm['name'] ?? ''));
        $gcStrategy = trim((string) ($summary['gcStrategy'] ?? ''));
        if ($gcStrategy === '' || $gcStrategy === 'default') {
            $collectorNames = [];
            foreach (['platform', 'system'] as $scopeKey) {
                foreach (($gc[$scopeKey]['collectors'] ?? []) as $col) {
                    if (is_array($col) && !empty($col['name'])) {
                        $collectorNames[] = (string) $col['name'];
                    }
                }
            }
            $collectorNames = array_values(array_unique($collectorNames));
            $gcStrategy = $collectorNames !== [] ? implode(' / ', $collectorNames) : ($gcStrategy !== '' ? $gcStrategy : '未显式指定');
        }

        $xmsMB = isset($summary['xmsMB']) && is_numeric($summary['xmsMB']) ? (float) $summary['xmsMB'] : null;
        $xmxMB = isset($summary['xmxMB']) && is_numeric($summary['xmxMB']) ? (float) $summary['xmxMB'] : null;
        $heapMaxMB = isset($heap['maxMB']) && is_numeric($heap['maxMB']) ? (float) $heap['maxMB'] : null;
        $heapUsedMB = isset($heap['usedMB']) && is_numeric($heap['usedMB']) ? (float) $heap['usedMB'] : null;

        $lines[] = sprintf(
            '- **Java 版本 / VM**：%s%s',
            $javaVersion !== '' ? 'Java ' . $javaVersion . ($javaVendor !== '' ? " ({$javaVendor})" : '') : '未上报',
            $vmName !== '' ? ' · ' . $vmName : ''
        );
        $lines[] = sprintf('- **GC 收集器策略**：%s', $gcStrategy);

        $heapParts = [];
        if ($xmxMB !== null) {
            $heapParts[] = ($xmsMB !== null ? sprintf('-Xms %.0f MB / ', $xmsMB) : '') . sprintf('-Xmx %.0f MB', $xmxMB);
        }
        if ($heapUsedMB !== null && $heapMaxMB !== null) {
            $heapParts[] = sprintf('实测已用 %.2f MB / 上限 %.2f MB（%.1f%%）', $heapUsedMB, $heapMaxMB, (float) ($heap['usagePercent'] ?? 0.0));
        }
        $lines[] = '- **堆内存配置**：' . ($heapParts !== [] ? implode(' · ', $heapParts) : '未上报');

        $alloc1m = $this->resolveAllocRateMbs($mem, 'last1m', 'allocBpsLast1m', 'allocMBSLast1m');
        $alloc5m = $this->resolveAllocRateMbs($mem, 'last5m', 'allocBpsLast5m', 'allocMBSLast5m');
        $alloc15m = $this->resolveAllocRateMbs($mem, 'last15m', 'allocBpsLast15m', 'allocMBSLast15m');
        if ($alloc1m !== null || $alloc5m !== null || $alloc15m !== null) {
            $lines[] = sprintf(
                '- **内存分配速率**：1m %s / 5m %s / 15m %s',
                $alloc1m !== null ? number_format($alloc1m, 2) . ' MB/s' : 'N/A',
                $alloc5m !== null ? number_format($alloc5m, 2) . ' MB/s' : 'N/A',
                $alloc15m !== null ? number_format($alloc15m, 2) . ' MB/s' : 'N/A'
            );
        } else {
            $lines[] = '- **内存分配速率**：未上报';
        }

        $pools = is_array($mem['pools'] ?? null) ? $mem['pools'] : [];
        if ($pools !== []) {
            $poolSummaries = [];
            foreach ($pools as $pool) {
                if (!is_array($pool)) {
                    continue;
                }
                $pName = trim((string) ($pool['name'] ?? 'Pool'));
                $usageRaw = is_array($pool['usage'] ?? null) ? $pool['usage'] : [];
                $pUsedMB = isset($pool['usedMB']) && is_numeric($pool['usedMB'])
                    ? (float) $pool['usedMB']
                    : (isset($usageRaw['used']) && is_numeric($usageRaw['used']) ? round((float) $usageRaw['used'] / 1048576.0, 2) : null);
                $pMaxMB = isset($pool['maxMB']) && is_numeric($pool['maxMB'])
                    ? (float) $pool['maxMB']
                    : (isset($usageRaw['max']) && is_numeric($usageRaw['max']) && (float) $usageRaw['max'] > 0 ? round((float) $usageRaw['max'] / 1048576.0, 2) : null);
                $pPct = isset($pool['usagePercent']) && is_numeric($pool['usagePercent'])
                    ? (float) $pool['usagePercent']
                    : (($pUsedMB !== null && $pMaxMB !== null && $pMaxMB > 0) ? round(($pUsedMB / $pMaxMB) * 100.0, 2) : null);
                $pCommMB = isset($pool['committedMB']) && is_numeric($pool['committedMB'])
                    ? (float) $pool['committedMB']
                    : (isset($usageRaw['committed']) && is_numeric($usageRaw['committed']) ? round((float) $usageRaw['committed'] / 1048576.0, 2) : null);

                if ($pUsedMB !== null && $pMaxMB !== null && $pMaxMB > 0) {
                    $poolSummaries[] = sprintf('%s %.1f%%（%.1f/%.1f MB）', $pName, $pPct ?? 0.0, $pUsedMB, $pMaxMB);
                } elseif ($pUsedMB !== null) {
                    $poolSummaries[] = sprintf(
                        '%s 已用 %.1f MB%s',
                        $pName,
                        $pUsedMB,
                        $pCommMB !== null ? sprintf(' / 已提交 %.1f MB', $pCommMB) : ''
                    );
                } elseif ($pCommMB !== null) {
                    $poolSummaries[] = sprintf('%s 已提交 %.1f MB', $pName, $pCommMB);
                } else {
                    $poolSummaries[] = sprintf('%s（未上报数值）', $pName);
                }
            }
            $lines[] = '- **JVM 内存池**：' . implode('；', $poolSummaries);
        }

        $lines[] = '';
        $lines[] = '### 配置与参数检查项';
        $lines[] = '';

        $hasRisk = false;
        foreach (array_slice($checks, 0, 10) as $check) {
            if (!is_array($check)) {
                continue;
            }
            $st = strtolower((string) ($check['status'] ?? 'info'));
            if ($st === 'warn' || $st === 'critical') {
                $hasRisk = true;
            }
            $lines[] = sprintf(
                '- **[%s] %s**：当前 `%s`，建议 `%s` — %s',
                strtoupper($st),
                (string) ($check['title'] ?? ''),
                (string) ($check['actual'] ?? ''),
                (string) ($check['recommended'] ?? ''),
                (string) ($check['recommendation'] ?? '')
            );
        }
        if ($checks === [] || !$hasRisk) {
            $lines[] = '- 未发现高风险 JVM/配置异常。';
        }
        $lines[] = '';
    }

    /**
     * @param array<string, mixed> $mem
     */
    private function resolveAllocRateMbs(array $mem, string $windowKey, string $bpsKey, string $mbsKey): ?float
    {
        if (isset($mem[$mbsKey]) && is_numeric($mem[$mbsKey])) {
            return round((float) $mem[$mbsKey], 2);
        }
        if (isset($mem[$bpsKey]) && is_numeric($mem[$bpsKey])) {
            return round((float) $mem[$bpsKey] / 1048576.0, 2);
        }
        if (isset($mem['allocationRate']) && is_array($mem['allocationRate']) && isset($mem['allocationRate'][$windowKey]) && is_numeric($mem['allocationRate'][$windowKey])) {
            return round((float) $mem['allocationRate'][$windowKey] / 1048576.0, 2);
        }
        return null;
    }

    /**
     * @param list<string> $lines
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed>|null $aiResult
     */
    private function appendCommandsAndLimitations(array &$lines, array $ruleAnalysis, ?array $aiResult): void
    {
        $officialAllowed = array_values(SparkRuleAnalyzer::OFFICIAL_COMMANDS);
        $commands = [];
        foreach (($ruleAnalysis['recommendedCommands'] ?? []) as $cmd) {
            if (is_string($cmd) && in_array($cmd, $officialAllowed, true)) {
                $commands[] = $cmd;
            }
        }
        if ($commands === []) {
            $commands = [SparkRuleAnalyzer::OFFICIAL_COMMANDS['profiler_basic']];
        }

        $lines[] = '## 官方复测命令';
        $lines[] = '';
        foreach (array_values(array_unique($commands)) as $cmd) {
            $lines[] = '- `' . $cmd . '`';
        }
        $lines[] = '';

        $limitations = array_values(array_unique(array_merge(
            is_array($ruleAnalysis['limitations'] ?? null) ? $ruleAnalysis['limitations'] : [],
            is_array($aiResult['missing_information'] ?? null) ? $aiResult['missing_information'] : []
        )));

        if ($limitations !== []) {
            $lines[] = '## 数据限制与注意事项';
            $lines[] = '';
            foreach ($limitations as $lim) {
                if (is_string($lim) && trim($lim) !== '') {
                    $lines[] = '- ' . trim($lim);
                }
            }
            $lines[] = '';
        }
    }
}
