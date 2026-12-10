<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;
use Throwable;

final class AppException extends RuntimeException
{
    public const STATUS_MAP = [
        'INVALID_SPARK_URL' => 400,
        'SPARK_CODE_NOT_FOUND' => 400,
        'PAYLOAD_TOO_LARGE' => 413,
        'RATE_LIMIT_EXCEEDED' => 429,
        'REPORT_NOT_FOUND' => 404,
        'INVALID_REPORT_QUERY' => 400,
        'INVALID_CREDENTIALS' => 401,
        'INVALID_CURRENT_PASSWORD' => 400,
        'INVALID_PASSWORD_INPUT' => 400,
        'PASSWORD_UNCHANGED' => 400,
        'ACCOUNT_DISABLED' => 403,
        'UNAUTHORIZED' => 401,
        'FORBIDDEN' => 403,
        'CSRF_INVALID' => 403,
        'INVALID_SETTINGS_KEY' => 400,
        'INVALID_SETTINGS_INPUT' => 400,
        'INVALID_ADMIN_INPUT' => 400,
        'INVALID_PROMPT_INPUT' => 400,
        'VALIDATION_ERROR' => 400,
        'NOT_FOUND' => 404,
        'METHOD_NOT_ALLOWED' => 405,
        'AI_NOT_CONFIGURED' => 500,
        'SPARK_FETCH_TIMEOUT' => 502,
        'SPARK_REPORT_NOT_FOUND' => 502,
        'SPARK_RESPONSE_TOO_LARGE' => 502,
        'SPARK_RESPONSE_INVALID' => 502,
        'SPARK_REMOTE_ERROR' => 502,
        'AI_TIMEOUT' => 502,
        'AI_ERROR' => 502,
        'INTERNAL_ERROR' => 500,
    ];

    public readonly string $errorCode;
    public readonly int $httpStatus;
    public readonly ?string $requestId;
    public readonly mixed $detail;

    public function __construct(
        string $errorCode,
        string $message,
        ?string $requestId = null,
        mixed $detail = null,
        ?int $httpStatus = null,
        ?Throwable $previous = null
    ) {
        $resolvedStatus = $httpStatus ?? (self::STATUS_MAP[$errorCode] ?? 500);
        parent::__construct($message, $resolvedStatus, $previous);
        $this->errorCode = $errorCode;
        $this->httpStatus = $resolvedStatus;
        $this->requestId = $requestId;
        $this->detail = $detail;
    }

    public static function httpStatusFor(string $errorCode): int
    {
        return self::STATUS_MAP[$errorCode] ?? 500;
    }
}
