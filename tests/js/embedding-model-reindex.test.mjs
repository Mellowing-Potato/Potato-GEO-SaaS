import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcome = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const aiKeysBlade = readFileSync(new URL('../../resources/views/workbench/panels/ai-keys.blade.php', import.meta.url), 'utf8');
const kbBlade = readFileSync(new URL('../../resources/views/workbench/panels/knowledge.blade.php', import.meta.url), 'utf8');
const reindexSource = readFileSync(new URL('../../public/geo-knowledge-reindex.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
};

class MockNode {
  constructor(id = '') {
    this.id = id;
    this.textContent = '';
    this.value = '';
    this.checked = false;
    this.disabled = false;
    this.hidden = false;
    this.open = false;
    this.isConnected = true;
    this.dataset = {};
    this.attrs = {};
    this.listeners = {};
  }
  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }
  removeEventListener(type, fn) {
    this.listeners[type] = (this.listeners[type] || []).filter((item) => item !== fn);
  }
  dispatch(type, event = {}) {
    const payload = { preventDefault() {}, currentTarget: this, target: this, ...event };
    return (this.listeners[type] || []).map((fn) => fn(payload));
  }
  setAttribute(name, val) {
    this.attrs[name] = String(val);
    if (name === 'open') this.open = true;
  }
  removeAttribute(name) {
    delete this.attrs[name];
    if (name === 'open') this.open = false;
  }
  hasAttribute(name) {
    return Object.hasOwn(this.attrs, name);
  }
  showModal() {
    this.open = true;
    this.attrs.open = '';
  }
  close() {
    this.open = false;
    delete this.attrs.open;
  }
  focus() {
    if (this.owner) this.owner.activeElement = this;
  }
  querySelector() {
    return null;
  }
  querySelectorAll() {
    return [];
  }
}

function samplePreview(overrides = {}) {
  return {
    data: {
      workspace: { id: 1, subdomain: 'ws-alpha', name: '甲工作区', ...(overrides.workspace || {}) },
      current_model: {
        generation: 1,
        provider: 'openai',
        provider_name: 'OpenAI',
        model: 'text-embedding-3-small',
        ...(overrides.current_model || {}),
      },
      target_model: {
        provider: 'openai',
        provider_name: 'OpenAI',
        model: 'text-embedding-3-large',
        base_url: 'https://api.openai.com/v1',
        label: '新向量模型',
        key_preview: 'sk-test-new-large'.slice(0, 4) + '••••arge',
        ...(overrides.target_model || {}),
      },
      counts: {
        projects_count: 2,
        knowledge_bases_count: 3,
        documents_count: 6,
        active_documents_count: 5,
        archived_documents_count: 1,
        failed_documents_skipped_count: 1,
        chunks_count: 24,
        batch_size: 10,
        estimated_batches: 4,
        estimated_tokens: 9600,
        ...(overrides.counts || {}),
      },
      confirmation_token: overrides.confirmation_token ?? ('1999999999.' + 'b'.repeat(64)),
      expires_at: 1999999999,
    },
  };
}

function sampleRun(overrides = {}) {
  return {
    id: 501,
    status: 'running',
    from_generation: 1,
    target_generation: 2,
    from_provider: 'openai',
    from_model: 'text-embedding-3-small',
    target_provider: 'openai',
    target_provider_name: 'OpenAI',
    target_model: 'text-embedding-3-large',
    target_base_url: 'https://api.openai.com/v1',
    target_label: '新向量模型',
    target_key_preview: 'sk-test-new-large'.slice(0, 4) + '••••arge',
    batch_size: 10,
    total_documents: 6,
    completed_documents: 3,
    total_chunks: 24,
    completed_chunks: 12,
    total_batches: 4,
    completed_batches: 2,
    error_message: null,
    can_retry: false,
    can_cancel: true,
    ...overrides,
  };
}

