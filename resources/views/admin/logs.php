<?php
/** @var \App\Core\View $view */
$view->extend('layouts/admin');
?>

<div data-admin-page="logs">
  <div class="mc-card">
    <div class="table-toolbar">
      <div class="subtabs-bar">
        <button type="button" class="mc-subtab is-active" data-log-tab="system">系统运行日志</button>
        <button type="button" class="mc-subtab" data-log-tab="audit">管理员审计日志</button>
      </div>

      <div class="toolbar-actions">
        <div id="sys-log-filters" class="toolbar-actions">
          <select id="log-level-filter" class="mc-select mc-select-sm">
            <option value="">全部级别</option>
            <option value="debug">debug</option>
            <option value="info">info</option>
            <option value="warn">warn</option>
            <option value="error">error</option>
          </select>
          <input id="log-module-filter" type="text" class="mc-input mc-input-sm" placeholder="模块名，如 ai / pipeline..." />
        </div>

        <div id="audit-log-filters" class="toolbar-actions" style="display:none;">
          <input id="audit-action-filter" type="text" class="mc-input mc-input-sm" placeholder="动作名，如 login / update_ai_settings..." />
        </div>

        <button type="button" id="logs-query-btn" class="mc-btn mc-btn-primary mc-btn-sm">查询</button>
      </div>
    </div>

    <div id="logs-content-box"></div>
    <div id="logs-pager-box" class="pagination-bar"></div>
  </div>
</div>
