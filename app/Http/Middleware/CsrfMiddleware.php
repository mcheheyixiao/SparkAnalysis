<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\AppException;
use App\Core\Crypto;
use App\Core\Request;
use App\Core\Response;

final class CsrfMiddleware
{
    public const COOKIE_NAME = 'spark_csrf_token';
    public const HEADER_NAME = 'x-csrf-token';
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(Request $request, callable $next): Response
    {
        if (!in_array($request->method(), self::WRITE_METHODS, true)) {
            return $next($request);
        }

        // 仅 Cookie 会话写请求需要校验 CSRF Token；纯 Bearer API 请求免校验
        $authSource = $request->attribute('authSource');
        $usesCookie = $authSource === 'cookie'
            || ($authSource === null && $request->cookie(AdminAuthMiddleware::COOKIE_NAME) !== null && $request->header('authorization') === null);

        if (!$usesCookie) {
            return $next($request);
        }

        $cookieToken = $request->cookie(self::COOKIE_NAME);
        $submittedToken = $request->header(self::HEADER_NAME);

        if (($submittedToken === null || $submittedToken === '') && str_contains(strtolower((string) $request->header('content-type', '')), 'application/json')) {
            $body = $request->json();
            if (isset($body['_csrf']) && is_string($body['_csrf'])) {
                $submittedToken = $body['_csrf'];
            }
        }

        if (!Crypto::verifyCsrfToken($cookieToken, $submittedToken)) {
            throw new AppException('CSRF_INVALID', 'CSRF Token 无效或缺失', $request->requestId());
        }

        return $next($request);
    }
}
