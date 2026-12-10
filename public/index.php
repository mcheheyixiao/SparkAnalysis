<?php

declare(strict_types=1);

if (php_sapi_name() === 'cli-server') {
    $urlPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (is_string($urlPath) && $urlPath !== '/') {
        $realPublic = realpath(__DIR__);
        $realTarget = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($urlPath, '/'));
        if (
            $realPublic !== false
            && $realTarget !== false
            && $realTarget !== __FILE__
            && str_starts_with($realTarget, $realPublic . DIRECTORY_SEPARATOR)
            && is_file($realTarget)
        ) {
            return false;
        }
    }
}

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/app/Core/Autoload.php';

use App\Core\AppException;
use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\View;
use App\Http\Controllers\AdminApiController;
use App\Http\Controllers\AdminPageController;
use App\Http\Controllers\PublicApiController;
use App\Http\Controllers\PublicPageController;
use App\Http\Middleware\AdminAuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Services\Admin\LogService;

Env::load(BASE_PATH . '/.env');

$request = Request::fromGlobals();
$requestId = $request->requestId();
$router = new Router();

$publicApiInstance = null;
$publicApi = static function () use (&$publicApiInstance): PublicApiController {
    return $publicApiInstance ??= new PublicApiController();
};

$adminApiInstance = null;
$adminApi = static function () use (&$adminApiInstance): AdminApiController {
    return $adminApiInstance ??= new AdminApiController();
};

$publicPage = new PublicPageController();
$adminPage = new AdminPageController();

$adminAuth = static fn (Request $req, callable $next): Response => (new AdminAuthMiddleware())->handle($req, $next);
$csrfCheck = static fn (Request $req, callable $next): Response => (new CsrfMiddleware())->handle($req, $next);

// 基础健康检查
$router->get('/api/health', static function (): Response {
    return Response::success([
        'status' => 'ok',
        'php' => PHP_VERSION,
        'timestamp' => gmdate('c'),
    ]);
});

// 公开 API 路由
$router->group('/api/public', static function (Router $r) use ($publicApi): void {
    $r->post('/analyze', static fn (Request $req): Response => $publicApi()->analyze($req));
    $r->get('/reports/compare', static fn (Request $req): Response => $publicApi()->compare($req));
    $r->get('/reports/:id/stream', static fn (Request $req): Response => $publicApi()->stream($req));
    $r->get('/reports/:id/status', static fn (Request $req): Response => $publicApi()->status($req));
    $r->get('/reports/:id/markdown', static fn (Request $req): Response => $publicApi()->markdown($req));
    $r->get('/reports/:id', static fn (Request $req): Response => $publicApi()->detail($req));
});

// 后台登录（免鉴权与 CSRF，受登录限流保护）
$router->post('/api/admin/auth/login', static fn (Request $req): Response => $adminApi()->login($req));

// 受 AdminAuthMiddleware + CsrfMiddleware 保护的后台 API
$router->group('/api/admin', static function (Router $r) use ($adminApi): void {
    $r->post('/auth/logout', static fn (Request $req): Response => $adminApi()->logout($req));
    $r->get('/auth/me', static fn (Request $req): Response => $adminApi()->me($req));
    $r->put('/auth/password', static fn (Request $req): Response => $adminApi()->changePassword($req));

    $r->get('/dashboard', static fn (Request $req): Response => $adminApi()->dashboard($req));

    $r->get('/reports', static fn (Request $req): Response => $adminApi()->listReports($req));
    $r->post('/reports/cleanup', static fn (Request $req): Response => $adminApi()->cleanupReports($req));
    $r->get('/reports/:id', static fn (Request $req): Response => $adminApi()->getReport($req));
    $r->delete('/reports/:id', static fn (Request $req): Response => $adminApi()->deleteReport($req));

    $r->get('/settings/ai', static fn (Request $req): Response => $adminApi()->getAiSettings($req));
    $r->put('/settings/ai', static fn (Request $req): Response => $adminApi()->updateAiSettings($req));
    $r->post('/settings/ai/test', static fn (Request $req): Response => $adminApi()->testAiSettings($req));

    $r->get('/settings/system', static fn (Request $req): Response => $adminApi()->getSystemSettings($req));
    $r->put('/settings/system', static fn (Request $req): Response => $adminApi()->updateSystemSettings($req));

    $r->get('/prompts', static fn (Request $req): Response => $adminApi()->listPrompts($req));
    $r->post('/prompts', static fn (Request $req): Response => $adminApi()->createPrompt($req));
    $r->get('/prompts/:id', static fn (Request $req): Response => $adminApi()->getPrompt($req));
    $r->put('/prompts/:id', static fn (Request $req): Response => $adminApi()->updatePrompt($req));
    $r->delete('/prompts/:id', static fn (Request $req): Response => $adminApi()->deletePrompt($req));
    $r->post('/prompts/:id/set-default', static fn (Request $req): Response => $adminApi()->setDefaultPrompt($req));

    $r->get('/logs', static fn (Request $req): Response => $adminApi()->listLogs($req));
    $r->get('/audit-logs', static fn (Request $req): Response => $adminApi()->listAuditLogs($req));
}, [$adminAuth, $csrfCheck]);

