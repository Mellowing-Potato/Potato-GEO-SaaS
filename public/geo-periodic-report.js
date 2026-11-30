/* ============================================================================
   GEO-06：一键客户周期战报（不可变快照冻结、同口径守卫与 HTML / CSV / JSON 私有导出）
   独立挂载于主工作台项目主页（#projectPeriodicReportSection），依赖 window.GEO。
   严守：零额外模型调用、在途防重放互斥锁、切项目/工作区/账号丢弃迟到响应、
         缺数标「缺数 / 无样本」不做 0% 伪装、Blob 接口缺失显式报失败绝不误报成功。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;

  const { state, api } = GEO;
  const byId = (id) => document.getElementById(id);

  let activeScope = "";
  let activeProjectId = 0;
  let listRequestId = 0;
  let detailRequestId = 0;
  let exportRequestId = 0;
  let submitBusy = false;
  let exportBusy = false;

  let availableCohorts = [];
  let reportHistory = [];
  let selectedReport = null;

  function esc(value) {
    if (typeof GEO.escapeHtml === "function") {
      return GEO.escapeHtml(value ?? "");
    }
    return String(value ?? "")
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;")
      .replaceAll("'", "&#39;");
  }

  function safeHttpUrl(raw) {
    const text = String(raw ?? "").trim();
    if (!text || /[\u0000-\u001F\u007F\s]/.test(text)) return null;
    try {
      const parsed = new URL(text);
      if (parsed.protocol !== "http:" && parsed.protocol !== "https:") return null;
      if (!parsed.hostname || parsed.username || parsed.password) return null;
      return parsed.toString();
    } catch {
      return null;
    }
  }

  function renderSafeLink(rawUrl, label = "") {
    const safe = safeHttpUrl(rawUrl);
    if (!safe) {
      return `<span class="pr-hint">[非公开 http(s) 链接已拦截]</span>`;
    }
    const display = String(label || safe).trim() || safe;
    return `<a class="md-link" href="${esc(safe)}" target="_blank" rel="noopener noreferrer">${esc(display)}</a>`;
  }

  function showStatus(node, text, variant = "neutral") {
    if (!node) return;
    if (typeof GEO.setMessage === "function") {
      GEO.setMessage(node, text, variant);
      return;
    }
    node.textContent = String(text || "");
    if (node.dataset) {
      if (text) node.dataset.variant = variant;
      else delete node.dataset.variant;
    }
  }

  function errorText(error, fallback) {
    if (typeof GEO.validationMessage === "function") {
      return GEO.validationMessage(error) || fallback;
    }
    return error?.message || fallback;
  }

  function fmtDate(value) {
    if (!value) return "—";
    if (typeof GEO.formatDate === "function") {
      return GEO.formatDate(value);
    }
    return String(value);
  }

  function fmtNum(value) {
    if (typeof GEO.formatNumber === "function") {
      return GEO.formatNumber(Number(value || 0));
    }
    return String(Number(value || 0));
  }

  function fmtRate(rate, emptyLabel = "缺数 / 无样本") {
    if (rate === null || rate === undefined || rate === "") {
      return emptyLabel;
    }
    const num = Number(rate);
    if (!Number.isFinite(num)) return emptyLabel;
    return `${(num * 100).toFixed(1)}%`;
  }

  function fmtDeltaHtml(delta) {
    if (delta === null || delta === undefined || delta === "") {
      return `<span class="pr-hint">无样本</span>`;
    }
    const num = Number(delta);
    if (!Number.isFinite(num)) return `<span class="pr-hint">无样本</span>`;
    const pp = Math.round(num * 1000) / 10;
    const prefix = pp > 0 ? "+" : "";
    const cls = pp > 0 ? "pr-delta-up" : (pp < 0 ? "pr-delta-down" : "pr-hint");
    return `<span class="${cls}">${esc(`${prefix}${pp.toFixed(1)} pp`)}</span>`;
  }

  function defaultPeriodDates() {
    const now = new Date();
    const end = now.toISOString().slice(0, 10);
    const startObj = new Date(now.getTime() - 13 * 86400000);
    const start = startObj.toISOString().slice(0, 10);
    return { start, end };
  }

  function currentScope(projectOverride = undefined) {
    const project = projectOverride !== undefined ? projectOverride : state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) return "";
    const tenantId = state.session?.tenant?.id ?? null;
    const subdomain = state.session?.tenant?.subdomain || GEO.tenantSubdomain?.() || null;
    const userId = state.session?.user?.id ?? null;
    return JSON.stringify([tenantId, subdomain, userId, projectId]);
  }

  function isStaleScope(capturedScope, capturedId, currentId) {
    return capturedId !== currentId || capturedScope !== currentScope();
  }

  function syncPeriodicReportControls() {
    const hasProject = Number(state.selectedProject?.id || 0) > 0;
    const hasSelected = Number(selectedReport?.id || 0) > 0;

    const submitBtn = byId("periodicReportSubmitButton");
    const reloadBtn = byId("periodicReportReloadButton");
    const exportHtmlBtn = byId("periodicReportExportHtmlButton");
    const exportCsvBtn = byId("periodicReportExportCsvButton");
    const exportJsonBtn = byId("periodicReportExportJsonButton");

    if (submitBtn) {
      submitBtn.disabled = !hasProject || submitBusy;
      submitBtn.textContent = submitBusy ? "正在冻结快照…" : "冻结快照并生成战报";
    }
    if (reloadBtn) reloadBtn.disabled = !hasProject || submitBusy;
    if (exportHtmlBtn) exportHtmlBtn.disabled = !hasSelected || exportBusy;
    if (exportCsvBtn) exportCsvBtn.disabled = !hasSelected || exportBusy;
    if (exportJsonBtn) exportJsonBtn.disabled = !hasSelected || exportBusy;
  }

  function renderCohortOptions() {
    const select = byId("periodicReportCohortSelect");
    if (!select) return;

    const previous = String(select.value || "");
    const options = [
      `<option value="">自动识别本周期唯一同口径切片（无样本标监测缺数）</option>`,
      ...availableCohorts.map((cohort) => {
        const key = String(cohort.cohort_key || "");
        const label = `${cohort.question_set_name || "固定问集"} · v${cohort.version_number ?? "?"} (#${cohort.question_set_version_id}) · 配置 ${cohort.config_version} · 合格 ${fmtNum(cohort.qualified_completed_count)}/${fmtNum(cohort.planned_count)}`;
        return `<option value="${esc(key)}">${esc(label)}</option>`;
      }),
    ];
    select.innerHTML = options.join("");
    if (previous && availableCohorts.some((c) => String(c.cohort_key) === previous)) {
      select.value = previous;
    } else {
      select.value = "";
    }
  }

  function renderBaselineOptions() {
    const select = byId("periodicReportBaselineSelect");
    if (!select) return;

    const previous = String(select.value || "");
    const selectedCohortKey = String(byId("periodicReportCohortSelect")?.value || "");

    const options = [
      `<option value="">不对比上期（仅展示当期冻结数据）</option>`,
      ...reportHistory.map((rep) => {
        const repCohortKey = rep.question_set_version_id && rep.config_version
          ? `${rep.question_set_version_id}:${rep.config_version}`
          : "";
        let tag = repCohortKey ? `切片 #${rep.question_set_version_id}:${rep.config_version}` : "无同口径切片";
        if (selectedCohortKey) {
          tag = repCohortKey === selectedCohortKey ? "同口径可比" : "跨口径（将标不可比）";
        }
        const label = `#${rep.id} ${rep.title || "周期战报"}（${rep.period_start || ""}~${rep.period_end || ""} · ${tag}）`;
        return `<option value="${esc(rep.id)}">${esc(label)}</option>`;
      }),
    ];
    select.innerHTML = options.join("");
    if (previous && reportHistory.some((r) => String(r.id) === previous)) {
      select.value = previous;
    } else {
      select.value = "";
    }
  }

  function renderHistoryList() {
    const wrap = byId("periodicReportHistoryWrap");
    const listEl = byId("periodicReportHistoryList");
    if (!wrap || !listEl) return;

    if (!Array.isArray(reportHistory) || reportHistory.length === 0) {
      wrap.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    wrap.hidden = false;
    listEl.innerHTML = reportHistory.map((item) => {
      const isSelected = Number(selectedReport?.id) === Number(item.id);
      const hasSamples = item.monitoring_status === "ready";
      const badgeTone = hasSamples ? "success" : "warning";
      const badgeText = hasSamples
        ? `合格样本 ${fmtNum(item.qualified_completed_count)}/${fmtNum(item.planned_count)}`
        : (item.monitoring_status_label || "监测缺数 / 无样本");
      const pubText = `真发布 ${fmtNum(item.verified_public_links_count)} · 草稿 ${fmtNum(item.draft_or_unpublished_count)}`;

      return `<div class="pr-history-row${isSelected ? " is-active" : ""}">
        <div class="pr-history-meta">
          <span class="md-badge md-badge--${badgeTone}">${esc(badgeText)}</span>
          <span class="md-code">#${esc(item.id)}</span>
          <span class="pr-history-title">${esc(item.title || "客户周期战报")}</span>
          <span class="md-badge md-badge--neutral">${esc(`${item.period_start || ""} ~ ${item.period_end || ""}`)}</span>
          <span class="pr-history-time">${esc(pubText)} · 冻结于 ${esc(fmtDate(item.generated_at))}</span>
        </div>
        <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-periodic-report-select="${esc(item.id)}"${isSelected ? " disabled" : ""}>${isSelected ? "当前查看" : "查看冻结战报"}</button>
      </div>`;
    }).join("");
  }

  function renderStratumBox(title, stratum) {
    const denom = stratum?.denominator || {};
    const entities = Array.isArray(stratum?.sov?.entities) ? stratum.sov.entities : [];
    const qualified = Number(denom.qualified_completed_count || 0);
    const planned = Number(denom.planned_count || 0);

    if (entities.length === 0) {
      return `<div class="pr-subbox"><h4>${esc(title)}</h4><p class="pr-hint">缺数 / 无样本。</p></div>`;
    }

    const rows = entities.map((ent) => {
      const role = ent.entity_type === "brand" ? "本品牌" : "竞品";
      const mentionText = ent.configured
        ? fmtRate(ent.mention_rate, "无样本")
        : "未配置";
      const sovText = ent.configured
        ? fmtRate(ent.sov, "无样本")
        : "未配置";
      const citText = Array.isArray(ent.domains) && ent.domains.length > 0
        ? fmtRate(ent.answer_citation_rate, "无样本")
        : "未确认域名";

      return `<tr>
        <td><strong>${esc(ent.name || "—")}</strong> <span class="md-badge md-badge--${ent.entity_type === "brand" ? "primary" : "neutral"}">${esc(role)}</span></td>
        <td>${esc(mentionText)}</td>
        <td>${esc(sovText)}</td>
        <td>${esc(citText)}</td>
      </tr>`;
    }).join("");

    return `<div class="pr-subbox">
      <h4>${esc(title)}</h4>
      <p class="pr-hint">计划 ${esc(fmtNum(planned))} · 合格联网回答 ${esc(fmtNum(qualified))}（样本回答声量，非市场份额）</p>
      <div class="md-tablewrap">
        <table class="md-table">
          <thead><tr><th>实体</th><th>提及率</th><th>样本 SOV</th><th>正文引用率</th></tr></thead>
          <tbody>${rows}</tbody>
        </table>
      </div>
    </div>`;
  }

  function renderSelectedReport(report) {
    selectedReport = report || null;
    const emptyEl = byId("periodicReportEmptyState");
    const resultWrap = byId("periodicReportResultWrap");
    const summaryBar = byId("periodicReportSummaryBar");
    const disclaimersEl = byId("periodicReportDisclaimers");
    const kpiGrid = byId("periodicReportKpiGrid");
    const compBox = byId("periodicReportComparisonBox");
    const sovWrap = byId("periodicReportSovWrap");
    const citWrap = byId("periodicReportCitationsWrap");
    const workWrap = byId("periodicReportWorkWrap");
    const notesWrap = byId("periodicReportNotesWrap");

    renderHistoryList();
    renderBaselineOptions();

    if (!selectedReport) {
      if (emptyEl) emptyEl.hidden = false;
      if (resultWrap) resultWrap.hidden = true;
      syncPeriodicReportControls();
      return;
    }

    if (emptyEl) emptyEl.hidden = true;
    if (resultWrap) resultWrap.hidden = false;

    const payload = selectedReport.snapshot_payload || {};
    const monitoring = payload.monitoring || {};
    const denom = monitoring.denominator || {};
    const cohort = monitoring.cohort || {};
    const work = payload.completed_work || {};
    const pubs = work.publications || {};
    const comparison = payload.comparison || {};
    const disclaimers = payload.disclaimers || {};

    if (summaryBar) {
      const hasData = monitoring.status === "ready";
      const statusLabel = monitoring.status_label || "监测缺数 / 无样本";
      const cohortBadge = cohort.question_set_version_id
        ? `问集 #${cohort.question_set_version_id} · ${cohort.config_version || ""}`
        : "未绑定固定问集切片";
      summaryBar.innerHTML = `<span class="md-badge md-badge--${hasData ? "success" : "warning"}">${esc(statusLabel)}</span>
        <strong>快照 #${esc(selectedReport.id)} · ${esc(selectedReport.title || "客户周期战报")}</strong>
        <span class="md-badge md-badge--neutral">${esc(`${selectedReport.period_start || ""} 至 ${selectedReport.period_end || ""}`)}</span>
        <span class="md-code">${esc(cohortBadge)}</span>
        <span class="pr-history-time">冻结于 ${esc(fmtDate(selectedReport.generated_at))}</span>`;
    }

    if (disclaimersEl) {
      disclaimersEl.innerHTML = `<strong>统计口径声明：</strong>${esc(disclaimers.sov_scope || "样本回答声量（SOV）非市场份额。")} ${esc(disclaimers.api_sampling_boundary || "供应商联网 API 采样不等同消费端排名。")} ${esc(disclaimers.no_fabricated_effect || "")}`;
    }

    if (kpiGrid) {
      const unbrandedBrand = (monitoring.strata?.unbranded?.sov?.entities || []).find((e) => e.entity_key === "brand") || {};
      const cards = [
        {
          label: "样本覆盖率（合格 / 计划）",
          value: denom.planned_count > 0
            ? `${fmtRate(denom.coverage_rate)}（${fmtNum(denom.qualified_completed_count)}/${fmtNum(denom.planned_count)}）`
            : "缺数 / 无样本",
          sub: denom.planned_count > 0
            ? `失败 ${fmtNum(denom.failed_count)} · 未知 ${fmtNum(denom.unknown_count)} · 未搜索 ${fmtNum(denom.no_search_count)}`
            : "不做 0% 伪装，不画虚构趋势曲线",
        },
        {
          label: "非品牌词 · 本品牌样本声量 SOV",
          value: fmtRate(unbrandedBrand.sov, "缺数 / 无样本"),
          sub: `非品牌词提及率：${fmtRate(unbrandedBrand.mention_rate, "无样本")}（非市场份额）`,
        },
        {
          label: "真实已公开链接 vs 草稿/未公开",
          value: `${fmtNum(pubs.verified_public_count || 0)} 条已公开`,
          sub: `草稿 / 未公开单列：${fmtNum(pubs.draft_or_unpublished_count || 0)} 条（绝不计入已发布）`,
        },
        {
          label: "已完成技能与官网体检",
          value: `技能 ${fmtNum(work.skill_executions?.completed_count || 0)} · 体检 ${fmtNum(work.site_audits?.total_count || 0)}`,
          sub: `文章新增 ${fmtNum(work.articles?.created_count || 0)} / 修订 ${fmtNum(work.articles?.updated_count || 0)}`,
        },
      ];
      kpiGrid.innerHTML = cards.map((c) => `<div class="pr-kpi-card">
        <span class="pr-kpi-label">${esc(c.label)}</span>
        <strong class="pr-kpi-value">${esc(c.value)}</strong>
        <span class="pr-kpi-sub">${esc(c.sub)}</span>
      </div>`).join("");
    }

    if (compBox) {
      if (!comparison.has_baseline) {
        compBox.innerHTML = `<p class="pr-hint">未指定上期对比战报快照；本期仅呈现当期冻结实测数据。</p>`;
      } else if (!comparison.comparable) {
        compBox.innerHTML = `<div class="pr-warn-box">
          <strong>跨口径不可比（comparable: false）— 已阻断强行做减法</strong>
          <div>对照快照：${esc(comparison.baseline_title || `#${comparison.baseline_report_id}`)} · 原因：${esc(comparison.reason || "问集版本或模型配置不一致。")}</div>
        </div>`;
      } else {
        const d = comparison.deltas || {};
        compBox.innerHTML = `<div class="md-note"><strong>因果审慎提示：</strong>${esc(comparison.causality_disclaimer || "时间上同时变化，不证明单一动作因果。")}（对照上期：${esc(comparison.baseline_title || `#${comparison.baseline_report_id}`)}）</div>
        <div class="md-tablewrap">
          <table class="md-table">
            <thead><tr><th>同口径对比指标</th><th>上期值</th><th>本期值</th><th>变化（pp）</th></tr></thead>
            <tbody>
              <tr><td>样本覆盖率</td><td>${esc(fmtRate(d.denominator?.coverage_rate?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.denominator?.coverage_rate?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.denominator?.coverage_rate?.delta)}</td></tr>
              <tr><td>非品牌词 · 提及率</td><td>${esc(fmtRate(d.unbranded?.brand_mention_rate?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.unbranded?.brand_mention_rate?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.unbranded?.brand_mention_rate?.delta)}</td></tr>
              <tr><td>非品牌词 · 样本 SOV</td><td>${esc(fmtRate(d.unbranded?.brand_sov?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.unbranded?.brand_sov?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.unbranded?.brand_sov?.delta)}</td></tr>
              <tr><td>非品牌词 · 正文引用率</td><td>${esc(fmtRate(d.unbranded?.brand_answer_citation_rate?.baseline, "无样本"))}</td><td>${esc(fmtRate(d.unbranded?.brand_answer_citation_rate?.current, "无样本"))}</td><td>${fmtDeltaHtml(d.unbranded?.brand_answer_citation_rate?.delta)}</td></tr>
            </tbody>
          </table>
        </div>`;
      }
    }

    if (sovWrap) {
      sovWrap.innerHTML = [
        renderStratumBox("非品牌提示词（Unbranded）", monitoring.strata?.unbranded),
        renderStratumBox("含品牌提示词（Branded）", monitoring.strata?.branded),
      ].join("");
    }

    if (citWrap) {
      const boards = monitoring.citation_leaderboards || {};
      const retHosts = (boards.retrieval_hosts || []).slice(0, 6);
      const citHosts = (boards.answer_citation_hosts || []).slice(0, 6);

      const retList = retHosts.length === 0
        ? `<p class="pr-hint">暂无联网检索参考域名记录。</p>`
        : `<ul class="pr-list">${retHosts.map((h) => `<li><code>${esc(h.host)}</code> · ${esc(h.owner_name || "第三方")} · 命中 ${esc(fmtNum(h.retrieval_run_count))} 次（${esc(fmtRate(h.retrieval_rate, "无样本"))}）</li>`).join("")}</ul>`;

      const citList = citHosts.length === 0
        ? `<p class="pr-hint">暂无已对齐显式正文引用域名（孤立 [1] 角标不冒充正文引用）。</p>`
        : `<ul class="pr-list">${citHosts.map((h) => `<li><code>${esc(h.host)}</code> · ${esc(h.owner_name || "第三方")} · 引用 ${esc(fmtNum(h.answer_citation_run_count))} 次（${esc(fmtRate(h.answer_citation_rate, "无样本"))}）</li>`).join("")}</ul>`;

      citWrap.innerHTML = `<div class="pr-subbox"><h4>检索参考高频域名（Retrieval Sources）</h4>${retList}</div>
        <div class="pr-subbox"><h4>正文引用高频域名（Answer Citations）</h4>${citList}</div>`;
    }

    if (workWrap) {
      const verifiedLinks = Array.isArray(pubs.verified_public_links) ? pubs.verified_public_links : [];
      const draftItems = Array.isArray(pubs.draft_or_unpublished_items) ? pubs.draft_or_unpublished_items : [];

      const verifiedHtml = verifiedLinks.length === 0
        ? `<p class="pr-hint">本周期暂无已核验 http(s) 公开地址的真实已发布记录。</p>`
        : `<ul class="pr-list">${verifiedLinks.slice(0, 12).map((item) => `<li><strong>${esc(item.article_title || "")}</strong>（${esc(item.channel_or_platform || "")}）：${renderSafeLink(item.public_url)}</li>`).join("")}</ul>`;

      const draftHtml = draftItems.length === 0
        ? `<p class="pr-hint">本周期无待公开草稿分发单（本地未公开文章：${esc(fmtNum(work.articles?.draft_or_pending_count || 0))} 篇）。</p>`
        : `<ul class="pr-list">${draftItems.slice(0, 10).map((item) => `<li><strong>${esc(item.article_title || "")}</strong>（${esc(item.channel_or_platform || "")} · <span class="md-code">${esc(item.status || "draft")}</span>）：${esc(item.reason_label || "草稿/未公开，不计入已发布")}</li>`).join("")}</ul>`;

      workWrap.innerHTML = `<div class="pr-split-grid">
        <div class="pr-subbox"><h4>真实已公开链接（${esc(fmtNum(pubs.verified_public_count || 0))}）</h4>${verifiedHtml}</div>
        <div class="pr-subbox"><h4>草稿 / 未公开单列（${esc(fmtNum(pubs.draft_or_unpublished_count || 0))}）</h4>${draftHtml}</div>
      </div>`;
    }

    if (notesWrap) {
      const notes = payload.notes || {};
      const summary = selectedReport.notes_summary ?? notes.summary ?? "";
      const limitations = selectedReport.notes_limitations ?? notes.limitations ?? "";
      const nextActions = selectedReport.notes_next_actions ?? notes.next_actions ?? "";

      notesWrap.innerHTML = `<div class="pr-subbox"><h4>本期行动总结</h4><p class="pr-note-text">${esc(summary || "未填写")}</p></div>
        <div class="pr-subbox"><h4>局限与环境补充</h4><p class="pr-note-text">${esc(limitations || "未填写")}</p></div>
        <div class="pr-subbox"><h4>下期行动计划</h4><p class="pr-note-text">${esc(nextActions || "未填写")}</p></div>`;
    }

    syncPeriodicReportControls();
  }

  function resetPeriodicReportViewForProject(project) {
    const nextProjectId = Number(project?.id || 0);
    const nextScope = currentScope(project);
    const scopeChanged = nextScope !== activeScope || nextProjectId !== activeProjectId;

    if (!scopeChanged) return;

    activeScope = nextScope;
    activeProjectId = nextProjectId;
    listRequestId++;
    detailRequestId++;
    exportRequestId++;
    submitBusy = false;
    exportBusy = false;
    availableCohorts = [];
    reportHistory = [];
    selectedReport = null;

    const defaults = defaultPeriodDates();
    const startInput = byId("periodicReportStartInput");
    const endInput = byId("periodicReportEndInput");
    const titleInput = byId("periodicReportTitleInput");
    const summaryInput = byId("periodicReportSummaryInput");
    const nextInput = byId("periodicReportNextActionsInput");
    const limitInput = byId("periodicReportLimitationsInput");

    if (startInput) startInput.value = defaults.start;
    if (endInput) endInput.value = defaults.end;
    if (titleInput) titleInput.value = "";
    if (summaryInput) summaryInput.value = "";
    if (nextInput) nextInput.value = "";
    if (limitInput) limitInput.value = "";

    renderCohortOptions();
    renderBaselineOptions();
    showStatus(byId("periodicReportMessage"), "");
    showStatus(byId("periodicReportExportMessage"), "");
    renderSelectedReport(null);
  }

  async function loadProjectPeriodicReports(projectOverride = undefined) {
    const project = projectOverride !== undefined ? projectOverride : state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) {
      resetPeriodicReportViewForProject(null);
      return false;
    }

    resetPeriodicReportViewForProject(project);
    const scope = currentScope(project);
    const reqId = ++listRequestId;

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports`);
      if (isStaleScope(scope, reqId, listRequestId)) {
        return false;
      }
      availableCohorts = Array.isArray(response?.available_cohorts) ? response.available_cohorts : [];
      reportHistory = Array.isArray(response?.data) ? response.data : [];
      renderCohortOptions();
      renderSelectedReport(response?.latest || null);
      return true;
    } catch (error) {
      if (isStaleScope(scope, reqId, listRequestId)) {
        return false;
      }
      availableCohorts = [];
      reportHistory = [];
      renderCohortOptions();
      renderSelectedReport(null);
      showStatus(byId("periodicReportMessage"), errorText(error, "读取项目历史周期战报失败。"), "danger");
      return false;
    }
  }

  async function selectPeriodicReportSnapshot(reportId) {
    const projectId = Number(state.selectedProject?.id || 0);
    const numericId = Number(reportId || 0);
    if (!projectId || !numericId) return false;

    const scope = currentScope();
    const reqId = ++detailRequestId;
    showStatus(byId("periodicReportMessage"), `正在读取冻结战报快照 #${numericId}…`);

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports/${encodeURIComponent(numericId)}`);
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      showStatus(byId("periodicReportMessage"), "");
      showStatus(byId("periodicReportExportMessage"), "");
      renderSelectedReport(response?.data || null);
      return true;
    } catch (error) {
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      showStatus(byId("periodicReportMessage"), errorText(error, "读取历史战报快照失败。"), "danger");
      return false;
    }
  }

  async function submitPeriodicReportForm(event) {
    event?.preventDefault?.();
    if (submitBusy) return false;

    const project = state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) {
      showStatus(byId("periodicReportMessage"), "请先选择一个项目后再生成周期战报。", "warning");
      return false;
    }

    const periodStart = String(byId("periodicReportStartInput")?.value || "").trim();
    const periodEnd = String(byId("periodicReportEndInput")?.value || "").trim();
    if (!periodStart || !periodEnd) {
      showStatus(byId("periodicReportMessage"), "请选择周期开始日期与结束日期。", "warning");
      return false;
    }
    if (periodEnd < periodStart) {
      showStatus(byId("periodicReportMessage"), "周期结束日期不能早于开始日期。", "warning");
      return false;
    }

    const cohortKey = String(byId("periodicReportCohortSelect")?.value || "").trim();
    const baselineRaw = String(byId("periodicReportBaselineSelect")?.value || "").trim();
    const title = String(byId("periodicReportTitleInput")?.value || "").trim();
    const notesSummary = String(byId("periodicReportSummaryInput")?.value || "").trim();
    const notesNextActions = String(byId("periodicReportNextActionsInput")?.value || "").trim();
    const notesLimitations = String(byId("periodicReportLimitationsInput")?.value || "").trim();

    const body = {
      period_start: periodStart,
      period_end: periodEnd,
    };
    if (title) body.title = title;
    if (cohortKey) body.cohort_key = cohortKey;
    if (baselineRaw) body.baseline_report_id = Number(baselineRaw);
    if (notesSummary) body.notes_summary = notesSummary;
    if (notesNextActions) body.notes_next_actions = notesNextActions;
    if (notesLimitations) body.notes_limitations = notesLimitations;

    const scope = currentScope(project);
    const reqId = ++detailRequestId;

    submitBusy = true;
    syncPeriodicReportControls();
    showStatus(byId("periodicReportMessage"), "正在确定性汇总本项目已入库记录并冻结周期快照（0 次模型调用）…");
    showStatus(byId("periodicReportExportMessage"), "");

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      submitBusy = false;
      const created = response?.data || null;
      if (created) {
        reportHistory = [created, ...reportHistory.filter((item) => Number(item.id) !== Number(created.id))];
        renderSelectedReport(created);
      }
      showStatus(byId("periodicReportMessage"), response?.message || "已冻结客户周期战报快照。", "success");
      syncPeriodicReportControls();
      return true;
    } catch (error) {
      if (isStaleScope(scope, reqId, detailRequestId)) {
        return false;
      }
      submitBusy = false;
      showStatus(byId("periodicReportMessage"), errorText(error, "生成客户周期战报失败。"), "danger");
      syncPeriodicReportControls();
      return false;
    } finally {
      if (scope === currentScope() && submitBusy) {
        submitBusy = false;
        syncPeriodicReportControls();
      }
    }
  }

  function triggerBrowserBlobDownload(filename, blob) {
    if (!blob || typeof blob !== "object") {
      throw new Error("未获取到有效的二进制导出对象（Blob 缺失）。");
    }

    if (typeof GEO.downloadBlob === "function") {
      GEO.downloadBlob(filename, blob);
      return;
    }

    const urlApi = typeof URL !== "undefined" ? URL : null;
    if (!urlApi || typeof urlApi.createObjectURL !== "function" || typeof document?.createElement !== "function" || typeof document?.body?.appendChild !== "function") {
      throw new Error("当前浏览器环境缺少 Blob 下载接口（URL.createObjectURL 不可用），无法导出文件。");
    }

    const objectUrl = urlApi.createObjectURL(blob);
    if (!objectUrl) {
      throw new Error("创建浏览器 Blob 下载地址失败，导出未完成。");
    }

    try {
      const link = document.createElement("a");
      link.href = objectUrl;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      link.remove?.();
    } finally {
      if (typeof urlApi.revokeObjectURL === "function") {
        urlApi.revokeObjectURL(objectUrl);
      }
    }
  }

  async function downloadPeriodicReportExport(format) {
    if (exportBusy) return false;
    if (!["html", "csv", "json"].includes(format)) return false;

    const projectId = Number(state.selectedProject?.id || 0);
    const reportId = Number(selectedReport?.id || 0);
    const statusNode = byId("periodicReportExportMessage") || byId("periodicReportMessage");
    if (!projectId || !reportId) {
      showStatus(statusNode, "请先选择或冻结生成一份周期战报快照。", "warning");
      return false;
    }

    if (typeof fetch !== "function") {
      showStatus(statusNode, "当前浏览器环境缺少受鉴权 fetch 接口，导出失败。", "danger");
      return false;
    }

    const hasCustomBlob = typeof GEO.downloadBlob === "function";
    const hasNativeBlob = typeof URL !== "undefined"
      && URL !== null
      && typeof URL.createObjectURL === "function"
      && typeof document?.createElement === "function"
      && typeof document?.body?.appendChild === "function";

    if (!hasCustomBlob && !hasNativeBlob) {
      showStatus(statusNode, "当前浏览器环境不支持 Blob 文件下载接口，导出失败。", "danger");
      return false;
    }

    const scope = currentScope();
    const reqId = ++exportRequestId;
    const ext = format;
    const fallbackName = `periodic-report-${reportId}.${ext}`;
    const url = `/api/v1/projects/${encodeURIComponent(projectId)}/periodic-reports/${encodeURIComponent(reportId)}/export/${encodeURIComponent(format)}`;

    exportBusy = true;
    syncPeriodicReportControls();
    showStatus(statusNode, `正在导出冻结战报（${format.toUpperCase()}）…`);

    try {
      const headers = typeof GEO.authHeaders === "function" ? GEO.authHeaders() : {};
      const response = await fetch(url, {
        method: "GET",
        headers,
        credentials: "same-origin",
      });

      if (isStaleScope(scope, reqId, exportRequestId) || Number(selectedReport?.id) !== reportId) {
        return false;
      }

      if (!response || !response.ok) {
        let message = `导出失败（HTTP ${response?.status ?? "未知"}）`;
        try {
          const errJson = await response?.json?.();
          if (errJson?.message) message = errJson.message;
        } catch {
          // ignore non-json error body
        }
        throw new Error(message);
      }

      if (typeof response.blob !== "function") {
        throw new Error("当前响应不支持 Blob 二进制流读取，导出失败。");
      }

      const disposition = response.headers?.get?.("Content-Disposition") || "";
      const match = disposition.match(/filename="([^"]+)"/i);
      const filename = match?.[1] || fallbackName;
      const blob = await response.blob();

      if (isStaleScope(scope, reqId, exportRequestId) || Number(selectedReport?.id) !== reportId) {
        return false;
      }

      triggerBrowserBlobDownload(filename, blob);
      showStatus(statusNode, `已导出 ${filename}。`, "success");
      return true;
    } catch (error) {
      if (!isStaleScope(scope, reqId, exportRequestId)) {
        showStatus(statusNode, errorText(error, "导出周期战报文件失败。"), "danger");
      }
      return false;
    } finally {
      exportBusy = false;
      if (scope === currentScope()) {
        syncPeriodicReportControls();
      }
    }
  }

  function bindPeriodicReportControls() {
    const section = byId("projectPeriodicReportSection");
    if (!section || section.dataset?.periodicReportBound === "1") return;
    if (section.dataset) section.dataset.periodicReportBound = "1";

    byId("periodicReportForm")?.addEventListener("submit", submitPeriodicReportForm);
    byId("periodicReportReloadButton")?.addEventListener("click", () => {
      void loadProjectPeriodicReports();
    });
    byId("periodicReportCohortSelect")?.addEventListener("change", () => {
      renderBaselineOptions();
    });
    byId("periodicReportHistoryList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-periodic-report-select]");
      if (btn) {
        void selectPeriodicReportSnapshot(btn.dataset.periodicReportSelect);
      }
    });

    byId("periodicReportExportHtmlButton")?.addEventListener("click", () => {
      void downloadPeriodicReportExport("html");
    });
    byId("periodicReportExportCsvButton")?.addEventListener("click", () => {
      void downloadPeriodicReportExport("csv");
    });
    byId("periodicReportExportJsonButton")?.addEventListener("click", () => {
      void downloadPeriodicReportExport("json");
    });
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedPeriodicReportProjectHome(project) {
      const result = baseRenderProjectHome.apply(this, arguments);
      void loadProjectPeriodicReports(project);
      return result;
    };
  }

  bindPeriodicReportControls();
  if (state.selectedProject?.id) {
    void loadProjectPeriodicReports(state.selectedProject);
  } else {
    const defaults = defaultPeriodDates();
    const startInput = byId("periodicReportStartInput");
    const endInput = byId("periodicReportEndInput");
    if (startInput && !startInput.value) startInput.value = defaults.start;
    if (endInput && !endInput.value) endInput.value = defaults.end;
    syncPeriodicReportControls();
  }

  Object.assign(GEO, {
    loadProjectPeriodicReports,
    selectPeriodicReportSnapshot,
    submitPeriodicReportForm,
    downloadPeriodicReportExport,
    renderSelectedPeriodicReport: renderSelectedReport,
    bindPeriodicReportControls,
  });
})();
