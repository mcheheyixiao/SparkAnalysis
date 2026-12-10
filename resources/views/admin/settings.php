<?php
/** @var \App\Core\View $view */
$view->extend('layouts/admin');
?>

<div data-admin-page="settings">
  <div class="mc-card">
    <h2 class="card-title">系统运行参数设置（13 项白名单配置）</h2>
    <p class="card-sub">控制存储持久化策略、Spark 抓取大小与超时、AI 超时、IP 限流及缓存复用周期。</p>

    <form id="system-settings-form">
      <h3 class="sub-heading">数据持久化与缓存复用</h3>
      <div class="form-grid">
        <div class="form-check-row">
          <input id="set-save-raw" name="saveRawSparkData" type="checkbox" />
          <label for="set-save-raw">保存原始 Spark Metadata JSON (saveRawSparkData)</label>
        </div>
        <div class="form-check-row">
          <input id="set-save-norm" name="saveNormalizedSummary" type="checkbox" />
          <label for="set-save-norm">保存标准化结构数据 (saveNormalizedSummary)</label>
        </div>
        <div class="form-check-row">
          <input id="set-save-ai" name="saveAiResult" type="checkbox" />
          <label for="set-save-ai">保存 AI 结构化 JSON 结果 (saveAiResult)</label>
        </div>
        <div class="form-check-row">
          <input id="set-reuse" name="reuseCompletedReport" type="checkbox" />
          <label for="set-reuse">启用同 Code 报告复用缓存 (reuseCompletedReport)</label>
        </div>
        <label>
          <span>报告自动过期保留天数 (autoCleanupDays, 0-365)</span>
          <input name="autoCleanupDays" type="number" min="0" max="365" class="mc-input" required />
        </label>
        <label>
          <span>复用缓存 TTL 秒数 (reuseReportTtlSeconds, 0-86400)</span>
          <input name="reuseReportTtlSeconds" type="number" min="0" max="86400" class="mc-input" required />
        </label>
      </div>

      <h3 class="sub-heading">抓取上限、超时与并发限流</h3>
      <div class="form-grid">
        <label>
          <span>Spark 抓取超时 ms (1000 - 60000)</span>
          <input name="sparkFetchTimeoutMs" type="number" min="1000" max="60000" class="mc-input" required />
        </label>
        <label>
          <span>Raw 元数据最大字节 (1024 - 10485760)</span>
          <input name="sparkRawMaxBytes" type="number" min="1024" max="10485760" class="mc-input" required />
        </label>
        <label>
          <span>Full 完整数据最大字节 (1048576 - 52428800)</span>
          <input name="sparkFullMaxBytes" type="number" min="1048576" max="52428800" class="mc-input" required />
        </label>
        <label>
          <span>AI 调用超时 ms (5000 - 180000)</span>
          <input name="aiTimeoutMs" type="number" min="5000" max="180000" class="mc-input" required />
        </label>
        <label>
          <span>公开提交分钟级 IP 限流 (1 - 100)</span>
          <input name="publicRateLimitPerMinute" type="number" min="1" max="100" class="mc-input" required />
        </label>
        <label>
          <span>公开提交日级 IP 限流 (1 - 1000)</span>
          <input name="publicRateLimitPerDay" type="number" min="1" max="1000" class="mc-input" required />
        </label>
        <label>
          <span>最大分析并发度 (maxConcurrency, 1 - 5)</span>
          <input name="maxConcurrency" type="number" min="1" max="5" class="mc-input" required />
        </label>
      </div>

      <div class="form-actions">
        <button type="submit" class="mc-btn mc-btn-primary">保存系统设置</button>
      </div>
    </form>
  </div>
</div>
