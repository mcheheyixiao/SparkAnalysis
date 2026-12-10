<?php

declare(strict_types=1);

namespace App\Services\Spark;

final class JvmConfigAuditor
{
    /**
     * @param array<string, mixed> $normalizedData
     * @return array<string, mixed>
     */
    public function audit(array $normalizedData): array
    {
        $checks = [];
        $systemStats = is_array($normalizedData['systemStatistics'] ?? null) ? $normalizedData['systemStatistics'] : [];
        $server = is_array($normalizedData['server'] ?? null) ? $normalizedData['server'] : [];
        $configs = is_array($normalizedData['serverConfigurations'] ?? null) ? $normalizedData['serverConfigurations'] : [];

        $javaInfo = is_array($systemStats['java'] ?? null) ? $systemStats['java'] : [];
        $vmArgs = is_array($javaInfo['vmArgs'] ?? null) ? $javaInfo['vmArgs'] : [];
        $javaVersion = is_string($javaInfo['version'] ?? null) ? $javaInfo['version'] : null;
        $mcVersion = is_string($server['minecraftVersion'] ?? null) ? $server['minecraftVersion'] : null;

        $jvmSummary = $this->auditJvm($vmArgs, $javaVersion, $mcVersion, $systemStats, $checks);
        $this->auditServerConfigs($configs, $checks);

        $warnCount = 0;
        $criticalCount = 0;
        $okCount = 0;
        foreach ($checks as $check) {
            if ($check['status'] === 'critical') {
                $criticalCount++;
            } elseif ($check['status'] === 'warn') {
                $warnCount++;
            } elseif ($check['status'] === 'ok') {
                $okCount++;
            }
        }

        return [
            'checks' => $checks,
            'summary' => [
                'totalChecks' => count($checks),
                'warnCount' => $warnCount,
                'criticalCount' => $criticalCount,
                'okCount' => $okCount,
                'gcStrategy' => $jvmSummary['gcStrategy'],
                'javaVersion' => $javaVersion,
                'xmsMB' => $jvmSummary['xmsMB'],
                'xmxMB' => $jvmSummary['xmxMB'],
            ],
        ];
    }

