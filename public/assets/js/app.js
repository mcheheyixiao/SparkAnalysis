(function (window, document) {
  'use strict';

  var HISTORY_KEY = 'spark_recent_reports';
  var CSRF_STORAGE_KEY = 'spark_csrf_token';

  function esc(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function qs(sel, root) {
    return (root || document).querySelector(sel);
  }

  function qsa(sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }

  function getCookie(name) {
    var prefix = name + '=';
    var parts = document.cookie ? document.cookie.split(';') : [];
    for (var i = 0; i < parts.length; i++) {
      var item = parts[i].trim();
      if (item.indexOf(prefix) === 0) {
        return decodeURIComponent(item.slice(prefix.length));
      }
    }
    return '';
  }

  function getCsrfToken() {
    var cookieVal = getCookie('spark_csrf_token');
    if (cookieVal) {
      try { window.localStorage.setItem(CSRF_STORAGE_KEY, cookieVal); } catch (e) {}
      return cookieVal;
    }
    try {
      return window.localStorage.getItem(CSRF_STORAGE_KEY) || '';
    } catch (e) {
      return '';
    }
  }

  function setCsrfToken(token) {
    try {
      if (token) {
        window.localStorage.setItem(CSRF_STORAGE_KEY, String(token));
      } else {
        window.localStorage.removeItem(CSRF_STORAGE_KEY);
      }
    } catch (e) {}
  }

  function toast(message, isError) {
    var el = qs('#mc-toast');
    if (!el) return;
    el.textContent = message;
    el.classList.toggle('is-error', !!isError);
    el.classList.add('is-visible');
    clearTimeout(el._timer);
    el._timer = setTimeout(function () {
      el.classList.remove('is-visible');
    }, 2800);
  }

  function fallbackCopy(text, label) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta);
    toast(label || ('已复制：' + text));
  }

  function copyText(text, label) {
    if (!text) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () {
        toast(label || ('已复制：' + text));
      }).catch(function () {
        fallbackCopy(text, label);
      });
    } else {
      fallbackCopy(text, label);
    }
  }

  function apiFetch(url, options) {
    var opts = options || {};
    var method = String(opts.method || 'GET').toUpperCase();
    var headers = Object.assign({ Accept: 'application/json' }, opts.headers || {});
    var body = opts.body;

    if (body !== undefined && body !== null && typeof body !== 'string') {
      body = JSON.stringify(body);
      if (!headers['Content-Type']) {
        headers['Content-Type'] = 'application/json; charset=utf-8';
      }
    } else if (typeof body === 'string' && !headers['Content-Type']) {
      headers['Content-Type'] = 'application/json; charset=utf-8';
    }

    if (method !== 'GET' && method !== 'HEAD') {
      var csrf = getCsrfToken();
      if (csrf) {
        headers['X-CSRF-Token'] = csrf;
      }
    }

    return fetch(url, {
      method: method,
      headers: headers,
      body: body,
      credentials: 'same-origin'
    }).then(function (res) {
      return res.text().then(function (raw) {
        var json = null;
        try { json = raw ? JSON.parse(raw) : null; } catch (e) {}
        if (!res.ok || !json || json.success === false) {
          var errObj = (json && json.error) ? json.error : {};
          var err = new Error(errObj.message || ('请求失败 (' + res.status + ')'));
          err.code = errObj.code || 'HTTP_ERROR';
          err.status = res.status;
          err.detail = errObj.detail || null;
          throw err;
        }
        return json.data;
      });
    });
  }

  function formatTime(isoOrSql) {
    if (!isoOrSql) return '-';
    var s = String(isoOrSql).trim();
    if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(s)) {
      s = s.replace(' ', 'T') + 'Z';
    }
    var d = new Date(s);
    if (isNaN(d.getTime())) return String(isoOrSql);
    return d.toLocaleString('zh-CN', { hour12: false });
  }

  function severityLabel(sev) {
    var map = {
      critical: '严重阻塞',
      high: '高风险',
      medium: '中风险',
      low: '轻度提示',
      normal: '状态正常'
    };
    return map[sev] || sev || '未知';
  }

  function getRecentReports() {
    try {
      var raw = window.localStorage.getItem(HISTORY_KEY);
      var list = raw ? JSON.parse(raw) : [];
      return Array.isArray(list) ? list : [];
    } catch (e) {
      return [];
    }
  }

  function saveRecentReport(item) {
    if (!item || !item.reportId) return;
    var list = getRecentReports().filter(function (r) {
      return r && r.reportId !== item.reportId;
    });
    list.unshift({
      reportId: String(item.reportId),
      sparkCode: String(item.sparkCode || ''),
      reportType: String(item.reportType || 'unknown'),
      severity: String(item.severity || 'normal'),
      summary: String(item.summary || ''),
      platform: String(item.platform || ''),
      createdAt: item.createdAt || new Date().toISOString()
    });
    if (list.length > 15) list = list.slice(0, 15);
    try {
      window.localStorage.setItem(HISTORY_KEY, JSON.stringify(list));
    } catch (e) {}
  }

  function clearRecentReports() {
    try { window.localStorage.removeItem(HISTORY_KEY); } catch (e) {}
  }

  function initHomePage() {
    var form = qs('#home-analyze-form');
    if (!form) return;

    var input = qs('#spark-url-input');
    var submitBtn = qs('#start-analyze-btn');
    var errEl = qs('#home-form-error');
    var recentBox = qs('#recent-reports-list');
    var clearBtn = qs('#clear-history-btn');

    function renderHistory() {
      if (!recentBox) return;
      var items = getRecentReports();
      if (!items.length) {
        recentBox.innerHTML = '<div class="empty-tip">暂无本地分析记录。提交一条 Spark 链接后会自动记录在此处，方便随时回看或复测对比。</div>';
        return;
      }
      recentBox.innerHTML = items.map(function (it) {
        return '<div class="recent-item">' +
          '<div class="recent-item-meta">' +
            '<span class="mc-badge badge-' + esc(it.severity) + '">' + esc(severityLabel(it.severity)) + '</span>' +
            '<code>' + esc(it.sparkCode || it.reportId.slice(0, 8)) + '</code>' +
            '<span>' + esc(it.reportType) + (it.platform ? ' · ' + esc(it.platform) : '') + '</span>' +
            '<span class="card-sub">' + esc(it.summary.slice(0, 60)) + (it.summary.length > 60 ? '...' : '') + '</span>' +
          '</div>' +
          '<div class="recent-item-actions">' +
            '<span class="card-sub">' + esc(formatTime(it.createdAt)) + '</span>' +
            '<a class="mc-btn mc-btn-secondary mc-btn-sm" href="/report/' + encodeURIComponent(it.reportId) + '">查看报告</a>' +
          '</div>' +
        '</div>';
      }).join('');
    }

    renderHistory();

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        clearRecentReports();
        renderHistory();
        toast('已清空本地分析历史');
      });
    }

    qsa('[data-fill-sample]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (!input) return;
        input.value = btn.getAttribute('data-fill-sample') || '';
        if (errEl) errEl.textContent = '';
        input.focus();
      });
    });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!input) return;
      var url = input.value.trim();
      if (errEl) errEl.textContent = '';

      if (!/^https:\/\/spark\.lucko\.me\/[A-Za-z0-9_-]+$/.test(url)) {
        var msg = '请输入合法的 https://spark.lucko.me/{code} 报告链接';
        if (errEl) errEl.textContent = msg;
        toast(msg, true);
        return;
      }

      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = '提交中...';
      }

      apiFetch('/api/public/analyze', {
        method: 'POST',
        body: { url: url }
      }).then(function (data) {
        if (data.reused && data.status === 'completed') {
          toast('命中缓存报告，正在进入诊断工作台...');
          window.location.href = '/report/' + encodeURIComponent(data.reportId);
          return;
        }
        window.location.href = '/analyze/' + encodeURIComponent(data.reportId);
      }).catch(function (err) {
        if (errEl) errEl.textContent = err.message;
        toast(err.message, true);
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = '立即诊断服务器';
        }
      });
    });
  }

  document.addEventListener('DOMContentLoaded', initHomePage);

  window.SparkApp = {
    esc: esc,
    qs: qs,
    qsa: qsa,
    getCookie: getCookie,
    getCsrfToken: getCsrfToken,
    setCsrfToken: setCsrfToken,
    apiFetch: apiFetch,
    toast: toast,
    copyText: copyText,
    formatTime: formatTime,
    severityLabel: severityLabel,
    history: {
      getRecentReports: getRecentReports,
      saveRecentReport: saveRecentReport,
      clearRecentReports: clearRecentReports
    }
  };
})(window, document);
