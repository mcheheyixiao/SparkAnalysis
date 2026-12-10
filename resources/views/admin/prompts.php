<?php
/** @var \App\Core\View $view */
$view->extend('layouts/admin');
?>

<div data-admin-page="prompts">
  <div class="mc-card">
    <div class="table-toolbar">
      <div>
        <h2 class="card-title">Prompt 模板管理（5 类核心提示词）</h2>
        <p class="card-sub">每次编辑自动递增版本号，每种类型支持设置唯一默认模板。</p>
      </div>
      <div class="toolbar-actions">
        <select id="prompt-type-filter" class="mc-select mc-select-sm">
          <option value="">全部类型</option>
          <option value="system">system (系统提示词)</option>
          <option value="user">user (用户提示词)</option>
          <option value="json_schema">json_schema (结构约束)</option>
          <option value="beginner">beginner (小白解释)</option>
          <option value="advanced">advanced (工程师专业)</option>
        </select>
        <button type="button" id="prompt-new-btn" class="mc-btn mc-btn-primary mc-btn-sm">新建模板</button>
      </div>
    </div>

    <div id="prompts-table-box"></div>
  </div>

  <div id="prompt-modal" class="mc-modal-backdrop" role="dialog" aria-modal="true">
    <div class="mc-modal">
      <div class="mc-modal-head">
        <h3 id="prompt-modal-title" class="card-title">Prompt 模板</h3>
        <button type="button" id="prompt-modal-close" class="mc-btn mc-btn-secondary mc-btn-sm">关闭</button>
      </div>
      <form id="prompt-form">
        <input id="prompt-id" type="hidden" />
        <div class="form-grid">
          <label>
            <span>模板名称</span>
            <input id="prompt-name" type="text" class="mc-input" maxlength="128" required />
          </label>
          <label>
            <span>模板类型</span>
            <select id="prompt-type" class="mc-select" required>
              <option value="system">system</option>
              <option value="user">user</option>
              <option value="json_schema">json_schema</option>
              <option value="beginner">beginner</option>
              <option value="advanced">advanced</option>
            </select>
          </label>
          <label class="span-full">
            <span>模板内容</span>
            <textarea id="prompt-content" class="mc-textarea" rows="12" required></textarea>
          </label>
        </div>
        <div class="form-actions">
          <button type="submit" class="mc-btn mc-btn-primary">保存模板</button>
        </div>
      </form>
    </div>
  </div>
</div>
