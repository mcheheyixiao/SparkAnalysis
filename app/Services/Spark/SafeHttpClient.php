<?php

declare(strict_types=1);

namespace App\Services\Spark;

use App\Core\AppException;
use App\Support\JsonHelper;

final class SafeHttpClient
{
    private const ALLOWED_HOST = 'spark.lucko.me';
    private const ALLOWED_PATH_PATTERN = '/^\/([A-Za-z0-9_-]+)$/';
    private const MAX_REDIRECTS = 1;

    /** @var (callable(string, int, int, list<string>): array{status: int, body: string, headers?: array<string, string>, error?: ?string, errno?: int})|null */
    private $transport;

    /** @var (callable(string): list<string>)|null */
    private $dnsResolver;

    /**
     * @param (callable(string, int, int, list<string>): array{status: int, body: string, headers?: array<string, string>, error?: ?string, errno?: int})|null $transport
     * @param (callable(string): list<string>)|null $dnsResolver
     */
    public function __construct(?callable $transport = null, ?callable $dnsResolver = null)
    {
        $this->transport = $transport;
        $this->dnsResolver = $dnsResolver;
    }

    /**
     * @return array<string, mixed>
     */
    public function getJson(string $url, int $timeoutMs = 10000, int $maxBytes = 5242880): array
    {
        $body = $this->get($url, $timeoutMs, $maxBytes);
        $decoded = JsonHelper::decode($body);
        if (!is_array($decoded)) {
            throw new AppException('SPARK_RESPONSE_INVALID', 'spark 返回的数据不是合法 JSON 对象');
        }

        return $decoded;
    }

