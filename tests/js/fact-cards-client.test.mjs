import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-fact-cards.js', import.meta.url), 'utf8');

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
  closest() { return null; }
}

function createHarness(options = {}) {
  const elements = new Map();
  const ids = [
    'projectFactCardsSection',
    'factCardsExportJsonButton',
    'factCardsExportMdButton',
    'factCardsReloadButton',
    'factCardsSummaryGrid',
    'factCardCancelEditButton',
    'factCardForm',
    'factCardEditingId',
    'factCardTypeSelect',
    'factCardSubjectInput',
    'factCardPredicateInput',
    'factCardValueInput',
    'factCardNumericInput',
    'factCardUnitInput',
    'factCardEvidenceTierSelect',
    'factCardEvidenceUrlInput',
    'factCardEvidenceDocSelect',
    'factCardEffectiveFromInput',
    'factCardExpiresAtInput',
    'factCardLocaleInput',
    'factCardAliasesInput',
    'factCardForbiddenClaimsInput',
    'factCardExcerptInput',
    'factCardPublicExportCheck',
    'factCardSubmitButton',
    'factCardFormMessage',
    'factCardsStatusFilter',
    'factCardsExportMessage',
    'factCardsEmptyState',
    'factCardsList',
    'factAuditForm',
    'factAuditBatchInput',
    'factAuditEngineInput',
    'factAuditRunButton',
    'factAuditMessage',
    'factAuditHistoryWrap',
    'factAuditHistoryList',
    'factAuditEmptyState',
    'factAuditResultWrap',
    'factAuditDisclaimers',
    'factAuditMetricsGrid',
    'factConflictVerdictFilter',
    'factConflictsList',
  ];
  for (const id of ids) elements.set(id, new MockElement(id));
  elements.get('factCardsStatusFilter').value = 'all';
  elements.get('factConflictVerdictFilter').value = 'actionable';
  elements.get('factCardTypeSelect').value = 'official_website';
  elements.get('factCardEvidenceTierSelect').value = 'self_reported';
  elements.get('factCardLocaleInput').value = 'zh-CN';

  const anchors = [];
  const state = {
    tenant: { id: 1, subdomain: 'alpha' },
    user: { id: 10, tenant_id: 1 },
    selectedProject: options.selectedProject ?? { id: 11, name: '青岚项目', brand_name: '青岚协作' },
  };
  const apiCalls = [];
  const apiImpl = options.api || (async (path, opts) => {
    apiCalls.push({ path, opts });
    if (path.endsWith('/fact-cards')) {
      return {
        project: { id: state.selectedProject.id, name: state.selectedProject.name, brand_name: state.selectedProject.brand_name },
        summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 1, self_reported_evidence_count: 0, public_exportable_count: 1 },
        knowledge_documents: [],
        data: [],
      };
    }
    if (path.endsWith('/fact-audits')) return { data: [] };
    return { data: null };
  });

  const windowObj = {
    GEO: {
      state,
      api: async (path, opts) => {
        apiCalls.push({ path, opts });
        return apiImpl(path, opts);
      },
      buildHeaders: () => ({ 'X-Tenant': state.tenant.subdomain }),
      renderProjectHome(project) {
        state.selectedProject = project;
      },
    },
  };

  const documentObj = {
    getElementById: (id) => elements.get(id) || null,
    querySelector: () => null,
    createElement: (tag) => {
      const node = new MockElement(tag);
      if (tag === 'a') anchors.push(node);
      return node;
    },
    body: { appendChild() {} },
  };

  const urlApi = options.disableBlobUrl
    ? Object.assign(function FakeURL(u) { return new URL(u); }, {})
    : Object.assign(function FakeURL(u) { return new URL(u); }, {
        createObjectURL: () => 'blob:mock-fact-cards',
        revokeObjectURL: () => {},
      });

  const ctx = createContext({
    window: windowObj,
    document: documentObj,
    URL: urlApi,
    fetch: options.fetch || (async () => ({
      ok: true,
      status: 200,
      headers: { get: () => 'attachment; filename="brand-fact-cards-project-11.json"' },
      blob: async () => ({ size: 128 }),
    })),
    setTimeout: (fn) => { fn(); return 0; },
    console,
  });

  const source = options.sourceOverride ?? scriptSource;
  runInContext(source, ctx);
  return { elements, state, apiCalls, anchors, GEO: windowObj.GEO };
}

