<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\JsonHelper;
use RuntimeException;

final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 16;
    private const TAG_LENGTH = 16;

    public static function encryptApiKey(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }

        $key = self::encryptionKey();
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('API Key 加密失败');
        }

        // 与原 Node crypto.ts 格式保持完全兼容：iv:authTag:ciphertext（均为 base64）
        return base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ciphertext);
    }

    public static function decryptApiKey(string $encrypted): string
    {
        if ($encrypted === '') {
            return '';
        }

        $parts = explode(':', $encrypted);
        if (count($parts) !== 3) {
            throw new RuntimeException('加密格式无效');
        }

        $iv = base64_decode($parts[0], true);
        $tag = base64_decode($parts[1], true);
        $ciphertext = base64_decode($parts[2], true);

        if ($iv === false || $tag === false || $ciphertext === false) {
            throw new RuntimeException('加密载荷解码失败');
        }
        if (strlen($iv) !== self::IV_LENGTH || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('IV 或认证标签长度无效');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            self::encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            throw new RuntimeException('API Key 解密失败');
        }

        return $plaintext;
    }

    public static function maskApiKey(string $encrypted): string
    {
        if ($encrypted === '') {
            return '';
        }

        try {
            $decrypted = self::decryptApiKey($encrypted);
            if (strlen($decrypted) <= 8) {
                return '****';
            }
            return substr($decrypted, 0, 3) . '****' . substr($decrypted, -4);
        } catch (\Throwable) {
            return '****';
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function signJwt(array $payload, int|string|null $expiresIn = null): string
    {
        $secret = self::jwtSecret();
        $now = time();
        $ttl = self::parseTtlSeconds($expiresIn ?? Env::getFirst(['APP_JWT_EXPIRES_IN', 'JWT_EXPIRES_IN'], '7d'));

        $claims = $payload;
        $claims['iat'] = $claims['iat'] ?? $now;
        $claims['exp'] = $claims['exp'] ?? ($now + $ttl);

        $headerB64 = self::base64UrlEncode(JsonHelper::encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payloadB64 = self::base64UrlEncode(JsonHelper::encode($claims));
        $signingInput = "{$headerB64}.{$payloadB64}";
        $signature = hash_hmac('sha256', $signingInput, $secret, true);

        return $signingInput . '.' . self::base64UrlEncode($signature);
    }

    /**
     * @return array<string, mixed>
     */
    public static function verifyJwt(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            throw new AppException('UNAUTHORIZED', '登录凭证无效');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $headerJson = self::base64UrlDecode($headerB64);
        $payloadJson = self::base64UrlDecode($payloadB64);
        $signature = self::base64UrlDecode($sigB64);

        if ($headerJson === null || $payloadJson === null || $signature === null) {
            throw new AppException('UNAUTHORIZED', '登录凭证格式无效');
        }

        $header = JsonHelper::decode($headerJson);
        $payload = JsonHelper::decode($payloadJson);
        if (!is_array($header) || !is_array($payload) || ($header['alg'] ?? '') !== 'HS256') {
            throw new AppException('UNAUTHORIZED', '登录凭证算法无效');
        }

        $expectedSig = hash_hmac('sha256', "{$headerB64}.{$payloadB64}", self::jwtSecret(), true);
        if (!hash_equals($expectedSig, $signature)) {
            throw new AppException('UNAUTHORIZED', '登录凭证签名校验失败');
        }

        $exp = $payload['exp'] ?? null;
        if (!is_int($exp) && !is_float($exp)) {
            throw new AppException('UNAUTHORIZED', '登录凭证缺少过期时间');
        }
        if ((int) $exp < time()) {
            throw new AppException('UNAUTHORIZED', '登录已过期，请重新登录');
        }

        return $payload;
    }

    public static function hashPassword(string $password): string
    {
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        if ($hash === '') {
            throw new RuntimeException('密码哈希生成失败');
        }
        return $hash;
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        if ($password === '' || $hash === '') {
            return false;
        }
        return password_verify($password, $hash);
    }

    public static function hashIp(string $ip): string
    {
        $salt = Env::get('IP_HASH_SALT', '');
        return hash('sha256', $ip . ($salt ?? ''));
    }

    public static function generateCsrfToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function verifyCsrfToken(?string $cookieToken, ?string $submittedToken): bool
    {
        if ($cookieToken === null || $submittedToken === null || $cookieToken === '' || $submittedToken === '') {
            return false;
        }
        return hash_equals($cookieToken, $submittedToken);
    }

    private static function encryptionKey(): string
    {
        $raw = Env::getFirst(['APP_ENCRYPTION_KEY', 'ENCRYPTION_KEY']);
        if ($raw === null || $raw === '') {
            throw new RuntimeException('缺少 APP_ENCRYPTION_KEY / ENCRYPTION_KEY');
        }

        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('加密密钥解码后必须为 32 字节');
        }

        return $key;
    }

    private static function jwtSecret(): string
    {
        $secret = Env::getFirst(['APP_JWT_SECRET', 'JWT_SECRET']);
        if ($secret === null || strlen($secret) < 32) {
            throw new RuntimeException('APP_JWT_SECRET / JWT_SECRET 至少需要 32 个字符');
        }
        return $secret;
    }

    private static function parseTtlSeconds(int|string|null $value): int
    {
        if (is_int($value)) {
            return max(1, $value);
        }

        $raw = trim((string) ($value ?? '7d'));
        if (preg_match('/^(\d+)([smhd]?)$/i', $raw, $m) !== 1) {
            return 604800;
        }

        $num = (int) $m[1];
        return match (strtolower($m[2])) {
            's', '' => max(1, $num),
            'm' => max(1, $num * 60),
            'h' => max(1, $num * 3600),
            'd' => max(1, $num * 86400),
        };
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): ?string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder > 0) {
            $encoded .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
