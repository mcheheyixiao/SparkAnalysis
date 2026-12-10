(function (window, document) {
  'use strict';

  var state = {
    report: null,
    diagMode: 'beginner',
    selectedWindowIndex: null,
    selectedThreadIndex: 0,
    treeSort: 'self',
    treeSearch: '',
    treeSource: 'all',
    expandedNodes: {},
    attrCollapsed: false,
    activeAuditTab: 'jvm',
    chartSeries: { tps: true, msptMedian: true, msptMax: true, cpu: false }
  };

  function fmt(v, digits, suffix) {
    if (v === null || v === undefined || isNaN(Number(v))) return '-';
    var s = digits !== undefined ? Number(v).toFixed(digits) : String(v);
    return suffix ? s + suffix : s;
  }

  function statusFromThreshold(val, warnAt, highAt, reverse) {
    if (val === null || val === undefined || isNaN(Number(val))) return 'muted';
    var n = Number(val);
    if (reverse) {
      if (n < highAt) return 'high';
      if (n < warnAt) return 'medium';
      return 'pass';
    }
    if (n >= highAt) return 'high';
    if (n >= warnAt) return 'medium';
    return 'pass';
  }

  function renderBanner() {
    var r = state.report;
    var norm = r.normalizedSummary || {};
    var server = norm.server || {};
    var timing = norm.timing || {};
    var players = server.players || {};
    var diag = r.diagnosis || {};
    var ai = r.aiResult || null;
    var rule = r.ruleAnalysis || {};
    var esc = window.SparkApp.esc;

    var banner = window.SparkApp.qs('#conclusion-banner');
    if (banner) {
      banner.className = 'mc-card conclusion-banner sev-' + (r.severity || 'normal');
    }

    var fallbackEl = window.SparkApp.qs('#fallback-notice');
    if (fallbackEl) {
      fallbackEl.style.display = r.isFallback ? 'block' : 'none';
    }

    var metaSlot = window.SparkApp.qs('#report-meta-slot');
    var isClient = server.platformType === 'client';
    if (metaSlot) {
      var pieces = [
        server.platform ? esc(server.platform) + (server.minecraftVersion ? ' ' + esc(server.minecraftVersion) : '') : '',
        server.sparkVersion ? 'spark ' + esc(server.sparkVersion) : '',
        timing.durationSeconds ? '采样 ' + esc(timing.durationSeconds) + 's' : '',
        players.count !== null && players.count !== undefined ? '在线 ' + esc(players.count) + ' 人' : ''
      ].filter(Boolean);

      metaSlot.innerHTML =
        '<span class="mc-badge badge-' + esc(r.severity || 'normal') + '">' + esc(window.SparkApp.severityLabel(r.severity)) + '</span>' +
        '<span class="mc-badge badge-muted">' + esc((r.reportType || 'unknown').toUpperCase()) + '</span>' +
        (isClient ? '<span class="mc-badge badge-client">CLIENT</span>' : '') +
        '<code class="code-tag">' + esc(r.sparkCode || '') + '</code>' +
        '<span>' + pieces.join(' · ') + '</span>';
    }

    var treeTitleEl = window.SparkApp.qs('[data-slot="call-tree-title"]');
    if (treeTitleEl) {
      treeTitleEl.textContent = isClient ? '线程调用树（渲染 / 集成服务端）' : '主线程调用树';
    }
    var sbTitleEl = window.SparkApp.qs('[data-slot="source-breakdown-title"]');
    if (sbTitleEl) {
      sbTitleEl.textContent = isClient ? '模组 / 原版开销排行' : '模组 / 插件开销排行';
    }

    var hlEl = window.SparkApp.qs('[data-slot="diag-headline"]');
    var sumEl = window.SparkApp.qs('[data-slot="diag-summary-box"]');
    var headline = (ai && ai.one_sentence_summary) || diag.headline || r.summary || '已完成 Spark 性能分析';
    if (hlEl) hlEl.textContent = headline;

    var paragraphs = [];
    if (state.diagMode === 'beginner') {
      if (ai && ai.beginner_explanation) {
        paragraphs = String(ai.beginner_explanation).split(/\n+/).filter(Boolean);
      } else if (Array.isArray(diag.findings) && diag.findings.length) {
        paragraphs = diag.findings.map(function (f) {
          return '**' + (f.title || '') + '**：' + (f.beginner || '');
        });
      } else {
        paragraphs = [r.summary || '请查看下方指标与调用树详情。'];
      }
    } else {
      if (rule.summary) paragraphs.push('**规则预分析摘要**：' + rule.summary);
      if (Array.isArray(diag.findings) && diag.findings.length) {
        diag.findings.forEach(function (f) {
          paragraphs.push('**' + (f.title || '') + '**：' + (f.professional || ''));
        });
      }
      if (ai && Array.isArray(ai.suspected_causes) && ai.suspected_causes.length) {
        ai.suspected_causes.forEach(function (c) {
          paragraphs.push('**疑似根因 #' + c.rank + ' [' + c.category + '] ' + c.name + '**（置信度 ' + c.confidence + '）：' + c.reason);
        });
      }
    }

    if (sumEl) {
      sumEl.innerHTML = paragraphs.map(function (line) {
        return '<p>' + window.SparkMarkdown.renderInline(line) + '</p>';
      }).join('');
    }

    window.SparkApp.qsa('[data-diag-mode]').forEach(function (btn) {
      btn.classList.toggle('is-active', btn.getAttribute('data-diag-mode') === state.diagMode);
    });
  }

  function renderKpis() {
    var slot = window.SparkApp.qs('[data-slot="kpi-grid"]');
    if (!slot) return;
    var norm = state.report.normalizedSummary || {};
    var server = norm.server || {};
    var isClient = server.platformType === 'client';
    var health = norm.health || {};
    var tps = health.tps || {};
    var mspt = health.mspt || {};
    var mem = health.memory || {};
    var heapMem = mem.heap || {};
    var gc = health.gc || {};
    var cpu = health.cpu || {};
    var world = norm.world || {};
    var esc = window.SparkApp.esc;

    var tpsVal = tps.latest !== null && tps.latest !== undefined ? tps.latest : tps.mean;
    var cpu1m = cpu.processUsage ? cpu.processUsage.last1m : null;
    var sampleMax = (mspt.sampleMax !== null && mspt.sampleMax !== undefined && !isNaN(Number(mspt.sampleMax))) ? Number(mspt.sampleMax) : null;
    var histMax5m = (mspt.historicalMax5m !== null && mspt.historicalMax5m !== undefined && !isNaN(Number(mspt.historicalMax5m))) ? Number(mspt.historicalMax5m) : null;
    var spikeVal = sampleMax !== null ? sampleMax : mspt.max;
    var spikeSub = (histMax5m !== null && histMax5m >= 100 && sampleMax !== null && sampleMax < 50)
      ? ('采样峰值 ' + fmt(sampleMax, 1, 'ms') + ' · 5m 历史峰值 ' + fmt(histMax5m, 1, 'ms'))
      : ('中位数 ' + fmt(mspt.median, 1, 'ms'));

    var cards = [
      {
        label: isClient ? '集成服 TPS' : '实时 / 均值 TPS',
        value: fmt(tpsVal, 2),
        sub: tps.last5m !== null && tps.last5m !== undefined ? ('5m均值 ' + fmt(tps.last5m, 2) + ' / 满分 20.0') : '满分 20.00',
        status: statusFromThreshold(tpsVal, 19.2, 18.0, true)
      },
      {
        label: 'MSPT 均值 / P95',
        value: fmt(mspt.mean !== null && mspt.mean !== undefined ? mspt.mean : mspt.median, 1, 'ms'),
        sub: '红线 50ms · P95 ' + fmt(mspt.p95, 1, 'ms'),
        status: statusFromThreshold(mspt.mean !== null ? mspt.mean : mspt.median, 35, 50, false)
      },
      {
        label: 'MSPT 最大尖刺',
        value: fmt(spikeVal, 1, 'ms'),
        sub: spikeSub,
        status: statusFromThreshold(spikeVal, 100, 200, false)
      },
      {
        label: 'JVM 堆内存占用',
        value: heapMem.usagePercent !== null && heapMem.usagePercent !== undefined ? fmt(heapMem.usagePercent, 1, '%') : '-',
        sub: fmt(heapMem.usedMB, 0, 'MB') + ' / ' + fmt(heapMem.maxMB, 0, 'MB'),
        status: statusFromThreshold(heapMem.usagePercent, 80, 90, false)
      },
      {
        label: 'GC 口径 (' + (gc.scope || 'unknown') + ')',
        value: gc.totalCollections !== undefined && gc.totalCollections !== null ? (gc.totalCollections + ' 次') : '-',
        sub: '估算总停顿 ' + fmt(gc.estimatedTotalTimeMs, 0, 'ms'),
        status: gc.hasOldGc && gc.scope === 'sample' ? 'medium' : (gc.collectors && gc.collectors.length ? 'pass' : 'muted')
      },
      {
        label: world.totalEntities !== null && world.totalEntities !== undefined ? '世界总实体数' : '进程 CPU (1m)',
        value: world.totalEntities !== null && world.totalEntities !== undefined ? String(world.totalEntities) : fmt(cpu1m, 1, '%'),
        sub: world.totalEntities !== null && world.totalEntities !== undefined
          ? ('热点区块 ' + (Array.isArray(world.hotChunks) && world.hotChunks[0] ? world.hotChunks[0].totalEntities + ' 实体' : '-'))
          : ('核心数 ' + (cpu.threads || '-')),
        status: world.totalEntities !== null && world.totalEntities !== undefined
          ? statusFromThreshold(world.totalEntities, 2000, 3500, false)
          : statusFromThreshold(cpu1m, 70, 90, false)
      }
    ];

    slot.innerHTML = cards.map(function (c) {
      return '<div class="mc-kpi-card status-' + esc(c.status) + '">' +
        '<div class="mc-kpi-top"><span class="mc-kpi-label">' + esc(c.label) + '</span><span class="mc-dot dot-' + esc(c.status) + '"></span></div>' +
        '<div class="mc-kpi-val">' + esc(c.value) + '</div>' +
        '<div class="mc-kpi-sub">' + esc(c.sub) + '</div>' +
      '</div>';
    }).join('');
  }

  function sourceCategoryMeta(category, isClient) {
    if (category === 'mod_or_plugin') return { label: isClient ? '模组' : '模组/插件', cls: 'sb-cat-mod' };
    if (category === 'vanilla') return { label: '原版', cls: 'sb-cat-vanilla' };
    if (category === 'loader') return { label: '加载器', cls: 'sb-cat-loader' };
    if (category === 'jvm') return { label: 'JVM', cls: 'sb-cat-vanilla' };
    if (category === 'library') return { label: '依赖库', cls: 'sb-cat-vanilla' };
    return { label: '未归类', cls: 'sb-cat-vanilla' };
  }

  function renderSourceBreakdown() {
    var card = window.SparkApp.qs('#source-breakdown-card');
    var slot = window.SparkApp.qs('[data-slot="source-breakdown-panel"]');
    if (!card || !slot) return;

    var esc = window.SparkApp.esc;
    var norm = (state.report && state.report.normalizedSummary) || {};
    var isClient = norm.server && norm.server.platformType === 'client';
    var profiler = norm.profiler || {};
    var threads = Array.isArray(profiler.threads) ? profiler.threads : [];
    var activeThread = threads.length
      ? threads[Math.min(state.selectedThreadIndex || 0, threads.length - 1)]
      : null;

    var list = (activeThread && Array.isArray(activeThread.sourceBreakdown) && activeThread.sourceBreakdown.length)
      ? activeThread.sourceBreakdown
      : (Array.isArray(profiler.sourceBreakdown) ? profiler.sourceBreakdown : []);
    if (!list.length && isClient) {
      if (profiler.renderSummary && Array.isArray(profiler.renderSummary.sourceBreakdown) && profiler.renderSummary.sourceBreakdown.length) {
        list = profiler.renderSummary.sourceBreakdown;
      } else if (profiler.serverSummary && Array.isArray(profiler.serverSummary.sourceBreakdown)) {
        list = profiler.serverSummary.sourceBreakdown;
      }
    }

    if (!list.length) {
      card.style.display = 'none';
      slot.innerHTML = '';
      return;
    }

    card.style.display = 'block';
    var topList = list.slice(0, 10);
    var filterBar = state.treeSource !== 'all'
      ? '<div class="sb-filter-tip"><span>当前调用树已筛选来源：<code>' + esc(state.treeSource) + '</code></span>' +
        '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" id="sb-clear-filter-btn">清除筛选</button></div>'
      : '';

    slot.innerHTML = filterBar + '<div class="source-breakdown-list">' + topList.map(function (item, idx) {
      var src = String(item.source || item.name || 'unknown');
      var inclusive = Number(item.inclusivePercent !== undefined ? item.inclusivePercent : (item.totalPercent || 0));
      var selfPct = Number(item.selfPercent || 0);
      var cat = sourceCategoryMeta(item.category, isClient);
      var isActive = state.treeSource === src;
      var methods = Array.isArray(item.topMethods) ? item.topMethods : [];
      var methodsText = methods.length
        ? methods.slice(0, 3).map(function (m) {
            return '<code>' + esc(m.name || '') + '</code> <span class="sb-m-pct">' + Number(m.selfPercent || 0).toFixed(1) + '%</span>';
          }).join(' · ')
        : '<span class="sb-m-empty">无独立自耗时代表方法</span>';

      return '<button type="button" class="sb-row ' + (isActive ? 'is-active' : '') + '" data-sb-source="' + esc(src) + '">' +
        '<div class="sb-rank">#' + (idx + 1) + '</div>' +
        '<div class="sb-main">' +
          '<div class="sb-head">' +
            '<div class="sb-title-wrap">' +
              '<strong class="sb-name">' + esc(src) + '</strong>' +
              '<span class="sb-cat ' + esc(cat.cls) + '">' + esc(cat.label) + '</span>' +
            '</div>' +
            '<div class="sb-nums">' +
              '<span class="sb-num-self">Self <b>' + selfPct.toFixed(2) + '%</b></span>' +
              '<span class="sb-num-total">Total <b>' + inclusive.toFixed(2) + '%</b></span>' +
            '</div>' +
          '</div>' +
          '<div class="sb-bar-track" title="总占比 ' + inclusive.toFixed(2) + '% / 自身占比 ' + selfPct.toFixed(2) + '%">' +
            '<div class="sb-bar-total" style="width:' + Math.min(100, Math.max(0, inclusive)) + '%"></div>' +
            '<div class="sb-bar-self" style="width:' + Math.min(100, Math.max(0, selfPct)) + '%"></div>' +
          '</div>' +
          '<div class="sb-methods">' + methodsText + '</div>' +
        '</div>' +
      '</button>';
    }).join('') + '</div>';

    var clearBtn = window.SparkApp.qs('#sb-clear-filter-btn', slot);
    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        state.treeSource = 'all';
        renderTimelineAndTree();
      });
    }

    window.SparkApp.qsa('[data-sb-source]', slot).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-sb-source') || 'all';
        state.treeSource = (state.treeSource === target) ? 'all' : target;
        renderTimelineAndTree();
        if (state.treeSource !== 'all') {
          var treeCard = window.SparkApp.qs('#call-tree-card');
          if (treeCard && typeof treeCard.scrollIntoView === 'function') {
            treeCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
        }
      });
    });
  }

  function renderTimelineAndTree() {
    var norm = state.report.normalizedSummary || {};
    var windows = (norm.metrics && Array.isArray(norm.metrics.windows)) ? norm.metrics.windows : [];
    var profiler = norm.profiler || {};

    renderSourceBreakdown();

    var chartSlot = window.SparkApp.qs('[data-slot="timeline-chart"]');
    if (chartSlot) {
      window.SparkTimelineChart.render(chartSlot, windows, {
        series: state.chartSeries,
        selectedIndex: state.selectedWindowIndex,
        onToggleSeries: function () { renderTimelineAndTree(); },
        onSelectWindow: function (idx) {
          state.selectedWindowIndex = idx;
          renderTimelineAndTree();
        }
      });
    }

    var bannerSlot = window.SparkApp.qs('[data-slot="window-banner"]');
    if (bannerSlot) {
      if (state.selectedWindowIndex === null || !windows[state.selectedWindowIndex]) {
        bannerSlot.style.display = 'none';
        bannerSlot.innerHTML = '';
      } else {
        var w = windows[state.selectedWindowIndex];
        bannerSlot.style.display = 'flex';
        bannerSlot.innerHTML =
          '<div><strong>当前已锁定采样窗口 ' + window.SparkApp.esc(window.SparkTimelineChart.formatWindowLabel(w, state.selectedWindowIndex)) + '</strong>' +
          ' — TPS ' + fmt(w.tps, 2) + ' · MSPT 峰值 ' + fmt(w.msptMax, 1, 'ms') + ' · 调用树已按该窗口权重重算</div>' +
          '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" id="reset-window-btn">恢复全时段</button>';
        var rstBtn = window.SparkApp.qs('#reset-window-btn', bannerSlot);
        if (rstBtn) {
          rstBtn.addEventListener('click', function () {
            state.selectedWindowIndex = null;
            renderTimelineAndTree();
          });
        }
      }
    }

    var treeSlot = window.SparkApp.qs('[data-slot="call-tree-panel"]');
    if (treeSlot) {
      window.SparkCallTree.render(treeSlot, profiler, windows, state, function () {
        renderTimelineAndTree();
      });
    }
  }

  function renderAuditPanel() {
    var tabsSlot = window.SparkApp.qs('[data-slot="audit-subtabs"]');
    var bodySlot = window.SparkApp.qs('[data-slot="audit-panel"]');
    if (!tabsSlot || !bodySlot) return;

    var esc = window.SparkApp.esc;
    var norm = state.report.normalizedSummary || {};
    var isClient = norm.server && norm.server.platformType === 'client';
    var rule = state.report.ruleAnalysis || {};
    var sys = norm.systemStatistics || {};
    var audit = rule.jvmConfigAudit || {};
    var checks = Array.isArray(audit.checks) ? audit.checks : [];

    var tabs = [
      { id: 'jvm', label: 'JVM 与 GC 双口径' },
      { id: 'config', label: isClient ? '运行配置审计' : '服务端配置审计' },
      { id: 'entity', label: '实体与高密度区块' },
      { id: 'heap', label: 'Heap 堆大户' }
    ];

    tabsSlot.innerHTML = tabs.map(function (t) {
      return '<button type="button" class="mc-subtab ' + (state.activeAuditTab === t.id ? 'is-active' : '') + '" data-audit-tab="' + t.id + '">' + esc(t.label) + '</button>';
    }).join('');

    window.SparkApp.qsa('[data-audit-tab]', tabsSlot).forEach(function (btn) {
      btn.addEventListener('click', function () {
        state.activeAuditTab = btn.getAttribute('data-audit-tab');
        renderAuditPanel();
      });
    });

    if (state.activeAuditTab === 'jvm') {
      var java = sys.java || {};
      var jvmInfo = sys.jvm || {};
      var os = sys.os || {};
      var cpu = sys.cpu || {};
      var phys = (sys.memory && sys.memory.physical) || {};
      var memHealth = (norm.health && norm.health.memory) || {};
      var gc = (norm.health && norm.health.gc) || {};
      var jvmChecks = checks.filter(function (c) { return c.category === 'jvm'; });
      var vmLabel = java.vmName || jvmInfo.name || '';

      function resolveAllocMbs(winKey, bpsKey, mbsKey) {
        if (memHealth[mbsKey] !== null && memHealth[mbsKey] !== undefined && !isNaN(Number(memHealth[mbsKey]))) {
          return Number(memHealth[mbsKey]);
        }
        if (memHealth[bpsKey] !== null && memHealth[bpsKey] !== undefined && !isNaN(Number(memHealth[bpsKey]))) {
          return Number(memHealth[bpsKey]) / 1048576;
        }
        if (memHealth.allocationRate && memHealth.allocationRate[winKey] !== null && memHealth.allocationRate[winKey] !== undefined && !isNaN(Number(memHealth.allocationRate[winKey]))) {
          return Number(memHealth.allocationRate[winKey]) / 1048576;
        }
        return null;
      }

      var alloc1m = resolveAllocMbs('last1m', 'allocBpsLast1m', 'allocMBSLast1m');
      var alloc5m = resolveAllocMbs('last5m', 'allocBpsLast5m', 'allocMBSLast5m');
      var alloc15m = resolveAllocMbs('last15m', 'allocBpsLast15m', 'allocMBSLast15m');
      var hasAllocData = alloc1m !== null || alloc5m !== null || alloc15m !== null;
      var allocHtml =
        '<h4 class="sub-heading">内存分配速率（Allocation Rate）</h4>' +
        '<div class="alloc-rate-grid">' +
          '<div class="alloc-rate-card"><span>1 分钟均值</span><strong>' + (alloc1m !== null ? fmt(alloc1m, 2, ' MB/s') : '未上报') + '</strong></div>' +
          '<div class="alloc-rate-card"><span>5 分钟均值</span><strong>' + (alloc5m !== null ? fmt(alloc5m, 2, ' MB/s') : '未上报') + '</strong></div>' +
          '<div class="alloc-rate-card"><span>15 分钟均值</span><strong>' + (alloc15m !== null ? fmt(alloc15m, 2, ' MB/s') : '未上报') + '</strong></div>' +
        '</div>' +
        (hasAllocData ? '' : '<div class="alloc-rate-note">当前 Spark 采样未携带堆内存分配速率指标。</div>');

      var pools = Array.isArray(memHealth.pools) ? memHealth.pools : [];
      var poolsHtml = '';
      if (pools.length) {
        poolsHtml =
          '<h4 class="sub-heading">JVM 内存池使用率</h4>' +
          '<div class="pool-list">' +
          pools.map(function (p) {
            var usageObj = p.usage || {};
            var usedMB = (p.usedMB !== null && p.usedMB !== undefined)
              ? Number(p.usedMB)
              : ((usageObj.used !== null && usageObj.used !== undefined) ? Number(usageObj.used) / 1048576 : null);
            var maxMB = (p.maxMB !== null && p.maxMB !== undefined && Number(p.maxMB) > 0)
              ? Number(p.maxMB)
              : ((usageObj.max !== null && usageObj.max !== undefined && Number(usageObj.max) > 0) ? Number(usageObj.max) / 1048576 : null);
            var committedMB = (p.committedMB !== null && p.committedMB !== undefined)
              ? Number(p.committedMB)
              : ((usageObj.committed !== null && usageObj.committed !== undefined) ? Number(usageObj.committed) / 1048576 : null);
            var pct = (p.usagePercent !== null && p.usagePercent !== undefined)
              ? Number(p.usagePercent)
              : ((usedMB !== null && maxMB !== null && maxMB > 0) ? (usedMB / maxMB) * 100 : null);

            var fillCls = pct !== null ? (pct >= 90 ? 'is-high' : (pct >= 75 ? 'is-warn' : 'is-ok')) : 'is-muted';
            var detailStr = '未上报明细';
            if (usedMB !== null && maxMB !== null && maxMB > 0) {
              detailStr = fmt(usedMB, 1, ' MB') + ' / ' + fmt(maxMB, 1, ' MB') + ' (' + fmt(pct, 1, '%') + ')';
            } else if (usedMB !== null) {
              detailStr = '已用 ' + fmt(usedMB, 1, ' MB') + (committedMB !== null ? ' / 已提交 ' + fmt(committedMB, 1, ' MB') : '');
            } else if (committedMB !== null) {
              detailStr = '已提交 ' + fmt(committedMB, 1, ' MB');
            }
            var barPct = pct !== null ? Math.min(100, Math.max(0, pct)) : 0;

            return '<div class="pool-item">' +
              '<div class="pool-head"><span class="pool-name">' + esc(p.name || 'Memory Pool') + '</span><span class="pool-val">' + esc(detailStr) + '</span></div>' +
              '<div class="pool-bar-track"><div class="pool-bar-fill ' + fillCls + '" style="width:' + barPct.toFixed(1) + '%"></div></div>' +
            '</div>';
          }).join('') +
          '</div>';
      }

      var collectorsHtml = '';
      var allCols = [];
      if (gc.platform && Array.isArray(gc.platform.collectors)) {
        allCols = allCols.concat(gc.platform.collectors);
      }
      if (gc.system && Array.isArray(gc.system.collectors)) {
        allCols = allCols.concat(gc.system.collectors);
      }
      if (allCols.length) {
        collectorsHtml =
          '<h4 class="sub-heading">GC 双口径分离统计（采样/开服增量 vs JVM 累计）</h4>' +
          '<div class="table-scroll"><table class="mc-table"><thead><tr><th>收集器</th><th>统计口径</th><th>次数</th><th>平均耗时</th><th>平均间隔</th></tr></thead><tbody>' +
          allCols.map(function (g) {
            var scopeCls = g.scope === 'sample' ? 'badge-info' : (g.scope === 'post_startup' ? 'badge-warn' : 'badge-muted');
            return '<tr><td>' + esc(g.name) + '</td><td><span class="mc-badge ' + scopeCls + '">' + esc(g.scope) + '</span></td>' +
              '<td>' + esc(g.collections) + '</td><td>' + fmt(g.avgTimeMs, 2, ' ms') + '</td><td>' +
              (g.avgFrequencyMs ? fmt(g.avgFrequencyMs / 1000, 1, ' s') : '-') + '</td></tr>';
          }).join('') +
          '</tbody></table></div>';
      } else {
        collectorsHtml = '<div class="empty-tip">当前报告未包含 GC 收集器统计数据。</div>';
      }

      bodySlot.innerHTML =
        '<div class="audit-meta-grid">' +
          '<div><span class="meta-k">Java / OS</span><span class="meta-v">' + esc(java.version || '-') + (vmLabel ? ' (' + esc(vmLabel) + ')' : '') + ' · ' + esc(os.name || '-') + ' ' + esc(os.arch || '') + '</span></div>' +
          '<div><span class="meta-k">CPU / 物理内存</span><span class="meta-v">' + esc(cpu.modelName || (cpu.threads ? cpu.threads + ' 核' : '-')) + ' · ' + fmt(phys.totalMB, 0, ' MB') + '</span></div>' +
          '<div class="span-full"><span class="meta-k">JVM 启动参数</span><code class="meta-code">' + esc((java.vmArgs || []).join(' ') || '未上报 vmArgs') + '</code></div>' +
        '</div>' +
        allocHtml +
        poolsHtml +
        '<div class="audit-list">' +
        (jvmChecks.length ? jvmChecks.map(renderAuditCheckItem).join('') : '<div class="empty-tip">未触发 JVM 启动参数异常规则。</div>') +
        '</div>' +
        collectorsHtml;
    } else if (state.activeAuditTab === 'config') {
      var cfgChecks = checks.filter(function (c) { return c.category === 'config'; });
      var rawConfigs = norm.serverConfigurations || {};
      var cfgFiles = Object.keys(rawConfigs);
      bodySlot.innerHTML =
        '<div class="audit-list">' +
        (cfgChecks.length ? cfgChecks.map(renderAuditCheckItem).join('') : '<div class="empty-tip">已检查服务端配置，未发现明显的偏高或风险项（或报告未携带配置详情）。</div>') +
        '</div>' +
        (cfgFiles.length ? '<h4 class="sub-heading">捕获到的服务端配置文件（' + cfgFiles.length + ' 份）</h4><div class="sample-row">' +
          cfgFiles.map(function (f) { return '<code>' + esc(f) + '</code>'; }).join('') + '</div>' : '');
    } else if (state.activeAuditTab === 'entity') {
      var world = norm.world || {};
      var entityCounts = world.entityCounts || {};
      var typeEntries = Object.keys(entityCounts);
      var totalEnt = Number(world.totalEntities || 0);
      var hotChunks = Array.isArray(world.hotChunks) ? world.hotChunks : [];

      var typesHtml = typeEntries.length
        ? '<div class="table-scroll"><table class="mc-table"><thead><tr><th>实体类型</th><th>数量</th><th>占比</th></tr></thead><tbody>' +
          typeEntries.slice(0, 15).map(function (k) {
            var cnt = Number(entityCounts[k] || 0);
            var ratio = totalEnt > 0 ? ((cnt / totalEnt) * 100).toFixed(1) + '%' : '-';
            return '<tr><td><code>' + esc(k) + '</code></td><td>' + esc(cnt) + '</td><td>' + esc(ratio) + '</td></tr>';
          }).join('') + '</tbody></table></div>'
        : '<div class="empty-tip">无实体分布统计数据。</div>';

      var chunksHtml = hotChunks.length
        ? '<div class="audit-list">' + hotChunks.slice(0, 5).map(function (hc) {
            var topStr = Object.keys(hc.entityCounts || {}).slice(0, 4).map(function (k) {
              return k + '=' + hc.entityCounts[k];
            }).join(', ');
            return '<div class="audit-item status-' + (hc.totalEntities >= 80 ? 'warn' : 'ok') + '">' +
              '<div class="audit-item-head"><strong>[' + esc(hc.world) + '] 区块 (' + esc(hc.x) + ', ' + esc(hc.z) + ')</strong>' +
              '<span>方块坐标约 (' + esc(hc.x * 16) + ', ' + esc(hc.z * 16) + ') · 共 ' + esc(hc.totalEntities) + ' 实体</span></div>' +
              '<div class="audit-advice">构成：<code>' + esc(topStr || '-') + '</code></div>' +
            '</div>';
          }).join('') + '</div>'
        : '<div class="empty-tip">未检测到异常聚集的热点区块。</div>';

      bodySlot.innerHTML =
        '<h4 class="sub-heading">全局 Top 实体类型（总计 ' + esc(world.totalEntities !== null && world.totalEntities !== undefined ? world.totalEntities : '-') + '）</h4>' +
        typesHtml +
        '<h4 class="sub-heading">高密度实体区块 Top 5</h4>' +
        chunksHtml;
    } else if (state.activeAuditTab === 'heap') {
      var heap = norm.heap || rule.heapAnalysis || null;
      if (!heap || !heap.hasEntries) {
        bodySlot.innerHTML = '<div class="empty-tip">当前报告未包含 Heap 内存快照直方图。如需排查内存泄漏，请在服务器执行 <code>/spark heapsummary</code>。</div>';
        return;
      }
      var topEntries = Array.isArray(heap.topEntries) ? heap.topEntries : [];
      var totalBytes = Number(heap.totalBytes || 1);
      bodySlot.innerHTML =
        '<div class="heap-banner">Heap 快照共 ' + esc(heap.entryCount) + ' 类对象，总计 ' + fmt(heap.totalMB, 2, ' MB') + '（' + esc(heap.totalInstances) + ' 个实例）。直方图仅代表占比分布，需结合多次采样确认增长趋势。</div>' +
        '<div class="table-scroll"><table class="mc-table"><thead><tr><th>#</th><th>对象类型</th><th>实例数</th><th>占用内存</th><th>风险线索</th></tr></thead><tbody>' +
        topEntries.slice(0, 20).map(function (e, idx) {
          var pct = totalBytes > 0 ? Math.min(100, (Number(e.size || 0) / totalBytes) * 100) : Number(e.percent || 0);
          return '<tr><td>' + esc(e.order || (idx + 1)) + '</td><td><code>' + esc(e.displayType || e.type) + '</code></td>' +
            '<td>' + Number(e.instances || 0).toLocaleString() + '</td>' +
            '<td><div class="heap-bar-wrap"><div class="heap-bar" style="width:' + pct.toFixed(1) + '%"></div><span>' + fmt(e.sizeMB, 2, ' MB') + ' (' + fmt(e.percent, 1, '%') + ')</span></div></td>' +
            '<td>' + (e.leakRisk ? '<span class="mc-badge badge-' + esc(e.leakRisk) + '">' + esc(e.leakRisk.toUpperCase()) + '</span> ' + esc(e.leakReason || '') : '-') + '</td></tr>';
        }).join('') +
        '</tbody></table></div>';
    }
  }

  function renderAuditCheckItem(c) {
    var esc = window.SparkApp.esc;
    var badgeLabel = c.status === 'ok' ? '正常' : (c.status === 'critical' ? '严重' : (c.status === 'warn' ? '建议调优' : '提示'));
    return '<div class="audit-item status-' + esc(c.status) + '">' +
      '<div class="audit-item-head">' +
        '<span><code>' + esc(c.source) + '</code> → <strong>' + esc(c.title || c.key) + '</strong></span>' +
        '<span class="mc-badge badge-' + esc(c.status) + '">' + esc(badgeLabel) + '</span>' +
      '</div>' +
      '<div class="audit-val">当前：<code>' + esc(c.actual) + '</code> · 建议：<code>' + esc(c.recommended) + '</code></div>' +
      '<div class="audit-advice">' + esc(c.recommendation || c.description || '') + '</div>' +
    '</div>';
  }

  function renderEvidenceAndFixes() {
    var r = state.report;
    var esc = window.SparkApp.esc;
    var diag = r.diagnosis || {};
    var ai = r.aiResult || null;
    var rule = r.ruleAnalysis || {};

    var fixSlot = window.SparkApp.qs('[data-slot="fix-plan-panel"]');
    if (fixSlot) {
      var fixes = (ai && Array.isArray(ai.fix_plan) && ai.fix_plan.length)
        ? ai.fix_plan.map(function (f) {
            return {
              priority: f.priority,
              title: f.action,
              badge: f.expected_effect || (f.risk ? '风险 ' + f.risk : '推荐'),
              detail: f.expected_effect ? ('预期效果：' + f.expected_effect + '（难度：' + (f.difficulty || 'medium') + ' / 风险：' + (f.risk || 'low') + '）') : '',
              steps: []
            };
          })
        : (Array.isArray(diag.actions) ? diag.actions.map(function (a) {
            return {
              priority: a.priority,
              title: a.title,
              badge: a.risk ? ('风险 ' + a.risk) : '建议',
              detail: (a.appliesWhen ? a.appliesWhen + ' · ' : '') + (a.location || ''),
              steps: Array.isArray(a.steps) ? a.steps : []
            };
          }) : []);

      var cmds = (ai && Array.isArray(ai.retest_commands) && ai.retest_commands.length)
        ? ai.retest_commands
        : (Array.isArray(rule.recommendedCommands) ? rule.recommendedCommands : []);

      var fixesHtml = fixes.length
        ? fixes.map(function (f) {
            var stepsHtml = f.steps.length
              ? '<ul class="fix-steps">' + f.steps.map(function (s) { return '<li>' + esc(s) + '</li>'; }).join('') + '</ul>'
              : '';
            return '<div class="fix-card">' +
              '<div class="fix-head"><span class="fix-prio">P' + esc(f.priority) + '</span><strong>' + esc(f.title) + '</strong><span class="mc-badge badge-info">' + esc(f.badge) + '</span></div>' +
              (f.detail ? '<div class="fix-body">' + esc(f.detail) + '</div>' : '') +
              stepsHtml +
            '</div>';
          }).join('')
        : '<div class="empty-tip">当前无紧急修复动作。</div>';

      var cmdsHtml = cmds.length
        ? '<div class="cmd-list">' + cmds.map(function (cmd) {
            return '<div class="cmd-row"><div><code>' + esc(cmd) + '</code></div>' +
              '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" data-copy-cmd="' + esc(cmd) + '">复制命令</button></div>';
          }).join('') + '</div>'
        : '';

      fixSlot.innerHTML = fixesHtml + (cmdsHtml ? '<h4 class="sub-heading">官方合法复测命令</h4>' + cmdsHtml : '');
      window.SparkApp.qsa('[data-copy-cmd]', fixSlot).forEach(function (btn) {
        btn.addEventListener('click', function () {
          window.SparkApp.copyText(btn.getAttribute('data-copy-cmd'), '已复制复测命令');
        });
      });
    }

    var evSlot = window.SparkApp.qs('[data-slot="ai-evidence-panel"]');
    if (evSlot) {
      var evItems = Array.isArray(diag.evidence) ? diag.evidence : (Array.isArray(rule.evidence) ? rule.evidence : []);
      var limitations = []
        .concat(Array.isArray(rule.limitations) ? rule.limitations : [])
        .concat(ai && Array.isArray(ai.missing_information) ? ai.missing_information : []);

      var evHtml = evItems.length
        ? evItems.map(function (ev) {
            return '<div class="ev-card">' +
              '<div class="ev-top"><span class="mc-badge badge-' + esc(ev.confidence || 'low') + '">' + esc((ev.category || 'metric').toUpperCase()) + ' · ' + esc(ev.confidence || 'low') + '</span><code>' + esc(ev.id) + '</code></div>' +
              '<div class="ev-title">' + esc(ev.title) + '</div>' +
              '<div class="ev-detail">' + esc(ev.detail) + '</div>' +
            '</div>';
          }).join('')
        : '<div class="empty-tip">暂无结构化证据条目。</div>';

      if (limitations.length) {
        evHtml += '<h4 class="sub-heading">数据边界与局限提示</h4><div class="mc-alert mc-alert-info"><ul style="margin-left:16px;">' +
          limitations.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('') +
          '</ul></div>';
      }

      evSlot.innerHTML = evHtml;
    }
  }

  function renderMarkdownSection() {
    var mdSlot = window.SparkApp.qs('[data-slot="markdown-report"]');
    if (!mdSlot) return;
    mdSlot.innerHTML = window.SparkMarkdown.render(state.report.markdownReport || '');
    window.SparkMarkdown.bindCopyButtons(mdSlot);
  }

  function initReportPage() {
    var root = window.SparkApp.qs('#report-root');
    if (!root) return;

    var reportId = root.getAttribute('data-report-id') || '';
    var loadingBox = window.SparkApp.qs('#report-loading');
    var errorBox = window.SparkApp.qs('#report-error');
    var contentBox = window.SparkApp.qs('#report-content');

    if (!reportId) {
      if (loadingBox) loadingBox.style.display = 'none';
      if (errorBox) {
        errorBox.style.display = 'block';
        errorBox.innerHTML = '<div class="mc-alert mc-alert-error">缺少有效的报告 ID。</div><a class="mc-btn mc-btn-primary" href="/">返回首页</a>';
      }
      return;
    }

    window.SparkApp.qsa('[data-diag-mode]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        state.diagMode = btn.getAttribute('data-diag-mode') || 'beginner';
        if (state.report) renderBanner();
      });
    });

    window.SparkApp.apiFetch('/api/public/reports/' + encodeURIComponent(reportId))
      .then(function (data) {
        if (data.status === 'pending' || data.status === 'processing') {
          window.location.href = '/analyze/' + encodeURIComponent(reportId);
          return;
        }
        if (data.status === 'failed') {
          if (loadingBox) loadingBox.style.display = 'none';
          if (errorBox) {
            errorBox.style.display = 'block';
            errorBox.innerHTML =
              '<div class="mc-card"><div class="mc-alert mc-alert-error"><strong>报告分析失败（' +
              window.SparkApp.esc(data.errorCode || 'FAILED') + '）：</strong>' +
              window.SparkApp.esc(data.errorMessage || '未知错误') + '</div>' +
              '<a class="mc-btn mc-btn-primary" href="/">返回首页重新分析</a></div>';
          }
          return;
        }

        state.report = data;
        var norm = data.normalizedSummary || {};
        var threads = (norm.profiler && Array.isArray(norm.profiler.threads)) ? norm.profiler.threads : [];
        if (threads.length && Array.isArray(threads[0].tree)) {
          window.SparkCallTree.autoExpandTop(threads[0].tree, state.expandedNodes, 2);
        }

        window.SparkApp.history.saveRecentReport({
          reportId: data.reportId,
          sparkCode: data.sparkCode,
          reportType: data.reportType,
          severity: data.severity,
          summary: data.summary,
          platform: norm.server ? norm.server.platform : '',
          createdAt: data.createdAt
        });

        var mdBtn = window.SparkApp.qs('#download-md-btn');
        if (mdBtn) mdBtn.href = '/api/public/reports/' + encodeURIComponent(reportId) + '/markdown';

        var cmpBtn = window.SparkApp.qs('#goto-compare-btn');
        if (cmpBtn) cmpBtn.href = '/compare?before=' + encodeURIComponent(reportId);

        if (loadingBox) loadingBox.style.display = 'none';
        if (contentBox) contentBox.style.display = 'block';

        renderBanner();
        renderKpis();
        renderTimelineAndTree();
        renderAuditPanel();
        renderEvidenceAndFixes();
        renderMarkdownSection();
      })
      .catch(function (err) {
        if (loadingBox) loadingBox.style.display = 'none';
        if (errorBox) {
          errorBox.style.display = 'block';
          errorBox.innerHTML =
            '<div class="mc-card"><div class="mc-alert mc-alert-error">' +
            window.SparkApp.esc(err.message || '加载报告失败') + '</div>' +
            '<a class="mc-btn mc-btn-primary" href="/">返回首页</a></div>';
        }
      });
  }

  document.addEventListener('DOMContentLoaded', initReportPage);
})(window, document);
