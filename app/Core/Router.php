<?php

declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: callable, middlewares: list<callable|object>}> */
    private array $routes = [];
    /** @var list<callable|object> */
    private array $globalMiddlewares = [];
    /** @var list<string> */
    private array $groupPrefixes = [];
    /** @var list<list<callable|object>> */
    private array $groupMiddlewares = [];

    public function use(callable|object $middleware): self
    {
        $this->globalMiddlewares[] = $middleware;
        return $this;
    }

    /**
     * @param list<callable|object> $middlewares
     */
    public function get(string $path, callable $handler, array $middlewares = []): self
    {
        return $this->addRoute('GET', $path, $handler, $middlewares);
    }

    /**
     * @param list<callable|object> $middlewares
     */
    public function post(string $path, callable $handler, array $middlewares = []): self
    {
        return $this->addRoute('POST', $path, $handler, $middlewares);
    }

    /**
     * @param list<callable|object> $middlewares
     */
    public function put(string $path, callable $handler, array $middlewares = []): self
    {
        return $this->addRoute('PUT', $path, $handler, $middlewares);
    }

    /**
     * @param list<callable|object> $middlewares
     */
    public function delete(string $path, callable $handler, array $middlewares = []): self
    {
        return $this->addRoute('DELETE', $path, $handler, $middlewares);
    }

    /**
     * @param list<callable|object> $middlewares
     */
    public function group(string $prefix, callable $callback, array $middlewares = []): self
    {
        $this->groupPrefixes[] = trim($prefix, '/');
        $this->groupMiddlewares[] = $middlewares;

        try {
            $callback($this);
        } finally {
            array_pop($this->groupPrefixes);
            array_pop($this->groupMiddlewares);
        }

        return $this;
    }

    /**
     * @param list<callable|object> $middlewares
     */
    public function addRoute(string $method, string $path, callable $handler, array $middlewares = []): self
    {
        $prefixParts = array_filter($this->groupPrefixes, static fn (string $p): bool => $p !== '');
        $trimmedPath = trim($path, '/');
        $fullParts = $prefixParts;
        if ($trimmedPath !== '') {
            $fullParts[] = $trimmedPath;
        }
        $fullPath = '/' . implode('/', $fullParts);

        $mergedMiddlewares = [];
        foreach ($this->groupMiddlewares as $gm) {
            foreach ($gm as $m) {
                $mergedMiddlewares[] = $m;
            }
        }
        foreach ($middlewares as $m) {
            $mergedMiddlewares[] = $m;
        }

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $fullPath,
            'regex' => $this->compilePattern($fullPath),
            'handler' => $handler,
            'middlewares' => $mergedMiddlewares,
        ];

        return $this;
    }

    public function dispatch(Request $request): Response
    {
        $path = $request->path();
        $method = $request->method();

        $matchedRoute = null;
        $matchedParams = [];
        $pathMatchedOtherMethod = false;

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }

            if ($route['method'] !== $method) {
                $pathMatchedOtherMethod = true;
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = urldecode($value);
                }
            }

            $matchedRoute = $route;
            $matchedParams = $params;
            break;
        }

        if ($matchedRoute === null) {
            if ($pathMatchedOtherMethod) {
                throw new AppException('METHOD_NOT_ALLOWED', '不支持的请求方法', $request->requestId());
            }
            throw new AppException('NOT_FOUND', '请求的资源不存在', $request->requestId());
        }

        $request->setParams($matchedParams);

        $pipeline = array_merge($this->globalMiddlewares, $matchedRoute['middlewares']);
        $handler = $matchedRoute['handler'];

        $next = static function (Request $req) use ($handler): Response {
            $result = $handler($req);
            if ($result instanceof Response) {
                return $result;
            }
            if (is_array($result)) {
                return Response::json($result);
            }
            return Response::html((string) $result);
        };

        for ($i = count($pipeline) - 1; $i >= 0; $i--) {
            $middleware = $pipeline[$i];
            $prevNext = $next;
            $next = static function (Request $req) use ($middleware, $prevNext): Response {
                if (is_object($middleware) && method_exists($middleware, 'handle')) {
                    return $middleware->handle($req, $prevNext);
                }
                return $middleware($req, $prevNext);
            };
        }

        return $next($request);
    }

    private function compilePattern(string $pattern): string
    {
        if ($pattern === '/') {
            return '#^/$#';
        }

        $segments = explode('/', ltrim($pattern, '/'));
        $regexParts = [];
        foreach ($segments as $segment) {
            if (str_starts_with($segment, ':') && strlen($segment) > 1) {
                $name = substr($segment, 1);
                if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) === 1) {
                    $regexParts[] = '(?P<' . $name . '>[^/]+)';
                    continue;
                }
            }
            $regexParts[] = preg_quote($segment, '#');
        }

        return '#^/' . implode('/', $regexParts) . '$#';
    }
}