    /**
     * @param list<string> $vmArgs
     * @param array<string, mixed> $systemStats
     * @param list<array<string, mixed>> $checks
     * @return array{gcStrategy: string, xmsMB: ?float, xmxMB: ?float}
     */
    private function auditJvm(
        array $vmArgs,
        ?string $javaVersion,
        ?string $mcVersion,
        array $systemStats,
        array &$checks
    ): array {
        $xmsBytes = null;
        $xmxBytes = null;
        $gcFlags = [];
        $hasDisableExplicitGc = false;
        $hasParallelRefProc = false;
        $hasZGenerational = false;

        foreach ($vmArgs as $arg) {
            if (str_starts_with($arg, '-Xms')) {
                $xmsBytes = $this->parseMemoryArgBytes(substr($arg, 4));
            } elseif (str_starts_with($arg, '-Xmx')) {
                $xmxBytes = $this->parseMemoryArgBytes(substr($arg, 4));
            } elseif (str_contains($arg, 'UseG1GC')) {
                $gcFlags[] = 'G1GC';
            } elseif (str_contains($arg, 'UseZGC')) {
                $gcFlags[] = 'ZGC';
            } elseif (str_contains($arg, 'UseShenandoahGC')) {
                $gcFlags[] = 'Shenandoah';
            } elseif (str_contains($arg, 'UseParallelGC')) {
                $gcFlags[] = 'ParallelGC';
            } elseif (str_contains($arg, 'UseConcMarkSweepGC')) {
                $gcFlags[] = 'CMS';
            } elseif (str_contains($arg, 'UseSerialGC')) {
                $gcFlags[] = 'SerialGC';
            } elseif ($arg === '-XX:+DisableExplicitGC') {
                $hasDisableExplicitGc = true;
            } elseif ($arg === '-XX:+ParallelRefProcEnabled') {
                $hasParallelRefProc = true;
            } elseif ($arg === '-XX:+ZGenerational') {
                $hasZGenerational = true;
            }
        }

        $xmsMB = $xmsBytes !== null ? SparkNormalizer::bytesToMB($xmsBytes) : null;
        $xmxMB = $xmxBytes !== null ? SparkNormalizer::bytesToMB($xmxBytes) : null;
        $gcStrategy = $gcFlags !== [] ? implode('+', array_unique($gcFlags)) : 'default';

        if ($xmsBytes !== null && $xmxBytes !== null && $xmsBytes !== $xmxBytes) {
            $checks[] = $this->makeCheck(
                'jvm-xms-xmx-mismatch',
                'jvm',
                'vmArgs',
                '-Xms / -Xmx',
                "-Xms{$xmsMB}MB / -Xmx{$xmxMB}MB",
                '-Xms 与 -Xmx 保持一致',
                'warn',
                'low',
                'JVM 初始堆(-Xms)与最大堆(-Xmx)不一致',
                '堆大小运行期动态扩容会触发额外 Full/Mixed GC 抖动。',
                '建议将 -Xms 与 -Xmx 设为相同值（例如同时设为 8G）。'
            );
        } elseif ($xmsBytes !== null && $xmxBytes !== null) {
            $checks[] = $this->makeCheck(
                'jvm-xms-xmx-aligned',
                'jvm',
                'vmArgs',
                '-Xms / -Xmx',
                "-Xms{$xmsMB}MB / -Xmx{$xmxMB}MB",
                '保持一致',
                'ok',
                'normal',
                'JVM 初始堆与最大堆已对齐',
                '堆内存已提前预留，减少运行期扩缩容引发的 GC 停顿。',
                '继续保持当前对齐配置。'
            );
        }

        $physicalTotal = $systemStats['memory']['physical']['total'] ?? null;
        if (is_int($physicalTotal) && $physicalTotal > 0 && $xmxBytes !== null) {
            $physMB = SparkNormalizer::bytesToMB($physicalTotal);
            if ($xmxBytes > $physicalTotal) {
                $checks[] = $this->makeCheck(
                    'jvm-heap-exceeds-physical',
                    'jvm',
                    'vmArgs',
                    '-Xmx vs 物理内存',
                    "{$xmxMB}MB / {$physMB}MB",
                    '低于物理内存 80%',
                    'critical',
                    'high',
                    'JVM 最大堆(-Xmx)超过宿主机物理内存',
                    '堆上限超过物理内存会导致操作系统强制 Swap 或直接 OOM Killer 杀进程。',
                    '立即下调 -Xmx 至物理内存的 70%-80% 以下，预留 OS 与堆外内存空间。'
                );
            } elseif ($xmxBytes > $physicalTotal * 0.85) {
                $checks[] = $this->makeCheck(
                    'jvm-heap-near-physical',
                    'jvm',
                    'vmArgs',
                    '-Xmx vs 物理内存',
                    "{$xmxMB}MB / {$physMB}MB",
                    '不超过物理内存 80%',
                    'warn',
                    'medium',
                    'JVM 最大堆占物理内存比例过高（>85%）',
                    '未给操作系统页缓存、Metaspace 与 Netty 直接内存留出安全余量，容易触发 Swap。',
                    '建议将 -Xmx 降低至物理内存 75%-80% 以内。'
                );
            }
        }

        $swapUsed = $systemStats['memory']['swap']['used'] ?? null;
        if (is_int($swapUsed) && $swapUsed > 104857600) {
            $swapUsedMB = SparkNormalizer::bytesToMB($swapUsed);
            $checks[] = $this->makeCheck(
                'jvm-swap-active',
                'jvm',
                'systemMemory',
                'swap.used',
                "{$swapUsedMB}MB",
                '结合 iowait 与换页速率(si/so)综合判断',
                'info',
                'low',
                '宿主机存在 Swap 占用记录（需结合 iowait 判断）',
                "系统报告 Swap 已用 {$swapUsedMB}MB。Linux 在多容器或长运行宿主机上将冷内存页移入 Swap 属正常内核行为；spark 报告不包含 iowait 与实时换页速率(si/so)，仅凭该值不能证明当前 MC 服务端受 Swap 影响或宿主机超开。",
                '不要仅因 swap.used 非零就判断宿主机超开或内存不足；仅当同时观测到高 iowait、频繁换页(vmstat si/so > 0)或异常长 GC 停顿时，再排查物理内存余量与 Swap 影响。'
            );
        }

        if (in_array('ParallelGC', $gcFlags, true) || in_array('CMS', $gcFlags, true) || in_array('SerialGC', $gcFlags, true)) {
            $checks[] = $this->makeCheck(
                'jvm-legacy-gc',
                'jvm',
                'vmArgs',
                'GC 收集器',
                $gcStrategy,
                'Aikar G1GC 或 Generational ZGC',
                'warn',
                'medium',
                "使用了不适合高实时性 MC 服务的垃圾收集器 ({$gcStrategy})",
                'Parallel/Serial/CMS 容易产生较长 Stop-The-World 停顿，导致玩家瞬时卡顿。',
                '建议切换为 Aikar G1GC 参数，或 Java 21+ 配合大堆内存使用 -XX:+UseZGC -XX:+ZGenerational。'
            );
        } elseif ($gcFlags === [] && $vmArgs !== []) {
            $checks[] = $this->makeCheck(
                'jvm-no-gc-tuning',
                'jvm',
                'vmArgs',
                'GC 调优参数',
                '未显式配置',
                'Aikar G1GC 或 ZGC 参数',
                'warn',
                'low',
                '未检测到显式 GC 调优参数',
                '默认 JVM GC 参数通常未针对 Minecraft 高对象分配速率优化。',
                '若存在 GC 暂停波动，可参考 Aikar G1GC 标志进行优化。'
            );
        } elseif (in_array('G1GC', $gcFlags, true) && (!$hasParallelRefProc || !$hasDisableExplicitGc)) {
            $checks[] = $this->makeCheck(
                'jvm-aikar-incomplete',
                'jvm',
                'vmArgs',
                'G1GC 调优完整性',
                implode(' ', array_slice($vmArgs, 0, 12)),
                '包含 ParallelRefProcEnabled 与 DisableExplicitGC',
                'info',
                'low',
                '已启用 G1GC，但部分常用 Aikar 标志未配置',
                '缺少 -XX:+ParallelRefProcEnabled 或 -XX:+DisableExplicitGC 可能使弱引用处理较慢或受插件 System.gc() 干扰。',
                '可按需补充完整的 Aikar G1GC 启动参数。'
            );
        } elseif (in_array('ZGC', $gcFlags, true) && !$hasZGenerational && $this->parseJavaMajor($javaVersion) >= 21) {
            $checks[] = $this->makeCheck(
                'jvm-zgc-non-generational',
                'jvm',
                'vmArgs',
                'ZGC 分代模式',
                '未启用 -XX:+ZGenerational',
                '-XX:+UseZGC -XX:+ZGenerational',
                'info',
                'low',
                'Java 21+ 使用 ZGC 但未开启分代模式',
                'Minecraft 存在大量短生命周期对象，分代 ZGC 在吞吐与内存占用上显著优于非分代 ZGC。',
                'Java 21-22 建议补充 -XX:+ZGenerational（Java 23+ 已默认分代）。'
            );
        }

        $javaMajor = $this->parseJavaMajor($javaVersion);
        if ($javaMajor !== null && $javaMajor < 17) {
            $checks[] = $this->makeCheck(
                'jvm-java-too-old',
                'jvm',
                'java',
                'java.version',
                (string) $javaVersion,
                'Java 17 或 Java 21+',
                'warn',
                'medium',
                "Java 版本过旧 ({$javaVersion})",
                '旧版本 JVM 缺少现代 G1/ZGC 改进与 JIT 优化。',
                '在服务端/模组兼容前提下升级至 Java 17 或 Java 21 LTS。'
            );
        } elseif ($javaMajor !== null && $javaMajor < 21 && $mcVersion !== null && version_compare($mcVersion, '1.20.5', '>=')) {
            $checks[] = $this->makeCheck(
                'jvm-java-recommend-21',
                'jvm',
                'java',
                'java.version',
                (string) $javaVersion,
                'Java 21+',
                'info',
                'low',
                "Minecraft {$mcVersion} 建议配合 Java 21+",
                '新版本服务端针对 Java 21 做了大量性能优化并支持分代 ZGC。',
                '建议升级运行环境至 Java 21 LTS。'
            );
        }

        return [
            'gcStrategy' => $gcStrategy,
            'xmsMB' => $xmsMB,
            'xmxMB' => $xmxMB,
        ];
    }

