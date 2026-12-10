<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Env;

final class IpHelper
{
    /**
     * @param array<string, string> $headers 小写键名请求头
     * @param list<string>|null $trustedProxies
     */
    public static function resolveClientIp(string $remoteAddr, array $headers = [], ?array $trustedProxies = null): string
    {
        $proxies = $trustedProxies ?? self::trustedProxiesFromEnv();
        $remote = trim($remoteAddr) !== '' ? trim($remoteAddr) : '127.0.0.1';

        if (!self::isTrustedProxy($remote, $proxies)) {
            return $remote;
        }

        $xff = $headers['x-forwarded-for'] ?? '';
        if ($xff !== '') {
            $parts = array_map('trim', explode(',', $xff));
            foreach ($parts as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    return $candidate;
                }
            }
        }

        $xri = trim($headers['x-real-ip'] ?? '');
        if ($xri !== '' && filter_var($xri, FILTER_VALIDATE_IP) !== false) {
            return $xri;
        }

        return $remote;
    }

    public static function maskIp(string $ip): string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);
            $parts[3] = '*';
            return implode('.', $parts);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $parts = explode(':', $ip);
            $keep = array_slice($parts, 0, 3);
            return implode(':', $keep) . ':*:*';
        }

        return '***';
    }

    /**
     * @return list<string>
     */
    public static function trustedProxiesFromEnv(): array
    {
        $raw = Env::get('TRUSTED_PROXIES', '');
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $items = array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== '');
        return array_values($items);
    }

    /**
     * @param list<string> $proxies
     */
    private static function isTrustedProxy(string $ip, array $proxies): bool
    {
        if ($proxies === []) {
            return false;
        }

        foreach ($proxies as $proxy) {
            if ($proxy === '*' || $proxy === $ip) {
                return true;
            }
            if (str_contains($proxy, '/') && self::ipInCidr($ip, $proxy)) {
                return true;
            }
        }

        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $prefixRaw] = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }

        $prefix = (int) $prefixRaw;
        $maxBits = strlen($ipBin) * 8;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }

        $bytes = intdiv($prefix, 8);
        $bits = $prefix % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }

        if ($bits > 0) {
            $mask = (0xFF << (8 - $bits)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
