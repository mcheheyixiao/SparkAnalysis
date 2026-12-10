<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
/** @var callable(string): string $asset */
$pageTitle = isset($title) && is_string($title) && $title !== '' ? $title : '管理后台 - Spark AI Analyzer';
$active = isset($activeAdmin) && is_string($activeAdmin) ? $activeAdmin : '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= $e($pageTitle) ?> · 管理后台</title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg" />
  <link rel="stylesheet" href="<?= $e($asset('/assets/css/mc-saas.css')) ?>" />
  <link rel="stylesheet" href="<?= $e($asset('/assets/css/admin.css')) ?>" />
</head>
<body>
  <header class="mc-obsidian-bar">
    <div class="bar-inner">
      <a class="brand" href="/admin">
        <img class="brand-cube" src="/assets/img/logo.svg" width="32" height="32" alt="Spark AI" />
        <div>
          <div class="brand-title">SPARK AI <span class="brand-pill">ADMIN</span></div>
          <div class="brand-sub">服务端性能诊断系统控制中心</div>
        </div>
      </a>

      <div class="bar-actions">
        <span id="admin-current-user" class="mc-badge badge-muted">加载身份...</span>
        <a class="mc-btn mc-btn-secondary mc-btn-sm" href="/">返回前台</a>
      </div>
    </div>
    <div class="grass-pixel-strip"></div>
  </header>

  <main class="page-container">
    <div class="admin-shell">
      <aside class="admin-sidebar" aria-label="后台导航">
        <div class="admin-side-brand">工作台菜单</div>
        <a class="admin-nav-btn <?= $active === 'dashboard' ? 'is-active' : '' ?>" href="/admin">仪表盘</a>
        <a class="admin-nav-btn <?= $active === 'reports' ? 'is-active' : '' ?>" href="/admin/reports">报告管理</a>
        <a class="admin-nav-btn <?= $active === 'ai' ? 'is-active' : '' ?>" href="/admin/ai">AI 模型配置</a>
        <a class="admin-nav-btn <?= $active === 'settings' ? 'is-active' : '' ?>" href="/admin/settings">系统设置</a>
        <a class="admin-nav-btn <?= $active === 'prompts' ? 'is-active' : '' ?>" href="/admin/prompts">Prompt 模板</a>
        <a class="admin-nav-btn <?= $active === 'logs' ? 'is-active' : '' ?>" href="/admin/logs">系统日志</a>
        <a class="admin-nav-btn <?= $active === 'password' ? 'is-active' : '' ?>" href="/admin/password">修改密码</a>
        <div class="admin-side-divider"></div>
        <a class="admin-nav-btn" href="/">返回前台</a>
        <button type="button" id="admin-logout-btn" class="admin-nav-btn">退出登录</button>
      </aside>

      <section class="admin-main">
        <?= $content ?? '' ?>
      </section>
    </div>
  </main>

  <div id="mc-toast" class="mc-toast" role="status" aria-live="polite"></div>
  <script src="<?= $e($asset('/assets/js/app.js')) ?>"></script>
  <script src="<?= $e($asset('/assets/js/admin.js')) ?>"></script>
  <?= $view->yield('scripts') ?>
</body>
</html>
