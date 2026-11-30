import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-periodic-report.js', import.meta.url), 'utf8');

const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
};

class MockElement {
  constructor(id = '') {
    this.id = id;
    this.value = '';
    this.checked = false;
    this.disabled = false;
    this.hidden = false;
    this.href = '';
    this.download = '';
    this.clicked = false;
    this.removed = false;
    this.textContent = '';
    this.innerHTML = '';
    this.dataset = {};
    this.listeners = {};
  }
  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }
  dispatch(type, event = {}) {
    const payload = { preventDefault() {}, currentTarget: this, target: this, ...event };
    return (this.listeners[type] || []).map((fn) => fn(payload));
  }
  click() {
    this.clicked = true;
  }
  remove() {
    this.removed = true;
  }
  focus() {}
  closest() { return null; }
}

function sampleReport(overrides = {}) {
  const baseSnapshot = {
    schema_version: 'geo06_snapshot_v1',
    rule_version: 'geo06_v1',
    generated_at: '2026-11-30T09:00:00+00:00',
    project: {
      id: 11,
      name: '青岚项目',
      brand_name: '青岚协作',
      brand_url: 'https://qinglan.example.com',
    },
    period: {
      period_start: '2026-11-16',
      period_end: '2026-11-30',
    },
    disclaimers: {
      sov_scope: '样本回答声量（SOV）仅统计本项目已采集联网回答中的提及占比，绝非市场份额。',
      api_sampling_boundary: '监测样本来自模型供应商联网 API 采样，不代表消费端 App 全量排名。',
      no_fabricated_effect: '无样本直接标注缺数 / 无样本，不做 0% 伪装。',
    },
    monitoring: {
      has_data: true,
      status: 'ready',
      status_label: '已冻结同口径监测样本',
      run_ids: [101, 102],
      cohort: {
        cohort_key: '5:cfg_v1',
        question_set_id: 2,
        question_set_name: '核心采购问集',
        question_set_version_id: 5,
        version_number: 1,
        config_version: 'cfg_v1',
        provider: 'volces',
        model: 'doubao-seed',
      },
      entity_config: {
        entity_config_version: 'ecfg_v1_abc123',
        confirmed: true,
      },
      denominator: {
        planned_count: 4,
        qualified_completed_count: 3,
        failed_count: 1,
        unknown_count: 0,
        no_search_count: 0,
        coverage_rate: 0.75,
        missing_rate: 0.25,
      },
      strata: {
        unbranded: {
          denominator: { planned_count: 2, qualified_completed_count: 2 },
          sov: {
            entities: [
              {
                entity_key: 'brand',
                entity_type: 'brand',
                name: '青岚协作',
                configured: true,
                domains: ['qinglan.example.com'],
                mention_rate: 1.0,
                sov: 0.6667,
                answer_citation_rate: 0.5,
              },
              {
                entity_key: 'comp_1',
                entity_type: 'competitor',
                name: '星云办公',
                configured: true,
                domains: ['xingyun.example.com'],
                mention_rate: 0.5,
                sov: 0.3333,
                answer_citation_rate: 0,
              },
            ],
          },
        },
        branded: {
          denominator: { planned_count: 2, qualified_completed_count: 1 },
          sov: {
            entities: [
              {
                entity_key: 'brand',
                entity_type: 'brand',
                name: '青岚协作',
                configured: true,
                domains: ['qinglan.example.com'],
                mention_rate: 1.0,
                sov: 1.0,
                answer_citation_rate: 1.0,
              },
            ],
          },
        },
      },
      citation_leaderboards: {
        retrieval_hosts: [
          { host: 'review.example.org', owner_name: '第三方来源', retrieval_run_count: 2, retrieval_rate: 0.6667 },
        ],
        answer_citation_hosts: [
          { host: 'qinglan.example.com', owner_name: '青岚协作', answer_citation_run_count: 2, answer_citation_rate: 0.6667 },
        ],
      },
      ...(overrides.monitoring || {}),
    },
    completed_work: {
      skill_executions: { completed_count: 2, by_skill: [] },
      site_audits: { total_count: 1, verdict_counts: { ready: 1, attention: 0, blocked: 0 } },
      articles: { created_count: 2, updated_count: 1, draft_or_pending_count: 1 },
      publications: {
        verified_public_count: 1,
        draft_or_unpublished_count: 2,
        verified_public_links: [
          {
            article_title: '私有化部署白皮书',
            channel_or_platform: 'zhihu',
            public_url: 'https://zhuanlan.example.com/p/9001',
          },
        ],
        draft_or_unpublished_items: [
          {
            article_title: '待审对比草稿',
            channel_or_platform: 'zhihu',
            status: 'draft',
            reason_label: '仅保存平台草稿箱（draft_url），尚未公开发布',
          },
        ],
      },
      ...(overrides.completed_work || {}),
    },
    comparison: {
      has_baseline: true,
      baseline_report_id: 800,
      baseline_title: '上期基线战报',
      comparable: true,
      causality_disclaimer: '时间上同时变化，不证明单一动作因果。',
      deltas: {
        denominator: { coverage_rate: { baseline: 0.5, current: 0.75, delta: 0.25 } },
        unbranded: {
          brand_mention_rate: { baseline: 0.5, current: 1.0, delta: 0.5 },
          brand_sov: { baseline: 0.3333, current: 0.6667, delta: 0.3334 },
          brand_answer_citation_rate: { baseline: 0.0, current: 0.5, delta: 0.5 },
        },
      },
      ...(overrides.comparison || {}),
    },
    notes: {
      summary: '完成选型文档补充。',
      limitations: '供应商联网采样存在时间波动。',
      next_actions: '下期跟进第三方评测事实核查。',
      ...(overrides.notes || {}),
    },
  };

  return {
    id: overrides.id ?? 801,
    project_id: overrides.project_id ?? 11,
    title: overrides.title ?? '青岚协作双周战报',
    period_start: overrides.period_start ?? '2026-11-16',
    period_end: overrides.period_end ?? '2026-11-30',
    question_set_id: overrides.question_set_id ?? 2,
    question_set_version_id: 'question_set_version_id' in overrides ? overrides.question_set_version_id : 5,
    config_version: 'config_version' in overrides ? overrides.config_version : 'cfg_v1',
    baseline_report_id: 'baseline_report_id' in overrides ? overrides.baseline_report_id : 800,
    rule_version: 'geo06_v1',
    monitoring_status: overrides.monitoring_status ?? baseSnapshot.monitoring.status,
    monitoring_status_label: overrides.monitoring_status_label ?? baseSnapshot.monitoring.status_label,
    planned_count: baseSnapshot.monitoring.denominator.planned_count,
    qualified_completed_count: baseSnapshot.monitoring.denominator.qualified_completed_count,
    coverage_rate: baseSnapshot.monitoring.denominator.coverage_rate,
    verified_public_links_count: baseSnapshot.completed_work.publications.verified_public_count,
    draft_or_unpublished_count: baseSnapshot.completed_work.publications.draft_or_unpublished_count,
    comparable: baseSnapshot.comparison.comparable,
    generated_at: '2026-11-30T09:00:00+00:00',
    notes_summary: baseSnapshot.notes.summary,
    notes_limitations: baseSnapshot.notes.limitations,
    notes_next_actions: baseSnapshot.notes.next_actions,
    snapshot_payload: baseSnapshot,
  };
}

