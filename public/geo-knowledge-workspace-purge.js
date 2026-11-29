/* 工作区知识材料一键清空：预览统计、逐字二次确认、互斥与迟到响应工作区隔离。依赖 window.GEO。 */
(() => {
  const GEO = window.GEO;
  if (!GEO) return;
  const {
    state, elements, api, formatNumber, setMessage, validationMessage,
    tenantSubdomain, loadKnowledgeBases, loadKnowledgeStats,
  } = GEO;

  const purgeById = (id) => document.getElementById(id);

  let previewRequestId = 0;
  let activePreview = null;
  let activePreviewScope = null;
  let activeHooks = {};
  let purgeSubmitting = false;
  let previousFocus = null;

  function kbPurgeWorkspaceScope() {
    return JSON.stringify([
      state.session?.tenant?.id ?? null,
      state.session?.tenant?.subdomain || tenantSubdomain?.() || null,
      state.session?.user?.id ?? null,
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

  function closeWorkspaceKnowledgePurge() {
    if (purgeSubmitting) return;
    const dialog = purgeById("kbWorkspacePurgeDialog");
    previewRequestId++;
    activePreview = null;
    activePreviewScope = null;
    window.removeEventListener?.("hashchange", onWorkspaceNavigate);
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
    syncPurgeControls();
  }

  function onWorkspaceNavigate() {
    if (!purgeSubmitting) {
      closeWorkspaceKnowledgePurge();
    }
  }

  function isConfirmMatched() {
    const confirmInput = purgeById("kbWorkspacePurgeConfirmInput");
    return Boolean(
      activePreview?.confirm_text
      && activePreview?.confirmation_token
      && activePreviewScope === kbPurgeWorkspaceScope()
      && String(confirmInput?.value || "").trim() === activePreview.confirm_text
    );
  }

  function syncPurgeControls() {
    const submitButton = purgeById("kbWorkspacePurgeSubmit");
    const cancelButton = purgeById("kbWorkspacePurgeCancel");
    const confirmInput = purgeById("kbWorkspacePurgeConfirmInput");
    const openButton = purgeById("kbWorkspacePurgeButton");
    if (submitButton) submitButton.disabled = purgeSubmitting || !isConfirmMatched();
    if (cancelButton) cancelButton.disabled = purgeSubmitting;
    if (confirmInput) confirmInput.disabled = purgeSubmitting || !activePreview;
    if (openButton) openButton.disabled = purgeSubmitting;
  }

  function formatPurgeSummary(preview) {
    const workspaceName = preview.workspace?.name || preview.workspace?.subdomain || "当前工作区";
    const subdomain = preview.workspace?.subdomain ? `（${preview.workspace.subdomain}）` : "";
    const actor = preview.actor?.name || preview.actor?.email || "当前账号";
    const counts = preview.counts || {};
    const projectsCount = Number(counts.projects_count || 0);
    const basesCount = Number(counts.knowledge_bases_count || 0);
    const docsCount = Number(counts.documents_count || 0);
    const chunksCount = Number(counts.chunks_count || 0);
    const processingCount = Number(counts.processing_documents_count || 0);
    const deletingCount = Number(counts.deleting_documents_count || 0);

    const lines = [
      `当前工作区：${workspaceName}${workspaceName === preview.workspace?.subdomain ? "" : subdomain} · 操作账号：${actor}`,
      `受影响项目：${formatNumber(projectsCount)} 个 · 知识库：${formatNumber(basesCount)} 个（保留空壳）`,
      `将被清空材料：${formatNumber(docsCount)} 篇文档 · ${formatNumber(chunksCount)} 条切片 · 正在处理任务：${formatNumber(processingCount)} 个`,
    ];
    if (deletingCount > 0) {
      lines.push(`提示：有 ${formatNumber(deletingCount)} 篇材料上次文件清理未完成，确认后将继续清理。`);
    }
    if (processingCount > 0) {
      lines.push("提示：若后台入库进程正持有材料锁，本次清空将返回冲突提示，不会产生半删数据。");
    }
    if (docsCount === 0 && deletingCount === 0) {
      lines.push("当前工作区暂无已入库材料；确认执行将安全幂等返回。");
    }
    return lines.join("\n");
  }

  async function openWorkspaceKnowledgePurge(hooks = {}) {
    if (purgeSubmitting) return false;
    const dialog = purgeById("kbWorkspacePurgeDialog");
    if (!dialog) return false;

    activeHooks = hooks || {};
    previousFocus = document.activeElement || null;
    const scope = kbPurgeWorkspaceScope();
    const requestId = ++previewRequestId;
    activePreview = null;
    activePreviewScope = scope;

    const summaryEl = purgeById("kbWorkspacePurgeSummary");
    const confirmLabel = purgeById("kbWorkspacePurgeConfirmLabel");
    const confirmInput = purgeById("kbWorkspacePurgeConfirmInput");
    const messageEl = purgeById("kbWorkspacePurgeMessage");
    const submitButton = purgeById("kbWorkspacePurgeSubmit");

    if (summaryEl) summaryEl.textContent = "正在读取当前工作区材料统计…";
    if (confirmLabel) confirmLabel.textContent = "确认文本（读取统计后显示）";
    if (confirmInput) {
      confirmInput.value = "";
      confirmInput.placeholder = "";
    }
    if (submitButton) submitButton.textContent = "确认清空";
    setMessage(messageEl, "");
    syncPurgeControls();

    window.removeEventListener?.("hashchange", onWorkspaceNavigate);
    window.addEventListener?.("hashchange", onWorkspaceNavigate);
    openDialog(dialog);
    purgeById("kbWorkspacePurgeCancel")?.focus?.();

    try {
      const response = await api("/api/v1/knowledge/workspace-purge-preview");
      if (requestId !== previewRequestId || scope !== kbPurgeWorkspaceScope() || !isDialogOpen(dialog)) {
        return false;
      }
      const preview = response?.data || null;
      if (!preview?.confirm_text || !preview?.confirmation_token) {
        throw new Error("未收到有效的工作区清空确认信息，请关闭后重试。");
      }
      activePreview = preview;
      activePreviewScope = scope;
      if (summaryEl) summaryEl.textContent = formatPurgeSummary(preview);
      if (confirmLabel) confirmLabel.textContent = `请输入「${preview.confirm_text}」以启用确认按钮`;
      if (confirmInput) confirmInput.placeholder = preview.confirm_text;
      syncPurgeControls();
      confirmInput?.focus?.();
      return true;
    } catch (error) {
      if (requestId !== previewRequestId || scope !== kbPurgeWorkspaceScope() || !isDialogOpen(dialog)) {
        return false;
      }
      if (summaryEl) summaryEl.textContent = "无法读取当前工作区材料统计。";
      setMessage(messageEl, validationMessage(error) || "读取清空预览失败，请稍后重试。", "danger");
      syncPurgeControls();
      return false;
    }
  }

  async function submitWorkspaceKnowledgePurge(event) {
    event?.preventDefault?.();
    if (purgeSubmitting) return false;

    const dialog = purgeById("kbWorkspacePurgeDialog");
    const confirmInput = purgeById("kbWorkspacePurgeConfirmInput");
    const messageEl = purgeById("kbWorkspacePurgeMessage");
    const submitButton = purgeById("kbWorkspacePurgeSubmit");
    const openButton = purgeById("kbWorkspacePurgeButton");

    if (!activePreview || activePreviewScope !== kbPurgeWorkspaceScope()) {
      setMessage(messageEl, "工作区或账号身份已变化，请关闭后重新打开清空确认框。", "danger");
      syncPurgeControls();
      return false;
    }

    const confirmText = String(confirmInput?.value || "").trim();
    if (confirmText !== activePreview.confirm_text) {
      setMessage(messageEl, `请准确输入「${activePreview.confirm_text}」后再确认清空。`, "danger");
      syncPurgeControls();
      confirmInput?.focus?.();
      return false;
    }

    const scope = activePreviewScope;
    const token = activePreview.confirmation_token;
    purgeSubmitting = true;
    if (submitButton) submitButton.textContent = "正在清空…";
    syncPurgeControls();
    setMessage(messageEl, "正在清空当前工作区全部知识材料…");

    try {
      const result = await api("/api/v1/knowledge/workspace-purge", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          confirm_text: confirmText,
          confirmation_token: token,
        }),
      });
      purgeSubmitting = false;
      if (scope !== kbPurgeWorkspaceScope()) {
        if (openButton) openButton.disabled = false;
        return false;
      }
      closeWorkspaceKnowledgePurge();
      activeHooks.stopPolling?.();
      if (state.selectedKbId && typeof activeHooks.reloadDetail === "function") {
        await activeHooks.reloadDetail();
      }
      if (scope !== kbPurgeWorkspaceScope()) return false;
      if (state.selectedProject?.id) {
        await loadKnowledgeBases?.();
        void loadKnowledgeStats?.();
      }
      if (scope !== kbPurgeWorkspaceScope()) return false;
      const successText = result?.message || "当前工作区的全部知识材料已清空。";
      setMessage(elements.knowledgeMessage, successText, "success", { sticky: true });
      if (state.selectedKbId && elements.kbDetailMessage) {
        setMessage(elements.kbDetailMessage, successText, "success", { sticky: true });
      }
      GEO.toast?.(successText, "success");
      return true;
    } catch (error) {
      purgeSubmitting = false;
      if (scope !== kbPurgeWorkspaceScope()) {
        if (openButton) openButton.disabled = false;
        return false;
      }
      const status = Number(error?.status || 0);
      const rawMessage = validationMessage(error) || "清空知识材料失败，请稍后重试。";
      const needsRetry = status === 503 || status === 409 || /尚未清理完成|重试/.test(rawMessage);
      if (submitButton) submitButton.textContent = needsRetry ? "重试清空" : "确认清空";
      setMessage(messageEl, rawMessage, status === 503 ? "warning" : "danger", { sticky: true });
      if (status === 503) {
        setMessage(elements.knowledgeMessage, rawMessage, "warning", { sticky: true });
        if (state.selectedKbId && typeof activeHooks.reloadDetail === "function") {
          void activeHooks.reloadDetail();
        } else if (state.selectedProject?.id) {
          void loadKnowledgeBases?.();
        }
      }
      if (isDialogOpen(dialog)) syncPurgeControls();
      else if (openButton) openButton.disabled = false;
      return false;
    } finally {
      if (purgeSubmitting) {
        purgeSubmitting = false;
        if (openButton) openButton.disabled = false;
      }
    }
  }

  function bindWorkspaceKnowledgePurgeDialog() {
    const dialog = purgeById("kbWorkspacePurgeDialog");
    const form = purgeById("kbWorkspacePurgeForm");
    const confirmInput = purgeById("kbWorkspacePurgeConfirmInput");
    const cancelButton = purgeById("kbWorkspacePurgeCancel");
    if (!dialog || dialog.dataset?.purgeBound === "1") return;
    if (dialog.dataset) dialog.dataset.purgeBound = "1";

    confirmInput?.addEventListener("input", syncPurgeControls);
    cancelButton?.addEventListener("click", closeWorkspaceKnowledgePurge);
    dialog.addEventListener?.("cancel", (event) => {
      event?.preventDefault?.();
      closeWorkspaceKnowledgePurge();
    });
    form?.addEventListener("submit", submitWorkspaceKnowledgePurge);
  }

  bindWorkspaceKnowledgePurgeDialog();

  Object.assign(GEO, {
    openWorkspaceKnowledgePurge,
    closeWorkspaceKnowledgePurge,
    submitWorkspaceKnowledgePurge,
    bindWorkspaceKnowledgePurgeDialog,
  });
})();
