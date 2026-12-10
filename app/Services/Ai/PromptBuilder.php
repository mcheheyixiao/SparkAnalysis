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

        $strictConstraint = $this->buildStrictEvidenceInstructions($hasStack);
        $systemPrompt = trim($systemTpl['content'] . "\n\n" . $schemaTpl['content'] . "\n\n" . $strictConstraint);

        $serverInfo = $normalized['server'] ?? [];
        $healthData = $normalized['health'] ?? [];
        $threadData = $this->compactThreadData($normalized['profiler'] ?? []);
        $sourceData = [
            'sources' => $normalized['profiler']['sources'] ?? [],
            'declaredSources' => $normalized['profiler']['declaredSources'] ?? [],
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
    private function compactThreadData(array $profiler): array
    {
        $threadsSummary = [];
        foreach (($profiler['threads'] ?? []) as $t) {
            if (!is_array($t)) {
                continue;
            }
            $threadsSummary[] = [
                'name' => $t['name'] ?? '',
                'type' => $t['type'] ?? '',
                'percent' => $t['percent'] ?? null,
                'treeIncomplete' => $t['treeIncomplete'] ?? false,
                'topSelfMethods' => array_slice(is_array($t['topSelfMethods'] ?? null) ? $t['topSelfMethods'] : [], 0, 10),
                'topInclusiveMethods' => array_slice(is_array($t['topInclusiveMethods'] ?? null) ? $t['topInclusiveMethods'] : [], 0, 8),
            ];
        }

        return [
            'mode' => $profiler['mode'] ?? 'execution',
            'engine' => $profiler['engine'] ?? 'unknown',
            'aggregation' => $profiler['aggregation'] ?? [],
            'interval' => $profiler['interval'] ?? [],
            'topSelfMethods' => array_slice(is_array($profiler['topSelfMethods'] ?? null) ? $profiler['topSelfMethods'] : [], 0, 12),
            'threads' => array_slice($threadsSummary, 0, 6),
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

    private function buildStrictEvidenceInstructions(bool $hasStack): string
    {
        $stackRule = $hasStack
            ? "- 当前报告存在 kind='stack' 的栈证据，因此 suspected_causes 中每一项都必须至少引用一条 kind='stack' 的证据 ID。"
            : "- 当前报告不存在 kind='stack' 的栈证据，因此 suspected_causes 必须输出空数组 []，严禁猜测插件/模组/根因。";

        return implode("\n", [
            '## 严格证据与反幻觉硬约束（后端自动校验，违规将被丢弃降级）',
            '- key_evidence 与 suspected_causes 的每一项都必须包含非空字符串数组字段 "evidence_ids"。',
            '- "evidence_ids" 中的每一个 ID 必须严格来自下方「可引用确定性证据列表」中的 id，严禁自创 ID。',
            $stackRule,
            '- 文本中出现的所有 ms / % / TPS 数值必须与所引用 evidence_ids 的实测值一致（绝对误差 < 0.15），严禁编造数字或引用不存在的栈编号。',
            '- 【Swap / iowait / 宿主防误伤硬约束】systemStatistics.memory.swap.used 往往反映整台物理宿主机或 Linux 内核对冷内存页的正常回收，spark 报告不包含宿主机实时 iowait、磁盘换页速率(si/so)或该进程的真实换页统计。在缺少 iowait、换页速率、主线程 I/O 阻塞或异常长 GC 停顿等交叉实证前，严禁仅凭 swap.used > 0 就把 Swap 归为主要原因、严禁将其排为高优先级修复项(P1)，也严禁推断或指责服务商/宿主机内存超开。',
            '- suspected_causes[*].confidence 最高只允许为 "medium" 或 "low"。',
            '- severity 与 one_sentence_summary 须与规则层确定性结论保持一致。',
        ]);
    }

    /**
     * @param list<array<string, mixed>> $evidenceItems
     * @param array<string, mixed> $ruleAnalysis
     * @param mixed $jvmAudit
     * @param mixed $serverConfig
     * @param mixed $heapSummary
     * @param mixed $debugInfo
     */
    private function buildAppendedFactsSection(
        array $evidenceItems,
        array $ruleAnalysis,
        mixed $jvmAudit,
        mixed $serverConfig,
        mixed $heapSummary,
        mixed $debugInfo
    ): string {
        $diagnosis = is_array($ruleAnalysis['diagnosis'] ?? null) ? $ruleAnalysis['diagnosis'] : [];
        $deterministicFacts = [
            'runtime' => $diagnosis['runtime'] ?? ($ruleAnalysis['runtimeState'] ?? 'unknown'),
            'localization' => $diagnosis['localization'] ?? 'unresolved',
            'evidenceQuality' => $diagnosis['evidenceQuality'] ?? 'limited',
            'severity' => $ruleAnalysis['severity'] ?? 'normal',
            'headline' => $diagnosis['headline'] ?? ($ruleAnalysis['summary'] ?? ''),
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
