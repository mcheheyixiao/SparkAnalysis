<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\AppException;

final class EvidenceGuard
{
    private const VALID_SEVERITIES = ['normal', 'low', 'medium', 'high', 'critical'];
    private const VALID_CONFIDENCES = ['high', 'medium', 'low'];
    private const NUMERIC_TOLERANCE = 0.15;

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

        $keyEvidenceRaw = $aiOutput['key_evidence'] ?? [];
        if (!is_array($keyEvidenceRaw)) {
            throw new AppException('AI_ERROR', 'EvidenceGuard 校验失败: key_evidence 必须为数组');
        }
        $keyEvidence = self::validateAndNormalizeEvidenceItems($keyEvidenceRaw, $evidenceMap, $validStackIndices);

        $causesRaw = $aiOutput['suspected_causes'] ?? [];
        if (!is_array($causesRaw)) {
            throw new AppException('AI_ERROR', 'EvidenceGuard 校验失败: suspected_causes 必须为数组');
        }

        if ($stackIds === [] && $causesRaw !== []) {
            throw new AppException('AI_ERROR', 'EvidenceGuard 校验失败: 报告无 stack 证据时 suspected_causes 必须为空');
        }

        $suspectedCauses = self::validateAndNormalizeCauses($causesRaw, $evidenceMap, $stackIds, $validStackIndices);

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
     * @return list<array<string, mixed>>
     */
    private static function validateAndNormalizeEvidenceItems(array $items, array $evidenceMap, array $validStackIndices): array
    {
        $result = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: key_evidence[{$idx}] 格式无效");
            }

            $evIds = self::extractAndVerifyEvidenceIds($item, $evidenceMap, "key_evidence[{$idx}]");
            $title = trim((string) ($item['title'] ?? ''));
            $explanation = trim((string) ($item['explanation'] ?? ''));

            self::verifyTextClaims("{$title}\n{$explanation}", $evIds, $evidenceMap, $validStackIndices, "key_evidence[{$idx}]");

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
     * @return list<array<string, mixed>>
     */
    private static function validateAndNormalizeCauses(
        array $items,
        array $evidenceMap,
        array $stackIds,
        array $validStackIndices
    ): array {
        $result = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: suspected_causes[{$idx}] 格式无效");
            }

            $evIds = self::extractAndVerifyEvidenceIds($item, $evidenceMap, "suspected_causes[{$idx}]");

            $hasStackRef = false;
            foreach ($evIds as $evId) {
                if (isset($stackIds[$evId])) {
                    $hasStackRef = true;
                    break;
                }
            }
            if (!$hasStackRef) {
                throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: suspected_causes[{$idx}] 必须至少引用一条 stack 证据");
            }

            $name = trim((string) ($item['name'] ?? ''));
            $reason = trim((string) ($item['reason'] ?? ''));
            $verify = trim((string) ($item['how_to_verify'] ?? ''));

            self::verifyTextClaims("{$name}\n{$reason}\n{$verify}", $evIds, $evidenceMap, $validStackIndices, "suspected_causes[{$idx}]");

            $rawConf = strtolower(trim((string) ($item['confidence'] ?? 'low')));
            $cappedConf = match ($rawConf) {
                'high', 'medium' => 'medium',
                default => 'low',
            };

            $result[] = [
                'rank' => isset($item['rank']) && is_numeric($item['rank']) ? (int) $item['rank'] : ($idx + 1),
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
    private static function extractAndVerifyEvidenceIds(array $item, array $evidenceMap, string $path): array
    {
        $rawIds = $item['evidence_ids'] ?? $item['evidenceIds'] ?? null;
        if (!is_array($rawIds) || $rawIds === []) {
            throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 缺少非空 evidence_ids");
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
     * @param list<string> $evIds
     * @param array<string, array<string, mixed>> $evidenceMap
     * @param array<int, true> $validStackIndices
     */
    private static function verifyTextClaims(
        string $text,
        array $evIds,
        array $evidenceMap,
        array $validStackIndices,
        string $path
    ): void {
        if (trim($text) === '') {
            return;
        }

        // 1. 校验文本中直接提到的 ev-* 编号
        if (preg_match_all('/(?<![A-Za-z0-9_-])(ev-[A-Za-z0-9_-]+)(?![A-Za-z0-9_-])/', $text, $evMatches) > 0) {
            foreach ($evMatches[1] as $mentionedId) {
                if (!isset($evidenceMap[$mentionedId])) {
                    throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 文本引用了不存在的证据 '{$mentionedId}'");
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
                        throw new AppException('AI_ERROR', "EvidenceGuard 校验失败: {$path} 引用了不存在的栈编号 #{$num}");
                    }
                }
            }
        }

        // 3. 校验显式数值（ms / % / TPS）与所引用 evidence 的实测值误差 < 0.15
        $measuredByUnit = self::collectMeasuredValues($evIds, $evidenceMap);
        $claimedValues = self::extractClaimedMetrics($text);

        foreach ($claimedValues as $claim) {
            $unit = $claim['unit'];
            $claimed = $claim['value'];
            $candidates = $measuredByUnit[$unit] ?? [];

            if ($candidates === []) {
                throw new AppException(
                    'AI_ERROR',
                    "EvidenceGuard 校验失败: {$path} 声称了 {$claimed}{$unit}，但所引用证据不含对应单位的实测值"
                );
            }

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

            if (!$matched) {
                throw new AppException(
                    'AI_ERROR',
                    "EvidenceGuard 校验失败: {$path} 声称的数值 {$claimed}{$unit} 与实测证据偏差超过 15%"
                );
            }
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
            $cleanedDetail = preg_replace('/（[^）]*(?:满分|红线)[^）]*）|\([^)]*(?:满分|红线)[^)]*\)/u', '', $detail) ?? $detail;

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
        $scrubbed = preg_replace(
            '/(?:满分|红线|标准|阈值|正常值?|目标|上限)\s*(?:为|是|[:：=])?\s*\d+(?:\.\d+)?\s*(?:ms|tps|%)|\d+(?:\.\d+)?\s*(?:ms|tps|%)\s*(?:的)?(?:红线|满分|标准|阈值|上限)/iu',
            '',
            $text
        ) ?? $text;

        return self::extractMetricsRaw($scrubbed);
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
