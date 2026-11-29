/* 向量模型更换与影子重建：预览受影响材料/批次、显式确认触发、进度轮询、重试/取消与迟到响应工作区隔离。依赖 window.GEO。 */
(() => {
  const GEO = window.GEO;
  if (!GEO) return;
  const {
    state, elements, api, formatNumber, setMessage, validationMessage,
    confirmWorkspaceAction, tenantSubdomain, loadAiKeys, modelConfigurationPayload,
  } = GEO;

  const byId = (id) => document.getElementById(id);
  const REINDEX_POLL_INTERVAL_MS = 2500;
  const REINDEX_POLL_MAX_MS = 30 * 60 * 1000;

  let statusRequestId = 0;
  let previewRequestId = 0;
  let activePreview = null;
  let activePreviewScope = null;
  let activeDraftSignature = null;
  let previewBusy = false;
  let actionBusy = false;
  let pollTimer = null;
  let pollStartedAt = 0;
  let pollScope = null;
  let lastObservedStatus = null;
  let previousFocus = null;

  function embeddingReindexScope() {
    return JSON.stringify([
      state.session?.tenant?.id ?? null,
      state.session?.tenant?.subdomain || tenantSubdomain?.() || null,
      state.session?.user?.id ?? null,
    ]);
  }

  function embeddingForm() {
    return elements?.aikeyList?.querySelector?.('[data-model-slot="embedding"]')
      || document.querySelector?.('form[data-model-slot="embedding"]')
      || null;
  }

  function buildEmbeddingPayload(form) {
    if (!form) return null;
    if (typeof modelConfigurationPayload === "function") {
      return modelConfigurationPayload(form);
    }
    const fields = form.elements || {};
    return {
      slot: "embedding",
      label: String(fields.label?.value || "").trim(),
      provider: String(fields.provider?.value || ""),
      base_url: String(fields.base_url?.value || "").trim(),
      model: String(fields.model?.value || "").trim(),
      api_key: String(fields.api_key?.value || "").trim(),
      json_mode: Boolean(fields.json_mode?.checked),
      verification_token: form.dataset?.verificationToken || null,
    };
  }

  function embeddingDraftSignature(form) {
    const payload = buildEmbeddingPayload(form);
    if (!payload) return "";
    return JSON.stringify([
      payload.provider,
      payload.base_url,
      payload.model,
      payload.api_key,
      payload.label,
      payload.json_mode,
      payload.verification_token,
    ]);
  }

  function isDialogOpen(dialog) {
    return Boolean(dialog && (dialog.open === true || dialog.hasAttribute?.("open")));
  }

  function openDialog(dialog) {
    if (!dialog) return;
    dialog.hidden = false;
    if (typeof dialog.showModal === "function") {
      if (!dialog.open) dialog.showModal();
    } else {
      dialog.open = true;
      dialog.setAttribute?.("open", "");
    }
  }

  function closeEmbeddingReindexDialog() {
    if (actionBusy) return;
    const dialog = byId("embeddingReindexDialog");
    previewRequestId++;
    previewBusy = false;
    activePreview = null;
    activePreviewScope = null;
    activeDraftSignature = null;
    if (dialog && isDialogOpen(dialog)) {
      if (typeof dialog.close === "function") {
        dialog.close();
      } else {
        dialog.open = false;
        dialog.removeAttribute?.("open");
      }
    }
    if (previousFocus?.isConnected && typeof previousFocus.focus === "function") {
      previousFocus.focus();
    }
    previousFocus = null;
    syncReindexControls();
  }

  function isPreviewValidForSubmit() {
    const form = embeddingForm();
    return Boolean(
      activePreview?.confirmation_token
      && activePreviewScope === embeddingReindexScope()
      && form
      && activeDraftSignature === embeddingDraftSignature(form)
    );
  }

  function syncReindexControls() {
    const openBtn = byId("embeddingReindexOpenButton");
    const submitBtn = byId("embeddingReindexDialogSubmit");
    const cancelDialogBtn = byId("embeddingReindexDialogCancel");
    const retryBtn = byId("embeddingReindexRetryButton");
    const cancelRunBtn = byId("embeddingReindexCancelButton");
    const refreshBtn = byId("embeddingReindexRefreshButton");

    if (openBtn) openBtn.disabled = previewBusy || actionBusy;
    if (submitBtn) submitBtn.disabled = previewBusy || actionBusy || !isPreviewValidForSubmit();
    if (cancelDialogBtn) cancelDialogBtn.disabled = actionBusy;
    if (retryBtn) retryBtn.disabled = actionBusy;
    if (cancelRunBtn) cancelRunBtn.disabled = actionBusy;
    if (refreshBtn) refreshBtn.disabled = actionBusy;
  }

  function invalidatePreviewOnDraftChange() {
    const dialog = byId("embeddingReindexDialog");
    const form = embeddingForm();
    if (!activePreview && !previewBusy) return;
    if (form && activeDraftSignature && embeddingDraftSignature(form) === activeDraftSignature) return;
    previewRequestId++;
    previewBusy = false;
    activePreview = null;
    activeDraftSignature = null;
    if (isDialogOpen(dialog)) {
      setMessage(byId("embeddingReindexDialogMessage"), "模型表单内容已修改，请关闭后重新预览受影响材料。", "warning");
    }
    syncReindexControls();
  }

  function formatPreviewSummary(preview) {
    const wsName = preview.workspace?.name || preview.workspace?.subdomain || "当前工作区";
    const cur = preview.current_model || {};
    const tgt = preview.target_model || {};
    const counts = preview.counts || {};
    const curLabel = cur.provider ? `${cur.provider_name || cur.provider} / ${cur.model}（第 ${cur.generation || 1} 代）` : `${cur.model || "未配置"}（第 ${cur.generation || 1} 代）`;
    const tgtLabel = `${tgt.provider_name || tgt.provider} / ${tgt.model}（${tgt.key_preview || "••••"}）`;
    const docsCount = Number(counts.documents_count || 0);
    const archivedCount = Number(counts.archived_documents_count || 0);
    const failedSkipped = Number(counts.failed_documents_skipped_count || 0);
    const chunksCount = Number(counts.chunks_count || 0);
    const batchesCount = Number(counts.estimated_batches || 0);
    const batchSize = Number(counts.batch_size || 10);
    const estTokens = Number(counts.estimated_tokens || 0);

    const lines = [
      `工作区：${wsName} · 当前模型：${curLabel}`,
      `目标模型：${tgtLabel} · 地址：${tgt.base_url || "-"}`,
      `受影响范围：${formatNumber(counts.projects_count || 0)} 个项目 · ${formatNumber(counts.knowledge_bases_count || 0)} 个知识库 · ${formatNumber(docsCount)} 篇已就绪文档${archivedCount > 0 ? `（含已归档 ${formatNumber(archivedCount)} 篇）` : ""}`,
      `重建规模：共 ${formatNumber(chunksCount)} 条切片 · 每批最多 ${formatNumber(batchSize)} 条 · 预估发起 ${formatNumber(batchesCount)} 批向量化请求（预估约 ${formatNumber(estTokens)} tokens）`,
    ];
    if (failedSkipped > 0) {
      lines.push(`提示：另有 ${formatNumber(failedSkipped)} 篇历史入库失败材料不含可用索引，将跳过且不计费。`);
    }
    if (docsCount === 0 || batchesCount === 0) {
      lines.push("当前工作区暂无已就绪知识切片，确认后将直接原子切换向量模型配置（0 次向量化调用）。");
    }
    return lines.join("\n");
  }

  function formatRunStatusText(run, activeGen = 1) {
    if (!run) return "";
    const targetName = `${run.target_provider_name || run.target_provider} / ${run.target_model}`;
    const fromName = run.from_model ? `${run.from_model}（第 ${run.from_generation} 代）` : `第 ${run.from_generation} 代`;
    const progress = `已完成 ${formatNumber(run.completed_chunks || 0)} / ${formatNumber(run.total_chunks || 0)} 条切片 · ${formatNumber(run.completed_batches || 0)} / ${formatNumber(run.total_batches || 0)} 批 · ${formatNumber(run.completed_documents || 0)} / ${formatNumber(run.total_documents || 0)} 篇文档`;

    if (run.status === "pending" || run.status === "running") {
      return `影子重建进行中：${fromName} → ${targetName}（目标第 ${run.target_generation} 代）。${progress}。全部完成前，在线检索继续使用原模型与第 ${activeGen} 代向量。`;
    }
    if (run.status === "paused_unknown") {
      return `重建已暂停（待核对）：目标 ${targetName}。${progress}。当前活跃检索仍保持 ${fromName}，系统不会自动重发未知请求。`;
    }
    if (run.status === "failed") {
      return `重建未完成：目标 ${targetName}。${progress}。当前活跃检索仍保持 ${fromName}，可重试未完成批次或取消重建。`;
    }
    if (run.status === "completed") {
      return `已完成原子切换：当前活跃第 ${run.target_generation} 代（${targetName}），共保留并更新 ${formatNumber(run.completed_documents || 0)} 篇材料、${formatNumber(run.completed_chunks || 0)} 条切片。`;
    }
    if (run.status === "cancelled") {
      return `上次向 ${targetName} 的向量索引重建已取消；当前继续使用第 ${activeGen} 代向量配置。`;
    }
    return "";
  }

  function renderEmbeddingReindexStatus(publicState) {
    state.embeddingReindex = publicState || null;
    const box = byId("embeddingReindexStatusBox");
    const titleEl = byId("embeddingReindexStatusTitle");
    const summaryEl = byId("embeddingReindexStatusSummary");
    const errorEl = byId("embeddingReindexStatusError");
    const actionsEl = byId("embeddingReindexStatusActions");
    const retryBtn = byId("embeddingReindexRetryButton");
    const cancelBtn = byId("embeddingReindexCancelButton");

    const run = publicState?.run || null;
    const activeGen = Number(publicState?.active_generation || 1);

    if (box) {
      if (!run) {
        box.hidden = true;
      } else {
        box.hidden = false;
        if (titleEl) {
          titleEl.textContent = run.status === "completed"
            ? "向量索引代际状态（已切换）"
            : run.status === "paused_unknown"
              ? "向量索引重建已暂停（结果未知待核对）"
              : run.status === "failed"
                ? "向量索引重建未完成"
                : run.status === "cancelled"
                  ? "向量索引重建状态（已取消）"
                  : "向量索引正在后台影子重建";
        }
        if (summaryEl) {
          summaryEl.textContent = formatRunStatusText(run, activeGen);
        }
        if (errorEl) {
          const showErr = Boolean(run.error_message && run.status !== "completed" && run.status !== "cancelled");
          errorEl.hidden = !showErr;
          setMessage(errorEl, showErr ? run.error_message : "", run.status === "paused_unknown" ? "warning" : "danger");
        }
        const hasUnfinished = ["pending", "running", "paused_unknown", "failed"].includes(run.status);
        if (actionsEl) actionsEl.hidden = !hasUnfinished;
        if (retryBtn) {
          retryBtn.hidden = !run.can_retry;
          retryBtn.dataset.runId = String(run.id || "");
        }
        if (cancelBtn) {
          cancelBtn.hidden = !run.can_cancel;
          cancelBtn.dataset.runId = String(run.id || "");
        }
      }
    }

    renderKnowledgeEmbeddingReindexBanner(run, activeGen);
    syncReindexControls();
  }

  function renderKnowledgeEmbeddingReindexBanner(runOverride = undefined, activeGenOverride = undefined) {
    const banner = byId("kbEmbeddingReindexBanner");
    const textEl = byId("kbEmbeddingReindexText");
    if (!banner || !textEl) return;

    const summary = runOverride !== undefined
      ? runOverride
      : (state.embeddingReindex?.run || state.knowledgeModelStatus?.embedding_reindex || null);

    if (!summary || !["pending", "running", "paused_unknown", "failed"].includes(summary.status)) {
      banner.hidden = true;
      textEl.textContent = "";
      return;
    }

    const activeGen = Number(activeGenOverride || summary.from_generation || 1);
    banner.hidden = false;
    textEl.textContent = formatRunStatusText(summary, activeGen)
      + (summary.error_message ? ` 原因：${summary.error_message}` : "");
  }

  function stopEmbeddingReindexPolling() {
    if (pollTimer !== null) {
      window.clearInterval(pollTimer);
      pollTimer = null;
    }
    pollScope = null;
    pollStartedAt = 0;
  }

  function startEmbeddingReindexPolling() {
    stopEmbeddingReindexPolling();
    pollScope = embeddingReindexScope();
    pollStartedAt = Date.now();
    let inFlight = false;

    pollTimer = window.setInterval(async () => {
      if (pollScope !== embeddingReindexScope()) {
        stopEmbeddingReindexPolling();
        return;
      }
      if (Date.now() - pollStartedAt > REINDEX_POLL_MAX_MS) {
        stopEmbeddingReindexPolling();
        return;
      }
      if (inFlight || actionBusy) return;
      inFlight = true;
      try {
        await loadEmbeddingReindexStatus({ fromPoll: true });
      } finally {
        inFlight = false;
      }
    }, REINDEX_POLL_INTERVAL_MS);
  }

  async function loadEmbeddingReindexStatus({ fromPoll = false } = {}) {
    const scope = embeddingReindexScope();
    const reqId = ++statusRequestId;
    try {
      const response = await api("/api/v1/ai-keys/embedding-reindex");
      if (reqId !== statusRequestId || scope !== embeddingReindexScope()) {
        return false;
      }
      const publicState = response?.data || null;
      const nextStatus = publicState?.run?.status || null;
      const transitionedToCompleted = (lastObservedStatus === "pending" || lastObservedStatus === "running")
        && nextStatus === "completed";
      lastObservedStatus = nextStatus;

      renderEmbeddingReindexStatus(publicState);

      if (nextStatus === "pending" || nextStatus === "running") {
        if (pollTimer === null) startEmbeddingReindexPolling();
      } else {
        stopEmbeddingReindexPolling();
      }

      if (transitionedToCompleted && fromPoll && typeof loadAiKeys === "function") {
        await loadAiKeys("embedding");
      }
      return true;
    } catch (error) {
      if (reqId !== statusRequestId || scope !== embeddingReindexScope()) {
        return false;
      }
      if (error?.status === 403) {
        stopEmbeddingReindexPolling();
        return true;
      }
      if (!fromPoll) {
        const box = byId("embeddingReindexStatusBox");
        if (box && !box.hidden) {
          const errorEl = byId("embeddingReindexStatusError");
          if (errorEl) {
            errorEl.hidden = false;
            setMessage(errorEl, validationMessage(error) || "读取向量重建状态失败。", "danger");
          }
        }
      }
      return false;
    }
  }

  async function openEmbeddingReindexPreview() {
    if (previewBusy || actionBusy) return false;
    const form = embeddingForm();
    const dialog = byId("embeddingReindexDialog");
    if (!form || !dialog) return false;
    if (typeof form.reportValidity === "function" && !form.reportValidity()) {
      return false;
    }

    previousFocus = document.activeElement || null;
    const scope = embeddingReindexScope();
    const draftSig = embeddingDraftSignature(form);
    const payload = buildEmbeddingPayload(form);
    const reqId = ++previewRequestId;

    previewBusy = true;
    activePreview = null;
    activePreviewScope = scope;
    activeDraftSignature = draftSig;

    const summaryEl = byId("embeddingReindexDialogSummary");
    const msgEl = byId("embeddingReindexDialogMessage");
    const submitBtn = byId("embeddingReindexDialogSubmit");
    if (summaryEl) summaryEl.textContent = "正在校验目标模型并统计当前工作区受影响材料与切片…";
    if (submitBtn) submitBtn.textContent = "确认重建并切换";
    setMessage(msgEl, "");
    syncReindexControls();

    openDialog(dialog);
    byId("embeddingReindexDialogCancel")?.focus?.();

    try {
      const response = await api("/api/v1/ai-keys/embedding-reindex/preview", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      previewBusy = false;
      if (reqId !== previewRequestId
        || scope !== embeddingReindexScope()
        || draftSig !== embeddingDraftSignature(form)
        || !isDialogOpen(dialog)) {
        syncReindexControls();
        return false;
      }

      const preview = response?.data || null;
      if (!preview?.confirmation_token) {
        throw new Error("未收到有效的向量重建预览确认凭证，请重试。");
      }

      activePreview = preview;
      activePreviewScope = scope;
      activeDraftSignature = draftSig;
      if (summaryEl) summaryEl.textContent = formatPreviewSummary(preview);
      syncReindexControls();
      submitBtn?.focus?.();
      return true;
    } catch (error) {
      previewBusy = false;
      if (reqId !== previewRequestId || scope !== embeddingReindexScope() || !isDialogOpen(dialog)) {
        syncReindexControls();
        return false;
      }
      if (summaryEl) summaryEl.textContent = "无法启动向量模型切换预览。";
      setMessage(msgEl, validationMessage(error) || "读取重建预览失败，请检查模型配置后重试。", "danger");
      syncReindexControls();
      return false;
    }
  }

  async function submitEmbeddingReindexConfirm(event) {
    event?.preventDefault?.();
    if (actionBusy || previewBusy) return false;

    const form = embeddingForm();
    const dialog = byId("embeddingReindexDialog");
    const msgEl = byId("embeddingReindexDialogMessage");
    const submitBtn = byId("embeddingReindexDialogSubmit");

    if (!form || !activePreview || !isPreviewValidForSubmit()) {
      setMessage(msgEl, "工作区或表单配置已变化，请关闭后重新预览受影响材料。", "danger");
      syncReindexControls();
      return false;
    }

    const scope = activePreviewScope;
    const payload = {
      ...buildEmbeddingPayload(form),
      confirmation_token: activePreview.confirmation_token,
      confirmed: true,
    };

    actionBusy = true;
    if (submitBtn) submitBtn.textContent = "正在启动重建…";
    syncReindexControls();
    setMessage(msgEl, "正在登记过渡代际并启动后台影子重建…");

    try {
      const response = await api("/api/v1/ai-keys/embedding-reindex", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      actionBusy = false;
      if (scope !== embeddingReindexScope()) {
        syncReindexControls();
        return false;
      }

      const run = response?.data || null;
      lastObservedStatus = run?.status || null;
      closeEmbeddingReindexDialog();
      if (form.elements?.api_key) form.elements.api_key.value = "";

      const formMsg = form.querySelector?.("[data-model-message]");
      setMessage(formMsg, response?.message || "已启动向量索引影子重建。", "success");

      renderEmbeddingReindexStatus({
        active_generation: run?.status === "completed" ? run.target_generation : (run?.from_generation || 1),
        has_materials: true,
        run,
      });

      if (run?.status === "completed") {
        stopEmbeddingReindexPolling();
        if (typeof loadAiKeys === "function") await loadAiKeys("embedding");
      } else if (run?.status === "pending" || run?.status === "running") {
        startEmbeddingReindexPolling();
      }
      return true;
    } catch (error) {
      actionBusy = false;
      if (scope !== embeddingReindexScope()) {
        syncReindexControls();
        return false;
      }
      if (submitBtn) submitBtn.textContent = "确认重建并切换";
      setMessage(msgEl, validationMessage(error) || "启动向量索引重建失败，请稍后重试。", "danger");
      syncReindexControls();
      return false;
    } finally {
      if (actionBusy) {
        actionBusy = false;
        syncReindexControls();
      }
    }
  }

  async function retryEmbeddingReindex() {
    if (actionBusy || previewBusy) return false;
    const run = state.embeddingReindex?.run;
    const runId = Number(byId("embeddingReindexRetryButton")?.dataset?.runId || run?.id || 0);
    if (!runId) return false;

    const scope = embeddingReindexScope();
    const errorEl = byId("embeddingReindexStatusError");
    actionBusy = true;
    syncReindexControls();
    if (errorEl) {
      errorEl.hidden = false;
      setMessage(errorEl, "正在继续执行未完成的向量重建批次…");
    }

    try {
      const response = await api(`/api/v1/ai-keys/embedding-reindex/${runId}/retry`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
      });
      actionBusy = false;
      if (scope !== embeddingReindexScope()) {
        syncReindexControls();
        return false;
      }
      const updated = response?.data || null;
      lastObservedStatus = updated?.status || null;
      renderEmbeddingReindexStatus({
        ...(state.embeddingReindex || {}),
        active_generation: updated?.status === "completed" ? updated.target_generation : (updated?.from_generation || 1),
        run: updated,
      });
      if (updated?.status === "completed" && typeof loadAiKeys === "function") {
        await loadAiKeys("embedding");
      } else if (updated?.status === "pending" || updated?.status === "running") {
        startEmbeddingReindexPolling();
      }
      return true;
    } catch (error) {
      actionBusy = false;
      if (scope !== embeddingReindexScope()) {
        syncReindexControls();
        return false;
      }
      if (errorEl) {
        errorEl.hidden = false;
        setMessage(errorEl, validationMessage(error) || "重试向量索引重建失败。", "danger");
      }
      syncReindexControls();
      void loadEmbeddingReindexStatus();
      return false;
    } finally {
      if (actionBusy) {
        actionBusy = false;
        syncReindexControls();
      }
    }
  }

  async function cancelEmbeddingReindex() {
    if (actionBusy || previewBusy) return false;
    const run = state.embeddingReindex?.run;
    const runId = Number(byId("embeddingReindexCancelButton")?.dataset?.runId || run?.id || 0);
    if (!runId) return false;

    const scope = embeddingReindexScope();
    if (typeof confirmWorkspaceAction === "function") {
      const confirmed = await confirmWorkspaceAction("确定取消本次向量模型切换并清理过渡代际向量吗？原模型配置与已有材料将保持不变。");
      if (!confirmed || scope !== embeddingReindexScope()) return false;
    }

    const errorEl = byId("embeddingReindexStatusError");
    actionBusy = true;
    syncReindexControls();

    try {
      const response = await api(`/api/v1/ai-keys/embedding-reindex/${runId}/cancel`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
      });
      actionBusy = false;
      if (scope !== embeddingReindexScope()) {
        syncReindexControls();
        return false;
      }
      stopEmbeddingReindexPolling();
      const cancelled = response?.data || null;
      lastObservedStatus = cancelled?.status || null;
      renderEmbeddingReindexStatus({
        ...(state.embeddingReindex || {}),
        run: cancelled,
      });
      return true;
    } catch (error) {
      actionBusy = false;
      if (scope !== embeddingReindexScope()) {
        syncReindexControls();
        return false;
      }
      if (errorEl) {
        errorEl.hidden = false;
        setMessage(errorEl, validationMessage(error) || "取消向量索引重建失败。", "danger");
      }
      syncReindexControls();
      return false;
    } finally {
      if (actionBusy) {
        actionBusy = false;
        syncReindexControls();
      }
    }
  }

  function openEmbeddingSettingsFromKnowledge() {
    GEO.openWorkspaceView?.("aikeys");
    const details = document.querySelector?.('details[data-optional-slot="embedding"]');
    if (details) details.open = true;
  }

  function onWorkspaceNavigate() {
    if (!actionBusy) closeEmbeddingReindexDialog();
    const hash = String(window.location?.hash || "");
    if (!hash.startsWith("#aikeys")) {
      stopEmbeddingReindexPolling();
    }
  }

  function bindEmbeddingReindexControls() {
    const dialog = byId("embeddingReindexDialog");
    if (dialog && dialog.dataset?.reindexBound !== "1") {
      if (dialog.dataset) dialog.dataset.reindexBound = "1";
      byId("embeddingReindexOpenButton")?.addEventListener("click", openEmbeddingReindexPreview);
      byId("embeddingReindexDialogCancel")?.addEventListener("click", closeEmbeddingReindexDialog);
      dialog.addEventListener?.("cancel", (event) => {
        event?.preventDefault?.();
        closeEmbeddingReindexDialog();
      });
      byId("embeddingReindexConfirmForm")?.addEventListener("submit", submitEmbeddingReindexConfirm);
      byId("embeddingReindexRetryButton")?.addEventListener("click", retryEmbeddingReindex);
      byId("embeddingReindexCancelButton")?.addEventListener("click", cancelEmbeddingReindex);
      byId("embeddingReindexRefreshButton")?.addEventListener("click", () => { void loadEmbeddingReindexStatus(); });
      elements?.reloadAiKeysButton?.addEventListener?.("click", () => { void loadEmbeddingReindexStatus(); });

      const form = embeddingForm();
      form?.addEventListener?.("input", invalidatePreviewOnDraftChange);
      form?.addEventListener?.("change", invalidatePreviewOnDraftChange);
    }

    byId("kbOpenEmbeddingSettingsButton")?.addEventListener?.("click", openEmbeddingSettingsFromKnowledge);
    byId("kbEmbeddingReindexManageButton")?.addEventListener?.("click", openEmbeddingSettingsFromKnowledge);
    window.addEventListener?.("hashchange", onWorkspaceNavigate);
  }

  bindEmbeddingReindexControls();
  GEO.registerViewLoader?.("aikeys", () => loadEmbeddingReindexStatus());
  GEO.registerViewLoader?.("knowledge", async () => {
    // Allow loadKnowledgeBases to populate state.knowledgeModelStatus, then sync banner.
    await Promise.resolve();
    renderKnowledgeEmbeddingReindexBanner();
    return true;
  });

  const originalLoadKnowledgeBases = GEO.loadKnowledgeBases;
  if (typeof originalLoadKnowledgeBases === "function") {
    GEO.loadKnowledgeBases = async (...args) => {
      const res = await originalLoadKnowledgeBases(...args);
      renderKnowledgeEmbeddingReindexBanner();
      return res;
    };
  }

  Object.assign(GEO, {
    loadEmbeddingReindexStatus,
    openEmbeddingReindexPreview,
    closeEmbeddingReindexDialog,
    submitEmbeddingReindexConfirm,
    retryEmbeddingReindex,
    cancelEmbeddingReindex,
    renderEmbeddingReindexStatus,
    renderKnowledgeEmbeddingReindexBanner,
    stopEmbeddingReindexPolling,
    bindEmbeddingReindexControls,
  });
})();
