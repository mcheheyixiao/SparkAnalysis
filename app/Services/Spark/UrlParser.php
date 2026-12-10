<?php

declare(strict_types=1);

namespace App\Services\Spark;

use App\Core\AppException;

final class UrlParser
{
    private const ALLOWED_HOST = 'spark.lucko.me';
    private const CODE_PATTERN = '/^\/([A-Za-z0-9_-]+)$/';

    /**
     * @return array{code: string, normalizedUrl: string, rawMetadataUrl: string, fullDataUrl: string}
     */
    public static function parse(string $input): array
    {
        $trimmed = trim($input);
        if ($trimmed === '' || preg_match('/[\s\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new AppException('INVALID_SPARK_URL', 'spark 链接格式无效');
        }

        // parse_url 无法捕获尾部空 "#"，需显式拦截任何 hash 片段
        if (str_contains($trimmed, '#')) {
            throw new AppException('INVALID_SPARK_URL', 'spark 链接不允许包含 # 片段');
        }

        $parts = parse_url($trimmed);
        if ($parts === false) {
            throw new AppException('INVALID_SPARK_URL', 'spark 链接格式无效');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new AppException('INVALID_SPARK_URL', '仅支持 HTTPS 协议的 spark 链接');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new AppException('INVALID_SPARK_URL', 'spark 链接不允许包含用户名或密码');
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== self::ALLOWED_HOST) {
            throw new AppException('INVALID_SPARK_URL', '仅支持 spark.lucko.me 域名的链接');
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new AppException('INVALID_SPARK_URL', 'spark 链接不允许指定自定义端口');
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path === '' || $path === '/') {
            throw new AppException('SPARK_CODE_NOT_FOUND', '链接中无法提取 spark 报告 ID');
        }

        if (preg_match(self::CODE_PATTERN, $path, $matches) !== 1) {
            throw new AppException('INVALID_SPARK_URL', 'spark 报告路径格式无效');
        }

        $code = $matches[1];

        return [
            'code' => $code,
            'normalizedUrl' => 'https://' . self::ALLOWED_HOST . '/' . $code,
            'rawMetadataUrl' => 'https://' . self::ALLOWED_HOST . '/' . $code . '?raw=1',
            'fullDataUrl' => 'https://' . self::ALLOWED_HOST . '/' . $code . '?raw=1&full=true',
        ];
    }

    public static function validateCode(string $code): string
    {
        $trimmed = trim($code);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9_-]+$/', $trimmed) !== 1) {
            throw new AppException('SPARK_CODE_NOT_FOUND', '无效的 spark 报告 ID');
        }

        return $trimmed;
    }
}
