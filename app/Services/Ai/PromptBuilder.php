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

        $healthData = $normalized['health'] ?? [];
        $threadData = $this->compactThreadData($profiler, $platformType);
        $sourceBreakdown = is_array($profiler['sourceBreakdown'] ?? null)
            ? array_slice($profiler['sourceBreakdown'], 0, 10)
            : [];
        $sourceData = [
            'platformType' => $platformType,
            'primaryThreadRole' => $profiler['primaryThreadRole'] ?? 'main',
            'sources' => $profiler['sources'] ?? [],
            'sourceBreakdown' => $sourceBreakdown,
            'declaredSources' => $profiler['declaredSources'] ?? [],
            'hotSourceCandidates' => $ruleAnalysis['hotSourceCandidates'] ?? [],
        ];
        $jvmAudit = $ruleAnalysis['jvmConfigAudit'] ?? [];
        $serverConfig = $normalized['serverConfigurations'] ?? [];
        $heapSummary = $normalized['heap'] ?? null;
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
            $jvmAudit,
            $serverConfig,
            $heapSummary,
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
            $items[] = [
                'id' => (string) ($ev['id'] ?? ''),
                'kind' => EvidenceGuard::isStackEvidence($ev) ? 'stack' : (string) ($ev['category'] ?? 'metric'),
                'category' => (string) ($ev['category'] ?? ''),
                'title' => (string) ($ev['title'] ?? ''),
                'metric' => (string) ($ev['metric'] ?? ''),
                'value' => $ev['value'] ?? null,
                'unit' => (string) ($ev['unit'] ?? ''),
                'detail' => (string) ($ev['detail'] ?? ''),
            ];
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $profiler
     * @return array<string, mixed>
     */
    private function compactThreadData(array $profiler, string $platformType = 'unknown'): array
    {
        $threadsSummary = [];
        foreach (($profiler['threads'] ?? []) as $t) {
            if (!is_array($t)) {
                continue;
            }
            $type = (string) ($t['type'] ?? 'worker');
            $roleRank = match ($type) {
                'render' => $platformType === 'client' ? 3 : 2,
                'main' => 2,
                default => 1,
            };
            $threadsSummary[] = [
                '_rank' => $roleRank,
                'name' => $t['name'] ?? '',
                'type' => $type,
                'totalValue' => $t['totalValue'] ?? null,
                'percent' => $t['percent'] ?? null,
                'treeIncomplete' => $t['treeIncomplete'] ?? false,
                'topSelfMethods' => $this->compactMethods($t['topSelfMethods'] ?? [], 10),
                'topInclusiveMethods' => $this->compactMethods($t['topInclusiveMethods'] ?? [], 8),
                'sourceBreakdown' => array_slice(is_array($t['sourceBreakdown'] ?? null) ? $t['sourceBreakdown'] : [], 0, 10),
            ];
        }

        // 优先保留 render/main 核心线程，避免线程列表过长时截断关键线程
        usort($threadsSummary, static function (array $a, array $b): int {
            return [$b['_rank'], (float) ($b['totalValue'] ?? 0.0)] <=> [$a['_rank'], (float) ($a['totalValue'] ?? 0.0)];
        });
        $threadsSummary = array_map(static function (array $item): array {
            unset($item['_rank']);
            return $item;
        }, array_slice($threadsSummary, 0, 6));

        $result = [
            'platformType' => $platformType,
            'primaryThreadRole' => $profiler['primaryThreadRole'] ?? 'main',
            'mode' => $profiler['mode'] ?? 'execution',
            'engine' => $profiler['engine'] ?? 'unknown',
            'aggregation' => $profiler['aggregation'] ?? [],
            'interval' => $profiler['interval'] ?? [],
            'topSelfMethods' => $this->compactMethods($profiler['topSelfMethods'] ?? [], 12),
            'threads' => $threadsSummary,
        ];

        if ($platformType === 'client' || isset($profiler['renderSummary']) || isset($profiler['serverSummary'])) {
            $result['renderSummary'] = $this->compactRoleSummary($profiler['renderSummary'] ?? null);
            $result['serverSummary'] = $this->compactRoleSummary($profiler['serverSummary'] ?? null);
        }

        return $result;
    }

    /**
     * @param mixed $methods
     * @return list<array<string, mixed>>
     */
    private function compactMethods(mixed $methods, int $limit): array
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
                'sourceKind' => $m['sourceKind'] ?? 'package',
                'totalPercent' => $m['totalPercent'] ?? ($m['percent'] ?? 0.0),
                'selfPercent' => $m['selfPercent'] ?? 0.0,
                'msPerTick' => $m['msPerTick'] ?? null,
                'selfMsPerTick' => $m['selfMsPerTick'] ?? null,
            ];
            if (isset($m['attributionPath']) && is_string($m['attributionPath']) && $m['attributionPath'] !== '') {
                $item['attributionPath'] = $m['attributionPath'];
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
        return [
            'name' => $summary['name'] ?? '',
            'totalValue' => $summary['totalValue'] ?? null,
            'topSelfMethods' => $this->compactMethods($summary['topSelfMethods'] ?? [], 8),
            'sourceBreakdown' => array_slice(is_array($summary['sourceBreakdown'] ?? null) ? $summary['sourceBreakdown'] : [], 0, 10),
        ];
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

        return implode("\n", $lines);
    }

    /**
     * @param list<array<string, mixed>> $evidenceItems
     * @param array<string, mixed> $ruleAnalysis
     * @param array<string, mixed> $normalized
     * @param mixed $jvmAudit
     * @param mixed $serverConfig
     * @param mixed $heapSummary
     * @param mixed $debugInfo
     */
    private function buildAppendedFactsSection(
        array $evidenceItems,
        array $ruleAnalysis,
        array $normalized,
        mixed $jvmAudit,
        mixed $serverConfig,
        mixed $heapSummary,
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

        return implode("\n", [
            '---',
            '## 补充上下文与确定性事实（DiagnosticReport）',
            '### 规则层确定性结论',
            JsonHelper::encode($deterministicFacts),
            '### 可引用确定性证据列表（evidence_ids 必须仅从此列表 id 字段选择）',
            JsonHelper::encode($evidenceItems),
            '### JVM 审计与服务端配置摘要',
            JsonHelper::encode(['jvmAudit' => $jvmAudit, 'serverConfig' => $serverConfig]),
            '### Heap 摘要与采集调试信息',
            JsonHelper::encode(['heapSummary' => $heapSummary, 'debugInfo' => $debugInfo]),
        ]);
    }
}
