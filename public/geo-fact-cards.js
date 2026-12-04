/* ============================================================================
   GEO-05：品牌事实卡与幻觉确定性核查工作区
   独立挂载于主工作台项目主页（#projectFactCardsSection），依赖 window.GEO。
   严守：零额外模型调用、在途防重放互斥锁、切项目/工作区/账号丢弃迟到响应、
         外链严格 http(s) 校验、Blob 接口缺失显式报失败绝不误报成功、零内联样式。
   ============================================================================ */
(() => {
  "use strict";

  const GEO = window.GEO;
  if (!GEO) return;

  const { state, api } = GEO;
  const byId = (id) => document.getElementById(id);

  let activeScope = "";
  let activeProjectId = 0;
  let cardsRequestId = 0;
  let auditsRequestId = 0;
  let auditDetailRequestId = 0;
  let exportRequestId = 0;

  let cardSubmitBusy = false;
  let cardActionBusy = false;
  let auditRunBusy = false;
  let exportBusy = false;
  let conflictSaveBusy = false;

  let factCardsPayload = null;
  let auditHistory = [];
  let selectedAuditRun = null;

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
      return `<span class="fc-hint">[非公开 http(s) 链接已拦截]</span>`;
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

  function currentScope(projectOverride = null) {
    const tenantId = Number(state.tenant?.id || state.user?.tenant_id || 0);
    const userId = Number(state.user?.id || 0);
    const projectId = Number(projectOverride?.id || state.selectedProject?.id || 0);
    return `${tenantId}:${userId}:${projectId}`;
  }

  function isStaleScope(scope, reqId, latestReqId) {
    return scope !== currentScope() || reqId !== latestReqId;
  }

  function setBusyState() {
    const noProject = activeProjectId <= 0;
    const submitBtn = byId("factCardSubmitButton");
    const runBtn = byId("factAuditRunButton");
    const exportJsonBtn = byId("factCardsExportJsonButton");
    const exportMdBtn = byId("factCardsExportMdButton");
    const reloadBtn = byId("factCardsReloadButton");

    if (submitBtn) submitBtn.disabled = noProject || cardSubmitBusy;
    if (runBtn) runBtn.disabled = noProject || auditRunBusy;
    if (exportJsonBtn) exportJsonBtn.disabled = noProject || exportBusy;
    if (exportMdBtn) exportMdBtn.disabled = noProject || exportBusy;
    if (reloadBtn) reloadBtn.disabled = noProject;
  }

  function resetCardForm() {
    const editId = byId("factCardEditingId");
    if (editId) editId.value = "";
    const cancelBtn = byId("factCardCancelEditButton");
    if (cancelBtn) cancelBtn.hidden = true;
    const submitBtn = byId("factCardSubmitButton");
    if (submitBtn) submitBtn.textContent = "保存事实卡草稿";
    const typeSel = byId("factCardTypeSelect");
    if (typeSel) typeSel.value = "official_website";
    const subjectInput = byId("factCardSubjectInput");
    if (subjectInput) subjectInput.value = factCardsPayload?.project?.brand_name || state.selectedProject?.brand_name || "";
    const predInput = byId("factCardPredicateInput");
    if (predInput) predInput.value = "";
    const valInput = byId("factCardValueInput");
    if (valInput) valInput.value = "";
    const numInput = byId("factCardNumericInput");
    if (numInput) numInput.value = "";
    const unitInput = byId("factCardUnitInput");
    if (unitInput) unitInput.value = "";
    const tierSel = byId("factCardEvidenceTierSelect");
    if (tierSel) tierSel.value = "self_reported";
    const urlInput = byId("factCardEvidenceUrlInput");
    if (urlInput) urlInput.value = "";
    const docSel = byId("factCardEvidenceDocSelect");
    if (docSel) docSel.value = "";
    const effInput = byId("factCardEffectiveFromInput");
    if (effInput) effInput.value = "";
    const expInput = byId("factCardExpiresAtInput");
    if (expInput) expInput.value = "";
    const localeInput = byId("factCardLocaleInput");
    if (localeInput) localeInput.value = "zh-CN";
    const aliasesInput = byId("factCardAliasesInput");
    if (aliasesInput) aliasesInput.value = "";
    const forbiddenInput = byId("factCardForbiddenClaimsInput");
    if (forbiddenInput) forbiddenInput.value = "";
    const excerptInput = byId("factCardExcerptInput");
    if (excerptInput) excerptInput.value = "";
    const pubCheck = byId("factCardPublicExportCheck");
    if (pubCheck) pubCheck.checked = false;
  }

  function populateCardFormForEdit(card) {
    if (!card) return;
    const editId = byId("factCardEditingId");
    if (editId) editId.value = String(card.id);
    const cancelBtn = byId("factCardCancelEditButton");
    if (cancelBtn) cancelBtn.hidden = false;
    const submitBtn = byId("factCardSubmitButton");
    if (submitBtn) submitBtn.textContent = `保存修改（当前 v${Number(card.version_number || 1)}）`;

    const setVal = (id, val) => {
      const node = byId(id);
      if (node) node.value = val ?? "";
    };
    setVal("factCardTypeSelect", card.fact_type || "custom");
    setVal("factCardSubjectInput", card.subject || "");
    setVal("factCardPredicateInput", card.predicate || "");
    setVal("factCardValueInput", card.fact_value || "");
    setVal("factCardNumericInput", card.numeric_value ?? "");
    setVal("factCardUnitInput", card.unit || "");
    setVal("factCardEvidenceTierSelect", card.evidence_tier || "none");
    setVal("factCardEvidenceUrlInput", card.evidence_url || "");
    setVal("factCardEvidenceDocSelect", card.evidence_document_id ? String(card.evidence_document_id) : "");
    setVal("factCardEffectiveFromInput", card.effective_from || "");
    setVal("factCardExpiresAtInput", card.expires_at || "");
    setVal("factCardLocaleInput", card.locale || "zh-CN");
    setVal("factCardAliasesInput", Array.isArray(card.aliases) ? card.aliases.join("\n") : "");
    setVal("factCardForbiddenClaimsInput", Array.isArray(card.forbidden_claims) ? card.forbidden_claims.join("\n") : "");
    setVal("factCardExcerptInput", card.evidence_excerpt || "");
    const pubCheck = byId("factCardPublicExportCheck");
    if (pubCheck) pubCheck.checked = Boolean(card.is_public_exportable);
    showStatus(byId("factCardFormMessage"), `正在编辑事实卡 #${card.id}，实质内容变更将自动递增版本号。`, "neutral");
  }

  function renderKnowledgeDocOptions() {
    const select = byId("factCardEvidenceDocSelect");
    if (!select) return;
    const current = select.value;
    const docs = Array.isArray(factCardsPayload?.knowledge_documents) ? factCardsPayload.knowledge_documents : [];
    const options = [`<option value="">不绑定知识库文档</option>`];
    docs.forEach((doc) => {
      options.push(`<option value="${esc(doc.id)}">#${esc(doc.id)} · ${esc(doc.title)}（${esc(doc.status)}）</option>`);
    });
    select.innerHTML = options.join("");
    if (current && docs.some((d) => String(d.id) === String(current))) {
      select.value = current;
    }
  }

  function stateBadgeHtml(card) {
    const st = String(card.effective_state || card.review_status || "draft");
    if (st === "active") return `<span class="md-badge md-badge--success">生效真值</span>`;
    if (st === "needs_revalidation") return `<span class="md-badge md-badge--warning">来源撤除 · 待重新核验</span>`;
    if (st === "expired" || st === "expired_draft") return `<span class="md-badge md-badge--danger">已过期</span>`;
    if (st === "archived") return `<span class="md-badge md-badge--neutral">已归档</span>`;
    if (st === "scheduled") return `<span class="md-badge md-badge--neutral">待生效</span>`;
    return `<span class="md-badge md-badge--neutral">草稿</span>`;
  }

  function evidenceTierBadgeHtml(card) {
    if (card.evidence_tier === "third_party") {
      return `<span class="md-badge md-badge--primary">第三方独立证据</span>`;
    }
    if (card.evidence_tier === "self_reported") {
      return `<span class="md-badge md-badge--neutral">品牌自报证据</span>`;
    }
    return `<span class="md-badge md-badge--warning">无证据（仅草稿）</span>`;
  }

  function renderSummaryAndCards() {
    const summaryGrid = byId("factCardsSummaryGrid");
    const emptyState = byId("factCardsEmptyState");
    const listWrap = byId("factCardsList");
    const summary = factCardsPayload?.summary || {};
    const allCards = Array.isArray(factCardsPayload?.data) ? factCardsPayload.data : [];

    if (summaryGrid) {
      summaryGrid.innerHTML = [
        `<div class="fc-kpi-card"><span class="fc-kpi-label">生效真值卡</span><strong class="fc-kpi-value">${fmtNum(summary.active_ground_truth_count)}</strong><span class="fc-kpi-sub">已审批 · 有有效证据 · 未过期</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">待复核 / 已过期</span><strong class="fc-kpi-value">${fmtNum((summary.needs_revalidation_count || 0) + (summary.expired_count || 0))}</strong><span class="fc-kpi-sub">待核验 ${fmtNum(summary.needs_revalidation_count)} · 过期 ${fmtNum(summary.expired_count)}</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">证据来源分层</span><strong class="fc-kpi-value">${fmtNum(summary.third_party_evidence_count)} / ${fmtNum(summary.self_reported_evidence_count)}</strong><span class="fc-kpi-sub">第三方独立 / 品牌自报</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">可公开导出卡</span><strong class="fc-kpi-value">${fmtNum(summary.public_exportable_count)}</strong><span class="fc-kpi-sub">仅含显式授权公开字段</span></div>`,
      ].join("");
    }

    const filter = byId("factCardsStatusFilter")?.value || "all";
    const visible = allCards.filter((card) => {
      if (filter === "all") return true;
      if (filter === "expired") return Boolean(card.is_expired);
      return String(card.effective_state || card.review_status) === filter;
    });

    if (!visible.length) {
      if (emptyState) emptyState.hidden = false;
      if (listWrap) {
        listWrap.hidden = true;
        listWrap.innerHTML = "";
      }
      return;
    }

    if (emptyState) emptyState.hidden = true;
    if (listWrap) {
      listWrap.hidden = false;
      listWrap.innerHTML = visible.map((card) => {
        const valueDisplay = `${esc(card.fact_value)}${card.unit ? ` ${esc(card.unit)}` : ""}`;
        const evidenceParts = [];
        if (card.evidence_url) {
          evidenceParts.push(`公开链接：${renderSafeLink(card.evidence_url)}`);
        }
        if (card.evidence_document_title) {
          const statusNote = card.evidence_source_status === "workspace_purged"
            ? "（原知识库已清空）"
            : (card.evidence_source_status === "source_deleted" ? "（原文档已删除）" : "");
          evidenceParts.push(`知识材料：${esc(card.evidence_document_title)} ${esc(card.evidence_document_version || "")}${esc(statusNote)}`);
        }
        const evidenceLine = evidenceParts.length ? evidenceParts.join(" · ") : "暂无证据来源";
        const expiryLine = card.expires_at ? `有效期至 ${esc(card.expires_at)}` : "长期有效";
        const publicTag = card.is_public_exportable
          ? `<span class="md-badge md-badge--primary">允许公开导出</span>`
          : `<span class="md-badge md-badge--neutral">私有</span>`;

        const canApprove = card.review_status !== "approved" && card.has_valid_evidence && !card.is_expired;
        return `<article class="fc-card" data-fact-card-id="${esc(card.id)}">
          <div class="fc-card-head">
            <div class="fc-card-badges">
              ${stateBadgeHtml(card)}
              ${evidenceTierBadgeHtml(card)}
              ${publicTag}
              <span class="fc-hint">#${esc(card.id)} · v${esc(card.version_number)} · ${esc(card.fact_type_label || card.fact_type)}</span>
            </div>
            <div class="fc-card-actions">
              <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-fc-edit="${esc(card.id)}">编辑</button>
              ${canApprove ? `<button class="md-btn md-btn--primary md-btn--sm" type="button" data-fc-review="${esc(card.id)}" data-fc-action="approve">审批生效</button>` : ""}
              ${card.review_status !== "archived" ? `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-review="${esc(card.id)}" data-fc-action="archive">归档</button>` : `<button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-review="${esc(card.id)}" data-fc-action="reopen_draft">恢复草稿</button>`}
              <button class="md-btn md-btn--ghost md-btn--sm" type="button" data-fc-delete="${esc(card.id)}">删除</button>
            </div>
          </div>
          <div class="fc-card-claim"><strong>${esc(card.subject)}</strong> · ${esc(card.predicate)}：<span>${valueDisplay}</span></div>
          <div class="fc-card-meta">${evidenceLine} · ${expiryLine}</div>
          ${Array.isArray(card.forbidden_claims) && card.forbidden_claims.length ? `<div class="fc-card-meta">拦截误述：${esc(card.forbidden_claims.join(" / "))}</div>` : ""}
        </article>`;
      }).join("");
    }
  }

  function renderAuditHistory() {
    const wrap = byId("factAuditHistoryWrap");
    const list = byId("factAuditHistoryList");
    if (!wrap || !list) return;
    if (!auditHistory.length) {
      wrap.hidden = true;
      list.innerHTML = "";
      return;
    }
    wrap.hidden = false;
    list.innerHTML = auditHistory.map((item) => {
      const active = Number(selectedAuditRun?.id) === Number(item.id) ? " is-active" : "";
      return `<div class="fc-history-row${active}">
        <div class="fc-history-meta">
          <strong>核查 #${esc(item.id)}</strong>
          <span class="md-badge md-badge--danger">疑似错误 ${fmtNum(item.suspected_conflict_count)}</span>
          <span class="md-badge md-badge--warning">待核实 ${fmtNum(item.needs_verification_count)}</span>
          <span class="md-badge md-badge--neutral">未覆盖 ${fmtNum(item.not_mentioned_count)}</span>
          <span class="fc-hint">合格回答 ${fmtNum(item.checked_runs_count)} · 跳过 ${fmtNum(item.skipped_runs_count)} · ${esc(fmtDate(item.audited_at))}</span>
        </div>
        <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-select-audit="${esc(item.id)}">查看详情</button>
      </div>`;
    }).join("");
  }

  function verdictBadgeHtml(verdict, label) {
    if (verdict === "suspected_error") return `<span class="md-badge md-badge--danger">${esc(label || "疑似错误")}</span>`;
    if (verdict === "needs_verification") return `<span class="md-badge md-badge--warning">${esc(label || "待核实")}</span>`;
    if (verdict === "consistent") return `<span class="md-badge md-badge--success">${esc(label || "规则一致")}</span>`;
    return `<span class="md-badge md-badge--neutral">${esc(label || "未提及")}</span>`;
  }

  function renderSelectedAuditRun() {
    const emptyState = byId("factAuditEmptyState");
    const resultWrap = byId("factAuditResultWrap");
    if (!selectedAuditRun) {
      if (emptyState) emptyState.hidden = false;
      if (resultWrap) resultWrap.hidden = true;
      return;
    }
    if (emptyState) emptyState.hidden = true;
    if (resultWrap) resultWrap.hidden = false;

    const disclaimersNode = byId("factAuditDisclaimers");
    const disclaimers = selectedAuditRun.summary_payload?.disclaimers || {};
    if (disclaimersNode) {
      disclaimersNode.textContent = [
        disclaimers.deterministic_boundary,
        disclaimers.no_false_error,
        disclaimers.remediation_boundary,
      ].filter(Boolean).join(" ");
    }

    const metricsGrid = byId("factAuditMetricsGrid");
    if (metricsGrid) {
      metricsGrid.innerHTML = [
        `<div class="fc-kpi-card"><span class="fc-kpi-label">纳入核查回答 / 跳过</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.checked_runs_count)} / ${fmtNum(selectedAuditRun.skipped_runs_count)}</strong><span class="fc-kpi-sub">仅 completed 非空回答入分母</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">有效真值卡 / 跳过卡</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.active_facts_count)} / ${fmtNum(selectedAuditRun.expired_or_unapproved_facts_count)}</strong><span class="fc-kpi-sub">草稿/过期/待核验不参与判错</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">疑似错误 / 待核实</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.suspected_conflict_count)} / ${fmtNum(selectedAuditRun.needs_verification_count)}</strong><span class="fc-kpi-sub">须人工最终确认</span></div>`,
        `<div class="fc-kpi-card"><span class="fc-kpi-label">规则一致 / 未覆盖</span><strong class="fc-kpi-value">${fmtNum(selectedAuditRun.consistent_count)} / ${fmtNum(selectedAuditRun.not_mentioned_count)}</strong><span class="fc-kpi-sub">未提及绝不判错</span></div>`,
      ].join("");
    }

    const list = byId("factConflictsList");
    if (!list) return;
    const filter = byId("factConflictVerdictFilter")?.value || "actionable";
    const allConflicts = Array.isArray(selectedAuditRun.conflicts) ? selectedAuditRun.conflicts : [];
    const visible = allConflicts.filter((c) => {
      if (filter === "all") return true;
      if (filter === "actionable") return c.verdict === "suspected_error" || c.verdict === "needs_verification";
      return c.verdict === filter;
    });

    if (!visible.length) {
      list.innerHTML = `<div class="md-empty md-empty--sm"><div class="md-empty-title">当前筛选条件下暂无核查明细</div><p>可切换上方筛选器查看全部规则核查结果。</p></div>`;
      return;
    }

    list.innerHTML = visible.map((c) => {
      const snap = c.expected_fact_snapshot || {};
      const runInfo = c.visibility_run || {};
      const targetLink = c.remediation_target_url ? renderSafeLink(c.remediation_target_url) : "未指定客户修订页";
      return `<article class="fc-conflict-card" data-conflict-id="${esc(c.id)}">
        <div class="fc-card-head">
          <div class="fc-card-badges">
            ${verdictBadgeHtml(c.verdict, c.verdict_label)}
            <span class="md-badge md-badge--neutral">${esc(c.human_status_label || c.human_status)}</span>
            <span class="fc-hint">规则：${esc(c.rule_code)} · 事实 v${esc(c.fact_version_number)}</span>
          </div>
          <span class="fc-hint">${esc(runInfo.engine_label || runInfo.provider || "监测回答")} · #${esc(c.visibility_run_id || "—")}</span>
        </div>
        <div class="fc-card-claim"><strong>事实依据：</strong>${esc(snap.subject || "")} · ${esc(snap.predicate || "")} = ${esc(snap.fact_value || "")}${snap.unit ? ` ${esc(snap.unit)}` : ""}</div>
        ${runInfo.question ? `<div class="fc-card-meta">提问：${esc(runInfo.question)}</div>` : ""}
        ${c.answer_excerpt ? `<blockquote class="fc-excerpt">${esc(c.answer_excerpt)}</blockquote>` : ""}
        ${c.observed_claim ? `<div class="fc-card-meta">命中表述：<code>${esc(c.observed_claim)}</code></div>` : ""}
        ${c.remediation_suggestion ? `<div class="fc-card-meta">纠偏建议（目标页：${targetLink}）：${esc(c.remediation_suggestion)}</div>` : ""}
        <div class="fc-review-row">
          <select class="md-input fc-review-select" data-conflict-status="${esc(c.id)}">
            <option value="pending_review"${c.human_status === "pending_review" ? " selected" : ""}>待人工确认</option>
            <option value="confirmed_hallucination"${c.human_status === "confirmed_hallucination" ? " selected" : ""}>已确认为幻觉</option>
            <option value="false_positive"${c.human_status === "false_positive" ? " selected" : ""}>规则误报/非冲突</option>
            <option value="fact_outdated"${c.human_status === "fact_outdated" ? " selected" : ""}>事实卡待更新</option>
            <option value="resolved"${c.human_status === "resolved" ? " selected" : ""}>已安排页面纠偏</option>
          </select>
          <input class="md-input fc-review-note" type="text" maxlength="500" data-conflict-note="${esc(c.id)}" value="${esc(c.human_note || "")}" placeholder="人工复核备注（选填）">
          <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-fc-save-conflict="${esc(c.id)}">保存裁决</button>
        </div>
      </article>`;
    }).join("");
  }

  async function loadProjectFactCards(projectOverride = null) {
    const project = projectOverride || state.selectedProject;
    const projectId = Number(project?.id || 0);
    const scope = currentScope(project);

    if (scope !== activeScope) {
      activeScope = scope;
      activeProjectId = projectId;
      factCardsPayload = null;
      auditHistory = [];
      selectedAuditRun = null;
      cardsRequestId++;
      auditsRequestId++;
      auditDetailRequestId++;
      exportRequestId++;
      resetCardForm();
      renderSummaryAndCards();
      renderAuditHistory();
      renderSelectedAuditRun();
      showStatus(byId("factCardFormMessage"), "", "neutral");
      showStatus(byId("factCardsExportMessage"), "", "neutral");
      showStatus(byId("factAuditMessage"), "", "neutral");
    }

    setBusyState();
    if (projectId <= 0) return null;

    const reqId = ++cardsRequestId;
    const auditReqId = ++auditsRequestId;

    try {
      const [cardsRes, auditsRes] = await Promise.all([
        api(`/api/v1/projects/${projectId}/fact-cards`),
        api(`/api/v1/projects/${projectId}/fact-audits`),
      ]);

      if (isStaleScope(scope, reqId, cardsRequestId) || isStaleScope(scope, auditReqId, auditsRequestId)) {
        return null;
      }

      factCardsPayload = cardsRes || null;
      auditHistory = Array.isArray(auditsRes?.data) ? auditsRes.data : [];
      renderKnowledgeDocOptions();
      if (!byId("factCardEditingId")?.value) {
        const subjectInput = byId("factCardSubjectInput");
        if (subjectInput && !subjectInput.value) {
          subjectInput.value = factCardsPayload?.project?.brand_name || "";
        }
      }
      renderSummaryAndCards();
      renderAuditHistory();

      if (auditHistory.length && !selectedAuditRun) {
        await selectAuditRun(auditHistory[0].id);
      } else {
        renderSelectedAuditRun();
      }
      return factCardsPayload;
    } catch (error) {
      if (!isStaleScope(scope, reqId, cardsRequestId)) {
        showStatus(byId("factCardFormMessage"), errorText(error, "加载品牌事实卡失败。"), "danger");
      }
      return null;
    } finally {
      setBusyState();
    }
  }

  async function selectAuditRun(auditRunId) {
    const projectId = activeProjectId;
    const id = Number(auditRunId || 0);
    if (projectId <= 0 || id <= 0) return null;

    const scope = currentScope();
    const reqId = ++auditDetailRequestId;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-audits/${id}`);
      if (isStaleScope(scope, reqId, auditDetailRequestId)) return null;
      selectedAuditRun = res?.data || null;
      renderAuditHistory();
      renderSelectedAuditRun();
      return selectedAuditRun;
    } catch (error) {
      if (!isStaleScope(scope, reqId, auditDetailRequestId)) {
        showStatus(byId("factAuditMessage"), errorText(error, "加载核查批次详情失败。"), "danger");
      }
      return null;
    }
  }

  async function submitFactCardForm(event) {
    if (event?.preventDefault) event.preventDefault();
    if (cardSubmitBusy || activeProjectId <= 0) return false;

    const scope = currentScope();
    const projectId = activeProjectId;
    const editingId = Number(byId("factCardEditingId")?.value || 0);
    const numRaw = String(byId("factCardNumericInput")?.value || "").trim();
    const docRaw = String(byId("factCardEvidenceDocSelect")?.value || "").trim();

    const body = {
      fact_type: String(byId("factCardTypeSelect")?.value || "custom"),
      subject: String(byId("factCardSubjectInput")?.value || "").trim(),
      predicate: String(byId("factCardPredicateInput")?.value || "").trim(),
      fact_value: String(byId("factCardValueInput")?.value || "").trim(),
      numeric_value: numRaw === "" ? null : Number(numRaw),
      unit: String(byId("factCardUnitInput")?.value || "").trim() || null,
      locale: String(byId("factCardLocaleInput")?.value || "zh-CN").trim() || "zh-CN",
      aliases: String(byId("factCardAliasesInput")?.value || ""),
      forbidden_claims: String(byId("factCardForbiddenClaimsInput")?.value || ""),
      evidence_tier: String(byId("factCardEvidenceTierSelect")?.value || "none"),
      evidence_url: String(byId("factCardEvidenceUrlInput")?.value || "").trim() || null,
      evidence_document_id: docRaw === "" ? null : Number(docRaw),
      evidence_excerpt: String(byId("factCardExcerptInput")?.value || "").trim() || null,
      effective_from: String(byId("factCardEffectiveFromInput")?.value || "").trim() || null,
      expires_at: String(byId("factCardExpiresAtInput")?.value || "").trim() || null,
      is_public_exportable: Boolean(byId("factCardPublicExportCheck")?.checked),
    };

    cardSubmitBusy = true;
    setBusyState();
    showStatus(byId("factCardFormMessage"), editingId > 0 ? "正在保存修改…" : "正在保存事实卡草稿…", "neutral");

    try {
      const res = editingId > 0
        ? await api(`/api/v1/projects/${projectId}/fact-cards/${editingId}`, { method: "PATCH", body })
        : await api(`/api/v1/projects/${projectId}/fact-cards`, { method: "POST", body });

      if (scope !== currentScope()) return false;
      resetCardForm();
      showStatus(byId("factCardFormMessage"), res?.message || "已保存品牌事实卡。", "success");
      await loadProjectFactCards();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factCardFormMessage"), errorText(error, "保存品牌事实卡失败。"), "danger");
      }
      return false;
    } finally {
      cardSubmitBusy = false;
      setBusyState();
    }
  }

  async function reviewFactCard(cardId, action) {
    if (cardActionBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    cardActionBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-cards/${Number(cardId)}/review`, {
        method: "POST",
        body: { action },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("factCardFormMessage"), res?.message || "已更新审批状态。", "success");
      await loadProjectFactCards();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factCardFormMessage"), errorText(error, "审批操作失败。"), "danger");
      }
      return false;
    } finally {
      cardActionBusy = false;
    }
  }

  async function deleteFactCard(cardId) {
    if (cardActionBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    cardActionBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-cards/${Number(cardId)}`, {
        method: "DELETE",
      });
      if (scope !== currentScope()) return false;
      if (Number(byId("factCardEditingId")?.value || 0) === Number(cardId)) {
        resetCardForm();
      }
      showStatus(byId("factCardFormMessage"), res?.message || "已删除品牌事实卡。", "success");
      await loadProjectFactCards();
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factCardFormMessage"), errorText(error, "删除事实卡失败。"), "danger");
      }
      return false;
    } finally {
      cardActionBusy = false;
    }
  }

  async function submitFactAuditForm(event) {
    if (event?.preventDefault) event.preventDefault();
    if (auditRunBusy || activeProjectId <= 0) return false;

    const scope = currentScope();
    const projectId = activeProjectId;
    const body = {
      batch_id: String(byId("factAuditBatchInput")?.value || "").trim() || null,
      engine_key: String(byId("factAuditEngineInput")?.value || "").trim() || null,
    };

    auditRunBusy = true;
    setBusyState();
    showStatus(byId("factAuditMessage"), "正在执行确定性规则核查（0 次模型调用）…", "neutral");

    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-audits`, { method: "POST", body });
      if (scope !== currentScope()) return false;
      selectedAuditRun = res?.data || null;
      showStatus(byId("factAuditMessage"), res?.message || "已完成确定性核查。", "success");
      await loadProjectFactCards();
      if (selectedAuditRun) {
        renderAuditHistory();
        renderSelectedAuditRun();
      }
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factAuditMessage"), errorText(error, "执行幻觉核查失败。"), "danger");
      }
      return false;
    } finally {
      auditRunBusy = false;
      setBusyState();
    }
  }

  async function saveConflictReview(conflictId) {
    if (conflictSaveBusy || activeProjectId <= 0) return false;
    const scope = currentScope();
    const projectId = activeProjectId;
    const statusNode = document.querySelector?.(`[data-conflict-status="${Number(conflictId)}"]`);
    const noteNode = document.querySelector?.(`[data-conflict-note="${Number(conflictId)}"]`);
    const humanStatus = String(statusNode?.value || "pending_review");
    const humanNote = String(noteNode?.value || "").trim();

    conflictSaveBusy = true;
    try {
      const res = await api(`/api/v1/projects/${projectId}/fact-conflicts/${Number(conflictId)}`, {
        method: "PATCH",
        body: { human_status: humanStatus, human_note: humanNote || null },
      });
      if (scope !== currentScope()) return false;
      showStatus(byId("factAuditMessage"), res?.message || "已保存人工复核裁决。", "success");
      if (selectedAuditRun?.id) {
        await selectAuditRun(selectedAuditRun.id);
      }
      return true;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(byId("factAuditMessage"), errorText(error, "保存人工复核失败。"), "danger");
      }
      return false;
    } finally {
      conflictSaveBusy = false;
    }
  }

  function triggerBrowserBlobDownload(filename, blob) {
    if (typeof URL === "undefined" || typeof URL.createObjectURL !== "function") {
      throw new Error("当前浏览器环境不支持文件下载接口，请更换标准桌面浏览器重试。");
    }
    const anchor = document.createElement?.("a");
    if (!anchor || typeof anchor.click !== "function") {
      throw new Error("当前浏览器无法创建下载链接。");
    }
    const objectUrl = URL.createObjectURL(blob);
    try {
      anchor.href = objectUrl;
      anchor.download = filename;
      document.body?.appendChild?.(anchor);
      anchor.click();
    } finally {
      anchor.remove?.();
      if (typeof URL.revokeObjectURL === "function") {
        setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
      }
    }
  }

  async function exportPublicFactCards(format) {
    if (exportBusy || activeProjectId <= 0) return false;
    if (format !== "json" && format !== "markdown") return false;

    const scope = currentScope();
    const projectId = activeProjectId;
    const reqId = ++exportRequestId;
    const statusNode = byId("factCardsExportMessage");

    exportBusy = true;
    setBusyState();
    showStatus(statusNode, "正在导出可公开品牌事实卡…", "neutral");

    try {
      if (typeof fetch !== "function") {
        throw new Error("当前环境缺少 fetch 下载能力。");
      }
      const headers = typeof GEO.buildHeaders === "function" ? GEO.buildHeaders(false) : {};
      const response = await fetch(`/api/v1/projects/${projectId}/fact-cards/export/${format}`, {
        method: "GET",
        credentials: "same-origin",
        headers,
      });
      if (!response.ok) {
        throw new Error(`导出失败（HTTP ${response.status}）`);
      }
      const disposition = response.headers?.get?.("content-disposition") || "";
      const match = disposition.match(/filename="([^"]+)"/i);
      const ext = format === "markdown" ? "md" : "json";
      const filename = match?.[1] || `brand-fact-cards-project-${projectId}.${ext}`;
      const blob = await response.blob();

      if (isStaleScope(scope, reqId, exportRequestId)) return false;
      triggerBrowserBlobDownload(filename, blob);
      showStatus(statusNode, `已导出公开事实卡 ${filename}（仅含允许公开且已审批未过期条目）。`, "success");
      return true;
    } catch (error) {
      if (!isStaleScope(scope, reqId, exportRequestId)) {
        showStatus(statusNode, errorText(error, "导出公开事实卡失败。"), "danger");
      }
      return false;
    } finally {
      exportBusy = false;
      setBusyState();
    }
  }

  function bindFactCardControls() {
    const section = byId("projectFactCardsSection");
    if (!section || section.dataset?.factCardsBound === "1") return;
    if (section.dataset) section.dataset.factCardsBound = "1";

    byId("factCardForm")?.addEventListener("submit", submitFactCardForm);
    byId("factCardCancelEditButton")?.addEventListener("click", () => {
      resetCardForm();
      showStatus(byId("factCardFormMessage"), "已取消编辑。", "neutral");
    });
    byId("factCardsReloadButton")?.addEventListener("click", () => {
      void loadProjectFactCards();
    });
    byId("factCardsStatusFilter")?.addEventListener("change", () => {
      renderSummaryAndCards();
    });
    byId("factCardsExportJsonButton")?.addEventListener("click", () => {
      void exportPublicFactCards("json");
    });
    byId("factCardsExportMdButton")?.addEventListener("click", () => {
      void exportPublicFactCards("markdown");
    });
    byId("factCardsList")?.addEventListener("click", (event) => {
      const editBtn = event.target?.closest?.("[data-fc-edit]");
      if (editBtn) {
        const card = (factCardsPayload?.data || []).find((c) => String(c.id) === String(editBtn.dataset.fcEdit));
        populateCardFormForEdit(card);
        return;
      }
      const reviewBtn = event.target?.closest?.("[data-fc-review]");
      if (reviewBtn) {
        void reviewFactCard(reviewBtn.dataset.fcReview, reviewBtn.dataset.fcAction);
        return;
      }
      const deleteBtn = event.target?.closest?.("[data-fc-delete]");
      if (deleteBtn) {
        void deleteFactCard(deleteBtn.dataset.fcDelete);
      }
    });

    byId("factAuditForm")?.addEventListener("submit", submitFactAuditForm);
    byId("factAuditHistoryList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-fc-select-audit]");
      if (btn) void selectAuditRun(btn.dataset.fcSelectAudit);
    });
    byId("factConflictVerdictFilter")?.addEventListener("change", () => {
      renderSelectedAuditRun();
    });
    byId("factConflictsList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-fc-save-conflict]");
      if (btn) void saveConflictReview(btn.dataset.fcSaveConflict);
    });
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedFactCardsProjectHome(project) {
      const result = baseRenderProjectHome.apply(this, arguments);
      void loadProjectFactCards(project);
      return result;
    };
  }

  bindFactCardControls();
  if (state.selectedProject?.id) {
    void loadProjectFactCards(state.selectedProject);
  } else {
    setBusyState();
  }

  Object.assign(GEO, {
    loadProjectFactCards,
    submitFactCardForm,
    reviewFactCard,
    deleteFactCard,
    exportPublicFactCards,
    submitFactAuditForm,
    selectFactAuditRun: selectAuditRun,
    saveFactConflictReview: saveConflictReview,
    bindFactCardControls,
  });
})();
