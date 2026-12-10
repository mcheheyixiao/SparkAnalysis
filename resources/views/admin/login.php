<?php
/** @var callable(mixed): string $e */
/** @var callable(string): string $asset */
$pageTitle = isset($title) && is_string($title) ? $title : '管理后台登录';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= $e($pageTitle) ?> · Spark AI Analyzer</title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg" />
  <link rel="stylesheet" href="<?= $e($asset('/assets/css/mc-saas.css')) ?>" />
  <link rel="stylesheet" href="<?= $e($asset('/assets/css/admin.css')) ?>" />
</head>
<body>
  <header class="mc-obsidian-bar">
    <div class="bar-inner">
      <a class="brand" href="/">
        <img class="brand-cube" src="/assets/img/logo.svg" width="32" height="32" alt="Spark AI" />
        <div>
          <div class="brand-title">SPARK AI <span class="brand-pill">ADMIN</span></div>
          <div class="brand-sub">管理后台登录</div>
        </div>
      </a>
      <a class="mc-btn mc-btn-secondary mc-btn-sm" href="/">返回前台</a>
    </div>
    <div class="grass-pixel-strip"></div>
  </header>

  <main class="login-shell">
    <div class="mc-card login-card">
      <h1 class="card-title" style="font-size:20px; margin-bottom:6px;">管理员登录</h1>
      <p class="card-sub" style="margin-bottom:18px;">请输入管理员账号和密码。</p>

      <form id="admin-login-form" novalidate>
        <div class="form-field" style="margin-bottom:14px;">
          <label for="login-username">管理员用户名</label>
          <input id="login-username" name="username" type="text" class="mc-input" autocomplete="username" required />
        </div>
        <div class="form-field" style="margin-bottom:14px;">
          <label for="login-password">密码</label>
          <input id="login-password" name="password" type="password" class="mc-input" autocomplete="current-password" required />
        </div>
        <div id="login-error" class="form-error-msg" aria-live="polite"></div>
        <div class="form-actions">
          <button type="submit" id="login-submit-btn" class="mc-btn mc-btn-primary" style="width:100%;">登录管理后台</button>
        </div>
      </form>
    </div>
  </main>

  <div id="mc-toast" class="mc-toast" role="status" aria-live="polite"></div>
  <script src="<?= $e($asset('/assets/js/app.js')) ?>"></script>
  <script src="<?= $e($asset('/assets/js/admin.js')) ?>"></script>
</body>
</html>