function createHarness() {
  const ids = [
    'embeddingReindexOpenButton',
    'embeddingReindexDialog',
    'embeddingReindexConfirmForm',
    'embeddingReindexDialogTitle',
    'embeddingReindexDialogWarning',
    'embeddingReindexDialogSummary',
    'embeddingReindexDialogMessage',
    'embeddingReindexDialogCancel',
    'embeddingReindexDialogSubmit',
    'embeddingReindexStatusBox',
    'embeddingReindexStatusTitle',
    'embeddingReindexStatusSummary',
    'embeddingReindexStatusError',
    'embeddingReindexStatusActions',
    'embeddingReindexRetryButton',
    'embeddingReindexCancelButton',
    'embeddingReindexRefreshButton',
    'kbOpenEmbeddingSettingsButton',
    'kbEmbeddingReindexBanner',
    'kbEmbeddingReindexText',
    'kbEmbeddingReindexManageButton',
  ];
  const nodes = Object.fromEntries(ids.map((id) => [id, new MockNode(id)]));
  nodes.embeddingReindexDialogSubmit.disabled = true;
  nodes.embeddingReindexStatusBox.hidden = true;
  nodes.kbEmbeddingReindexBanner.hidden = true;

  const formFields = {
    provider: new MockNode('model-provider-embedding'),
    model: new MockNode('model-name-embedding'),
    base_url: new MockNode('model-url-embedding'),
    api_key: new MockNode('model-key-embedding'),
    label: new MockNode('model-label-embedding'),
    json_mode: new MockNode('model-json-embedding'),
  };
  formFields.provider.value = 'openai';
  formFields.model.value = 'text-embedding-3-large';
  formFields.base_url.value = 'https://api.openai.com/v1';
  formFields.api_key.value = 'sk-test-new-large';
  formFields.label.value = '新向量模型';

  const formMessage = new MockNode('embeddingFormMessage');
  const form = new MockNode('embeddingSlotForm');
  form.dataset = { modelSlot: 'embedding', verificationToken: 'test-proof-1024' };
  form.elements = formFields;
  form.reportValidity = () => true;
  form.querySelector = (sel) => (sel === '[data-model-message]' ? formMessage : null);

  const embeddingDetails = new MockNode('embeddingOptionalDetails');
  embeddingDetails.open = false;

  const aikeyList = new MockNode('aikeyList');
  aikeyList.querySelector = (sel) => (sel === '[data-model-slot="embedding"]' ? form : null);

  const doc = {
    activeElement: nodes.embeddingReindexOpenButton,
    getElementById: (id) => nodes[id] || null,
    querySelector: (sel) => {
      if (sel === 'form[data-model-slot="embedding"]') return form;
      if (sel === 'details[data-optional-slot="embedding"]') return embeddingDetails;
      return null;
    },
  };
  for (const node of Object.values(nodes)) node.owner = doc;

  const state = {
    session: {
      tenant: { id: 1, subdomain: 'ws-alpha', name: '甲工作区' },
      user: { id: 10, role: 'admin', name: '管理员甲' },
    },
    knowledgeModelStatus: null,
  };

  const calls = [];
  const messages = [];
  const viewLoaders = {};
  const openedViews = [];
  let aiKeysReloaded = [];
  let confirmResult = true;
  let intervalCb = null;
  let intervalCleared = 0;

  let responder = async (path) => {
    if (path === '/api/v1/ai-keys/embedding-reindex') {
      return { data: { active_generation: 1, has_materials: true, run: null } };
    }
    if (path === '/api/v1/ai-keys/embedding-reindex/preview') {
      return samplePreview();
    }
    if (path === '/api/v1/ai-keys/embedding-reindex') {
      return { data: sampleRun(), message: '已启动向量索引影子重建。' };
    }
    return {};
  };

  const windowListeners = {};
  const GEO = {
    state,
    elements: { aikeyList, reloadAiKeysButton: new MockNode('reloadAiKeysButton') },
    tenantSubdomain: () => state.session?.tenant?.subdomain || '',
    formatNumber: (v) => String(Number(v || 0)),
    setMessage(node, text, variant = 'neutral') {
      if (node) {
        node.textContent = text;
        node.variant = variant;
      }
      messages.push({ id: node?.id || '', text, variant });
    },
    validationMessage: (err) => err?.message || '请求失败',
    confirmWorkspaceAction: async () => confirmResult,
    loadAiKeys: async (slot) => { aiKeysReloaded.push(slot); },
    loadKnowledgeBases: async () => true,
    openWorkspaceView: (view) => { openedViews.push(view); },
    registerViewLoader: (view, fn) => { (viewLoaders[view] ||= []).push(fn); },
    api: async (path, options = {}) => {
      calls.push({ path, options });
      return responder(path, options);
    },
  };

  const win = {
    GEO,
    location: { hash: '#aikeys' },
    setInterval: (fn) => { intervalCb = fn; return 77; },
    clearInterval: () => { intervalCleared++; intervalCb = null; },
    addEventListener: (type, fn) => { (windowListeners[type] ||= []).push(fn); },
    removeEventListener: (type, fn) => {
      windowListeners[type] = (windowListeners[type] || []).filter((item) => item !== fn);
    },
    emit: (type) => { (windowListeners[type] || []).forEach((fn) => fn()); },
  };

  const ctx = createContext({
    console, Date, JSON, Number, String, Boolean, Math, Object, Array, Promise,
    window: win, document: doc,
  });
  runInContext(reindexSource, ctx);

  return {
    nodes,
    form,
    formFields,
    formMessage,
    embeddingDetails,
    state,
    calls,
    messages,
    viewLoaders,
    openedViews,
    win,
    GEO,
    aiKeysReloaded: () => [...aiKeysReloaded],
    intervalActive: () => intervalCb !== null,
    tickPoll: async () => { if (intervalCb) await intervalCb(); },
    intervalCleared: () => intervalCleared,
    setConfirmResult: (v) => { confirmResult = v; },
    setResponder: (fn) => { responder = fn; },
    clickOpen: () => nodes.embeddingReindexOpenButton.dispatch('click')[0],
    submitConfirm: () => nodes.embeddingReindexConfirmForm.dispatch('submit')[0],
  };
}