// 公开页面路由
$router->get('/', static fn (Request $req): Response => $publicPage->home($req));
$router->get('/analyze/:id', static fn (Request $req): Response => $publicPage->analyze($req));
$router->get('/report/:id', static fn (Request $req): Response => $publicPage->report($req));
$router->get('/compare', static fn (Request $req): Response => $publicPage->compare($req));

// 后台页面路由
$router->get('/admin/login', static fn (Request $req): Response => $adminPage->login($req));
$router->get('/admin', static fn (Request $req): Response => $adminPage->dashboard($req));
$router->get('/admin/reports', static fn (Request $req): Response => $adminPage->reports($req));
$router->get('/admin/reports/:id', static fn (Request $req): Response => $adminPage->reportDetail($req));
$router->get('/admin/ai', static fn (Request $req): Response => $adminPage->ai($req));
$router->get('/admin/settings', static fn (Request $req): Response => $adminPage->settings($req));
$router->get('/admin/prompts', static fn (Request $req): Response => $adminPage->prompts($req));
$router->get('/admin/logs', static fn (Request $req): Response => $adminPage->logs($req));
$router->get('/admin/password', static fn (Request $req): Response => $adminPage->password($req));

$debug = Env::getBool('APP_DEBUG', false)
    || strtolower((string) Env::getFirst(['APP_ENV', 'NODE_ENV'], 'production')) === 'development';

try {
    $response = $router->dispatch($request);
} catch (AppException $e) {
    if ($request->wantsJson()) {
        $response = Response::fromException($e, $requestId, $debug);
    } else {
        try {
            $html = (new View())->render('public/404', [
                'title' => $e->httpStatus === 404 ? '页面不存在' : '请求错误',
                'statusCode' => $e->httpStatus,
                'errorCode' => $e->errorCode,
                'message' => $e->getMessage(),
                'activeNav' => '',
            ]);
            $response = Response::html($html, $e->httpStatus);
        } catch (Throwable) {
            $response = Response::html(
                sprintf(
                    '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>%d %s</title></head><body style="font-family:system-ui,sans-serif;max-width:640px;margin:3rem auto;padding:0 1rem;"><h1>%d</h1><p>%s</p><p><a href="/">返回首页</a></p></body></html>',
                    $e->httpStatus,
                    View::e($e->errorCode),
                    $e->httpStatus,
                    View::e($e->getMessage())
                ),
                $e->httpStatus
            );
        }
    }
} catch (Throwable $e) {
    try {
        (new LogService())->write('error', 'http', 'Unhandled exception: ' . $e->getMessage(), [
            'requestId' => $requestId,
            'path' => $request->path(),
            'method' => $request->method(),
            'exception' => $e::class,
        ]);
    } catch (Throwable) {
        // 避免数据库不可用时二次异常掩盖响应
    }
    $response = Response::fromException($e, $requestId, $debug);
}

$response->header('X-Request-Id', $requestId)->send();
