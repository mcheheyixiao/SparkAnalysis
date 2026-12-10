<?php
/** @var \App\Core\View $view */
$view->extend('layouts/admin');
?>

<div data-admin-page="dashboard">
  <div id="dash-kpi-grid" class="admin-kpi-grid"></div>

  <div class="mc-card section-block">
    <div class="block-head">
      <h2 class="card-title">最近分析报告</h2>
      <a class="mc-btn mc-btn-secondary mc-btn-sm" href="/admin/reports">查看全部报告</a>
    </div>
    <div id="dash-recent-reports"></div>
  </div>

  <div class="admin-two-col">
    <div class="mc-card">
      <div class="block-head">
        <h2 class="card-title">最近运行日志</h2>
        <a class="mc-btn mc-btn-secondary mc-btn-sm" href="/admin/logs">日志中心</a>
      </div>
      <div id="dash-recent-logs"></div>
    </div>

    <div class="mc-card">
      <div class="block-head">
        <h2 class="card-title">PHP 运行环境摘要</h2>
      </div>
      <div id="dash-env-box"></div>
    </div>
  </div>
</div>
