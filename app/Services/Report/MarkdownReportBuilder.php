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
        $this->appendAuditSection($lines, $ruleAnalysis);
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
        $this->appendAuditSection($lines, $ruleAnalysis);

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
                    (string) ($action['location'] ?? '服务端'),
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

        $lines[] = '## 已核验基础运行数据';
        $lines[] = '';
        $lines[] = sprintf(
            '- **服务端与版本**：%s / MC %s / spark %s（数据格式 v%s）',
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
            $lines[] = sprintf(
                '- **MSPT**：均值 %s ms / 中位数 %s ms / P95 %s ms / 峰值 %s ms',
                isset($mspt['mean']) ? number_format((float) $mspt['mean'], 2) : 'N/A',
                isset($mspt['median']) ? number_format((float) $mspt['median'], 2) : 'N/A',
                isset($mspt['p95']) ? number_format((float) $mspt['p95'], 2) : 'N/A',
                isset($mspt['max']) ? number_format((float) $mspt['max'], 2) : 'N/A'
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
        $topSelf = $normalized['profiler']['topSelfMethods'] ?? [];
        if (is_array($topSelf) && $topSelf !== []) {
            $lines[] = '## 主线程自身耗时热点（全树索引 Top 5）';
            $lines[] = '';
            foreach (array_slice($topSelf, 0, 5) as $idx => $m) {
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
            }
            $lines[] = '';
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
     * @param array<string, mixed> $ruleAnalysis
     */
    private function appendAuditSection(array &$lines, array $ruleAnalysis): void
    {
        $checks = $ruleAnalysis['jvmConfigAudit']['checks'] ?? [];
        if (!is_array($checks) || $checks === []) {
            return;
        }

        $lines[] = '## JVM 与服务端配置审计摘要';
        $lines[] = '';
        foreach (array_slice($checks, 0, 8) as $check) {
            if (!is_array($check)) {
                continue;
            }
            $lines[] = sprintf(
                '- **[%s] %s**：当前 `%s`，建议 `%s` — %s',
                strtoupper((string) ($check['status'] ?? 'INFO')),
                (string) ($check['title'] ?? ''),
                (string) ($check['actual'] ?? ''),
                (string) ($check['recommended'] ?? ''),
                (string) ($check['recommendation'] ?? '')
            );
        }
        $lines[] = '';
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
