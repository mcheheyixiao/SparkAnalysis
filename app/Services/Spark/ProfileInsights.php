<?php

declare(strict_types=1);

namespace App\Services\Spark;

final class ProfileInsights
{
    /**
     * 按指定时间窗口筛选线程方法占比；若缺失对应窗口权重，绝不以全程热点代替。
     *
     * @param array<string, mixed> $thread
     * @return array{windowIndex: ?int, windowAvailable: bool, nodes: list<array<string, mixed>>}
     */
    public function scopeMethodsByWindow(array $thread, ?int $windowIndex = null): array
    {
        $nodes = $this->resolveThreadNodes($thread);
        if ($nodes === []) {
            return [
                'windowIndex' => $windowIndex,
                'windowAvailable' => $windowIndex === null,
                'nodes' => [],
            ];
        }

        if ($windowIndex === null) {
            $scoped = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $scoped[] = $node + [
                    'scopedTotalPercent' => (float) ($node['totalPercent'] ?? $node['percent'] ?? 0.0),
                    'scopedSelfPercent' => (float) ($node['selfPercent'] ?? 0.0),
                    'scopedTotalValue' => (float) ($node['totalValue'] ?? 0.0),
                    'scopedSelfValue' => (float) ($node['selfValue'] ?? 0.0),
                ];
            }

            usort($scoped, static fn (array $a, array $b): int => $b['scopedTotalPercent'] <=> $a['scopedTotalPercent']);

            return [
                'windowIndex' => null,
                'windowAvailable' => true,
                'nodes' => $scoped,
            ];
        }

        $scoped = [];
        $foundAnyWeight = false;

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $weights = is_array($node['windowWeights'] ?? null) ? $node['windowWeights'] : [];
            $matched = null;
            foreach ($weights as $w) {
                if (is_array($w) && isset($w['window']) && (int) $w['window'] === $windowIndex) {
                    $matched = $w;
                    break;
                }
            }
            if ($matched === null && isset($weights[$windowIndex]) && is_array($weights[$windowIndex]) && !isset($weights[$windowIndex]['window'])) {
                $matched = $weights[$windowIndex];
            }

            if ($matched === null) {
                continue;
            }
            $foundAnyWeight = true;

            $totalPct = (float) ($matched['percent'] ?? 0.0);
            $selfPct = (float) ($matched['selfPercent'] ?? 0.0);
            if ($totalPct <= 0.0 && $selfPct <= 0.0) {
                continue;
            }

