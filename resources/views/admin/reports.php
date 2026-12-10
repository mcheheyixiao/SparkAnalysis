<?php
/** @var \App\Core\View $view */
$view->extend('layouts/admin');
?>

<div data-admin-page="reports">
  <div class="mc-card section-block">
    <div class="table-toolbar">
      <div>
        <h2 class="card-title">分析报告管理</h2>
        <p class="card-sub">按状态、类型或 Spark Code 检索历史报告，支持过期报告 Dry-Run 预览清理。</p>
      </div>
      <div class="toolbar-actions">
        <input id="cleanup-days-input" type="number" class="mc-input mc-input-sm" value="30" min="0" max="3650" style="width:90px;" title="清理多少天前的报告" />
        <button type="button" id="cleanup-dryrun-btn" class="mc-btn mc-btn-secondary mc-btn-sm">按天数清理 (Dry-Run)</button>
      </div>
    </div>

    <div id="cleanup-preview-box" style="display:none; margin-bottom:12px;"></div>

    <div class="toolbar-actions" style="margin-bottom:14px;">
      <select id="rep-filter-status" class="mc-select mc-select-sm">
        <option value="">全部状态</option>
        <option value="completed">已完成 (completed)</option>
        <option value="processing">处理中 (processing)</option>
        <option value="pending">排队中 (pending)</option>
        <option value="failed">失败 (failed)</option>
      </select>
      <select id="rep-filter-type" class="mc-select mc-select-sm">
        <option value="">全部类型</option>
        <option value="sampler">sampler</option>
        <option value="health">health</option>
        <option value="heap">heap</option>
        <option value="unknown">unknown</option>
      </select>
      <input id="rep-filter-code" type="text" class="mc-input mc-input-sm" placeholder="按 Spark Code 搜索..." />
      <button type="button" id="rep-search-btn" class="mc-btn mc-btn-primary mc-btn-sm">筛选</button>
    </div>

    <div id="reports-table-box"></div>
    <div id="reports-pager-box" class="pagination-bar"></div>
  </div>
</div>
