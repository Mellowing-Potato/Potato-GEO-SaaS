import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcome = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const blade = readFileSync(new URL('../../resources/views/workbench/panels/knowledge.blade.php', import.meta.url), 'utf8');
const purgeSource = readFileSync(new URL('../../public/geo-knowledge-workspace-purge.js', import.meta.url), 'utf8');
const kbSource = readFileSync(new URL('../../public/geo-entry-knowledge-base.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
};
const flush = () => new Promise((resolve) => setImmediate(resolve));

class MockNode {
  constructor(id = '') {
    this.id = id;
    this.textContent = '';
    this.value = '';
    this.placeholder = '';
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
  appendChild(child) {
    return child;
  }
  querySelector() {
    return null;
  }
  querySelectorAll() {
    return [];
  }
}

function previewPayload(overrides = {}) {
  return {
    data: {
      workspace: { id: 1, subdomain: 'ws-alpha', name: '甲工作区', ...(overrides.workspace || {}) },
      actor: { id: 10, name: '张三', email: 'admin@example.com', ...(overrides.actor || {}) },
      counts: {
        projects_count: 2,
        knowledge_bases_count: 3,
        affected_knowledge_bases_count: 2,
        documents_count: 5,
        ready_documents_count: 4,
        processing_documents_count: 1,
        deleting_documents_count: 0,
        chunks_count: 28,
        ...(overrides.counts || {}),
      },
      confirm_text: overrides.confirm_text ?? '清空 ws-alpha 知识材料',
      confirmation_token: overrides.confirmation_token ?? '1999999999.' + 'a'.repeat(64),
    },
  };
}

function createHarness() {
  const ids = [
    'kbWorkspacePurgeButton',
    'kbWorkspacePurgeDialog',
    'kbWorkspacePurgeForm',
    'kbWorkspacePurgeTitle',
    'kbWorkspacePurgeWarning',
    'kbWorkspacePurgeSummary',
    'kbWorkspacePurgeConfirmLabel',
    'kbWorkspacePurgeConfirmInput',
    'kbWorkspacePurgeMessage',
    'kbWorkspacePurgeCancel',
    'kbWorkspacePurgeSubmit',
    'kbDocPagination',
  ];
  const nodes = Object.fromEntries(ids.map((id) => [id, new MockNode(id)]));
  nodes.kbWorkspacePurgeSubmit.disabled = true;

  const doc = {
    activeElement: nodes.kbWorkspacePurgeButton,
    getElementById: (id) => nodes[id] || null,
    createElement: () => new MockNode(),
  };
  for (const node of Object.values(nodes)) node.owner = doc;

  const state = {
    selectedKbId: 31,
    selectedProject: { id: 11, name: '项目 1' },
    session: {
      tenant: { id: 1, subdomain: 'ws-alpha', name: '甲工作区' },
      user: { id: 10, role: 'admin', name: '张三' },
    },
    knowledgeBases: [{ id: 31, name: '产品库' }],
    kbDocuments: [{ id: 101, title: '旧文档', status: 'ready', chunk_count: 3 }],
  };

  const elements = {
    knowledgeMessage: new MockNode('knowledgeMessage'),
    kbDetailMessage: new MockNode('kbDetailMessage'),
    kbDocList: new MockNode('kbDocList'),
    kbDetail: new MockNode('kbDetail'),
    kbList: new MockNode('kbList'),
    kbDetailTitle: new MockNode('kbDetailTitle'),
  };
  const messages = [];
  const calls = [];
  const toasts = [];
  let basesReloaded = 0;
  let statsReloaded = 0;
  let detailReloaded = 0;
  let pollingStopped = 0;

  let responder = async (path) => {
    if (path === '/api/v1/knowledge/workspace-purge-preview') return previewPayload();
    if (path === '/api/v1/knowledge/workspace-purge') {
      return {
        message: '当前工作区的全部知识材料已清空。',
        data: { already_empty: false, purge_epoch: 1, purged_documents_count: 5 },
      };
    }
    if (path.startsWith('/api/v1/knowledge-bases/31/documents')) {
      detailReloaded++;
      return { data: [], current_page: 1, last_page: 1, total: 0 };
    }
    return {};
  };

  const windowListeners = {};
  const GEO = {
    state,
    elements,
    tenantSubdomain: () => state.session?.tenant?.subdomain || '',
    escapeHtml: (v) => String(v ?? ''),
    formatNumber: (v) => String(Number(v || 0)),
    formatKnowledgeDate: () => '2026-11-29',
    KB_DOC_STATUS_LABELS: { ready: '已解析', deleting: '清理未完成' },
    KB_DOC_STATUS_VARIANTS: { ready: 'success', deleting: 'warning' },
    refreshKbImportButtons() {},
    confirmWorkspaceAction: async () => true,
    setMessage(node, text, variant = 'neutral', options = {}) {
      if (node) {
        node.textContent = text;
        node.variant = variant;
      }
      messages.push({ id: node?.id || '', text, variant, sticky: Boolean(options?.sticky) });
    },
    validationMessage: (err) => err?.message || '请求失败',
    toast: (text, variant) => toasts.push({ text, variant }),
    loadKnowledgeBases: async () => {
      basesReloaded++;
      // Simulate real geo-entry.js loadKnowledgeBases writing default count text first.
      GEO.setMessage(elements.knowledgeMessage, '当前项目共 2 个知识库。');
    },
    loadKnowledgeStats: () => { statsReloaded++; },
    api: async (path, options = {}) => {
      calls.push({ path, options });
      return responder(path, options);
    },
  };

  const win = {
    GEO,
    setInterval: () => 1,
    clearInterval: () => { pollingStopped++; },
    addEventListener(type, fn) { (windowListeners[type] ||= []).push(fn); },
    removeEventListener(type, fn) {
      windowListeners[type] = (windowListeners[type] || []).filter((item) => item !== fn);
    },
    emit(type) { (windowListeners[type] || []).forEach((fn) => fn()); },
  };

  const ctx = createContext({ console, URL, Map, Set, Date, JSON, Number, String, Boolean, Math, Object, Array, Promise, window: win, document: doc });
  runInContext(purgeSource, ctx);
  runInContext(kbSource, ctx);

  return {
    nodes,
    state,
    elements,
    calls,
    messages,
    toasts,
    win,
    GEO,
    setResponder(fn) { responder = fn; },
    counts: () => ({ basesReloaded, statsReloaded, detailReloaded, pollingStopped }),
    typeConfirm(value) {
      nodes.kbWorkspacePurgeConfirmInput.value = value;
      nodes.kbWorkspacePurgeConfirmInput.dispatch('input');
    },
    clickOpen() {
      return nodes.kbWorkspacePurgeButton.dispatch('click')[0];
    },
    submitForm() {
      return nodes.kbWorkspacePurgeForm.dispatch('submit')[0];
    },
  };
}

test('workbench templates wire versioned workspace purge script and explicit non-destructive scope copy', () => {
  const purgeScriptPos = welcome.indexOf('<script src="/geo-knowledge-workspace-purge.js?v=');
  const kbScriptPos = welcome.indexOf('<script src="/geo-entry-knowledge-base.js?v=');
  assert.ok(purgeScriptPos > 0 && purgeScriptPos < kbScriptPos, 'workspace purge coordinator must load before geo-entry-knowledge-base.js');
  assert.match(welcome, /PublicAssetVersion::for\('geo-knowledge-workspace-purge\.js'\)/);
  assert.match(blade, /id="kbWorkspacePurgeButton"[^>]*>清空当前工作区全部材料<\/button>/);
  assert.match(blade, /id="kbWorkspacePurgeDialog"/);
  assert.match(blade, /仅影响当前工作区全部项目的知识材料，不删项目\/文章\/模型 Key，且不可撤销/);
});

test('preview renders workspace counts and confirm button enables only on exact confirmation phrase', async () => {
  const h = createHarness();
  await h.clickOpen();

  assert.equal(h.nodes.kbWorkspacePurgeDialog.open, true);
  assert.equal(h.calls.length, 1);
  assert.equal(h.calls[0].path, '/api/v1/knowledge/workspace-purge-preview');
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /甲工作区（ws-alpha）/);
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /操作账号：张三/);
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /受影响项目：2 个/);
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /知识库：3 个（保留空壳）/);
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /5 篇文档/);
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /28 条切片/);
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /正在处理任务：1 个/);
  assert.match(h.nodes.kbWorkspacePurgeConfirmLabel.textContent, /清空 ws-alpha 知识材料/);
  assert.equal(h.nodes.kbWorkspacePurgeSubmit.disabled, true);

  // Wrong or other-workspace phrase keeps button disabled and blocks forced form submit.
  for (const wrong of ['', '清空知识材料', '清空 ws-beta 知识材料']) {
    h.typeConfirm(wrong);
    assert.equal(h.nodes.kbWorkspacePurgeSubmit.disabled, true);
    await h.submitForm();
    assert.equal(h.calls.length, 1, 'mismatched confirmation must send zero POST requests');
  }

  // Matching phrase enables confirmation button.
  h.typeConfirm('  清空 ws-alpha 知识材料  ');
  assert.equal(h.nodes.kbWorkspacePurgeSubmit.disabled, false);
});

