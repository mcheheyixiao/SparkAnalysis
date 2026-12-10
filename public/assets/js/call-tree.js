(function (window) {
  'use strict';

  var VANILLA_SOURCES = {
    minecraft: true,
    paper: true,
    spigot: true,
    java: true,
    library: true,
    forge: true,
    neoforge: true,
    fabric: true,
    unknown: true
  };

  function getWindowWeight(node, winIdx) {
    var list = node && node.windowWeights;
    if (!Array.isArray(list) || winIdx === null || winIdx === undefined) return null;
    for (var i = 0; i < list.length; i++) {
      var item = list[i];
      if (item && typeof item === 'object' && Number(item.window) === winIdx) {
        return item;
      }
    }
    return (list[winIdx] && typeof list[winIdx] === 'object' && list[winIdx].window === undefined) ? list[winIdx] : null;
  }

  function calcNodeMetrics(node, winIdx, winObj, mode) {
    if (winIdx !== null && winIdx !== undefined) {
      var w = getWindowWeight(node, winIdx);
      if (w) {
        var totalPct = Number(w.percent || 0);
        var selfPct = Number(w.selfPercent || 0);
        var mspt = null;
        if (mode !== 'allocation' && winObj && Number(winObj.ticks) > 0 && w.value !== undefined) {
          mspt = Number(w.value) / Number(winObj.ticks);
        }
        return {
          totalPercent: totalPct,
          selfPercent: selfPct,
          msPerTick: mspt,
          totalValue: Number(w.value || 0)
        };
      }
      if (Array.isArray(node.windowWeights) && node.windowWeights.length > 0) {
        return {
          totalPercent: 0,
          selfPercent: 0,
          msPerTick: mode === 'allocation' ? null : 0,
          totalValue: 0
        };
      }
    }
    return {
      totalPercent: Number(node.totalPercent || 0),
      selfPercent: Number(node.selfPercent || 0),
      msPerTick: node.msPerTick !== null && node.msPerTick !== undefined ? Number(node.msPerTick) : null,
      totalValue: Number(node.totalValue || 0)
    };
  }

  function matchesFilter(node, searchLower, srcFilter) {
    var full = ((node.className || '') + '.' + (node.methodName || '') + ' ' + (node.name || '') + ' ' + (node.source || '')).toLowerCase();
    var selfOk = (!searchLower || full.indexOf(searchLower) !== -1) && (srcFilter === 'all' || (node.source || 'unknown') === srcFilter);
    if (selfOk) return true;
    var children = Array.isArray(node.children) ? node.children : [];
    for (var i = 0; i < children.length; i++) {
      if (matchesFilter(children[i], searchLower, srcFilter)) return true;
    }
    return false;
  }

  function treeHasMsPerTick(nodes) {
    if (!Array.isArray(nodes) || !nodes.length) return false;
    for (var i = 0; i < nodes.length; i++) {
      var n = nodes[i];
      if (!n) continue;
      if (n.msPerTick !== null && n.msPerTick !== undefined) return true;
      if (Array.isArray(n.children) && n.children.length) {
        for (var j = 0; j < Math.min(n.children.length, 5); j++) {
          var c = n.children[j];
          if (c && c.msPerTick !== null && c.msPerTick !== undefined) return true;
        }
      }
    }
    return false;
  }

  function formatDurationMs(ms) {
    var val = Number(ms || 0);
    if (val <= 0) return '-';
    return val >= 1000 ? (val / 1000).toFixed(1) + 's' : Math.round(val) + 'ms';
  }

  function formatMetricValue(m, mode, hasMsPerTick) {
    if (mode === 'allocation') {
      var mb = m.totalValue / 1048576;
      return mb >= 0.1 ? mb.toFixed(1) + 'MB' : Math.round(m.totalValue / 1024) + 'KB';
    }
    if (hasMsPerTick && m.msPerTick !== null && m.msPerTick !== undefined) {
      return m.msPerTick.toFixed(2) + 'ms/t';
    }
    return formatDurationMs(m.totalValue);
  }

  function render(container, profiler, windows, state, onChange) {
    if (!container) return;
    var esc = window.SparkApp.esc;
    var threads = (profiler && Array.isArray(profiler.threads)) ? profiler.threads : [];

    if (!threads.length) {
      container.innerHTML = '<div class="empty-tip">当前报告未包含线程采样调用树数据（可能为 Health / Heap 报告或未开启 full 采集）。</div>';
      return;
    }

    var threadIdx = Math.min(state.selectedThreadIndex || 0, threads.length - 1);
    var thread = threads[threadIdx] || threads[0];
    var tree = Array.isArray(thread.tree) ? thread.tree : [];
    var mode = (profiler && profiler.mode) || 'execution';
    var winIdx = state.selectedWindowIndex !== undefined ? state.selectedWindowIndex : null;
    var winObj = (winIdx !== null && Array.isArray(windows)) ? windows[winIdx] : null;
    var isCurrentRender = thread.type === 'render' || /^render thread$/i.test(thread.name || '');
    var hasMsPerTick = mode !== 'allocation' && !isCurrentRender && treeHasMsPerTick(tree);

    var sourcesSet = { all: true };
    function collectSrc(nodes) {
      nodes.forEach(function (n) {
        if (n.source) sourcesSet[n.source] = true;
        if (Array.isArray(n.children)) collectSrc(n.children);
      });
    }
    collectSrc(tree);

    var threadTabs = threads.slice(0, 20).map(function (t, idx) {
      var isRender = t.type === 'render' || /^render thread$/i.test(t.name || '');
      var isMain = !isRender && (t.type === 'main' || /server thread/i.test(t.name || ''));
      var isIdle = !!t.idleOnly;
      var isProfiler = !!t.isProfilerThread;
      var labelVal = '';
      if (mode === 'allocation') {
        labelVal = (Number(t.totalValue || 0) / 1048576).toFixed(1) + 'MB';
      } else if (isIdle) {
        labelVal = '休眠';
      } else if (t.activePercent !== null && t.activePercent !== undefined && !isNaN(Number(t.activePercent))) {
        labelVal = '活跃 ' + Math.round(Number(t.activePercent)) + '%';
      } else {
        labelVal = formatDurationMs(t.totalValue);
      }
      var tabTitle = mode === 'allocation'
        ? '分配总量 ' + ((Number(t.totalValue || 0) / 1048576).toFixed(1)) + 'MB'
        : '采样窗口累计 ' + formatDurationMs(t.totalValue) + (t.activePercent !== undefined && t.activePercent !== null ? (' · 活跃 ' + Number(t.activePercent).toFixed(1) + '%') : '');
      var roleCls = isRender ? ' is-role-render' : (isMain ? ' is-role-main' : '');
      var idleCls = isIdle ? ' is-idle-thread' : (isProfiler ? ' is-profiler-thread' : '');
      var roleBadge = isRender
        ? '<em class="thread-role-badge role-render">渲染</em>'
        : (isMain ? '<em class="thread-role-badge role-main">主线程/集成服</em>' : (isProfiler ? '<em class="thread-role-badge role-profiler">采样器</em>' : (isIdle ? '<em class="thread-role-badge role-idle">休眠</em>' : '')));
      return '<button type="button" class="mc-pill-tab' + (idx === threadIdx ? ' is-active' : '') + roleCls + idleCls + '" data-thread-idx="' + idx + '" title="' + esc(tabTitle) + '">' +
        roleBadge + esc(t.name) + ' <span>' + esc(labelVal) + '</span></button>';
    }).join('');

    var sourceOptions = Object.keys(sourcesSet).map(function (s) {
      return '<option value="' + esc(s) + '" ' + (state.treeSource === s ? 'selected' : '') + '>' +
        (s === 'all' ? '全部来源' : esc(s)) + '</option>';
    }).join('');

    var searchLower = String(state.treeSearch || '').trim().toLowerCase();

    function sortNodes(nodes) {
      return nodes.slice().sort(function (a, b) {
        var ma = calcNodeMetrics(a, winIdx, winObj, mode);
        var mb = calcNodeMetrics(b, winIdx, winObj, mode);
        if (state.treeSort === 'self') {
          return (mb.selfPercent - ma.selfPercent) || (mb.totalPercent - ma.totalPercent);
        }
        if (state.treeSort === 'ms') {
          return (mb.totalValue - ma.totalValue) || (mb.totalPercent - ma.totalPercent);
        }
        return (mb.totalPercent - ma.totalPercent) || (mb.selfPercent - ma.selfPercent);
      });
    }

    function renderNodes(nodes, depth) {
      if (depth > 30) return '';
      return sortNodes(nodes).map(function (node) {
        if (!matchesFilter(node, searchLower, state.treeSource)) return '';
        var m = calcNodeMetrics(node, winIdx, winObj, mode);
        var children = Array.isArray(node.children) ? node.children : [];
        var hasChildren = children.length > 0;
        var nodeKey = String(node.id);
        var isExpanded = !!state.expandedNodes[nodeKey] || !!searchLower || state.treeSource !== 'all';
        var srcName = node.source || 'unknown';
        var srcBadgeCls = VANILLA_SOURCES[srcName] ? 'src-vanilla' : 'src-plugin';
        var isHotSelf = m.selfPercent >= 10.0;

        var displayMethod = node.className && node.methodName
          ? esc(node.className) + '.<b>' + esc(node.methodName) + '</b>'
          : '<b>' + esc(node.name || 'unknown') + '</b>';

        var html =
          '<div class="tree-row ' + (isHotSelf ? 'is-hot-self' : '') + '" style="--depth:' + depth + '">' +
            '<div class="tree-main">' +
              '<button type="button" class="tree-toggle ' + (hasChildren ? '' : 'is-leaf') + '" data-node-toggle="' + esc(nodeKey) + '">' +
                (hasChildren ? (isExpanded ? '▼' : '▶') : '·') +
              '</button>' +
              '<div class="tree-name-wrap">' +
                '<span class="tree-method">' + displayMethod + (node.lineNumber ? ':' + esc(node.lineNumber) : '') + '</span>' +
                '<span class="tree-source-tag ' + srcBadgeCls + '">' + esc(srcName) + '</span>' +
              '</div>' +
            '</div>' +
            '<div class="tree-metrics">' +
              '<div class="tree-bars" title="总占比 ' + m.totalPercent.toFixed(1) + '% / 自耗时 ' + m.selfPercent.toFixed(1) + '%">' +
                '<div class="bar-total" style="width:' + Math.min(100, Math.max(0, m.totalPercent)) + '%"></div>' +
                '<div class="bar-self" style="width:' + Math.min(100, Math.max(0, m.selfPercent)) + '%"></div>' +
              '</div>' +
              '<span class="metric-self ' + (isHotSelf ? 'is-hot' : '') + '">' + m.selfPercent.toFixed(1) + '%</span>' +
              '<span class="metric-total">' + m.totalPercent.toFixed(1) + '%</span>' +
              '<span class="metric-ms">' + esc(formatMetricValue(m, mode, hasMsPerTick)) + '</span>' +
            '</div>' +
          '</div>';

        if (hasChildren && isExpanded) {
          html += renderNodes(children, depth + 1);
        }
        return html;
      }).join('');
    }

    var sourcesHtml = '';
    if (Array.isArray(thread.sources) && thread.sources.length) {
      sourcesHtml = '<div class="sample-row" style="margin-bottom:12px;"><span>线程来源占比：</span>' +
        thread.sources.slice(0, 8).map(function (s) {
          return '<span class="mc-badge badge-muted">' + esc(s.name) + ' Self ' + Number(s.selfPercent || 0).toFixed(1) + '% / Total ' + Number(s.totalPercent || 0).toFixed(1) + '%</span>';
        }).join('') +
      '</div>';
    }

    var warnHtml = thread.treeIncomplete
      ? '<div class="mc-alert mc-alert-warn">该线程调用树存在截断或循环引用，部分深层节点已省略，比例仅供参考。</div>'
      : '';

    var hotSrc = (Array.isArray(thread.topSelfMethods) && thread.topSelfMethods.length)
      ? thread.topSelfMethods
      : (!thread.idleOnly && profiler && Array.isArray(profiler.topSelfMethods) ? profiler.topSelfMethods : []);
    var attrMethods = hotSrc.filter(function (m) {
      return m && m.attributionPath && String(m.attributionPath).trim() !== '';
    }).slice(0, 5);

    var attrBoxHtml = '';
    if (attrMethods.length) {
      var isCollapsed = !!state.attrCollapsed;
      attrBoxHtml =
        '<div class="hot-attr-box">' +
          '<button type="button" class="hot-attr-toggle" id="hot-attr-toggle-btn" aria-expanded="' + (!isCollapsed ? 'true' : 'false') + '">' +
            '<span>热点归因速览（Top ' + attrMethods.length + ' 自耗时方法与上游调用链）</span>' +
            '<span class="hot-attr-arrow">' + (isCollapsed ? '展开 ▸' : '收起 ▾') + '</span>' +
          '</button>' +
          (isCollapsed ? '' : '<div class="hot-attr-list">' + attrMethods.map(function (m, i) {
            var srcName = m.source || 'unknown';
            var srcCls = VANILLA_SOURCES[srcName] ? 'src-vanilla' : 'src-plugin';
            return '<div class="hot-attr-item">' +
              '<div class="hot-attr-head">' +
                '<div class="hot-attr-name-wrap">' +
                  '<span class="hot-attr-rank">#' + (i + 1) + '</span>' +
                  '<code class="hot-attr-method">' + esc(m.name || 'unknown') + '</code>' +
                  '<span class="tree-source-tag ' + srcCls + '">' + esc(srcName) + '</span>' +
                '</div>' +
                '<div class="hot-attr-pcts">' +
                  '<span class="metric-self is-hot">Self ' + Number(m.selfPercent || 0).toFixed(2) + '%</span>' +
                  '<span class="metric-total">Total ' + Number(m.totalPercent || 0).toFixed(2) + '%</span>' +
                '</div>' +
              '</div>' +
              '<div class="hot-attr-path">归因链：<code>' + esc(m.attributionPath) + '</code></div>' +
            '</div>';
          }).join('') + '</div>') +
        '</div>';
    }

    var bodyHtml = '';
    if (tree.length) {
      var rowsHtml = renderNodes(tree, 0) || '<div class="empty-tip">没有匹配当前筛选条件的方法节点。</div>';
      bodyHtml =
        '<div class="tree-head">' +
          '<span>方法调用路径 & 归属来源（共 ' + esc(thread.methodCount || 0) + ' 个索引节点）</span>' +
          '<span class="tree-head-cols"><span>占比条</span><span>Self%</span><span>Total%</span><span>' + (mode === 'allocation' ? '分配量' : (hasMsPerTick ? 'Tick耗时' : '采样累计')) + '</span></span>' +
        '</div>' +
        '<div class="tree-body">' + rowsHtml + '</div>';
    } else if (thread.idleOnly) {
      var activePct = (thread.activePercent !== null && thread.activePercent !== undefined)
        ? Number(thread.activePercent).toFixed(2) + '%'
        : null;
      bodyHtml =
        '<div class="tree-idle-notice">' +
          '<div class="tree-idle-title">该线程在采样期间全为等待/休眠，已折叠以减小报告体积</div>' +
          '<div class="tree-idle-meta">' +
            '<span>线程：<code>' + esc(thread.name || '-') + '</code></span>' +
            (activePct !== null ? '<span>非空闲占比：<b>' + esc(activePct) + '</b></span>' : '') +
            (thread.methodCount ? '<span>原始采样节点：' + esc(thread.methodCount) + '</span>' : '') +
          '</div>' +
        '</div>';
    } else if (Array.isArray(thread.topSelfMethods) && thread.topSelfMethods.length) {
      bodyHtml =
        '<div class="table-scroll"><table class="mc-table"><thead><tr><th>方法</th><th>来源</th><th>Self%</th><th>Total%</th></tr></thead><tbody>' +
        thread.topSelfMethods.map(function (m) {
          return '<tr><td><code>' + esc(m.name) + '</code></td><td>' + esc(m.source) + '</td><td><b>' + Number(m.selfPercent || 0).toFixed(2) + '%</b></td><td>' + Number(m.totalPercent || 0).toFixed(2) + '%</td></tr>';
        }).join('') +
        '</tbody></table></div>';
    } else {
      bodyHtml = '<div class="empty-tip">该线程暂无可展示的调用树节点。</div>';
    }

    container.innerHTML =
      warnHtml +
      '<div class="tree-controls">' +
        '<div class="tree-thread-tabs">' + threadTabs + '</div>' +
        '<div class="tree-filters">' +
          '<input type="text" class="mc-input mc-input-sm" id="tree-search-input" placeholder="搜索类名 / 方法 / 来源..." value="' + esc(state.treeSearch || '') + '" />' +
          '<select class="mc-select mc-select-sm" id="tree-source-select">' + sourceOptions + '</select>' +
          '<select class="mc-select mc-select-sm" id="tree-sort-select">' +
            '<option value="self" ' + (state.treeSort === 'self' ? 'selected' : '') + '>按 Self% 自耗时</option>' +
            '<option value="total" ' + (state.treeSort === 'total' ? 'selected' : '') + '>按 Total% 总占比</option>' +
            '<option value="ms" ' + (state.treeSort === 'ms' ? 'selected' : '') + '>按绝对耗时/量</option>' +
          '</select>' +
          '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" id="tree-expand-top-btn">重置展开</button>' +
        '</div>' +
      '</div>' +
      sourcesHtml +
      attrBoxHtml +
      bodyHtml;

    window.SparkApp.qsa('[data-thread-idx]', container).forEach(function (btn) {
      btn.addEventListener('click', function () {
        state.selectedThreadIndex = parseInt(btn.getAttribute('data-thread-idx'), 10) || 0;
        state.expandedNodes = {};
        if (threads[state.selectedThreadIndex] && Array.isArray(threads[state.selectedThreadIndex].tree)) {
          autoExpandTop(threads[state.selectedThreadIndex].tree, state.expandedNodes, 2);
        }
        onChange();
      });
    });

    window.SparkApp.qsa('[data-node-toggle]', container).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-node-toggle');
        if (!id) return;
        state.expandedNodes[id] = !state.expandedNodes[id];
        onChange();
      });
    });

    var searchInput = window.SparkApp.qs('#tree-search-input', container);
    if (searchInput) {
      searchInput.addEventListener('input', function () {
        state.treeSearch = searchInput.value;
        var pos = searchInput.selectionStart || 0;
        onChange();
        var next = window.SparkApp.qs('#tree-search-input', container);
        if (next) {
          next.focus();
          try { next.setSelectionRange(pos, pos); } catch (e) {}
        }
      });
    }

    var srcSel = window.SparkApp.qs('#tree-source-select', container);
    if (srcSel) {
      srcSel.addEventListener('change', function () {
        state.treeSource = srcSel.value;
        onChange();
      });
    }

    var sortSel = window.SparkApp.qs('#tree-sort-select', container);
    if (sortSel) {
      sortSel.addEventListener('change', function () {
        state.treeSort = sortSel.value;
        onChange();
      });
    }

    var resetBtn = window.SparkApp.qs('#tree-expand-top-btn', container);
    if (resetBtn) {
      resetBtn.addEventListener('click', function () {
        state.expandedNodes = {};
        autoExpandTop(tree, state.expandedNodes, 2);
        onChange();
      });
    }

    var attrBtn = window.SparkApp.qs('#hot-attr-toggle-btn', container);
    if (attrBtn) {
      attrBtn.addEventListener('click', function () {
        state.attrCollapsed = !state.attrCollapsed;
        onChange();
      });
    }
  }

  function autoExpandTop(nodes, map, maxDepth, depth) {
    var d = depth || 0;
    if (!Array.isArray(nodes) || !nodes.length || d > maxDepth) return;
    var first = nodes[0];
    if (first && first.id !== undefined) {
      map[String(first.id)] = true;
      autoExpandTop(first.children, map, maxDepth, d + 1);
    }
  }

  window.SparkCallTree = {
    render: render,
    autoExpandTop: autoExpandTop
  };
})(window);