test('workbench templates and routes mount #projectFactCardsSection cleanly with zero inline styles', () => {
  assert.match(
    welcomeBlade,
    /<script src="\/geo-fact-cards\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-fact-cards\.js'\)\s*\}\}" defer><\/script>/,
  );
  const periodicPos = projectBlade.indexOf('id="projectPeriodicReportSection"');
  const factCardsPos = projectBlade.indexOf('id="projectFactCardsSection"');
  const activityPos = projectBlade.indexOf('id="projectHomeActivityTitle"');
  assert.ok(periodicPos > 0 && factCardsPos > periodicPos && activityPos > factCardsPos,
    '#projectFactCardsSection must mount after #projectPeriodicReportSection and before recent activity');

  const sectionSlice = projectBlade.slice(factCardsPos, activityPos);
  assert.doesNotMatch(sectionSlice, /\sstyle\s*=/i, 'Blade template must not use inline styles');
  assert.doesNotMatch(scriptSource, /\sstyle\s*=/i, 'geo-fact-cards.js must not inject inline styles');

  assert.match(routesPhp, /projects\/\{projectId\}\/fact-cards\/export\/\{format\}/);
  assert.match(routesPhp, /projects\/\{projectId\}\/fact-audits/);
  assert.match(routesPhp, /projects\/\{projectId\}\/fact-conflicts\/\{conflictId\}/);
});

test('unsafe non-http(s) evidence and remediation URLs are blocked while valid https links render safely', async () => {
  const { elements, GEO } = createHarness({
    selectedProject: null,
    api: async (path) => {
      if (path.endsWith('/fact-cards')) {
        return {
          project: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
          summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 1, self_reported_evidence_count: 0, public_exportable_count: 1 },
          knowledge_documents: [],
          data: [
            {
              id: 1,
              fact_type: 'official_website',
              fact_type_label: '官网与域名',
              subject: '青岚协作',
              predicate: '官网',
              fact_value: 'https://qinglan.example.com',
              evidence_tier: 'third_party',
              evidence_url: 'javascript:alert(1)',
              evidence_source_status: 'intact',
              has_valid_evidence: true,
              effective_state: 'active',
              review_status: 'approved',
              version_number: 1,
              is_public_exportable: true,
            },
            {
              id: 2,
              fact_type: 'pricing',
              fact_type_label: '价格与收费',
              subject: '青岚协作',
              predicate: '年费',
              fact_value: '999',
              unit: '元/年',
              evidence_tier: 'self_reported',
              evidence_url: 'https://qinglan.example.com/pricing',
              evidence_source_status: 'intact',
              has_valid_evidence: true,
              effective_state: 'active',
              review_status: 'approved',
              version_number: 2,
              is_public_exportable: false,
            },
          ],
        };
      }
      return { data: [] };
    },
  });

  GEO.renderProjectHome({ id: 11, name: '青岚项目', brand_name: '青岚协作' });
  await new Promise((r) => setTimeout(r, 10));

  const html = elements.get('factCardsList').innerHTML;
  assert.doesNotMatch(html, /javascript:/i, 'javascript: scheme must never render in href');
  assert.match(html, /\[非公开 http\(s\) 链接已拦截\]/);
  assert.match(html, /href="https:\/\/qinglan\.example\.com\/pricing"/);
});

