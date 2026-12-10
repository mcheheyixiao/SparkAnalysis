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
      <h1 class="card-title" style="font-size:24px;">两份报告对比</h1>
      <p class="card-sub">选出优化前后的两份报告，直接对比 TPS、MSPT 和热点方法的变化。</p>
    </div>
  </div>

  <form id="compare-form" class="mc-card section-block">
    <div class="compare-selector-grid">
      <label>
        <span>优化前报告 ID</span>
        <input id="compare-before-input" class="mc-input" type="text" value="<?= $e($beforeId) ?>" placeholder="输入报告 UUID..." required />
        <select id="compare-before-pick" class="mc-select mc-select-sm"></select>
      </label>

      <label>
        <span>优化后报告 ID</span>
        <input id="compare-after-input" class="mc-input" type="text" value="<?= $e($afterId) ?>" placeholder="输入报告 UUID..." required />
        <select id="compare-after-pick" class="mc-select mc-select-sm"></select>
      </label>

      <button type="submit" class="mc-btn mc-btn-primary mc-btn-lg">开始对比</button>
    </div>
  </form>

  <div id="compare-error-slot"></div>
  <div id="compare-result-slot"></div>
</div>

<?php $view->section('scripts'); ?>
<script src="<?= $e($asset('/assets/js/report-compare.js')) ?>"></script>
<?php $view->endSection(); ?>
