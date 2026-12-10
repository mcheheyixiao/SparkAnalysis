<?php
/** @var \App\Core\View $view */
/** @var callable(mixed): string $e */
$view->extend('layouts/admin');
$id = isset($reportId) ? (string) $reportId : '';
?>

<div data-admin-page="report_detail" data-report-id="<?= $e($id) ?>">
  <div class="section-block">
    <a class="mc-btn mc-btn-secondary mc-btn-sm" href="/admin/reports">← 返回报告列表</a>
  </div>
  <div id="admin-report-detail-box">
    <div class="mc-card empty-tip">正在加载后台报告详情...</div>
  </div>
</div>
