<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
$view->extend('layouts/public');
$beforeId = isset($before) ? (string) $before : '';
$afterId = isset($after) ? (string) $after : '';
?>

<div id="compare-root" data-before="<?= $e($beforeId) ?>" data-after="<?= $e($afterId) ?>">
  <div class="page-title-row">
    <div>
      <h1 class="card-title" style="font-size:24px;">优化前后同口径复测对比</h1>
      <p class="card-sub">自动校验报告类型、采样模式、采样间隔与在线人数可比性，量化核心健康指标与主线程热点 Self% 变化。</p>
    </div>
  </div>

  <form id="compare-form" class="mc-card section-block">
    <div class="compare-selector-grid">
      <label>
        <span>优化前报告 UUID (Before)</span>
        <input id="compare-before-input" class="mc-input" type="text" value="<?= $e($beforeId) ?>" placeholder="输入报告 UUID..." required />
        <select id="compare-before-pick" class="mc-select mc-select-sm"></select>
      </label>

      <label>
        <span>优化后报告 UUID (After)</span>
        <input id="compare-after-input" class="mc-input" type="text" value="<?= $e($afterId) ?>" placeholder="输入报告 UUID..." required />
        <select id="compare-after-pick" class="mc-select mc-select-sm"></select>
      </label>

      <button type="submit" class="mc-btn mc-btn-primary mc-btn-lg">执行对比分析</button>
    </div>
  </form>

  <div id="compare-error-slot"></div>
  <div id="compare-result-slot"></div>
</div>

<?php $view->section('scripts'); ?>
<script src="/assets/js/report-compare.js"></script>
<?php $view->endSection(); ?>
