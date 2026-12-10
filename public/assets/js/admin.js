(function (window, document) {
  'use strict';

  function adminFetch(url, options) {
    return window.SparkApp.apiFetch(url, options).catch(function (err) {
      if (err && err.status === 401 && window.location.pathname !== '/admin/login') {
        window.location.replace('/admin/login');
      }
      throw err;
    });
  }

  function bindGlobalLogout() {
    var btn = window.SparkApp.qs('#admin-logout-btn');
    if (!btn) return;
    btn.addEventListener('click', function () {
      adminFetch('/api/admin/auth/logout', { method: 'POST' })
        .catch(function () {})
        .finally(function () {
          window.SparkApp.setCsrfToken('');
          window.location.replace('/admin/login');
        });
    });
  }

  function initLoginPage() {
    var form = window.SparkApp.qs('#admin-login-form');
    if (!form) return;
    var userInput = window.SparkApp.qs('#login-username');
    var passInput = window.SparkApp.qs('#login-password');
    var errEl = window.SparkApp.qs('#login-error');
    var submitBtn = window.SparkApp.qs('#login-submit-btn');

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (errEl) errEl.textContent = '';
      var username = userInput ? userInput.value.trim() : '';
      var password = passInput ? passInput.value : '';
      if (!username || !password) {
        if (errEl) errEl.textContent = '请输入用户名和密码';
        return;
      }
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = '登录中...';
      }
      window.SparkApp.apiFetch('/api/admin/auth/login', {
        method: 'POST',
        body: { username: username, password: password }
      }).then(function (data) {
        if (data && data.csrfToken) {
          window.SparkApp.setCsrfToken(data.csrfToken);
        }
        window.location.replace('/admin');
      }).catch(function (err) {
        if (errEl) errEl.textContent = err.message || '登录失败';
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = '登录管理后台';
        }
      });
    });
  }

  function initDashboardPage(root) {
    var esc = window.SparkApp.esc;
    adminFetch('/api/admin/dashboard').then(function (d) {
      var st = d.statusCounts || {};
      var sev = d.severityCounts || {};
      var env = d.environment || {};
      var exts = env.extensions || {};

      var kpiEl = window.SparkApp.qs('#dash-kpi-grid', root);
      if (kpiEl) {
        var cards = [
          { label: '今日提交报告', val: d.todayReports || 0, sub: 'UTC 今日累计' },
          { label: '历史总报告数', val: d.totalReports || 0, sub: '已完成 ' + (st.completed || 0) + ' / 排队 ' + ((st.pending || 0) + (st.processing || 0)) },
          { label: '高危 / 严重报告', val: (sev.high || 0) + (sev.critical || 0), sub: 'critical ' + (sev.critical || 0) + ' · high ' + (sev.high || 0) },
          { label: '分析失败数', val: st.failed || 0, sub: '数据库 ' + (env.databaseOk ? '在线' : '异常') }
        ];
        kpiEl.innerHTML = cards.map(function (c) {
          return '<div class="mc-kpi-card"><div class="mc-kpi-label">' + esc(c.label) + '</div>' +
            '<div class="mc-kpi-val">' + esc(c.val) + '</div>' +
            '<div class="mc-kpi-sub">' + esc(c.sub) + '</div></div>';
        }).join('');
      }

      var repEl = window.SparkApp.qs('#dash-recent-reports', root);
      if (repEl) {
        var rows = d.recentReports || [];
        repEl.innerHTML = rows.length
          ? '<div class="table-scroll"><table class="mc-table"><thead><tr><th>Spark Code</th><th>类型</th><th>状态</th><th>严重度</th><th>时间</th><th>操作</th></tr></thead><tbody>' +
            rows.map(function (r) {
              var ar = r.analysisResult || {};
              return '<tr><td><code>' + esc(r.sparkCode) + '</code></td><td>' + esc(r.reportType) + '</td>' +
                '<td><span class="mc-badge badge-' + esc(r.status) + '">' + esc(r.status) + '</span></td>' +
                '<td>' + (ar.severity ? '<span class="mc-badge badge-' + esc(ar.severity) + '">' + esc(ar.severity) + '</span>' : '-') + '</td>' +
                '<td>' + esc(window.SparkApp.formatTime(r.createdAt)) + '</td>' +
                '<td><a class="mc-btn mc-btn-secondary mc-btn-sm" href="/admin/reports/' + encodeURIComponent(r.id) + '">详情</a></td></tr>';
            }).join('') + '</tbody></table></div>'
          : '<div class="empty-tip">暂无分析报告。</div>';
      }

      var logEl = window.SparkApp.qs('#dash-recent-logs', root);
      if (logEl) {
        var logs = d.recentLogs || [];
        logEl.innerHTML = logs.length
          ? '<div class="log-console">' + logs.map(function (l) {
              return '<div class="log-line level-' + esc((l.level || 'info').toLowerCase()) + '">' +
                '<span>' + esc(window.SparkApp.formatTime(l.createdAt)) + '</span>' +
                '<span>[' + esc((l.level || 'INFO').toUpperCase()) + ']</span>' +
                '<span>[' + esc(l.module) + ']</span>' +
                '<span>' + esc(l.message) + '</span></div>';
            }).join('') + '</div>'
          : '<div class="empty-tip">暂无运行日志。</div>';
      }

      var envEl = window.SparkApp.qs('#dash-env-box', root);
      if (envEl) {
        var extHtml = Object.keys(exts).map(function (k) {
          return '<span class="mc-badge ' + (exts[k] ? 'badge-pass' : 'badge-high') + '">' + esc(k) + ': ' + (exts[k] ? 'OK' : 'MISSING') + '</span>';
        }).join(' ');
        envEl.innerHTML =
          '<div class="audit-meta-grid">' +
            '<div><span class="meta-k">PHP 版本 / SAPI</span><span class="meta-v">' + esc(env.phpVersion) + ' · ' + esc(env.sapi) + '</span></div>' +
            '<div><span class="meta-k">内存上限 / 超时</span><span class="meta-v">' + esc(env.memoryLimit) + ' · ' + esc(env.maxExecutionTime) + 's</span></div>' +
            '<div class="span-full"><span class="meta-k">核心扩展状态</span><div class="sample-row" style="margin-top:6px;">' + extHtml + '</div></div>' +
          '</div>';
      }
    }).catch(function (err) {
      window.SparkApp.toast(err.message, true);
    });
  }

  function initReportsPage(root) {
    var esc = window.SparkApp.esc;
    var state = { page: 1, pageSize: 20, status: '', reportType: '', sparkCode: '' };

    var statusSel = window.SparkApp.qs('#rep-filter-status', root);
    var typeSel = window.SparkApp.qs('#rep-filter-type', root);
    var codeInput = window.SparkApp.qs('#rep-filter-code', root);
    var searchBtn = window.SparkApp.qs('#rep-search-btn', root);
    var tableBox = window.SparkApp.qs('#reports-table-box', root);
    var pagerBox = window.SparkApp.qs('#reports-pager-box', root);
    var dryRunBtn = window.SparkApp.qs('#cleanup-dryrun-btn', root);
    var cleanupDaysInput = window.SparkApp.qs('#cleanup-days-input', root);
    var cleanupPreviewBox = window.SparkApp.qs('#cleanup-preview-box', root);

    function loadList() {
      var params = ['page=' + state.page, 'pageSize=' + state.pageSize];
      if (state.status) params.push('status=' + encodeURIComponent(state.status));
      if (state.reportType) params.push('reportType=' + encodeURIComponent(state.reportType));
      if (state.sparkCode) params.push('sparkCode=' + encodeURIComponent(state.sparkCode));

      adminFetch('/api/admin/reports?' + params.join('&')).then(function (data) {
        var rows = data.reports || [];
        if (tableBox) {
          tableBox.innerHTML = rows.length
            ? '<div class="table-scroll"><table class="mc-table"><thead><tr><th>Spark Code</th><th>类型</th><th>平台</th><th>状态</th><th>严重度</th><th>创建时间</th><th>操作</th></tr></thead><tbody>' +
              rows.map(function (r) {
                var ar = r.analysisResult || {};
                return '<tr>' +
                  '<td><code>' + esc(r.sparkCode) + '</code></td>' +
                  '<td>' + esc(r.reportType) + '</td>' +
                  '<td>' + esc(r.platform || '-') + (r.minecraftVersion ? ' ' + esc(r.minecraftVersion) : '') + '</td>' +
                  '<td><span class="mc-badge badge-' + esc(r.status) + '">' + esc(r.status) + '</span></td>' +
                  '<td>' + (ar.severity ? '<span class="mc-badge badge-' + esc(ar.severity) + '">' + esc(ar.severity) + '</span>' : '-') + '</td>' +
                  '<td>' + esc(window.SparkApp.formatTime(r.createdAt)) + '</td>' +
                  '<td class="toolbar-actions">' +
                    '<a class="mc-btn mc-btn-secondary mc-btn-sm" href="/admin/reports/' + encodeURIComponent(r.id) + '">详情</a>' +
                    '<button type="button" class="mc-btn mc-btn-danger mc-btn-sm" data-del-report="' + esc(r.id) + '">删除</button>' +
                  '</td></tr>';
              }).join('') + '</tbody></table></div>'
            : '<div class="empty-tip">没有符合筛选条件的报告。</div>';

          window.SparkApp.qsa('[data-del-report]', tableBox).forEach(function (btn) {
            btn.addEventListener('click', function () {
              var id = btn.getAttribute('data-del-report');
              if (!window.confirm('确认永久删除该报告及其分析结果？')) return;
              adminFetch('/api/admin/reports/' + encodeURIComponent(id), { method: 'DELETE' })
                .then(function () {
                  window.SparkApp.toast('报告已删除');
                  loadList();
                })
                .catch(function (err) { window.SparkApp.toast(err.message, true); });
            });
          });
        }

        if (pagerBox) {
          var totalPages = Math.max(1, Math.ceil((data.total || 0) / state.pageSize));
          pagerBox.innerHTML =
            '<span>共 ' + esc(data.total || 0) + ' 条 · 第 ' + state.page + ' / ' + totalPages + ' 页</span>' +
            '<div class="toolbar-actions">' +
              '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" id="rep-prev-btn" ' + (state.page <= 1 ? 'disabled' : '') + '>上一页</button>' +
              '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" id="rep-next-btn" ' + (state.page >= totalPages ? 'disabled' : '') + '>下一页</button>' +
            '</div>';
          var prevBtn = window.SparkApp.qs('#rep-prev-btn', pagerBox);
          var nextBtn = window.SparkApp.qs('#rep-next-btn', pagerBox);
          if (prevBtn) prevBtn.addEventListener('click', function () { state.page--; loadList(); });
          if (nextBtn) nextBtn.addEventListener('click', function () { state.page++; loadList(); });
        }
      }).catch(function (err) {
        window.SparkApp.toast(err.message, true);
      });
    }

    if (searchBtn) {
      searchBtn.addEventListener('click', function () {
        state.status = statusSel ? statusSel.value : '';
        state.reportType = typeSel ? typeSel.value : '';
        state.sparkCode = codeInput ? codeInput.value.trim() : '';
        state.page = 1;
        loadList();
      });
    }

    if (dryRunBtn) {
      dryRunBtn.addEventListener('click', function () {
        var days = cleanupDaysInput ? parseInt(cleanupDaysInput.value, 10) : 30;
        if (isNaN(days) || days < 0 || days > 3650) {
          window.SparkApp.toast('保留天数必须为 0-3650 的整数', true);
          return;
        }
        adminFetch('/api/admin/reports/cleanup', {
          method: 'POST',
          body: { olderThanDays: days, dryRun: true }
        }).then(function (res) {
          if (!cleanupPreviewBox) return;
          cleanupPreviewBox.style.display = 'block';
          cleanupPreviewBox.innerHTML =
            '<div class="mc-alert mc-alert-warn">' +
              '<strong>Dry-Run 预览：</strong> 超过 ' + esc(days) + ' 天的报告共匹配 <b>' + esc(res.matched) + '</b> 条（含分析结果 ' + esc(res.matchedAnalysisResults) + ' 条）。' +
              (res.matched > 0
                ? ' <button type="button" class="mc-btn mc-btn-danger mc-btn-sm" id="confirm-cleanup-btn" style="margin-left:8px;">确认执行永久清理</button>'
                : ' 无需清理。') +
            '</div>';
          var confirmBtn = window.SparkApp.qs('#confirm-cleanup-btn', cleanupPreviewBox);
          if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
              if (!window.confirm('确认永久清理这 ' + res.matched + ' 条历史报告？此操作不可恢复！')) return;
              adminFetch('/api/admin/reports/cleanup', {
                method: 'POST',
                body: { olderThanDays: days, dryRun: false }
              }).then(function (execRes) {
                window.SparkApp.toast('已清理 ' + execRes.deleted + ' 条报告');
                cleanupPreviewBox.style.display = 'none';
                loadList();
              }).catch(function (err) { window.SparkApp.toast(err.message, true); });
            });
          }
        }).catch(function (err) {
          window.SparkApp.toast(err.message, true);
        });
      });
    }

    loadList();
  }

  function initReportDetailPage(root) {
    var esc = window.SparkApp.esc;
    var reportId = root.getAttribute('data-report-id') || '';
    var box = window.SparkApp.qs('#admin-report-detail-box', root);
    if (!reportId || !box) return;

    adminFetch('/api/admin/reports/' + encodeURIComponent(reportId)).then(function (data) {
      var r = data.report;
      var ar = r.analysisResult || null;

      function jsonDetails(title, obj) {
        if (!obj) return '';
        return '<details class="json-details"><summary>' + esc(title) + '</summary>' +
          '<pre class="json-pre">' + esc(JSON.stringify(obj, null, 2)) + '</pre></details>';
      }

      box.innerHTML =
        '<div class="mc-card section-block">' +
          '<div class="block-head">' +
            '<div><h3 class="card-title">报告基本信息 <code>' + esc(r.sparkCode) + '</code></h3>' +
            '<p class="card-sub">UUID: ' + esc(r.id) + '</p></div>' +
            '<div class="toolbar-actions">' +
              (r.status === 'completed' ? '<a class="mc-btn mc-btn-primary mc-btn-sm" href="/report/' + encodeURIComponent(r.id) + '" target="_blank">前台完整视图</a>' : '') +
              '<button type="button" class="mc-btn mc-btn-danger mc-btn-sm" id="adm-del-this-report">删除此报告</button>' +
            '</div>' +
          '</div>' +
          '<div class="audit-meta-grid">' +
            '<div><span class="meta-k">状态 / 阶段</span><span class="meta-v"><span class="mc-badge badge-' + esc(r.status) + '">' + esc(r.status) + '</span> ' + esc(r.stage || '-') + ' (' + esc(r.progress) + '%)</span></div>' +
            '<div><span class="meta-k">类型 / 平台</span><span class="meta-v">' + esc(r.reportType) + ' · ' + esc(r.platform || '-') + ' ' + esc(r.minecraftVersion || '') + '</span></div>' +
            '<div><span class="meta-k">创建 / 完成时间</span><span class="meta-v">' + esc(window.SparkApp.formatTime(r.createdAt)) + ' / ' + esc(window.SparkApp.formatTime(r.completedAt)) + '</span></div>' +
            '<div><span class="meta-k">客户端 IP 哈希 / 过期时间</span><span class="meta-v">' + esc((r.clientIpHash || '').slice(0, 16)) + '... · ' + esc(window.SparkApp.formatTime(r.expiresAt)) + '</span></div>' +
            '<div class="span-full"><span class="meta-k">原始链接</span><code>' + esc(r.sparkUrl) + '</code></div>' +
          '</div>' +
          (r.errorCode ? '<div class="mc-alert mc-alert-error"><strong>错误 [' + esc(r.errorCode) + ']：</strong>' + esc(r.errorMessage || '') + '</div>' : '') +
        '</div>' +
        (ar ? '<div class="mc-card section-block">' +
          '<h3 class="card-title" style="margin-bottom:12px;">AI / 规则诊断摘要</h3>' +
          '<div class="audit-meta-grid">' +
            '<div><span class="meta-k">严重度 / 兜底状态</span><span class="meta-v"><span class="mc-badge badge-' + esc(ar.severity) + '">' + esc(ar.severity) + '</span> ' + (ar.isFallback ? '规则兜底生成 (Fallback)' : 'AI 诊断生成') + '</span></div>' +
            '<div><span class="meta-k">模型 / Token 消耗</span><span class="meta-v">' + esc(ar.model || '-') + ' · In ' + esc(ar.inputTokens || 0) + ' / Out ' + esc(ar.outputTokens || 0) + '</span></div>' +
            '<div class="span-full"><span class="meta-k">诊断摘要</span><div>' + esc(ar.summary || '-') + '</div></div>' +
          '</div></div>' : '') +
        '<div class="mc-card">' +
          '<h3 class="card-title" style="margin-bottom:12px;">结构化数据与元数据快照</h3>' +
          jsonDetails('RuleAnalysis JSON', r.ruleAnalysisJson) +
          jsonDetails('AI Result JSON', ar ? ar.aiResultJson : null) +
          jsonDetails('Normalized Summary JSON', r.normalizedJson) +
          jsonDetails('Raw Metadata JSON', r.rawMetadataJson) +
        '</div>';

      var delBtn = window.SparkApp.qs('#adm-del-this-report', box);
      if (delBtn) {
        delBtn.addEventListener('click', function () {
          if (!window.confirm('确认删除此报告？')) return;
          adminFetch('/api/admin/reports/' + encodeURIComponent(r.id), { method: 'DELETE' })
            .then(function () { window.location.href = '/admin/reports'; })
            .catch(function (err) { window.SparkApp.toast(err.message, true); });
        });
      }
    }).catch(function (err) {
      box.innerHTML = '<div class="mc-alert mc-alert-error">' + esc(err.message) + '</div>';
    });
  }

  function initAiPage(root) {
    var form = window.SparkApp.qs('#ai-settings-form', root);
    var testBtn = window.SparkApp.qs('#ai-test-btn', root);
    var testRes = window.SparkApp.qs('#ai-test-result', root);
    var maskTip = window.SparkApp.qs('#ai-key-masked', root);
    if (!form) return;

    var fields = {
      provider: window.SparkApp.qs('#ai-provider', root),
      baseUrl: window.SparkApp.qs('#ai-base-url', root),
      model: window.SparkApp.qs('#ai-model', root),
      apiKey: window.SparkApp.qs('#ai-api-key', root),
      temperature: window.SparkApp.qs('#ai-temperature', root),
      maxTokens: window.SparkApp.qs('#ai-max-tokens', root),
      timeoutMs: window.SparkApp.qs('#ai-timeout-ms', root),
      enabled: window.SparkApp.qs('#ai-enabled', root)
    };

    adminFetch('/api/admin/settings/ai').then(function (d) {
      if (fields.provider) fields.provider.value = d.provider || 'deepseek';
      if (fields.baseUrl) fields.baseUrl.value = d.baseUrl || '';
      if (fields.model) fields.model.value = d.model || '';
      if (fields.temperature) fields.temperature.value = d.temperature !== undefined ? d.temperature : 0.3;
      if (fields.maxTokens) fields.maxTokens.value = d.maxTokens !== undefined ? d.maxTokens : 4096;
      if (fields.timeoutMs) fields.timeoutMs.value = d.timeoutMs !== undefined ? d.timeoutMs : 60000;
      if (fields.enabled) fields.enabled.checked = !!d.enabled;
      if (maskTip) {
        maskTip.textContent = d.hasApiKey ? ('当前已加密保存：' + d.apiKeyMasked + '（留空表示保持不变）') : '尚未配置 API Key';
      }
    }).catch(function (err) { window.SparkApp.toast(err.message, true); });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var payload = {
        provider: fields.provider.value.trim(),
        baseUrl: fields.baseUrl.value.trim(),
        model: fields.model.value.trim(),
        temperature: parseFloat(fields.temperature.value),
        maxTokens: parseInt(fields.maxTokens.value, 10),
        timeoutMs: parseInt(fields.timeoutMs.value, 10),
        enabled: !!fields.enabled.checked
      };
      var newKey = fields.apiKey.value.trim();
      if (newKey) payload.apiKey = newKey;

      adminFetch('/api/admin/settings/ai', {
        method: 'PUT',
        body: payload
      }).then(function (saved) {
        fields.apiKey.value = '';
        if (maskTip) {
          maskTip.textContent = saved.hasApiKey ? ('当前已加密保存：' + saved.apiKeyMasked + '（留空表示保持不变）') : '尚未配置 API Key';
        }
        window.SparkApp.toast('AI 模型配置已加密保存');
      }).catch(function (err) {
        window.SparkApp.toast(err.message, true);
      });
    });

    if (testBtn) {
      testBtn.addEventListener('click', function () {
        if (testRes) testRes.innerHTML = '<span class="mc-badge badge-info">正在测试连通性...</span>';
        var payload = {
          provider: fields.provider.value.trim(),
          baseUrl: fields.baseUrl.value.trim(),
          model: fields.model.value.trim(),
          timeoutMs: parseInt(fields.timeoutMs.value, 10)
        };
        var newKey = fields.apiKey.value.trim();
        if (newKey) payload.apiKey = newKey;

        testBtn.disabled = true;
        adminFetch('/api/admin/settings/ai/test', {
          method: 'POST',
          body: payload
        }).then(function (res) {
          if (testRes) {
            testRes.innerHTML = '<span class="mc-badge badge-pass">连接成功 · 延迟 ' + window.SparkApp.esc(res.latencyMs) + 'ms · ' + window.SparkApp.esc(res.model) + '</span>';
          }
        }).catch(function (err) {
          if (testRes) {
            testRes.innerHTML = '<span class="mc-badge badge-high">连接失败：' + window.SparkApp.esc(err.message) + '</span>';
          }
        }).finally(function () {
          testBtn.disabled = false;
        });
      });
    }
  }

  function initSettingsPage(root) {
    var form = window.SparkApp.qs('#system-settings-form', root);
    if (!form) return;

    var boolKeys = ['saveRawSparkData', 'saveNormalizedSummary', 'saveAiResult', 'reuseCompletedReport'];
    var intKeys = [
      'autoCleanupDays', 'sparkFetchTimeoutMs', 'sparkRawMaxBytes', 'sparkFullMaxBytes',
      'aiTimeoutMs', 'publicRateLimitPerMinute', 'publicRateLimitPerDay', 'maxConcurrency', 'reuseReportTtlSeconds'
    ];

    adminFetch('/api/admin/settings/system').then(function (d) {
      boolKeys.forEach(function (k) {
        var el = form.elements[k];
        if (el) el.checked = !!d[k];
      });
      intKeys.forEach(function (k) {
        var el = form.elements[k];
        if (el && d[k] !== undefined) el.value = d[k];
      });
    }).catch(function (err) { window.SparkApp.toast(err.message, true); });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var payload = {};
      boolKeys.forEach(function (k) {
        var el = form.elements[k];
        if (el) payload[k] = !!el.checked;
      });
      intKeys.forEach(function (k) {
        var el = form.elements[k];
        if (el) payload[k] = parseInt(el.value, 10);
      });

      adminFetch('/api/admin/settings/system', {
        method: 'PUT',
        body: payload
      }).then(function () {
        window.SparkApp.toast('13 项系统运行参数已保存');
      }).catch(function (err) {
        window.SparkApp.toast(err.message, true);
      });
    });
  }

  function initPromptsPage(root) {
    var esc = window.SparkApp.esc;
    var filterSel = window.SparkApp.qs('#prompt-type-filter', root);
    var newBtn = window.SparkApp.qs('#prompt-new-btn', root);
    var listBox = window.SparkApp.qs('#prompts-table-box', root);
    var modal = window.SparkApp.qs('#prompt-modal', root);
    var modalTitle = window.SparkApp.qs('#prompt-modal-title', root);
    var modalClose = window.SparkApp.qs('#prompt-modal-close', root);
    var form = window.SparkApp.qs('#prompt-form', root);
    var idInput = window.SparkApp.qs('#prompt-id', root);
    var nameInput = window.SparkApp.qs('#prompt-name', root);
    var typeInput = window.SparkApp.qs('#prompt-type', root);
    var contentInput = window.SparkApp.qs('#prompt-content', root);

    var cachedPrompts = [];

    function openModal(item) {
      if (!modal) return;
      if (item) {
        modalTitle.textContent = '编辑 Prompt 模板 (v' + item.version + ')';
        idInput.value = item.id;
        nameInput.value = item.name;
        typeInput.value = item.type;
        typeInput.disabled = true;
        contentInput.value = item.content;
      } else {
        modalTitle.textContent = '新建 Prompt 模板';
        idInput.value = '';
        nameInput.value = '';
        typeInput.value = (filterSel && filterSel.value) ? filterSel.value : 'system';
        typeInput.disabled = false;
        contentInput.value = '';
      }
      modal.classList.add('is-open');
    }

    function closeModal() {
      if (modal) modal.classList.remove('is-open');
    }

    function loadPrompts() {
      var t = filterSel ? filterSel.value : '';
      var url = '/api/admin/prompts' + (t ? ('?type=' + encodeURIComponent(t)) : '');
      adminFetch(url).then(function (data) {
        cachedPrompts = data.prompts || [];
        if (!listBox) return;
        listBox.innerHTML = cachedPrompts.length
          ? '<div class="table-scroll"><table class="mc-table"><thead><tr><th>名称</th><th>类型</th><th>版本</th><th>状态</th><th>更新时间</th><th>操作</th></tr></thead><tbody>' +
            cachedPrompts.map(function (p) {
              return '<tr>' +
                '<td><strong>' + esc(p.name) + '</strong></td>' +
                '<td><code>' + esc(p.type) + '</code></td>' +
                '<td>v' + esc(p.version) + '</td>' +
                '<td>' + (p.isDefault ? '<span class="mc-badge badge-pass">默认生效</span>' : '<span class="mc-badge badge-muted">备选</span>') + '</td>' +
                '<td>' + esc(window.SparkApp.formatTime(p.updatedAt)) + '</td>' +
                '<td class="toolbar-actions">' +
                  '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" data-edit-prompt="' + esc(p.id) + '">编辑</button>' +
                  (!p.isDefault ? '<button type="button" class="mc-btn mc-btn-primary mc-btn-sm" data-default-prompt="' + esc(p.id) + '">设为默认</button>' : '') +
                  '<button type="button" class="mc-btn mc-btn-danger mc-btn-sm" data-del-prompt="' + esc(p.id) + '">删除</button>' +
                '</td></tr>';
            }).join('') + '</tbody></table></div>'
          : '<div class="empty-tip">暂无 Prompt 模板。</div>';

        window.SparkApp.qsa('[data-edit-prompt]', listBox).forEach(function (btn) {
          btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-edit-prompt');
            var found = cachedPrompts.filter(function (x) { return x.id === id; })[0];
            if (found) openModal(found);
          });
        });

        window.SparkApp.qsa('[data-default-prompt]', listBox).forEach(function (btn) {
          btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-default-prompt');
            adminFetch('/api/admin/prompts/' + encodeURIComponent(id) + '/set-default', { method: 'POST' })
              .then(function () {
                window.SparkApp.toast('已设为该类型默认模板');
                loadPrompts();
              }).catch(function (err) { window.SparkApp.toast(err.message, true); });
          });
        });

        window.SparkApp.qsa('[data-del-prompt]', listBox).forEach(function (btn) {
          btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-del-prompt');
            if (!window.confirm('确认删除该 Prompt 模板？')) return;
            adminFetch('/api/admin/prompts/' + encodeURIComponent(id), { method: 'DELETE' })
              .then(function () {
                window.SparkApp.toast('模板已删除');
                loadPrompts();
              }).catch(function (err) { window.SparkApp.toast(err.message, true); });
          });
        });
      }).catch(function (err) { window.SparkApp.toast(err.message, true); });
    }

    if (filterSel) filterSel.addEventListener('change', loadPrompts);
    if (newBtn) newBtn.addEventListener('click', function () { openModal(null); });
    if (modalClose) modalClose.addEventListener('click', closeModal);

    if (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var id = idInput.value.trim();
        var name = nameInput.value.trim();
        var content = contentInput.value;
        if (id) {
          adminFetch('/api/admin/prompts/' + encodeURIComponent(id), {
            method: 'PUT',
            body: { name: name, content: content }
          }).then(function () {
            closeModal();
            window.SparkApp.toast('模板已更新');
            loadPrompts();
          }).catch(function (err) { window.SparkApp.toast(err.message, true); });
        } else {
          adminFetch('/api/admin/prompts', {
            method: 'POST',
            body: { name: name, type: typeInput.value, content: content }
          }).then(function () {
            closeModal();
            window.SparkApp.toast('模板已创建');
            loadPrompts();
          }).catch(function (err) { window.SparkApp.toast(err.message, true); });
        }
      });
    }

    loadPrompts();
  }

  function initLogsPage(root) {
    var esc = window.SparkApp.esc;
    var state = { tab: 'system', page: 1, pageSize: 30, level: '', module: '', action: '' };

    var sysFilters = window.SparkApp.qs('#sys-log-filters', root);
    var auditFilters = window.SparkApp.qs('#audit-log-filters', root);
    var levelSel = window.SparkApp.qs('#log-level-filter', root);
    var moduleInput = window.SparkApp.qs('#log-module-filter', root);
    var actionInput = window.SparkApp.qs('#audit-action-filter', root);
    var queryBtn = window.SparkApp.qs('#logs-query-btn', root);
    var contentBox = window.SparkApp.qs('#logs-content-box', root);
    var pagerBox = window.SparkApp.qs('#logs-pager-box', root);

    function loadLogs() {
      var url = '';
      if (state.tab === 'system') {
        var p = ['page=' + state.page, 'pageSize=' + state.pageSize];
        if (state.level) p.push('level=' + encodeURIComponent(state.level));
        if (state.module) p.push('module=' + encodeURIComponent(state.module));
        url = '/api/admin/logs?' + p.join('&');
      } else {
        var ap = ['page=' + state.page, 'pageSize=' + state.pageSize];
        if (state.action) ap.push('action=' + encodeURIComponent(state.action));
        url = '/api/admin/audit-logs?' + ap.join('&');
      }

      adminFetch(url).then(function (data) {
        var logs = data.logs || [];
        if (contentBox) {
          if (state.tab === 'system') {
            contentBox.innerHTML = logs.length
              ? '<div class="log-console">' + logs.map(function (l) {
                  var ctx = l.context ? (' ' + JSON.stringify(l.context)) : '';
                  return '<div class="log-line level-' + esc((l.level || 'info').toLowerCase()) + '">' +
                    '<span>' + esc(window.SparkApp.formatTime(l.createdAt)) + '</span>' +
                    '<span>[' + esc((l.level || 'INFO').toUpperCase()) + ']</span>' +
                    '<span>[' + esc(l.module) + ']</span>' +
                    '<span>' + esc(l.message + ctx) + '</span></div>';
                }).join('') + '</div>'
              : '<div class="empty-tip">暂无系统日志。</div>';
          } else {
            contentBox.innerHTML = logs.length
              ? '<div class="table-scroll"><table class="mc-table"><thead><tr><th>时间</th><th>管理员</th><th>动作</th><th>目标</th><th>详情</th></tr></thead><tbody>' +
                logs.map(function (l) {
                  return '<tr><td>' + esc(window.SparkApp.formatTime(l.createdAt)) + '</td>' +
                    '<td>' + esc(l.adminUsername || l.adminUserId) + '</td>' +
                    '<td><code>' + esc(l.action) + '</code></td>' +
                    '<td>' + esc((l.targetType || '-') + (l.targetId ? ' #' + l.targetId.slice(0, 8) : '')) + '</td>' +
                    '<td><code>' + esc(l.detail ? JSON.stringify(l.detail) : '-') + '</code></td></tr>';
                }).join('') + '</tbody></table></div>'
              : '<div class="empty-tip">暂无审计日志。</div>';
          }
        }

        if (pagerBox) {
          var totalPages = Math.max(1, Math.ceil((data.total || 0) / state.pageSize));
          pagerBox.innerHTML =
            '<span>共 ' + esc(data.total || 0) + ' 条 · 第 ' + state.page + ' / ' + totalPages + ' 页</span>' +
            '<div class="toolbar-actions">' +
              '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" id="log-prev-btn" ' + (state.page <= 1 ? 'disabled' : '') + '>上一页</button>' +
              '<button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" id="log-next-btn" ' + (state.page >= totalPages ? 'disabled' : '') + '>下一页</button>' +
            '</div>';
          var pBtn = window.SparkApp.qs('#log-prev-btn', pagerBox);
          var nBtn = window.SparkApp.qs('#log-next-btn', pagerBox);
          if (pBtn) pBtn.addEventListener('click', function () { state.page--; loadLogs(); });
          if (nBtn) nBtn.addEventListener('click', function () { state.page++; loadLogs(); });
        }
      }).catch(function (err) { window.SparkApp.toast(err.message, true); });
    }

    window.SparkApp.qsa('[data-log-tab]', root).forEach(function (btn) {
      btn.addEventListener('click', function () {
        state.tab = btn.getAttribute('data-log-tab');
        state.page = 1;
        window.SparkApp.qsa('[data-log-tab]', root).forEach(function (b) {
          b.classList.toggle('is-active', b === btn);
        });
        if (sysFilters) sysFilters.style.display = state.tab === 'system' ? 'flex' : 'none';
        if (auditFilters) auditFilters.style.display = state.tab === 'audit' ? 'flex' : 'none';
        loadLogs();
      });
    });

    if (queryBtn) {
      queryBtn.addEventListener('click', function () {
        state.level = levelSel ? levelSel.value : '';
        state.module = moduleInput ? moduleInput.value.trim() : '';
        state.action = actionInput ? actionInput.value.trim() : '';
        state.page = 1;
        loadLogs();
      });
    }

    loadLogs();
  }

  function initPasswordPage(root) {
    var form = window.SparkApp.qs('#admin-password-form', root);
    if (!form) return;
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var currentPassword = form.elements.currentPassword.value;
      var newPassword = form.elements.newPassword.value;
      var confirmPassword = form.elements.confirmPassword.value;

      adminFetch('/api/admin/auth/password', {
        method: 'PUT',
        body: {
          currentPassword: currentPassword,
          newPassword: newPassword,
          confirmPassword: confirmPassword
        }
      }).then(function () {
        form.reset();
        window.SparkApp.toast('管理员密码已更新');
      }).catch(function (err) {
        window.SparkApp.toast(err.message, true);
      });
    });
  }

  function initAdmin() {
    initLoginPage();
    bindGlobalLogout();

    var pageRoot = window.SparkApp.qs('[data-admin-page]');
    if (!pageRoot) return;
    var page = pageRoot.getAttribute('data-admin-page');

    adminFetch('/api/admin/auth/me').then(function (me) {
      var userBadge = window.SparkApp.qs('#admin-current-user');
      if (userBadge && me && me.username) {
        userBadge.textContent = me.username + ' (' + (me.role || 'admin') + ')';
      }
      if (page === 'dashboard') initDashboardPage(pageRoot);
      if (page === 'reports') initReportsPage(pageRoot);
      if (page === 'report_detail') initReportDetailPage(pageRoot);
      if (page === 'ai') initAiPage(pageRoot);
      if (page === 'settings') initSettingsPage(pageRoot);
      if (page === 'prompts') initPromptsPage(pageRoot);
      if (page === 'logs') initLogsPage(pageRoot);
      if (page === 'password') initPasswordPage(pageRoot);
    }).catch(function () {});
  }

  document.addEventListener('DOMContentLoaded', initAdmin);
  window.addEventListener('pageshow', function (e) {
    if (e.persisted && window.location.pathname !== '/admin/login') {
      window.location.reload();
    }
  });
})(window, document);