function createHarness({
  sourceOverride = scriptSource,
  fetchImpl = undefined,
  withGeoDownloadBlob = true,
  customDownloadBlob = null,
  urlGlobal = undefined,
} = {}) {
  const ids = [
    'projectPeriodicReportSection',
    'periodicReportReloadButton',
    'periodicReportForm',
    'periodicReportStartInput',
    'periodicReportEndInput',
    'periodicReportTitleInput',
    'periodicReportCohortSelect',
    'periodicReportBaselineSelect',
    'periodicReportSummaryInput',
    'periodicReportNextActionsInput',
    'periodicReportLimitationsInput',
    'periodicReportSubmitButton',
    'periodicReportMessage',
    'periodicReportHistoryWrap',
    'periodicReportHistoryList',
    'periodicReportEmptyState',
    'periodicReportResultWrap',
    'periodicReportSummaryBar',
    'periodicReportExportHtmlButton',
    'periodicReportExportCsvButton',
    'periodicReportExportJsonButton',
    'periodicReportExportMessage',
    'periodicReportDisclaimers',
    'periodicReportKpiGrid',
    'periodicReportComparisonBox',
    'periodicReportSovWrap',
    'periodicReportCitationsWrap',
    'periodicReportWorkWrap',
    'periodicReportNotesWrap',
  ];

  const nodes = Object.fromEntries(ids.map((id) => [id, new MockElement(id)]));
  nodes.periodicReportHistoryWrap.hidden = true;
  nodes.periodicReportResultWrap.hidden = true;

  const appendedLinks = [];
  const state = {
    session: {
      tenant: { id: 1, subdomain: 'ws-alpha' },
      user: { id: 100 },
    },
    selectedProject: null,
  };

  const apiCalls = [];
  const downloads = [];
  let baseHomeCalls = 0;
  let apiResponder = async () => ({ data: [], latest: null, available_cohorts: [] });

  const GEO = {
    state,
    tenantSubdomain: () => state.session?.tenant?.subdomain || '',
    authHeaders: () => ({
      Authorization: 'Bearer test-token-100',
      'X-Tenant': state.session?.tenant?.subdomain || '',
    }),
    renderProjectHome: () => { baseHomeCalls++; },
    api: async (path, options = {}) => {
      apiCalls.push({ path, options });
      return apiResponder(path, options);
    },
  };

  if (withGeoDownloadBlob) {
    GEO.downloadBlob = customDownloadBlob || ((filename, blob) => {
      downloads.push({ filename, blob });
    });
  }

  const EffectiveURL = urlGlobal === undefined ? URL : urlGlobal;

  const contextGlobals = {
    console,
    Date,
    JSON,
    Number,
    String,
    Boolean,
    Array,
    Object,
    Math,
    Promise,
    Error,
    encodeURIComponent,
    URL: EffectiveURL,
    window: { GEO },
    document: {
      getElementById: (id) => nodes[id] || null,
      createElement: (tag) => new MockElement(tag),
      body: {
        appendChild: (el) => { appendedLinks.push(el); },
      },
    },
    fetch: fetchImpl,
  };

  const ctx = createContext(contextGlobals);
  runInContext(sourceOverride, ctx);

  return {
    nodes,
    state,
    GEO,
    apiCalls,
    downloads,
    appendedLinks,
    baseHomeCalls: () => baseHomeCalls,
    setResponder: (fn) => { apiResponder = fn; },
    setFetch: (fn) => { contextGlobals.fetch = fn; },
  };
}

