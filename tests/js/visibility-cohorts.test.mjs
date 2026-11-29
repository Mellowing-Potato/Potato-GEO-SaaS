#!/usr/bin/env node
/**
 * GEO-07 前端固定回归：固定问集编辑与分层标注、预算样本数预览、
 * 切项目丢弃迟到响应、跨表单重复提交互斥与同口径分母概览/导出。
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import { runInNewContext } from 'node:vm';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const source = readFileSync(resolve(ROOT, 'public/geo-visibility.js'), 'utf8');
const blade = readFileSync(resolve(ROOT, 'resources/views/visibility.blade.php'), 'utf8');

let checks = 0;
function check(label, condition) {
  checks += 1;
  assert.ok(condition, label);
  console.log('  ✓ ' + label);
}

function response(body, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    blob: async () => ({ size: JSON.stringify(body).length }),
  };
}

function makeElement(id = '') {
  const listeners = new Map();
  return {
    id,
    value: '',
    innerHTML: '',
    textContent: '',
    className: '',
    disabled: false,
    hidden: false,
    checked: false,
    listeners,
    addEventListener(type, fn) {
      listeners.set(type, fn);
    },
    trigger(type, event = {}) {
      const fn = listeners.get(type);
      if (fn) fn({ preventDefault() {}, ...event });
    },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    focus() {},
  };
}

const elementIds = [
  'newRunForm', 'formMsg', 'projectId', 'questions', 'submitBtn', 'suggestionList',
  'suggestionHint', 'questionCount', 'runDetailHost', 'downloadMd', 'downloadHtml',
  'runListBody', 'runListPager', 'monitoringConfigNotice',
  'cohortsSummaryPanel', 'summaryProjectId', 'refreshCohortsBtn', 'cohortsSummaryHost',
  'cohortRunPanel', 'cohortRunForm', 'cohortProjectId', 'cohortSetSelect', 'cohortVersionSelect',
  'cohortSampleCount', 'cohortBudgetPreview', 'cohortBudgetConfirmed', 'cohortBudgetConfirmLabel', 'cohortSubmitBtn',
  'questionSetPanel', 'editorSetSelect', 'newQuestionSetBtn', 'importSuggestionsToSetBtn', 'addQuestionSetItemBtn',
  'editorVersionInfo', 'questionSetMsg', 'questionSetForm', 'questionSetName', 'questionSetLocale',
  'questionSetItemsHost', 'questionSetCountHelp', 'questionSetConfirmed', 'saveQuestionSetBtn',
];

const nodes = new Map(elementIds.map((id) => ['#' + id, makeElement(id)]));
nodes.get('#cohortSampleCount').value = '1';
nodes.get('#questionSetLocale').value = 'zh-CN';

const storage = new Map();
storage.set('geo_visibility_user', JSON.stringify({ id: 101, tenant: { id: 11, subdomain: 'tenant-geo07' } }));
const sessionStorage = {
  get length() { return storage.size; },
  key(index) { return [...storage.keys()][index] ?? null; },
  getItem(key) { return storage.has(key) ? storage.get(key) : null; },
  setItem(key, value) { storage.set(key, String(value)); },
  removeItem(key) { storage.delete(key); },
};

const requests = [];
const deferredQuestionSets = new Map();
const deferredSummaries = new Map();
const deferredCohortSaves = [];
const deferredRunPosts = [];
const downloads = [];

let project11Sets = [];
let project22Sets = [{
  id: 2201,
  project_id: 22,
  name: '项目22专属问集',
  locale: 'zh-CN',
  status: 'active',
  current_version_id: 2210,
  latest_version_number: 1,
  current_version: {
    id: 2210,
    question_set_id: 2201,
    version_number: 1,
    locale: 'zh-CN',
    question_count: 2,
    branded_count: 1,
    unbranded_count: 1,
    items: [
      { id: 1, sort_order: 0, item_key: 'p22_b1', question: '云杉ERP适合哪些行业？', is_branded: true, brand_type: 'branded', intent_tier: 'research', priority: 'P0' },
      { id: 2, sort_order: 1, item_key: 'p22_u1', question: '制造业ERP选型推荐哪家？', is_branded: false, brand_type: 'unbranded', intent_tier: 'purchase', priority: 'P0' },
    ],
  },
  versions: [{
    id: 2210,
    question_set_id: 2201,
    version_number: 1,
    locale: 'zh-CN',
    question_count: 2,
    branded_count: 1,
    unbranded_count: 1,
  }],
}];

let deferProject11 = false;
let deferSave = false;
let deferRunPost = false;
let runPostErrorStatus = null;

function fakeFetch(path, options = {}) {
  const method = options.method || 'GET';
  requests.push({ path, method, body: options.body, headers: options.headers || {} });

  if (path === '/api/v1/projects?per_page=100') {
    return Promise.resolve(response({
      data: [
        { id: 11, name: '青松工业软件', brand_name: '青松智造' },
        { id: 22, name: '云杉企业管理', brand_name: '云杉ERP' },
      ],
    }));
  }

  if (path.startsWith('/api/v1/visibility/question-suggestions?project_id=')) {
    const pid = Number(new URL(path, 'https://app.example.test').searchParams.get('project_id'));
    return Promise.resolve(response({
      source: 'intent_report',
      incurs_charge: false,
      requires_user_confirmation: true,
      data: pid === 11 ? [
        { question: '青松智造是做什么的？', cluster: '品牌认知', priority: 'P0', suggested_brand_type: 'branded', suggested_intent_tier: 'research' },
        { question: '离散制造MES与传统看板相比有什么区别？', cluster: '对比评测', priority: 'P1', suggested_brand_type: 'unbranded', suggested_intent_tier: 'comparison' },
        { question: '中小型工厂MES系统推荐哪些服务商？', cluster: '选型购买', priority: 'P0', suggested_brand_type: 'unbranded', suggested_intent_tier: 'purchase' },
      ] : [],
    }));
  }

  if (method === 'GET' && path.startsWith('/api/v1/visibility/question-sets?project_id=')) {
    const pid = Number(new URL(path, 'https://app.example.test').searchParams.get('project_id'));
    if (pid === 11 && deferProject11) {
      return new Promise((res) => deferredQuestionSets.set(11, (payload) => res(response(payload))));
    }
    return Promise.resolve(response({
      data: pid === 11 ? project11Sets : project22Sets,
      limits: { max_questions: 20, default_sample_count: 1, max_sample_count: 3 },
      current_config_preview: {
        configured: true,
        provider: 'volces',
        model: 'doubao-seed-cohort-v1',
        locale: 'zh-CN',
        config_version: 'cfg_1122334455667788',
      },
    }));
  }

  if (method === 'GET' && /^\/api\/v1\/visibility\/question-sets\/\d+/.test(path)) {
    const setId = Number(path.split('/')[5].split('?')[0]);
    const found = [...project11Sets, ...project22Sets].find((s) => s.id === setId);
    return Promise.resolve(found ? response({ data: found }) : response({ message: 'Not Found' }, 404));
  }

  if ((method === 'POST' || method === 'PATCH') && path.startsWith('/api/v1/visibility/question-sets')) {
    const parsed = JSON.parse(options.body || '{}');
    const buildSaved = () => {
      if (method === 'POST') {
        const saved = {
          id: 1101,
          project_id: parsed.project_id,
          name: parsed.name,
          locale: parsed.locale || 'zh-CN',
          status: 'active',
          current_version_id: 1110,
          latest_version_number: 1,
          current_version: {
            id: 1110,
            question_set_id: 1101,
            version_number: 1,
            locale: parsed.locale || 'zh-CN',
            question_count: parsed.items.length,
            branded_count: parsed.items.filter((i) => i.brand_type === 'branded').length,
            unbranded_count: parsed.items.filter((i) => i.brand_type !== 'branded').length,
            items: parsed.items.map((it, idx) => ({
              id: idx + 1,
              sort_order: idx,
              item_key: it.item_key || ('q_k' + (idx + 1)),
              question: it.question,
              is_branded: it.brand_type === 'branded',
              brand_type: it.brand_type,
              intent_tier: it.intent_tier,
              priority: it.priority,
            })),
          },
        };
        saved.versions = [saved.current_version];
        project11Sets = [saved];
        return { message: '固定问集已保存为不可变版本 v1。', version_created: true, data: saved };
      }
      const prev = project11Sets[0];
      const nextVer = {
        id: 1111,
        question_set_id: prev.id,
        version_number: 2,
        locale: parsed.locale || 'zh-CN',
        question_count: parsed.items.length,
        branded_count: parsed.items.filter((i) => i.brand_type === 'branded').length,
        unbranded_count: parsed.items.filter((i) => i.brand_type !== 'branded').length,
        items: parsed.items.map((it, idx) => ({
          id: 20 + idx,
          sort_order: idx,
          item_key: it.item_key || ('q_v2_' + idx),
          question: it.question,
          is_branded: it.brand_type === 'branded',
          brand_type: it.brand_type,
          intent_tier: it.intent_tier,
          priority: it.priority,
        })),
      };
      const updated = {
        ...prev,
        name: parsed.name || prev.name,
        current_version_id: 1111,
        latest_version_number: 2,
        current_version: nextVer,
        versions: [nextVer, ...prev.versions],
      };
      project11Sets = [updated];
      return { message: '已生成新的不可变问集版本 v2，历史版本保持不变。', version_created: true, data: updated };
    };

    if (deferSave) {
      return new Promise((res) => deferredCohortSaves.push(() => res(response(buildSaved(), method === 'POST' ? 201 : 200))));
    }
    return Promise.resolve(response(buildSaved(), method === 'POST' ? 201 : 200));
  }

  if (method === 'GET' && path.startsWith('/api/v1/visibility/cohorts-summary?project_id=')) {
    const pid = Number(new URL(path, 'https://app.example.test').searchParams.get('project_id'));
    if (pid === 11 && deferProject11) {
      return new Promise((res) => deferredSummaries.set(11, (payload) => res(response(payload))));
    }
    if (pid === 22) {
      return Promise.resolve(response({
        data: {
          project_id: 22,
          brand_evaluated: true,
          unversioned_runs_count: 2,
          cohorts: [
            {
              cohort_key: '2210:cfg_model_a',
              question_set_id: 2201,
              question_set_name: '项目22专属问集',
              question_set_version_id: 2210,
              version_number: 1,
              locale: 'zh-CN',
              config_version: 'cfg_model_a',
              provider: 'volces',
              model: 'doubao-seed-a',
              batch_count: 2,
              denominator: {
                planned_count: 6,
                qualified_completed_count: 4,
                failed_count: 1,
                unknown_count: 1,
                in_progress_count: 0,
                missing_count: 2,
                coverage_rate: 0.6667,
                missing_rate: 0.3333,
              },
              by_brand_hint: {
                branded: { planned_count: 2, qualified_completed_count: 2, failed_count: 0, unknown_count: 0, brand_mentioned_count: 2, brand_mention_rate: 1.0 },
                unbranded: { planned_count: 4, qualified_completed_count: 2, failed_count: 1, unknown_count: 1, brand_mentioned_count: 1, brand_mention_rate: 0.5 },
              },
              by_intent_tier: {
                research: { planned_count: 2, qualified_completed_count: 2, failed_count: 0, unknown_count: 0, brand_mentioned_count: 2, brand_mention_rate: 1.0 },
                comparison: { planned_count: 2, qualified_completed_count: 1, failed_count: 1, unknown_count: 0, brand_mentioned_count: 1, brand_mention_rate: 1.0 },
                purchase: { planned_count: 2, qualified_completed_count: 1, failed_count: 0, unknown_count: 1, brand_mentioned_count: 0, brand_mention_rate: 0.0 },
              },
              batches: [{
                batch_id: 'batch-p22-r2',
                created_at: '2026-11-29T12:00:00+08:00',
                planned_samples: 3,
                denominator: { planned_count: 6, qualified_completed_count: 4, failed_count: 1, unknown_count: 1, coverage_rate: 0.6667, missing_rate: 0.3333 },
                by_brand_hint: {
                  branded: { brand_mention_rate: 1.0 },
                  unbranded: { brand_mention_rate: 0.5 },
                },
              }],
            },
            {
              cohort_key: '2211:cfg_model_a',
              question_set_id: 2201,
              question_set_name: '项目22专属问集',
              question_set_version_id: 2211,
              version_number: 2,
              locale: 'zh-CN',
              config_version: 'cfg_model_a',
              provider: 'volces',
              model: 'doubao-seed-a',
              batch_count: 1,
              denominator: { planned_count: 2, qualified_completed_count: 2, failed_count: 0, unknown_count: 0, coverage_rate: 1.0, missing_rate: 0.0 },
              by_brand_hint: {
                branded: { planned_count: 0, qualified_completed_count: 0, failed_count: 0, unknown_count: 0, brand_mentioned_count: 0, brand_mention_rate: null },
                unbranded: { planned_count: 2, qualified_completed_count: 2, failed_count: 0, unknown_count: 0, brand_mentioned_count: 1, brand_mention_rate: 0.5 },
              },
              by_intent_tier: {
                research: { planned_count: 0, qualified_completed_count: 0, failed_count: 0, unknown_count: 0, brand_mentioned_count: 0, brand_mention_rate: null },
                comparison: { planned_count: 0, qualified_completed_count: 0, failed_count: 0, unknown_count: 0, brand_mentioned_count: 0, brand_mention_rate: null },
                purchase: { planned_count: 2, qualified_completed_count: 2, failed_count: 0, unknown_count: 0, brand_mentioned_count: 1, brand_mention_rate: 0.5 },
              },
              batches: [],
            },
          ],
        },
      }));
    }
    return Promise.resolve(response({
      data: { project_id: pid, brand_evaluated: true, unversioned_runs_count: 0, cohorts: [] },
    }));
  }

  if (path === '/api/v1/visibility/runs/claim') {
    return Promise.resolve(response({ ok: true, request_key: JSON.parse(options.body).request_key }));
  }
  if (path === '/api/v1/visibility/runs/seen') {
    return Promise.resolve(response({ ok: true }));
  }
  if (method === 'POST' && path === '/api/v1/visibility/runs') {
    if (runPostErrorStatus) {
      return Promise.resolve(response({ message: '网关暂时不可用' }, runPostErrorStatus));
    }
    if (deferRunPost) {
      return new Promise((res) => deferredRunPosts.push((payload, status = 202) => res(response(payload, status))));
    }
    return Promise.resolve(response({
      batch_id: 'batch-cohort-ok',
      question_count: 9,
      runs: [{ id: 901, batch_id: 'batch-cohort-ok', project_id: 11, status: 'pending', is_terminal: false }],
    }, 202));
  }

  if (path.startsWith('/api/v1/visibility/batches/')) {
    return Promise.resolve(response('csv-or-json-bytes'));
  }

  if (path.startsWith('/api/v1/visibility/runs?per_page=')) {
    return Promise.resolve(response({ configured: true, data: [], meta: { current_page: 1, last_page: 1, total: 0 } }));
  }

  return Promise.resolve(response({ data: [] }));
}

const browser = {
  console, Math, Date, Promise,
  setTimeout: () => 1,
  clearTimeout: () => {},
  URL: Object.assign(URL, {
    createObjectURL: () => 'blob:geo07-export',
    revokeObjectURL: () => {},
  }),
  sessionStorage,
  localStorage: { getItem() { return null; }, setItem() {} },
  fetch: fakeFetch,
  document: {
    readyState: 'loading',
    addEventListener() {},
    querySelector(selector) { return nodes.get(selector) || null; },
    querySelectorAll() { return []; },
    createElement() {
      return {
        href: '',
        download: '',
        click() { downloads.push({ href: this.href, download: this.download }); },
        remove() {},
      };
    },
    body: { appendChild() {} },
  },
  window: {
    location: { href: 'https://app.example.test/visibility?project_id=11#sec-new', hash: '#sec-new' },
    history: { replaceState() {} },
    addEventListener() {},
    GEO_VISIBILITY_CONFIG: { maxQuestions: 10, maxCohortQuestions: 20, maxSampleCount: 3 },
  },
};

const instrumented = source.replace(
  "  if (document.readyState === 'loading') {",
  "  window.test = { bindForm, bindCohortPanels, loadList, loadProjectChoices, downloadBatchExport };\n  if (document.readyState === 'loading') {",
);
runInNewContext(instrumented, browser);
browser.window.test.bindForm();
browser.window.test.bindCohortPanels();

const flush = async (turns = 6) => {
  for (let i = 0; i < turns; i += 1) await new Promise(setImmediate);
};

console.log('\nGEO-07 · 固定问集、预算预览、迟到响应隔离与分母概览\n');

check('模板挂载固定问集管理、可比采样与同口径分母概览三大区块',
  blade.includes('id="cohortRunForm"')
  && blade.includes('id="questionSetForm"')
  && blade.includes('id="cohortsSummaryPanel"'));

await browser.window.test.loadList();
await browser.window.test.loadProjectChoices();
await flush();

check('初始加载同步当前项目 11 到三个项目选择器',
  nodes.get('#projectId').value === '11'
  && nodes.get('#cohortProjectId').value === '11'
  && nodes.get('#summaryProjectId').value === '11');

// 1. 导入候选问题仅生成待确认草稿，未勾选人工确认前禁止保存。
nodes.get('#importSuggestionsToSetBtn').trigger('click');
check('导入候选问题不会自动发送保存请求',
  !requests.some((r) => r.method === 'POST' && r.path === '/api/v1/visibility/question-sets'));
check('导入后保留品牌词与意图分层标注并统计各层数量',
  nodes.get('#questionSetCountHelp').textContent.includes('已配置 3 / 20 题')
  && nodes.get('#questionSetCountHelp').textContent.includes('含品牌词 1 · 非品牌词 2')
  && nodes.get('#questionSetCountHelp').textContent.includes('研究 1 / 对比 1 / 购买 1'));
check('未勾选人工确认时保存按钮保持禁用',
  nodes.get('#questionSetConfirmed').checked === false && nodes.get('#saveQuestionSetBtn').disabled === true);

// 修改第 2 题意图分层为 purchase，勾选确认后提交并验证保存防双击。
nodes.get('#questionSetItemsHost').trigger('change', {
  target: {
    value: 'purchase',
    getAttribute(attr) {
      if (attr === 'data-draft-field') return 'intent_tier';
      if (attr === 'data-draft-index') return '1';
      return null;
    },
  },
});
check('修改分层标注后实时更新研究/对比/购买计数',
  nodes.get('#questionSetCountHelp').textContent.includes('研究 1 / 对比 0 / 购买 2'));

deferSave = true;
nodes.get('#questionSetConfirmed').checked = true;
nodes.get('#questionSetConfirmed').trigger('change');
check('勾选人工确认后启用问集保存按钮', nodes.get('#saveQuestionSetBtn').disabled === false);
nodes.get('#questionSetForm').trigger('submit');
nodes.get('#questionSetForm').trigger('submit');
check('问集保存在途时重复点击只发一次 POST',
  requests.filter((r) => r.method === 'POST' && r.path === '/api/v1/visibility/question-sets').length === 1);
deferredCohortSaves.shift()();
deferSave = false;
await flush();

check('保存成功后自动加载 v1 固定问集并展示默认采样预算（3 题 × 1 次 = 3）',
  nodes.get('#cohortSetSelect').value === '1101'
  && nodes.get('#cohortVersionSelect').value === '1110'
  && nodes.get('#cohortBudgetPreview').innerHTML.includes('3 题 × 1 次采样 = 3 次独立联网监测')
  && nodes.get('#cohortBudgetPreview').innerHTML.includes('cfg_1122334455667788'));

// 2. 编辑既有问集题目文本后保存为 v2，保留原 item_key。
nodes.get('#editorSetSelect').value = '1101';
nodes.get('#editorSetSelect').trigger('change');
await flush();
nodes.get('#questionSetItemsHost').trigger('input', {
  target: {
    value: '2026年离散制造MES与传统看板相比有哪些核心差异？',
    getAttribute(attr) {
      if (attr === 'data-draft-field') return 'question';
      if (attr === 'data-draft-index') return '1';
      return null;
    },
  },
});
nodes.get('#questionSetConfirmed').checked = true;
nodes.get('#questionSetConfirmed').trigger('change');
nodes.get('#questionSetForm').trigger('submit');
await flush();

const patchReq = requests.find((r) => r.method === 'PATCH' && r.path === '/api/v1/visibility/question-sets/1101');
const patchedBody = JSON.parse(patchReq.body);
check('修改题目后走 PATCH 升至不可变版本 v2 且保留稳定 item_key',
  Boolean(patchReq)
  && patchedBody.items[1].item_key === 'q_k2'
  && nodes.get('#cohortVersionSelect').value === '1111'
  && nodes.get('#cohortVersionSelect').innerHTML.includes('v2')
  && nodes.get('#cohortVersionSelect').innerHTML.includes('v1'));

// 3. 调整重复采样次数为 3 次：自动取消旧预算确认并重算 3 × 3 = 9 次总样本预算。
nodes.get('#cohortBudgetConfirmed').checked = true;
nodes.get('#cohortBudgetConfirmed').trigger('change');
check('勾选预算确认后启用可比采样提交按钮', nodes.get('#cohortSubmitBtn').disabled === false);

nodes.get('#cohortSampleCount').value = '3';
nodes.get('#cohortSampleCount').trigger('change');
check('修改重复采样次数立即取消预算确认并重算 3 × 3 = 9 次总调用',
  nodes.get('#cohortBudgetConfirmed').checked === false
  && nodes.get('#cohortSubmitBtn').disabled === true
  && nodes.get('#cohortBudgetPreview').innerHTML.includes('3 题 × 3 次采样 = 9 次独立联网监测')
  && nodes.get('#cohortBudgetPreview').innerHTML.includes('含品牌词 3 次 · 非品牌词 6 次'));

// 4. 重复提交与自由提问跨表单互斥 + 5xx 未决幂等键保护。
runPostErrorStatus = 503;
nodes.get('#cohortBudgetConfirmed').checked = true;
nodes.get('#cohortBudgetConfirmed').trigger('change');
nodes.get('#cohortRunForm').trigger('submit');
await flush();
const firstCohortPaid = requests.filter((r) => r.method === 'POST' && r.path === '/api/v1/visibility/runs');
check('503 网关未知结果展示安全待确认文案且不泄露问题文本到 sessionStorage',
  firstCohortPaid.length === 1
  && nodes.get('#formMsg').textContent.includes('不会重复执行')
  && [...storage.values()].every((v) => !v.includes('青松智造')));

runPostErrorStatus = null;
deferRunPost = true;
nodes.get('#questions').value = '自由提问试图并发抢跑';
nodes.get('#cohortRunForm').trigger('submit');
nodes.get('#cohortRunForm').trigger('submit');
nodes.get('#newRunForm').trigger('submit');
await flush();

const allPaidPosts = requests.filter((r) => r.method === 'POST' && r.path === '/api/v1/visibility/runs');
const secondPostPayload = JSON.parse(allPaidPosts[1].body);
check('可比采样在途时拦截自身双击与自由提问表单并发提交，且重试复用同一 X-Idempotency-Key',
  allPaidPosts.length === 2
  && allPaidPosts[0].headers['X-Idempotency-Key'] === allPaidPosts[1].headers['X-Idempotency-Key']
  && secondPostPayload.question_set_version_id === 1111
  && secondPostPayload.sample_count === 3
  && secondPostPayload.budget_confirmed === true
  && secondPostPayload.budget_max_runs === 9);

deferredRunPosts.shift()({
  batch_id: 'batch-p11-cohort',
  question_count: 9,
  runs: [{ id: 501, batch_id: 'batch-p11-cohort', project_id: 11, status: 'pending', is_terminal: false }],
});
deferRunPost = false;
await flush(8);
check('可比采样送达确认后释放未决键并复位预算勾选框',
  nodes.get('#cohortBudgetConfirmed').checked === false);

// 5. 切项目丢弃迟到响应 + 分母概览不混算不同版本 + 导出本轮分母明细。
deferProject11 = true;
nodes.get('#projectId').value = '11';
nodes.get('#projectId').trigger('change');
check('已挂起项目 11 的问集与概览请求', deferredQuestionSets.has(11) && deferredSummaries.has(11));

// 立即切到项目 22 并先完成项目 22 的响应。
nodes.get('#projectId').value = '22';
nodes.get('#projectId').trigger('change');
await flush();

// 随后项目 11 的迟到响应返回，必须被彻底丢弃。
deferredQuestionSets.get(11)({
  data: project11Sets,
  current_config_preview: { configured: true, provider: 'volces', model: 'late-old-model', config_version: 'cfg_late_old' },
});
deferredSummaries.get(11)({
  data: {
    project_id: 11,
    brand_evaluated: true,
    unversioned_runs_count: 0,
    cohorts: [{
      cohort_key: '1110:cfg_late_old',
      question_set_name: '迟到旧项目问集不应出现',
      question_set_version_id: 1110,
      version_number: 1,
      config_version: 'cfg_late_old',
      batch_count: 1,
      denominator: { planned_count: 99, qualified_completed_count: 99, failed_count: 0, unknown_count: 0 },
      by_brand_hint: { branded: {}, unbranded: {} },
      by_intent_tier: { research: {}, comparison: {}, purchase: {} },
      batches: [],
    }],
  },
});
await flush();

const summaryHtml = nodes.get('#cohortsSummaryHost').innerHTML;
check('切换项目后彻底丢弃上一项目的迟到问集与迟到分母概览响应',
  nodes.get('#cohortSetSelect').value === '2201'
  && !nodes.get('#cohortBudgetPreview').innerHTML.includes('cfg_late_old')
  && !summaryHtml.includes('迟到旧项目问集不应出现'));

check('同口径概览按 (问集版本 + 配置版本) 独立拆卡，不混算 v1 与 v2',
  summaryHtml.includes('data-cohort-key="2210:cfg_model_a"')
  && summaryHtml.includes('data-cohort-key="2211:cfg_model_a"'));

check('分母概览清晰展示计划样本、合格分母、失败、待核对、缺失率及品牌/非品牌独立提及率',
  summaryHtml.includes('66.7%')
  && summaryHtml.includes('33.3%')
  && summaryHtml.includes('50.0%')
  && summaryHtml.includes('100.0%')
  && summaryHtml.includes('另有 2 条自由提问运行记录'));

// 点击导出按钮触发受鉴权批次导出端点。
nodes.get('#cohortsSummaryHost').trigger('click', {
  target: {
    closest(sel) {
      if (sel !== '[data-export-batch]') return null;
      return {
        getAttribute(attr) {
          if (attr === 'data-export-batch') return 'batch-p22-r2';
          if (attr === 'data-export-format') return 'csv';
          return null;
        },
      };
    },
  },
});
await flush();
check('分母导出按钮调用受鉴权批次导出接口并触发文件下载',
  requests.some((r) => r.path === '/api/v1/visibility/batches/batch-p22-r2/export/csv')
  && downloads.some((d) => d.download === 'ai-visibility-cohort-batch-p22-r2.csv'));

// 6. 内存反向对照：移除迟到响应守卫时，旧项目响应确实会污染当前项目概览（证明上述断言非空转）。
const unguardedSource = instrumented.replace(
  'if (reqSeq !== cohortState.summaryRequestSeq || Number(currentProjectId()) !== Number(projectId)) return;',
  '/* guard removed in memory */',
);
const controlNodes = new Map(elementIds.map((id) => ['#' + id, makeElement(id)]));
const controlDeferred = [];
const controlBrowser = {
  ...browser,
  document: {
    ...browser.document,
    querySelector(selector) { return controlNodes.get(selector) || null; },
  },
  fetch(path) {
    if (path.startsWith('/api/v1/visibility/cohorts-summary?project_id=11')) {
      return new Promise((res) => controlDeferred.push((p) => res(response(p))));
    }
    return Promise.resolve(response({
      data: { project_id: 22, brand_evaluated: true, unversioned_runs_count: 0, cohorts: [] },
    }));
  },
};
runInNewContext(unguardedSource.replace(
  'window.test = { bindForm, bindCohortPanels, loadList, loadProjectChoices, downloadBatchExport };',
  'window.test = { syncCohortProjectContext };',
), controlBrowser);
controlNodes.get('#projectId').value = '11';
controlBrowser.window.test.syncCohortProjectContext(11);
controlNodes.get('#projectId').value = '22';
controlBrowser.window.test.syncCohortProjectContext(22);
await flush();
controlDeferred[0]({
  data: {
    project_id: 11,
    brand_evaluated: true,
    unversioned_runs_count: 0,
    cohorts: [{
      cohort_key: 'stale:leak',
      question_set_name: '无守卫时泄漏的旧项目卡片',
      question_set_version_id: 1,
      version_number: 1,
      config_version: 'cfg_stale',
      batch_count: 1,
      denominator: { planned_count: 1, qualified_completed_count: 1, failed_count: 0, unknown_count: 0 },
      by_brand_hint: { branded: {}, unbranded: {} },
      by_intent_tier: { research: {}, comparison: {}, purchase: {} },
      batches: [],
    }],
  },
});
await flush();
check('内存移除请求序号/项目守卫时迟到响应确实覆盖概览（证明防串项目回归有效）',
  controlNodes.get('#cohortsSummaryHost').innerHTML.includes('无守卫时泄漏的旧项目卡片'));

console.log(`\n全部通过：${checks} 项断言\n`);
