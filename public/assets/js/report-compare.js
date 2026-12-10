(function (window, document) {
  'use strict';

  var COND_LABELS = {
    schemaVersion: '数据结构版本 (schemaVersion)',
    reportType: '报告类型 (reportType)',
    samplerMode: '采样模式 (samplerMode)',
    aggregation: '聚合器类型 (aggregation)',
    interval: '采样间隔 (interval)',
    platform: '服务端平台 (platform)',
    minecraftVersion: 'Minecraft 版本',
    durationSeconds: '采样持续时长 (s)',
    players: '在线玩家数',
    entities: '世界实体总数',
    windowCoverage: '分时窗口覆盖数',
    treeCompleteness: '调用树完整性'
  };

  var METRIC_META = {
    tpsLatest: { label: '最新 TPS', higherBetter: true, digits: 2 },
    tpsMean: { label: '平均 TPS', higherBetter: true, digits: 2 },
    msptMean: { label: '平均 MSPT', higherBetter: false, digits: 2 },
    msptMedian: { label: '中位数 MSPT', higherBetter: false, digits: 2 },
    msptP95: { label: 'P95 MSPT', higherBetter: false, digits: 2 },
    msptMax: { label: '最大尖刺 MSPT', higherBetter: false, digits: 2 },
    heapUsedMB: { label: '堆已用内存', higherBetter: false, digits: 1 },
    heapUsagePercent: { label: '堆使用率', higherBetter: false, digits: 1 },
    allocMBSLast1m: { label: '1m 内存分配速率', higherBetter: false, digits: 1 },
    totalEntities: { label: '世界实体总数', higherBetter: false, digits: 0 },
    gcSampleCollections: { label: '采样期 GC 次数', higherBetter: false, digits: 0 },
    gcSampleEstimatedMs: { label: '采样期 GC 估算耗时', higherBetter: false, digits: 1 }
  };

  var COND_STATUS_LABEL = {
    match: { text: '一致', cls: 'badge-match' },
    mismatch_limited: { text: '存在差异', cls: 'badge-warn' },
    mismatch_critical: { text: '关键冲突', cls: 'badge-critical' },
    missing: { text: '缺失', cls: 'badge-muted' }
  };

  var RESULT_BADGE = {
    improved: { text: '指标明显改善', cls: 'badge-pass' },
    worsened: { text: '指标出现回退', cls: 'badge-high' },
    no_clear_change: { text: '无显著变化', cls: 'badge-info' },
    incomparable: { text: '口径不可比', cls: 'badge-warn' }
  };

  function fmtVal(v, digits, unit) {
    if (v === null || v === undefined || isNaN(Number(v))) return '-';
    var n = digits !== undefined ? Number(v).toFixed(digits) : String(v);
    return unit ? n + ' ' + unit : n;
  }

  function renderComparison(container, cmp) {
    var esc = window.SparkApp.esc;
    var resInfo = RESULT_BADGE[cmp.result] || RESULT_BADGE.no_clear_change;
    var conds = Array.isArray(cmp.conditions) ? cmp.conditions : [];
    var metricsObj = cmp.metrics || {};
    var methods = Array.isArray(cmp.methods) ? cmp.methods : [];
    var limitations = Array.isArray(cmp.limitations) ? cmp.limitations : [];

    var metricRows = Object.keys(metricsObj).map(function (key) {
      var m = metricsObj[key];
      if (!m) return '';
      var meta = METRIC_META[key] || { label: key, higherBetter: false, digits: 2 };
      var delta = m.delta;
      var deltaCls = 'delta-neutral';
      var deltaStr = '-';
      if (delta !== null && delta !== undefined && !isNaN(Number(delta))) {
        var dNum = Number(delta);
        deltaStr = (dNum > 0 ? '+' : '') + dNum.toFixed(meta.digits) + (m.unit ? ' ' + m.unit : '');
        if (Math.abs(dNum) >= 0.01) {
          var improved = meta.higherBetter ? dNum > 0 : dNum < 0;
          deltaCls = improved ? 'delta-improved' : 'delta-worsened';
        }
      }
      return '<tr><td>' + esc(meta.label) + '</td><td>' + esc(fmtVal(m.before, meta.digits, m.unit)) + '</td>' +
        '<td><b>' + esc(fmtVal(m.after, meta.digits, m.unit)) + '</b></td>' +
        '<td><span class="' + deltaCls + '">' + esc(deltaStr) + '</span></td></tr>';
    }).join('');

    var methodRows = methods.length
      ? methods.map(function (m) {
          var d = Number(m.deltaSelfPercent || 0);
          var cls = Math.abs(d) < 0.2 ? 'delta-neutral' : (d < 0 ? 'delta-improved' : 'delta-worsened');
          var dStr = (d > 0 ? '+' : '') + d.toFixed(2) + '%';
          return '<tr><td><code>' + esc(m.name) + '</code></td><td>' + esc(m.source) + '</td>' +
            '<td>' + Number(m.beforeSelfPercent || 0).toFixed(2) + '%</td>' +
            '<td><b>' + Number(m.afterSelfPercent || 0).toFixed(2) + '%</b></td>' +
            '<td><span class="' + cls + '">' + esc(dStr) + '</span></td></tr>';
        }).join('')
      : '<tr><td colspan="5" class="empty-tip">未检测到显著变化的主线程热点方法。</td></tr>';

    container.innerHTML =
      '<div class="mc-card compare-hero">' +
        '<div class="compare-pair">' +
          '<div class="compare-chip"><span>优化前</span><code>' + esc((cmp.before && (cmp.before.sparkCode || cmp.before.reportId)) || '-') + '</code></div>' +
          '<span>→</span>' +
          '<div class="compare-chip is-after"><span>优化后</span><code>' + esc((cmp.after && (cmp.after.sparkCode || cmp.after.reportId)) || '-') + '</code></div>' +
          '<span class="mc-badge ' + resInfo.cls + '">' + esc(resInfo.text) + '</span>' +
          '<span class="mc-badge badge-muted">可比性：' + esc(cmp.comparability || 'unknown') + '</span>' +
        '</div>' +
        '<p class="compare-summary">' + esc(cmp.summary || '') + '</p>' +
        (limitations.length ? '<div class="mc-alert mc-alert-info" style="margin-top:12px;margin-bottom:0;"><ul style="margin-left:16px;">' +
          limitations.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('') + '</ul></div>' : '') +
      '</div>' +
      '<div class="compare-grid">' +
        '<div class="mc-card">' +
          '<h3 class="card-title" style="margin-bottom:12px;">控制条件一致性校验</h3>' +
          '<div class="cond-list">' +
          conds.map(function (c) {
            var st = COND_STATUS_LABEL[c.status] || COND_STATUS_LABEL.missing;
            return '<div class="cond-row">' +
              '<span class="mc-badge ' + st.cls + '">' + esc(st.text) + '</span>' +
              '<div><strong>' + esc(COND_LABELS[c.key] || c.key) + '</strong>' +
              '<div class="cond-detail">前：<code>' + esc(c.before === null || c.before === undefined ? '-' : c.before) + '</code> · 后：<code>' + esc(c.after === null || c.after === undefined ? '-' : c.after) + '</code></div></div>' +
            '</div>';
          }).join('') +
          '</div>' +
        '</div>' +
        '<div class="mc-card">' +
          '<h3 class="card-title" style="margin-bottom:12px;">核心健康指标差值</h3>' +
          '<div class="table-scroll"><table class="mc-table"><thead><tr><th>指标</th><th>优化前</th><th>优化后</th><th>变化</th></tr></thead><tbody>' +
          metricRows +
          '</tbody></table></div>' +
        '</div>' +
      '</div>' +
      '<div class="mc-card">' +
        '<h3 class="card-title" style="margin-bottom:12px;">主线程关键方法自耗时（Self%）变化</h3>' +
        '<div class="table-scroll"><table class="mc-table"><thead><tr><th>方法</th><th>来源</th><th>优化前 Self%</th><th>优化后 Self%</th><th>差值</th></tr></thead><tbody>' +
        methodRows +
        '</tbody></table></div>' +
      '</div>';
  }

  function initComparePage() {
    var root = window.SparkApp.qs('#compare-root');
    if (!root) return;

    var beforeInput = window.SparkApp.qs('#compare-before-input');
    var afterInput = window.SparkApp.qs('#compare-after-input');
    var beforePick = window.SparkApp.qs('#compare-before-pick');
    var afterPick = window.SparkApp.qs('#compare-after-pick');
    var form = window.SparkApp.qs('#compare-form');
    var resultSlot = window.SparkApp.qs('#compare-result-slot');
    var errSlot = window.SparkApp.qs('#compare-error-slot');

    var history = window.SparkApp.history.getRecentReports();
    var optsHtml = '<option value="">-- 从本地最近记录选择 --</option>' +
      history.map(function (h) {
        return '<option value="' + window.SparkApp.esc(h.reportId) + '">' +
          window.SparkApp.esc((h.sparkCode || h.reportId.slice(0, 8)) + ' (' + h.reportType + ' · ' + window.SparkApp.severityLabel(h.severity) + ')') +
        '</option>';
      }).join('');

    if (beforePick) {
      beforePick.innerHTML = optsHtml;
      beforePick.addEventListener('change', function () {
        if (beforePick.value && beforeInput) beforeInput.value = beforePick.value;
      });
    }
    if (afterPick) {
      afterPick.innerHTML = optsHtml;
      afterPick.addEventListener('change', function () {
        if (afterPick.value && afterInput) afterInput.value = afterPick.value;
      });
    }

    function runCompare(bId, aId) {
      if (errSlot) errSlot.innerHTML = '';
      if (!bId || !aId || bId === aId) {
        if (errSlot) errSlot.innerHTML = '<div class="mc-alert mc-alert-error">请填写两份不同的有效报告 UUID。</div>';
        return;
      }
      if (resultSlot) resultSlot.innerHTML = '<div class="mc-card empty-tip">正在计算同口径复测对比...</div>';

      window.SparkApp.apiFetch('/api/public/reports/compare?before=' + encodeURIComponent(bId) + '&after=' + encodeURIComponent(aId))
        .then(function (data) {
          renderComparison(resultSlot, data);
        })
        .catch(function (err) {
          if (resultSlot) resultSlot.innerHTML = '';
          if (errSlot) errSlot.innerHTML = '<div class="mc-alert mc-alert-error">' + window.SparkApp.esc(err.message || '对比失败') + '</div>';
        });
    }

    if (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var bVal = beforeInput ? beforeInput.value.trim() : '';
        var aVal = afterInput ? afterInput.value.trim() : '';
        runCompare(bVal, aVal);
      });
    }

    var initBefore = (beforeInput && beforeInput.value.trim()) || root.getAttribute('data-before') || '';
    var initAfter = (afterInput && afterInput.value.trim()) || root.getAttribute('data-after') || '';
    if (initBefore && initAfter) {
      runCompare(initBefore, initAfter);
    }
  }

  document.addEventListener('DOMContentLoaded', initComparePage);
})(window, document);