test('workbench templates and routes mount #projectPeriodicReportSection right after #projectSiteAuditSection', () => {
  assert.match(
    welcomeBlade,
    /<script src="\/geo-periodic-report\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-periodic-report\.js'\)\s*\}\}" defer><\/script>/,
  );

  const siteAuditPos = projectBlade.indexOf('id="projectSiteAuditSection"');
  const periodicPos = projectBlade.indexOf('id="projectPeriodicReportSection"');
  const activityPos = projectBlade.indexOf('id="projectHomeActivityTitle"');

  assert.ok(siteAuditPos > 0, '#projectSiteAuditSection exists');
  assert.ok(periodicPos > siteAuditPos, '#projectPeriodicReportSection follows #projectSiteAuditSection');
  assert.ok(activityPos > periodicPos, '#projectPeriodicReportSection precedes recent activity card');
  assert.match(projectBlade, /不可变快照 · 零模型费/);

  assert.match(routesPhp, /projects\/\{projectId\}\/periodic-reports/);
  assert.match(routesPhp, /projects\/\{projectId\}\/periodic-reports\/\{reportId\}/);
  assert.match(routesPhp, /projects\/\{projectId\}\/periodic-reports\/\{reportId\}\/export\/\{format\}/);
});

test('in-flight submit mutex blocks duplicate clicks and forwards cohort, baseline, and manual notes', async () => {
  const h = createHarness();
  h.state.selectedProject = { id: 11, name: '青岚项目' };
  h.setResponder(async (path, options = {}) => {
    if (path === '/api/v1/projects/11/periodic-reports' && !options.method) {
      return {
        data: [sampleReport({ id: 800, title: '基线战报' })],
        latest: sampleReport({ id: 800, title: '基线战报' }),
        available_cohorts: [
          {
            cohort_key: '5:cfg_v1',
            question_set_name: '核心采购问集',
            question_set_version_id: 5,
            version_number: 1,
            config_version: 'cfg_v1',
            planned_count: 4,
            qualified_completed_count: 3,
          },
        ],
      };
    }
    return {};
  });

  h.GEO.renderProjectHome(h.state.selectedProject);
  await new Promise((r) => setImmediate(r));
  assert.equal(h.baseHomeCalls(), 1);
  assert.match(h.nodes.periodicReportCohortSelect.innerHTML, /核心采购问集/);
  assert.match(h.nodes.periodicReportBaselineSelect.innerHTML, /#800 基线战报/);

  h.apiCalls.length = 0;
  const pendingPost = deferred();
  h.setResponder((path, options = {}) => {
    if (path === '/api/v1/projects/11/periodic-reports' && options.method === 'POST') {
      return pendingPost.promise;
    }
    return {};
  });

  h.nodes.periodicReportStartInput.value = '2026-11-16';
  h.nodes.periodicReportEndInput.value = '2026-11-30';
  h.nodes.periodicReportTitleInput.value = '11 月下旬战报';
  h.nodes.periodicReportCohortSelect.value = '5:cfg_v1';
  h.nodes.periodicReportBaselineSelect.value = '800';
  h.nodes.periodicReportSummaryInput.value = '完成技术白皮书发布';
  h.nodes.periodicReportNextActionsInput.value = '下期复测非品牌对比问';
  h.nodes.periodicReportLimitationsInput.value = '大促期间资讯波动';

  const firstClick = h.nodes.periodicReportForm.dispatch('submit')[0];
  const secondClick = h.nodes.periodicReportForm.dispatch('submit')[0];

  assert.equal(await secondClick, false, 'Concurrent duplicate submit must be blocked');
  assert.equal(h.apiCalls.length, 1, 'Only one POST request is sent');
  assert.equal(h.nodes.periodicReportSubmitButton.disabled, true);
  assert.match(h.nodes.periodicReportSubmitButton.textContent, /正在冻结快照/);

  const sentBody = JSON.parse(h.apiCalls[0].options.body);
  assert.deepEqual(sentBody, {
    period_start: '2026-11-16',
    period_end: '2026-11-30',
    title: '11 月下旬战报',
    cohort_key: '5:cfg_v1',
    baseline_report_id: 800,
    notes_summary: '完成技术白皮书发布',
    notes_next_actions: '下期复测非品牌对比问',
    notes_limitations: '大促期间资讯波动',
  });

  pendingPost.resolve({ data: sampleReport({ id: 801 }), message: '已冻结客户周期战报快照。' });
  assert.equal(await firstClick, true);
  assert.equal(h.nodes.periodicReportSubmitButton.disabled, false);
  assert.equal(h.nodes.periodicReportResultWrap.hidden, false);
});

test('renders missing data honestly, guards cross-cohort comparison, separates drafts from verified links, and escapes XSS/dangerous schemes', async () => {
  const h = createHarness();
  h.state.selectedProject = { id: 11, name: '青岚项目' };

  // 1. 缺数快照：不伪装 0%，跨口径标不可比，拦截 javascript: 链接并转义 XSS
  const missingAndUnsafe = sampleReport({
    id: 810,
    title: '<script>alert("xss")</script>战报',
    monitoring_status: 'missing_data',
    monitoring_status_label: '监测缺数 / 无样本',
    monitoring: {
      has_data: false,
      status: 'missing_data',
      status_label: '监测缺数 / 无样本',
      denominator: { planned_count: 0, qualified_completed_count: 0, coverage_rate: null },
      strata: {
        unbranded: {
          denominator: { planned_count: 0, qualified_completed_count: 0 },
          sov: {
            entities: [{ entity_key: 'brand', entity_type: 'brand', name: '青岚<img src=x onerror=1>', configured: true, domains: [], mention_rate: null, sov: null }],
          },
        },
        branded: { denominator: { planned_count: 0, qualified_completed_count: 0 }, sov: { entities: [] } },
      },
      citation_leaderboards: { retrieval_hosts: [], answer_citation_hosts: [] },
    },
    comparison: {
      has_baseline: true,
      baseline_report_id: 800,
      baseline_title: '旧问集战报',
      comparable: false,
      reason: '上期固定问集版本（#1）与本期（#2）不同，严禁强行做减法。',
      deltas: null,
    },
    completed_work: {
      skill_executions: { completed_count: 0 },
      site_audits: { total_count: 0 },
      articles: { created_count: 1, updated_count: 0, draft_or_pending_count: 1 },
      publications: {
        verified_public_count: 1,
        draft_or_unpublished_count: 1,
        verified_public_links: [
          { article_title: '伪造危险协议', channel_or_platform: 'custom', public_url: 'javascript:alert(1)' },
          { article_title: '真实专栏文章', channel_or_platform: 'zhihu', public_url: 'https://zhuanlan.example.com/p/safe-1' },
        ],
        draft_or_unpublished_items: [
          { article_title: '仅同步草稿箱', channel_or_platform: 'zhihu', status: 'draft', reason_label: '仅保存平台草稿箱（draft_url），尚未公开发布' },
        ],
      },
    },
  });

  h.GEO.renderSelectedPeriodicReport(missingAndUnsafe);

  assert.match(h.nodes.periodicReportKpiGrid.innerHTML, /缺数 \/ 无样本/);
  assert.doesNotMatch(h.nodes.periodicReportKpiGrid.innerHTML, /0\.0%/, 'Missing data must never render as 0.0%');
  assert.match(h.nodes.periodicReportComparisonBox.innerHTML, /跨口径不可比/);
  assert.doesNotMatch(h.nodes.periodicReportComparisonBox.innerHTML, / pp<\/span>/);

  assert.doesNotMatch(h.nodes.periodicReportSummaryBar.innerHTML, /<script>/);
  assert.match(h.nodes.periodicReportSummaryBar.innerHTML, /&lt;script&gt;alert\(&quot;xss&quot;\)&lt;\/script&gt;/);
  assert.doesNotMatch(h.nodes.periodicReportSovWrap.innerHTML, /<img src=x/);
  assert.doesNotMatch(h.nodes.periodicReportWorkWrap.innerHTML, /href="javascript:/i);
  assert.match(h.nodes.periodicReportWorkWrap.innerHTML, /href="https:\/\/zhuanlan\.example\.com\/p\/safe-1" target="_blank" rel="noopener noreferrer"/);
  assert.match(h.nodes.periodicReportWorkWrap.innerHTML, /仅保存平台草稿箱（draft_url），尚未公开发布/);

  // 2. 同口径快照：展示差值并附带因果审慎提示
  h.GEO.renderSelectedPeriodicReport(sampleReport({ id: 811 }));
  assert.match(h.nodes.periodicReportComparisonBox.innerHTML, /\+50\.0 pp/);
  assert.match(h.nodes.periodicReportComparisonBox.innerHTML, /时间上同时变化，不证明单一动作因果/);
});

test('exports HTML/CSV/JSON via authenticated fetch + Blob and fails explicitly when Blob APIs are unavailable', async () => {
  const fetched = [];
  const h = createHarness({
    fetchImpl: async (url, opts) => {
      fetched.push({ url, headers: opts.headers });
      const fmt = url.split('/').pop();
      return {
        ok: true,
        status: 200,
        headers: {
          get: (k) => (k === 'Content-Disposition' ? `attachment; filename="periodic-report-801.${fmt}"` : ''),
        },
        blob: async () => ({ type: `text/${fmt}`, size: 256 }),
      };
    },
  });

  h.state.selectedProject = { id: 11, name: '青岚项目' };
  h.GEO.renderSelectedPeriodicReport(sampleReport({ id: 801 }));

  // 1. HTML / CSV / JSON 均走受鉴权 fetch 并以正确参数顺序 (filename, blob) 调用 GEO.downloadBlob
  for (const fmt of ['html', 'csv', 'json']) {
    const ok = await h.GEO.downloadPeriodicReportExport(fmt);
    assert.equal(ok, true);
  }
  assert.equal(fetched.length, 3);
  assert.equal(fetched[0].url, '/api/v1/projects/11/periodic-reports/801/export/html');
  assert.equal(fetched[1].url, '/api/v1/projects/11/periodic-reports/801/export/csv');
  assert.equal(fetched[2].url, '/api/v1/projects/11/periodic-reports/801/export/json');
  assert.equal(fetched[0].headers.Authorization, 'Bearer test-token-100');
  assert.equal(fetched[0].headers['X-Tenant'], 'ws-alpha');
  assert.equal(h.downloads[0].filename, 'periodic-report-801.html');
  assert.equal(h.downloads[1].filename, 'periodic-report-801.csv');
  assert.equal(h.downloads[2].filename, 'periodic-report-801.json');
  assert.match(h.nodes.periodicReportExportMessage.textContent, /已导出 periodic-report-801\.json/);

  // 2. 无 GEO.downloadBlob 但具备原生 URL.createObjectURL 时正常下载并回收 ObjectURL
  const revokedUrls = [];
  const UrlWithBlob = class extends URL {
    static createObjectURL() { return 'blob:https://geo.example.test/obj-1'; }
    static revokeObjectURL(u) { revokedUrls.push(u); }
  };
  const hNative = createHarness({
    withGeoDownloadBlob: false,
    urlGlobal: UrlWithBlob,
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      headers: { get: () => 'attachment; filename="periodic-report-801.html"' },
      blob: async () => ({ size: 64 }),
    }),
  });
  hNative.state.selectedProject = { id: 11, name: '青岚项目' };
  hNative.GEO.renderSelectedPeriodicReport(sampleReport({ id: 801 }));
  assert.equal(await hNative.GEO.downloadPeriodicReportExport('html'), true);
  assert.equal(hNative.appendedLinks.length, 1);
  assert.equal(hNative.appendedLinks[0].clicked, true);
  assert.deepEqual(revokedUrls, ['blob:https://geo.example.test/obj-1']);

  // 3. Blob 下载接口缺失（无 GEO.downloadBlob 且无 URL.createObjectURL）：必须走失败提示，绝不误报“已导出”
  const UrlWithoutBlob = class extends URL {
    static createObjectURL = undefined;
  };
  let strayFetchCount = 0;
  const hNoBlob = createHarness({
    withGeoDownloadBlob: false,
    urlGlobal: UrlWithoutBlob,
    fetchImpl: async () => {
      strayFetchCount++;
      return { ok: true, status: 200, headers: { get: () => '' }, blob: async () => ({}) };
    },
  });
  hNoBlob.state.selectedProject = { id: 11, name: '青岚项目' };
  hNoBlob.GEO.renderSelectedPeriodicReport(sampleReport({ id: 801 }));
  assert.equal(await hNoBlob.GEO.downloadPeriodicReportExport('html'), false);
  assert.equal(strayFetchCount, 0, 'Missing Blob API should fail before claiming download');
  assert.equal(hNoBlob.nodes.periodicReportExportMessage.dataset.variant, 'danger');
  assert.doesNotMatch(hNoBlob.nodes.periodicReportExportMessage.textContent, /已导出/);
  assert.match(hNoBlob.nodes.periodicReportExportMessage.textContent, /不支持 Blob|失败/);

  // 4. GEO.downloadBlob 内部因环境缺失 createObjectURL 抛错 或 response.blob 缺失：同样显式报错，绝不误报成功
  const hThrowBlob = createHarness({
    customDownloadBlob: () => { throw new TypeError('URL.createObjectURL is not a function'); },
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      headers: { get: () => '' },
      blob: async () => ({ size: 32 }),
    }),
  });
  hThrowBlob.state.selectedProject = { id: 11, name: '青岚项目' };
  hThrowBlob.GEO.renderSelectedPeriodicReport(sampleReport({ id: 801 }));
  assert.equal(await hThrowBlob.GEO.downloadPeriodicReportExport('csv'), false);
  assert.equal(hThrowBlob.nodes.periodicReportExportMessage.dataset.variant, 'danger');
  assert.doesNotMatch(hThrowBlob.nodes.periodicReportExportMessage.textContent, /已导出/);
});

