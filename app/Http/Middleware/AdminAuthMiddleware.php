<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\AppException;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

final class AdminAuthMiddleware
{
    public const COOKIE_NAME = 'spark_admin_token';

    private ?Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db;
    }

    public function handle(Request $request, callable $next): Response
    {
        [$token, $source] = $this->extractToken($request);
        if ($token === null || $token === '') {
            throw new AppException('UNAUTHORIZED', '请先登录', $request->requestId());
        }

        $payload = Crypto::verifyJwt($token);
        $userId = (string) ($payload['sub'] ?? '');
        if ($userId === '') {
            throw new AppException('UNAUTHORIZED', '登录凭证无效', $request->requestId());
        }

        $db = $this->db ??= Database::getInstance();
        $user = $db->fetchOne(
            'SELECT id, username, role, enabled FROM admin_users WHERE id = ? LIMIT 1',
            [$userId]
        );

        if ($user === null) {
            throw new AppException('UNAUTHORIZED', '用户不存在', $request->requestId());
        }

        if ((int) $user['enabled'] !== 1) {
            throw new AppException('ACCOUNT_DISABLED', '账号已被禁用', $request->requestId());
        }

        $request->setAttribute('authSource', $source);
        $request->setAttribute('adminUser', [
            'id' => (string) $user['id'],
            'sub' => (string) $user['id'],
            'username' => (string) $user['username'],
            'role' => (string) $user['role'],
        ]);

        return $next($request);
    }

    /**
     * @return array{0: ?string, 1: 'bearer'|'cookie'|null}
     */
    private function extractToken(Request $request): array
    {
        $authHeader = $request->header('authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m) === 1) {
            return [trim($m[1]), 'bearer'];
        }

        $cookieToken = $request->cookie(self::COOKIE_NAME);
        if ($cookieToken !== null && $cookieToken !== '') {
            return [$cookieToken, 'cookie'];
        }

        return [null, null];
    }
}