    /**
     * @param array<string, mixed> $configs
     * @param list<array<string, mixed>> $checks
     */
    private function auditServerConfigs(array $configs, array &$checks): void
    {
        if ($configs === []) {
            return;
        }

        $parsed = [];
        foreach ($configs as $file => $raw) {
            $parsed[$file] = $this->parseConfigPayload($file, $raw);
        }

        $props = $parsed['server.properties'] ?? [];
        $viewDist = $this->toIntOrNull($props['view-distance'] ?? null);
        $simDist = $this->toIntOrNull($props['simulation-distance'] ?? null);

        if ($viewDist !== null && $viewDist > 12) {
            $checks[] = $this->makeCheck(
                'cfg-view-distance-high',
                'config',
                'server.properties',
                'view-distance',
                (string) $viewDist,
                '8-10',
                'warn',
                'medium',
                "视距 (view-distance={$viewDist}) 偏高",
                '高视距按平方级增加服务端加载区块数与网络发包压力。',
                '建议下调至 8-10，并配合客户端或插件视距缓存。'
            );
        }
        if ($simDist !== null && $simDist > 8) {
            $checks[] = $this->makeCheck(
                'cfg-sim-distance-high',
                'config',
                'server.properties',
                'simulation-distance',
                (string) $simDist,
                '4-6',
                'warn',
                'medium',
                "模拟距离 (simulation-distance={$simDist}) 偏高",
                '过大的模拟距离会让大量远距离红石、实体 AI 与随机刻持续 tick，直接推高 MSPT。',
                '建议下调至 4-6，仅在必要时适当提高 view-distance。'
            );
        }

        $paper = $parsed['paper-world-defaults.yml'] ?? $parsed['paper.yml'] ?? [];
        if ($paper !== []) {
            $hopperMoveEvent = $this->findNested($paper, ['hopper', 'disable-move-event']);
            if ($hopperMoveEvent === false || $hopperMoveEvent === 'false') {
                $checks[] = $this->makeCheck(
                    'cfg-hopper-move-event',
                    'config',
                    'paper-world-defaults.yml',
                    'hopper.disable-move-event',
                    'false',
                    'true（无依赖漏斗事件插件时）',
                    'info',
                    'low',
                    'Paper 未禁用漏斗 InventoryMoveItemEvent',
                    '大量漏斗运行时，InventoryMoveItemEvent 会带来额外事件分发开销。',
                    '若无保护/物流插件依赖该事件，可考虑设为 true（先在测试服核对领地/锁箱插件兼容性）。'
                );
            }

            $hopperIgnoreOccluding = $this->findNested($paper, ['hopper', 'ignore-occluding-blocks']);
            if ($hopperIgnoreOccluding === false || $hopperIgnoreOccluding === 'false') {
                $checks[] = $this->makeCheck(
                    'cfg-hopper-occluding',
                    'config',
                    'paper-world-defaults.yml',
                    'hopper.ignore-occluding-blocks',
                    'false',
                    'true',
                    'info',
                    'low',
                    'Paper 未开启 hopper.ignore-occluding-blocks',
                    '开启后可跳过完整实心方块上方的漏斗容器检索。',
                    '建议开启 ignore-occluding-blocks 以减少空漏斗检索耗时。'
                );
            }

            $maxCollisions = $this->toIntOrNull($this->findNested($paper, ['collisions', 'max-entity-collisions']) ?? $this->findNested($paper, ['max-entity-collisions']));
            if ($maxCollisions !== null && $maxCollisions > 4) {
                $checks[] = $this->makeCheck(
                    'cfg-max-entity-collisions',
                    'config',
                    'paper-world-defaults.yml',
                    'max-entity-collisions',
                    (string) $maxCollisions,
                    '2-4',
                    'warn',
                    'low',
                    "实体碰撞次数上限偏高 ({$maxCollisions})",
                    '密集刷怪塔中实体碰撞检测呈平方级增长，易拖慢主线程。',
                    '建议将 max-entity-collisions 降至 2-4。'
                );
            }
        }

        $spigot = $parsed['spigot.yml'] ?? [];
        if ($spigot !== []) {
            $nerfSpawner = $this->findNested($spigot, ['world-settings', 'default', 'nerf-spawner-mobs'])
                ?? $this->findNested($spigot, ['nerf-spawner-mobs']);
            if ($nerfSpawner === false || $nerfSpawner === 'false') {
                $checks[] = $this->makeCheck(
                    'cfg-nerf-spawner-mobs',
                    'config',
                    'spigot.yml',
                    'nerf-spawner-mobs',
                    'false',
                    'true（多刷怪笼服务器）',
                    'info',
                    'low',
                    '未启用刷怪笼怪物 AI 简化 (nerf-spawner-mobs=false)',
                    '刷怪笼生成的大量生物完整运行寻路 AI 会增加实体 tick 耗时。',
                    '若服务器存在大量刷怪笼塔，可考虑开启 nerf-spawner-mobs: true。'
                );
            }

            $monstersRange = $this->toIntOrNull(
                $this->findNested($spigot, ['world-settings', 'default', 'entity-activation-range', 'monsters'])
                ?? $this->findNested($spigot, ['entity-activation-range', 'monsters'])
            );
            if ($monstersRange !== null && $monstersRange > 32) {
                $checks[] = $this->makeCheck(
                    'cfg-entity-activation-monsters',
                    'config',
                    'spigot.yml',
                    'entity-activation-range.monsters',
                    (string) $monstersRange,
                    '24-32',
                    'warn',
                    'low',
                    "怪物激活范围偏大 ({$monstersRange})",
                    '过大的激活范围会让远处洞穴怪物持续全频运行 AI。',
                    '建议将 entity-activation-range.monsters 调整为 24-32。'
                );
            }
        }

        $bukkit = $parsed['bukkit.yml'] ?? [];
        if ($bukkit !== []) {
            $monsterLimit = $this->toIntOrNull($this->findNested($bukkit, ['spawn-limits', 'monsters']));
            if ($monsterLimit !== null && $monsterLimit > 70) {
                $checks[] = $this->makeCheck(
                    'cfg-spawn-limit-monsters',
                    'config',
                    'bukkit.yml',
                    'spawn-limits.monsters',
                    (string) $monsterLimit,
                    '40-70',
                    'warn',
                    'medium',
                    "怪物生成上限偏高 ({$monsterLimit})",
                    '过高的单人周围怪物上限会成倍增加 AI 与寻路负载。',
                    '建议结合玩家规模将 spawn-limits.monsters 控制在 40-70。'
                );
            }
        }

        $purpur = $parsed['purpur.yml'] ?? [];
        if ($purpur !== []) {
            $useAlternateKeepalive = $this->findNested($purpur, ['settings', 'use-alternate-keepalive']);
            if ($useAlternateKeepalive === false) {
                $checks[] = $this->makeCheck(
                    'cfg-purpur-keepalive',
                    'config',
                    'purpur.yml',
                    'settings.use-alternate-keepalive',
                    'false',
                    '按网络稳定性评估',
                    'info',
                    'normal',
                    '已读取 Purpur 配置',
                    'Purpur 配置已纳入检查范围。',
                    '保持按需微调即可。'
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseConfigPayload(string $filename, mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $trimmed = trim($raw);
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        if (str_ends_with(strtolower($filename), '.properties')) {
            return $this->parseProperties($trimmed);
        }

        return $this->parseSimpleYaml($trimmed);
    }

    /**
     * @return array<string, string>
     */
    private function parseProperties(string $text): array
    {
        $result = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '!')) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $k = trim(substr($line, 0, $pos));
            $v = trim(substr($line, $pos + 1));
            if ($k !== '') {
                $result[$k] = $v;
            }
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseSimpleYaml(string $text): array
    {
        $root = [];
        $stack = [['indent' => -1, 'path' => []]];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '- ')) {
                continue;
            }
            $colonPos = strpos($trimmed, ':');
            if ($colonPos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $colonPos), " \t\"'");
            $valPart = trim(substr($trimmed, $colonPos + 1));

            while (count($stack) > 1 && $stack[count($stack) - 1]['indent'] >= $indent) {
                array_pop($stack);
            }
            $parentPath = $stack[count($stack) - 1]['path'];
            $currentPath = array_merge($parentPath, [$key]);

            if ($valPart === '' || str_starts_with($valPart, '#')) {
                $stack[] = ['indent' => $indent, 'path' => $currentPath];
                continue;
            }

            $val = $this->castScalar($valPart);
            $this->setNested($root, $currentPath, $val);
        }