test('switching project, workspace, or account discards late responses, and in-memory guard removal proves test sensitivity', async () => {
  const h = createHarness();
  const slowP11List = deferred();
  const slowWsAlphaSubmit = deferred();
  const slowUser100Detail = deferred();

  h.setResponder((path, options = {}) => {
    if (path === '/api/v1/projects/11/periodic-reports' && !options.method) return slowP11List.promise;
    if (path === '/api/v1/projects/22/periodic-reports' && !options.method) return Promise.resolve({ data: [], latest: null, available_cohorts: [] });
    if (path === '/api/v1/projects/22/periodic-reports' && options.method === 'POST') return slowWsAlphaSubmit.promise;
    if (path === '/api/v1/projects/33/periodic-reports/901' && !options.method) return slowUser100Detail.promise;
    return Promise.resolve({ data: [], latest: null, available_cohorts: [] });
  });

  // A. 切项目（11 → 22）：丢弃项目 11 的迟到列表响应
  h.state.selectedProject = { id: 11, name: '项目甲' };
  const p11Promise = h.GEO.loadProjectPeriodicReports(h.state.selectedProject);

  h.state.selectedProject = { id: 22, name: '项目乙' };
  await h.GEO.loadProjectPeriodicReports(h.state.selectedProject);

  slowP11List.resolve({
    data: [sampleReport({ id: 911, title: 'STALE_PROJECT_11_LEAK' })],
    latest: sampleReport({ id: 911, title: 'STALE_PROJECT_11_LEAK' }),
    available_cohorts: [{ cohort_key: '99:leak', question_set_name: 'LEAK_SET' }],
  });

  assert.equal(await p11Promise, false);
  assert.equal(h.nodes.periodicReportResultWrap.hidden, true);
  assert.doesNotMatch(h.nodes.periodicReportSummaryBar.innerHTML, /STALE_PROJECT_11_LEAK/);
  assert.doesNotMatch(h.nodes.periodicReportCohortSelect.innerHTML, /LEAK_SET/);

  // B. 切工作区（ws-alpha → ws-beta）：丢弃旧工作区在途 POST 冻结响应
  h.nodes.periodicReportStartInput.value = '2026-11-01';
  h.nodes.periodicReportEndInput.value = '2026-11-15';
  const alphaPost = h.nodes.periodicReportForm.dispatch('submit')[0];

  h.state.session.tenant = { id: 2, subdomain: 'ws-beta' };
  h.state.selectedProject = { id: 33, name: '乙工作区项目' };
  await h.GEO.loadProjectPeriodicReports(h.state.selectedProject);

  slowWsAlphaSubmit.resolve({
    data: sampleReport({ id: 922, title: 'STALE_WORKSPACE_ALPHA_LEAK' }),
    message: '旧工作区成功提示',
  });
  assert.equal(await alphaPost, false);
  assert.equal(h.nodes.periodicReportResultWrap.hidden, true);
  assert.doesNotMatch(h.nodes.periodicReportMessage.textContent, /旧工作区成功提示/);
  assert.doesNotMatch(h.nodes.periodicReportSummaryBar.innerHTML, /STALE_WORKSPACE_ALPHA_LEAK/);

  // C. 切账号（user 100 → user 200）：丢弃旧账号在途详情查询响应
  const user100Detail = h.GEO.selectPeriodicReportSnapshot(901);
  h.state.session.user = { id: 200 };
  await h.GEO.loadProjectPeriodicReports(h.state.selectedProject);

  slowUser100Detail.resolve({
    data: sampleReport({ id: 901, title: 'STALE_USER_100_LEAK' }),
  });
  assert.equal(await user100Detail, false);
  assert.equal(h.nodes.periodicReportResultWrap.hidden, true);
  assert.doesNotMatch(h.nodes.periodicReportSummaryBar.innerHTML, /STALE_USER_100_LEAK/);

  // D. 内存移除守卫反向对照断言：移除 isStaleScope 判定后，迟到响应必定造成跨项目污染
  const unguardedSource = scriptSource.replace(
    'return capturedId !== currentId || capturedScope !== currentScope();',
    'return false;',
  );
  assert.notEqual(unguardedSource, scriptSource, 'Guard replacement must match target expression in geo-periodic-report.js');

  const hControl = createHarness({ sourceOverride: unguardedSource });
  const controlLateList = deferred();
  hControl.setResponder((path) => {
    if (path === '/api/v1/projects/11/periodic-reports') return controlLateList.promise;
    return Promise.resolve({ data: [], latest: null, available_cohorts: [] });
  });

  hControl.state.selectedProject = { id: 11, name: '项目甲' };
  const controlP11 = hControl.GEO.loadProjectPeriodicReports(hControl.state.selectedProject);

  hControl.state.selectedProject = { id: 22, name: '项目乙' };
  await hControl.GEO.loadProjectPeriodicReports(hControl.state.selectedProject);

  controlLateList.resolve({
    data: [sampleReport({ id: 999, title: 'UNGUARDED_CONTAMINATION_MARKER' })],
    latest: sampleReport({ id: 999, title: 'UNGUARDED_CONTAMINATION_MARKER' }),
    available_cohorts: [],
  });
  await controlP11;

  assert.equal(
    hControl.nodes.periodicReportResultWrap.hidden,
    false,
    'Control check: removing isStaleScope causes late Project 11 response to overwrite Project 22 view',
  );
  assert.match(hControl.nodes.periodicReportSummaryBar.innerHTML, /UNGUARDED_CONTAMINATION_MARKER/);
});
