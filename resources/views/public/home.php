<?php
/** @var \App\Core\View $view */
$view->extend('layouts/public');
?>

<div class="saas-hero-card">
  <h1>Spark 性能报告分析</h1>
  <p class="hero-desc">贴一条 <code>https://spark.lucko.me/{code}</code> 链接，自动整理 TPS、MSPT、主线程耗时、GC 与服务端配置，快速看清服务器卡在哪。</p>

  <form id="home-analyze-form" class="saas-input-box" novalidate>
    <div class="input-row">
      <input
        id="spark-url-input"
        name="url"
        type="url"
        class="mc-input mc-input-lg"
        placeholder="https://spark.lucko.me/xxxxxxx"
        autocomplete="off"
        required
      />
      <button type="submit" id="start-analyze-btn" class="mc-btn mc-btn-primary mc-btn-lg">开始分析</button>
    </div>
    <div id="home-form-error" class="form-error-msg" aria-live="polite"></div>
    <div class="sample-row">
      <span>支持 Profiler、Health、Heap 报告链接</span>
    </div>
  </form>
</div>

<div class="steps-3-grid">
  <div class="mc-card step-card">
    <h3>怎么获取链接</h3>
    <p>在游戏里或控制台运行 <code>/spark profiler --timeout 60</code> 或 <code>/spark healthreport</code>，复制生成的链接贴进来就行。</p>
  </div>
  <div class="mc-card step-card">
    <h3>会看哪些指标</h3>
    <p>主线程里真正耗时的插件或实体、掉 TPS 的时间段、GC 停顿、JVM 参数以及常见的服务端配置项。</p>
  </div>
  <div class="mc-card step-card">
    <h3>调优后对比</h3>
    <p>改完配置或插件后再采一份报告，到「报告对比」直接看 TPS、MSPT 和热点方法有没有降下来。</p>
  </div>
</div>

<div class="mc-card recent-card">
  <div class="block-head">
    <div>
      <h2 class="card-title">最近查过的报告</h2>
      <p class="card-sub">记录只保存在当前浏览器里，方便随时回看或拿来做对比。</p>
    </div>
    <button type="button" id="clear-history-btn" class="mc-btn mc-btn-secondary mc-btn-sm">清空历史</button>
  </div>
  <div id="recent-reports-list" class="recent-list"></div>
</div>
