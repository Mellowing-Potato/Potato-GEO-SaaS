#!/usr/bin/env node
/**
 * GEO-01 前端固定回归：
 *  1. 多引擎监测连接管理（豆包 / 百炼 / OpenAI + 兼容旧槽位、脱敏密钥、新增默认不启用且 0 自动付费探针、改地址强制新 Key、探针 503 未知不重发）；
 *  2. 发起监测多引擎勾选与实时预算冻结（问题数 × 引擎数 × 重复采样次数 = 总计划调用数，超当日剩余硬上限禁用提交）；
 *  3. 同问题多引擎并排对比（醒目标注「供应商联网 API 采样（非消费端 App 排名）」，双列引用/参考计数，无跨引擎综合评分）；
 *  4. 切项目 / 切账号 / 编辑连接表单丢弃迟到响应，以及内存移除守卫后的反向污染对照断言。
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import { runInNewContext } from 'node:vm';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const mainSource = readFileSync(resolve(ROOT, 'public/geo-visibility.js'), 'utf8');
const enginesSource = readFileSync(resolve(ROOT, 'public/geo-visibility-engines.js'), 'utf8');
const blade = readFileSync(resolve(ROOT, 'resources/views/visibility.blade.php'), 'utf8');

let checks = 0;
function check(label, condition) {
  checks += 1;
  assert.ok(condition, label);
  console.log('  ✓ ' + label);
}

console.log('\nGEO-01 · 多引擎连接管理、预算冻结与同问题并排对比回归\n');

// ── 静态模板与令牌卫生检查 ──
check('visibility.blade.php 加载 /geo-visibility-engines.js', blade.includes('/geo-visibility-engines.js'));
check('visibility.blade.php 包含多引擎连接管理、引擎多选与并排对比容器',
  blade.includes('id="engineConnectionsPanel"')
  && blade.includes('id="multiEngineComparisonPanel"')
  && blade.includes('id="cohortEnginePickerHost"')
  && blade.includes('id="freeRunEnginePickerHost"')
  && blade.includes('供应商联网 API 采样（非消费端 App 排名）'));
check('保留兼容标题文案且三份前端模板/脚本零内联 style',
  blade.includes('当前接入豆包')
  && !/\bstyle\s*=/.test(blade)
  && !/\bstyle\s*=/.test(enginesSource)
  && !/\.style\b/.test(enginesSource));

function response(body, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    blob: async () => ({ size: JSON.stringify(body).length }),
  };
}

function makeClassList(el) {
  return {
    toggle(cls, force) {
      const set = new Set(String(el.className || '').split(/\s+/).filter(Boolean));
      const shouldHave = force !== undefined ? Boolean(force) : !set.has(cls);
      if (shouldHave) set.add(cls);
      else set.delete(cls);
      el.className = [...set].join(' ');
    },
    contains(cls) {
      return String(el.className || '').split(/\s+/).filter(Boolean).includes(cls);
    },
  };
}

function makeElement(id = '') {
  const listeners = new Map();
  const attrs = new Map();
  const el = {
    id,
    value: '',
    innerHTML: '',
    textContent: '',
    className: '',
    disabled: false,
    hidden: false,
    checked: false,
    required: false,
    placeholder: '',
    listeners,
    addEventListener(type, fn) {
      listeners.set(type, fn);
    },
    trigger(type, event = {}) {
      const fn = listeners.get(type);
      if (fn) fn({ preventDefault() {}, ...event });
    },
    setAttribute(k, v) { attrs.set(k, String(v)); },
    getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
    removeAttribute(k) { attrs.delete(k); },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    focus() {},
    scrollIntoView() {},
  };
  el.classList = makeClassList(el);
  return el;
}

function createHarness({ mutatedEnginesSource = null } = {}) {
  const elementIds = [
    'guardState', 'guardGlyph', 'guardIcon', 'guardTitle', 'guardText', 'guardLink',
    'sec-list', 'sec-new', 'sec-detail', 'refreshBtn',
    'newRunForm', 'formMsg', 'projectId', 'questions', 'submitBtn', 'suggestionList',
    'suggestionHint', 'questionCount', 'runDetailHost', 'downloadMd', 'downloadHtml',
    'runListBody', 'runListPager', 'monitoringConfigNotice',
    'cohortsSummaryPanel', 'summaryProjectId', 'refreshCohortsBtn', 'cohortsSummaryHost',
    'cohortRunPanel', 'cohortRunForm', 'cohortProjectId', 'cohortSetSelect', 'cohortVersionSelect',
    'cohortSampleCount', 'cohortBudgetPreview', 'cohortBudgetConfirmed', 'cohortBudgetConfirmLabel', 'cohortSubmitBtn',
    'questionSetPanel', 'editorSetSelect', 'newQuestionSetBtn', 'importSuggestionsToSetBtn', 'addQuestionSetItemBtn',
    'editorVersionInfo', 'questionSetMsg', 'questionSetForm', 'questionSetName', 'questionSetLocale',
    'questionSetItemsHost', 'questionSetCountHelp', 'questionSetConfirmed', 'saveQuestionSetBtn',
    // GEO-01 新增节点
    'multiEngineComparisonPanel', 'comparisonSamplingBadge', 'comparisonGroupSelect',
    'refreshComparisonBtn', 'multiEngineComparisonHost',
    'engineConnectionsPanel', 'engineConnectionsBadge', 'refreshEngineConnectionsBtn',
    'toggleEngineConnFormBtn', 'engineDailyBudgetBanner', 'engineConnectionMsg',
    'engineConnectionsListHost', 'engineConnectionForm', 'engineConnFormTitle',
    'cancelEngineConnEditBtn', 'engineConnProvider', 'engineConnLabel', 'engineConnModel',
    'engineConnBaseUrl', 'engineConnHostHint', 'engineConnApiKeyLabel', 'engineConnApiKey',
    'engineConnApiKeyHelp', 'engineConnLocale', 'engineConnRegion', 'engineConnIsActive',
    'saveEngineConnBtn', 'cohortEnginePickerHost', 'freeRunEnginePickerHost', 'freeRunBudgetPreview',
  ];

  const nodes = new Map(elementIds.map((id) => ['#' + id, makeElement(id)]));
  nodes.get('#cohortSampleCount').value = '1';
  nodes.get('#questionSetLocale').value = 'zh-CN';
  nodes.get('#engineConnProvider').value = 'dashscope';
  nodes.get('#engineConnLocale').value = 'zh-CN';
  nodes.get('#engineConnectionForm').hidden = true;
  nodes.get('#freeRunBudgetPreview').hidden = true;

  const storage = new Map();
  storage.set('geo_visibility_token', 'tok-initial');
  storage.set('geo_visibility_user', JSON.stringify({
    id: 101,
    name: '测试管理员',
    tenant: { id: 11, subdomain: 'tenant-geo01' },
  }));

  const sessionStorage = {
    get length() { return storage.size; },
    key(index) { return [...storage.keys()][index] ?? null; },
    getItem(key) { return storage.has(key) ? storage.get(key) : null; },
    setItem(key, value) { storage.set(key, String(value)); },
    removeItem(key) { storage.delete(key); },
  };

  const requests = [];
  let connectionsState = [
    {
      id: 'legacy:visibility',
      selection_id: 'legacy:visibility',
      source: 'legacy_slot',
      provider: 'volces',
      provider_name: '火山方舟（豆包）',
      label: '火山方舟（豆包 · 默认兼容槽）',
      base_url: 'https://ark.cn-beijing.volces.com/api/v3',
      model: 'doubao-seed-2-0-lite',
      key_preview: 'sk-...7788',
      locale: 'zh-CN',
      protocol_version: 'ark_responses_v1',
      is_active: true,
      revision: 1,
      read_only: true,
      config_version: 'cfg_volces_v1',
      last_tested_at: null,
      last_test_status: null,
    },
    {
      id: 1,
      selection_id: '1',
      source: 'visibility_connection',
      provider: 'dashscope',
      provider_name: '阿里云百炼（通义）',
      label: '阿里云百炼千问',
      base_url: 'https://dashscope.aliyuncs.com/compatible-mode/v1',
      model: 'qwen3.5-plus',
      key_preview: 'sk-...4321',
      locale: 'zh-CN',
      region: 'cn-beijing',
      protocol_version: 'dashscope_responses_v1',
      is_active: true,
      revision: 1,
      read_only: false,
      config_version: 'cfg_dashscope_v1',
      last_tested_at: null,
      last_test_status: null,
    },
    {
      id: 2,
      selection_id: '2',
      source: 'visibility_connection',
      provider: 'openai',
      provider_name: 'OpenAI Responses',
      label: 'OpenAI 联网监测',
      base_url: 'https://api.openai.com/v1',
      model: 'gpt-4.1-mini',
      key_preview: 'sk-...9999',
      locale: 'zh-CN',
      region: 'us-east-1',
      protocol_version: 'openai_responses_v1',
      is_active: true,
      revision: 1,
      read_only: false,
      config_version: 'cfg_openai_v1',
      last_tested_at: null,
      last_test_status: null,
    },
  ];

  let budgetState = {
    daily_max_calls: 200,
    used_today: 195,
    remaining_today: 5,
    unknown_today: 1,
    max_engines_per_batch: 4,
  };

  let probeOutcomeMode = 'unknown';
  const deferredConnectionsQueue = [];
  const deferredComparisonByProject = new Map();
  let holdConnections = false;
  let holdComparisonForProject = null;

  const projectSets = {
    11: [{
      id: 1101,
      project_id: 11,
      name: '核心品牌对比问集',
      locale: 'zh-CN',
      status: 'active',
      current_version_id: 1110,
      latest_version_number: 1,
      current_version: {
        id: 1110,
        question_set_id: 1101,
        version_number: 1,
        locale: 'zh-CN',
        question_count: 2,
        branded_count: 1,
        unbranded_count: 1,
        items: [
          { id: 1, sort_order: 0, item_key: 'q1', question: '言及科技有哪些核心优势？', is_branded: true, brand_type: 'branded', intent_tier: 'purchase', priority: 'P0' },
          { id: 2, sort_order: 1, item_key: 'q2', question: '自部署 GEO 工具怎么选？', is_branded: false, brand_type: 'unbranded', intent_tier: 'comparison', priority: 'P0' },
        ],
      },
      versions: [{
        id: 1110,
        question_set_id: 1101,
        version_number: 1,
        locale: 'zh-CN',
        question_count: 2,
        branded_count: 1,
        unbranded_count: 1,
      }],
    }],
    22: [],
  };

  function makeComparisonPayload(pid, brandMarker) {
    return {
      data: {
        project_id: Number(pid),
        project_name: '项目 ' + pid,
        brand_name: brandMarker,
        brand_evaluated: true,
        sampling_disclaimer: '供应商联网 API 采样，非消费端 App 真实排名，无跨引擎综合评分',
        composite_score: null,
        selected_comparison_group_id: 'cmp-group-' + pid,
        available_groups: [{
          comparison_group_id: 'cmp-group-' + pid,
          question_set_name: '核心品牌对比问集',
          version_number: 1,
          engine_count: 2,
          created_at: '2026-11-30T10:00:00+08:00',
        }],
        engines: [
          {
            engine_key: 'conn:2',
            engine_label: 'OpenAI 联网监测',
            provider: 'openai',
            provider_name: 'OpenAI Responses',
            model: 'gpt-4.1-mini',
            protocol_version: 'openai_responses_v1',
            locale: 'zh-CN',
            config_version: 'cfg_openai_v1',
            planned_count: 1,
            qualified_completed_count: 1,
            unknown_count: 0,
            no_search_count: 0,
            failed_count: 0,
          },
          {
            engine_key: 'conn:1',
            engine_label: '阿里云百炼千问',
            provider: 'dashscope',
            provider_name: '阿里云百炼（通义）',
            model: 'qwen3.5-plus',
            protocol_version: 'dashscope_responses_v1',
            locale: 'zh-CN',
            config_version: 'cfg_dashscope_v1',
            planned_count: 1,
            qualified_completed_count: 0,
            unknown_count: 1,
            no_search_count: 0,
            failed_count: 0,
          },
        ],
        questions: [{
          question_key: 'q1',
          question: brandMarker + '有哪些核心优势？',
          is_branded: true,
          brand_type: 'branded',
          intent_tier: 'purchase',
          cells: [
            {
              engine_key: 'conn:2',
              engine_label: 'OpenAI 联网监测',
              provider: 'openai',
              provider_name: 'OpenAI Responses',
              model: 'gpt-4.1-mini',
              protocol_version: 'openai_responses_v1',
              locale: 'zh-CN',
              config_version: 'cfg_openai_v1',
              run_id: 501,
              status: 'completed',
              outcome: 'qualified',
              qualified_completed: true,
              search_performed: true,
              search_call_count: 1,
              completed_at: '2026-11-30T10:01:00+08:00',
              answer_excerpt: brandMarker + '支持多引擎 BYOK 联网可见性采样与证据归档。',
              brand_mentioned: true,
              matched_brand_terms: [brandMarker],
              competitors_mentioned: ['友商甲'],
              retrieval_source_count: 2,
              answer_citation_count: 1,
              citation_status: 'verified',
              missing_reason: null,
            },
            {
              engine_key: 'conn:1',
              engine_label: '阿里云百炼千问',
              provider: 'dashscope',
              provider_name: '阿里云百炼（通义）',
              model: 'qwen3.5-plus',
              protocol_version: 'dashscope_responses_v1',
              locale: 'zh-CN',
              config_version: 'cfg_dashscope_v1',
              run_id: 502,
              status: 'reconciliation_required',
              outcome: 'unknown',
              qualified_completed: false,
              search_performed: false,
              search_call_count: 0,
              completed_at: null,
              answer_excerpt: null,
              brand_mentioned: null,
              matched_brand_terms: [],
              competitors_mentioned: [],
              retrieval_source_count: 0,
              answer_citation_count: 0,
              citation_status: 'not_qualified',
              missing_reason: '上游响应中断，结果待核对（可通过回执 GET 恢复，绝不自动重发）',
            },
          ],
        }],
      },
    };
  }

  const context = {
    console,
    URL,
    Date,
    Math,
    JSON,
    Number,
    String,
    Boolean,
    Array,
    Object,
    Promise,
    Error,
    RegExp,
    encodeURIComponent,
    setTimeout: () => 1,
    clearTimeout: () => {},
    localStorage: { getItem: () => null, setItem: () => {} },
    sessionStorage,
    document: {
      readyState: 'complete',
      addEventListener() {},
      querySelector(sel) { return nodes.get(sel) || null; },
      querySelectorAll() { return []; },
    },
    window: {
      GEO_VISIBILITY_CONFIG: {
        accountLoginUrl: '/login',
        accountUrl: '/#personal-settings',
        maxQuestions: 10,
        maxCohortQuestions: 20,
        maxSampleCount: 3,
        maxEnginesPerBatch: 4,
        dailyMaxCalls: 200,
      },
      location: { href: 'https://geo.example.test/visibility?project_id=11', hash: '#sec-new', reload() {} },
      history: { replaceState() {} },
      addEventListener() {},
    },
    async fetch(path, opts = {}) {
      const method = opts.method || 'GET';
      const parsedBody = opts.body ? JSON.parse(opts.body) : null;
      requests.push({ path, method, body: parsedBody, headers: opts.headers || {} });

      if (path === '/api/v1/auth/session-login') {
        const currentUser = JSON.parse(storage.get('geo_visibility_user'));
        return response({ accessToken: 'tok-live', user: currentUser, tenant: currentUser.tenant });
      }
      if (path.startsWith('/api/v1/projects?')) {
        return response({
          data: [
            { id: 11, name: '项目11', brand_name: '言及科技' },
            { id: 22, name: '项目22', brand_name: '松石工业' },
          ],
        });
      }
      if (path.startsWith('/api/v1/visibility/question-suggestions')) {
        return response({ data: [], source: 'project_profile' });
      }
      if (path.startsWith('/api/v1/visibility/question-sets?project_id=')) {
        const pid = Number(new URL(path, 'https://geo.example.test').searchParams.get('project_id'));
        return response({
          data: projectSets[pid] || [],
          current_config_preview: { configured: true, model: 'doubao-seed-2-0-lite', config_version: 'cfg_volces_v1' },
        });
      }
      if (path.startsWith('/api/v1/visibility/cohorts-summary')) {
        return response({ data: { cohorts: [], unversioned_runs_count: 0, brand_evaluated: true } });
      }
      if (path === '/api/v1/visibility/connections' && method === 'GET') {
        if (holdConnections) {
          return new Promise((res) => {
            deferredConnectionsQueue.push(() => res(response({
              data: JSON.parse(JSON.stringify(connectionsState)),
              providers: [],
              budget: { ...budgetState },
            })));
          });
        }
        return response({
          data: JSON.parse(JSON.stringify(connectionsState)),
          providers: [],
          budget: { ...budgetState },
        });
      }
      if (path === '/api/v1/visibility/connections' && method === 'POST') {
        const nextId = 3;
        const created = {
          id: nextId,
          selection_id: String(nextId),
          source: 'visibility_connection',
          provider: parsedBody.provider,
          provider_name: parsedBody.provider,
          label: parsedBody.label || '新建连接',
          base_url: parsedBody.base_url,
          model: parsedBody.model,
          key_preview: 'sk-...0003',
          locale: parsedBody.locale || 'zh-CN',
          region: parsedBody.region || null,
          protocol_version: parsedBody.provider + '_responses_v1',
          is_active: Boolean(parsedBody.is_active),
          revision: 1,
          read_only: false,
          config_version: 'cfg_new_v1',
          last_tested_at: null,
          last_test_status: null,
        };
        connectionsState.push(created);
        return response({ message: '监测连接已保存（尚未自动发起付费探针）。', data: created }, 201);
      }
      if (path.startsWith('/api/v1/visibility/connections/') && path.endsWith('/test') && method === 'POST') {
        if (probeOutcomeMode === 'unknown') {
          return response({
            ok: false,
            success: false,
            pending_reconciliation: true,
            status: 'unknown',
            message: '联网探针结果未知，为防止重复计费未自动重试；请核对供应商账单或稍后手动复测。',
          }, 503);
        }
        return response({ ok: true, success: true, status: 'passed', message: '官方联网搜索连接测试通过。' }, 200);
      }
      if (path.startsWith('/api/v1/visibility/connections/') && method === 'PATCH') {
        const id = Number(path.split('/').pop());
        const target = connectionsState.find((c) => Number(c.id) === id);
        if (target) {
          Object.assign(target, parsedBody);
          target.revision = (target.revision || 1) + 1;
        }
        return response({ message: '监测连接已更新。', data: target });
      }
      if (path.startsWith('/api/v1/visibility/connections/') && method === 'DELETE') {
        const id = Number(path.split('/').pop());
        connectionsState = connectionsState.filter((c) => Number(c.id) !== id);
        return response({ message: '监测连接已删除；既有历史监测记录与快照保留不变。' });
      }
      if (path.startsWith('/api/v1/visibility/comparison?')) {
        const pid = Number(new URL(path, 'https://geo.example.test').searchParams.get('project_id'));
        const marker = pid === 11 ? '言及科技P11' : '松石工业P22';
        if (holdComparisonForProject === pid) {
          return new Promise((res) => {
            deferredComparisonByProject.set(pid, () => res(response(makeComparisonPayload(pid, marker))));
          });
        }
        return response(makeComparisonPayload(pid, marker));
      }
      if (path === '/api/v1/visibility/runs/claim' && method === 'POST') {
        return response({ ok: true, request_key: parsedBody.request_key });
      }
      if (path === '/api/v1/visibility/runs' && method === 'POST') {
        return response({
          batch_id: 'batch-multi-1',
          comparison_group_id: 'cmp-group-11',
          question_count: 4,
          runs: [{ id: 701, status: 'pending', is_terminal: false }],
        }, 202);
      }
      if (path === '/api/v1/visibility/runs/seen' && method === 'POST') {
        return response({ ok: true });
      }
      if (path.startsWith('/api/v1/visibility/runs/')) {
        return response({ data: { id: 701, project_id: 11, status: 'pending', is_terminal: false, sources: [], search_queries: [] } });
      }
      return response({ configured: true, data: [], meta: { current_page: 1, last_page: 1, total: 0 } });
    },
  };
  context.globalThis = context;
  context.window.crypto = { randomUUID: () => 'uuid-fixed-1' };

  runInNewContext(mainSource, context);
  runInNewContext(mutatedEnginesSource || enginesSource, context);

  return {
    context,
    nodes,
    storage,
    requests,
    setBudget(next) { budgetState = { ...budgetState, ...next }; },
    setProbeMode(mode) { probeOutcomeMode = mode; },
    setHoldConnections(flag) { holdConnections = flag; },
    flushConnections() {
      while (deferredConnectionsQueue.length) {
        const fn = deferredConnectionsQueue.shift();
        fn();
      }
    },
    setHoldComparison(pid) { holdComparisonForProject = pid; },
    flushComparison(pid) {
      const fn = deferredComparisonByProject.get(pid);
      if (fn) {
        deferredComparisonByProject.delete(pid);
        fn();
      }
    },
  };
}

const flushMicrotasks = async () => {
  for (let i = 0; i < 8; i += 1) {
    await new Promise(setImmediate);
  }
};

// ── 1. 首屏加载连接列表、脱敏密钥展示、新增默认不启用且 0 自动探针 ──
const h = createHarness();
await flushMicrotasks();
await h.context.window.GEO_VISIBILITY_ENGINES.bootstrap();
await h.context.window.GEO_VISIBILITY_ENGINES.onProjectChange(11);
await flushMicrotasks();

const listHtml = h.nodes.get('#engineConnectionsListHost').innerHTML;
check('连接列表同时展示默认兼容槽位与新建的百炼/OpenAI 连接且仅显脱敏掩码',
  listHtml.includes('火山方舟（豆包 · 默认兼容槽）')
  && listHtml.includes('阿里云百炼千问')
  && listHtml.includes('OpenAI 联网监测')
  && listHtml.includes('sk-...4321')
  && listHtml.includes('sk-...9999'));
check('首屏加载绝不自动发起付费连接探针',
  !h.requests.some((r) => r.path.endsWith('/test')));

h.nodes.get('#toggleEngineConnFormBtn').trigger('click');
check('打开新增连接表单时「启用此监测连接」默认未勾选（不自动启用）',
  h.nodes.get('#engineConnectionForm').hidden === false
  && h.nodes.get('#engineConnIsActive').checked === false);

h.nodes.get('#engineConnProvider').value = 'openai';
h.nodes.get('#engineConnProvider').trigger('change');
h.nodes.get('#engineConnLabel').value = 'OpenAI 备用连接';
h.nodes.get('#engineConnModel').value = 'gpt-4.1';
h.nodes.get('#engineConnBaseUrl').value = 'https://api.openai.com/v1';
h.nodes.get('#engineConnApiKey').value = 'sk-test-new-openai-0003';
h.nodes.get('#engineConnectionForm').trigger('submit');
await flushMicrotasks();

const createReq = h.requests.find((r) => r.path === '/api/v1/visibility/connections' && r.method === 'POST');
check('保存新连接默认 is_active=false 且不自动发送 /test 探针',
  Boolean(createReq)
  && createReq.body.is_active === false
  && !h.requests.some((r) => r.path.endsWith('/test')));

// ── 2. 编辑连接修改地址不填新 Key 前端直接拦截；显式测试遇 503 未知绝不自动重试 ──
const clickTarget = (attr, val) => ({
  closest(selector) {
    return selector === `[${attr}]` ? { getAttribute: (k) => (k === attr ? String(val) : null) } : null;
  },
});

h.nodes.get('#engineConnectionsListHost').trigger('click', { target: clickTarget('data-conn-edit', 1) });
check('编辑已有连接时不回填旧明文密钥', h.nodes.get('#engineConnApiKey').value === '');
h.nodes.get('#engineConnBaseUrl').value = 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1';
const patchCountBefore = h.requests.filter((r) => r.method === 'PATCH').length;
h.nodes.get('#engineConnectionForm').trigger('submit');
await flushMicrotasks();
check('编辑连接修改接入地址但未填新 Key 时前端拦截且不发 PATCH',
  h.requests.filter((r) => r.method === 'PATCH').length === patchCountBefore
  && h.nodes.get('#engineConnectionMsg').textContent.includes('禁止沿用旧密钥'));

h.nodes.get('#cancelEngineConnEditBtn').trigger('click');

h.setProbeMode('unknown');
h.nodes.get('#engineConnectionsListHost').trigger('click', { target: clickTarget('data-conn-test', 1) });
await flushMicrotasks();
const probeReqs = h.requests.filter((r) => r.path === '/api/v1/visibility/connections/1/test');
check('显式点击连接探针返回 503 未知时仅发送 1 次请求，绝不自动重试',
  probeReqs.length === 1
  && h.nodes.get('#engineConnectionMsg').textContent.includes('未自动重试'));

// ── 3. 多引擎勾选与实时预算冻结（问题数 × 引擎数 × 重复采样次数 = 总计划调用数）──
// 当前默认选中首个活跃连接 legacy:visibility；再勾选连接 1（百炼）与连接 2（OpenAI），取消 legacy:visibility → 共 2 个引擎
h.nodes.get('#cohortEnginePickerHost').trigger('change', {
  target: { checked: false, getAttribute: (k) => (k === 'data-engine-select' ? 'legacy:visibility' : null) },
});
h.nodes.get('#cohortEnginePickerHost').trigger('change', {
  target: { checked: true, getAttribute: (k) => (k === 'data-engine-select' ? '1' : null) },
});
h.nodes.get('#cohortEnginePickerHost').trigger('change', {
  target: { checked: true, getAttribute: (k) => (k === 'data-engine-select' ? '2' : null) },
});

// 2 题 × 2 引擎 × 2 次采样 = 8 > 今日剩余硬上限 5 → 必须禁用确认框与提交按钮！
h.nodes.get('#cohortSampleCount').value = '2';
h.nodes.get('#cohortSampleCount').trigger('change');
check('实时预算计算 2 × 2 × 2 = 8 超出今日剩余 5 时告警并禁用提交',
  h.nodes.get('#cohortBudgetPreview').innerHTML.includes('问题数 2 × 引擎数 2 × 重复采样次数 2 = 总计划调用数 8')
  && h.nodes.get('#cohortBudgetPreview').classList.contains('gv-budget-over')
  && h.nodes.get('#cohortBudgetConfirmed').disabled === true
  && h.nodes.get('#cohortSubmitBtn').disabled === true);

// 自由提问区：填写 3 个问题 × 2 引擎 = 6 > 5，同样禁用 #submitBtn
h.nodes.get('#questions').value = '问题一？\n问题二？\n问题三？';
h.nodes.get('#questions').trigger('input');
check('自由提问实时计算 3 × 2 × 1 = 6 超出今日剩余 5 时禁用 #submitBtn',
  h.nodes.get('#freeRunBudgetPreview').innerHTML.includes('问题数 3 × 引擎数 2 × 重复采样次数 1 = 总计划调用数 6')
  && h.nodes.get('#submitBtn').disabled === true);

// 调回 sample_count = 1（2 题 × 2 引擎 × 1 次采样 = 4 ≤ 5）：允许勾选确认并提交 connection_ids=['1','2']
h.nodes.get('#cohortSampleCount').value = '1';
h.nodes.get('#cohortSampleCount').trigger('change');
check('预算降至 2 × 2 × 1 = 4 ≤ 5 时解除超额锁定',
  h.nodes.get('#cohortBudgetPreview').innerHTML.includes('问题数 2 × 引擎数 2 × 重复采样次数 1 = 总计划调用数 4')
  && !h.nodes.get('#cohortBudgetPreview').classList.contains('gv-budget-over')
  && h.nodes.get('#cohortBudgetConfirmed').disabled === false);

h.nodes.get('#cohortBudgetConfirmed').checked = true;
h.nodes.get('#cohortBudgetConfirmed').trigger('change');
check('勾选预算确认框后启用固定问集多引擎提交按钮', h.nodes.get('#cohortSubmitBtn').disabled === false);

h.nodes.get('#cohortRunForm').trigger('submit');
await flushMicrotasks();

const cohortRunPost = h.requests.find((r) => r.path === '/api/v1/visibility/runs' && r.method === 'POST');
check('多引擎固定问集提交携带 connection_ids 与精确冻结上限 budget_max_runs=4',
  Boolean(cohortRunPost)
  && JSON.stringify(cohortRunPost.body.connection_ids) === JSON.stringify(['1', '2'])
  && cohortRunPost.body.budget_max_runs === 4);

// ── 4. 同问题多引擎并排对比渲染契约（无跨引擎综合评分、醒目采样声明、双列计数与故障隔离展示）──
const cmpHtml = h.nodes.get('#multiEngineComparisonHost').innerHTML;
check('并排对比醒目标注供应商联网 API 采样声明且不渲染任何跨引擎综合评分',
  cmpHtml.includes('供应商联网 API 采样（非消费端 App 排名）')
  && cmpHtml.includes('无跨引擎综合评分')
  && !cmpHtml.includes('综合总分：')
  && !cmpHtml.includes('composite_score'));
check('并排对比同时展示已完成引擎（正文引用 1 条 / 检索参考 2 条）与待核对引擎（不伪造未提及）',
  cmpHtml.includes('OpenAI 联网监测')
  && cmpHtml.includes('正文引用 1 条')
  && cmpHtml.includes('检索参考 2 条')
  && cmpHtml.includes('提及本品牌')
  && cmpHtml.includes('阿里云百炼千问')
  && cmpHtml.includes('待核对（未知不重发）')
  && cmpHtml.includes('缺失/异常样本不判定「品牌未提及」'));

// ── 5. 切项目、切账号与编辑连接表单时的迟到响应守卫 ──
h.setHoldComparison(11);
h.context.window.GEO_VISIBILITY_ENGINES.loadComparison(11);
// 在项目 11 的对比请求尚未返回时切换到项目 22
h.nodes.get('#projectId').value = '22';
h.nodes.get('#projectId').trigger('change');
await flushMicrotasks();
check('切换到项目 22 后展示项目 22 的并排对比',
  h.nodes.get('#multiEngineComparisonHost').innerHTML.includes('松石工业P22'));

// 此时项目 11 的慢响应迟到返回：必须被丢弃，不能污染项目 22 视图
h.flushComparison(11);
await flushMicrotasks();
check('项目 11 的迟到对比响应被丢弃，不覆盖项目 22',
  h.nodes.get('#multiEngineComparisonHost').innerHTML.includes('松石工业P22')
  && !h.nodes.get('#multiEngineComparisonHost').innerHTML.includes('言及科技P11'));

// 编辑连接表单中途后台连接列表慢响应返回：不得覆盖用户未保存的输入
h.nodes.get('#engineConnectionsListHost').trigger('click', { target: clickTarget('data-conn-edit', 1) });
h.setHoldConnections(true);
h.context.window.GEO_VISIBILITY_ENGINES.loadConnections({ silent: true });
h.nodes.get('#engineConnModel').value = 'qwen3-max-unsaved-draft';
h.nodes.get('#engineConnectionForm').trigger('input');
h.flushConnections();
await flushMicrotasks();
check('用户在编辑连接表单输入草稿后，后台迟到连接列表刷新不会覆盖未保存的 model 输入',
  h.nodes.get('#engineConnModel').value === 'qwen3-max-unsaved-draft');
h.setHoldConnections(false);

// 切换工作区账号后，在途的旧账号连接列表响应被丢弃
h.setHoldConnections(true);
h.context.window.GEO_VISIBILITY_ENGINES.loadConnections({ silent: true });
h.storage.set('geo_visibility_user', JSON.stringify({
  id: 202,
  name: '另一工作区用户',
  tenant: { id: 99, subdomain: 'tenant-other' },
}));
h.setBudget({ remaining_today: 188 });
h.flushConnections();
await flushMicrotasks();
check('切换工作区账号后丢弃旧账号在途连接响应（不把新预算写进旧视图）',
  !h.nodes.get('#engineDailyBudgetBanner').innerHTML.includes('剩余 188'));

// ── 6. 内存移除守卫后的反向污染对照断言（证明上述守卫测试真实有效，非假阳性）──
const unguardedSource = enginesSource
  .replace(/\/\* GUARD_COMPARISON_RESPONSE_START \*\/[\s\S]*?\/\* GUARD_COMPARISON_RESPONSE_END \*\//, '')
  .replace(
    /\/\* GUARD_FORM_MUTATION_START \*\/[\s\S]*?\/\* GUARD_FORM_MUTATION_END \*\//,
    'if (state.formOpen && state.editingId !== null) { var latestEditing = findConnectionByRawId(state.editingId); if (latestEditing) { populateConnectionFormForEdit(latestEditing, true); } }',
  );

assert.notEqual(unguardedSource, enginesSource, '反向对照必须真实移除源码中的守卫块');

const negativeH = createHarness({ mutatedEnginesSource: unguardedSource });
await flushMicrotasks();
await negativeH.context.window.GEO_VISIBILITY_ENGINES.bootstrap();
await negativeH.context.window.GEO_VISIBILITY_ENGINES.onProjectChange(11);
await flushMicrotasks();

// 对照 A：移除对比守卫后，项目 11 迟到响应会污染项目 22
negativeH.setHoldComparison(11);
negativeH.context.window.GEO_VISIBILITY_ENGINES.loadComparison(11);
negativeH.nodes.get('#projectId').value = '22';
negativeH.nodes.get('#projectId').trigger('change');
await flushMicrotasks();
negativeH.flushComparison(11);
await flushMicrotasks();
check('反向对照（移除对比请求守卫后）：项目 11 迟到响应果然污染了项目 22 视图',
  negativeH.nodes.get('#multiEngineComparisonHost').innerHTML.includes('言及科技P11'));

// 对照 B：移除表单改动守卫后，后台连接刷新会覆盖未保存草稿
negativeH.nodes.get('#engineConnectionsListHost').trigger('click', { target: clickTarget('data-conn-edit', 1) });
negativeH.setHoldConnections(true);
negativeH.context.window.GEO_VISIBILITY_ENGINES.loadConnections({ silent: true });
negativeH.nodes.get('#engineConnModel').value = 'qwen3-max-unsaved-draft';
negativeH.nodes.get('#engineConnectionForm').trigger('input');
negativeH.flushConnections();
await flushMicrotasks();
check('反向对照（移除表单改动守卫后）：后台连接刷新果然覆盖了未保存的 model 草稿',
  negativeH.nodes.get('#engineConnModel').value === 'qwen3.5-plus');

console.log(`\n✓ 全部通过：${checks} 项断言\n`);
