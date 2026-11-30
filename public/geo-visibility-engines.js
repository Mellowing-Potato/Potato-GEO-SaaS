/* ============================================================================
   GEO-01：多引擎 AI 可见性监测连接管理、实时预算冻结与同问题并排对比模块（geo-visibility-engines.js）
   红线遵守：
     - 仅允许官方 Responses 联网搜索连接（volces / dashscope / openai）；
     - 界面仅展示脱敏密钥（如 sk-...xxxx），新增或编辑绝不自动启用、绝不自动发起付费探针；
     - 未知状态（503 / reconciliation_required）绝不自动重试，计入今日已用预算；
     - 实时冻结公式「问题数 × 引擎数 × 重复采样次数 = 总计划调用数」，超当日剩余硬上限禁用提交；
     - 并排对比醒目标注「供应商联网 API 采样（非消费端 App 排名）」，严禁跨引擎综合评分；
     - 切项目 / 切工作区账号 / 编辑连接表单时严格核对请求序号、身份快照与表单改动序号，丢弃迟到响应。
   ============================================================================ */
(function () {
  'use strict';

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  var PROVIDER_DEFAULTS = {
    volces: {
      name: '火山方舟（豆包）',
      baseUrl: 'https://ark.cn-beijing.volces.com/api/v3',
      model: 'doubao-seed-2-0-lite-260215',
      hostHint: '允许主机：ark.cn-beijing.volces.com（官方 HTTPS Responses + web_search）'
    },
    dashscope: {
      name: '阿里云百炼（通义）',
      baseUrl: 'https://dashscope.aliyuncs.com/compatible-mode/v1',
      model: 'qwen3.5-plus',
      hostHint: '允许主机：dashscope.aliyuncs.com、dashscope-intl.aliyuncs.com、*.maas.aliyuncs.com（HTTPS）'
    },
    openai: {
      name: 'OpenAI Responses',
      baseUrl: 'https://api.openai.com/v1',
      model: 'gpt-4.1-mini',
      hostHint: '允许主机：api.openai.com（官方 HTTPS Responses + web_search）'
    }
  };

  function bridge() {
    return window.GEO_VISIBILITY_BRIDGE || null;
  }

  function esc(s) {
    var b = bridge();
    if (b && typeof b.esc === 'function') return b.esc(s);
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function fmtInt(n) {
    var b = bridge();
    if (b && typeof b.fmtInt === 'function') return b.fmtInt(n);
    if (n == null) return '—';
    return (Number(n) || 0).toLocaleString('zh-CN');
  }

  function fmtWhen(iso) {
    var b = bridge();
    if (b && typeof b.fmtWhen === 'function') return b.fmtWhen(iso);
    return iso ? String(iso) : '—';
  }

  function currentOwner() {
    var b = bridge();
    if (b && typeof b.visibilityOwner === 'function') return b.visibilityOwner();
    try {
      var u = JSON.parse(sessionStorage.getItem('geo_visibility_user') || 'null');
      var uid = Number(u && u.id), tid = Number(u && u.tenant && u.tenant.id);
      return Number.isSafeInteger(uid) && uid > 0 && Number.isSafeInteger(tid) && tid > 0
        ? { userId: uid, tenantId: tid } : null;
    } catch (e) { return null; }
  }

  function sameOwner(snap, nowOwner) {
    if (!snap) return true;
    if (!nowOwner) return false;
    return snap.userId === nowOwner.userId && snap.tenantId === nowOwner.tenantId;
  }

  function currentProjectId() {
    var b = bridge();
    if (b && typeof b.currentProjectId === 'function') return b.currentProjectId();
    var el = $('#projectId') || $('#summaryProjectId') || $('#cohortProjectId');
    var v = Number(el ? el.value : 0);
    return Number.isInteger(v) && v > 0 ? v : null;
  }

  function isSubmitInFlight() {
    var b = bridge();
    return Boolean(b && typeof b.isSubmitInFlight === 'function' && b.isSubmitInFlight());
  }

  var CFG = window.GEO_VISIBILITY_CONFIG || {};

  var state = {
    connectionsLoaded: false,
    connectionsReqSeq: 0,
    connections: [],
    providersCatalog: [],
    budget: {
      daily_max_calls: Math.max(1, Number(CFG.dailyMaxCalls) || 200),
      used_today: 0,
      remaining_today: Math.max(1, Number(CFG.dailyMaxCalls) || 200),
      unknown_today: 0,
      max_engines_per_batch: Math.max(1, Math.min(8, Number(CFG.maxEnginesPerBatch) || 4))
    },
    selectedIds: [],
    hasInitializedSelection: false,
    formOpen: false,
    editingId: null,
    editingOriginal: null,
    formDirty: false,
    formMutationSeq: 0,
    saveInFlight: false,
    actionInFlightId: null,
    confirmDeleteId: null,
    projectId: null,
    comparisonReqSeq: 0,
    selectedComparisonGroupId: '',
    comparisonData: null
  };

  /* ---------------- API 封装 ---------------- */
  function apiGet(path) {
    var b = bridge();
    if (!b || typeof b.apiGet !== 'function') return Promise.reject(new Error('可见性桥接尚未就绪'));
    return b.apiGet(path);
  }
  function apiPost(path, payload) {
    var b = bridge();
    if (!b || typeof b.apiPost !== 'function') return Promise.reject(new Error('可见性桥接尚未就绪'));
    return b.apiPost(path, payload || {});
  }
  function apiPatch(path, payload) {
    var b = bridge();
    if (!b || typeof b.apiPatch !== 'function') return Promise.reject(new Error('可见性桥接尚未就绪'));
    return b.apiPatch(path, payload || {});
  }
  function apiDelete(path) {
    var b = bridge();
    if (!b) return Promise.reject(new Error('可见性桥接尚未就绪'));
    if (typeof b.apiDelete === 'function') return b.apiDelete(path);
    return b.apiReq(path, { method: 'DELETE' });
  }

  /* ---------------- 辅助状态计算 ---------------- */
  function activeConnections() {
    return state.connections.filter(function (c) { return Boolean(c && c.is_active); });
  }

  function findConnectionBySelectionId(selId) {
    var target = String(selId || '');
    return state.connections.find(function (c) {
      return String(c.selection_id || c.id) === target;
    }) || null;
  }

  function findConnectionByRawId(rawId) {
    return state.connections.find(function (c) {
      return !c.read_only && Number(c.id) === Number(rawId);
    }) || null;
  }

  function reconcileSelectedEngines() {
    var active = activeConnections();
    var activeSet = {};
    active.forEach(function (c) { activeSet[String(c.selection_id || c.id)] = true; });
    var maxEngines = Math.max(1, Number(state.budget.max_engines_per_batch) || 4);

    var kept = state.selectedIds.filter(function (id) { return Boolean(activeSet[String(id)]); });
    if (kept.length > maxEngines) {
      kept = kept.slice(0, maxEngines);
    }
    if (!state.hasInitializedSelection && !kept.length && active.length > 0) {
      kept = [String(active[0].selection_id || active[0].id)];
      state.hasInitializedSelection = true;
    } else if (active.length > 0) {
      state.hasInitializedSelection = true;
    }
    state.selectedIds = kept;
  }

  function getDispatchContext() {
    var active = activeConnections();
    var maxEngines = Math.max(1, Number(state.budget.max_engines_per_batch) || 4);
    var selectedSummaries = state.selectedIds.map(function (selId) {
      var found = findConnectionBySelectionId(selId);
      return found ? {
        selectionId: String(found.selection_id || found.id),
        label: String(found.label || found.provider_name || found.provider),
        provider: String(found.provider || ''),
        model: String(found.model || ''),
        configVersion: String(found.config_version || '')
      } : null;
    }).filter(Boolean);

    return {
      activeCount: active.length,
      selectedIds: state.selectedIds.slice(),
      selectedSummaries: selectedSummaries,
      maxEngines: maxEngines,
      dailyMaxCalls: Math.max(1, Number(state.budget.daily_max_calls) || 200),
      usedToday: Math.max(0, Number(state.budget.used_today) || 0),
      remainingToday: Math.max(0, Number(state.budget.remaining_today) || 0),
      unknownToday: Math.max(0, Number(state.budget.unknown_today) || 0)
    };
  }

  function setConnMessage(text, tone) {
    var el = $('#engineConnectionMsg');
    if (!el) return;
    el.textContent = text || '';
    el.className = 'form-msg' + (tone ? (' ' + tone) : '');
  }

  /* ---------------- 多引擎连接列表加载与渲染 ---------------- */
  function loadConnections(options) {
    options = options || {};
    var reqSeq = ++state.connectionsReqSeq;
    var ownerSnap = currentOwner();
    var formMutSnap = state.formMutationSeq;
    var listHost = $('#engineConnectionsListHost');

    if (listHost && !options.silent && !state.connectionsLoaded) {
      listHost.innerHTML = '<div class="state-tpl"><div class="st-icon">○</div><p>正在加载可用监测连接…</p></div>';
    }

    return apiGet('/api/v1/visibility/connections').then(function (payload) {
      /* GUARD_CONNECTIONS_RESPONSE_START */
      if (reqSeq !== state.connectionsReqSeq || !sameOwner(ownerSnap, currentOwner())) {
        return;
      }
      /* GUARD_CONNECTIONS_RESPONSE_END */

      state.connectionsLoaded = true;
      state.connections = Array.isArray(payload && payload.data) ? payload.data : [];
      state.providersCatalog = Array.isArray(payload && payload.providers) ? payload.providers : [];
      if (payload && payload.budget && typeof payload.budget === 'object') {
        state.budget = Object.assign({}, state.budget, payload.budget);
      }

      reconcileSelectedEngines();
      renderDailyBudgetBanner();
      renderConnectionsBadge();
      renderConnectionsList();
      renderEnginePickers();

      // 若用户正在编辑连接表单且已发生未保存输入，绝不用后台迟到刷新覆盖表单值
      /* GUARD_FORM_MUTATION_START */
      if (state.formOpen && state.editingId !== null && !state.formDirty && formMutSnap === state.formMutationSeq) {
        var latestEditing = findConnectionByRawId(state.editingId);
        if (latestEditing) {
          populateConnectionFormForEdit(latestEditing, true);
        }
      }
      /* GUARD_FORM_MUTATION_END */

      var b = bridge();
      if (b && typeof b.setExternalConfigured === 'function') {
        b.setExternalConfigured(activeConnections().length > 0);
      }
    }).catch(function (err) {
      if (err && err.identityChanged) return;
      if (reqSeq !== state.connectionsReqSeq || !sameOwner(ownerSnap, currentOwner())) return;
      if (listHost && !options.silent) {
        listHost.innerHTML = '<div class="state-tpl"><div class="st-icon">!</div><p>监测连接加载失败：' +
          esc(err && err.message || '请求失败') + '</p><button type="button" class="btn" data-conn-retry="1">重试</button></div>';
      }
    });
  }

  function renderDailyBudgetBanner() {
    var banner = $('#engineDailyBudgetBanner');
    if (!banner) return;
    var ctx = getDispatchContext();
    var exhausted = ctx.remainingToday <= 0;
    banner.className = 'gv-budget-box' + (exhausted ? ' gv-budget-over' : '');
    banner.innerHTML =
      '<div><strong>工作区今日监测调用预算硬上限：剩余 ' + fmtInt(ctx.remainingToday) + ' / ' + fmtInt(ctx.dailyMaxCalls) + ' 次</strong>' +
      '（今日已计入 ' + fmtInt(ctx.usedToday) + ' 次，其中待核对未知尝试 ' + fmtInt(ctx.unknownToday) + ' 次）</div>' +
      '<div class="muted">单次最多并排勾选 ' + fmtInt(ctx.maxEngines) + ' 个已启用引擎；未知尝试计入当日预算，防止断流异常重复扣费超支。</div>';
  }

  function renderConnectionsBadge() {
    var badge = $('#engineConnectionsBadge');
    if (!badge) return;
    var activeCount = activeConnections().length;
    var totalCount = state.connections.length;
    if (activeCount > 0) {
      badge.className = 'pill ok';
      badge.textContent = '已启用 ' + activeCount + ' / ' + totalCount + ' 个连接';
    } else if (totalCount > 0) {
      badge.className = 'pill warn';
      badge.textContent = '已保存 ' + totalCount + ' 个（均未启用）';
    } else {
      badge.className = 'pill neutral';
      badge.textContent = '未配置连接';
    }
  }

  function formatTestStatusPill(status) {
    if (status === 'passed') return '<span class="pill ok">探针通过</span>';
    if (status === 'failed') return '<span class="pill bad">探针未通过</span>';
    if (status === 'unknown') return '<span class="pill warn">结果待核对（未知不重发）</span>';
    return '<span class="pill neutral">未运行探针</span>';
  }

  function renderConnectionsList() {
    var host = $('#engineConnectionsListHost');
    if (!host) return;
    if (!state.connections.length) {
      host.innerHTML = '<div class="state-tpl"><div class="st-icon">○</div><h3>当前工作区暂无多引擎监测连接</h3>' +
        '<p>点击右上角「新增监测连接」配置豆包、阿里云百炼或 OpenAI 官方联网搜索连接（密钥加密保存，不会自动发起付费探针）。</p></div>';
      return;
    }

    var busy = Boolean(state.actionInFlightId) || state.saveInFlight || isSubmitInFlight();

    host.innerHTML = state.connections.map(function (conn) {
      var selId = String(conn.selection_id || conn.id);
      var readOnly = Boolean(conn.read_only);
      var activeBadge = conn.is_active
        ? '<span class="pill ok">已启用</span>'
        : '<span class="pill neutral">已停用</span>';
      var sourceBadge = readOnly
        ? '<span class="pill neutral">兼容默认槽位</span>'
        : '<span class="pill neutral">v' + esc(conn.revision || 1) + '</span>';
      var testInfo = conn.last_tested_at
        ? ('最近测试：' + fmtWhen(conn.last_tested_at))
        : '尚未执行手动联网测试';

      var actionsHtml =
        '<button type="button" class="btn ghost" data-conn-test="' + esc(selId) + '"' + (busy ? ' disabled' : '') + '>测试联网（计 1 次调用）</button>';

      if (!readOnly) {
        actionsHtml +=
          '<button type="button" class="btn ghost" data-conn-edit="' + esc(conn.id) + '"' + (busy ? ' disabled' : '') + '>编辑</button>' +
          '<button type="button" class="btn ghost" data-conn-toggle="' + esc(conn.id) + '"' + (busy ? ' disabled' : '') + '>' + (conn.is_active ? '停用' : '启用') + '</button>';

        if (Number(state.confirmDeleteId) === Number(conn.id)) {
          actionsHtml +=
            '<button type="button" class="btn primary" data-conn-delete-confirm="' + esc(conn.id) + '"' + (busy ? ' disabled' : '') + '>确认删除（保留历史记录）</button>' +
            '<button type="button" class="btn ghost" data-conn-delete-cancel="' + esc(conn.id) + '"' + (busy ? ' disabled' : '') + '>取消</button>';
        } else {
          actionsHtml +=
            '<button type="button" class="btn ghost" data-conn-delete="' + esc(conn.id) + '"' + (busy ? ' disabled' : '') + '>删除</button>';
        }
      }

      return '<div class="gv-conn-card" data-conn-card="' + esc(selId) + '">' +
        '<div class="gv-conn-head">' +
          '<div class="gv-conn-title">' +
            '<span>' + esc(conn.label || conn.provider_name || conn.provider) + '</span>' +
            activeBadge +
            sourceBadge +
            formatTestStatusPill(conn.last_test_status) +
          '</div>' +
          '<div class="gv-conn-actions">' + actionsHtml + '</div>' +
        '</div>' +
        '<div class="gv-conn-meta">' +
          '供应商：<strong>' + esc(conn.provider_name || conn.provider) + '</strong> · 模型：<strong>' + esc(conn.model || '—') + '</strong>' +
          ' · 协议：<span class="gv-mono">' + esc(conn.protocol_version || '—') + '</span>' +
          ' · 密钥掩码：<span class="gv-mono">' + esc(conn.key_preview || conn.masked_key || '已脱敏') + '</span>' +
        '</div>' +
        '<div class="gv-conn-meta">' +
          '接入地址：<span class="gv-mono">' + esc(conn.base_url || '—') + '</span>' +
          ' · 语言：' + esc(conn.locale || 'zh-CN') +
          (conn.config_version ? (' · 切片版本：<span class="gv-mono">' + esc(conn.config_version) + '</span>') : '') +
          ' · ' + testInfo +
        '</div>' +
      '</div>';
    }).join('');
  }

  /* ---------------- 引擎多选器与实时预算同步 ---------------- */
  function renderSingleEnginePicker(host, scopePrefix) {
    if (!host) return;
    var active = activeConnections();
    var maxEngines = Math.max(1, Number(state.budget.max_engines_per_batch) || 4);
    var disabledAll = isSubmitInFlight();

    if (!active.length) {
      host.innerHTML =
        '<span class="fld-label">参与本轮采样的联网引擎（必选 1–' + esc(maxEngines) + ' 个）</span>' +
        '<div class="gv-sov-banner">当前没有已启用的监测连接。请先在上方「多引擎监测连接管理」启用已有连接或新增连接。</div>';
      return;
    }

    var selectedLookup = {};
    state.selectedIds.forEach(function (id) { selectedLookup[String(id)] = true; });
    var reachedMax = state.selectedIds.length >= maxEngines;

    var cardsHtml = active.map(function (conn) {
      var selId = String(conn.selection_id || conn.id);
      var checked = Boolean(selectedLookup[selId]);
      var disableOption = disabledAll || (!checked && reachedMax);
      var inputId = scopePrefix + '-engine-' + selId.replace(/[^A-Za-z0-9_-]/g, '_');

      return '<label class="gv-engine-option' + (checked ? ' is-selected' : '') + '" for="' + esc(inputId) + '">' +
        '<input type="checkbox" id="' + esc(inputId) + '" data-engine-select="' + esc(selId) + '"' +
          (checked ? ' checked' : '') + (disableOption ? ' disabled' : '') + '>' +
        '<div>' +
          '<div><strong>' + esc(conn.label || conn.provider_name) + '</strong></div>' +
          '<div class="muted">' + esc(conn.provider_name || conn.provider) + ' · ' + esc(conn.model) + '</div>' +
          '<div class="muted gv-mono">' + esc(conn.protocol_version || '') + '</div>' +
        '</div>' +
      '</label>';
    }).join('');

    host.innerHTML =
      '<span class="fld-label">参与本轮并排采样的联网引擎（已勾选 ' + esc(state.selectedIds.length) + ' / 最多 ' + esc(maxEngines) + ' 个；每个引擎独立切片，不跨引擎混算平均）</span>' +
      '<div class="gv-engine-grid">' + cardsHtml + '</div>';
  }

  function renderEnginePickers() {
    renderSingleEnginePicker($('#cohortEnginePickerHost'), 'cohort');
    renderSingleEnginePicker($('#freeRunEnginePickerHost'), 'free');
  }

  function toggleEngineSelection(selId, shouldCheck) {
    if (isSubmitInFlight()) return;
    selId = String(selId || '');
    var maxEngines = Math.max(1, Number(state.budget.max_engines_per_batch) || 4);
    var existsIdx = state.selectedIds.indexOf(selId);

    if (shouldCheck) {
      if (existsIdx === -1 && state.selectedIds.length < maxEngines && findConnectionBySelectionId(selId)) {
        state.selectedIds.push(selId);
      }
    } else if (existsIdx !== -1) {
      state.selectedIds.splice(existsIdx, 1);
    }

    renderEnginePickers();
    var b = bridge();
    if (b && typeof b.notifyEnginesChanged === 'function') {
      b.notifyEnginesChanged();
    }
  }

  /* ---------------- 新增 / 编辑监测连接表单 ---------------- */
  function syncProviderPresetHints(applyDefaults) {
    var provEl = $('#engineConnProvider');
    var provider = String(provEl ? provEl.value : 'volces');
    var preset = PROVIDER_DEFAULTS[provider] || PROVIDER_DEFAULTS.volces;
    var baseEl = $('#engineConnBaseUrl'), modelEl = $('#engineConnModel'), hintEl = $('#engineConnHostHint');
    if (baseEl) {
      baseEl.placeholder = preset.baseUrl;
      if (applyDefaults) baseEl.value = preset.baseUrl;
    }
    if (modelEl) {
      modelEl.placeholder = '例如：' + preset.model;
      if (applyDefaults && !modelEl.value) modelEl.value = '';
    }
    if (hintEl) {
      hintEl.textContent = preset.hostHint;
    }
  }

  function openNewConnectionForm() {
    if (state.saveInFlight) return;
    state.formOpen = true;
    state.editingId = null;
    state.editingOriginal = null;
    state.formDirty = false;
    state.formMutationSeq += 1;

    var form = $('#engineConnectionForm'), toggleBtn = $('#toggleEngineConnFormBtn'), title = $('#engineConnFormTitle');
    var provEl = $('#engineConnProvider'), labelEl = $('#engineConnLabel'), modelEl = $('#engineConnModel');
    var baseEl = $('#engineConnBaseUrl'), keyEl = $('#engineConnApiKey'), locEl = $('#engineConnLocale');
    var regEl = $('#engineConnRegion'), activeEl = $('#engineConnIsActive');
    var keyLabel = $('#engineConnApiKeyLabel'), keyHelp = $('#engineConnApiKeyHelp');

    if (form) form.hidden = false;
    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'true');
    if (title) title.textContent = '新增官方联网监测连接';
    if (provEl) provEl.value = 'dashscope';
    if (labelEl) labelEl.value = '';
    if (modelEl) modelEl.value = '';
    if (keyEl) { keyEl.value = ''; keyEl.required = true; keyEl.placeholder = '填入该供应商 API Key'; }
    if (keyLabel) keyLabel.textContent = 'API Key（必填，加密保存）';
    if (keyHelp) keyHelp.textContent = '界面仅展示脱敏尾号；不会进入日志或前端快照。';
    if (locEl) locEl.value = 'zh-CN';
    if (regEl) regEl.value = '';
    // 硬边界：新增默认不自动启用，也不自动发起付费探针
    if (activeEl) activeEl.checked = false;
    syncProviderPresetHints(true);
    if (baseEl) baseEl.value = PROVIDER_DEFAULTS.dashscope.baseUrl;
  }

  function populateConnectionFormForEdit(conn, preserveToggleFocus) {
    if (!conn || conn.read_only) return;
    state.formOpen = true;
    state.editingId = Number(conn.id);
    state.editingOriginal = {
      provider: String(conn.provider || ''),
      base_url: String(conn.base_url || '').replace(/\/+$/, '')
    };
    if (!preserveToggleFocus) {
      state.formDirty = false;
      state.formMutationSeq += 1;
    }

    var form = $('#engineConnectionForm'), toggleBtn = $('#toggleEngineConnFormBtn'), title = $('#engineConnFormTitle');
    var provEl = $('#engineConnProvider'), labelEl = $('#engineConnLabel'), modelEl = $('#engineConnModel');
    var baseEl = $('#engineConnBaseUrl'), keyEl = $('#engineConnApiKey'), locEl = $('#engineConnLocale');
    var regEl = $('#engineConnRegion'), activeEl = $('#engineConnIsActive');
    var keyLabel = $('#engineConnApiKeyLabel'), keyHelp = $('#engineConnApiKeyHelp');

    if (form) form.hidden = false;
    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'true');
    if (title) title.textContent = '编辑监测连接 #' + conn.id + '（当前版本 v' + (conn.revision || 1) + '）';
    if (provEl) provEl.value = String(conn.provider || 'volces');
    syncProviderPresetHints(false);
    if (labelEl) labelEl.value = String(conn.label || '');
    if (modelEl) modelEl.value = String(conn.model || '');
    if (baseEl) baseEl.value = String(conn.base_url || '');
    if (keyEl) {
      keyEl.value = '';
      keyEl.required = false;
      keyEl.placeholder = '当前密钥 ' + (conn.key_preview || conn.masked_key || '已加密') + '；留空保持不变';
    }
    if (keyLabel) keyLabel.textContent = '更换 API Key（留空保持原密钥；改供应商或地址必填新 Key）';
    if (keyHelp) keyHelp.textContent = '任何密钥、模型或地址变更都会递增连接 revision，使排队中的旧任务安全拦截。';
    if (locEl) locEl.value = String(conn.locale || 'zh-CN');
    if (regEl) regEl.value = String(conn.region || '');
    if (activeEl) activeEl.checked = Boolean(conn.is_active);
  }

  function closeConnectionForm() {
    state.formOpen = false;
    state.editingId = null;
    state.editingOriginal = null;
    state.formDirty = false;
    state.formMutationSeq += 1;
    var form = $('#engineConnectionForm'), toggleBtn = $('#toggleEngineConnFormBtn'), keyEl = $('#engineConnApiKey');
    if (keyEl) keyEl.value = '';
    if (form) form.hidden = true;
    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
  }

  function submitConnectionForm(e) {
    if (e && typeof e.preventDefault === 'function') e.preventDefault();
    if (state.saveInFlight) return;

    var provEl = $('#engineConnProvider'), labelEl = $('#engineConnLabel'), modelEl = $('#engineConnModel');
    var baseEl = $('#engineConnBaseUrl'), keyEl = $('#engineConnApiKey'), locEl = $('#engineConnLocale');
    var regEl = $('#engineConnRegion'), activeEl = $('#engineConnIsActive'), saveBtn = $('#saveEngineConnBtn');

    var provider = String(provEl ? provEl.value : '').trim();
    var label = String(labelEl ? labelEl.value : '').trim();
    var model = String(modelEl ? modelEl.value : '').trim();
    var baseUrl = String(baseEl ? baseEl.value : '').trim().replace(/\/+$/, '');
    var apiKey = String(keyEl ? keyEl.value : '').trim();
    var locale = String(locEl ? locEl.value : 'zh-CN').trim() || 'zh-CN';
    var region = String(regEl ? regEl.value : '').trim();
    var isActive = Boolean(activeEl && activeEl.checked);

    if (!provider || !model || !baseUrl) {
      setConnMessage('请完整填写供应商、模型名称和官方 HTTPS 接入地址。', 'err');
      return;
    }
    if (!/^https:\/\//i.test(baseUrl)) {
      setConnMessage('监测接入地址必须使用 HTTPS 协议。', 'err');
      return;
    }

    var isEditing = state.editingId !== null;
    if (!isEditing && !apiKey) {
      setConnMessage('新增监测连接必须填写对应供应商的 API Key。', 'err');
      return;
    }
    if (isEditing && state.editingOriginal) {
      var endpointOrProviderChanged = provider !== state.editingOriginal.provider || baseUrl !== state.editingOriginal.base_url;
      if (endpointOrProviderChanged && !apiKey) {
        setConnMessage('修改供应商或接入地址时禁止沿用旧密钥，请重新填写新目标的 API Key。', 'err');
        return;
      }
    }

    var payload = {
      provider: provider,
      label: label || null,
      base_url: baseUrl,
      model: model,
      locale: locale,
      region: region || null,
      is_active: isActive
    };
    if (apiKey) {
      payload.api_key = apiKey;
    }

    var ownerSnap = currentOwner();
    var editingIdSnap = state.editingId;
    state.saveInFlight = true;
    if (saveBtn) saveBtn.disabled = true;
    setConnMessage(isEditing ? '正在更新监测连接…' : '正在保存监测连接（不自动发送付费探针）…', '');

    var req = isEditing
      ? apiPatch('/api/v1/visibility/connections/' + encodeURIComponent(editingIdSnap), payload)
      : apiPost('/api/v1/visibility/connections', payload);

    req.then(function (resp) {
      if (!sameOwner(ownerSnap, currentOwner())) return;
      if (keyEl) keyEl.value = '';
      closeConnectionForm();
      setConnMessage((resp && resp.message) || '监测连接已保存。如需验证连通性可点击「测试联网」。', 'ok');
      return loadConnections({ silent: true });
    }).catch(function (err) {
      if (err && err.identityChanged) return;
      if (!sameOwner(ownerSnap, currentOwner())) return;
      setConnMessage('保存监测连接失败：' + (err && err.message || '请求失败'), 'err');
    }).then(function () {
      state.saveInFlight = false;
      if (saveBtn) saveBtn.disabled = false;
      renderConnectionsList();
    });
  }

  function handleToggleConnectionActive(rawId) {
    if (state.actionInFlightId || state.saveInFlight) return;
    var conn = findConnectionByRawId(rawId);
    if (!conn) return;
    var ownerSnap = currentOwner();
    state.actionInFlightId = String(rawId);
    renderConnectionsList();
    setConnMessage('正在更新连接启用状态…', '');

    apiPatch('/api/v1/visibility/connections/' + encodeURIComponent(rawId), {
      is_active: !conn.is_active
    }).then(function (resp) {
      if (!sameOwner(ownerSnap, currentOwner())) return;
      setConnMessage((resp && resp.message) || (conn.is_active ? '连接已停用。' : '连接已启用。'), 'ok');
      return loadConnections({ silent: true });
    }).catch(function (err) {
      if (err && err.identityChanged) return;
      if (!sameOwner(ownerSnap, currentOwner())) return;
      setConnMessage('切换状态失败：' + (err && err.message || '请求失败'), 'err');
    }).then(function () {
      state.actionInFlightId = null;
      renderConnectionsList();
    });
  }

  function handleDeleteConnection(rawId) {
    if (state.actionInFlightId || state.saveInFlight) return;
    var ownerSnap = currentOwner();
    state.actionInFlightId = String(rawId);
    state.confirmDeleteId = null;
    renderConnectionsList();
    setConnMessage('正在删除连接…', '');

    apiDelete('/api/v1/visibility/connections/' + encodeURIComponent(rawId))
      .then(function (resp) {
        if (!sameOwner(ownerSnap, currentOwner())) return;
        if (Number(state.editingId) === Number(rawId)) {
          closeConnectionForm();
        }
        setConnMessage((resp && resp.message) || '监测连接已删除，既有历史监测记录与快照保留不变。', 'ok');
        return loadConnections({ silent: true });
      })
      .catch(function (err) {
        if (err && err.identityChanged) return;
        if (!sameOwner(ownerSnap, currentOwner())) return;
        setConnMessage('删除连接失败：' + (err && err.message || '请求失败'), 'err');
      })
      .then(function () {
        state.actionInFlightId = null;
        renderConnectionsList();
      });
  }

  function handleTestConnection(selId) {
    if (state.actionInFlightId || state.saveInFlight) return;
    var ownerSnap = currentOwner();
    state.actionInFlightId = String(selId);
    renderConnectionsList();
    setConnMessage('正在通过官方 Responses + web_search 发起真实联网探针（未知状态绝不自动重试）…', '');

    apiPost('/api/v1/visibility/connections/' + encodeURIComponent(selId) + '/test', {})
      .then(function (resp) {
        if (!sameOwner(ownerSnap, currentOwner())) return;
        var msg = (resp && resp.message) || '官方联网搜索连接测试通过。';
        setConnMessage(msg, 'ok');
        return loadConnections({ silent: true });
      })
      .catch(function (err) {
        if (err && err.identityChanged) return;
        if (!sameOwner(ownerSnap, currentOwner())) return;
        var isUnknown = Number(err && err.status) === 503 || Boolean(err && err.body && err.body.pending_reconciliation);
        setConnMessage(
          isUnknown
            ? ((err && err.message) || '联网探针结果未知，为防止重复计费未自动重试；请核对供应商账单或稍后手动复测。')
            : ('连接测试未通过：' + (err && err.message || '请求失败')),
          isUnknown ? 'warn' : 'err'
        );
        return loadConnections({ silent: true });
      })
      .then(function () {
        state.actionInFlightId = null;
        renderConnectionsList();
      });
  }

  /* ---------------- 同问题多引擎并排对比视图 ---------------- */
  function loadComparison(projectId, options) {
    options = options || {};
    var host = $('#multiEngineComparisonHost');
    var groupSelect = $('#comparisonGroupSelect');
    if (!host) return Promise.resolve();

    if (!projectId) {
      state.comparisonReqSeq += 1;
      state.comparisonData = null;
      if (groupSelect) {
        groupSelect.innerHTML = '<option value="">暂无可用项目</option>';
        groupSelect.disabled = true;
      }
      host.innerHTML = '<div class="state-tpl"><div class="st-icon">○</div><h3>暂无可用项目</h3><p>选择项目后可查看同问题多引擎并排对比。</p></div>';
      return Promise.resolve();
    }

    var reqSeq = ++state.comparisonReqSeq;
    var ownerSnap = currentOwner();
    var targetGroupId = options.comparisonGroupId !== undefined
      ? String(options.comparisonGroupId || '')
      : state.selectedComparisonGroupId;

    if (!options.background) {
      host.innerHTML = '<div class="skeleton" role="status" aria-label="加载中"><div class="sk w80"></div><div class="sk w60"></div><div class="sk w40"></div></div>';
    }

    var url = '/api/v1/visibility/comparison?project_id=' + encodeURIComponent(projectId);
    if (targetGroupId) {
      url += '&comparison_group_id=' + encodeURIComponent(targetGroupId);
    }

    return apiGet(url).then(function (payload) {
      /* GUARD_COMPARISON_RESPONSE_START */
      if (reqSeq !== state.comparisonReqSeq || Number(currentProjectId()) !== Number(projectId) || !sameOwner(ownerSnap, currentOwner())) {
        return;
      }
      /* GUARD_COMPARISON_RESPONSE_END */

      var data = (payload && payload.data) || null;
      state.comparisonData = data;
      state.selectedComparisonGroupId = String((data && data.selected_comparison_group_id) || '');
      renderComparisonGroupSelector(data);
      renderComparisonBody(data);
    }).catch(function (err) {
      if (err && err.identityChanged) return;
      if (reqSeq !== state.comparisonReqSeq || Number(currentProjectId()) !== Number(projectId) || !sameOwner(ownerSnap, currentOwner())) return;
      if (!options.background) {
        host.innerHTML = '<div class="state-tpl"><div class="st-icon">!</div><p>多引擎对比加载失败：' +
          esc(err && err.message || '请求失败') + '</p><button type="button" class="btn" data-cmp-retry="1">重试</button></div>';
      }
    });
  }

  function renderComparisonGroupSelector(data) {
    var select = $('#comparisonGroupSelect');
    if (!select) return;
    var groups = data && Array.isArray(data.available_groups) ? data.available_groups : [];
    if (!groups.length) {
      select.innerHTML = '<option value="">暂无多引擎对比批次</option>';
      select.disabled = true;
      return;
    }
    select.innerHTML = groups.map(function (g) {
      var title = g.question_set_name
        ? (g.question_set_name + (g.version_number ? (' v' + g.version_number) : ''))
        : '自由提问批次';
      var text = title + ' · ' + (g.engine_count || 1) + ' 引擎 · ' + fmtWhen(g.created_at);
      return '<option value="' + esc(g.comparison_group_id) + '">' + esc(text) + '</option>';
    }).join('');
    if (state.selectedComparisonGroupId) {
      select.value = state.selectedComparisonGroupId;
    }
    select.disabled = false;
  }

  function outcomePill(outcome, status) {
    if (outcome === 'qualified') return '<span class="pill ok">合格联网回答</span>';
    if (outcome === 'unknown' || status === 'reconciliation_required') return '<span class="pill warn">待核对（未知不重发）</span>';
    if (outcome === 'no_search') return '<span class="pill bad">未触发实际搜索</span>';
    if (outcome === 'empty_answer') return '<span class="pill bad">空回答</span>';
    if (outcome === 'in_progress') return '<span class="pill warn">采样进行中</span>';
    if (outcome === 'not_sampled') return '<span class="pill neutral">未参与采样</span>';
    return '<span class="pill bad">失败</span>';
  }

  function renderComparisonCell(cell) {
    var searchLine = cell.search_performed === true
      ? ('是（检索 ' + fmtInt(cell.search_call_count || 0) + ' 次）')
      : (cell.search_performed === false ? '否（未发生 web_search）' : '待定');

    var brandEvidenceHtml = '';
    if (cell.qualified_completed) {
      var brandTag = cell.brand_mentioned === true
        ? ('<span class="pill ok">提及本品牌</span> ' + (cell.matched_brand_terms && cell.matched_brand_terms.length ? ('<span class="muted">命中：' + esc(cell.matched_brand_terms.join('、')) + '</span>') : ''))
        : (cell.brand_mentioned === false
          ? '<span class="pill neutral">未提及本品牌</span>'
          : '<span class="muted">未配置本品牌词</span>');
      var compTag = cell.competitors_mentioned && cell.competitors_mentioned.length
        ? ('<div class="muted">提及竞品：' + esc(cell.competitors_mentioned.join('、')) + '</div>')
        : '<div class="muted">提及竞品：无</div>';
      brandEvidenceHtml = '<div>' + brandTag + '</div>' + compTag;
    } else {
      brandEvidenceHtml = '<div class="muted">缺失/异常样本不判定「品牌未提及」，亦不计入合格分母。</div>';
    }

    var citationLine = cell.qualified_completed
      ? ('<div><strong>正文引用 ' + fmtInt(cell.answer_citation_count || 0) + ' 条</strong> · <strong>检索参考 ' + fmtInt(cell.retrieval_source_count || 0) + ' 条</strong>' +
        (cell.citation_status === 'sources_without_inline_anchors' ? ' <span class="muted">（上游仅返回检索参考，无正文内联引注）</span>' : '') +
        '</div>')
      : ('<div class="muted">正文引用 — · 检索参考 ' + fmtInt(cell.retrieval_source_count || 0) + ' 条</div>');

    var bodyHtml = cell.qualified_completed && cell.answer_excerpt
      ? ('<div class="gv-cmp-excerpt">' + esc(cell.answer_excerpt) + '</div>')
      : ('<div class="gv-cmp-excerpt">' + esc(cell.missing_reason || '暂无可用回答内容') + '</div>');

    var detailBtn = cell.run_id
      ? ('<div><button type="button" class="btn ghost" data-open-cmp-run="' + esc(cell.run_id) + '">查看运行 #' + esc(cell.run_id) + ' 详情</button></div>')
      : '';

    return '<div class="gv-cmp-cell" data-cmp-engine="' + esc(cell.engine_key) + '">' +
      '<div class="gv-conn-head">' +
        '<strong>' + esc(cell.engine_label || cell.provider_name || cell.provider) + '</strong>' +
        outcomePill(cell.outcome, cell.status) +
      '</div>' +
      '<div class="muted">' +
        '模型：' + esc(cell.model || '—') +
        ' · 协议：<span class="gv-mono">' + esc(cell.protocol_version || '—') + '</span>' +
        ' · 语言：' + esc(cell.locale || 'zh-CN') +
      '</div>' +
      '<div class="muted">实际联网搜索：<strong>' + searchLine + '</strong> · 完成时间：' + fmtWhen(cell.completed_at) + '</div>' +
      brandEvidenceHtml +
      citationLine +
      bodyHtml +
      detailBtn +
    '</div>';
  }

  function renderComparisonBody(data) {
    var host = $('#multiEngineComparisonHost');
    if (!host) return;
    var engines = data && Array.isArray(data.engines) ? data.engines : [];
    var questions = data && Array.isArray(data.questions) ? data.questions : [];
    var disclaimer = (data && data.sampling_disclaimer) || '供应商联网 API 采样，非消费端 App 真实排名，无跨引擎综合评分';

    if (!questions.length || !engines.length) {
      host.innerHTML =
        '<div class="gv-sov-stack">' +
          '<div class="gv-cmp-disclaimer"><strong>采样边界声明：</strong>' + esc(disclaimer) + '。</div>' +
          '<div class="state-tpl"><div class="st-icon">○</div><h3>当前项目暂无多引擎对比记录</h3>' +
          '<p>前往「发起监测」勾选 1–4 个已启用的官方联网引擎（豆包 / 阿里云百炼 / OpenAI）执行采样，这里将按同一问题并排对照各引擎证据。</p></div>' +
        '</div>';
      return;
    }

    var engineSummaryHtml = engines.map(function (eng) {
      return '<div class="gv-subcard" data-cmp-engine-summary="' + esc(eng.engine_key) + '">' +
        '<h3>' + esc(eng.engine_label || eng.provider_name) + '</h3>' +
        '<div class="muted">供应商：' + esc(eng.provider_name || eng.provider) + ' · 模型：<strong>' + esc(eng.model) + '</strong></div>' +
        '<div class="muted">协议：<span class="gv-mono">' + esc(eng.protocol_version) + '</span> · 语言：' + esc(eng.locale || 'zh-CN') + '</div>' +
        '<div class="muted">独立切片：<span class="gv-mono">' + esc(eng.config_version || '—') + '</span></div>' +
        '<div class="gv-meta-line">合格完成 <strong>' + fmtInt(eng.qualified_completed_count || 0) + '</strong> / 计划 ' + fmtInt(eng.planned_count || 0) +
          ' · 待核对 ' + fmtInt(eng.unknown_count || 0) +
          ' · 未搜索 ' + fmtInt(eng.no_search_count || 0) +
          ' · 失败 ' + fmtInt(eng.failed_count || 0) +
        '</div>' +
      '</div>';
    }).join('');

    var questionCardsHtml = questions.map(function (qItem, idx) {
      var brandLabel = qItem.brand_type === 'branded' || qItem.is_branded === true
        ? '<span class="pill neutral">含品牌词</span>'
        : (qItem.brand_type === 'unbranded' || qItem.is_branded === false ? '<span class="pill neutral">非品牌词</span>' : '');
      var tierLabel = qItem.intent_tier
        ? ('<span class="pill neutral">' + esc(({ research: '研究认知', comparison: '方案对比', purchase: '购买决策' })[qItem.intent_tier] || qItem.intent_tier) + '</span>')
        : '';
      var cells = Array.isArray(qItem.cells) ? qItem.cells : [];

      return '<div class="gv-cmp-question-card" data-cmp-question="' + esc(qItem.question_key || idx) + '">' +
        '<div class="gv-conn-head">' +
          '<div class="gv-conn-title"><span>Q' + (idx + 1) + '：' + esc(qItem.question) + '</span>' + brandLabel + tierLabel + '</div>' +
        '</div>' +
        '<div class="gv-cmp-grid">' + cells.map(renderComparisonCell).join('') + '</div>' +
      '</div>';
    }).join('');

    host.innerHTML =
      '<div class="gv-sov-stack">' +
        '<div class="gv-cmp-disclaimer">' +
          '<strong>供应商联网 API 采样（非消费端 App 排名）：</strong>' + esc(disclaimer) +
          '。各引擎协议、信源格式与检索策略不同，仅并排呈现原始证据，绝不输出跨引擎加权总分。' +
        '</div>' +
        '<div class="gv-cmp-engines">' + engineSummaryHtml + '</div>' +
        questionCardsHtml +
      '</div>';
  }

  /* ---------------- 事件绑定与生命周期接线 ---------------- */
  function bindEvents() {
    var toggleFormBtn = $('#toggleEngineConnFormBtn');
    if (toggleFormBtn) toggleFormBtn.addEventListener('click', function () {
      if (state.formOpen && state.editingId === null) {
        closeConnectionForm();
      } else {
        setConnMessage('', '');
        openNewConnectionForm();
      }
    });

    var cancelBtn = $('#cancelEngineConnEditBtn');
    if (cancelBtn) cancelBtn.addEventListener('click', function () {
      setConnMessage('', '');
      closeConnectionForm();
    });

    var refreshConnBtn = $('#refreshEngineConnectionsBtn');
    if (refreshConnBtn) refreshConnBtn.addEventListener('click', function () {
      loadConnections();
    });

    var provEl = $('#engineConnProvider');
    if (provEl) provEl.addEventListener('change', function () {
      state.formDirty = true;
      state.formMutationSeq += 1;
      syncProviderPresetHints(state.editingId === null);
    });

    var connForm = $('#engineConnectionForm');
    if (connForm) {
      connForm.addEventListener('input', function () {
        state.formDirty = true;
        state.formMutationSeq += 1;
      });
      connForm.addEventListener('change', function () {
        state.formDirty = true;
        state.formMutationSeq += 1;
      });
      connForm.addEventListener('submit', submitConnectionForm);
    }

    var connListHost = $('#engineConnectionsListHost');
    if (connListHost) connListHost.addEventListener('click', function (event) {
      var target = event.target;
      if (!target || typeof target.closest !== 'function') return;

      var retryBtn = target.closest('[data-conn-retry]');
      if (retryBtn) { loadConnections(); return; }

      var testBtn = target.closest('[data-conn-test]');
      if (testBtn) { handleTestConnection(testBtn.getAttribute('data-conn-test')); return; }

      var editBtn = target.closest('[data-conn-edit]');
      if (editBtn) {
        var found = findConnectionByRawId(editBtn.getAttribute('data-conn-edit'));
        if (found) {
          setConnMessage('', '');
          populateConnectionFormForEdit(found, false);
        }
        return;
      }

      var toggleBtn = target.closest('[data-conn-toggle]');
      if (toggleBtn) { handleToggleConnectionActive(toggleBtn.getAttribute('data-conn-toggle')); return; }

      var delBtn = target.closest('[data-conn-delete]');
      if (delBtn) {
        state.confirmDeleteId = Number(delBtn.getAttribute('data-conn-delete'));
        renderConnectionsList();
        return;
      }

      var delCancelBtn = target.closest('[data-conn-delete-cancel]');
      if (delCancelBtn) {
        state.confirmDeleteId = null;
        renderConnectionsList();
        return;
      }

      var delConfirmBtn = target.closest('[data-conn-delete-confirm]');
      if (delConfirmBtn) {
        handleDeleteConnection(delConfirmBtn.getAttribute('data-conn-delete-confirm'));
      }
    });

    ['#cohortEnginePickerHost', '#freeRunEnginePickerHost'].forEach(function (sel) {
      var pickerHost = $(sel);
      if (!pickerHost) return;
      pickerHost.addEventListener('change', function (event) {
        var t = event.target;
        var selId = t && t.getAttribute ? t.getAttribute('data-engine-select') : null;
        if (selId) {
          toggleEngineSelection(selId, Boolean(t.checked));
        }
      });
    });

    var groupSelect = $('#comparisonGroupSelect');
    if (groupSelect) groupSelect.addEventListener('change', function () {
      state.selectedComparisonGroupId = String(groupSelect.value || '');
      if (state.projectId) {
        loadComparison(state.projectId, { comparisonGroupId: state.selectedComparisonGroupId });
      }
    });

    var refreshCmpBtn = $('#refreshComparisonBtn');
    if (refreshCmpBtn) refreshCmpBtn.addEventListener('click', function () {
      if (state.projectId) {
        loadComparison(state.projectId, { comparisonGroupId: state.selectedComparisonGroupId });
      }
    });

    var cmpHost = $('#multiEngineComparisonHost');
    if (cmpHost) cmpHost.addEventListener('click', function (event) {
      var target = event.target;
      if (!target || typeof target.closest !== 'function') return;
      var retryBtn = target.closest('[data-cmp-retry]');
      if (retryBtn && state.projectId) {
        loadComparison(state.projectId, { comparisonGroupId: state.selectedComparisonGroupId });
        return;
      }
      var detailBtn = target.closest('[data-open-cmp-run]');
      if (detailBtn) {
        var runId = Number(detailBtn.getAttribute('data-open-cmp-run'));
        var b = bridge();
        if (runId > 0 && b && typeof b.openDetail === 'function') {
          b.openDetail(runId);
        }
      }
    });
  }

  function onProjectChange(projectId) {
    state.projectId = projectId ? Number(projectId) : null;
    state.selectedComparisonGroupId = '';
    state.comparisonData = null;
    loadComparison(state.projectId);
  }

  function onBatchSubmitted(projectId, batchPayload) {
    loadConnections({ silent: true });
    if (projectId && Number(state.projectId) === Number(projectId)) {
      var nextGroup = batchPayload && batchPayload.comparison_group_id ? String(batchPayload.comparison_group_id) : '';
      if (nextGroup) state.selectedComparisonGroupId = nextGroup;
      loadComparison(projectId, { background: true, comparisonGroupId: state.selectedComparisonGroupId });
    }
  }

  function bootstrap() {
    loadConnections();
  }

  window.GEO_VISIBILITY_ENGINES = {
    isLoaded: function () { return state.connectionsLoaded; },
    getDispatchContext: getDispatchContext,
    bootstrap: bootstrap,
    loadConnections: loadConnections,
    loadComparison: loadComparison,
    onProjectChange: onProjectChange,
    onBatchSubmitted: onBatchSubmitted
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindEvents);
  } else {
    bindEvents();
  }
})();
