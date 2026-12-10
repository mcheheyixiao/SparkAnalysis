<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\AppException;

final class EvidenceGuard
{
    private const VALID_SEVERITIES = ['normal', 'low', 'medium', 'high', 'critical'];
    private const VALID_CONFIDENCES = ['high', 'medium', 'low'];
    private const NUMERIC_TOLERANCE = 0.15;

    /** @var array<'ms'|'%'|'tps', list<float>> */
    private const BENCHMARK_VALUES = [
        'ms' => [50.0, 100.0, 150.0, 200.0, 250.0, 500.0, 1000.0],
        'tps' => [20.0, 19.5, 19.0, 18.0, 15.0],
        '%' => [0.0, 50.0, 70.0, 75.0, 80.0, 85.0, 90.0, 95.0, 100.0],
    ];

    /** @var array<'ms'|'%'|'tps', list<float>> */
    private const CORE_CONSTANTS = [
        'ms' => [50.0],
        'tps' => [20.0],
        '%' => [0.0, 100.0],
    ];

    /**
     * @param array<string, mixed> $aiOutput
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $ruleAnalysis
     * @return array<string, mixed>
     */
    public static function validateAndNormalize(array $aiOutput, array $normalized, array $ruleAnalysis): array
    {
        $evidenceList = self::extractDiagnosticEvidence($ruleAnalysis);
        $evidenceMap = [];
        $stackIds = [];
        $validStackIndices = [];

        foreach ($evidenceList as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $id = trim((string) ($ev['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $evidenceMap[$id] = $ev;

            if (self::isStackEvidence($ev)) {
                $stackIds[$id] = true;
                if (preg_match('/(\d+)$/', $id, $m) === 1) {
                    $validStackIndices[(int) $m[1]] = true;
                }
                foreach (['stackId', 'nodeId', 'stackIndex'] as $idxField) {
                    if (isset($ev[$idxField]) && is_numeric($ev[$idxField])) {
                        $validStackIndices[(int) $ev[$idxField]] = true;
                    }
                }
            }
        }

        self::collectProfilerIndices($normalized, $validStackIndices);
        $allMeasuredByUnit = self::collectMeasuredValues(array_keys($evidenceMap), $evidenceMap);

        $keyEvidenceRaw = $aiOutput['key_evidence'] ?? [];
        if (!is_array($keyEvidenceRaw)) {
            throw new AppException('AI_ERROR', 'EvidenceGuard 校验失败: key_evidence 必须为数组');
        }
        $keyEvidence = self::validateAndNormalizeEvidenceItems($keyEvidenceRaw, $evidenceMap, $validStackIndices, $allMeasuredByUnit);

        $causesRaw = $aiOutput['suspected_causes'] ?? [];
        if (!is_array($causesRaw)) {
            throw new AppException('AI_ERROR', 'EvidenceGuard 校验失败: suspected_causes 必须为数组');
        }

        if ($stackIds === []) {
            foreach ($causesRaw as $idx => $item) {
                if (is_array($item)) {
                    // 即使忽略无栈猜测，若模型显式引用了不存在的 evidence_id 仍需严格报错拦截
                    self::verifyExplicitEvidenceIds($item, $evidenceMap, "suspected_causes[{$idx}]", false);
                }
            }
            $suspectedCauses = [];
        } else {
            $suspectedCauses = self::validateAndNormalizeCauses($causesRaw, $evidenceMap, $stackIds, $validStackIndices, $allMeasuredByUnit);
        }

        $ruleSeverity = (string) ($ruleAnalysis['severity'] ?? 'normal');
        if (!in_array($ruleSeverity, self::VALID_SEVERITIES, true)) {
            $ruleSeverity = 'normal';
        }

        $ruleHeadline = trim((string) ($ruleAnalysis['diagnosis']['headline'] ?? $ruleAnalysis['summary'] ?? ''));
        $summary = $ruleHeadline !== '' ? $ruleHeadline : trim((string) ($aiOutput['one_sentence_summary'] ?? ''));
        if ($summary === '') {
            $summary = '已完成 spark 报告结构化分析。';
        }

        return [
            'one_sentence_summary' => $summary,
            'severity' => $ruleSeverity,
            'beginner_explanation' => self::normalizeBeginnerExplanation($aiOutput['beginner_explanation'] ?? ''),
            'key_evidence' => $keyEvidence,
            'suspected_causes' => $suspectedCauses,
            'fix_plan' => self::normalizeFixPlan($aiOutput['fix_plan'] ?? []),
            'retest_commands' => self::normalizeStringList($aiOutput['retest_commands'] ?? [], ['command', 'cmd', 'action', 'tool']),
            'missing_information' => self::normalizeStringList($aiOutput['missing_information'] ?? [], ['item', 'field', 'title', 'description', 'reason']),
        ];
    }

    /**
     * @param array<string, mixed> $ruleAnalysis
     * @return list<array<string, mixed>>
     */
    private static function extractDiagnosticEvidence(array $ruleAnalysis): array
    {
        if (isset($ruleAnalysis['diagnosis']['evidence']) && is_array($ruleAnalysis['diagnosis']['evidence'])) {
            return array_values($ruleAnalysis['diagnosis']['evidence']);
        }
        if (isset($ruleAnalysis['evidence']) && is_array($ruleAnalysis['evidence'])) {
            return array_values($ruleAnalysis['evidence']);
        }
        return [];
    }

    /**
     * @param array<string, mixed> $ev
     */
    public static function isStackEvidence(array $ev): bool
    {
        if (isset($ev['kind']) && is_string($ev['kind'])) {
            return strtolower(trim($ev['kind'])) === 'stack';
        }

        $id = (string) ($ev['id'] ?? '');
        $category = (string) ($ev['category'] ?? '');
        $rawPath = (string) ($ev['rawPath'] ?? '');

        return $category === 'profiler'
            || str_starts_with($id, 'ev-thread-')
            || str_starts_with($id, 'ev-stack-')
            || str_starts_with($rawPath, 'profiler.');
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<int, true> $validStackIndices
     */
    private static function collectProfilerIndices(array $normalized, array &$validStackIndices): void
    {
        $profiler = is_array($normalized['profiler'] ?? null) ? $normalized['profiler'] : [];
        $topSelf = is_array($profiler['topSelfMethods'] ?? null) ? $profiler['topSelfMethods'] : [];
        foreach (array_keys($topSelf) as $idx) {
            if (is_int($idx)) {
                $validStackIndices[$idx + 1] = true;
            }
        }

        $collectMethodIds = static function (mixed $list) use (&$validStackIndices): void {
            if (!is_array($list)) {
                return;
            }
            foreach ($list as $item) {
                if (is_array($item) && isset($item['id']) && is_numeric($item['id'])) {
                    $validStackIndices[(int) $item['id']] = true;
                }
            }
        };

        $collectMethodIds($topSelf);
        $collectMethodIds($profiler['topInclusiveMethods'] ?? null);
        $collectMethodIds($profiler['renderSummary']['topSelfMethods'] ?? null);
        $collectMethodIds($profiler['serverSummary']['topSelfMethods'] ?? null);

        $threads = is_array($profiler['threads'] ?? null) ? $profiler['threads'] : [];
        foreach ($threads as $thread) {
            if (!is_array($thread)) {
                continue;
            }
            $collectMethodIds($thread['nodes'] ?? null);
            $collectMethodIds($thread['topSelfMethods'] ?? null);
            $collectMethodIds($thread['topInclusiveMethods'] ?? null);

            $stack = is_array($thread['tree'] ?? null) ? array_values($thread['tree']) : [];
            while ($stack !== []) {
                $node = array_pop($stack);
                if (!is_array($node)) {
                    continue;
                }
                if (isset($node['id']) && is_numeric($node['id'])) {
                    $validStackIndices[(int) $node['id']] = true;
                }
                if (isset($node['children']) && is_array($node['children'])) {
                    foreach ($node['children'] as $child) {
                        $stack[] = $child;
                    }
                }
            }
        }
    }

    /**
     * @param array<mixed> $items
     * @param array<string, array<string, mixed>> $evidenceMap
     * @param array<int, true> $validStackIndices
     * @param array<string, list<float>> $allMeasuredByUnit
     * @return list<array<string, mixed>>
     */
    private static function validateAndNormalizeEvidenceItems(
        array $items,
        array $evidenceMap,
        array $validStackIndices,
        array $allMeasuredByUnit = []
    ): array {
        $result = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: key_evidence[{$idx}] 格式无效");
            }

            $title = trim((string) ($item['title'] ?? ''));
            $explanation = trim((string) ($item['explanation'] ?? ''));
            $evIds = self::verifyExplicitEvidenceIds($item, $evidenceMap, "key_evidence[{$idx}]", false);
            if ($evIds === []) {
                $evIds = self::inferEvidenceIdsFromText("{$title}\n{$explanation}", $evidenceMap);
            }
            if ($evIds === []) {
                continue;
            }

            self::verifyTextClaims("{$title}\n{$explanation}", $evIds, $evidenceMap, $validStackIndices, "key_evidence[{$idx}]", $allMeasuredByUnit);

            $conf = strtolower(trim((string) ($item['confidence'] ?? 'low')));
            if (!in_array($conf, self::VALID_CONFIDENCES, true)) {
                $conf = 'low';
            }

            $result[] = [
                'title' => $title,
                'explanation' => $explanation,
                'confidence' => $conf,
                'evidence_ids' => $evIds,
            ];
        }

        return array_slice($result, 0, 8);
    }

    /**
     * @param array<mixed> $items
     * @param array<string, array<string, mixed>> $evidenceMap
     * @param array<string, true> $stackIds
     * @param array<int, true> $validStackIndices
     * @param array<string, list<float>> $allMeasuredByUnit
     * @return list<array<string, mixed>>
     */
    private static function validateAndNormalizeCauses(
        array $items,
        array $evidenceMap,
        array $stackIds,
        array $validStackIndices,
        array $allMeasuredByUnit = []
    ): array {
        $result = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: suspected_causes[{$idx}] 格式无效");
            }

            $name = trim((string) ($item['name'] ?? ''));
            $reason = trim((string) ($item['reason'] ?? ''));
            $verify = trim((string) ($item['how_to_verify'] ?? ''));
            $fullText = "{$name}\n{$reason}\n{$verify}";

            $evIds = self::verifyExplicitEvidenceIds($item, $evidenceMap, "suspected_causes[{$idx}]", false);

            $hasStackRef = false;
            foreach ($evIds as $evId) {
                if (isset($stackIds[$evId])) {
                    $hasStackRef = true;
                    break;
                }
            }
            if (!$hasStackRef) {
                $inferredStacks = self::inferEvidenceIdsFromText($fullText, $evidenceMap, $stackIds);
                if ($inferredStacks !== []) {
                    $evIds = array_values(array_unique(array_merge($evIds, $inferredStacks)));
                    $hasStackRef = true;
                }
            }
            if (!$hasStackRef) {
                // 无法匹配任何真实 stack 证据时仅跳过该条无据猜测，不拖垮整份有效 AI 报告
                continue;
            }

            self::verifyTextClaims($fullText, $evIds, $evidenceMap, $validStackIndices, "suspected_causes[{$idx}]", $allMeasuredByUnit);

            $rawConf = strtolower(trim((string) ($item['confidence'] ?? 'low')));
            $cappedConf = match ($rawConf) {
                'high', 'medium' => 'medium',
                default => 'low',
            };

            $result[] = [
                'rank' => count($result) + 1,
                'name' => $name,
                'category' => trim((string) ($item['category'] ?? '未知')) ?: '未知',
                'reason' => $reason,
                'confidence' => $cappedConf,
                'how_to_verify' => $verify,
                'evidence_ids' => $evIds,
            ];
        }

        return array_slice($result, 0, 5);
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, array<string, mixed>> $evidenceMap
     * @return list<string>
     */
    private static function verifyExplicitEvidenceIds(array $item, array $evidenceMap, string $path, bool $requireNonEmpty = true): array
    {
        $rawIds = $item['evidence_ids'] ?? $item['evidenceIds'] ?? null;
        if ($rawIds === null) {
            if ($requireNonEmpty) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 缺少非空 evidence_ids");
            }
            return [];
        }
        if (!is_array($rawIds)) {
            throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 包含无效的 evidence_ids");
        }
        if ($rawIds === []) {
            if ($requireNonEmpty) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 缺少非空 evidence_ids");
            }
            return [];
        }

