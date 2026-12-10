<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
/** @var callable(string): string $asset */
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
  <link rel="stylesheet" href="<?= $e($asset('/assets/css/mc-saas.css')) ?>" />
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

    <section class="mc-card promo-banner" aria-label="服务器推荐">
      <div class="promo-content">
        <div class="promo-title">🌍 稳定不超开的联机服务器</div>
        <div class="promo-desc">数百整合包自动部署，顷刻间完成开服 · 专业技术全天在线，保障游戏优质体验</div>
      </div>
      <a class="mc-btn mc-btn-primary promo-cta" href="https://started.ink/" target="_blank" rel="noopener noreferrer">点击详情</a>
    </section>
  </main>

  <footer class="mc-footer">
    <div class="footer-inner">
      <span>Spark AI · 仅支持 <code>https://spark.lucko.me/*</code> 公开报告链接</span>
      <span class="footer-beian">
        <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer">浙ICP备2023024426号</a>
        <span class="footer-sep">|</span>
        <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer">浙B1-20253947</a>
      </span>
    </div>
  </footer>

  <div id="mc-toast" class="mc-toast" role="status" aria-live="polite"></div>
  <script src="<?= $e($asset('/assets/js/app.js')) ?>"></script>
  <?= $view->yield('scripts') ?>
</body>
</html>