            $scoped[] = $node + [
                'scopedTotalPercent' => $totalPct,
                'scopedSelfPercent' => $selfPct,
                'scopedTotalValue' => (float) ($matched['value'] ?? 0.0),
                'scopedSelfValue' => (float) ($matched['selfValue'] ?? 0.0),
            ];
        }

        if (!$foundAnyWeight) {
            return [
                'windowIndex' => $windowIndex,
                'windowAvailable' => false,
                'nodes' => [],
            ];
        }

        usort($scoped, static fn (array $a, array $b): int => $b['scopedTotalPercent'] <=> $a['scopedTotalPercent']);

        return [
            'windowIndex' => $windowIndex,
            'windowAvailable' => true,
            'nodes' => $scoped,
        ];
    }

    /**
     * 按 className + methodName + descriptor 聚合并去除祖先递归重叠；缺失签名时保留独立栈位置。
     *
     * @param array<string, mixed> $thread
     * @return array{windowIndex: ?int, windowAvailable: bool, methods: list<array<string, mixed>>}
     */
    public function aggregateMethods(array $thread, ?int $windowIndex = null): array
    {
        $scopedResult = $this->scopeMethodsByWindow($thread, $windowIndex);
        if (!$scopedResult['windowAvailable']) {
            return [
                'windowIndex' => $windowIndex,
                'windowAvailable' => false,
                'methods' => [],
            ];
        }

        $nodes = $scopedResult['nodes'];
        if ($nodes === []) {
            return [
                'windowIndex' => $windowIndex,
                'windowAvailable' => true,
                'methods' => [],
            ];
        }

        // 先按深度升序索引节点，便于检查某节点的祖先链是否已计入同一方法签名
        $byId = [];
        foreach ($nodes as $node) {
            if (isset($node['id'])) {
                $byId[(int) $node['id']] = $node;
            }
        }

        $groupKeyFor = static function (array $node): string {
            $className = (string) ($node['className'] ?? '');
            $methodName = (string) ($node['methodName'] ?? '');
            $descriptor = (string) ($node['descriptor'] ?? '');
            $name = (string) ($node['name'] ?? ($className !== '' ? "{$className}.{$methodName}" : 'unknown'));

            if ($descriptor !== '') {
                return "{$name}|{$descriptor}";
            }
            $nodeId = $node['id'] ?? spl_object_id((object) $node);
            return "{$name}#pos:{$nodeId}";
        };

        $nodesByDepth = $nodes;
        usort($nodesByDepth, static fn (array $a, array $b): int => ((int) ($a['depth'] ?? 0)) <=> ((int) ($b['depth'] ?? 0)));

        $aggregated = [];
        $ancestorGroupCache = [];

        foreach ($nodesByDepth as $node) {
            $key = $groupKeyFor($node);
            $nodeId = isset($node['id']) ? (int) $node['id'] : null;
            $parentId = isset($node['parentId']) ? (int) $node['parentId'] : null;

            $ancestorGroups = $parentId !== null ? ($ancestorGroupCache[$parentId] ?? []) : [];
            if ($nodeId !== null) {
                $ancestorGroupCache[$nodeId] = $ancestorGroups + [$key => true];
            }

            $isNestedUnderSameMethod = isset($ancestorGroups[$key]);
            $className = (string) ($node['className'] ?? '');
            $methodName = (string) ($node['methodName'] ?? '');
            $descriptor = (string) ($node['descriptor'] ?? '');
            $name = (string) ($node['name'] ?? ($className !== '' ? "{$className}.{$methodName}" : 'unknown'));

            if (!isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'key' => $key,
                    'methodKey' => $descriptor !== '' ? "{$name}|{$descriptor}" : $name,
                    'className' => $className,
                    'methodName' => $methodName,
                    'descriptor' => $descriptor,
                    'name' => $name,
                    'source' => (string) ($node['source'] ?? 'unknown'),
                    'sourceKind' => (string) ($node['sourceKind'] ?? 'package'),
                    'isIdle' => (bool) ($node['isIdle'] ?? false),
                    'totalPercent' => 0.0,
                    'selfPercent' => 0.0,
                    'totalValue' => 0.0,
                    'selfValue' => 0.0,
                    'occurrences' => 0,
                    'sampleNodeIds' => [],
                ];
            }

            if (!$isNestedUnderSameMethod) {
                $aggregated[$key]['totalPercent'] += (float) ($node['scopedTotalPercent'] ?? 0.0);
                $aggregated[$key]['totalValue'] += (float) ($node['scopedTotalValue'] ?? 0.0);
            }

            // 自身耗时分布于互不相交的栈帧，直接累加不会重叠
            $aggregated[$key]['selfPercent'] += (float) ($node['scopedSelfPercent'] ?? 0.0);
            $aggregated[$key]['selfValue'] += (float) ($node['scopedSelfValue'] ?? 0.0);
            $aggregated[$key]['occurrences']++;
            if ($nodeId !== null) {
                $aggregated[$key]['sampleNodeIds'][] = $nodeId;
            }
        }

        $methods = array_values(array_map(static function (array $item): array {
            $item['totalPercent'] = round($item['totalPercent'], 2);
            $item['selfPercent'] = round($item['selfPercent'], 2);
            $item['totalValue'] = round($item['totalValue'], 3);
            $item['selfValue'] = round($item['selfValue'], 3);
            return $item;
        }, $aggregated));

        usort($methods, static fn (array $a, array $b): int => [$b['selfPercent'], $b['totalPercent']] <=> [$a['selfPercent'], $a['totalPercent']]);

        return [
            'windowIndex' => $windowIndex,
            'windowAvailable' => true,
            'methods' => $methods,
        ];
    }

    /**
     * @param array<string, mixed> $thread
     * @return list<array<string, mixed>>
     */
    private function resolveThreadNodes(array $thread): array
    {
        if (is_array($thread['nodes'] ?? null) && $thread['nodes'] !== []) {
            return array_values(array_filter($thread['nodes'], 'is_array'));
        }

        $tree = is_array($thread['tree'] ?? null) ? $thread['tree'] : [];
        if ($tree !== []) {
            $flat = [];
            $this->flattenTreeNodes($tree, null, 0, $flat);
            return $flat;
        }

        $fallback = [];
        $seenKeys = [];
        foreach (['topSelfMethods', 'topInclusiveMethods'] as $listKey) {
            $items = is_array($thread[$listKey] ?? null) ? $thread[$listKey] : [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $dedupKey = isset($item['id'])
                    ? 'id:' . (int) $item['id']
                    : 'name:' . (string) ($item['name'] ?? '') . '|' . (string) ($item['descriptor'] ?? '');
                if (isset($seenKeys[$dedupKey])) {
                    continue;
                }
                $seenKeys[$dedupKey] = true;
                $fallback[] = $this->normalizeFlatNodeDefaults($item, $item['parentId'] ?? null, (int) ($item['depth'] ?? 0));
            }
        }

        return $fallback;
    }

    /**
     * @param list<mixed> $nodes
     * @param list<array<string, mixed>> $flat
     */
    private function flattenTreeNodes(array $nodes, ?int $parentId, int $depth, array &$flat): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $children = is_array($node['children'] ?? null) ? $node['children'] : [];
            $copy = $node;
            unset($copy['children']);
            $flatNode = $this->normalizeFlatNodeDefaults($copy, $parentId, $depth);
            $flat[] = $flatNode;

            if ($children !== []) {
                $nodeId = isset($flatNode['id']) && is_numeric($flatNode['id']) ? (int) $flatNode['id'] : null;
                $this->flattenTreeNodes($children, $nodeId, $depth + 1, $flat);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function normalizeFlatNodeDefaults(array $node, ?int $parentId, int $depth): array
    {
        $className = (string) ($node['className'] ?? '');
        $methodName = (string) ($node['methodName'] ?? '');
        $name = (string) ($node['name'] ?? ($className !== '' && $methodName !== '' ? "{$className}.{$methodName}" : 'unknown'));

        if (!isset($node['depth'])) {
            $node['depth'] = $depth;
        }
        if (!array_key_exists('parentId', $node) && $parentId !== null) {
            $node['parentId'] = $parentId;
        }
        if (!isset($node['windowWeights']) || !is_array($node['windowWeights'])) {
            $node['windowWeights'] = [];
        }
        if (!isset($node['callPath']) || !is_array($node['callPath'])) {
            $node['callPath'] = [];
        }
        if (!isset($node['isIdle'])) {
            $node['isIdle'] = SparkNormalizer::isIdleMethodName($name);
        }

        return $node;
    }
}
