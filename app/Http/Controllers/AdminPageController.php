<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use RuntimeException;

final class AdminPageController
{
    private View $view;

    public function __construct(?View $view = null)
    {
        $this->view = $view ?? new View();
    }

    public function login(Request $request): Response
    {
        return $this->renderOrFallback('admin/login', '管理后台登录', [
            'title' => '管理后台登录',
            'activeAdmin' => 'login',
        ]);
    }

    public function dashboard(Request $request): Response
    {
        return $this->renderOrFallback('admin/dashboard', '后台仪表盘', [
            'title' => '后台仪表盘',
            'activeAdmin' => 'dashboard',
        ]);
    }

    public function reports(Request $request): Response
    {
        return $this->renderOrFallback('admin/reports', '报告管理', [
            'title' => '报告管理',
            'activeAdmin' => 'reports',
        ]);
    }

    public function reportDetail(Request $request): Response
    {
        return $this->renderOrFallback('admin/report_detail', '报告详情（后台）', [
            'title' => '报告详情',
            'activeAdmin' => 'reports',
            'reportId' => (string) $request->param('id', ''),
        ]);
    }

    public function ai(Request $request): Response
    {
        return $this->renderOrFallback('admin/ai', 'AI 模型配置', [
            'title' => 'AI 模型配置',
            'activeAdmin' => 'ai',
        ]);
    }

    public function settings(Request $request): Response
    {
        return $this->renderOrFallback('admin/settings', '系统设置', [
            'title' => '系统设置',
            'activeAdmin' => 'settings',
        ]);
    }

    public function prompts(Request $request): Response
    {
        return $this->renderOrFallback('admin/prompts', 'Prompt 模板管理', [
            'title' => 'Prompt 模板管理',
            'activeAdmin' => 'prompts',
        ]);
    }

    public function logs(Request $request): Response
    {
        return $this->renderOrFallback('admin/logs', '系统与审计日志', [
            'title' => '系统与审计日志',
            'activeAdmin' => 'logs',
        ]);
    }

    public function password(Request $request): Response
    {
        return $this->renderOrFallback('admin/password', '修改管理员密码', [
            'title' => '修改管理员密码',
            'activeAdmin' => 'password',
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
            . "<h1>{$safeTitle}</h1>{$extra}<p>后台页面路由已就绪，对应视图模板 <code>resources/views/{$safeTpl}.php</code> 将在前端阶段接入。</p>"
            . "<p><a href=\"/admin\">仪表盘</a> · <a href=\"/\">返回首页</a></p></body></html>";
    }
}
