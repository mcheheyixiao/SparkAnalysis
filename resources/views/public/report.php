<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
$view->extend('layouts/public');
$id = isset($reportId) ? (string) $reportId : '';
?>

<div id="report-root" data-report-id="<?= $e($id) ?>">
  <div id="report-loading" class="mc-card empty-tip">
    正在加载报告 <code><?= $e($id) ?></code> ...
  </div>

  <div id="report-error" style="display:none;"></div>

  <div id="report-content" style="display:none;">
    <div id="fallback-notice" class="mc-alert mc-alert-warn" style="display:none;">
      <strong>提示：</strong>当前结果由规则引擎生成（未启用 AI 或核验未通过），下方指标、调用树和配置检查均为实测数据。
    </div>

    <div id="conclusion-banner" class="mc-card conclusion-banner">
      <div class="banner-top">
        <div id="report-meta-slot" class="banner-meta"></div>
        <div class="banner-controls">
          <div class="mode-switch">
            <button type="button" class="mode-btn is-active" data-diag-mode="beginner">通俗版</button>
            <button type="button" class="mode-btn" data-diag-mode="professional">专业版</button>
          </div>
          <a id="download-md-btn" class="mc-btn mc-btn-secondary mc-btn-sm" href="#">导出 Markdown</a>
          <a id="goto-compare-btn" class="mc-btn mc-btn-primary mc-btn-sm" href="/compare">对比其他报告</a>
        </div>
      </div>
      <h1 class="diag-headline" data-slot="diag-headline"></h1>
      <div class="diag-prose" data-slot="diag-summary-box"></div>
    </div>

    <div class="kpi-grid-6" data-slot="kpi-grid"></div>

    <div class="mc-card section-block">
      <div class="block-head">
        <div>
          <h2 class="card-title">性能趋势</h2>
          <p class="card-sub">查看 TPS 和 MSPT 的波动情况，点击任意时间窗口可筛选下方调用树。</p>
        </div>
      </div>
      <div data-slot="timeline-chart"></div>
    </div>

    <div class="window-lock-banner" data-slot="window-banner"></div>

    <div id="source-breakdown-card" class="mc-card section-block" style="display:none;">
      <div class="block-head">
        <div>
          <h2 class="card-title" data-slot="source-breakdown-title">模组 / 插件开销排行</h2>
          <p class="card-sub">按代码来源统计含子调用总占比（Total%）与自身耗时（Self%），点击条目可联动筛选下方调用树。</p>
        </div>
      </div>
      <div data-slot="source-breakdown-panel"></div>
    </div>

    <div id="call-tree-card" class="mc-card section-block">
      <div class="block-head">
        <div>
          <h2 class="card-title" data-slot="call-tree-title">主线程调用树</h2>
          <p class="card-sub">金色条为方法自身耗时（Self%），蓝色条为含子调用总占比（Total%）。</p>
        </div>
      </div>
      <div data-slot="call-tree-panel"></div>
    </div>

    <div class="saas-two-col">
      <div class="mc-card">
        <div class="block-head">
          <h2 class="card-title">JVM、配置与实体检查</h2>
          <div class="subtabs-bar" data-slot="audit-subtabs"></div>
        </div>
        <div data-slot="audit-panel"></div>
      </div>

      <div class="saas-right-stack">
        <div class="mc-card">
          <h2 class="card-title" style="margin-bottom:12px;">排查建议与复测命令</h2>
          <div data-slot="fix-plan-panel"></div>
        </div>
        <div class="mc-card">
          <h2 class="card-title" style="margin-bottom:12px;">关键依据</h2>
          <div data-slot="ai-evidence-panel"></div>
        </div>
      </div>
    </div>

    <div class="mc-card">
      <div class="block-head">
        <div>
          <h2 class="card-title">完整文本报告</h2>
          <p class="card-sub">汇总后的完整 Markdown 内容，可直接导出分享。</p>
        </div>
      </div>
      <div class="md-body" data-slot="markdown-report"></div>
    </div>
  </div>
</div>

<?php $view->section('scripts'); ?>
<script src="<?= $e($asset('/assets/js/markdown.js')) ?>"></script>
<script src="<?= $e($asset('/assets/js/timeline-chart.js')) ?>"></script>
<script src="<?= $e($asset('/assets/js/call-tree.js')) ?>"></script>
<script src="<?= $e($asset('/assets/js/report-page.js')) ?>"></script>
<?php $view->endSection(); ?>
