<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\JsonHelper;
use Throwable;

final class Response
{
    private int $statusCode;
    /** @var array<string, string> */
    private array $headers;
    /** @var list<array<string, mixed>> */
    private array $cookies = [];
    private string $body;
    private bool $streamed;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $body = '',
        int $statusCode = 200,
        array $headers = [],
        bool $streamed = false
    ) {
        $this->body = $body;
        $this->statusCode = $statusCode;
        $this->headers = $headers;
        $this->streamed = $streamed;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $headers['Content-Type'] = 'application/json; charset=utf-8';
        return new self(JsonHelper::encode($data), $status, $headers);
    }

    public static function success(mixed $data = null, int $status = 200): self
    {
        return self::json([
            'success' => true,
            'data' => $data,
        ], $status);
    }

    public static function error(
        string $code,
        string $message,
        int $status = 500,
        ?string $requestId = null,
        mixed $detail = null
    ): self {
        $error = [
            'code' => $code,
            'message' => $message,
            'requestId' => $requestId,
        ];
        if ($detail !== null) {
            $error['detail'] = $detail;
        }

        return self::json([
            'success' => false,
            'error' => $error,
        ], $status);
    }

    public static function fromException(Throwable $e, ?string $requestId = null, bool $debug = false): self
    {
        if ($e instanceof AppException) {
            return self::error(
                $e->errorCode,
                $e->getMessage(),
                $e->httpStatus,
                $requestId ?? $e->requestId,
                $e->detail
            );
        }

        $detail = $debug ? [
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ] : null;

        return self::error('INTERNAL_ERROR', '服务器内部错误', 500, $requestId, $detail);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        $headers['Content-Type'] = 'text/html; charset=utf-8';
        return new self($html, $status, $headers);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        return new self('', $status, ['Location' => $url]);
    }

    public static function streamed(): self
    {
        return new self('', 200, [], true);
    }

    public function status(int $code): self
    {
        $this->statusCode = $code;
        return $this;
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function withCookie(
        string $name,
        string $value,
        int $expires = 0,
        string $path = '/',
        bool $httpOnly = true,
        bool $secure = false,
        string $sameSite = 'Lax'
    ): self {
        $this->cookies[] = [
            'name' => $name,
            'value' => $value,
            'expires' => $expires,
            'path' => $path,
            'httponly' => $httpOnly,
            'secure' => $secure,
            'samesite' => $sameSite,
        ];
        return $this;
    }

    public function withoutCookie(string $name, string $path = '/', bool $httpOnly = true, bool $secure = false): self
    {
        return $this->withCookie($name, '', time() - 3600, $path, $httpOnly, $secure, 'Lax');
    }

    public function getStatus(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function isStreamed(): bool
    {
        return $this->streamed;
    }

    public function send(): void
    {
        if ($this->streamed) {
            return;
        }

        if (!headers_sent()) {
            http_response_code($this->statusCode);
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}", true);
            }
            foreach ($this->cookies as $cookie) {
                setcookie((string) $cookie['name'], (string) $cookie['value'], [
                    'expires' => (int) $cookie['expires'],
                    'path' => (string) $cookie['path'],
                    'secure' => (bool) $cookie['secure'],
                    'httponly' => (bool) $cookie['httponly'],
                    'samesite' => (string) $cookie['samesite'],
                ]);
            }
        }

        echo $this->body;
    }
}
