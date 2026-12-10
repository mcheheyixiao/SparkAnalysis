<?php
/** @var \App\Core\View $view */
$view->extend('layouts/public');
?>

<div class="saas-hero-card">
  <div class="hero-badges">
    <span class="mc-badge badge-pass">官方 spark.proto 口径对齐</span>
    <span class="mc-badge badge-info">支持 Sampler · Health · Heap</span>
    <span class="mc-badge badge-muted">SSE 实时流水线</span>
  </div>
  <h1>三步读懂 Minecraft 服务器卡顿真相</h1>
  <p class="hero-desc">无需看懂复杂火焰图。粘贴 <code>https://spark.lucko.me/{code}</code> 报告链接，系统自动解析主线程自耗时、GC 双口径、JVM 参数与服务端配置，输出服主看得懂的修复清单。</p>

  <form id="home-analyze-form" class="saas-input-box" novalidate>
    <div class="input-row">
      <input
        id="spark-url-input"
        name="url"
        type="url"
        class="mc-input mc-input-lg"
        placeholder="粘贴链接，例如 https://spark.lucko.me/7twWCWSV0B"
        autocomplete="off"
        required
      />
      <button type="submit" id="start-analyze-btn" class="mc-btn mc-btn-primary mc-btn-lg">立即诊断服务器</button>
    </div>
    <div id="home-form-error" class="form-error-msg" aria-live="polite"></div>
    <div class="sample-row">
      <span>快速填入格式示例：</span>
      <button type="button" class="sample-pill" data-fill-sample="https://spark.lucko.me/7twWCWSV0B">示例 Health / Sampler 格式</button>
      <button type="button" class="sample-pill" data-fill-sample="https://spark.lucko.me/kPy1L2N05S">示例 Profiler 链接</button>
    </div>
  </form>
</div>

<div class="steps-3-grid">
  <div class="mc-card step-card">
    <div class="step-num">01</div>
    <h3>粘贴一条 Spark 链接</h3>
    <p>在服务器执行 <code>/spark profiler --timeout 60</code> 或 <code>/spark healthreport</code>，把生成的网址贴入上方输入框。</p>
  </div>
  <div class="mc-card step-card">
    <div class="step-num">02</div>
    <h3>协议级深度解剖</h3>
    <p>按 <code>lucko/spark</code> 源码精准剥离空闲等待，同时审计 JVM 启动参数、实体聚集区块与服务端配置。</p>
  </div>
  <div class="mc-card step-card">
    <div class="step-num">03</div>
    <h3>白话结论与复测对比</h3>
    <p>先看通俗结论与 P1/P2 修复步骤，改完配置后再跑一次，用「优化对比」量化验证 TPS 是否真的稳了。</p>
  </div>
</div>

<div class="mc-card recent-card">
  <div class="block-head">
    <div>
      <h2 class="card-title">本地最近分析记录</h2>
      <p class="card-sub">仅保存在当前浏览器本地存储，点击即可回看报告或用于复测对比。</p>
    </div>
    <button type="button" id="clear-history-btn" class="mc-btn mc-btn-secondary mc-btn-sm">清空历史</button>
  </div>
  <div id="recent-reports-list" class="recent-list"></div>
</div>
