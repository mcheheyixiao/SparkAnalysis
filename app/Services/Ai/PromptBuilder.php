<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Services\Admin\PromptService;
use App\Support\JsonHelper;
use Throwable;

final class PromptBuilder
{
    private const TEMPLATE_FILES = [
        'system' => 'Prompt/Default System Prompt.md',
        'user' => 'Prompt/Default User Prompt.md',
        'json_schema' => 'Prompt/Default JSON Schema Prompt.md',
    ];

    private ?PromptService $prompts;
    private string $rootDir;

    public function __construct(?PromptService $prompts = null, ?string $rootDir = null)
    {
        $this->prompts = $prompts;
        $this->rootDir = rtrim($rootDir ?? dirname(__DIR__, 3), '/\\');
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed> $context
     * @return array{
     *   systemPrompt: string,
     *   userPrompt: string,
     *   messages: list<array{role: string, content: string}>,
     *   promptTemplateId: ?string,
     *   promptVersion: ?int
     * }
     */
    public function build(array $normalized, array $ruleAnalysis, array $context = []): array
    {
        $systemTpl = $this->loadTemplate('system');
        $userTpl = $this->loadTemplate('user');
        $schemaTpl = $this->loadTemplate('json_schema');

        $evidenceItems = $this->formatEvidenceContext($ruleAnalysis);
        $hasStack = false;
        foreach ($evidenceItems as $ev) {
            if ($ev['kind'] === 'stack') {
                $hasStack = true;
                break;
            }
        }

        $serverInfo = is_array($normalized['server'] ?? null) ? $normalized['server'] : [];
        $platformType = (string) ($serverInfo['platformType'] ?? 'unknown');
        $profiler = is_array($normalized['profiler'] ?? null) ? $normalized['profiler'] : [];

        $strictConstraint = $this->buildStrictEvidenceInstructions($hasStack, $platformType);
        $systemPrompt = trim($systemTpl['content'] . "\n\n" . $schemaTpl['content'] . "\n\n" . $strictConstraint);

        $healthData = $this->compactHealthData($normalized['health'] ?? []);
        $threadData = $this->compactThreadData($profiler, $platformType);
        $sourceBreakdown = is_array($profiler['sourceBreakdown'] ?? null)
            ? $this->compactSourceBreakdown($profiler['sourceBreakdown'], 10)
            : [];
        $declaredRaw = is_array($profiler['declaredSources'] ?? null) ? $profiler['declaredSources'] : [];
        $declaredNames = [];
        foreach (array_slice($declaredRaw, 0, 15) as $ds) {
            if (is_array($ds) && !empty($ds['name'])) {
                $declaredNames[] = (string) $ds['name'];
            } elseif (is_string($ds) && $ds !== '') {
                $declaredNames[] = $ds;
            }
        }
        $sourceData = [
            'platformType' => $platformType,
            'primaryThreadRole' => $profiler['primaryThreadRole'] ?? 'main',
            'sourceBreakdown' => $sourceBreakdown,
            'declaredSourcesTotal' => count($declaredRaw),
            'declaredSourceNames' => $declaredNames,
            'hotSourceCandidates' => array_slice(
                is_array($ruleAnalysis['hotSourceCandidates'] ?? null) ? $ruleAnalysis['hotSourceCandidates'] : [],
                0,
                8
            ),
        ];
        $jvmAudit = $this->compactJvmAudit($ruleAnalysis['jvmConfigAudit'] ?? []);
        $serverConfig = $this->compactServerConfig($normalized['serverConfigurations'] ?? []);
        $heapSummary = $this->compactHeapSummary($normalized['heap'] ?? null);
        $debugInfo = $context['debugInfo'] ?? ($normalized['fetchDegraded'] ?? null);

        $replacements = [
            '{{reportType}}' => (string) ($normalized['reportType'] ?? 'unknown'),
            '{{sparkCode}}' => (string) ($normalized['code'] ?? $context['sparkCode'] ?? ''),
            '{{sparkUrl}}' => (string) ($context['sparkUrl'] ?? ''),
            '{{createdAt}}' => (string) ($context['createdAt'] ?? gmdate('c')),
            '{{serverInfo}}' => JsonHelper::encode($serverInfo),
            '{{healthData}}' => JsonHelper::encode($healthData),
            '{{threadData}}' => JsonHelper::encode($threadData),
            '{{sourceData}}' => JsonHelper::encode($sourceData),
            '{{ruleAnalysis}}' => JsonHelper::encode($this->compactRuleAnalysis($ruleAnalysis)),
            '{{limitations}}' => JsonHelper::encode($ruleAnalysis['limitations'] ?? $normalized['limitations'] ?? []),
            '{{debugInfo}}' => JsonHelper::encode($debugInfo ?? new \stdClass()),
            '{{jvmAudit}}' => JsonHelper::encode($jvmAudit),
            '{{serverConfig}}' => JsonHelper::encode($serverConfig),
            '{{heapSummary}}' => JsonHelper::encode($heapSummary ?? new \stdClass()),
        ];

        $userPrompt = strtr($userTpl['content'], $replacements);
        $userPrompt .= "\n\n" . $this->buildAppendedFactsSection(
            $evidenceItems,
            $ruleAnalysis,
            $normalized,
            $debugInfo
        );

        $templateMeta = $userTpl['id'] !== null ? $userTpl : $systemTpl;

        return [
            'systemPrompt' => $systemPrompt,
            'userPrompt' => $userPrompt,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'promptTemplateId' => $templateMeta['id'],
            'promptVersion' => $templateMeta['version'],
        ];
    }

    /**
     * @return array{id: ?string, version: ?int, content: string}
     */
    private function loadTemplate(string $type): array
    {
        try {
            $prompts = $this->prompts ??= new PromptService();
            $row = $prompts->getDefaultByType($type);
            if ($row !== null && trim((string) ($row['content'] ?? '')) !== '') {
                return [
                    'id' => (string) $row['id'],
                    'version' => isset($row['version']) ? (int) $row['version'] : null,
                    'content' => (string) $row['content'],
                ];
            }
        } catch (Throwable) {
            // 数据库无记录或连接异常时回退到本地 Prompt 文件
        }

        $relPath = self::TEMPLATE_FILES[$type] ?? '';
        $fullPath = $relPath !== '' ? $this->rootDir . '/' . $relPath : '';
        if ($fullPath !== '' && is_file($fullPath)) {
            $content = file_get_contents($fullPath);
            if (is_string($content) && trim($content) !== '') {
                return [
                    'id' => null,
                    'version' => null,
                    'content' => trim($content),
                ];
            }
        }

        return [
            'id' => null,
            'version' => null,
            'content' => $this->builtinFallback($type),
        ];
    }

    private function builtinFallback(string $type): string
    {
        return match ($type) {
            'system' => '你是资深 Minecraft Java 服务器性能分析专家，必须严格基于提供的数据和证据输出中文 JSON 诊断报告，严禁编造事实。',
            'json_schema' => '输出严格 JSON，包含：one_sentence_summary, severity, beginner_explanation, key_evidence[], suspected_causes[], fix_plan[], retest_commands[], missing_information[]。',
            default => "报告类型：{{reportType}}\n服务器信息：{{serverInfo}}\n健康数据：{{healthData}}\n线程数据：{{threadData}}\n来源数据：{{sourceData}}\n规则预分析：{{ruleAnalysis}}\n数据限制：{{limitations}}\nJVM审计：{{jvmAudit}}\n服务端配置：{{serverConfig}}\n堆内存摘要：{{heapSummary}}\n调试信息：{{debugInfo}}",
        };
    }

    /**
     * @param array<string, mixed> $ruleAnalysis
     * @return list<array<string, mixed>>
     */
    private function formatEvidenceContext(array $ruleAnalysis): array
    {
        $rawList = $ruleAnalysis['diagnosis']['evidence'] ?? $ruleAnalysis['evidence'] ?? [];
        if (!is_array($rawList)) {
            return [];
        }

        $items = [];
        foreach ($rawList as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $title = (string) ($ev['title'] ?? '');
            $detail = trim((string) ($ev['detail'] ?? ''));
            if (mb_strlen($detail) > 90) {
                $detail = mb_substr($detail, 0, 87) . '...';
            }
            $row = [
                'id' => (string) ($ev['id'] ?? ''),
                'kind' => EvidenceGuard::isStackEvidence($ev) ? 'stack' : (string) ($ev['category'] ?? 'metric'),
                'title' => $title,
            ];
            if ($detail !== '' && $detail !== $title) {
                $row['detail'] = $detail;
            }
            if (($ev['metric'] ?? '') !== '') {
                $row['metric'] = (string) $ev['metric'];
            }
            if (($ev['value'] ?? null) !== null) {
                $row['value'] = $ev['value'];
            }
            if (($ev['unit'] ?? '') !== '') {
                $row['unit'] = (string) $ev['unit'];
            }
            $items[] = $row;
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $profiler
     * @return array<string, mixed>
     */
    private function compactThreadData(array $profiler, string $platformType = 'unknown'): array
    {
        $coreThreads = [];
        $extraThreads = [];
        foreach (($profiler['threads'] ?? []) as $t) {
            if (!is_array($t)) {
                continue;
            }
            $type = (string) ($t['type'] ?? 'worker');
            $isCore = $type === 'main' || $type === 'render';
            if (!$isCore && (!empty($t['idleOnly']) || !empty($t['isProfilerThread']))) {
                continue;
            }

            $item = [
                'name' => $t['name'] ?? '',
                'type' => $type,
            ];
            if (isset($t['activePercent']) && $t['activePercent'] !== null) {
                $item['activePercent'] = $t['activePercent'];
            } elseif (isset($t['percent']) && $t['percent'] !== null) {
                $item['percent'] = $t['percent'];
            }
            if (!empty($t['treeIncomplete'])) {
                $item['treeIncomplete'] = true;
            }
            $item['topSelfMethods'] = $this->compactMethods($t['topSelfMethods'] ?? [], $isCore ? 6 : 3);

            if ($isCore) {
                $rank = ($platformType === 'client' && $type === 'render') || ($platformType !== 'client' && $type === 'main') ? 0 : 1;
                $item['_rank'] = $rank;
                $coreThreads[] = $item;
            } else {
                $item['_score'] = (float) ($t['activePercent'] ?? $t['totalValue'] ?? 0.0);
                $extraThreads[] = $item;
            }
        }

        usort($coreThreads, static fn (array $a, array $b): int => $a['_rank'] <=> $b['_rank']);
        usort($extraThreads, static fn (array $a, array $b): int => $b['_score'] <=> $a['_score']);

        $threadsSummary = array_map(static function (array $item): array {
            unset($item['_rank'], $item['_score']);
            return $item;
        }, array_merge($coreThreads, array_slice($extraThreads, 0, 1)));

        $hasDualRole = $platformType === 'client' || isset($profiler['renderSummary']) || isset($profiler['serverSummary']);
        $result = [
            'platformType' => $platformType,
            'primaryThreadRole' => $profiler['primaryThreadRole'] ?? 'main',
            'mode' => $profiler['mode'] ?? 'execution',
            'engine' => $profiler['engine'] ?? 'unknown',
            'topSelfMethods' => $hasDualRole ? [] : $this->compactMethods($profiler['topSelfMethods'] ?? [], 6),
            'threads' => $threadsSummary,
        ];

        if ($hasDualRole) {
            $result['renderSummary'] = $this->compactRoleSummary($profiler['renderSummary'] ?? null);
            $result['serverSummary'] = $this->compactRoleSummary($profiler['serverSummary'] ?? null);
        }

        return $result;
    }

    /**
     * @param mixed $methods
     * @return list<array<string, mixed>>
     */
    private function compactMethods(mixed $methods, int $limit, bool $includeAttrPath = true): array
    {
        if (!is_array($methods)) {
            return [];
        }
        $out = [];
        foreach (array_slice($methods, 0, $limit) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $item = [
                'name' => $m['name'] ?? 'unknown',
                'source' => $m['source'] ?? 'unknown',
                'totalPercent' => $m['totalPercent'] ?? ($m['percent'] ?? 0.0),
                'selfPercent' => $m['selfPercent'] ?? 0.0,
            ];
            $srcKind = (string) ($m['sourceKind'] ?? '');
            if ($srcKind !== '' && $srcKind !== 'package') {
                $item['sourceKind'] = $srcKind;
            }
            if (isset($m['msPerTick']) && $m['msPerTick'] !== null) {
                $item['msPerTick'] = $m['msPerTick'];
            }
            if ($includeAttrPath && isset($m['attributionPath']) && is_string($m['attributionPath']) && $m['attributionPath'] !== '') {
                $item['attributionPath'] = mb_strlen($m['attributionPath']) > 120
                    ? mb_substr($m['attributionPath'], 0, 117) . '...'
                    : $m['attributionPath'];
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function compactRoleSummary(mixed $summary): ?array
    {
        if (!is_array($summary)) {
            return null;
        }
        $topMethod = is_array($summary['topSelfMethods'][0] ?? null) ? $summary['topSelfMethods'][0] : null;
        $topSb = is_array($summary['sourceBreakdown'][0] ?? null) ? $summary['sourceBreakdown'][0] : null;
        return [
            'name' => $summary['name'] ?? '',
            'activePercent' => $summary['activePercent'] ?? null,
            'topMethod' => $topMethod ? ($topMethod['name'] ?? '') . ' (' . ($topMethod['selfPercent'] ?? 0) . '%)' : null,
            'topSource' => $topSb ? ($topSb['source'] ?? '') . ' (self ' . ($topSb['selfPercent'] ?? 0) . '%, total ' . ($topSb['inclusivePercent'] ?? 0) . '%)' : null,
        ];
    }

    /**
     * @param mixed $list
     * @return list<array<string, mixed>>
     */
    private function compactSourceBreakdown(mixed $list, int $limit, bool $includeTopMethods = true): array
    {
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach (array_slice($list, 0, $limit) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $item = [
                'source' => $row['source'] ?? ($row['name'] ?? 'unknown'),
                'category' => $row['category'] ?? 'unknown',
                'inclusivePercent' => $row['inclusivePercent'] ?? ($row['totalPercent'] ?? 0.0),
                'selfPercent' => $row['selfPercent'] ?? 0.0,
            ];
            if ($includeTopMethods && !empty($row['topMethods']) && is_array($row['topMethods'])) {
                $item['topMethods'] = array_slice($row['topMethods'], 0, 2);
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * @param mixed $health
     * @return array<string, mixed>
     */
    private function compactHealthData(mixed $health): array
    {
        if (!is_array($health)) {
            return [];
        }
        $out = [];
        foreach (['tps', 'mspt', 'cpu', 'gc', 'ping'] as $key) {
            if (!isset($health[$key]) || $health[$key] === null) {
                continue;
            }
            if ($key === 'mspt' && is_array($health['mspt'])) {
                $mspt = $health['mspt'];
                unset($mspt['last1m'], $mspt['last5m']);
                $out['mspt'] = $mspt;
                continue;
            }
            $out[$key] = $health[$key];
        }
        if (isset($health['memory']) && is_array($health['memory'])) {
            $mem = $health['memory'];
            if (isset($mem['pools']) && is_array($mem['pools'])) {
                $slimPools = [];
                foreach (array_slice($mem['pools'], 0, 6) as $pool) {
                    if (!is_array($pool)) {
                        continue;
                    }
                    $slimPools[] = [
                        'name' => $pool['name'] ?? '',
                        'usedMB' => $pool['usedMB'] ?? null,
                        'maxMB' => $pool['maxMB'] ?? null,
                        'usagePercent' => $pool['usagePercent'] ?? null,
                    ];
                }
                $mem['pools'] = $slimPools;
            }
            $out['memory'] = $mem;
        }
        return $out;
    }

    /**
     * @param mixed $audit
     * @return array<string, mixed>
     */
    private function compactJvmAudit(mixed $audit): array
    {
        if (!is_array($audit)) {
            return [];
        }
        $checks = [];
        foreach (($audit['checks'] ?? []) as $chk) {
            if (!is_array($chk)) {
                continue;
            }
            if (($chk['status'] ?? 'ok') !== 'ok') {
                $checks[] = $chk;
            }
        }
        return [
            'jvmSummary' => $audit['jvmSummary'] ?? [],
            'checks' => array_slice($checks, 0, 10),
        ];
    }

    /**
     * @param mixed $serverConfig
     * @return array<string, mixed>
     */
    private function compactServerConfig(mixed $serverConfig): array
    {
        if (!is_array($serverConfig) || $serverConfig === []) {
            return [];
        }
        $out = [];
        foreach ($serverConfig as $file => $cfg) {
            if (!is_array($cfg) || $cfg === []) {
                continue;
            }
            $out[(string) $file] = count($cfg) > 25 ? array_slice($cfg, 0, 25, true) : $cfg;
            if (strlen(JsonHelper::encode($out)) > 3000) {
                array_pop($out);
                $out['_truncated'] = true;
                break;
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function compactHeapSummary(mixed $heap): ?array
    {
        if (!is_array($heap) || $heap === []) {
            return null;
        }
        $copy = $heap;
        if (isset($copy['topEntries']) && is_array($copy['topEntries'])) {
            $copy['topEntries'] = array_slice($copy['topEntries'], 0, 10);
        }
        return $copy;
    }

    /**
     * @param array<string, mixed> $ruleAnalysis
     * @return array<string, mixed>
     */
    private function compactRuleAnalysis(array $ruleAnalysis): array
    {
        return [
            'reportType' => $ruleAnalysis['reportType'] ?? 'unknown',
            'runtimeState' => $ruleAnalysis['runtimeState'] ?? 'unknown',
            'severity' => $ruleAnalysis['severity'] ?? 'normal',
            'summary' => $ruleAnalysis['summary'] ?? '',
            'recommendedCommands' => $ruleAnalysis['recommendedCommands'] ?? [],
            'limitations' => $ruleAnalysis['limitations'] ?? [],
        ];
    }

    private function buildStrictEvidenceInstructions(bool $hasStack, string $platformType = 'unknown'): string
    {
        $stackRule = $hasStack
            ? "- 当前报告存在 kind='stack' 的栈证据，因此 suspected_causes 中每一项都必须至少引用一条 kind='stack' 的证据 ID。"
            : "- 当前报告不存在 kind='stack' 的栈证据，因此 suspected_causes 必须输出空数组 []，严禁猜测插件/模组/根因。";

        $lines = [
            '## 严格证据与反幻觉硬约束（后端自动校验，违规将被丢弃降级）',
            '- key_evidence 与 suspected_causes 的每一项都必须包含非空字符串数组字段 "evidence_ids"。',
            '- "evidence_ids" 中的每一个 ID 必须严格来自下方「可引用确定性证据列表」中的 id，严禁自创 ID。',
            $stackRule,
            '- 文本中出现的所有 ms / % / TPS 数值必须与所引用 evidence_ids 的实测值一致（绝对误差 < 0.15），严禁编造数字或引用不存在的栈编号。',
            '- 【MSPT 窗口口径约束】若 health.mspt 同时提供 sampleMax 与 historicalMax5m，必须以采样窗口 sampleMax 评估当前采样期是否发生尖刺；historicalMax5m 仅代表采样前 5 分钟历史瞬时波动。',
            '- 【Swap / iowait / 宿主防误伤硬约束】systemStatistics.memory.swap.used 往往反映整台物理宿主机或 Linux 内核对冷内存页的正常回收，spark 报告不包含宿主机实时 iowait、磁盘换页速率(si/so)或该进程的真实换页统计。在缺少 iowait、换页速率、主线程 I/O 阻塞或异常长 GC 停顿等交叉实证前，严禁仅凭 swap.used > 0 就把 Swap 归为主要原因、严禁将其排为高优先级修复项(P1)，也严禁推断或指责服务商/宿主机内存超开。',
            '- suspected_causes[*].confidence 最高只允许为 "medium" 或 "low"。',
            '- severity 与 one_sentence_summary 须与规则层确定性结论保持一致。',
        ];

        if ($platformType === 'client') {
            $lines[] = '- 【客户端双线程视角】当前为 Minecraft 客户端（client）报告，必须区分 Render thread（渲染线程，影响 FPS/画面流畅度，不按服务端 tick 数折算 ms/tick）与 Server thread（本地集成服务端，对应 TPS/MSPT）；禁止输出“多人服务器玩家普遍卡顿”等服务端误导表述，面向用户应采用游戏客户端/单人存档/光影与模组渲染语境。';
        }
        $lines[] = '- 关键 JSON 骨架示范：{"key_evidence":[{"title":"...","explanation":"...","confidence":"high|medium|low","evidence_ids":["ev-..."]}],"suspected_causes":[{"rank":1,"name":"...","category":"...","reason":"...","confidence":"medium|low","how_to_verify":"...","evidence_ids":["ev-thread-..."]}]}';

        return implode("\n", $lines);
    }

    /**
     * @param list<array<string, mixed>> $evidenceItems
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed> $normalized
     * @param mixed $debugInfo
     */
    private function buildAppendedFactsSection(
        array $evidenceItems,
        array $ruleAnalysis,
        array $normalized,
        mixed $debugInfo
    ): string {
        $diagnosis = is_array($ruleAnalysis['diagnosis'] ?? null) ? $ruleAnalysis['diagnosis'] : [];
        $mspt = is_array($normalized['health']['mspt'] ?? null) ? $normalized['health']['mspt'] : [];
        $deterministicFacts = [
            'platformType' => $normalized['server']['platformType'] ?? 'unknown',
            'primaryThreadRole' => $normalized['profiler']['primaryThreadRole'] ?? 'main',
            'runtime' => $diagnosis['runtime'] ?? ($ruleAnalysis['runtimeState'] ?? 'unknown'),
            'localization' => $diagnosis['localization'] ?? 'unresolved',
            'evidenceQuality' => $diagnosis['evidenceQuality'] ?? 'limited',
            'severity' => $ruleAnalysis['severity'] ?? 'normal',
            'headline' => $diagnosis['headline'] ?? ($ruleAnalysis['summary'] ?? ''),
            'msptSampleMax' => $mspt['sampleMax'] ?? null,
            'msptHistoricalMax5m' => $mspt['historicalMax5m'] ?? null,
            'recommendedCommands' => $ruleAnalysis['recommendedCommands'] ?? [],
        ];

        $parts = [
            '---',
            '## 补充上下文与确定性事实（DiagnosticReport）',
            '### 规则层确定性结论',
            JsonHelper::encode($deterministicFacts),
            '### 可引用确定性证据列表（evidence_ids 必须仅从此列表 id 字段选择）',
            JsonHelper::encode($evidenceItems),
        ];
        if ($debugInfo !== null && $debugInfo !== [] && !(is_object($debugInfo) && count((array) $debugInfo) === 0)) {
            $parts[] = '### 采集调试信息';
            $parts[] = JsonHelper::encode($debugInfo);
        }

        return implode("\n", $parts);
    }
}
