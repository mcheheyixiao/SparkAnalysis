<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\Uuid;

final class Validator
{
    /**
     * 校验白名单字段（存在未知键时立即抛出指定错误码）。
     *
     * @param array<string, mixed> $input
     * @param list<string> $allowedKeys
     */
    public static function assertAllowedKeys(
        array $input,
        array $allowedKeys,
        string $errorCode = 'VALIDATION_ERROR'
    ): void {
        $unknown = array_diff(array_keys($input), $allowedKeys);
        if ($unknown !== []) {
            throw new AppException($errorCode, '未知的配置或参数键: ' . implode(', ', $unknown));
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $rules
     * @return array<string, mixed>
     */
    public static function validate(array $data, array $rules, string $errorCode = 'VALIDATION_ERROR'): array
    {
        $validated = [];

        foreach ($rules as $field => $fieldRules) {
            $exists = array_key_exists($field, $data);
            $value = $data[$field] ?? null;

            $isRequired = in_array('required', $fieldRules, true);
            if ($isRequired && (!$exists || $value === null || $value === '')) {
                throw new AppException($errorCode, "字段 {$field} 不能为空");
            }

            if (!$exists || $value === null) {
                continue;
            }

            foreach ($fieldRules as $rule) {
                if ($rule === 'required') {
                    continue;
                }
                self::applyRule($field, $value, $rule, $errorCode);
            }

            $validated[$field] = $value;
        }

        return $validated;
    }

    private static function applyRule(string $field, mixed $value, string $rule, string $errorCode): void
    {
        if ($rule === 'string') {
            if (!is_string($value)) {
                throw new AppException($errorCode, "字段 {$field} 必须为字符串");
            }
            return;
        }

        if ($rule === 'int') {
            if (!is_int($value)) {
                throw new AppException($errorCode, "字段 {$field} 必须为整数");
            }
            return;
        }

        if ($rule === 'number') {
            if (!is_int($value) && !is_float($value)) {
                throw new AppException($errorCode, "字段 {$field} 必须为数字");
            }
            return;
        }

        if ($rule === 'bool') {
            if (!is_bool($value)) {
                throw new AppException($errorCode, "字段 {$field} 必须为布尔值");
            }
            return;
        }

        if ($rule === 'uuid') {
            if (!is_string($value) || !Uuid::isValid($value)) {
                throw new AppException($errorCode, "字段 {$field} 必须为有效的 UUID");
            }
            return;
        }

        if ($rule === 'url') {
            if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
                throw new AppException($errorCode, "字段 {$field} 必须为有效的 URL");
            }
            return;
        }

        if (str_starts_with($rule, 'min:')) {
            $min = (float) substr($rule, 4);
            if (is_string($value) && mb_strlen($value) < (int) $min) {
                throw new AppException($errorCode, "字段 {$field} 长度不能小于 " . (int) $min);
            }
            if ((is_int($value) || is_float($value)) && $value < $min) {
                throw new AppException($errorCode, "字段 {$field} 不能小于 {$min}");
            }
            return;
        }

        if (str_starts_with($rule, 'max:')) {
            $max = (float) substr($rule, 4);
            if (is_string($value) && mb_strlen($value) > (int) $max) {
                throw new AppException($errorCode, "字段 {$field} 长度不能超过 " . (int) $max);
            }
            if ((is_int($value) || is_float($value)) && $value > $max) {
                throw new AppException($errorCode, "字段 {$field} 不能大于 {$max}");
            }
            return;
        }

        if (str_starts_with($rule, 'in:')) {
            $allowed = explode(',', substr($rule, 3));
            if (!in_array((string) $value, $allowed, true)) {
                throw new AppException($errorCode, "字段 {$field} 取值无效");
            }
            return;
        }

        if (str_starts_with($rule, 'regex:')) {
            $pattern = substr($rule, 6);
            if (!is_string($value) || preg_match($pattern, $value) !== 1) {
                throw new AppException($errorCode, "字段 {$field} 格式不符合要求");
            }
        }
    }
}
