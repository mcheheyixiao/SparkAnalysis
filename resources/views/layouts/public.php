<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
$pageTitle = isset($title) && is_string($title) && $title !== '' ? $title : 'Spark AI Analyzer';
$nav = isset($activeNav) && is_string($activeNav) ? $activeNav : '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= $e($pageTitle) ?></title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg" />
  <link rel="stylesheet" href="/assets/css/mc-saas.css" />
  <?= $view->yield('head') ?>
</head>
<body>
  <header class="mc-obsidian-bar">
    <div class="bar-inner">
      <a class="brand" href="/">
        <img class="brand-cube" src="/assets/img/logo.svg" width="32" height="32" alt="Spark AI" />
        <div>
          <div class="brand-title">SPARK AI</div>
          <div class="brand-sub">Minecraft 服务器性能分析</div>
        </div>
      </a>

      <nav class="main-nav" aria-label="主导航">
        <a class="nav-link <?= $nav === 'home' ? 'is-active' : '' ?>" href="/">首页</a>
        <a class="nav-link <?= $nav === 'compare' ? 'is-active' : '' ?>" href="/compare">报告对比</a>
      </nav>
    </div>
    <div class="grass-pixel-strip"></div>
  </header>

  <main class="page-container">
    <?= $content ?? '' ?>
  </main>

  <footer class="mc-footer">
    <div class="footer-inner">
      <span>Spark AI</span>
      <span>仅支持 <code>https://spark.lucko.me/*</code> 公开报告链接</span>
    </div>
  </footer>

  <div id="mc-toast" class="mc-toast" role="status" aria-live="polite"></div>
  <script src="/assets/js/app.js"></script>
  <?= $view->yield('scripts') ?>
</body>
</html>
