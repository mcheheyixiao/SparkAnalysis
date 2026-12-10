<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\IpHelper;
use App\Support\Uuid;

final class Request
{
    private readonly string $method;
    private readonly string $path;
    /** @var array<string, mixed> */
    private readonly array $query;
    /** @var array<string, string> */
    private readonly array $headers;
    /** @var array<string, string> */
    private readonly array $cookies;
    private readonly string $rawBody;
    private readonly string $remoteAddr;
    /** @var array<string, string> */
    private array $params = [];
    /** @var array<string, mixed> */
    private array $attributes = [];
    /** @var array<string, mixed>|null */
    private ?array $parsedJson = null;
    private ?string $resolvedRequestId = null;

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        string $method,
        string $path,
        array $query = [],
        array $headers = [],
        string $rawBody = '',
        array $cookies = [],
        string $remoteAddr = '127.0.0.1',
        array $attributes = []
    ) {
        $this->method = strtoupper(trim($method));
        $normalizedPath = parse_url($path, PHP_URL_PATH);
        $this->path = '/' . ltrim(is_string($normalizedPath) ? $normalizedPath : '/', '/');
        $this->query = $query;

        $lowerHeaders = [];
        foreach ($headers as $k => $v) {
            if (is_string($k) && (is_string($v) || is_numeric($v))) {
                $lowerHeaders[strtolower($k)] = (string) $v;
            }
        }
        $this->headers = $lowerHeaders;

        $cleanCookies = [];
        foreach ($cookies as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $cleanCookies[$k] = $v;
            }
        }
        $this->cookies = $cleanCookies;
        $this->rawBody = $rawBody;
        $this->remoteAddr = $remoteAddr !== '' ? $remoteAddr : '127.0.0.1';
        $this->attributes = $attributes;
    }

    public static function fromGlobals(): self
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = $value;
            }
        }

        if (!isset($headers['authorization'])) {
            $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if (is_string($auth) && $auth !== '') {
                $headers['authorization'] = $auth;
            }
        }

        $rawBody = file_get_contents('php://input');

        return new self(
            $method,
            $uri,
            $_GET,
            $headers,
            is_string($rawBody) ? $rawBody : '',
            $_COOKIE,
            $remoteAddr
        );
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->query;
        }
        return $this->query[$key] ?? $default;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->cookies[$name] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /**
     * @return array<string, mixed>
     */
    public function json(int $maxBytes = 1048576): array
    {
        if (strlen($this->rawBody) > $maxBytes) {
            throw new AppException('PAYLOAD_TOO_LARGE', '请求体超过大小限制', $this->requestId());
        }

        if ($this->parsedJson !== null) {
            return $this->parsedJson;
        }

        $trimmed = trim($this->rawBody);
        if ($trimmed === '') {
            $this->parsedJson = [];
            return $this->parsedJson;
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new AppException('VALIDATION_ERROR', '无效的 JSON 请求体', $this->requestId());
        }

        $this->parsedJson = $decoded;
        return $this->parsedJson;
    }

    public function clientIp(): string
    {
        return IpHelper::resolveClientIp($this->remoteAddr, $this->headers);
    }

    public function requestId(): string
    {
        if ($this->resolvedRequestId !== null) {
            return $this->resolvedRequestId;
        }

        $headerId = trim((string) ($this->header('x-request-id') ?? ''));
        if ($headerId !== '' && strlen($headerId) <= 64 && preg_match('/^[A-Za-z0-9_.\-]+$/', $headerId) === 1) {
            $this->resolvedRequestId = $headerId;
        } else {
            $this->resolvedRequestId = Uuid::v4();
        }

        return $this->resolvedRequestId;
    }

    /**
     * @param array<string, string> $params
     */
    public function setParams(array $params): void
    {
        $this->params = $params;
    }

    public function param(string $key, ?string $default = null): ?string
    {
        return $this->params[$key] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    public function params(): array
    {
        return $this->params;
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function wantsJson(): bool
    {
        if (str_starts_with($this->path, '/api/')) {
            return true;
        }
        $accept = $this->header('accept', '') ?? '';
        return str_contains(strtolower($accept), 'application/json');
    }
}