    public function get(string $url, int $timeoutMs = 10000, int $maxBytes = 5242880): string
    {
        $timeoutMs = max(1000, $timeoutMs);
        $maxBytes = max(1024, $maxBytes);

        $currentUrl = $url;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $parsed = self::assertAllowedSparkUrl($currentUrl);
            $resolvedIps = $this->resolveAndValidateIps($parsed['host']);

            $response = $this->transport !== null
                ? ($this->transport)($currentUrl, $timeoutMs, $maxBytes, $resolvedIps)
                : $this->executeCurl($currentUrl, $parsed['host'], $parsed['port'], $timeoutMs, $maxBytes, $resolvedIps);

            $errno = (int) ($response['errno'] ?? 0);
            if ((defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT) || $errno === 28) {
                throw new AppException('SPARK_FETCH_TIMEOUT', '抓取 spark 数据超时');
            }
            if ($errno !== 0) {
                $error = (string) ($response['error'] ?? '');
                throw new AppException('SPARK_REMOTE_ERROR', '抓取 spark 数据失败: ' . ($error !== '' ? $error : "curl error {$errno}"));
            }

            $status = (int) ($response['status'] ?? 0);
            $body = (string) ($response['body'] ?? '');
            $headers = self::normalizeHeaders($response['headers'] ?? []);

            if (strlen($body) > $maxBytes) {
                throw new AppException('SPARK_RESPONSE_TOO_LARGE', 'spark 返回数据超过大小限制');
            }

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new AppException('SPARK_REMOTE_ERROR', 'spark 远端重定向次数过多');
                }
                $location = trim((string) ($headers['location'] ?? ''));
                if ($location === '') {
                    throw new AppException('SPARK_REMOTE_ERROR', 'spark 远端重定向缺少 Location 头');
                }
                if (str_starts_with($location, '/')) {
                    $location = 'https://' . self::ALLOWED_HOST . $location;
                }
                $currentUrl = $location;
                continue;
            }

            if ($status === 404) {
                throw new AppException('SPARK_REPORT_NOT_FOUND', 'spark 报告不存在或已过期');
            }

            if ($status < 200 || $status >= 300) {
                throw new AppException('SPARK_REMOTE_ERROR', "spark 远端返回异常状态码: {$status}");
            }

            return $body;
        }

        throw new AppException('SPARK_REMOTE_ERROR', 'spark 请求未收到有效响应');
    }

    /**
     * @return array{host: string, port: int, code: string, query: string}
     */
    public static function assertAllowedSparkUrl(string $url): array
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\s\x00-\x1F\x7F]/', $trimmed) === 1 || str_contains($trimmed, '#')) {
            throw new AppException('INVALID_SPARK_URL', '非法的 spark 请求地址');
        }

        $parts = parse_url($trimmed);
        if ($parts === false) {
            throw new AppException('INVALID_SPARK_URL', '非法的 spark 请求地址');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');

        if ($scheme !== 'https' || $host !== self::ALLOWED_HOST || $port !== 443) {
            throw new AppException('INVALID_SPARK_URL', '仅允许请求 https://spark.lucko.me');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new AppException('INVALID_SPARK_URL', '请求地址不允许包含认证信息');
        }

        if (preg_match(self::ALLOWED_PATH_PATTERN, $path, $matches) !== 1) {
            throw new AppException('INVALID_SPARK_URL', 'spark 请求路径无效');
        }

        if ($query !== 'raw=1' && $query !== 'raw=1&full=true') {
            throw new AppException('INVALID_SPARK_URL', '仅允许请求 spark raw 数据端点');
        }

        return [
            'host' => $host,
            'port' => $port,
            'code' => $matches[1],
            'query' => $query,
        ];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            $long = unpack('N', $packed)[1] ?? 0;
            // 额外拦截 CGNAT 100.64.0.0/10 与组播 224.0.0.0/4
            if (($long & 0xFFC00000) === 0x64400000) {
                return false;
            }
            if (($long & 0xF0000000) === 0xE0000000) {
                return false;
            }
            return true;
        }

        // 拦截 IPv4-mapped IPv6 (::ffff:a.b.c.d) 绕过内网校验
        if (substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $v4 = inet_ntop(substr($packed, 12, 4));
            return is_string($v4) && self::isPublicIp($v4);
        }

        $firstByte = ord($packed[0]);
        // 拦截 fc00::/7 (ULA)、fe80::/10 (link-local)、ff00::/8 (multicast)
        if (($firstByte & 0xFE) === 0xFC || ($firstByte === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) || $firstByte === 0xFF) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function resolveAndValidateIps(string $host): array
    {
        // 自定义 transport 且未注入 dnsResolver 时允许离线跳过外网 DNS 解析
        if ($this->transport !== null && $this->dnsResolver === null) {
            return [];
        }

        $ips = $this->dnsResolver !== null
            ? ($this->dnsResolver)($host)
            : self::defaultResolveHost($host);

        if ($ips === []) {
            throw new AppException('SPARK_REMOTE_ERROR', '无法解析 spark.lucko.me 域名');
        }

        $validated = [];
        foreach ($ips as $ip) {
            $ipStr = trim((string) $ip);
            if ($ipStr === '' || !self::isPublicIp($ipStr)) {
                throw new AppException('SPARK_REMOTE_ERROR', '目标地址解析到受限内网或保留 IP，已拦截请求');
            }
            $validated[] = $ipStr;
        }

        return array_values(array_unique($validated));
    }

    /**
     * @return list<string>
     */
    private static function defaultResolveHost(string $host): array
    {
        $ips = [];

        $aRecords = @dns_get_record($host, DNS_A);
        if (is_array($aRecords)) {
            foreach ($aRecords as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                }
            }
        }

        $aaaaRecords = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaaRecords)) {
            foreach ($aaaaRecords as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @param list<string> $resolvedIps
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function executeCurl(
        string $url,
        string $host,
        int $port,
        int $timeoutMs,
        int $maxBytes,
        array $resolvedIps
    ): array {
        if (!function_exists('curl_init')) {
            throw new AppException('INTERNAL_ERROR', '服务器未启用 cURL 扩展');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new AppException('SPARK_REMOTE_ERROR', '初始化 HTTP 客户端失败');
        }

        $buffer = '';
        $downloaded = 0;
        $tooLarge = false;
        $headers = [];

        $ipv4s = [];
        $ipv6s = [];
        foreach ($resolvedIps as $ip) {
            if (str_contains($ip, ':')) {
                $ipv6s[] = "[{$ip}]";
            } else {
                $ipv4s[] = $ip;
            }
        }

        // libcurl 同一 host:port 传多条 RESOLVE 会后者覆盖前者，需单条逗号拼接并优先公网 IPv4 避开无 IPv6 容器秒断
        $resolveList = [];
        $ipResolveMode = null;
        if ($ipv4s !== []) {
            $resolveList = ["{$host}:{$port}:" . implode(',', $ipv4s)];
            if (defined('CURL_IPRESOLVE_V4')) {
                $ipResolveMode = CURL_IPRESOLVE_V4;
            }
        } elseif ($ipv6s !== []) {
            $resolveList = ["{$host}:{$port}:" . implode(',', $ipv6s)];
            if (defined('CURL_IPRESOLVE_V6')) {
                $ipResolveMode = CURL_IPRESOLVE_V6;
            }
        }

        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'SparkAIAnalyzer/2.0',
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$headers, &$tooLarge, $maxBytes): int {
                $len = strlen($headerLine);
                $colonPos = strpos($headerLine, ':');
                if ($colonPos !== false) {
                    $name = strtolower(trim(substr($headerLine, 0, $colonPos)));
                    $value = trim(substr($headerLine, $colonPos + 1));
                    $headers[$name] = $value;
                    if ($name === 'content-length' && preg_match('/^\d+$/', $value) === 1 && (int) $value > $maxBytes) {
                        $tooLarge = true;
                        return 0;
                    }
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buffer, &$downloaded, &$tooLarge, $maxBytes): int {
                $chunkLen = strlen($chunk);
                $downloaded += $chunkLen;
                if ($downloaded > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $buffer .= $chunk;
                return $chunkLen;
            },
        ];

        if ($resolveList !== []) {
            $options[CURLOPT_RESOLVE] = $resolveList;
        }
        if ($ipResolveMode !== null) {
            $options[CURLOPT_IPRESOLVE] = $ipResolveMode;
        }
        if (defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        curl_setopt_array($ch, $options);
        curl_exec($ch);

        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($tooLarge) {
            throw new AppException('SPARK_RESPONSE_TOO_LARGE', 'spark 返回数据超过大小限制');
        }

        if ($errno === CURLE_OPERATION_TIMEDOUT || $errno === 28) {
            throw new AppException('SPARK_FETCH_TIMEOUT', '抓取 spark 数据超时');
        }

        if ($errno !== 0) {
            throw new AppException('SPARK_REMOTE_ERROR', '抓取 spark 数据失败: ' . ($error !== '' ? $error : "curl error {$errno}"));
        }

        return [
            'status' => $status,
            'body' => $buffer,
            'headers' => $headers,
        ];
    }

    /**
     * @param array<string|int, mixed> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $normalized[strtolower($key)] = is_array($value)
                ? (string) end($value)
                : (string) $value;
        }
        return $normalized;
    }
}