test('double submit during pending purge sends only one POST and refreshes workspace views on completion', async () => {
  const h = createHarness();
  await h.clickOpen();
  h.typeConfirm('清空 ws-alpha 知识材料');

  const postGate = deferred();
  h.setResponder(async (path) => {
    if (path === '/api/v1/knowledge/workspace-purge') return postGate.promise;
    if (path.startsWith('/api/v1/knowledge-bases/31/documents')) {
      return { data: [], current_page: 1, last_page: 1, total: 0 };
    }
    return {};
  });

  const first = h.submitForm();
  await flush();
  assert.equal(h.nodes.kbWorkspacePurgeSubmit.disabled, true);
  assert.equal(h.nodes.kbWorkspacePurgeCancel.disabled, true);
  assert.equal(h.nodes.kbWorkspacePurgeButton.disabled, true);
  assert.equal(h.nodes.kbWorkspacePurgeSubmit.textContent, '正在清空…');

  // Rapid second submit and clicking the entry button while busy send no extra request.
  const second = h.submitForm();
  await h.clickOpen();
  assert.equal(await second, false);
  assert.equal(h.calls.filter((c) => c.path === '/api/v1/knowledge/workspace-purge').length, 1);

  const sentBody = JSON.parse(h.calls[1].options.body);
  assert.equal(sentBody.confirm_text, '清空 ws-alpha 知识材料');
  assert.equal(sentBody.confirmation_token, '1999999999.' + 'a'.repeat(64));

  postGate.resolve({
    message: '当前工作区的全部知识材料已清空。',
    data: { already_empty: false, purge_epoch: 1, purged_documents_count: 5 },
  });
  assert.equal(await first, true);

  assert.equal(h.nodes.kbWorkspacePurgeDialog.open, false);
  assert.equal(h.nodes.kbWorkspacePurgeButton.disabled, false);
  assert.equal(h.counts().basesReloaded, 1);
  assert.equal(h.counts().statsReloaded, 1);
  // Sticky purge success message wins over loadKnowledgeBases' default count message.
  assert.equal(h.elements.knowledgeMessage.textContent, '当前工作区的全部知识材料已清空。');
  assert.equal(h.elements.kbDetailMessage.textContent, '当前工作区的全部知识材料已清空。');
  assert.equal(h.toasts.length, 1);
});