        $verified = [];
        foreach ($rawIds as $rawId) {
            if (!is_string($rawId) || trim($rawId) === '') {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 包含无效的 evidence_id");
            }
            $id = trim($rawId);
            if (!isset($evidenceMap[$id])) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 引用了不存在的证据 ID '{$id}'");
            }
            $verified[] = $id;
        }

        return array_values(array_unique($verified));
    }

    /**
     * 当 AI 漏填 evidence_ids 时按显式 ev-* 编号、方法名、模组来源或指标关键词反查确定性证据池。
     *
     * @param array<string, array<string, mixed>> $evidenceMap
     * @param array<string, true>|null $restrictIds
     * @return list<string>
     */
    private static function inferEvidenceIdsFromText(string $text, array $evidenceMap, ?array $restrictIds = null): array
    {
        $matched = [];

        if (preg_match_all('/(?<![A-Za-z0-9_-])(ev-[A-Za-z0-9_-]+)(?![A-Za-z0-9_-])/', $text, $evMatches) > 0) {
            foreach ($evMatches[1] as $id) {
                if (isset($evidenceMap[$id]) && ($restrictIds === null || isset($restrictIds[$id]))) {
                    $matched[$id] = true;
                }
            }
            if ($matched !== []) {
                return array_keys($matched);
            }
        }

        $lowerText = mb_strtolower($text);
        $stopWords = ['main', 'run', 'tick', 'java', 'server', 'client', 'render', 'thread', 'minecraft', 'neoforge', 'forge', 'fabric', 'paper', 'spigot', 'library', 'unknown', 'self', 'total', 'spark', 'mspt', 'tps', 'high', 'medium', 'low'];

        foreach ($evidenceMap as $id => $ev) {
            if ($restrictIds !== null && !isset($restrictIds[$id])) {
                continue;
            }
            $title = (string) ($ev['title'] ?? '');
            $detail = (string) ($ev['detail'] ?? '');
            $haystack = "{$title}\n{$detail}";

            if (self::isStackEvidence($ev)) {
                $tokens = [];
                if (preg_match_all('/([A-Za-z0-9_$\.-]{3,})/u', $haystack, $m) > 0) {
                    foreach ($m[1] as $tok) {
                        $subParts = explode('.', $tok);
                        $short = end($subParts);
                        if (is_string($short) && strlen($short) >= 3) {
                            $tokens[] = $short;
                        }
                        if (count($subParts) >= 2) {
                            $cls = $subParts[count($subParts) - 2];
                            if (strlen($cls) >= 4) {
                                $tokens[] = $cls;
                            }
                        }
                    }
                }
                foreach (array_unique($tokens) as $tok) {
                    $tokLower = strtolower($tok);
                    if (in_array($tokLower, $stopWords, true) || is_numeric($tokLower)) {
                        continue;
                    }
                    if (str_contains($lowerText, $tokLower)) {
                        $matched[$id] = true;
                        break;
                    }
                }
                continue;
            }

            $metric = strtolower((string) ($ev['metric'] ?? ''));
            $category = strtolower((string) ($ev['category'] ?? ''));
            if (($id === 'ev-mspt' || $metric === 'mspt') && str_contains($lowerText, 'mspt')) {
                $matched[$id] = true;
            } elseif (($id === 'ev-tps' || $metric === 'tps') && str_contains($lowerText, 'tps')) {
                $matched[$id] = true;
            } elseif ($category === 'gc' && (str_contains($lowerText, 'gc') || str_contains($text, '停顿') || str_contains($text, '回收'))) {
                $matched[$id] = true;
            } elseif ($category === 'memory' && (str_contains($lowerText, 'heap') || str_contains($text, '堆') || str_contains($text, '内存'))) {
                $matched[$id] = true;
            } elseif ($category === 'world' && (str_contains($text, '实体') || str_contains($text, '区块') || str_contains($lowerText, 'entity') || str_contains($lowerText, 'chunk'))) {
                $matched[$id] = true;
            }
        }

        return array_keys($matched);
    }

    /**
     * @param list<string> $evIds
     * @param array<string, array<string, mixed>> $evidenceMap
     * @param array<int, true> $validStackIndices
     * @param array<string, list<float>> $allMeasuredByUnit
     */
    private static function verifyTextClaims(
        string $text,
        array $evIds,
        array $evidenceMap,
        array $validStackIndices,
        string $path,
        array $allMeasuredByUnit = []
    ): void {
        if (trim($text) === '') {
            return;
        }

        // 1. 校验文本中直接提到的 ev-* 编号
        $excerpt = ['excerpt' => mb_substr(trim($text), 0, 200)];
        if (preg_match_all('/(?<![A-Za-z0-9_-])(ev-[A-Za-z0-9_-]+)(?![A-Za-z0-9_-])/', $text, $evMatches) > 0) {
            foreach ($evMatches[1] as $mentionedId) {
                if (!isset($evidenceMap[$mentionedId])) {
                    throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 文本引用了不存在的证据 '{$mentionedId}'", null, $excerpt);
                }
            }
        }

        // 2. 校验栈编号引用
        $stackPatterns = [
            '/(?:栈|stack|节点|node)\s*(?:编号\s*)?#\s*(\d+)/iu',
            '/stack_?id\s*[:=]\s*(\d+)/iu',
            '/栈编号\s*[:：]?\s*(\d+)/iu',
        ];
        foreach ($stackPatterns as $pattern) {
            if (preg_match_all($pattern, $text, $stackMatches) > 0) {
                foreach ($stackMatches[1] as $numStr) {
                    $num = (int) $numStr;
                    if (!isset($validStackIndices[$num])) {
                        throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 引用了不存在的栈编号 #{$num}", null, $excerpt);
                    }
                }
            }
        }

        // 3. 校验显式数值（ms / % / TPS）与所引用 evidence（或同报告已核验池）的实测值误差 < 0.15
        $measuredByUnit = self::collectMeasuredValues($evIds, $evidenceMap);
        if ($allMeasuredByUnit === []) {
            $allMeasuredByUnit = self::collectMeasuredValues(array_keys($evidenceMap), $evidenceMap);
        }
        $claimedValues = self::extractClaimedMetrics($text);

        $unitHasRealMatch = [];
        $unmatched = [];
        foreach ($claimedValues as $claim) {
            $unit = $claim['unit'];
            $claimed = $claim['value'];
            $localCandidates = $measuredByUnit[$unit] ?? [];
            $globalCandidates = $allMeasuredByUnit[$unit] ?? [];
            $candidates = array_values(array_unique(array_merge($localCandidates, $globalCandidates)));

            $matched = false;
            foreach ($candidates as $actual) {
                $relErr = abs($actual) < 1e-6
                    ? abs($claimed)
                    : abs($claimed - $actual) / abs($actual);
                if ($relErr < self::NUMERIC_TOLERANCE) {
                    $matched = true;
                    break;
                }
            }

            if ($matched) {
                $unitHasRealMatch[$unit] = true;
            } else {
                $unmatched[] = ['claim' => $claim, 'hasCandidates' => $candidates !== []];
            }
        }

        foreach ($unmatched as $item) {
            $unit = $item['claim']['unit'];
            $claimed = $item['claim']['value'];
            if (!empty($unitHasRealMatch[$unit]) && self::isCoreConstant($unit, $claimed)) {
                continue;
            }
            if (!$item['hasCandidates']) {
                throw new AppException(
                    'AI_ERROR',
                    "EvidenceGuard 校验失败: {$path} 声称了 {$claimed}{$unit}，但所引用证据不含对应单位的实测值",
                    null,
                    $excerpt
                );
            }
            throw new AppException(
                'AI_ERROR',
                "EvidenceGuard 校验失败: {$path} 声称的数值 {$claimed}{$unit} 与实测证据偏差超过 15%",
                null,
                $excerpt
            );
        }
    }

    /**
     * @param list<string> $evIds
     * @param array<string, array<string, mixed>> $evidenceMap
     * @return array<string, list<float>>
     */
    private static function collectMeasuredValues(array $evIds, array $evidenceMap): array
    {
        $byUnit = ['ms' => [], '%' => [], 'tps' => []];

        foreach ($evIds as $id) {
            $ev = $evidenceMap[$id] ?? null;
            if (!is_array($ev)) {
                continue;
            }

            $evUnit = self::normalizeUnit((string) ($ev['unit'] ?? ''));
            if (isset($ev['value']) && is_numeric($ev['value']) && $evUnit !== null) {
                $byUnit[$evUnit][] = (float) $ev['value'];
            }

            $title = (string) ($ev['title'] ?? '');
            $detail = (string) ($ev['detail'] ?? '');
            $cleanedDetail = preg_replace('/（[^）]*(?:满分|红线|预算|基准|阈值)[^）]*）|\([^)]*(?:满分|红线|预算|基准|阈值)[^)]*\)/u', '', $detail) ?? $detail;

            foreach (self::extractMetricsRaw("{$title}\n{$cleanedDetail}") as $item) {
                $byUnit[$item['unit']][] = $item['value'];
            }

            // 兼容 ev-tps 等不带 unit 后缀的标题如 "服务端 TPS 为 14.20" 或 "平均 MSPT=55.20 ms"
            if (($ev['metric'] ?? '') === 'tps' || str_contains($id, 'tps')) {
                if (preg_match_all('/(?:TPS|均值)\s*(?:为|[:=])?\s*(\d+(?:\.\d+)?)/iu', "{$title} {$cleanedDetail}", $m) > 0) {
                    foreach ($m[1] as $val) {
                        $byUnit['tps'][] = (float) $val;
                    }
                }
            }
        }

        foreach ($byUnit as $u => $vals) {
            $byUnit[$u] = array_values(array_unique($vals));
        }

        return $byUnit;
    }

    /**
     * @return list<array{unit: 'ms'|'%'|'tps', value: float}>
     */
    private static function extractClaimedMetrics(string $text): array
    {
        // 先剥离行内命令参数，避免 /spark profiler --only-ticks-over 50 等参数干扰
        $scrubbed = preg_replace('/`[^`]*`/', ' ', $text) ?? $text;
        // 剥离显式基准标签前后缀，如 "50ms 预算" / "红线为 50ms" / "单 tick 50ms"
        $scrubbed = preg_replace(
            '/(?:满分|红线|预算|标准|基准|阈值|警戒线?|卡顿线?|正常值?|健康值?|目标|上限|下限|理论值?|每\s*tick|单\s*tick|每刻)\s*(?:为|是|约|在|[:：=])?\s*\d+(?:\.\d+)?\s*(?:ms|tps|%)|\d+(?:\.\d+)?\s*(?:ms|tps|%)\s*(?:的)?(?:红线|满分|预算|标准|基准|阈值|警戒线?|卡顿线?|上限|下限|以内|以下|以上|单\s*tick|每\s*tick|tick\s*(?:预算|上限|红线|阈值|限制))/iu',
            ' ',
            $scrubbed
        ) ?? $scrubbed;

        $items = [];
        if (preg_match_all('/(?<![A-Za-z0-9_.])(\d+(?:\.\d+)?)\s*(%|(?:ms|tps)(?![A-Za-z]))/iu', $scrubbed, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $m) {
                $unit = self::normalizeUnit($m[2][0]);
                if ($unit === null) {
                    continue;
                }
                $val = (float) $m[1][0];
                [$before, $after] = self::sliceContext($scrubbed, (int) $m[0][1], strlen($m[0][0]));
                if (self::isReferenceBenchmark($unit, $val, $before, $after)) {
                    continue;
                }
                $items[] = ['unit' => $unit, 'value' => $val];
            }
        }

        if (preg_match_all('/(?<![A-Za-z])(tps|mspt)(?![A-Za-z])\s*(?:[:：=为约达]|是)\s*(\d+(?:\.\d+)?)/iu', $scrubbed, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $m) {
                $unit = strtolower($m[1][0]) === 'tps' ? 'tps' : 'ms';
                $val = (float) $m[2][0];
                [$before, $after] = self::sliceContext($scrubbed, (int) $m[0][1], strlen($m[0][0]));
                if (self::isReferenceBenchmark($unit, $val, $before, $after)) {
                    continue;
                }
                $items[] = ['unit' => $unit, 'value' => $val];
            }
        }

        return $items;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function sliceContext(string $text, int $offset, int $matchLen): array
    {
        $rawBefore = substr($text, max(0, $offset - 96), min(96, $offset));
        // 修剪从字节中间切开时首部可能残留的 UTF-8 续字节
        $before = preg_replace('/^[\x80-\xBF]+/', '', $rawBefore) ?? '';
        $after = mb_strcut(substr($text, $offset + $matchLen, 96), 0, 96, 'UTF-8');
        return [$before, $after];
    }

    /**
     * @param 'ms'|'%'|'tps' $unit
     */
    private static function isCoreConstant(string $unit, float $value): bool
    {
        foreach (self::CORE_CONSTANTS[$unit] ?? [] as $bench) {
            if (abs($value - $bench) < 1e-6) {
                return true;
            }
        }
        return false;
    }

    /**
     * 仅在同句比较或阈值语境下放行 Minecraft 常见基准常数，防止 AI 编造虚构实测数值绕过核验。
     *
     * @param 'ms'|'%'|'tps' $unit
     */
    private static function isReferenceBenchmark(string $unit, float $value, string $before, string $after): bool
    {
        $isKnownBenchmark = false;
        foreach (self::BENCHMARK_VALUES[$unit] ?? [] as $bench) {
            if (abs($value - $bench) < 1e-6) {
                $isKnownBenchmark = true;
                break;
            }
        }
        if (!$isKnownBenchmark) {
            return false;
        }

        $beforeParts = preg_split('/[。！？!?\n]/u', $before);
        $sameSentenceBefore = is_array($beforeParts) ? (string) end($beforeParts) : $before;
        $sameSentenceBefore = mb_substr($sameSentenceBefore, -28);

        $afterParts = preg_split('/[。！？!?\n]/u', $after, 2);
        $sameSentenceAfter = is_array($afterParts) ? (string) ($afterParts[0] ?? '') : $after;
        $sameSentenceAfter = mb_substr($sameSentenceAfter, 0, 24);

        if (preg_match('/(?:超过|超出|高于|大于|突破|远超|低于|小于|不足|不到|控制|保持|维持|接近|逼近|达到|不得|不应|不超|不低|至少|最多|>=|<=|>|<|满分|红线|预算|标准|基准|阈值|警戒|卡顿|上限|下限|理论|理想|正常|健康|允许|安全|目标|参考|建议|期望|要求|极限|瓶颈|临界|对应|等于|每\s*tick|单\s*tick|每刻|单刻|每帧)/iu', $sameSentenceBefore) === 1) {
            return true;
        }

        if (preg_match('/(?:以内|以下|以上|预算|红线|阈值|标准|限制|基准|警戒|卡顿|上限|下限|满分|理想|正常|健康|允许|理论|安全|目标|参考|临界|门槛|线|tick|刻|帧)/iu', $sameSentenceAfter) === 1) {
            return true;
        }

        return false;
    }

    /**
     * @return list<array{unit: 'ms'|'%'|'tps', value: float}>
     */
    private static function extractMetricsRaw(string $text): array
    {
        $items = [];

        if (preg_match_all('/(?<![A-Za-z0-9_.])(\d+(?:\.\d+)?)\s*(%|(?:ms|tps)(?![A-Za-z]))/iu', $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $unit = self::normalizeUnit($m[2]);
                if ($unit !== null) {
                    $items[] = ['unit' => $unit, 'value' => (float) $m[1]];
                }
            }
        }

        if (preg_match_all('/(?<![A-Za-z])(tps|mspt)(?![A-Za-z])\s*(?:[:：=为约达]|是)\s*(\d+(?:\.\d+)?)/iu', $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $unit = strtolower($m[1]) === 'tps' ? 'tps' : 'ms';
                $items[] = ['unit' => $unit, 'value' => (float) $m[2]];
            }
        }

        return $items;
    }

    /**
     * @return 'ms'|'%'|'tps'|null
     */
    private static function normalizeUnit(string $raw): ?string
    {
        $lower = strtolower(trim($raw));
        if ($lower === '%' || $lower === 'percent') {
            return '%';
        }
        if ($lower === 'ms' || $lower === 'ms/tick' || $lower === 'mspt') {
            return 'ms';
        }
        if ($lower === 'tps') {
            return 'tps';
        }
        return null;
    }

    private static function normalizeBeginnerExplanation(mixed $raw): string
    {
        if (is_string($raw)) {
            return trim($raw);
        }
        if (!is_array($raw)) {
            return '';
        }

        $parts = [];
        foreach (['plain_summary', 'core_problem_in_plain_words', 'summary'] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                $parts[] = trim($raw[$key]);
            }
        }

        if (isset($raw['problem_explanations']) && is_array($raw['problem_explanations'])) {
            foreach ($raw['problem_explanations'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $line = trim((string) ($item['title'] ?? ''));
                $desc = trim((string) ($item['plain_explanation'] ?? $item['analogy'] ?? ''));
                if ($line !== '' && $desc !== '') {
                    $parts[] = "{$line}：{$desc}";
                } elseif ($desc !== '') {
                    $parts[] = $desc;
                }
            }
        }

        return trim(implode("\n\n", array_values(array_unique($parts))));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function normalizeFixPlan(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $idx => $step) {
            if (is_string($step) && trim($step) !== '') {
                $result[] = [
                    'priority' => $idx + 1,
                    'action' => trim($step),
                    'difficulty' => 'medium',
                    'risk' => 'low',
                    'expected_effect' => '',
                ];
                continue;
            }
            if (!is_array($step)) {
                continue;
            }
            $difficulty = strtolower(trim((string) ($step['difficulty'] ?? 'medium')));
            if (!in_array($difficulty, ['easy', 'medium', 'hard'], true)) {
                $difficulty = 'medium';
            }
            $risk = strtolower(trim((string) ($step['risk'] ?? 'low')));
            if (!in_array($risk, ['low', 'medium', 'high'], true)) {
                $risk = 'low';
            }

            $action = trim((string) ($step['action'] ?? $step['title'] ?? ''));
            if ($action === '') {
                continue;
            }

            $result[] = [
                'priority' => isset($step['priority']) && is_numeric($step['priority']) ? (int) $step['priority'] : ($idx + 1),
                'action' => $action,
                'difficulty' => $difficulty,
                'risk' => $risk,
                'expected_effect' => trim((string) ($step['expected_effect'] ?? $step['expectedEffect'] ?? $step['why'] ?? '')),
            ];
        }

        return array_slice($result, 0, 5);
    }

    /**
     * @param list<string> $objectKeys
     * @return list<string>
     */
    private static function normalizeStringList(mixed $raw, array $objectKeys): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            return $trimmed === '' ? [] : [$trimmed];
        }
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $trimmed = trim($item);
                if ($trimmed !== '') {
                    $result[] = $trimmed;
                }
                continue;
            }
            if (is_array($item)) {
                $picked = [];
                foreach ($objectKeys as $k) {
                    if (isset($item[$k]) && is_string($item[$k]) && trim($item[$k]) !== '') {
                        $picked[] = trim($item[$k]);
                    }
                }
                if ($picked !== []) {
                    $result[] = implode(' - ', array_values(array_unique($picked)));
                }
            }
        }

        return array_values(array_unique($result));
    }
}
