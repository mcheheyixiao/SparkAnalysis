<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\Core\AppException;
use App\Services\Spark\ProfileInsights;
use App\Support\JsonHelper;
use App\Support\Uuid;

final class ReportComparisonService
{
    private ?ReportRepository $repository;

    public function __construct(?ReportRepository $repository = null)
    {
        $this->repository = $repository;
    }

    private function repository(): ReportRepository
    {
        return $this->repository ??= new ReportRepository();
    }

    /**
     * @return array<string, mixed>
     */
    public function compare(string $beforeId, string $afterId): array
    {
        if (!Uuid::isValid($beforeId) || !Uuid::isValid($afterId) || $beforeId === $afterId) {
            throw new AppException('INVALID_REPORT_QUERY', 'before 与 after 必须为两个不同的有效报告 UUID');
        }

        $beforeRow = $this->repository()->findById($beforeId);
        $afterRow = $this->repository()->findById($afterId);
        if ($beforeRow === null || $afterRow === null) {
            throw new AppException('REPORT_NOT_FOUND', '对比报告不存在');
        }

        if (($beforeRow['status'] ?? '') !== 'completed' || ($afterRow['status'] ?? '') !== 'completed') {
            throw new AppException('INVALID_REPORT_QUERY', '仅允许对比状态为 completed 的已完成报告');
        }

        $beforeNorm = is_string($beforeRow['normalized_json'] ?? null)
            ? JsonHelper::decode($beforeRow['normalized_json'])
            : null;
        $afterNorm = is_string($afterRow['normalized_json'] ?? null)
            ? JsonHelper::decode($afterRow['normalized_json'])
            : null;

        if (!is_array($beforeNorm) || !is_array($afterNorm)) {
            return [
                'result' => 'incomparable',
                'comparability' => 'incomparable',
                'summary' => '至少一份报告未保存标准化性能数据（normalizedJson），无法执行同口径复测对比。',
                'before' => ['reportId' => $beforeId, 'sparkCode' => $beforeRow['spark_code'] ?? ''],
                'after' => ['reportId' => $afterId, 'sparkCode' => $afterRow['spark_code'] ?? ''],
                'conditions' => [],
                'metrics' => [],
                'methods' => [],
                'limitations' => ['缺少 normalizedJson 数据，无法验证采样口径与对比指标。'],
            ];
        }

        return $this->compareNormalized($beforeNorm, $afterNorm, [
            'reportId' => $beforeId,
            'sparkCode' => $beforeRow['spark_code'] ?? ($beforeNorm['code'] ?? ''),
        ], [
            'reportId' => $afterId,
            'sparkCode' => $afterRow['spark_code'] ?? ($afterNorm['code'] ?? ''),
        ]);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, mixed> $beforeMeta
     * @param array<string, mixed> $afterMeta
     * @return array<string, mixed>
     */
    public function compareNormalized(array $before, array $after, array $beforeMeta = [], array $afterMeta = []): array
    {
        $limitations = [];
        $conditions = $this->evaluateConditions($before, $after, $limitations);

        $criticalMismatch = false;
        $limitedMismatch = false;
        foreach ($conditions as $cond) {
            if ($cond['status'] === 'mismatch_critical') {
                $criticalMismatch = true;
            } elseif ($cond['status'] === 'mismatch_limited' || $cond['status'] === 'missing') {
                $limitedMismatch = true;
            }
        }

        $comparability = $criticalMismatch ? 'incomparable' : ($limitedMismatch ? 'limited' : 'comparable');

        $metrics = $this->compareHealthMetrics($before, $after, $limitations);
        $methods = $this->compareMainThreadMethods($before, $after);

        $result = $this->determineResult($comparability, $metrics);
        $summary = $this->buildSummary($result, $comparability, $metrics);

        return [
            'result' => $result,
            'comparability' => $comparability,
            'summary' => $summary,
            'before' => $beforeMeta !== [] ? $beforeMeta : ['code' => $before['code'] ?? ''],
            'after' => $afterMeta !== [] ? $afterMeta : ['code' => $after['code'] ?? ''],
            'conditions' => $conditions,
            'metrics' => $metrics,
            'methods' => $methods,
            'limitations' => array_values(array_unique($limitations)),
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string> $limitations
     * @return list<array<string, mixed>>
     */
    private function evaluateConditions(array $before, array $after, array &$limitations): array
    {
        $bSchema = $before['schemaVersion'] ?? null;
        $aSchema = $after['schemaVersion'] ?? null;
        $bType = (string) ($before['reportType'] ?? 'unknown');
        $aType = (string) ($after['reportType'] ?? 'unknown');

        $bMode = (string) ($before['profiler']['mode'] ?? '');
        $aMode = (string) ($after['profiler']['mode'] ?? '');
        $bAgg = (string) ($before['profiler']['aggregation']['type'] ?? '');
        $aAgg = (string) ($after['profiler']['aggregation']['type'] ?? '');
        $bInterval = $before['profiler']['interval']['value'] ?? null;
        $aInterval = $after['profiler']['interval']['value'] ?? null;
        $bIntervalUnit = (string) ($before['profiler']['interval']['unit'] ?? '');
        $aIntervalUnit = (string) ($after['profiler']['interval']['unit'] ?? '');

        $bPlat = (string) ($before['server']['platform'] ?? '');
        $aPlat = (string) ($after['server']['platform'] ?? '');
        $bMc = (string) ($before['server']['minecraftVersion'] ?? '');
        $aMc = (string) ($after['server']['minecraftVersion'] ?? '');

        $bDur = $this->toFloatOrNull($before['timing']['durationSeconds'] ?? null);
        $aDur = $this->toFloatOrNull($after['timing']['durationSeconds'] ?? null);
        $bPlayers = $this->toIntOrNull($before['server']['players']['count'] ?? null);
        $aPlayers = $this->toIntOrNull($after['server']['players']['count'] ?? null);
        $bEntities = $this->toIntOrNull($before['world']['totalEntities'] ?? null);
        $aEntities = $this->toIntOrNull($after['world']['totalEntities'] ?? null);

        $bWinCount = count($before['metrics']['windows'] ?? []);
        $aWinCount = count($after['metrics']['windows'] ?? []);
        $bTreeIncomplete = $this->hasIncompleteTree($before);
        $aTreeIncomplete = $this->hasIncompleteTree($after);

        $conditions = [];

        $conditions[] = $this->cond(
            'schemaVersion',
            $bSchema,
            $aSchema,
            ($bSchema === null || $aSchema === null) ? 'missing' : ($bSchema === $aSchema ? 'match' : 'mismatch_limited')
        );
        $conditions[] = $this->cond(
            'reportType',
            $bType,
            $aType,
            $bType === $aType ? 'match' : 'mismatch_critical'
        );

        if ($bType === 'sampler' && $aType === 'sampler') {
            $conditions[] = $this->cond(
                'samplerMode',
                $bMode,
                $aMode,
                ($bMode !== '' && $bMode === $aMode) ? 'match' : 'mismatch_critical'
            );
            $conditions[] = $this->cond(
                'aggregation',
                $bAgg,
                $aAgg,
                ($bAgg === '' || $aAgg === '') ? 'missing' : ($bAgg === $aAgg ? 'match' : 'mismatch_limited')
            );
            $intervalStatus = 'match';
            if ($bIntervalUnit !== $aIntervalUnit) {
                $intervalStatus = 'mismatch_critical';
            } elseif ($bInterval === null || $aInterval === null) {
                $intervalStatus = 'missing';
            } elseif ($bInterval !== $aInterval) {
                $intervalStatus = 'mismatch_limited';
            }
            $conditions[] = $this->cond(
                'interval',
                $bInterval !== null ? "{$bInterval}{$bIntervalUnit}" : null,
                $aInterval !== null ? "{$aInterval}{$aIntervalUnit}" : null,
                $intervalStatus
            );
        }

        $conditions[] = $this->cond(
            'platform',
            $bPlat !== '' ? $bPlat : null,
            $aPlat !== '' ? $aPlat : null,
            ($bPlat === '' || $aPlat === '') ? 'missing' : ($bPlat === $aPlat ? 'match' : 'mismatch_limited')
        );
        $conditions[] = $this->cond(
            'minecraftVersion',
            $bMc !== '' ? $bMc : null,
            $aMc !== '' ? $aMc : null,
            ($bMc === '' || $aMc === '') ? 'missing' : ($bMc === $aMc ? 'match' : 'mismatch_limited')
        );

        $durStatus = 'match';
        if ($bDur === null || $aDur === null || $bDur <= 0 || $aDur <= 0) {
            $durStatus = 'missing';
        } elseif (max($bDur, $aDur) / min($bDur, $aDur) > 2.0) {
            $durStatus = 'mismatch_limited';
            $limitations[] = sprintf('前后采样时长差异较大（%.1fs vs %.1fs），百分比稳定性可能不同。', $bDur, $aDur);
        }
        $conditions[] = $this->cond('durationSeconds', $bDur, $aDur, $durStatus);

        $playerStatus = 'match';
        if ($bPlayers === null || $aPlayers === null) {
            $playerStatus = 'missing';
        } elseif (abs($bPlayers - $aPlayers) > max(5, (int) round(max($bPlayers, $aPlayers) * 0.5))) {
            $playerStatus = 'mismatch_limited';
            $limitations[] = sprintf('前后在线玩家数差异较大（%d vs %d），负载基线不完全一致。', $bPlayers, $aPlayers);
        }
        $conditions[] = $this->cond('players', $bPlayers, $aPlayers, $playerStatus);

        $entityStatus = 'match';
        if ($bEntities === null || $aEntities === null) {
            $entityStatus = 'missing';
        } elseif (max($bEntities, $aEntities) > 0 && abs($bEntities - $aEntities) > max(300, (int) round(max($bEntities, $aEntities) * 0.5))) {
            $entityStatus = 'mismatch_limited';
        }
        $conditions[] = $this->cond('entities', $bEntities, $aEntities, $entityStatus);

        $conditions[] = $this->cond(
            'windowCoverage',
            $bWinCount,
            $aWinCount,
            ($bWinCount === 0 || $aWinCount === 0) ? 'missing' : ($bWinCount === $aWinCount ? 'match' : 'mismatch_limited')
        );

        $treeStatus = ($bTreeIncomplete || $aTreeIncomplete) ? 'mismatch_limited' : 'match';
        if ($bTreeIncomplete || $aTreeIncomplete) {
            $limitations[] = '至少一份报告存在调用树截断/不完整，方法占比变化仅供参考。';
        }
        $conditions[] = $this->cond('treeCompleteness', !$bTreeIncomplete, !$aTreeIncomplete, $treeStatus);

        return $conditions;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string> $limitations
     * @return array<string, mixed>
     */
    private function compareHealthMetrics(array $before, array $after, array &$limitations): array
    {
        $metrics = [
            'tpsLatest' => $this->diffMetric($before['health']['tps']['latest'] ?? null, $after['health']['tps']['latest'] ?? null, 'tps'),
            'tpsMean' => $this->diffMetric($before['health']['tps']['mean'] ?? null, $after['health']['tps']['mean'] ?? null, 'tps'),
            'msptMean' => $this->diffMetric($before['health']['mspt']['mean'] ?? null, $after['health']['mspt']['mean'] ?? null, 'ms'),
            'msptMedian' => $this->diffMetric($before['health']['mspt']['median'] ?? null, $after['health']['mspt']['median'] ?? null, 'ms'),
            'msptP95' => $this->diffMetric($before['health']['mspt']['p95'] ?? null, $after['health']['mspt']['p95'] ?? null, 'ms'),
            'msptMax' => $this->diffMetric($before['health']['mspt']['max'] ?? null, $after['health']['mspt']['max'] ?? null, 'ms'),
            'heapUsedMB' => $this->diffMetric($before['health']['memory']['heap']['usedMB'] ?? null, $after['health']['memory']['heap']['usedMB'] ?? null, 'MB'),
            'heapUsagePercent' => $this->diffMetric($before['health']['memory']['heap']['usagePercent'] ?? null, $after['health']['memory']['heap']['usagePercent'] ?? null, '%'),
            'allocMBSLast1m' => $this->diffMetric($before['health']['memory']['allocMBSLast1m'] ?? null, $after['health']['memory']['allocMBSLast1m'] ?? null, 'MB/s'),
            'totalEntities' => $this->diffMetric($before['world']['totalEntities'] ?? null, $after['world']['totalEntities'] ?? null, 'entities'),
        ];

        // 严格禁止将 uptime 或 post_startup 累计 GC 值纳入定量对比
        $bScope = (string) ($before['health']['gc']['platform']['scope'] ?? $before['health']['gc']['scope'] ?? 'unknown');
        $aScope = (string) ($after['health']['gc']['platform']['scope'] ?? $after['health']['gc']['scope'] ?? 'unknown');

        $bCollectors = $before['health']['gc']['platform']['collectors'] ?? [];
        $aCollectors = $after['health']['gc']['platform']['collectors'] ?? [];

        if ($bScope === 'sample' && $aScope === 'sample' && !empty($bCollectors) && !empty($aCollectors)) {
            $metrics['gcSampleCollections'] = $this->diffMetric(
                $before['health']['gc']['platform']['totalCollections'] ?? null,
                $after['health']['gc']['platform']['totalCollections'] ?? null,
                'collections'
            );
            $metrics['gcSampleEstimatedMs'] = $this->diffMetric(
                $before['health']['gc']['platform']['estimatedTotalTimeMs'] ?? null,
                $after['health']['gc']['platform']['estimatedTotalTimeMs'] ?? null,
                'ms'
            );
        } else {
            $limitations[] = sprintf(
                'GC 未做定量差值对比（before=%s, after=%s；uptime 与非同口径累计值不具备可比性）。',
                $bScope,
                $aScope
            );
        }

        return $metrics;
    }

    /**
     * 按线程身份 + className + methodName + descriptor 匹配主线程方法变化，绝不跨报告匹配栈 ID。
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<array<string, mixed>>
     */
    private function compareMainThreadMethods(array $before, array $after): array
    {
        $bThread = $this->findMainThread($before);
        $aThread = $this->findMainThread($after);
        if ($bThread === [] || $aThread === []) {
            return [];
        }

        $insights = new ProfileInsights();
        $bAgg = $insights->aggregateMethods($bThread, null)['methods'];
        $aAgg = $insights->aggregateMethods($aThread, null)['methods'];

        $bMap = $this->collapseByCrossReportKey($bAgg);
        $aMap = $this->collapseByCrossReportKey($aAgg);

        $allKeys = array_unique(array_merge(array_keys($bMap), array_keys($aMap)));
        $changes = [];

        foreach ($allKeys as $key) {
            $bItem = $bMap[$key] ?? null;
            $aItem = $aMap[$key] ?? null;

            $bSelf = (float) ($bItem['selfPercent'] ?? 0.0);
            $aSelf = (float) ($aItem['selfPercent'] ?? 0.0);
            $bTotal = (float) ($bItem['totalPercent'] ?? 0.0);
            $aTotal = (float) ($aItem['totalPercent'] ?? 0.0);

            if (max($bSelf, $aSelf, $bTotal, $aTotal) < 0.5) {
                continue;
            }

            $ref = $aItem ?? $bItem;
            $changes[] = [
                'thread' => (string) ($aThread['name'] ?? $bThread['name'] ?? 'Server thread'),
                'methodKey' => $key,
                'name' => (string) ($ref['name'] ?? $key),
                'descriptor' => (string) ($ref['descriptor'] ?? ''),
                'source' => (string) ($ref['source'] ?? 'unknown'),
                'beforeSelfPercent' => round($bSelf, 2),
                'afterSelfPercent' => round($aSelf, 2),
                'deltaSelfPercent' => round($aSelf - $bSelf, 2),
                'beforeTotalPercent' => round($bTotal, 2),
                'afterTotalPercent' => round($aTotal, 2),
                'deltaTotalPercent' => round($aTotal - $bTotal, 2),
            ];
        }

        usort($changes, static function (array $x, array $y): int {
            return [abs($y['deltaSelfPercent']), max($y['beforeSelfPercent'], $y['afterSelfPercent'])]
                <=> [abs($x['deltaSelfPercent']), max($x['beforeSelfPercent'], $x['afterSelfPercent'])];
        });

        return array_slice($changes, 0, 30);
    }

    /**
     * @param list<array<string, mixed>> $aggMethods
     * @return array<string, array<string, mixed>>
     */
    private function collapseByCrossReportKey(array $aggMethods): array
    {
        $map = [];
        foreach ($aggMethods as $m) {
            $mKey = (string) ($m['methodKey'] ?? $m['name'] ?? '');
            if ($mKey === '' || !empty($m['isIdle'])) {
                continue;
            }
            if (!isset($map[$mKey])) {
                $map[$mKey] = $m;
            } else {
                $map[$mKey]['selfPercent'] += (float) ($m['selfPercent'] ?? 0.0);
                $map[$mKey]['totalPercent'] = max((float) $map[$mKey]['totalPercent'], (float) ($m['totalPercent'] ?? 0.0));
            }
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $metrics
     * @return 'improved'|'worsened'|'no_clear_change'|'incomparable'
     */
    private function determineResult(string $comparability, array $metrics): string
    {
        if ($comparability === 'incomparable') {
            return 'incomparable';
        }

        $tpsDelta = $metrics['tpsMean']['delta'] ?? $metrics['tpsLatest']['delta'] ?? null;
        $msptDelta = $metrics['msptMean']['delta'] ?? $metrics['msptMedian']['delta'] ?? null;
        $msptBefore = $metrics['msptMean']['before'] ?? $metrics['msptMedian']['before'] ?? null;

        $tpsImproved = $tpsDelta !== null && $tpsDelta >= 0.5;
        $tpsWorsened = $tpsDelta !== null && $tpsDelta <= -0.5;

        $msptImproved = $msptDelta !== null && $msptBefore !== null && $msptBefore > 0
            && ($msptDelta <= -5.0 || ($msptDelta / $msptBefore) <= -0.15);
        $msptWorsened = $msptDelta !== null && $msptBefore !== null && $msptBefore > 0
            && ($msptDelta >= 5.0 || ($msptDelta / $msptBefore) >= 0.15);

        if (($tpsImproved || $msptImproved) && !$tpsWorsened && !$msptWorsened) {
            return 'improved';
        }
        if (($tpsWorsened || $msptWorsened) && !$tpsImproved && !$msptImproved) {
            return 'worsened';
        }
        return 'no_clear_change';
    }

    /**
     * @param array<string, mixed> $metrics
     */
    private function buildSummary(string $result, string $comparability, array $metrics): string
    {
        if ($comparability === 'incomparable') {
            return '两份报告关键采集口径（如报告类型、采样模式或单位）不一致，仅展示原始指标差值，不作好转或恶化结论。';
        }

        $prefix = $comparability === 'limited' ? '受限条件对比：' : '同口径对比：';
        $tpsNote = $metrics['tpsMean']['delta'] !== null
            ? sprintf('TPS 均值变化 %+.2f', (float) $metrics['tpsMean']['delta'])
            : '';
        $msptNote = $metrics['msptMean']['delta'] !== null
            ? sprintf('MSPT 均值变化 %+.2f ms', (float) $metrics['msptMean']['delta'])
            : '';
        $detail = implode('，', array_filter([$tpsNote, $msptNote], static fn (string $s): bool => $s !== ''));

        $verdict = match ($result) {
            'improved' => '核心运行时指标有所改善（单次前后采样不直接证明因果）。',
            'worsened' => '核心运行时指标出现回退或恶化。',
            default => '未观察到明确的性能改善或恶化变化。',
        };

        return $prefix . ($detail !== '' ? $detail . '；' : '') . $verdict;
    }

    /**
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    private function findMainThread(array $normalized): array
    {
        $threads = is_array($normalized['profiler']['threads'] ?? null) ? $normalized['profiler']['threads'] : [];
        foreach ($threads as $t) {
            if (is_array($t) && ($t['type'] ?? '') === 'main') {
                return $t;
            }
        }
        return is_array($threads[0] ?? null) ? $threads[0] : [];
    }

    /**
     * @param array<string, mixed> $normalized
     */
    private function hasIncompleteTree(array $normalized): bool
    {
        $threads = is_array($normalized['profiler']['threads'] ?? null) ? $normalized['profiler']['threads'] : [];
        foreach ($threads as $t) {
            if (is_array($t) && !empty($t['treeIncomplete'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{key: string, before: mixed, after: mixed, status: string}
     */
    private function cond(string $key, mixed $before, mixed $after, string $status): array
    {
        return [
            'key' => $key,
            'before' => $before,
            'after' => $after,
            'status' => $status,
        ];
    }

    /**
     * @return array{before: ?float, after: ?float, delta: ?float, unit: string}
     */
    private function diffMetric(mixed $before, mixed $after, string $unit): array
    {
        $b = $this->toFloatOrNull($before);
        $a = $this->toFloatOrNull($after);
        return [
            'before' => $b !== null ? round($b, 3) : null,
            'after' => $a !== null ? round($a, 3) : null,
            'delta' => ($b !== null && $a !== null) ? round($a - $b, 3) : null,
            'unit' => $unit,
        ];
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