test('workbench templates wire versioned embedding reindex script, preview dialog, status box, and knowledge shortcut', () => {
  const reindexPos = welcome.indexOf('<script src="/geo-knowledge-reindex.js?v=');
  const kbPos = welcome.indexOf('<script src="/geo-entry-knowledge-base.js?v=');
  assert.ok(reindexPos > 0 && reindexPos < kbPos, 'geo-knowledge-reindex.js must load before geo-entry-knowledge-base.js');
  assert.match(welcome, /PublicAssetVersion::for\('geo-knowledge-reindex\.js'\)/);
  assert.match(aiKeysBlade, /id="embeddingReindexOpenButton"[^>]*>更换向量模型并重建索引<\/button>/);
  assert.match(aiKeysBlade, /id="embeddingReindexDialog"/);
  assert.match(aiKeysBlade, /id="embeddingReindexStatusBox"[^>]*hidden/);
  assert.match(kbBlade, /id="kbEmbeddingReindexBanner"[^>]*hidden/);
  assert.match(kbBlade, /id="kbOpenEmbeddingSettingsButton"[^>]*>更换向量模型<\/button>/);
});

test('preview shows affected counts and batches, blocks submit until preview arrives, and invalidates on draft edit', async () => {
  const h = createHarness();
  await h.clickOpen();

  assert.equal(h.nodes.embeddingReindexDialog.open, true);
  assert.equal(h.nodes.embeddingReindexDialogSubmit.disabled, false);
  assert.match(h.nodes.embeddingReindexDialogSummary.textContent, /6 篇已就绪文档（含已归档 1 篇）/);
  assert.match(h.nodes.embeddingReindexDialogSummary.textContent, /共 24 条切片/);
  assert.match(h.nodes.embeddingReindexDialogSummary.textContent, /预估发起 4 批向量化请求/);

  // Editing any field in the embedding form invalidates the preview token and disables confirm submit!
  h.formFields.model.value = 'BAAI/bge-m3';
  h.form.dispatch('input');
  assert.equal(h.nodes.embeddingReindexDialogSubmit.disabled, true);
  assert.match(h.nodes.embeddingReindexDialogMessage.textContent, /重新预览/);

  const submitted = await h.submitConfirm();
  assert.equal(submitted, false);
  assert.equal(h.calls.filter((c) => c.path === '/api/v1/ai-keys/embedding-reindex' && c.options.method === 'POST').length, 0);
});

