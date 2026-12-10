<?php

declare(strict_types=1);

namespace App\Core;

final class Autoload
{
    private static bool $registered = false;
    private static string $baseDir = '';

    public static function register(?string $appDir = null): void
    {
        self::$baseDir = rtrim($appDir ?? dirname(__DIR__), '/\\') . DIRECTORY_SEPARATOR;

        if (self::$registered) {
            return;
        }

        spl_autoload_register(static function (string $class): void {
            $prefix = 'App\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $relative = substr($class, strlen($prefix));
            $file = self::$baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';

            if (is_file($file)) {
                require_once $file;
            }
        });

        self::$registered = true;
    }
}

Autoload::register();
