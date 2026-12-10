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

  function formatMetricValue(m, mode) {
    if (mode === 'allocation') {
      var mb = m.totalValue / 1048576;
      return mb >= 0.1 ? mb.toFixed(1) + 'MB' : Math.round(m.totalValue / 1024) + 'KB';
    }
    if (m.msPerTick !== null && m.msPerTick !== undefined) {
      return m.msPerTick.toFixed(2) + 'ms/t';
    }
    if (m.totalValue > 0) {
      return Math.round(m.totalValue) + 'ms';
    }
    return '-';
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

    var sourcesSet = { all: true };
    function collectSrc(nodes) {
      nodes.forEach(function (n) {
        if (n.source) sourcesSet[n.source] = true;
        if (Array.isArray(n.children)) collectSrc(n.children);
      });
    }
    collectSrc(tree);

    var threadTabs = threads.slice(0, 12).map(function (t, idx) {
      var labelVal = mode === 'allocation'
        ? ((Number(t.totalValue || 0) / 1048576).toFixed(1) + 'MB')
        : (Math.round(Number(t.totalValue || 0)) + 'ms');
      return '<button type="button" class="mc-pill-tab ' + (idx === threadIdx ? 'is-active' : '') + '" data-thread-idx="' + idx + '">' +
        esc(t.name) + ' <span>' + esc(labelVal) + '</span></button>';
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
              '<span class="metric-ms">' + esc(formatMetricValue(m, mode)) + '</span>' +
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

    var bodyHtml = '';
    if (tree.length) {
      var rowsHtml = renderNodes(tree, 0) || '<div class="empty-tip">没有匹配当前筛选条件的方法节点。</div>';
      bodyHtml =
        '<div class="tree-head">' +
          '<span>方法调用路径 & 归属来源（共 ' + esc(thread.methodCount || 0) + ' 个索引节点）</span>' +
          '<span class="tree-head-cols"><span>占比条</span><span>Self%</span><span>Total%</span><span>' + (mode === 'allocation' ? '分配量' : 'Tick耗时') + '</span></span>' +
        '</div>' +
        '<div class="tree-body">' + rowsHtml + '</div>';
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