test('double-click mutex prevents duplicate preview and start requests, and polling refreshes active key upon cutover', async () => {
  const h = createHarness();
  const pendingPreview = deferred();
  const pendingStart = deferred();
  let pollStep = 0;

  h.setResponder((path, options = {}) => {
    if (path === '/api/v1/ai-keys/embedding-reindex/preview') return pendingPreview.promise;
    if (path === '/api/v1/ai-keys/embedding-reindex' && options.method === 'POST') return pendingStart.promise;
    if (path === '/api/v1/ai-keys/embedding-reindex') {
      pollStep++;
      if (pollStep === 1) {
        return { data: { active_generation: 1, has_materials: true, run: sampleRun({ completed_chunks: 18, completed_batches: 3 }) } };
      }
      return {
        data: {
          active_generation: 2,
          has_materials: true,
          run: sampleRun({ status: 'completed', completed_documents: 6, completed_chunks: 24, completed_batches: 4, can_cancel: false }),
        },
      };
    }
    return {};
  });

  // Double-clicking preview sends only 1 POST.
  const p1 = h.clickOpen();
  const p2 = h.clickOpen();
  assert.equal(await p2, false);
  assert.equal(h.calls.length, 1);

  pendingPreview.resolve(samplePreview());
  await p1;
  assert.equal(h.nodes.embeddingReindexDialogSubmit.disabled, false);

  // Double-clicking confirm start sends only 1 POST with confirmed=true and confirmation_token.
  const s1 = h.submitConfirm();
  const s2 = h.submitConfirm();
  assert.equal(await s2, false);
  assert.equal(h.calls.length, 2);
  const startBody = JSON.parse(h.calls[1].options.body);
  assert.equal(startBody.confirmed, true);
  assert.equal(startBody.verification_token, 'test-proof-1024');
  assert.match(startBody.confirmation_token, /^1999999999\./);

  pendingStart.resolve({ data: sampleRun(), message: '已启动向量索引影子重建。' });
  assert.equal(await s1, true);
  assert.equal(h.nodes.embeddingReindexDialog.open, false);
  assert.equal(h.formFields.api_key.value, '', 'Sensitive API key input is cleared once accepted.');
  assert.equal(h.nodes.embeddingReindexStatusBox.hidden, false);
  assert.equal(h.nodes.kbEmbeddingReindexBanner.hidden, false);
  assert.equal(h.intervalActive(), true);

  // Poll tick 1: still running (18 / 24 chunks)
  await h.tickPoll();
  assert.match(h.nodes.embeddingReindexStatusSummary.textContent, /18 \/ 24 条切片/);
  assert.deepEqual(h.aiKeysReloaded(), []);

  // Poll tick 2: completed -> stops polling, hides KB banner, reloads embedding key slot!
  await h.tickPoll();
  assert.equal(h.intervalActive(), false);
  assert.equal(h.nodes.kbEmbeddingReindexBanner.hidden, true);
  assert.match(h.nodes.embeddingReindexStatusSummary.textContent, /已完成原子切换：当前活跃第 2 代/);
  assert.deepEqual(h.aiKeysReloaded(), ['embedding']);
});

