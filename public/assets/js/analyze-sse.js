(function (window, document) {
  'use strict';

  var STAGES = [
    { key: 'fetching_spark', step: 1 },
    { key: 'normalizing', step: 2 },
    { key: 'rule_analyzing', step: 3 },
    { key: 'building_prompt', step: 4 },
    { key: 'calling_ai', step: 5 },
    { key: 'saving_result', step: 6 },
    { key: 'completed', step: 6 }
  ];

  function stageToStep(stage) {
    for (var i = 0; i < STAGES.length; i++) {
      if (STAGES[i].key === stage) return STAGES[i].step;
    }
    return 0;
  }

  function initAnalyzePage() {
    var root = window.SparkApp.qs('#analyze-root');
    if (!root) return;

    var reportId = root.getAttribute('data-report-id') || '';
    var panel = window.SparkApp.qs('#sse-progress-panel');
    var stageLabel = window.SparkApp.qs('#sse-stage-label');
    var pctEl = window.SparkApp.qs('#sse-progress-pct');
    var fillEl = window.SparkApp.qs('#sse-progress-fill');
    var logList = window.SparkApp.qs('#sse-log-list');
    var errorBox = window.SparkApp.qs('#analyze-error-box');
    var stepEls = window.SparkApp.qsa('[data-sse-step]');

    if (!reportId) {
      showError('INVALID_REPORT', '缺少有效的报告 ID');
      return;
    }

    var lastLogKey = '';
    var finished = false;
    var pollTimer = null;
    var eventSource = null;

    function appendLog(text, isErr) {
      if (!logList) return;
      var now = new Date().toLocaleTimeString('zh-CN', { hour12: false });
      var row = document.createElement('div');
      row.className = 'sse-log-item' + (isErr ? ' is-err' : '');
      row.textContent = '[' + now + '] ' + text;
      logList.appendChild(row);
      logList.scrollTop = logList.scrollHeight;
    }

    function updateProgress(payload) {
      var pct = Math.max(0, Math.min(100, Number(payload.progress || 0)));
      var stage = payload.stage || '';
      var msg = payload.message || '正在处理分析任务...';
      var step = stageToStep(stage);

      if (stageLabel) stageLabel.textContent = msg;
      if (pctEl) pctEl.textContent = pct + '%';
      if (fillEl) fillEl.style.width = pct + '%';

      stepEls.forEach(function (el) {
        var sNum = parseInt(el.getAttribute('data-sse-step'), 10);
        el.classList.toggle('is-done', step > sNum || stage === 'completed');
        el.classList.toggle('is-current', step === sNum && stage !== 'completed');
      });

      var key = stage + ':' + pct;
      if (key !== lastLogKey) {
        lastLogKey = key;
        appendLog('stage=' + (stage || 'queued') + ' (' + pct + '%) - ' + msg);
      }
    }

    function handleCompleted() {
      if (finished) return;
      finished = true;
      clearInterval(pollTimer);
      if (eventSource) eventSource.close();
      updateProgress({ stage: 'completed', progress: 100, message: '分析完成，正在跳转报告工作台...' });
      setTimeout(function () {
        window.location.href = '/report/' + encodeURIComponent(reportId);
      }, 450);
    }

    function showError(code, msg) {
      if (finished) return;
      finished = true;
      clearInterval(pollTimer);
      if (eventSource) eventSource.close();
      if (panel) panel.classList.add('is-error');
      if (stageLabel) stageLabel.textContent = '分析失败';
      appendLog('ERROR [' + (code || 'ERROR') + '] ' + (msg || '分析任务异常终止'), true);
      if (errorBox) {
        errorBox.style.display = 'block';
        errorBox.innerHTML =
          '<div class="mc-alert mc-alert-error">' +
            '<strong>分析失败（' + window.SparkApp.esc(code || 'ERROR') + '）：</strong>' +
            window.SparkApp.esc(msg || '未知错误') +
          '</div>' +
          '<div class="form-actions">' +
            '<a class="mc-btn mc-btn-primary" href="/">返回首页重新提交</a>' +
          '</div>';
      }
    }

    function startPolling() {
      if (finished || pollTimer) return;
      appendLog('SSE 连接中断或未就绪，已切换为轮询模式 (/status)');
      function pollOnce() {
        if (finished) return;
        window.SparkApp.apiFetch('/api/public/reports/' + encodeURIComponent(reportId) + '/status')
          .then(function (data) {
            if (data.status === 'completed') {
              handleCompleted();
              return;
            }
            if (data.status === 'failed') {
              window.SparkApp.apiFetch('/api/public/reports/' + encodeURIComponent(reportId))
                .then(function (detail) {
                  showError(detail.errorCode, detail.errorMessage);
                })
                .catch(function () {
                  showError('FAILED', '分析任务失败');
                });
              return;
            }
            updateProgress(data);
          })
          .catch(function (err) {
            if (err.status === 404) {
              showError(err.code, err.message);
            }
          });
      }
      pollOnce();
      pollTimer = setInterval(pollOnce, 1500);
    }

    if (typeof window.EventSource !== 'function') {
      startPolling();
      return;
    }

    appendLog('正在连接实时分析流 /api/public/reports/' + reportId + '/stream ...');
    eventSource = new window.EventSource('/api/public/reports/' + encodeURIComponent(reportId) + '/stream');

    eventSource.addEventListener('progress', function (e) {
      try {
        var data = JSON.parse(e.data);
        updateProgress(data);
      } catch (err) {}
    });

    eventSource.addEventListener('completed', function () {
      handleCompleted();
    });

    eventSource.addEventListener('error', function (e) {
      if (e && e.data) {
        try {
          var errData = JSON.parse(e.data);
          showError(errData.errorCode, errData.errorMessage);
          return;
        } catch (parseErr) {}
      }
      if (!finished) {
        if (eventSource) {
          eventSource.close();
          eventSource = null;
        }
        startPolling();
      }
    });
  }

  document.addEventListener('DOMContentLoaded', initAnalyzePage);
})(window, document);
