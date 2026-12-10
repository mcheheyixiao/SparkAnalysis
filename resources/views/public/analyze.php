<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
$view->extend('layouts/public');
$id = isset($reportId) ? (string) $reportId : '';
?>

<div id="analyze-root" class="mc-card analyze-card" data-report-id="<?= $e($id) ?>">
  <div class="block-head">
    <div>
      <h1 class="card-title">正在实时诊断 Spark 性能报告</h1>
      <p class="card-sub">报告 ID：<code><?= $e($id) ?></code></p>
    </div>
    <a class="mc-btn mc-btn-secondary mc-btn-sm" href="/">返回首页</a>
  </div>

  <div id="sse-progress-panel" class="sse-panel">
    <div class="sse-head">
      <span id="sse-stage-label">等待连接实时分析流水线...</span>
      <strong id="sse-progress-pct">0%</strong>
    </div>
    <div class="sse-bar-track">
      <div id="sse-progress-fill" class="sse-bar-fill"></div>
    </div>
    <div class="sse-steps">
      <span data-sse-step="1">1. 拉取报告</span>
      <span data-sse-step="2">2. 结构解析</span>
      <span data-sse-step="3">3. 规则与JVM审计</span>
      <span data-sse-step="4">4. 装配证据链</span>
      <span data-sse-step="5">5. AI 严格校对</span>
      <span data-sse-step="6">6. 生成报告</span>
    </div>
    <div id="sse-log-list" class="sse-logs"></div>
  </div>

  <div id="analyze-error-box" style="display:none; margin-top:16px;"></div>
</div>

<?php $view->section('scripts'); ?>
<script src="/assets/js/analyze-sse.js"></script>
<?php $view->endSection(); ?>
