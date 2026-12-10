<?php

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/app/Core/Autoload.php';

use App\Core\AppException;
use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Services\Admin\LogService;

Env::load(BASE_PATH . '/.env');

$request = Request::fromGlobals();
$requestId = $request->requestId();
$router = new Router();

// 基础健康检查
$router->get('/api/health', static function (): Response {
    return Response::success([
        'status' => 'ok',
        'php' => PHP_VERSION,
        'timestamp' => gmdate('c'),
    ]);
});

// 后续阶段路由挂载点（routes/api.php、routes/web.php）
foreach (['routes/api.php', 'routes/web.php'] as $routeFile) {
    $fullPath = BASE_PATH . '/' . $routeFile;
    if (is_file($fullPath)) {
        $registrar = require $fullPath;
        if (is_callable($registrar)) {
            $registrar($router);
        }
    }
}

$debug = Env::getBool('APP_DEBUG', false)
    || strtolower((string) Env::getFirst(['APP_ENV', 'NODE_ENV'], 'production')) === 'development';

try {
    $response = $router->dispatch($request);
} catch (AppException $e) {
    $response = Response::fromException($e, $requestId, $debug);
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