test('late responses from previous project/workspace are discarded instead of overwriting active project', async () => {
  const slowCardsA = deferred();
  const slowAuditsA = deferred();
  const fastCardsB = {
    project: { id: 22, name: '乙项目', brand_name: '乙品牌' },
    summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 0, self_reported_evidence_count: 1, public_exportable_count: 0 },
    knowledge_documents: [],
    data: [{
      id: 202,
      fact_type: 'brand_identity',
      fact_type_label: '品牌身份',
      subject: '乙品牌',
      predicate: '定位',
      fact_value: '乙品牌独立事实',
      evidence_tier: 'self_reported',
      evidence_url: 'https://b.example.com',
      has_valid_evidence: true,
      effective_state: 'active',
      review_status: 'approved',
      version_number: 1,
      is_public_exportable: false,
    }],
  };

  const runScenario = async (sourceOverride) => {
    const dCardsA = deferred();
    const dAuditsA = deferred();
    const h = createHarness({
      selectedProject: null,
      sourceOverride,
      api: (path) => {
        if (path === '/api/v1/projects/11/fact-cards') return dCardsA.promise;
        if (path === '/api/v1/projects/11/fact-audits') return dAuditsA.promise;
        if (path === '/api/v1/projects/22/fact-cards') return Promise.resolve(fastCardsB);
        if (path === '/api/v1/projects/22/fact-audits') return Promise.resolve({ data: [] });
        return Promise.resolve({ data: [] });
      },
    });

    h.GEO.renderProjectHome({ id: 11, name: '甲项目', brand_name: '甲品牌' });
    h.GEO.renderProjectHome({ id: 22, name: '乙项目', brand_name: '乙品牌' });
    await new Promise((r) => setTimeout(r, 10));
    assert.match(h.elements.get('factCardsList').innerHTML, /乙品牌独立事实/);

    dCardsA.resolve({
      project: { id: 11, name: '甲项目', brand_name: '甲品牌' },
      summary: { active_ground_truth_count: 1, needs_revalidation_count: 0, expired_count: 0, third_party_evidence_count: 0, self_reported_evidence_count: 1, public_exportable_count: 0 },
      knowledge_documents: [],
      data: [{
        id: 101,
        fact_type: 'brand_identity',
        fact_type_label: '品牌身份',
        subject: '甲品牌',
        predicate: '定位',
        fact_value: '迟到的甲品牌旧数据',
        evidence_tier: 'self_reported',
        evidence_url: 'https://a.example.com',
        has_valid_evidence: true,
        effective_state: 'active',
        review_status: 'approved',
        version_number: 1,
        is_public_exportable: false,
      }],
    });
    dAuditsA.resolve({ data: [] });
    await new Promise((r) => setTimeout(r, 10));
    return h.elements.get('factCardsList').innerHTML;
  };

  // Guarded implementation keeps Project B and rejects late Project A payload.
  const guardedHtml = await runScenario(scriptSource);
  assert.match(guardedHtml, /乙品牌独立事实/);
  assert.doesNotMatch(guardedHtml, /迟到的甲品牌旧数据/);

  // In-memory mutation removing scope guard proves this test catches regressions.
  const targetExpr = 'if (isStaleScope(scope, reqId, cardsRequestId) || isStaleScope(scope, auditReqId, auditsRequestId)) {';
  assert.ok(scriptSource.includes(targetExpr), 'Guard expression must exist in geo-fact-cards.js');
  const unguardedSource = scriptSource.replace(targetExpr, 'if (false) {');
  const unguardedHtml = await runScenario(unguardedSource);
  assert.match(unguardedHtml, /迟到的甲品牌旧数据/, 'Without scope guard, late Project A payload overwrites Project B');
  void slowCardsA;
  void slowAuditsA;
});

test('missing Blob/createObjectURL interface fails honestly without claiming export succeeded', async () => {
  const { elements, GEO } = createHarness({
    selectedProject: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
    disableBlobUrl: true,
  });
  await new Promise((r) => setTimeout(r, 10));

  const ok = await GEO.exportPublicFactCards('json');
  assert.equal(ok, false);
  const msg = elements.get('factCardsExportMessage').textContent;
  assert.doesNotMatch(msg, /已导出/);
  assert.match(msg, /不支持文件下载接口/);
});

test('in-flight audit lock prevents duplicate submission clicks', async () => {
  const pendingAudit = deferred();
  let postCount = 0;
  const { GEO } = createHarness({
    selectedProject: { id: 11, name: '青岚项目', brand_name: '青岚协作' },
    api: (path, opts) => {
      if (path.endsWith('/fact-audits') && opts?.method === 'POST') {
        postCount++;
        return pendingAudit.promise;
      }
      if (path.endsWith('/fact-cards')) {
        return Promise.resolve({ project: { id: 11, brand_name: '青岚协作' }, summary: {}, knowledge_documents: [], data: [] });
      }
      return Promise.resolve({ data: [] });
    },
  });
  await new Promise((r) => setTimeout(r, 10));

  const first = GEO.submitFactAuditForm({ preventDefault() {} });
  const second = await GEO.submitFactAuditForm({ preventDefault() {} });
  assert.equal(second, false);
  assert.equal(postCount, 1);

  pendingAudit.resolve({ message: '核查完成', data: { id: 77, summary_payload: {}, conflicts: [] } });
  assert.equal(await first, true);
});
