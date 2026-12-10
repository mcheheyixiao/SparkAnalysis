<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Http\Middleware\AdminAuthMiddleware;
use RuntimeException;
use Throwable;

final class AdminPageController
{
    private View $view;
    private ?Database $db;

    public function __construct(?View $view = null, ?Database $db = null)
    {
        $this->view = $view ?? new View();
        $this->db = $db;
    }

    public function login(Request $request): Response
    {
        if ($this->isAuthenticated($request)) {
            return $this->withNoStore(Response::redirect('/admin', 302));
        }

        return $this->withNoStore($this->renderOrFallback('admin/login', '管理后台登录', [
            'title' => '管理后台登录',
            'activeAdmin' => 'login',
        ]));
    }

    public function dashboard(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/dashboard', '后台仪表盘', [
            'title' => '后台仪表盘',
            'activeAdmin' => 'dashboard',
        ]);
    }

    public function reports(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/reports', '报告管理', [
            'title' => '报告管理',
            'activeAdmin' => 'reports',
        ]);
    }

    public function reportDetail(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/report_detail', '报告详情（后台）', [
            'title' => '报告详情',
            'activeAdmin' => 'reports',
            'reportId' => (string) $request->param('id', ''),
        ]);
    }

    public function ai(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/ai', 'AI 模型配置', [
            'title' => 'AI 模型配置',
            'activeAdmin' => 'ai',
        ]);
    }

    public function settings(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/settings', '系统设置', [
            'title' => '系统设置',
            'activeAdmin' => 'settings',
        ]);
    }

    public function prompts(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/prompts', 'Prompt 模板管理', [
            'title' => 'Prompt 模板管理',
            'activeAdmin' => 'prompts',
        ]);
    }

    public function logs(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/logs', '系统与审计日志', [
            'title' => '系统与审计日志',
            'activeAdmin' => 'logs',
        ]);
    }

    public function password(Request $request): Response
    {
        return $this->renderProtected($request, 'admin/password', '修改管理员密码', [
            'title' => '修改管理员密码',
            'activeAdmin' => 'password',
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderProtected(Request $request, string $template, string $title, array $data = []): Response
    {
        if (!$this->isAuthenticated($request)) {
            return $this->withNoStore(Response::redirect('/admin/login', 302));
        }

        return $this->withNoStore($this->renderOrFallback($template, $title, $data));
    }

    private function isAuthenticated(Request $request): bool
    {
        $token = $request->cookie(AdminAuthMiddleware::COOKIE_NAME);
        if ($token === null || $token === '') {
            return false;
        }

        try {
            $payload = Crypto::verifyJwt($token);
            $userId = (string) ($payload['sub'] ?? '');
            if ($userId === '') {
                return false;
            }

            $db = $this->db ??= Database::getInstance();
            $user = $db->fetchOne(
                'SELECT enabled FROM admin_users WHERE id = ? LIMIT 1',
                [$userId]
            );

            return $user !== null && (int) ($user['enabled'] ?? 0) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private function withNoStore(Response $response): Response
    {
        return $response
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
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
            . "<h1>{$safeTitle}</h1>{$extra}<p>对应视图模板 <code>resources/views/{$safeTpl}.php</code> 未找到。</p>"
            . "<p><a href=\"/admin\">仪表盘</a> · <a href=\"/\">返回首页</a></p></body></html>";
    }
}