test('switching workspace or user discards late preview and late purge responses without polluting new workspace', async () => {
  // 1. Late preview response after workspace switch is discarded.
  const h1 = createHarness();
  const pendingPreview = deferred();
  h1.setResponder(() => pendingPreview.promise);
  const opening = h1.clickOpen();
  await flush();

  h1.state.session.tenant = { id: 2, subdomain: 'ws-beta', name: '乙工作区' };
  pendingPreview.resolve(previewPayload());
  assert.equal(await opening, false);
  assert.equal(h1.nodes.kbWorkspacePurgeSummary.textContent, '正在读取当前工作区材料统计…');
  assert.equal(h1.nodes.kbWorkspacePurgeSubmit.disabled, true);

  // 2. Switching workspace after preview loaded disables submit and refuses to send old workspace token.
  const h2 = createHarness();
  await h2.clickOpen();
  h2.typeConfirm('清空 ws-alpha 知识材料');
  assert.equal(h2.nodes.kbWorkspacePurgeSubmit.disabled, false);

  h2.state.session.tenant = { id: 2, subdomain: 'ws-beta', name: '乙工作区' };
  assert.equal(await h2.submitForm(), false);
  assert.equal(h2.calls.filter((c) => c.path === '/api/v1/knowledge/workspace-purge').length, 0);
  assert.equal(h2.nodes.kbWorkspacePurgeSubmit.disabled, true);

  // 3. Late purge POST response after workspace or user switch does not overwrite new workspace state.
  for (const change of ['workspace', 'user']) {
    const h3 = createHarness();
    await h3.clickOpen();
    h3.typeConfirm('清空 ws-alpha 知识材料');
    const pendingPost = deferred();
    h3.setResponder(async (path) => (path === '/api/v1/knowledge/workspace-purge' ? pendingPost.promise : {}));

    const submitting = h3.submitForm();
    await flush();
    h3.elements.knowledgeMessage.textContent = '新上下文保留提示';
    if (change === 'workspace') {
      h3.state.session.tenant = { id: 2, subdomain: 'ws-beta', name: '乙工作区' };
    } else {
      h3.state.session.user = { id: 99, role: 'admin', name: '李四' };
    }

    pendingPost.resolve({ message: '旧工作区已清空' });
    assert.equal(await submitting, false);
    assert.equal(h3.elements.knowledgeMessage.textContent, '新上下文保留提示');
    assert.equal(h3.counts().basesReloaded, 0);
    assert.equal(h3.nodes.kbWorkspacePurgeButton.disabled, false);
  }
});