test('failed run exposes retry and cancel while paused_unknown hides retry to prevent duplicate billing', async () => {
  const h = createHarness();

  // 1. paused_unknown state: retry MUST stay hidden, cancel is available.
  h.GEO.renderEmbeddingReindexStatus({
    active_generation: 1,
    has_materials: true,
    run: sampleRun({
      id: 601,
      status: 'paused_unknown',
      error_message: '模型调用结果未知，已暂停重建。',
      can_retry: false,
      can_cancel: true,
    }),
  });
  assert.equal(h.nodes.embeddingReindexRetryButton.hidden, true);
  assert.equal(h.nodes.embeddingReindexCancelButton.hidden, false);
  assert.match(h.nodes.embeddingReindexStatusError.textContent, /结果未知/);

  // 2. Deterministic failed state: both retry and cancel are available; test retry & cancel actions + shortcut.
  h.GEO.renderEmbeddingReindexStatus({
    active_generation: 1,
    has_materials: true,
    run: sampleRun({
      id: 602,
      status: 'failed',
      error_message: '第 2 批请求被限流。',
      can_retry: true,
      can_cancel: true,
    }),
  });
  assert.equal(h.nodes.embeddingReindexRetryButton.hidden, false);
  assert.equal(h.nodes.embeddingReindexCancelButton.hidden, false);

  h.setResponder(async (path) => {
    if (path === '/api/v1/ai-keys/embedding-reindex/602/retry') {
      return { data: sampleRun({ id: 602, status: 'running', can_retry: false, can_cancel: true }) };
    }
    if (path === '/api/v1/ai-keys/embedding-reindex/602/cancel') {
      return { data: sampleRun({ id: 602, status: 'cancelled', can_retry: false, can_cancel: false }) };
    }
    return {};
  });

  await h.nodes.embeddingReindexRetryButton.dispatch('click')[0];
  assert.equal(h.calls.at(-1).path, '/api/v1/ai-keys/embedding-reindex/602/retry');
  assert.equal(h.intervalActive(), true);

  await h.nodes.embeddingReindexCancelButton.dispatch('click')[0];
  assert.equal(h.calls.at(-1).path, '/api/v1/ai-keys/embedding-reindex/602/cancel');
  assert.equal(h.intervalActive(), false);
  assert.equal(h.nodes.embeddingReindexStatusActions.hidden, true);

  // Knowledge base shortcut opens #aikeys and expands optional embedding details card.
  h.nodes.kbOpenEmbeddingSettingsButton.dispatch('click');
  assert.deepEqual(h.openedViews, ['aikeys']);
  assert.equal(h.embeddingDetails.open, true);
});

test('switching workspace discards late preview, start, and status responses without cross-workspace UI contamination', async () => {
  const h = createHarness();
  const latePreview = deferred();
  const lateStatus = deferred();

  h.setResponder((path) => {
    if (path === '/api/v1/ai-keys/embedding-reindex/preview') return latePreview.promise;
    if (path === '/api/v1/ai-keys/embedding-reindex') return lateStatus.promise;
    return {};
  });

  const openPromise = h.clickOpen();
  const statusPromise = h.GEO.loadEmbeddingReindexStatus();

  // Switch active workspace from Alpha -> Beta while both requests are in flight!
  h.state.session.tenant = { id: 2, subdomain: 'ws-beta', name: '乙工作区' };

  latePreview.resolve(samplePreview({ workspace: { id: 1, subdomain: 'ws-alpha', name: '甲工作区机密统计' } }));
  lateStatus.resolve({
    data: {
      active_generation: 1,
      has_materials: true,
      run: sampleRun({ target_model: 'alpha-secret-model' }),
    },
  });

  assert.equal(await openPromise, false);
  assert.equal(await statusPromise, false);
  assert.doesNotMatch(h.nodes.embeddingReindexDialogSummary.textContent, /甲工作区机密统计/);
  assert.equal(h.nodes.embeddingReindexDialogSubmit.disabled, true);
  assert.equal(h.nodes.embeddingReindexStatusBox.hidden, true);
});
