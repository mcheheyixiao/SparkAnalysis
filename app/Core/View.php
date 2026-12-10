<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class View
{
    private string $viewsDir;
    private ?string $layout = null;
    /** @var array<string, string> */
    private array $sections = [];
    private ?string $activeSection = null;

    public function __construct(?string $viewsDir = null)
    {
        $this->viewsDir = rtrim($viewsDir ?? (dirname(__DIR__, 2) . '/resources/views'), '/\\');
    }

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function asset(string $path): string
    {
        $cleanPath = '/' . ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($cleanPath === '/' || str_contains($cleanPath, '..')) {
            return $cleanPath;
        }

        $diskPath = dirname(__DIR__, 2) . '/public' . $cleanPath;
        if (is_file($diskPath)) {
            $mtime = @filemtime($diskPath);
            if (is_int($mtime) && $mtime > 0) {
                $sep = str_contains($cleanPath, '?') ? '&' : '?';
                return $cleanPath . $sep . 'v=' . $mtime;
            }
        }

        return $cleanPath;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = null): string
    {
        $this->layout = $layout;
        $this->sections = [];
        $this->activeSection = null;

        $content = $this->renderFile($template, $data);

        if ($this->layout !== null) {
            $layoutName = $this->layout;
            $this->layout = null;
            $layoutData = array_merge($data, ['content' => $content]);
            return $this->renderFile($layoutName, $layoutData);
        }

        return $content;
    }

    public function extend(string $layout): void
    {
        $this->layout = $layout;
    }

    public function section(string $name): void
    {
        $this->activeSection = $name;
        ob_start();
    }

    public function endSection(): void
    {
        if ($this->activeSection === null) {
            throw new RuntimeException('没有活动的模板 section');
        }
        $this->sections[$this->activeSection] = (string) ob_get_clean();
        $this->activeSection = null;
    }

    public function yield(string $name, string $default = ''): string
    {
        return $this->sections[$name] ?? $default;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function partial(string $template, array $data = []): string
    {
        return $this->renderFile($template, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFile(string $template, array $data): string
    {
        $clean = str_replace('\\', '/', ltrim($template, '/'));
        if ($clean === '' || str_contains($clean, '..')) {
            throw new RuntimeException("非法的模板路径: {$template}");
        }

        if (!str_ends_with($clean, '.php')) {
            $clean .= '.php';
        }

        $filePath = $this->viewsDir . '/' . $clean;
        if (!is_file($filePath)) {
            throw new RuntimeException("模板文件不存在: {$filePath}");
        }

        $view = $this;
        $e = static fn (mixed $v): string => self::e($v);
        $asset = static fn (string $path): string => self::asset($path);

        ob_start();
        try {
            (static function (string $__path, array $__data, View $view, callable $e, callable $asset): void {
                extract($__data, EXTR_SKIP);
                require $__path;
            })($filePath, $data, $view, $e, $asset);
            return (string) ob_get_clean();
        } catch (\Throwable $ex) {
            ob_end_clean();
            throw $ex;
        }
    }
}
