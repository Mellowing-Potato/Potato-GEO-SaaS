/* ============================================================================
   GEO-04：轻量客户官网 GEO 技术体检（只读确定性诊断、修复片段与可选 llms.txt 导出）
   独立挂载于主工作台项目主页（#projectSiteAuditSection），依赖 window.GEO。
   严守：提交防双击、切项目/切工作区丢弃迟到响应、剪贴板缺失不误报已复制、零私有知识混入。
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
  let submitBusy = false;
  let llmsBusy = false;
  let exportBusy = false;
  let auditHistory = [];
  let selectedAudit = null;

  function esc(value) {
    if (typeof GEO.escapeHtml === "function") {
      return GEO.escapeHtml(value ?? "");
    }
    return String(value ?? "")
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;");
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

  function currentScope(projectOverride = undefined) {
    const project = projectOverride !== undefined ? projectOverride : state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) return "";
    const tenantId = state.session?.tenant?.id ?? null;
    const subdomain = state.session?.tenant?.subdomain || GEO.tenantSubdomain?.() || null;
    const userId = state.session?.user?.id ?? null;
    return JSON.stringify([tenantId, subdomain, userId, projectId]);
  }

  function parseLines(raw) {
    return String(raw || "")
      .split(/\r?\n/)
      .map((line) => line.trim())
      .filter(Boolean);
  }

  function parseLlmsEntries(raw) {
    const lines = parseLines(raw);
    return lines.map((line) => {
      const parts = line.split("|").map((item) => item.trim());
      return {
        url: parts[0] || "",
        title: parts[1] || null,
        description: parts[2] || null,
        section: parts[3] || null,
      };
    });
  }

  function verdictMeta(verdict) {
    if (verdict === "ready") {
      return { label: "基础就绪", tone: "success" };
    }
    if (verdict === "blocked") {
      return { label: "存在抓取/索引阻断", tone: "danger" };
    }
    return { label: "存在待优化项", tone: "warning" };
  }

  function syncSiteAuditControls() {
    const hasProject = Number(state.selectedProject?.id || 0) > 0;
    const submitBtn = byId("siteAuditSubmitButton");
    const reloadBtn = byId("siteAuditReloadButton");
    const llmsSubmitBtn = byId("siteAuditGenerateLlmsButton");
    const exportMdBtn = byId("siteAuditExportMdButton");
    const exportJsonBtn = byId("siteAuditExportJsonButton");
    const downloadJsonLdBtn = byId("siteAuditDownloadJsonLdButton");
    const downloadLlmsBtn = byId("siteAuditDownloadLlmsButton");

    if (submitBtn) {
      submitBtn.disabled = !hasProject || submitBusy;
      submitBtn.textContent = submitBusy ? "正在只读体检…" : "一键只读体检";
    }
    if (reloadBtn) reloadBtn.disabled = !hasProject || submitBusy;
    if (llmsSubmitBtn) {
      llmsSubmitBtn.disabled = !hasProject || !selectedAudit?.id || llmsBusy;
      llmsSubmitBtn.textContent = llmsBusy ? "正在生成预览…" : "生成 llms.txt 预览";
    }
    if (exportMdBtn) exportMdBtn.disabled = !selectedAudit?.id || exportBusy;
    if (exportJsonBtn) exportJsonBtn.disabled = !selectedAudit?.id || exportBusy;
    if (downloadJsonLdBtn) downloadJsonLdBtn.disabled = !selectedAudit?.id || exportBusy;
    if (downloadLlmsBtn) downloadLlmsBtn.disabled = !selectedAudit?.id || exportBusy;
  }

  async function copyTextSafely(text, statusNode, successMessage) {
    const content = String(text || "");
    if (!content) {
      showStatus(statusNode, "当前没有可复制的内容。", "warning");
      return false;
    }
    const clipboard = typeof navigator !== "undefined" ? navigator?.clipboard : null;
    if (!clipboard || typeof clipboard.writeText !== "function") {
      showStatus(statusNode, "当前浏览器环境不支持自动复制，请直接选中下方代码块手动复制。", "warning");
      return false;
    }
    try {
      await clipboard.writeText(content);
      showStatus(statusNode, successMessage, "success");
      return true;
    } catch {
      showStatus(statusNode, "写入剪贴板被拒绝，请直接选中下方代码块手动复制。", "warning");
      return false;
    }
  }

  function renderHistoryList() {
    const wrap = byId("siteAuditHistoryWrap");
    const listEl = byId("siteAuditHistoryList");
    if (!wrap || !listEl) return;

    if (!Array.isArray(auditHistory) || auditHistory.length === 0) {
      wrap.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    wrap.hidden = false;
    listEl.innerHTML = auditHistory.map((item) => {
      const meta = verdictMeta(item.verdict);
      const isSelected = Number(selectedAudit?.id) === Number(item.id);
      const statusText = item.http_status ? `HTTP ${esc(item.http_status)}` : "未响应";
      const displayUrl = item.final_url || item.requested_url || "";
      return `<div class="sa-history-row${isSelected ? " is-active" : ""}">
        <div class="sa-history-meta">
          <span class="md-badge md-badge--${meta.tone}">${esc(meta.label)}</span>
          <span class="md-code">#${esc(item.id)}</span>
          <span class="sa-history-url">${esc(displayUrl)}</span>
          <span class="md-badge md-badge--neutral">${statusText}</span>
          <span class="sa-history-time">${esc(fmtDate(item.audited_at))}</span>
        </div>
        <button class="md-btn md-btn--secondary md-btn--sm" type="button" data-site-audit-select="${esc(item.id)}"${isSelected ? " disabled" : ""}>${isSelected ? "当前查看" : "查看快照"}</button>
      </div>`;
    }).join("");
  }

  function renderCrawlModule(audit) {
    const crawl = audit?.crawl_facts || {};
    const disclaimerEl = byId("siteAuditCrawlDisclaimer");
    const factsEl = byId("siteAuditCrawlFacts");
    const evidenceEl = byId("siteAuditCrawlEvidence");

    if (disclaimerEl) {
      disclaimerEl.textContent = crawl.crawl_disclaimer
        || "成功抓取不等于已被搜索引擎收录或引用；真实爬虫还会受站点 CDN/WAF、IP 策略与质量评估影响。";
    }

    const redirects = Array.isArray(crawl.redirect_chain) ? crawl.redirect_chain : [];
    const redirectSummary = redirects.length === 0
      ? "0 跳（直达目标）"
      : `${fmtNum(redirects.length)} 跳 → ${crawl.final_url || ""}`;

    const indexability = crawl.indexability || {};
    const indexLabel = indexability.has_noindex
      ? "检出 noindex（阻断收录）"
      : (indexability.has_nosnippet ? "允许索引 · 检出 nosnippet" : "未检出 noindex / nosnippet");
    const indexSub = [
      indexability.meta_robots ? `meta robots: ${indexability.meta_robots}` : null,
      indexability.meta_googlebot ? `googlebot: ${indexability.meta_googlebot}` : null,
      indexability.x_robots_tag ? `X-Robots-Tag: ${indexability.x_robots_tag}` : null,
    ].filter(Boolean).join(" · ") || "响应头与 meta 未声明限制指令";

    const canonical = crawl.canonical || {};
    const sitemap = crawl.sitemap || {};
    const sitemapValue = sitemap.exists
      ? (sitemap.valid_xml ? `已检出（${fmtNum(sitemap.url_count || 0)} 条 URL）` : "已返回但 XML 格式无效")
      : "未检出有效同源 Sitemap";
    const sitemapSub = sitemap.exists
      ? `${sitemap.url || ""} · 包含当前页：${sitemap.contains_target_url ? "是" : "否"}`
      : (sitemap.url || "默认探测 /sitemap.xml");

    const cards = [
      {
        label: "HTTP 状态与类型",
        value: `HTTP ${crawl.http_status ?? audit.http_status ?? "—"}`,
        sub: `${crawl.content_type || "未知类型"} · ${fmtNum(crawl.html_bytes || 0)} bytes`,
      },
      {
        label: "重定向链与规范地址",
        value: crawl.final_url || audit.final_url || audit.requested_url || "—",
        sub: redirectSummary,
      },
      {
        label: "静态首屏正文可读性",
        value: `${fmtNum(crawl.first_paint_char_count || 0)} 字 · H1 ${fmtNum(crawl.h1_count || 0)} 个`,
        sub: crawl.readability_label || "—",
      },
      {
        label: "索引与摘要控制指令",
        value: indexLabel,
        sub: indexSub,
      },
      {
        label: "Canonical 规范标签",
        value: canonical.label || canonical.status || "—",
        sub: canonical.resolved_url || canonical.raw_href || "未声明 href",
      },
      {
        label: "同源 Sitemap 基础核验",
        value: sitemapValue,
        sub: sitemapSub,
      },
    ];

    if (factsEl) {
      factsEl.innerHTML = cards.map((card) => `<div class="sa-kv-card">
        <span class="sa-kv-label">${esc(card.label)}</span>
        <strong class="sa-kv-value">${esc(card.value)}</strong>
        <span class="sa-kv-sub">${esc(card.sub)}</span>
      </div>`).join("");
    }

    if (evidenceEl) {
      const snippets = crawl.evidence_snippets || {};
      const entries = Object.entries(snippets).filter(([, val]) => val !== null && val !== undefined && String(val).trim() !== "");
      const redirectItems = redirects.map((hop) => `<li><strong>跳转 #${esc(hop.hop)}</strong>：<code>${esc(hop.from)}</code> → <code>${esc(hop.to)}</code></li>`);
      const snippetItems = entries.map(([key, val]) => `<li><strong>${esc(key)}</strong>：<code>${esc(val)}</code></li>`);
      const timeItem = `<li><strong>观测时间</strong>：<code>${esc(crawl.fetched_at || audit.audited_at || "")}</code></li>`;
      evidenceEl.innerHTML = `<ul class="sa-evidence-list">${timeItem}${redirectItems.join("")}${snippetItems.join("")}</ul>`;
    }
  }

  function renderBotRows(bots, isTrainingTier) {
    if (!Array.isArray(bots) || bots.length === 0) {
      return `<p class="sa-hint">暂无机器人评估记录。</p>`;
    }
    const rows = bots.map((row) => {
      const allowed = Boolean(row.allowed);
      const badgeTone = isTrainingTier
        ? "neutral"
        : (allowed ? "success" : "danger");
      const badgeText = isTrainingTier
        ? (allowed ? "允许训练采集" : "已限制训练采集")
        : (allowed ? "允许检索抓取" : "禁止检索抓取");
      const groupLabel = row.matched_agent ? `User-agent: ${row.matched_agent}` : "默认放行";
      const ruleText = row.raw_rule_line
        ? `第 ${row.line_number || "?"} 行 · ${row.raw_rule_line}`
        : "无匹配拦截规则";
      return `<tr>
        <td><code>${esc(row.bot)}</code></td>
        <td><span class="md-badge md-badge--${badgeTone}">${esc(badgeText)}</span></td>
        <td><code>${esc(groupLabel)}</code></td>
        <td><code>${esc(ruleText)}</code></td>
        <td>${esc(row.purpose_label || "")}</td>
      </tr>`;
    }).join("");

    return `<table class="md-table">
      <thead>
        <tr>
          <th>机器人 UA</th>
          <th>当前路径状态</th>
          <th>命中组</th>
          <th>原始规则证据</th>
          <th>职责边界</th>
        </tr>
      </thead>
      <tbody>${rows}</tbody>
    </table>`;
  }

  function renderRobotsModule(audit) {
    const robots = audit?.robots_diagnosis || {};
    const noticeEl = byId("siteAuditRobotsNotice");
    const searchTableEl = byId("siteAuditSearchBotsTable");
    const trainingTableEl = byId("siteAuditTrainingBotsTable");

    if (noticeEl) {
      const sep = robots.separation_notice || "";
      const guide = robots.guidance || "";
      const pathInfo = robots.target_path ? `检测路径：${robots.target_path}。` : "";
      noticeEl.innerHTML = `<strong>搜索爬虫与训练爬虫分层说明：</strong>${esc(pathInfo)} ${esc(guide)} ${esc(sep)}`;
    }
    if (searchTableEl) {
      searchTableEl.innerHTML = renderBotRows(robots.search_bots || [], false);
    }
    if (trainingTableEl) {
      trainingTableEl.innerHTML = renderBotRows(robots.training_bots || [], true);
    }
  }

  function renderJsonLdModule(audit) {
    const jsonLd = audit?.json_ld_diagnosis || {};
    const findingsEl = byId("siteAuditJsonLdFindings");
    const snippetWrap = byId("siteAuditSnippetWrap");
    const snippetNotice = byId("siteAuditSnippetNotice");
    const codeEl = byId("siteAuditJsonLdCode");
    const copyStatusEl = byId("siteAuditCopyJsonLdStatus");

    showStatus(copyStatusEl, "");

    const detectedTypes = Array.isArray(jsonLd.detected_types) && jsonLd.detected_types.length > 0
      ? jsonLd.detected_types.join(", ")
      : "未检出";
    const syntaxErrors = Array.isArray(jsonLd.syntax_errors) ? jsonLd.syntax_errors : [];
    const conflicts = Array.isArray(jsonLd.fact_conflicts) ? jsonLd.fact_conflicts : [];
    const missing = Array.isArray(jsonLd.missing_fields) ? jsonLd.missing_fields : [];

    if (findingsEl) {
      if (jsonLd.status === "skipped_unavailable_html") {
        findingsEl.innerHTML = `<div class="md-note">${esc(jsonLd.skip_reason || "目标页面未返回可解析的 HTML，跳过 JSON-LD 核验。")}</div>`;
      } else {
        const syntaxHtml = syntaxErrors.length === 0
          ? `<p class="sa-hint">未检出 JSON-LD 语法解析错误（共扫描 ${esc(fmtNum(jsonLd.block_count || 0))} 个脚本块，检出类型：${esc(detectedTypes)}）。</p>`
          : `<ul class="sa-finding-list">${syntaxErrors.map((err) => `<li>第 ${esc(err.block_index)} 块语法错误：<strong>${esc(err.error)}</strong> · <code>${esc(err.raw_snippet)}</code></li>`).join("")}</ul>`;

        const conflictHtml = conflicts.length === 0
          ? `<p class="sa-hint">未检出 JSON-LD 字段与页面可见标题 / H1 / 品牌 / URL 的事实冲突。</p>`
          : `<ul class="sa-finding-list">${conflicts.map((item) => `<li><strong>${esc(item.field)}</strong>：${esc(item.message)}（JSON-LD 值：<code>${esc(item.json_ld_value || "")}</code>；可见/项目依据：<code>${esc(item.expected_evidence || "")}</code>）</li>`).join("")}</ul>`;

        const missingHtml = missing.length === 0
          ? `<p class="sa-hint">核心实体推荐字段齐全。</p>`
          : `<ul class="sa-finding-list">${missing.map((item) => `<li><code>${esc(item.field)}</code>：${esc(item.message)}</li>`).join("")}</ul>`;

        findingsEl.innerHTML = `<div class="sa-findings-stack">
          <div class="sa-finding-group">
            <div class="sa-tier-head">
              <h4>语法校验</h4>
              <span class="md-badge md-badge--${syntaxErrors.length ? "danger" : "success"}">${syntaxErrors.length ? `${esc(fmtNum(syntaxErrors.length))} 处语法错误` : "语法有效"}</span>
            </div>
            ${syntaxHtml}
          </div>
          <div class="sa-finding-group">
            <div class="sa-tier-head">
              <h4>与页面可见标题 / 品牌 / URL 事实冲突</h4>
              <span class="md-badge md-badge--${conflicts.length ? "danger" : "success"}">${conflicts.length ? `${esc(fmtNum(conflicts.length))} 项事实冲突` : "0 项冲突"}</span>
            </div>
            ${conflictHtml}
          </div>
          <div class="sa-finding-group">
            <div class="sa-tier-head">
              <h4>字段缺失（不计为虚假事实冲突）</h4>
              <span class="md-badge md-badge--${missing.length ? "warning" : "success"}">${missing.length ? `${esc(fmtNum(missing.length))} 项待补全` : "无缺失"}</span>
            </div>
            ${missingHtml}
          </div>
        </div>`;
      }
    }

    const scriptHtml = String(jsonLd.recommended_script_html || "").trim();
    if (snippetWrap && codeEl) {
      if (!scriptHtml) {
        snippetWrap.hidden = true;
        codeEl.textContent = "";
      } else {
        snippetWrap.hidden = false;
        codeEl.textContent = scriptHtml;
        if (snippetNotice) {
          const reviewNotes = Array.isArray(jsonLd.manual_review_notes) ? jsonLd.manual_review_notes.join(" ") : "";
          snippetNotice.textContent = `${jsonLd.deployment_notice || ""} ${reviewNotes}`.trim();
        }
      }
    }
  }

  function renderLlmsDraftState(audit) {
    const draft = audit?.llms_txt_draft || null;
    const noticeEl = byId("siteAuditLlmsNotice");
    const previewWrap = byId("siteAuditLlmsPreviewWrap");
    const previewCode = byId("siteAuditLlmsPreviewCode");
    const copyBtn = byId("siteAuditCopyLlmsButton");
    const downloadBtn = byId("siteAuditDownloadLlmsButton");
    const entriesInput = byId("siteAuditLlmsEntriesInput");

    if (noticeEl && draft?.experimental_notice) {
      noticeEl.textContent = draft.experimental_notice;
    }

    const markdown = String(draft?.markdown || "").trim();
    if (!markdown) {
      if (previewWrap) previewWrap.hidden = true;
      if (previewCode) previewCode.textContent = "";
      if (copyBtn) copyBtn.hidden = true;
      if (downloadBtn) downloadBtn.hidden = true;
      return;
    }

    if (previewWrap) previewWrap.hidden = false;
    if (previewCode) previewCode.textContent = draft.markdown;
    if (copyBtn) copyBtn.hidden = false;
    if (downloadBtn) downloadBtn.hidden = false;

    if (entriesInput && !String(entriesInput.value || "").trim() && Array.isArray(draft.entries)) {
      entriesInput.value = draft.entries.map((row) => [
        row.url,
        row.title || "",
        row.description || "",
        row.section || "",
      ].filter((part, idx) => idx === 0 || part !== "").join(" | ")).join("\n");
    }
  }

  function renderSelectedAudit(audit) {
    selectedAudit = audit || null;
    const emptyEl = byId("siteAuditEmptyState");
    const resultWrap = byId("siteAuditResultWrap");
    const summaryBar = byId("siteAuditSummaryBar");

    renderHistoryList();

    if (!selectedAudit) {
      if (emptyEl) emptyEl.hidden = false;
      if (resultWrap) resultWrap.hidden = true;
      syncSiteAuditControls();
      return;
    }

    if (emptyEl) emptyEl.hidden = true;
    if (resultWrap) resultWrap.hidden = false;

    if (summaryBar) {
      const meta = verdictMeta(selectedAudit.verdict);
      const displayUrl = selectedAudit.final_url || selectedAudit.requested_url || "";
      summaryBar.innerHTML = `<span class="md-badge md-badge--${meta.tone}">${esc(meta.label)}</span>
        <strong>快照 #${esc(selectedAudit.id)}</strong>
        <span class="sa-history-url">${esc(displayUrl)}</span>
        <span class="sa-history-time">体检于 ${esc(fmtDate(selectedAudit.audited_at))}</span>`;
    }

    renderCrawlModule(selectedAudit);
    renderRobotsModule(selectedAudit);
    renderJsonLdModule(selectedAudit);
    renderLlmsDraftState(selectedAudit);
    syncSiteAuditControls();
  }

  function resetSiteAuditViewForProject(project) {
    const nextProjectId = Number(project?.id || 0);
    const nextScope = currentScope(project);
    const scopeChanged = nextScope !== activeScope || nextProjectId !== activeProjectId;

    if (!scopeChanged) return;

    activeScope = nextScope;
    activeProjectId = nextProjectId;
    listRequestId++;
    detailRequestId++;
    submitBusy = false;
    llmsBusy = false;
    exportBusy = false;
    auditHistory = [];
    selectedAudit = null;

    const urlInput = byId("siteAuditUrlInput");
    const sameAsInput = byId("siteAuditSameAsInput");
    const llmsEntriesInput = byId("siteAuditLlmsEntriesInput");
    const llmsConfirm = byId("siteAuditLlmsConfirmPublic");

    if (urlInput) urlInput.value = String(project?.brand_url || "").trim();
    if (sameAsInput) sameAsInput.value = "";
    if (llmsEntriesInput) llmsEntriesInput.value = "";
    if (llmsConfirm) llmsConfirm.checked = false;

    showStatus(byId("siteAuditMessage"), "");
    showStatus(byId("siteAuditCopyJsonLdStatus"), "");
    showStatus(byId("siteAuditLlmsMessage"), "");
    renderSelectedAudit(null);
  }

  async function loadProjectSiteAudits(projectOverride = undefined) {
    const project = projectOverride !== undefined ? projectOverride : state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) {
      resetSiteAuditViewForProject(null);
      return false;
    }

    resetSiteAuditViewForProject(project);
    const scope = currentScope(project);
    const reqId = ++listRequestId;

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/site-audits`);
      if (reqId !== listRequestId || scope !== currentScope()) {
        return false;
      }
      auditHistory = Array.isArray(response?.data) ? response.data : [];
      const latest = response?.latest || null;
      renderSelectedAudit(latest);
      return true;
    } catch (error) {
      if (reqId !== listRequestId || scope !== currentScope()) {
        return false;
      }
      auditHistory = [];
      renderSelectedAudit(null);
      showStatus(byId("siteAuditMessage"), errorText(error, "读取历史站点体检记录失败。"), "danger");
      return false;
    }
  }

  async function selectSiteAuditSnapshot(auditId) {
    const projectId = Number(state.selectedProject?.id || 0);
    const numericId = Number(auditId || 0);
    if (!projectId || !numericId) return false;

    const scope = currentScope();
    const reqId = ++detailRequestId;
    showStatus(byId("siteAuditMessage"), `正在加载体检快照 #${numericId}…`);

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/site-audits/${encodeURIComponent(numericId)}`);
      if (reqId !== detailRequestId || scope !== currentScope()) {
        return false;
      }
      showStatus(byId("siteAuditMessage"), "");
      showStatus(byId("siteAuditLlmsMessage"), "");
      const llmsEntries = byId("siteAuditLlmsEntriesInput");
      if (llmsEntries) llmsEntries.value = "";
      renderSelectedAudit(response?.data || null);
      return true;
    } catch (error) {
      if (reqId !== detailRequestId || scope !== currentScope()) {
        return false;
      }
      showStatus(byId("siteAuditMessage"), errorText(error, "读取体检快照详情失败。"), "danger");
      return false;
    }
  }

  async function submitSiteAuditForm(event) {
    event?.preventDefault?.();
    if (submitBusy) return false;

    const project = state.selectedProject;
    const projectId = Number(project?.id || 0);
    if (!projectId) {
      showStatus(byId("siteAuditMessage"), "请先选择一个项目后再执行官网技术体检。", "warning");
      return false;
    }

    const urlInput = byId("siteAuditUrlInput");
    const sameAsInput = byId("siteAuditSameAsInput");
    const targetUrl = String(urlInput?.value || project?.brand_url || "").trim();
    if (!targetUrl) {
      showStatus(byId("siteAuditMessage"), "请输入客户官网的公开页面 URL。", "warning");
      urlInput?.focus?.();
      return false;
    }

    const sameAsUrls = parseLines(sameAsInput?.value || "");
    const scope = currentScope(project);
    const reqId = ++detailRequestId;

    submitBusy = true;
    syncSiteAuditControls();
    showStatus(byId("siteAuditMessage"), "正在通过安全出站链路只读抓取目标页面、同源 robots.txt 与 sitemap…");

    try {
      const response = await api(`/api/v1/projects/${encodeURIComponent(projectId)}/site-audits`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          url: targetUrl,
          official_same_as_urls: sameAsUrls,
        }),
      });
      if (scope !== currentScope() || reqId !== detailRequestId) {
        return false;
      }
      submitBusy = false;
      const created = response?.data || null;
      if (created) {
        auditHistory = [created, ...auditHistory.filter((item) => Number(item.id) !== Number(created.id))];
        const llmsEntries = byId("siteAuditLlmsEntriesInput");
        if (llmsEntries) llmsEntries.value = "";
        showStatus(byId("siteAuditLlmsMessage"), "");
        renderSelectedAudit(created);
      }
      showStatus(byId("siteAuditMessage"), response?.message || "已完成客户官网只读技术体检。", "success");
      syncSiteAuditControls();
      return true;
    } catch (error) {
      if (scope !== currentScope() || reqId !== detailRequestId) {
        return false;
      }
      submitBusy = false;
      showStatus(byId("siteAuditMessage"), errorText(error, "官网技术体检未通过安全或连通校验。"), "danger");
      syncSiteAuditControls();
      return false;
    } finally {
      if (scope === currentScope() && submitBusy) {
        submitBusy = false;
        syncSiteAuditControls();
      }
    }
  }

  function fillAuditedPublicUrlIntoLlmsInput() {
    if (!selectedAudit) return false;
    const publicUrl = String(selectedAudit.final_url || selectedAudit.requested_url || "").trim();
    if (!publicUrl) return false;

    const crawl = selectedAudit.crawl_facts || {};
    const title = String(crawl.title || "官网公开页").replace(/\|/g, " ").trim();
    const desc = String(crawl.meta_description || "").replace(/\|/g, " ").trim();
    const line = [publicUrl, title, desc, "核心公开页面"].filter((v, idx) => idx < 2 || v !== "").join(" | ");

    const input = byId("siteAuditLlmsEntriesInput");
    if (!input) return false;
    const existing = parseLines(input.value);
    if (!existing.some((row) => row.split("|")[0]?.trim() === publicUrl)) {
      input.value = [...existing, line].join("\n");
    }
    showStatus(byId("siteAuditLlmsMessage"), "已填入本次体检的公开 URL；请核对并勾选公开确认后生成预览。");
    return true;
  }

  async function submitSiteAuditLlmsForm(event) {
    event?.preventDefault?.();
    if (llmsBusy) return false;

    const projectId = Number(state.selectedProject?.id || 0);
    const auditId = Number(selectedAudit?.id || 0);
    if (!projectId || !auditId) {
      showStatus(byId("siteAuditLlmsMessage"), "请先完成或选择一次站点体检快照。", "warning");
      return false;
    }

    const entries = parseLlmsEntries(byId("siteAuditLlmsEntriesInput")?.value || "");
    const confirmedPublic = Boolean(byId("siteAuditLlmsConfirmPublic")?.checked);

    if (entries.length === 0) {
      showStatus(byId("siteAuditLlmsMessage"), "请至少填写 1 条已公开的关键页面 URL。", "warning");
      return false;
    }
    if (!confirmedPublic) {
      showStatus(byId("siteAuditLlmsMessage"), "请先勾选确认以上链接均为已公开可访问页面（不含私有知识库内容）。", "warning");
      return false;
    }

    const scope = currentScope();
    llmsBusy = true;
    syncSiteAuditControls();
    showStatus(byId("siteAuditLlmsMessage"), "正在校验公开地址并生成 llms.txt 可选实验草案…");

    try {
      const response = await api(
        `/api/v1/projects/${encodeURIComponent(projectId)}/site-audits/${encodeURIComponent(auditId)}/llms-txt`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            confirmed_public: true,
            entries,
          }),
        },
      );
      if (scope !== currentScope() || Number(selectedAudit?.id) !== auditId) {
        return false;
      }
      llmsBusy = false;
      const draft = response?.data || null;
      selectedAudit = { ...selectedAudit, llms_txt_draft: draft, has_llms_txt_draft: true };
      auditHistory = auditHistory.map((row) => (
        Number(row.id) === auditId ? { ...row, has_llms_txt_draft: true } : row
      ));
      renderLlmsDraftState(selectedAudit);
      showStatus(byId("siteAuditLlmsMessage"), response?.message || "已生成 llms.txt 预览。", "success");
      syncSiteAuditControls();
      return true;
    } catch (error) {
      if (scope !== currentScope() || Number(selectedAudit?.id) !== auditId) {
        return false;
      }
      llmsBusy = false;
      showStatus(byId("siteAuditLlmsMessage"), errorText(error, "生成 llms.txt 草案失败。"), "danger");
      syncSiteAuditControls();
      return false;
    } finally {
      if (scope === currentScope() && llmsBusy) {
        llmsBusy = false;
        syncSiteAuditControls();
      }
    }
  }

  async function downloadAuditExport(format, filenameFallback) {
    if (exportBusy) return false;
    const projectId = Number(state.selectedProject?.id || 0);
    const auditId = Number(selectedAudit?.id || 0);
    if (!projectId || !auditId) return false;

    // 对于页面已持有的纯文本修复片段与 llms.txt，若环境具备 downloadText 且非报告全文，也可走鉴权下载以保证与服务端一致
    const scope = currentScope();
    const url = `/api/v1/projects/${encodeURIComponent(projectId)}/site-audits/${encodeURIComponent(auditId)}/export/${encodeURIComponent(format)}`;
    const statusTarget = format === "llms"
      ? byId("siteAuditLlmsMessage")
      : (format === "jsonld" ? byId("siteAuditCopyJsonLdStatus") : byId("siteAuditMessage"));

    exportBusy = true;
    syncSiteAuditControls();

    try {
      if (typeof fetch === "function") {
        const headers = typeof GEO.authHeaders === "function" ? GEO.authHeaders() : {};
        const response = await fetch(url, { method: "GET", headers, credentials: "same-origin" });
        if (scope !== currentScope() || Number(selectedAudit?.id) !== auditId) {
          return false;
        }
        if (!response.ok) {
          let message = `导出失败（HTTP ${response.status}）`;
          try {
            const errJson = await response.json();
            if (errJson?.message) message = errJson.message;
          } catch {
            // ignore non-json body
          }
          throw new Error(message);
        }
        const disposition = response.headers?.get?.("Content-Disposition") || "";
        const match = disposition.match(/filename="([^"]+)"/i);
        const filename = match?.[1] || filenameFallback;
        const blob = await response.blob();
        if (scope !== currentScope() || Number(selectedAudit?.id) !== auditId) {
          return false;
        }
        if (typeof GEO.downloadBlob === "function") {
          GEO.downloadBlob(blob, filename);
        } else if (typeof GEO.downloadText === "function") {
          GEO.downloadText(await blob.text(), filename, blob.type || "text/plain;charset=utf-8");
        }
        showStatus(statusTarget, `已导出 ${filename}。`, "success");
        return true;
      }

      if (format === "jsonld" && selectedAudit?.json_ld_diagnosis?.recommended_script_html && typeof GEO.downloadText === "function") {
        GEO.downloadText(`${selectedAudit.json_ld_diagnosis.recommended_script_html}\n`, filenameFallback, "application/ld+json;charset=utf-8");
        showStatus(statusTarget, `已导出 ${filenameFallback}。`, "success");
        return true;
      }
      if (format === "llms" && selectedAudit?.llms_txt_draft?.markdown && typeof GEO.downloadText === "function") {
        GEO.downloadText(selectedAudit.llms_txt_draft.markdown, "llms.txt", "text/markdown;charset=utf-8");
        showStatus(statusTarget, "已导出 llms.txt。", "success");
        return true;
      }
      showStatus(statusTarget, "当前环境不支持文件下载。", "warning");
      return false;
    } catch (error) {
      if (scope === currentScope()) {
        showStatus(statusTarget, errorText(error, "导出文件失败。"), "danger");
      }
      return false;
    } finally {
      if (scope === currentScope()) {
        exportBusy = false;
        syncSiteAuditControls();
      } else {
        exportBusy = false;
      }
    }
  }

  function bindSiteAuditControls() {
    const section = byId("projectSiteAuditSection");
    if (!section || section.dataset?.siteAuditBound === "1") return;
    if (section.dataset) section.dataset.siteAuditBound = "1";

    byId("siteAuditForm")?.addEventListener("submit", submitSiteAuditForm);
    byId("siteAuditReloadButton")?.addEventListener("click", () => { void loadProjectSiteAudits(); });
    byId("siteAuditHistoryList")?.addEventListener("click", (event) => {
      const btn = event.target?.closest?.("[data-site-audit-select]");
      if (btn) {
        void selectSiteAuditSnapshot(btn.dataset.siteAuditSelect);
      }
    });

    byId("siteAuditExportMdButton")?.addEventListener("click", () => {
      void downloadAuditExport("markdown", `site-audit-${selectedAudit?.id || "report"}.md`);
    });
    byId("siteAuditExportJsonButton")?.addEventListener("click", () => {
      void downloadAuditExport("json", `site-audit-${selectedAudit?.id || "snapshot"}.json`);
    });

    byId("siteAuditCopyJsonLdButton")?.addEventListener("click", () => {
      const code = selectedAudit?.json_ld_diagnosis?.recommended_script_html || "";
      void copyTextSafely(code, byId("siteAuditCopyJsonLdStatus"), "已复制 JSON-LD 修复代码片段，请交由网站管理员核对后部署。");
    });
    byId("siteAuditDownloadJsonLdButton")?.addEventListener("click", () => {
      void downloadAuditExport("jsonld", `schema-${selectedAudit?.id || "snippet"}.jsonld.html`);
    });

    byId("siteAuditFillAuditedUrlButton")?.addEventListener("click", fillAuditedPublicUrlIntoLlmsInput);
    byId("siteAuditLlmsForm")?.addEventListener("submit", submitSiteAuditLlmsForm);
    byId("siteAuditCopyLlmsButton")?.addEventListener("click", () => {
      const md = selectedAudit?.llms_txt_draft?.markdown || "";
      void copyTextSafely(md, byId("siteAuditLlmsMessage"), "已复制 llms.txt 实验草案。");
    });
    byId("siteAuditDownloadLlmsButton")?.addEventListener("click", () => {
      void downloadAuditExport("llms", "llms.txt");
    });
  }

  const baseRenderProjectHome = GEO.renderProjectHome;
  if (typeof baseRenderProjectHome === "function") {
    GEO.renderProjectHome = function wrappedSiteAuditProjectHome(project) {
      const result = baseRenderProjectHome.apply(this, arguments);
      void loadProjectSiteAudits(project);
      return result;
    };
  }

  bindSiteAuditControls();
  if (state.selectedProject?.id) {
    void loadProjectSiteAudits(state.selectedProject);
  } else {
    syncSiteAuditControls();
  }

  Object.assign(GEO, {
    loadProjectSiteAudits,
    selectSiteAuditSnapshot,
    submitSiteAuditForm,
    submitSiteAuditLlmsForm,
    fillAuditedPublicUrlIntoLlmsInput,
    downloadSiteAuditExport: downloadAuditExport,
    renderSelectedSiteAudit: renderSelectedAudit,
    bindSiteAuditControls,
  });
})();
