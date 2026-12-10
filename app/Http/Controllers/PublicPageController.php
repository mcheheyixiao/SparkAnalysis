<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use RuntimeException;

final class PublicPageController
{
    private View $view;

    public function __construct(?View $view = null)
    {
        $this->view = $view ?? new View();
    }

    public function home(Request $request): Response
    {
        return $this->renderOrFallback('public/home', 'Spark AI Analyzer - 首页', [
            'title' => 'Spark AI Analyzer - Minecraft 服务器性能诊断工作台',
            'activeNav' => 'home',
        ]);
    }

    public function analyze(Request $request): Response
    {
        $id = (string) $request->param('id', '');
        return $this->renderOrFallback('public/analyze', '正在分析 Spark 报告', [
            'title' => '实时分析进度',
            'activeNav' => 'home',
            'reportId' => $id,
        ]);
    }

    public function report(Request $request): Response
    {
        $id = (string) $request->param('id', '');
        return $this->renderOrFallback('public/report', 'Spark 性能诊断报告', [
            'title' => '诊断报告工作台',
            'activeNav' => 'report',
            'reportId' => $id,
        ]);
    }

    public function compare(Request $request): Response
    {
        return $this->renderOrFallback('public/compare', 'Spark 报告复测对比', [
            'title' => '同口径复测对比',
            'activeNav' => 'compare',
            'before' => (string) $request->query('before', ''),
            'after' => (string) $request->query('after', ''),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderOrFallback(string $template, string $title, array $data = []): Response
    {
        try {
            return Response::html($this->view->render($template, $data));
        } catch (RuntimeException) {
            return Response::html($this->buildPlaceholderHtml($title, $template, $data));
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildPlaceholderHtml(string $title, string $template, array $data): string
    {
        $safeTitle = View::e($title);
        $safeTpl = View::e($template);
        $extra = '';
        if (!empty($data['reportId'])) {
            $extra .= '<p>报告 ID：<code>' . View::e($data['reportId']) . '</code></p>';
        }
        return "<!DOCTYPE html><html lang=\"zh-CN\"><head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>{$safeTitle}</title></head>"
            . "<body style=\"font-family:system-ui,sans-serif;max-width:720px;margin:3rem auto;padding:0 1rem;line-height:1.6;\">"
            . "<h1>{$safeTitle}</h1>{$extra}<p>页面路由已就绪，对应视图模板 <code>resources/views/{$safeTpl}.php</code> 将在前端阶段接入。</p>"
            . "<p><a href=\"/\">返回首页</a> · <a href=\"/admin/login\">管理后台</a></p></body></html>";
    }
}