        return $root;
    }

    /**
     * @param array<string, mixed> $root
     * @param list<string> $path
     */
    private function setNested(array &$root, array $path, mixed $value): void
    {
        $cursor = &$root;
        $last = count($path) - 1;
        foreach ($path as $i => $segment) {
            if ($i === $last) {
                $cursor[$segment] = $value;
                return;
            }
            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }
    }

    /**
     * @param array<string, mixed> $root
     * @param list<string> $path
     */
    private function findNested(array $root, array $path): mixed
    {
        $cursor = $root;
        foreach ($path as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }
        return $cursor;
    }

    private function castScalar(string $raw): mixed
    {
        $clean = trim($raw);
        if (str_contains($clean, ' #')) {
            $clean = trim(substr($clean, 0, (int) strpos($clean, ' #')));
        }
        $clean = trim($clean, "\"'");
        $lower = strtolower($clean);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if (preg_match('/^-?\d+$/', $clean) === 1) {
            return (int) $clean;
        }
        if (is_numeric($clean)) {
            return (float) $clean;
        }
        return $clean;
    }

    private function parseMemoryArgBytes(string $spec): ?int
    {
        if (preg_match('/^(\d+(?:\.\d+)?)\s*([kmgKMG]?)[bB]?$/', trim($spec), $m) !== 1) {
            return null;
        }
        $num = (float) $m[1];
        $mult = match (strtoupper($m[2])) {
            'K' => 1024,
            'M' => 1048576,
            'G' => 1073741824,
            default => 1,
        };
        return (int) round($num * $mult);
    }

    private function parseJavaMajor(?string $version): ?int
    {
        if ($version === null || $version === '') {
            return null;
        }
        if (preg_match('/^1\.(\d+)/', $version, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('/^(\d+)/', $version, $m) === 1) {
            return (int) $m[1];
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

    /**
     * @return array<string, mixed>
     */
    private function makeCheck(
        string $id,
        string $category,
        string $source,
        string $key,
        string $actual,
        string $recommended,
        string $status,
        string $severity,
        string $title,
        string $description,
        string $recommendation
    ): array {
        return [
            'id' => $id,
            'category' => $category,
            'source' => $source,
            'key' => $key,
            'actual' => $actual,
            'recommended' => $recommended,
            'status' => $status,
            'severity' => $severity,
            'title' => $title,
            'description' => $description,
            'recommendation' => $recommendation,
        ];
    }
}
