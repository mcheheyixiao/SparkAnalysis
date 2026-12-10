(function (window) {
  'use strict';

  function formatWindowLabel(w, idx) {
    if (w && w.startTime) {
      var d = new Date(Number(w.startTime));
      if (!isNaN(d.getTime())) {
        var hh = String(d.getHours()).padStart(2, '0');
        var mm = String(d.getMinutes()).padStart(2, '0');
        var ss = String(d.getSeconds()).padStart(2, '0');
        return '#' + (idx + 1) + ' ' + hh + ':' + mm + ':' + ss;
      }
    }
    return '#' + (idx + 1);
  }

  function normCpu(val) {
    if (val === null || val === undefined || isNaN(Number(val))) return null;
    var n = Number(val);
    return n <= 1.0 ? n * 100.0 : n;
  }

  function render(container, windows, options) {
    if (!container) return;
    var esc = window.SparkApp.esc;
    var list = Array.isArray(windows) ? windows : [];
    if (!list.length) {
      container.innerHTML = '<div class="empty-tip">当前报告未包含分时窗口统计数据（timeWindowStatistics）。</div>';
      return;
    }

    var opts = options || {};
    var series = opts.series || { tps: true, msptMedian: true, msptMax: true, cpu: false };
    var selectedIdx = opts.selectedIndex !== undefined ? opts.selectedIndex : null;

    var W = 880;
    var H = 236;
    var padL = 52;
    var padR = 52;
    var padT = 26;
    var padB = 34;
    var innerW = W - padL - padR;
    var innerH = H - padT - padB;
    var stepX = list.length > 1 ? innerW / (list.length - 1) : innerW;

    var dataMaxMspt = 0;
    list.forEach(function (w) {
      if (w.msptMax !== null && w.msptMax !== undefined) dataMaxMspt = Math.max(dataMaxMspt, Number(w.msptMax));
      if (w.msptMedian !== null && w.msptMedian !== undefined) dataMaxMspt = Math.max(dataMaxMspt, Number(w.msptMedian));
    });
    var gridSteps;
    var yAxisTop;
    if (dataMaxMspt <= 55) {
      yAxisTop = 60;
      gridSteps = [0, 20, 40, 60];
    } else if (dataMaxMspt <= 95) {
      yAxisTop = 100;
      gridSteps = [0, 25, 50, 75, 100];
    } else {
      var gridStep = Math.ceil(dataMaxMspt / 3 / 25) * 25;
      yAxisTop = gridStep * 3;
      gridSteps = [0, gridStep, gridStep * 2, yAxisTop];
    }

    function xPos(i) {
      if (list.length === 1) return padL + innerW / 2;
      if (list.length === 2) return i === 0 ? padL + innerW * 0.15 : padL + innerW * 0.85;
      return padL + i * stepX;
    }
    function yMspt(val) {
      return padT + innerH - Math.min(Number(val || 0), yAxisTop) / yAxisTop * innerH;
    }
    function yTps(val) {
      return padT + innerH - Math.min(Number(val || 0), 22) / 22 * innerH;
    }
    function yCpu(val) {
      return padT + innerH - Math.min(Number(val || 0), 100) / 100 * innerH;
    }

    function buildPath(pts) {
      var valid = pts.filter(function (p) { return p !== null; });
      if (!valid.length) return '';
      return valid.map(function (p, idx) {
        return (idx === 0 ? 'M' : 'L') + p[0].toFixed(1) + ',' + p[1].toFixed(1);
      }).join(' ');
    }

    var bands = list.map(function (w, i) {
      var isAnom = (w.msptMax !== null && Number(w.msptMax) >= 100) ||
        (w.msptMedian !== null && Number(w.msptMedian) >= 50) ||
        (w.tps !== null && Number(w.tps) < 18.5);
      var cx = xPos(i);
      var xLeft = i === 0 ? padL : (xPos(i - 1) + cx) / 2;
      var xRight = i === list.length - 1 ? (W - padR) : (cx + xPos(i + 1)) / 2;
      if (list.length === 1) {
        xLeft = Math.max(padL, cx - 80);
        xRight = Math.min(W - padR, cx + 80);
      }
      var isSel = selectedIdx === i;
      return '<rect class="svg-win-hit ' + (isAnom ? 'is-anomaly ' : '') + (isSel ? 'is-selected' : '') + '" ' +
        'data-win-idx="' + i + '" x="' + xLeft.toFixed(1) + '" y="' + padT + '" width="' + Math.max(8, xRight - xLeft).toFixed(1) + '" height="' + innerH + '" />';
    }).join('');

    var gridLines = gridSteps.map(function (v) {
      var y = yMspt(v);
      return '<line x1="' + padL + '" y1="' + y.toFixed(1) + '" x2="' + (W - padR) + '" y2="' + y.toFixed(1) + '" class="svg-grid-line" />' +
        '<text x="' + (padL - 8) + '" y="' + (y + 4).toFixed(1) + '" class="svg-axis-label" text-anchor="end">' + v + 'ms</text>';
    }).join('');

    var tpsLabels = [0, 10, 20].map(function (v) {
      var y = yTps(v);
      return '<text x="' + (W - padR + 8) + '" y="' + (y + 4).toFixed(1) + '" class="svg-axis-label svg-axis-tps" text-anchor="start">' + v + ' TPS</text>';
    }).join('');

    var paths = '';
    if (series.msptMax) {
      var dMax = buildPath(list.map(function (w, i) { return w.msptMax !== null ? [xPos(i), yMspt(w.msptMax)] : null; }));
      if (dMax) paths += '<path d="' + dMax + '" class="svg-line line-mspt-max" />';
    }
    if (series.msptMedian) {
      var dMed = buildPath(list.map(function (w, i) { return w.msptMedian !== null ? [xPos(i), yMspt(w.msptMedian)] : null; }));
      if (dMed) paths += '<path d="' + dMed + '" class="svg-line line-mspt-med" />';
    }
    if (series.tps) {
      var dTps = buildPath(list.map(function (w, i) { return w.tps !== null ? [xPos(i), yTps(w.tps)] : null; }));
      if (dTps) paths += '<path d="' + dTps + '" class="svg-line line-tps" />';
    }
    if (series.cpu) {
      var dCpu = buildPath(list.map(function (w, i) {
        var c = normCpu(w.cpuProcess);
        return c !== null ? [xPos(i), yCpu(c)] : null;
      }));
      if (dCpu) paths += '<path d="' + dCpu + '" class="svg-line line-cpu" />';
    }

    var labelEvery = list.length > 14 ? Math.ceil(list.length / 10) : 1;
    var showPointValues = list.length <= 4;
    var dots = list.map(function (w, i) {
      var cx = xPos(i).toFixed(1);
      var out = '';
      var anchor = list.length === 2 ? (i === 0 ? 'start' : 'end') : 'middle';
      var valDx = list.length === 2 ? (i === 0 ? 8 : -8) : 0;

      if (series.msptMax && w.msptMax !== null) {
        var yMax = yMspt(w.msptMax);
        out += '<circle cx="' + cx + '" cy="' + yMax.toFixed(1) + '" r="4" class="svg-dot dot-mspt-max" />';
        if (showPointValues) {
          out += '<text x="' + (Number(cx) + valDx).toFixed(1) + '" y="' + Math.max(padT + 10, yMax - 7).toFixed(1) + '" class="svg-val-label val-red" text-anchor="' + anchor + '">' + Number(w.msptMax).toFixed(1) + 'ms</text>';
        }
      }
      if (series.msptMedian && w.msptMedian !== null) {
        var yMed = yMspt(w.msptMedian);
        out += '<circle cx="' + cx + '" cy="' + yMed.toFixed(1) + '" r="4" class="svg-dot dot-mspt-med" />';
        if (showPointValues) {
          out += '<text x="' + (Number(cx) + valDx).toFixed(1) + '" y="' + Math.max(padT + 10, yMed - 7).toFixed(1) + '" class="svg-val-label val-gold" text-anchor="' + anchor + '">' + Number(w.msptMedian).toFixed(1) + 'ms</text>';
        }
      }
      if (series.tps && w.tps !== null) {
        var yT = yTps(w.tps);
        out += '<circle cx="' + cx + '" cy="' + yT.toFixed(1) + '" r="4" class="svg-dot dot-tps" />';
        if (showPointValues) {
          out += '<text x="' + (Number(cx) + valDx).toFixed(1) + '" y="' + (yT - 7).toFixed(1) + '" class="svg-val-label val-green" text-anchor="' + anchor + '">' + Number(w.tps).toFixed(2) + ' TPS</text>';
        }
      }
      var cVal = normCpu(w.cpuProcess);
      if (series.cpu && cVal !== null) {
        var yC = yCpu(cVal);
        out += '<circle cx="' + cx + '" cy="' + yC.toFixed(1) + '" r="3.5" class="svg-dot dot-cpu" />';
        if (showPointValues) {
          out += '<text x="' + (Number(cx) + valDx).toFixed(1) + '" y="' + Math.min(padT + innerH - 4, yC + 14).toFixed(1) + '" class="svg-val-label val-blue" text-anchor="' + anchor + '">CPU ' + cVal.toFixed(1) + '%</text>';
        }
      }

      if (i % labelEvery === 0 || i === list.length - 1) {
        var isAnom = (w.msptMax !== null && Number(w.msptMax) >= 100) || (w.tps !== null && Number(w.tps) < 18.5);
        out += '<text x="' + cx + '" y="' + (H - 10) + '" class="svg-axis-label ' + (isAnom ? 'is-anomaly-text' : '') + '" text-anchor="middle">' + esc(formatWindowLabel(w, i)) + '</text>';
      }
      return out;
    }).join('');

    var budgetY = yMspt(50);
    var togglesHtml = [
      { key: 'msptMax', label: 'MSPT 峰值', cls: 'leg-red' },
      { key: 'msptMedian', label: 'MSPT 中位数', cls: 'leg-gold' },
      { key: 'tps', label: 'TPS', cls: 'leg-green' },
      { key: 'cpu', label: '进程 CPU% (0-100%)', cls: 'leg-blue' }
    ].map(function (item) {
      return '<button type="button" class="chart-toggle ' + (series[item.key] ? 'is-active' : '') + '" data-chart-series="' + item.key + '">' +
        '<span class="legend-block ' + item.cls + '"></span>' + esc(item.label) + '</button>';
    }).join('');

    container.innerHTML =
      '<div class="chart-toolbar">' +
        '<div class="chart-toggles">' + togglesHtml + '</div>' +
        '<div class="chart-hint">点击任意采样窗口，下方调用树将按该时段窗口权重重新排序</div>' +
      '</div>' +
      '<div class="chart-svg-wrap">' +
        '<svg viewBox="0 0 ' + W + ' ' + H + '" class="mc-timeline-svg">' +
          gridLines +
          tpsLabels +
          '<line x1="' + padL + '" y1="' + budgetY.toFixed(1) + '" x2="' + (W - padR) + '" y2="' + budgetY.toFixed(1) + '" class="svg-budget-line" />' +
          '<text x="' + (padL + 6) + '" y="' + (budgetY - 5).toFixed(1) + '" class="svg-budget-text">50ms Tick 预算红线</text>' +
          bands +
          paths +
          dots +
        '</svg>' +
        '<div class="chart-tooltip" id="chart-tooltip"></div>' +
      '</div>';

    window.SparkApp.qsa('[data-chart-series]', container).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var key = btn.getAttribute('data-chart-series');
        series[key] = !series[key];
        if (typeof opts.onToggleSeries === 'function') {
          opts.onToggleSeries(series);
        } else {
          render(container, list, opts);
        }
      });
    });

    var tip = window.SparkApp.qs('#chart-tooltip', container);
    window.SparkApp.qsa('.svg-win-hit', container).forEach(function (rect) {
      var idx = parseInt(rect.getAttribute('data-win-idx'), 10);
      var w = list[idx];
      rect.addEventListener('mouseenter', function () {
        if (!tip) return;
        var cpuPct = normCpu(w.cpuProcess);
        var fmtCount = function (v) {
          return (v !== null && v !== undefined && Number(v) >= 0) ? String(v) : '-';
        };
        var durStr = (w.duration !== null && w.duration !== undefined && Number(w.duration) > 0)
          ? (' (' + (Number(w.duration) / 1000).toFixed(1) + 's)')
          : '';
        tip.innerHTML =
          '<strong>窗口 ' + esc(formatWindowLabel(w, idx)) + esc(durStr) + '</strong>' +
          '<div>TPS: <b>' + (w.tps !== null ? Number(w.tps).toFixed(2) : '-') + '</b>' +
          ' · MSPT 中位: <b>' + (w.msptMedian !== null ? Number(w.msptMedian).toFixed(1) + 'ms' : '-') + '</b>' +
          ' · 峰值: <b>' + (w.msptMax !== null ? Number(w.msptMax).toFixed(1) + 'ms' : '-') + '</b></div>' +
          '<div>CPU: ' + (cpuPct !== null ? cpuPct.toFixed(1) + '%' : '-') +
          ' · 玩家: ' + fmtCount(w.players) +
          ' · 实体: ' + fmtCount(w.entities) +
          ' · 区块: ' + fmtCount(w.chunks) + '</div>';
        tip.classList.add('is-visible');
      });
      rect.addEventListener('mousemove', function (e) {
        if (!tip) return;
        var wrapEl = window.SparkApp.qs('.chart-svg-wrap', container);
        if (!wrapEl) return;
        var wrap = wrapEl.getBoundingClientRect();
        var left = Math.min(Math.max(8, wrap.width - 250), Math.max(8, e.clientX - wrap.left + 12));
        tip.style.left = left + 'px';
        tip.style.top = '8px';
      });
      rect.addEventListener('mouseleave', function () {
        if (tip) tip.classList.remove('is-visible');
      });
      rect.addEventListener('click', function () {
        if (typeof opts.onSelectWindow === 'function') {
          opts.onSelectWindow(selectedIdx === idx ? null : idx);
        }
      });
    });
  }

  window.SparkTimelineChart = {
    render: render,
    formatWindowLabel: formatWindowLabel
  };
})(window);
