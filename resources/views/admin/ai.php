<?php
/** @var \App\Core\View $view */
$view->extend('layouts/admin');
?>

<div data-admin-page="ai">
  <div class="mc-card">
    <h2 class="card-title">AI 模型与协议端点配置</h2>
    <p class="card-sub">同时兼容 OpenAI /chat/completions 与 Anthropic /v1/messages 协议；API Key 使用 AES-256-GCM 加密写入数据库，页面仅展示掩码，留空代表保持原有密钥不变。</p>

    <form id="ai-settings-form">
      <div class="form-grid">
        <label>
          <span>Provider 标识</span>
          <select id="ai-provider" name="provider" class="mc-select">
            <option value="deepseek">deepseek (OpenAI Compatible)</option>
            <option value="openai">openai</option>
            <option value="commandcode">commandcode (OpenAI + Claude /v1/messages 自动路由)</option>
            <option value="anthropic">anthropic (/v1/messages)</option>
            <option value="custom">custom</option>
          </select>
        </label>

        <label>
          <span>API Base URL</span>
          <input id="ai-base-url" name="baseUrl" type="url" class="mc-input" placeholder="https://api.deepseek.com" required />
        </label>

        <label>
          <span>Model 名称</span>
          <input id="ai-model" name="model" type="text" class="mc-input" placeholder="deepseek-chat" required />
        </label>

        <label>
          <span>API Key（AES-256-GCM 加密存储）</span>
          <input id="ai-api-key" name="apiKey" type="password" class="mc-input" autocomplete="new-password" placeholder="输入新 Key 以更新，留空保持不变" />
          <span id="ai-key-masked" class="card-sub" style="font-weight:400;"></span>
        </label>

        <label>
          <span>Temperature (0.0 - 2.0)</span>
          <input id="ai-temperature" name="temperature" type="number" step="0.05" min="0" max="2" class="mc-input" />
        </label>

        <label>
          <span>Max Tokens (128 - 128000)</span>
          <input id="ai-max-tokens" name="maxTokens" type="number" min="128" max="128000" class="mc-input" />
        </label>

        <label>
          <span>请求超时 Timeout (ms, 5000 - 180000)</span>
          <input id="ai-timeout-ms" name="timeoutMs" type="number" min="5000" max="180000" class="mc-input" />
        </label>

        <div class="form-check-row" style="align-self:end;">
          <input id="ai-enabled" name="enabled" type="checkbox" />
          <label for="ai-enabled" style="cursor:pointer;">启用 AI 智能诊断（关闭时自动走纯规则分析报告）</label>
        </div>
      </div>

      <div class="form-actions">
        <button type="submit" class="mc-btn mc-btn-primary">保存 AI 配置</button>
        <button type="button" id="ai-test-btn" class="mc-btn mc-btn-secondary">测试连通性</button>
        <span id="ai-test-result"></span>
      </div>
    </form>
  </div>
</div>
