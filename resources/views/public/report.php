<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
$view->extend('layouts/public');
$id = isset($reportId) ? (string) $reportId : '';
?>

<div id="report-root" data-report-id="<?= $e($id) ?>">
  <div id="report-loading" class="mc-card empty-tip">
    正在加载诊断报告 <code><?= $e($id) ?></code> ...
  </div>

  <div id="report-error" style="display:none;"></div>

  <div id="report-content" style="display:none;">
    <div id="fallback-notice" class="mc-alert mc-alert-warn" style="display:none;">
      <strong>提示：</strong>本报告使用规则兜底分析生成（AI 模型未启用或校对未通过），下方实测指标、调用树与配置审计均为真实确定性数据。
    </div>

    <div id="conclusion-banner" class="mc-card conclusion-banner">
      <div class="banner-top">
        <div id="report-meta-slot" class="banner-meta"></div>
        <div class="banner-controls">
          <div class="mode-switch">
            <button type="button" class="mode-btn is-active" data-diag-mode="beginner">小白易懂版</button>
            <button type="button" class="mode-btn" data-diag-mode="professional">工程师专业版</button>
          </div>
          <a id="download-md-btn" class="mc-btn mc-btn-secondary mc-btn-sm" href="#">下载 Markdown</a>
          <a id="goto-compare-btn" class="mc-btn mc-btn-primary mc-btn-sm" href="/compare">去对比复测</a>
        </div>
      </div>
      <h1 class="diag-headline" data-slot="diag-headline"></h1>
      <div class="diag-prose" data-slot="diag-summary-box"></div>
    </div>

    <div class="kpi-grid-6" data-slot="kpi-grid"></div>

    <div class="mc-card section-block">
      <div class="block-head">
        <div>
          <h2 class="card-title">服务器状态时间线</h2>
          <p class="card-sub">定位 TPS 掉落或 MSPT 飙高的具体时段；点击图表上的任意窗口，下方调用树会按该时段窗口权重重新计算。</p>
        </div>
      </div>
      <div data-slot="timeline-chart"></div>
    </div>

    <div class="window-lock-banner" data-slot="window-banner"></div>

    <div class="mc-card section-block">
      <div class="block-head">
        <div>
          <h2 class="card-title">主线程卡顿源头追踪（交互式调用树）</h2>
          <p class="card-sub">金色实心条表示方法自身真正消耗的时间（Self%），蓝色为含子调用总占比（Total%），已自动剥离空闲等待。</p>
        </div>
      </div>
      <div data-slot="call-tree-panel"></div>
    </div>

    <div class="saas-two-col">
      <div class="mc-card">
        <div class="block-head">
          <h2 class="card-title">环境、配置与专题审计</h2>
          <div class="subtabs-bar" data-slot="audit-subtabs"></div>
        </div>
        <div data-slot="audit-panel"></div>
      </div>

      <div class="saas-right-stack">
        <div class="mc-card">
          <h2 class="card-title" style="margin-bottom:12px;">优先级修复行动 & 合法复测命令</h2>
          <div data-slot="fix-plan-panel"></div>
        </div>
        <div class="mc-card">
          <h2 class="card-title" style="margin-bottom:12px;">支撑结论的原始证据链</h2>
          <div data-slot="ai-evidence-panel"></div>
        </div>
      </div>
    </div>

    <div class="mc-card">
      <div class="block-head">
        <div>
          <h2 class="card-title">完整 Markdown 诊断报告</h2>
          <p class="card-sub">由结构化结论与证据链生成，可直接导出分享。</p>
        </div>
      </div>
      <div class="md-body" data-slot="markdown-report"></div>
    </div>
  </div>
</div>

<?php $view->section('scripts'); ?>
<script src="/assets/js/markdown.js"></script>
<script src="/assets/js/timeline-chart.js"></script>
<script src="/assets/js/call-tree.js"></script>
<script src="/assets/js/report-page.js"></script>
<?php $view->endSection(); ?>