test('partial cleanup 503 failure keeps retry state and subsequent retry succeeds cleanly', async () => {
  const h = createHarness();
  let purgeAttempts = 0;
  h.setResponder(async (path) => {
    if (path === '/api/v1/knowledge/workspace-purge-preview') {
      return previewPayload({ counts: { deleting_documents_count: 2 } });
    }
    if (path === '/api/v1/knowledge/workspace-purge') {
      purgeAttempts++;
      if (purgeAttempts === 1) {
        throw Object.assign(new Error('工作区知识材料文件尚未清理完成，记录已保留；请稍后重试清空。'), { status: 503 });
      }
      return {
        message: '当前工作区的全部知识材料已清空。',
        data: { already_empty: false, purge_epoch: 2, purged_documents_count: 5 },
      };
    }
    if (path.startsWith('/api/v1/knowledge-bases/31/documents')) {
      return {
        data: purgeAttempts === 1 ? [{ id: 101, title: '待清理文档', status: 'deleting', chunk_count: 0 }] : [],
        current_page: 1,
        last_page: 1,
        total: purgeAttempts === 1 ? 1 : 0,
      };
    }
    return {};
  });

  await h.clickOpen();
  assert.match(h.nodes.kbWorkspacePurgeSummary.textContent, /2 篇材料上次文件清理未完成/);
  h.typeConfirm('清空 ws-alpha 知识材料');

  // First attempt fails with 503: dialog remains open, button switches to explicit retry state.
  assert.equal(await h.submitForm(), false);
  await flush();
  assert.equal(h.nodes.kbWorkspacePurgeDialog.open, true);
  assert.equal(h.nodes.kbWorkspacePurgeSubmit.disabled, false);
  assert.equal(h.nodes.kbWorkspacePurgeSubmit.textContent, '重试清空');
  assert.match(h.nodes.kbWorkspacePurgeMessage.textContent, /尚未清理完成/);
  assert.equal(h.nodes.kbWorkspacePurgeMessage.variant, 'warning');
  assert.match(h.elements.knowledgeMessage.textContent, /尚未清理完成/);

  // Clicking retry succeeds, closes dialog, refreshes views, and displays success state.
  assert.equal(await h.submitForm(), true);
  assert.equal(purgeAttempts, 2);
  assert.equal(h.nodes.kbWorkspacePurgeDialog.open, false);
  assert.equal(h.elements.knowledgeMessage.textContent, '当前工作区的全部知识材料已清空。');
});
