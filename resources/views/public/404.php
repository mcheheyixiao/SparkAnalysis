<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
$view->extend('layouts/public');
$code = isset($statusCode) ? (int) $statusCode : 404;
$msg = isset($message) && is_string($message) && $message !== '' ? $message : '您访问的页面不存在或已被移除。';
?>

<div class="saas-hero-card">
  <div class="hero-badges">
    <span class="mc-badge badge-warn">HTTP <?= $e($code) ?></span>
  </div>
  <h1><?= $e($code === 404 ? '未找到该方块或页面' : '请求处理受阻') ?></h1>
  <p class="hero-desc"><?= $e($msg) ?></p>
  <div class="form-actions" style="justify-content:center;">
    <a class="mc-btn mc-btn-primary" href="/">返回首页工作台</a>
    <a class="mc-btn mc-btn-secondary" href="/compare">优化对比</a>
  </div>
</div>
