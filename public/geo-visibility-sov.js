/* ============================================================================
   GEO-02：竞品声量（SOV）与高频信源挖掘独立前端模块（geo-visibility-sov.js）
   红线遵守：
     - 默认零额外模型调用：仅消费真实确定性统计端点（entity-config / sov-summary）；
     - 同口径切分：严禁跨问集版本或跨模型配置混算，branded 与 unbranded 严格分列切换；
     - 反误导展示：SOV 分母为 0 显示「无样本」（绝不显示 0%），显式标注「样本回答声量，非市场份额」；
     - 正文引用与检索参考严格双列分离，孤立 [1] 标为「不可判定（unverifiable）」；
     - 切项目 / 切工作区账号严格核对请求序号与身份快照，彻底丢弃迟到响应（LESSONS.md）；
     - 零内联 style 属性、零硬编码新色值，全部复用 geo-tokens.css 设计令牌。
   ============================================================================ */
(function () {
  'use strict';

  var MAX_COMPETITORS = 10;

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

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

  function fmtPct(rate) {
    if (rate == null || !Number.isFinite(Number(rate))) return null;
    return (Number(rate) * 100).toFixed(1) + '%';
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

  function apiGet(path) {
    var b = bridge();
    if (!b || typeof b.apiGet !== 'function') return Promise.reject(new Error('可见性桥接尚未就绪'));
    return b.apiGet(path);
  }

  function apiPut(path, payload) {
    var b = bridge();
    if (!b || typeof b.apiReq !== 'function') return Promise.reject(new Error('可见性桥接尚未就绪'));
    return b.apiReq(path, {
      method: 'PUT',
      body: JSON.stringify(payload || {})
    });
  }

  var state = {
    projectId: null,
    entityConfig: null,
    draftCompetitors: [],
    entityExpanded: false,
    entityLoadSeq: 0,
    entitySaveInFlight: false,
    sovLoadSeq: 0,
    sovData: null,
    cohortCatalog: [],
    selectedScopeValue: '',
    activeStratum: 'unbranded',
    sourceLeaderboardView: 'hosts',
    activeEvidence: null
  };

  /* ---------------- 辅助解析与歧义词预检 ---------------- */
  function splitCsvInput(raw) {
    var seen = {};
    return String(raw || '')
      .split(/[,，、;\n\r]+/)
      .map(function (item) { return item.trim(); })
      .filter(function (item) {
        if (!item) return false;
        var key = item.toLowerCase();
        if (seen[key]) return false;
        seen[key] = true;
        return true;
      });
  }

  function detectAmbiguousTerm(term) {
    var t = String(term || '').trim();
    if (!t) return null;
    if (/^\d+$/.test(t)) return '纯数字极易与编号重名';
    if (/^[\x20-\x7E]+$/.test(t)) {
      if (t.replace(/\s+/g, '').length <= 3) return '短英文/缩写（≤3 字符）易与通用缩写重名';
      return null;
    }
    if (Array.from(t).length <= 2) return '短词（≤2 字）可能与日常通用词重名';
    return null;
  }

  function collectDraftAmbiguities() {
    var brandInput = $('#entityBrandName'), aliasInput = $('#entityBrandAliases');
    var warnings = [];
    var allTerms = [];
    var bn = String(brandInput ? brandInput.value : '').trim();
    if (bn) allTerms.push({ owner: '本品牌', term: bn });
    splitCsvInput(aliasInput ? aliasInput.value : '').forEach(function (al) {
      allTerms.push({ owner: '本品牌别名', term: al });
    });
    state.draftCompetitors.forEach(function (comp, idx) {
      var cn = String(comp.name || '').trim();
      if (cn) allTerms.push({ owner: '竞品 #' + (idx + 1), term: cn });
      splitCsvInput(comp.aliasesText || '').forEach(function (al) {
        allTerms.push({ owner: '竞品 #' + (idx + 1) + ' 别名', term: al });
      });
    });
    allTerms.forEach(function (entry) {
      var reason = detectAmbiguousTerm(entry.term);
      if (reason) warnings.push(entry.owner + '「' + entry.term + '」：' + reason);
    });
    return warnings;
  }

  function defaultCompetitorDraft(partial) {
    partial = partial || {};
    var aliases = Array.isArray(partial.aliases) ? partial.aliases.join(', ') : String(partial.aliasesText || '');
    var domains = Array.isArray(partial.domains) ? partial.domains.join(', ') : String(partial.domainsText || '');
    return {
      key: partial.key ? String(partial.key) : '',
      name: partial.name ? String(partial.name) : '',
      aliasesText: aliases,
      domainsText: domains
    };
  }

  /* ---------------- 实体配置面板渲染与交互 ---------------- */
  function setEntityExpanded(expanded) {
    state.entityExpanded = Boolean(expanded);
    var body = $('#entityConfigBody'), btn = $('#toggleEntityConfigBtn');
    if (body) body.hidden = !state.entityExpanded;
    if (btn) {
      btn.setAttribute('aria-expanded', state.entityExpanded ? 'true' : 'false');
      btn.textContent = state.entityExpanded ? '收起配置' : '展开配置';
    }
  }

  function renderEntityBadge(cfg) {
    var badge = $('#entityConfigBadge'), info = $('#entityConfigVersionInfo');
    if (!cfg) {
      if (badge) { badge.className = 'pill neutral'; badge.textContent = '未选择项目'; }
      if (info) info.textContent = '请先选择项目后配置品牌与竞品实体。';
      return;
    }
    var compCount = Array.isArray(cfg.competitors) ? cfg.competitors.length : 0;
    var domCount = Array.isArray(cfg.brand_domains) ? cfg.brand_domains.length : 0;
    if (cfg.confirmed) {
      if (badge) {
        badge.className = 'pill ok';
        badge.textContent = '已确认 · ' + (cfg.entity_config_version || ('v' + cfg.version_number));
      }
      if (info) {
        info.textContent = '当前生效实体版本：' + (cfg.entity_config_version || '') +
          '（本品牌官方域名 ' + domCount + ' 个 · 对比竞品 ' + compCount + ' 个）。修改名称、别名或域名后保存将自动生成新版本号。';
      }
    } else {
      if (badge) {
        badge.className = 'pill warn';
        badge.textContent = '待人工确认';
      }
      if (info) {
        info.textContent = '当前兼容读取项目资料草稿（' + (cfg.entity_config_version || '未确认') +
          '）。请核对本品牌别名、官方确认域名与对比竞品后勾选确认保存。';
      }
    }
  }

  function renderCompetitorRows() {
    var host = $('#competitorRowsHost'), addBtn = $('#addCompetitorBtn');
    if (addBtn) {
      addBtn.disabled = state.entitySaveInFlight || state.draftCompetitors.length >= MAX_COMPETITORS || !state.projectId;
      addBtn.textContent = '新增竞品（' + state.draftCompetitors.length + '/' + MAX_COMPETITORS + '）';
    }
    if (!host) return;
    if (!state.draftCompetitors.length) {
      host.innerHTML = '<div class="fld-help">当前未添加对比竞品；点击上方「新增竞品」可录入最多 10 个竞品及其别名、官方域名。</div>';
      updateEntityFormValidation();
      return;
    }
    host.innerHTML = state.draftCompetitors.map(function (comp, idx) {
      var keyMeta = comp.key ? (' · 标识 ' + esc(comp.key)) : '';
      return '<div class="gv-item-row" data-comp-index="' + idx + '">' +
        '<div class="gv-cohort-head">' +
          '<span class="gv-item-index">竞品 #' + (idx + 1) + keyMeta + '</span>' +
          '<button type="button" class="btn ghost" data-remove-comp="' + idx + '"' + (state.entitySaveInFlight ? ' disabled' : '') + '>移除</button>' +
        '</div>' +
        '<div class="gv-form-grid">' +
          '<label class="fld">' +
            '<span class="fld-label">竞品名称（必填）</span>' +
            '<input type="text" data-comp-field="name" data-comp-index="' + idx + '" maxlength="120" placeholder="例如：云杉ERP" value="' + esc(comp.name) + '"' + (state.entitySaveInFlight ? ' disabled' : '') + '>' +
          '</label>' +
          '<label class="fld">' +
            '<span class="fld-label">竞品别名（可选，逗号分隔）</span>' +
            '<input type="text" data-comp-field="aliasesText" data-comp-index="' + idx + '" placeholder="例如：YunShan, 云杉软件" value="' + esc(comp.aliasesText) + '"' + (state.entitySaveInFlight ? ' disabled' : '') + '>' +
          '</label>' +
          '<label class="fld">' +
            '<span class="fld-label">竞品官方域名（可选，逗号分隔）</span>' +
            '<input type="text" data-comp-field="domainsText" data-comp-index="' + idx + '" placeholder="例如：yunshan.example.com" value="' + esc(comp.domainsText) + '"' + (state.entitySaveInFlight ? ' disabled' : '') + '>' +
          '</label>' +
        '</div>' +
      '</div>';
    }).join('');
    updateEntityFormValidation();
  }

  function updateEntityFormValidation() {
    var brandEl = $('#entityBrandName'), confirmEl = $('#entityConfigConfirmed'), saveBtn = $('#saveEntityConfigBtn');
    var ambBox = $('#entityAmbiguityNotice');
    var brandName = String(brandEl ? brandEl.value : '').trim();
    var compEmpty = state.draftCompetitors.some(function (c) { return String(c.name || '').trim() === ''; });
    var valid = Boolean(state.projectId) && brandName.length > 0 && state.draftCompetitors.length <= MAX_COMPETITORS && !compEmpty;

    if (ambBox) {
      var warnings = collectDraftAmbiguities();
      if (warnings.length) {
        ambBox.hidden = false;
        ambBox.innerHTML = '<strong>短词/歧义词待核查提示：</strong>检测到 ' + esc(warnings.length) +
          ' 个短名称或缩写（' + warnings.map(esc).join('；') + '）。系统在确定性匹配时若仅命中此类短词，会自动标记「待人工核查」，避免误判声量。';
      } else {
        ambBox.hidden = true;
        ambBox.innerHTML = '';
      }
    }

    if (saveBtn) {
      saveBtn.disabled = state.entitySaveInFlight || !valid || !(confirmEl && confirmEl.checked);
    }
  }

  function applyEntityConfigToForm(cfg) {
    state.entityConfig = cfg || null;
    renderEntityBadge(cfg);

    var brandEl = $('#entityBrandName'), aliasEl = $('#entityBrandAliases'), domEl = $('#entityBrandDomains');
    var confirmEl = $('#entityConfigConfirmed'), sugRow = $('#entityDomainSuggestionRow'), sugText = $('#entityDomainSuggestionText');

    if (!cfg) {
      if (brandEl) brandEl.value = '';
      if (aliasEl) aliasEl.value = '';
      if (domEl) domEl.value = '';
      if (confirmEl) confirmEl.checked = false;
      if (sugRow) sugRow.hidden = true;
      state.draftCompetitors = [];
      renderCompetitorRows();
      return;
    }

    if (brandEl) { brandEl.value = String(cfg.brand_name || ''); brandEl.disabled = state.entitySaveInFlight; }
    if (aliasEl) { aliasEl.value = (cfg.brand_aliases || []).join(', '); aliasEl.disabled = state.entitySaveInFlight; }
    if (domEl) { domEl.value = (cfg.brand_domains || []).join(', '); domEl.disabled = state.entitySaveInFlight; }
    if (confirmEl) { confirmEl.checked = false; confirmEl.disabled = state.entitySaveInFlight; }

    var suggested = Array.isArray(cfg.suggested_brand_domains) ? cfg.suggested_brand_domains : [];
    if (sugRow && sugText) {
      if (suggested.length && !(cfg.brand_domains && cfg.brand_domains.length)) {
        sugRow.hidden = false;
        sugText.textContent = '检测到项目官网地址候选域名：' + suggested.join(', ') + '（未自动生效，可一键填入并核对确认）';
      } else {
        sugRow.hidden = true;
      }
    }

    state.draftCompetitors = Array.isArray(cfg.competitors) ? cfg.competitors.map(defaultCompetitorDraft) : [];
    renderCompetitorRows();

    if (!cfg.confirmed) {
      setEntityExpanded(true);
    }
  }

  function loadEntityConfig(projectId) {
    if (!projectId) {
      applyEntityConfigToForm(null);
      return Promise.resolve();
    }
    var reqSeq = ++state.entityLoadSeq;
    var ownerSnap = currentOwner();
    return apiGet('/api/v1/visibility/entity-config?project_id=' + encodeURIComponent(projectId)).then(function (payload) {
      if (reqSeq !== state.entityLoadSeq || Number(currentProjectId()) !== Number(projectId) || !sameOwner(ownerSnap, currentOwner())) {
        return;
      }
      applyEntityConfigToForm(payload && payload.data || null);
    }).catch(function (err) {
      if (err && err.identityChanged) return;
      if (reqSeq !== state.entityLoadSeq || Number(currentProjectId()) !== Number(projectId) || !sameOwner(ownerSnap, currentOwner())) {
        return;
      }
      var msg = $('#entityConfigMsg');
      if (msg) {
        msg.textContent = '读取品牌与竞品配置失败：' + (err && err.message || '请稍后重试');
        msg.className = 'form-msg err';
      }
    });
  }

  /* ---------------- 同口径 SOV 与高频信源加载与渲染 ---------------- */
  function parseScopeValue(val) {
    var str = String(val || '');
    if (str.indexOf('batch:') === 0) {
      return { mode: 'batch', batchId: str.slice(6) };
    }
    if (str.indexOf('cohort:') === 0) {
      return { mode: 'cohort', cohortKey: str.slice(7) };
    }
    return { mode: 'cohort', cohortKey: str };
  }

  function buildScopeChoices(cohorts, activeValue) {
    var select = $('#sovScopeSelect');
    if (!select) return;
    if (!cohorts || !cohorts.length) {
      select.innerHTML = '<option value="">暂无可比问集样本</option>';
      select.disabled = true;
      return;
    }

    var options = [];
    var validValues = {};
    cohorts.forEach(function (c) {
      var verLabel = c.version_number != null ? ('v' + c.version_number) : ('#' + c.question_set_version_id);
      var cVal = 'cohort:' + c.cohort_key;
      validValues[cVal] = true;
      options.push('<option value="' + esc(cVal) + '">同口径汇总：' + esc(c.question_set_name) + ' · ' + esc(verLabel) + ' · ' + esc(c.model || '') + '（' + esc(c.config_version || '自由批次') + ' · ' + esc(c.batch_count) + ' 轮）</option>');
      (c.batches || []).forEach(function (b, bIdx) {
        var bVal = 'batch:' + b.batch_id;
        validValues[bVal] = true;
        options.push('<option value="' + esc(bVal) + '">└ 单批明细 #' + (bIdx + 1) + '：' + esc(b.batch_id.slice(0, 12)) + '（合格 ' + fmtInt(b.denominator && b.denominator.qualified_completed_count) + '/' + fmtInt(b.denominator && b.denominator.planned_count) + '）</option>');
      });
    });

    var chosen = validValues[activeValue] ? activeValue : ('cohort:' + cohorts[0].cohort_key);
    state.selectedScopeValue = chosen;
    select.innerHTML = options.join('');
    select.value = chosen;
    select.disabled = false;
  }

  function loadSovSummary(projectId, options) {
    options = options || {};
    var host = $('#sovCitationHost');
    if (!host) return Promise.resolve();
    if (!projectId) {
      host.innerHTML = '<div class="state-tpl"><div class="st-icon">○</div><h3>暂无可用项目</h3><p>请先创建或选择项目后再查看竞品声量与信源统计。</p></div>';
      buildScopeChoices([], '');
      return Promise.resolve();
    }

    var reqSeq = ++state.sovLoadSeq;
    var ownerSnap = currentOwner();
    var scope = parseScopeValue(options.scopeValue != null ? options.scopeValue : state.selectedScopeValue);
    var url = '/api/v1/visibility/sov-summary?project_id=' + encodeURIComponent(projectId);
    if (scope.mode === 'batch' && scope.batchId) {
      url += '&batch_id=' + encodeURIComponent(scope.batchId);
    }

    if (!options.background) {
      host.innerHTML = '<div class="skeleton" role="status" aria-label="加载中"><div class="sk w80"></div><div class="sk w60"></div><div class="sk w40"></div></div>';
    }

    return apiGet(url).then(function (payload) {
      if (reqSeq !== state.sovLoadSeq || Number(currentProjectId()) !== Number(projectId) || !sameOwner(ownerSnap, currentOwner())) {
        return;
      }
      var data = payload && payload.data || null;
      state.sovData = data;
      state.activeEvidence = null;

      if (scope.mode !== 'batch') {
        state.cohortCatalog = Array.isArray(data && data.cohorts) ? data.cohorts : [];
        buildScopeChoices(state.cohortCatalog, state.selectedScopeValue);
      } else if (!state.cohortCatalog.length && Array.isArray(data && data.cohorts) && data.cohorts.length) {
        buildScopeChoices(data.cohorts, 'batch:' + scope.batchId);
      }

      renderSovPanel();
    }).catch(function (err) {
      if (err && err.identityChanged) return;
      if (reqSeq !== state.sovLoadSeq || Number(currentProjectId()) !== Number(projectId) || !sameOwner(ownerSnap, currentOwner())) {
        return;
      }
      if (!options.background) {
        host.innerHTML = '<div class="state-tpl"><div class="st-icon">!</div><p>声量与信源分析加载失败：' + esc(err && err.message || '请求失败') + '</p><button type="button" class="btn" id="retrySovLoadBtn">重试</button></div>';
        var retryBtn = $('#retrySovLoadBtn', host);
        if (retryBtn) retryBtn.addEventListener('click', function () { loadSovSummary(projectId); });
      }
    });
  }

  function activeSlice() {
    var data = state.sovData;
    var cohorts = data && Array.isArray(data.cohorts) ? data.cohorts : [];
    if (!cohorts.length) return null;
    var scope = parseScopeValue(state.selectedScopeValue);
    if (scope.mode === 'cohort' && scope.cohortKey) {
      var found = cohorts.find(function (c) { return String(c.cohort_key) === String(scope.cohortKey); });
      if (found) return found;
    }
    return cohorts[0];
  }

  function renderStratumButtons() {
    var uBtn = $('#sovStratumUnbrandedBtn'), bBtn = $('#sovStratumBrandedBtn');
    var isUnbranded = state.activeStratum !== 'branded';
    if (uBtn) {
      uBtn.classList.toggle('is-active', isUnbranded);
      uBtn.setAttribute('aria-pressed', isUnbranded ? 'true' : 'false');
    }
    if (bBtn) {
      bBtn.classList.toggle('is-active', !isUnbranded);
      bBtn.setAttribute('aria-pressed', !isUnbranded ? 'true' : 'false');
    }
  }

  function ownershipBadge(ownership, ownerName) {
    if (ownership === 'brand') {
      return '<span class="pill ok">本品牌域名（' + esc(ownerName || '本品牌') + '）</span>';
    }
    if (ownership === 'competitor') {
      return '<span class="pill warn">竞品域名（' + esc(ownerName || '竞品') + '）</span>';
    }
    return '<span class="pill neutral">第三方来源</span>';
  }

  function formatSovCell(sovVal, configured) {
    if (!configured) return '<span class="muted">未配置实体词</span>';
    var pct = fmtPct(sovVal);
    if (pct === null) return '<span class="muted">无样本</span>';
    return '<strong>' + pct + '</strong>';
  }

  function formatMentionCell(count, qualified, rate, configured) {
    if (!configured) return '<span class="muted">未配置实体词</span>';
    if (!qualified || qualified <= 0) return '<span class="muted">无合格样本</span>';
    var pct = fmtPct(rate) || '0.0%';
    return fmtInt(count || 0) + ' / ' + fmtInt(qualified) + '（<strong>' + pct + '</strong>）';
  }

  function formatEntityCitationCell(entityRow, verifiableCount) {
    var hasDomains = Array.isArray(entityRow.domains) && entityRow.domains.length > 0;
    if (!hasDomains) return '<span class="muted">未确认官方域名</span>';
    if (!verifiableCount || verifiableCount <= 0) {
      return '<span class="muted">无可判定样本</span>';
    }
    var pct = fmtPct(entityRow.answer_citation_rate);
    return fmtInt(entityRow.answer_citation_runs_count || 0) + ' / ' + fmtInt(verifiableCount) +
      '（<strong>' + (pct !== null ? pct : '无样本') + '</strong>）';
  }

  function renderEvidenceBox() {
    var ev = state.activeEvidence;
    if (!ev) return '';
    var runs = Array.isArray(ev.runs) ? ev.runs : [];
    var questions = Array.isArray(ev.questions) ? ev.questions : [];

    var qHtml = questions.length
      ? '<div class="gv-tag-list">' + questions.map(function (q) {
          var qText = typeof q === 'string' ? q : (q && q.question || '');
          var tier = q && q.intent_tier ? (' · ' + q.intent_tier) : '';
          return '<span class="pill neutral">' + esc(qText + tier) + '</span>';
        }).join('') + '</div>'
      : '';

    var itemsHtml = runs.length ? runs.map(function (r) {
      var statusBadge = '';
      if (r.in_answer_citation) {
        statusBadge = '<span class="pill ok">已对齐正文引用</span>';
      } else if (r.citation_status === 'unverifiable') {
        statusBadge = '<span class="pill warn">正文引用不可判定（unverifiable）</span>';
      } else if (r.in_retrieval) {
        statusBadge = '<span class="pill neutral">检索参考</span>';
      }
      if (r.needs_review) {
        statusBadge += ' <span class="est-tag">短词命中·待人工核查</span>';
      }
      var matchedTermsLine = Array.isArray(r.matched_terms) && r.matched_terms.length
        ? '<div class="muted">命中实体词：' + esc(r.matched_terms.join('、')) + '</div>'
        : '';
      var urlsLine = Array.isArray(r.urls) && r.urls.length
        ? '<div class="muted">关联原链接（保留参数）：' + r.urls.map(function (u) {
            return '<a href="' + esc(u) + '" target="_blank" rel="noopener noreferrer">' + esc(u) + '</a>';
          }).join(' · ') + '</div>'
        : '';
      var compsLine = Array.isArray(r.competitors_mentioned) && r.competitors_mentioned.length
        ? '<div class="muted">同题已提及竞品：' + esc(r.competitors_mentioned.join('、')) + '</div>'
        : '';
      var snippetLine = r.source_snippet
        ? '<div class="muted">检索摘要：' + esc(r.source_snippet) + '</div>'
        : '';
      var excerptLine = r.answer_excerpt
        ? '<div class="gv-evidence-quote">原回答片段：' + esc(r.answer_excerpt) + '</div>'
        : '';

      return '<div class="gv-evidence-item">' +
        '<div class="gv-cohort-head">' +
          '<div><strong>运行 #' + esc(r.run_id) + '</strong> · ' + esc(r.question || '') + ' ' + statusBadge + '</div>' +
          '<button type="button" class="btn ghost" data-open-run-detail="' + esc(r.run_id) + '">查看完整运行报告</button>' +
        '</div>' +
        matchedTermsLine +
        urlsLine +
        compsLine +
        snippetLine +
        excerptLine +
      '</div>';
    }).join('') : '<p class="muted">暂无可展开的原回答证据记录。</p>';

    return '<div class="gv-evidence-box" id="sovEvidenceViewer">' +
      '<div class="gv-cohort-head">' +
        '<div class="gv-cohort-title">原回答可追溯证据：' + esc(ev.title || '') + '</div>' +
        '<button type="button" class="btn ghost" id="closeSovEvidenceBtn">收起证据</button>' +
      '</div>' +
      (qHtml ? '<div><span class="muted">覆盖问题列表：</span>' + qHtml + '</div>' : '') +
      itemsHtml +
    '</div>';
  }

  function renderSovPanel() {
    var host = $('#sovCitationHost');
    if (!host) return;
    renderStratumButtons();

    var data = state.sovData;
    var slice = activeSlice();
    if (!data || !slice) {
      var unv = Number(data && data.unversioned_runs_count) || 0;
      var msg = unv > 0
        ? ('当前项目尚无固定问集可比样本（另有 ' + fmtInt(unv) + ' 条自由提问运行未混入可比统计）。请先在「发起监测」按固定问集执行采样。')
        : '当前项目暂无固定问集采样记录。创建固定问集并完成联网监测后，系统将在此自动完成零模型费用的确定性声量与信源统计。';
      host.innerHTML = '<div class="state-tpl"><div class="st-icon">○</div><h3>暂无同口径声量与信源样本</h3><p>' + esc(msg) + '</p></div>';
      return;
    }

    var stratumKey = state.activeStratum === 'branded' ? 'branded' : 'unbranded';
    var stratumLabel = stratumKey === 'branded' ? '含品牌词问集（branded）' : '非品牌词问集（unbranded）';
    var stratum = (slice.strata && slice.strata[stratumKey]) || {};
    var denom = stratum.denominator || {};
    var sov = stratum.sov || {};
    var citations = stratum.citations || {};
    var sources = stratum.sources || { hosts: [], urls: [] };
    var entities = Array.isArray(sov.entities) ? sov.entities : [];
    var brandEntity = entities.find(function (e) { return e.entity_key === 'brand'; }) || {};

    var qualified = Number(denom.qualified_completed_count) || 0;
    var planned = Number(denom.planned_count) || 0;
    var verifiable = Number(citations.verifiable_runs_count) || 0;
    var unverifiable = Number(citations.unverifiable_runs_count) || 0;
    var unvBreak = citations.unverifiable_breakdown || {};

    var brandSovText = !brandEntity.configured
      ? '未配置品牌词'
      : (fmtPct(brandEntity.sov) !== null ? fmtPct(brandEntity.sov) : '无样本');

    var brandCitRateText = !citations.brand_domains_confirmed
      ? '未确认官方域名'
      : (verifiable > 0 && fmtPct(citations.brand_answer_citation_rate) !== null
        ? fmtPct(citations.brand_answer_citation_rate)
        : '无可判定样本');

    var kpiHtml = '<div class="kpi-row">' +
      '<div class="kpi"><div class="k-num">' + fmtInt(qualified) + ' / ' + fmtInt(planned) + '</div><div class="k-label">' + esc(stratumLabel) + ' 合格联网分母</div></div>' +
      '<div class="kpi"><div class="k-num">' + fmtInt(sov.total_entity_mentions || 0) + '</div><div class="k-label">品牌+竞品提及命中总数</div></div>' +
      '<div class="kpi"><div class="k-num">' + esc(brandSovText) + '</div><div class="k-label">本品牌样本回答声量（SOV）</div></div>' +
      '<div class="kpi"><div class="k-num">' + esc(brandCitRateText) + '</div><div class="k-label">官方域名正文引用率（可判定 ' + fmtInt(verifiable) + '）</div></div>' +
    '</div>';

    var bannerHtml = '<div class="gv-sov-banner">' +
      '<div><strong>同口径标识：</strong>' + esc(slice.question_set_name) +
      (slice.version_number != null ? (' · 问集 v' + esc(slice.version_number)) : '') +
      ' · 模型 <strong>' + esc(slice.model || '—') + '</strong>' +
      ' · 配置版本 <strong>' + esc(slice.config_version || '单批次') + '</strong>' +
      ' · 实体版本 <strong>' + esc(slice.entity_config_version || '') + '</strong></div>' +
      '<div><strong>分母保护拆解（当前 ' + esc(stratumLabel) + '）：</strong>合格联网回答 ' + fmtInt(qualified) +
      ' 条 · 失败 ' + fmtInt(denom.failed_count || 0) +
      ' 条 · 未知/待核对 ' + fmtInt(denom.unknown_count || 0) +
      ' 条 · 未执行搜索 ' + fmtInt(denom.no_search_count || 0) +
      ' 条 · 空回答 ' + fmtInt(denom.empty_answer_count || 0) +
      ' 条（以上异常样本全部单列，绝不混入提及率与 SOV 分母）。</div>' +
      '<div><strong>反误导声明：</strong>SOV 为当前样本回答声量占比，非真实市场份额；正文引用不可判定样本共 ' + fmtInt(unverifiable) +
      ' 条（其中孤立 [n] 编号 ' + fmtInt(unvBreak.orphan_markers_count || 0) +
      ' 条、仅返回检索列表无内联锚点 ' + fmtInt(unvBreak.sources_without_inline_anchors_count || 0) +
      ' 条），均不臆造编号映射。</div>' +
    '</div>';

    var entityRowsHtml = entities.map(function (ent, idx) {
      var typeBadge = ent.entity_type === 'brand'
        ? '<span class="pill ok">本品牌</span>'
        : '<span class="pill neutral">竞品</span>';
      var ambBadge = '';
      if (ent.ambiguous_mentions_count > 0) {
        ambBadge = ' <span class="est-tag" title="该实体存在仅靠短词/缩写命中的回答，请点击证据核查">待人工核查（' + fmtInt(ent.ambiguous_mentions_count) + '）</span>';
      } else if (ent.has_ambiguity_warning) {
        ambBadge = ' <span class="est-tag" title="含短词或通用缩写，命中时需人工复核">含短词提示</span>';
      }
      var aliasText = (ent.aliases && ent.aliases.length) ? ('别名：' + esc(ent.aliases.join(', '))) : '无别名';
      var domainText = (ent.domains && ent.domains.length) ? ('官方域名：' + esc(ent.domains.join(', '))) : '未确认官方域名';
      var retCountText = (ent.domains && ent.domains.length)
        ? (fmtInt(ent.retrieval_domain_runs_count || 0) + ' 条回答')
        : '<span class="muted">—</span>';
      var evCount = Array.isArray(ent.evidence_runs) ? ent.evidence_runs.length : 0;

      return '<tr data-entity-key="' + esc(ent.entity_key) + '">' +
        '<td><strong>' + esc(ent.name) + '</strong> ' + typeBadge + ambBadge + '</td>' +
        '<td class="muted"><div>' + aliasText + '</div><div>' + domainText + '</div></td>' +
        '<td class="tnum">' + formatMentionCell(ent.mentioned_runs_count, qualified, ent.mention_rate, ent.configured) + '</td>' +
        '<td class="tnum">' + formatSovCell(ent.sov, ent.configured) + '</td>' +
        '<td class="tnum">' + formatEntityCitationCell(ent, verifiable) + '</td>' +
        '<td class="tnum">' + retCountText + '</td>' +
        '<td>' + (evCount > 0
          ? '<button type="button" class="btn ghost" data-sov-entity-evidence="' + idx + '">查看证据（' + fmtInt(evCount) + '）</button>'
          : '<span class="muted">无命中</span>') + '</td>' +
      '</tr>';
    }).join('');

    var sovTableHtml = '<div class="gv-subcard">' +
      '<div class="gv-subhead-bar">' +
        '<h3>' + esc(stratumLabel) + ' · 品牌与竞品提及率及样本回答声量（SOV）对比表</h3>' +
        '<span class="muted">同一回答内出现多次仍只计 1 次命中；总命中为 0 时显示「无样本」</span>' +
      '</div>' +
      '<div class="tbl-wrap"><table class="tbl"><thead><tr>' +
        '<th>实体</th><th>已确认别名 / 官方域名</th><th>提及回答数 / 合格分母</th>' +
        '<th>样本回答声量（SOV）</th><th>官方域名正文引用率</th><th>检索参考命中数</th><th>原回答证据</th>' +
      '</tr></thead><tbody>' + entityRowsHtml + '</tbody></table></div>' +
    '</div>';

    // 双列高频信源榜（支持按精确 Host 汇总与按完整 URL 保留 Query 参数切换）。
    var isUrlsView = state.sourceLeaderboardView === 'urls';
    var sourceItems = isUrlsView ? (sources.urls || []) : (sources.hosts || []);

    var sourceRowsHtml = sourceItems.length ? sourceItems.map(function (row, idx) {
      var primaryCol = isUrlsView
        ? ('<a href="' + esc(row.url) + '" target="_blank" rel="noopener noreferrer">' + esc(row.url) + '</a>' +
           (row.title ? '<div class="muted">' + esc(row.title) + '</div>' : ''))
        : ('<strong>' + esc(row.host) + '</strong><div class="muted">含 ' + fmtInt(row.unique_url_count || 0) + ' 条不同 URL（保留参数）</div>');
      var covered = Array.isArray(row.covered_questions) ? row.covered_questions : [];
      var coveredPreview = covered.length
        ? (fmtInt(covered.length) + ' 题 · ' + esc(covered[0].question || ''))
        : '0 题';

      return '<tr>' +
        '<td>' + primaryCol + '</td>' +
        '<td>' + ownershipBadge(row.ownership, row.owner_name) + '</td>' +
        '<td class="tnum"><strong>' + fmtInt(row.retrieval_run_count || 0) + '</strong> / ' + fmtInt(qualified) + ' 条回答</td>' +
        '<td class="tnum"><strong>' + fmtInt(row.answer_citation_run_count || 0) + '</strong> 条回答</td>' +
        '<td>' + coveredPreview + '</td>' +
        '<td><button type="button" class="btn ghost" data-sov-source-evidence="' + idx + '" data-sov-source-mode="' + (isUrlsView ? 'urls' : 'hosts') + '">展开证据</button></td>' +
      '</tr>';
    }).join('') : '<tr><td colspan="6" class="state-td"><div class="state-tpl"><div class="st-icon">○</div><p>当前分组（' + esc(stratumLabel) + '）暂无检索参考或正文引用信源记录。</p></div></td></tr>';

    var sourceBoardHtml = '<div class="gv-subcard">' +
      '<div class="gv-subhead-bar">' +
        '<h3>' + esc(stratumLabel) + ' · 检索参考 vs 正文引用双列高频信源榜</h3>' +
        '<div class="gv-switch-group" role="group" aria-label="信源聚合粒度">' +
          '<button type="button" class="gv-switch-btn' + (!isUrlsView ? ' is-active' : '') + '" data-source-view="hosts">按精确 Host 汇总（' + fmtInt((sources.hosts || []).length) + '）</button>' +
          '<button type="button" class="gv-switch-btn' + (isUrlsView ? ' is-active' : '') + '" data-source-view="urls">按完整 URL 明细·保留参数（' + fmtInt((sources.urls || []).length) + '）</button>' +
        '</div>' +
      '</div>' +
      '<p class="fld-help">说明：「检索参考」来自上游联网检索返回列表（ai_visibility_sources）；「正文引用」仅统计回答正文显式 URL 或上游结构化锚点可明确对齐的来源，同一回答内均已去重。</p>' +
      '<div class="tbl-wrap"><table class="tbl"><thead><tr>' +
        '<th>' + (isUrlsView ? '完整信源 URL（保留 Query 参数）' : '精确域名（Host）') + '</th>' +
        '<th>域名归属</th>' +
        '<th>检索参考（retrieval_sources）</th>' +
        '<th>正文引用（answer_citations）</th>' +
        '<th>覆盖问题</th>' +
        '<th>原回答证据</th>' +
      '</tr></thead><tbody>' + sourceRowsHtml + '</tbody></table></div>' +
    '</div>';

    // 内容机会清单（高频第三方信源 + 本品牌未提及的非品牌词问题）。
    var opp = slice.opportunities || { items: [] };
    var oppItems = Array.isArray(opp.items) ? opp.items : [];
    var oppBodyHtml = oppItems.length ? '<div class="gv-opp-list">' + oppItems.map(function (item, idx) {
      var targetQs = (item.target_questions || []).map(function (q) { return q.question; }).join('；');
      var topUrlsHtml = (item.top_urls || []).map(function (u) {
        return '<a href="' + esc(u.url) + '" target="_blank" rel="noopener noreferrer">' + esc(u.title || u.url) + '</a>';
      }).join(' · ');
      var compLine = (item.competitors_present && item.competitors_present.length)
        ? '<div><strong>同题已出现竞品：</strong>' + esc(item.competitors_present.join('、')) + '</div>'
        : '';
      var actionsHtml = '<ul class="gv-opp-actions">' + (item.recommended_actions || []).map(function (act) {
        return '<li>' + esc(act) + '</li>';
      }).join('') + '</ul>';

      return '<div class="gv-opp-card">' +
        '<div class="gv-cohort-head">' +
          '<div><strong>高频第三方信源：' + esc(item.host) + '</strong> · <span class="pill warn">本品牌缺席回答出现 ' + fmtInt(item.gap_run_count) + ' 次</span> <span class="muted">（全口径出现 ' + fmtInt(item.cohort_total_run_count) + ' 次）</span></div>' +
          '<button type="button" class="btn ghost" data-sov-opp-evidence="' + idx + '">查看缺口证据</button>' +
        '</div>' +
        '<div><strong>本品牌未提及的目标非品牌问题：</strong>' + esc(targetQs) + '</div>' +
        compLine +
        (topUrlsHtml ? '<div><strong>涉及具体页面：</strong>' + topUrlsHtml + '</div>' : '') +
        actionsHtml +
      '</div>';
    }).join('') + '</div>' : '<p class="muted">' + esc(opp.disclaimer || '当前口径下暂无待补充的高频第三方信源缺口。') + '</p>';

    var oppHtml = '<div class="gv-subcard" id="sovOpportunitiesBox">' +
      '<div class="gv-subhead-bar">' +
        '<h3>内容机会清单（高频第三方信源 × 本品牌未提及非品牌问题）</h3>' +
        '<span class="muted">不伪造权威评分 · 不自动投稿或刷屏</span>' +
      '</div>' +
      (oppItems.length && opp.disclaimer ? '<p class="fld-help">' + esc(opp.disclaimer) + '</p>' : '') +
      oppBodyHtml +
    '</div>';

    host.innerHTML = '<div class="gv-sov-stack">' +
      kpiHtml +
      bannerHtml +
      sovTableHtml +
      renderEvidenceBox() +
      sourceBoardHtml +
      oppHtml +
    '</div>';
  }

  /* ---------------- 事件绑定 ---------------- */
  function bindEntityEvents() {
    var toggleBtn = $('#toggleEntityConfigBtn');
    if (toggleBtn) toggleBtn.addEventListener('click', function () {
      setEntityExpanded(!state.entityExpanded);
    });

    var applySugBtn = $('#applySuggestedDomainBtn');
    if (applySugBtn) applySugBtn.addEventListener('click', function () {
      var domEl = $('#entityBrandDomains'), confirmEl = $('#entityConfigConfirmed');
      var suggested = state.entityConfig && Array.isArray(state.entityConfig.suggested_brand_domains)
        ? state.entityConfig.suggested_brand_domains
        : [];
      if (domEl && suggested.length) {
        var merged = splitCsvInput((domEl.value ? domEl.value + ', ' : '') + suggested.join(', '));
        domEl.value = merged.join(', ');
        if (confirmEl) confirmEl.checked = false;
        var sugRow = $('#entityDomainSuggestionRow');
        if (sugRow) sugRow.hidden = true;
        updateEntityFormValidation();
      }
    });

    var addCompBtn = $('#addCompetitorBtn');
    if (addCompBtn) addCompBtn.addEventListener('click', function () {
      if (state.entitySaveInFlight || state.draftCompetitors.length >= MAX_COMPETITORS) return;
      state.draftCompetitors.push(defaultCompetitorDraft());
      var confirmEl = $('#entityConfigConfirmed');
      if (confirmEl) confirmEl.checked = false;
      renderCompetitorRows();
    });

    var compHost = $('#competitorRowsHost');
    if (compHost) {
      compHost.addEventListener('input', function (event) {
        var t = event.target;
        var field = t && t.getAttribute ? t.getAttribute('data-comp-field') : null;
        if (!field) return;
        var idx = Number(t.getAttribute('data-comp-index'));
        if (state.draftCompetitors[idx]) {
          state.draftCompetitors[idx][field] = t.value;
          var confirmEl = $('#entityConfigConfirmed');
          if (confirmEl) confirmEl.checked = false;
          updateEntityFormValidation();
        }
      });
      compHost.addEventListener('click', function (event) {
        var btn = event.target && event.target.closest ? event.target.closest('[data-remove-comp]') : null;
        if (!btn || state.entitySaveInFlight) return;
        var idx = Number(btn.getAttribute('data-remove-comp'));
        if (state.draftCompetitors[idx]) {
          state.draftCompetitors.splice(idx, 1);
          var confirmEl = $('#entityConfigConfirmed');
          if (confirmEl) confirmEl.checked = false;
          renderCompetitorRows();
        }
      });
    }

    ['#entityBrandName', '#entityBrandAliases', '#entityBrandDomains'].forEach(function (sel) {
      var el = $(sel);
      if (el) el.addEventListener('input', function () {
        var confirmEl = $('#entityConfigConfirmed');
        if (confirmEl) confirmEl.checked = false;
        updateEntityFormValidation();
      });
    });

    var confirmEl = $('#entityConfigConfirmed');
    if (confirmEl) confirmEl.addEventListener('change', updateEntityFormValidation);

    var form = $('#entityConfigForm');
    if (form) form.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = $('#entityConfigMsg');
      if (state.entitySaveInFlight) {
        if (msg) { msg.textContent = '实体配置正在保存中，请勿重复提交。'; msg.className = 'form-msg warn'; }
        return;
      }
      var pid = currentProjectId();
      var brandName = String($('#entityBrandName') && $('#entityBrandName').value || '').trim();
      if (!pid || !brandName || !(confirmEl && confirmEl.checked)) {
        if (msg) { msg.textContent = '请先填写本品牌名称、补齐竞品必填项并勾选人工确认。'; msg.className = 'form-msg err'; }
        return;
      }

      var payload = {
        project_id: pid,
        confirmed: true,
        brand_name: brandName,
        brand_aliases: splitCsvInput($('#entityBrandAliases') ? $('#entityBrandAliases').value : ''),
        brand_domains: splitCsvInput($('#entityBrandDomains') ? $('#entityBrandDomains').value : ''),
        competitors: state.draftCompetitors.map(function (c) {
          var row = {
            name: String(c.name || '').trim(),
            aliases: splitCsvInput(c.aliasesText),
            domains: splitCsvInput(c.domainsText)
          };
          if (c.key) row.key = c.key;
          return row;
        })
      };

      var ownerSnap = currentOwner();
      state.entitySaveInFlight = true;
      renderCompetitorRows();
      if (msg) { msg.textContent = '正在保存品牌与竞品实体配置…'; msg.className = 'form-msg'; }

      apiPut('/api/v1/visibility/entity-config', payload).then(function (resp) {
        if (Number(currentProjectId()) !== Number(pid) || !sameOwner(ownerSnap, currentOwner())) return;
        var saved = resp && resp.data;
        if (saved) applyEntityConfigToForm(saved);
        if (msg) {
          msg.textContent = (resp && resp.message) || '实体配置已更新。';
          msg.className = 'form-msg ok';
        }
        loadSovSummary(pid);
      }).catch(function (err) {
        if (err && err.identityChanged) return;
        if (Number(currentProjectId()) !== Number(pid) || !sameOwner(ownerSnap, currentOwner())) return;
        var detailMsg = err && err.message || '请求失败';
        if (err && err.body && err.body.errors) {
          var firstKey = Object.keys(err.body.errors)[0];
          if (firstKey && err.body.errors[firstKey] && err.body.errors[firstKey][0]) {
            detailMsg = err.body.errors[firstKey][0];
          }
        }
        if (msg) {
          msg.textContent = '保存实体配置失败：' + detailMsg;
          msg.className = 'form-msg err';
        }
      }).then(function () {
        state.entitySaveInFlight = false;
        if (Number(currentProjectId()) === Number(pid) && sameOwner(ownerSnap, currentOwner())) {
          var bEl = $('#entityBrandName'), aEl = $('#entityBrandAliases'), dEl = $('#entityBrandDomains'), cEl = $('#entityConfigConfirmed');
          if (bEl) bEl.disabled = false;
          if (aEl) aEl.disabled = false;
          if (dEl) dEl.disabled = false;
          if (cEl) cEl.disabled = false;
          renderCompetitorRows();
        }
      });
    });
  }

  function bindSovEvents() {
    var scopeSelect = $('#sovScopeSelect');
    if (scopeSelect) scopeSelect.addEventListener('change', function () {
      var nextVal = scopeSelect.value;
      state.selectedScopeValue = nextVal;
      state.activeEvidence = null;
      var parsed = parseScopeValue(nextVal);
      var pid = currentProjectId();
      if (!pid) return;
      if (parsed.mode === 'batch') {
        loadSovSummary(pid, { scopeValue: nextVal });
      } else {
        // 之前若处在单批模式，需重新拉取项目全量同口径切片目录。
        if (state.sovData && state.sovData.filtered_batch_id) {
          loadSovSummary(pid, { scopeValue: nextVal });
        } else {
          renderSovPanel();
        }
      }
    });

    var uBtn = $('#sovStratumUnbrandedBtn'), bBtn = $('#sovStratumBrandedBtn');
    if (uBtn) uBtn.addEventListener('click', function () {
      if (state.activeStratum === 'unbranded') return;
      state.activeStratum = 'unbranded';
      state.activeEvidence = null;
      renderSovPanel();
    });
    if (bBtn) bBtn.addEventListener('click', function () {
      if (state.activeStratum === 'branded') return;
      state.activeStratum = 'branded';
      state.activeEvidence = null;
      renderSovPanel();
    });

    var refreshBtn = $('#refreshSovBtn');
    if (refreshBtn) refreshBtn.addEventListener('click', function () {
      var pid = currentProjectId();
      if (pid) loadSovSummary(pid);
    });

    var host = $('#sovCitationHost');
    if (host) host.addEventListener('click', function (event) {
      var target = event.target;
      if (!target || typeof target.closest !== 'function') return;

      var viewBtn = target.closest('[data-source-view]');
      if (viewBtn) {
        var mode = viewBtn.getAttribute('data-source-view') === 'urls' ? 'urls' : 'hosts';
        if (state.sourceLeaderboardView !== mode) {
          state.sourceLeaderboardView = mode;
          state.activeEvidence = null;
          renderSovPanel();
        }
        return;
      }

      var closeEvBtn = target.closest('#closeSovEvidenceBtn');
      if (closeEvBtn) {
        state.activeEvidence = null;
        renderSovPanel();
        return;
      }

      var openRunBtn = target.closest('[data-open-run-detail]');
      if (openRunBtn) {
        var b = bridge();
        var runId = Number(openRunBtn.getAttribute('data-open-run-detail'));
        if (b && typeof b.openDetail === 'function' && runId > 0) {
          b.openDetail(runId);
        }
        return;
      }

      var slice = activeSlice();
      if (!slice) return;
      var stratumKey = state.activeStratum === 'branded' ? 'branded' : 'unbranded';
      var stratum = (slice.strata && slice.strata[stratumKey]) || {};

      var entityBtn = target.closest('[data-sov-entity-evidence]');
      if (entityBtn) {
        var eIdx = Number(entityBtn.getAttribute('data-sov-entity-evidence'));
        var ent = stratum.sov && stratum.sov.entities && stratum.sov.entities[eIdx];
        if (ent) {
          state.activeEvidence = {
            title: '实体提及 · ' + ent.name,
            questions: (ent.evidence_runs || []).map(function (r) { return { question: r.question, intent_tier: r.intent_tier }; }),
            runs: ent.evidence_runs || []
          };
          renderSovPanel();
        }
        return;
      }

      var srcBtn = target.closest('[data-sov-source-evidence]');
      if (srcBtn) {
        var sIdx = Number(srcBtn.getAttribute('data-sov-source-evidence'));
        var sMode = srcBtn.getAttribute('data-sov-source-mode') === 'urls' ? 'urls' : 'hosts';
        var list = (stratum.sources && stratum.sources[sMode]) || [];
        var srcRow = list[sIdx];
        if (srcRow) {
          state.activeEvidence = {
            title: '信源记录 · ' + (sMode === 'urls' ? srcRow.url : srcRow.host),
            questions: srcRow.covered_questions || [],
            runs: srcRow.evidence_runs || []
          };
          renderSovPanel();
        }
        return;
      }

      var oppBtn = target.closest('[data-sov-opp-evidence]');
      if (oppBtn) {
        var oIdx = Number(oppBtn.getAttribute('data-sov-opp-evidence'));
        var oppItem = slice.opportunities && slice.opportunities.items && slice.opportunities.items[oIdx];
        if (oppItem) {
          state.activeEvidence = {
            title: '缺口机会信源 · ' + oppItem.host,
            questions: oppItem.target_questions || [],
            runs: oppItem.evidence_runs || []
          };
          renderSovPanel();
        }
      }
    });
  }

  /* ---------------- 项目上下文同步接口（供主面板回调） ---------------- */
  function onProjectChange(projectId) {
    state.entityLoadSeq += 1;
    state.sovLoadSeq += 1;
    state.projectId = projectId ? Number(projectId) : null;
    state.entityConfig = null;
    state.draftCompetitors = [];
    state.sovData = null;
    state.cohortCatalog = [];
    state.selectedScopeValue = '';
    state.activeStratum = 'unbranded';
    state.activeEvidence = null;

    var msg = $('#entityConfigMsg');
    if (msg) { msg.textContent = ''; msg.className = 'form-msg'; }

    if (!state.projectId) {
      applyEntityConfigToForm(null);
      loadSovSummary(null);
      return;
    }

    loadEntityConfig(state.projectId);
    loadSovSummary(state.projectId);
  }

  function refresh(projectId, options) {
    var pid = projectId ? Number(projectId) : currentProjectId();
    if (!pid) return;
    loadSovSummary(pid, options || {});
  }

  function init() {
    bindEntityEvents();
    bindSovEvents();
    var initialPid = currentProjectId();
    if (initialPid && state.projectId !== initialPid) {
      onProjectChange(initialPid);
    }
  }

  window.GEO_VISIBILITY_SOV = {
    onProjectChange: onProjectChange,
    refresh: refresh,
    init: init
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
