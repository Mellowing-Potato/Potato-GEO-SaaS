import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { test } from 'node:test';

const welcomeBlade = readFileSync(new URL('../../resources/views/welcome.blade.php', import.meta.url), 'utf8');
const projectBlade = readFileSync(new URL('../../resources/views/workbench/panels/project-workspace.blade.php', import.meta.url), 'utf8');
const routesPhp = readFileSync(new URL('../../routes/api.php', import.meta.url), 'utf8');
const scriptSource = readFileSync(new URL('../../public/geo-site-audit.js', import.meta.url), 'utf8');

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
  focus() {}
  closest() { return null; }
}

function sampleAudit(overrides = {}) {
  return {
    id: 701,
    project_id: 11,
    requested_url: 'https://brand.example.com/guide',
    final_url: 'https://www.brand.example.com/guide',
    http_status: 200,
    verdict: 'attention',
    audited_at: '2026-11-30T08:30:00+08:00',
    crawl_facts: {
      http_status: 200,
      final_url: 'https://www.brand.example.com/guide',
      content_type: 'text/html; charset=utf-8',
      html_bytes: 6420,
      first_paint_char_count: 420,
      h1_count: 1,
      title: '星河套件选型指南',
      meta_description: '面向研发团队的技术指南。',
      readability_label: '静态 HTML 正文可读（首屏提取 420 字）',
      redirect_chain: [
        { hop: 1, from: 'https://brand.example.com/guide', to: 'https://www.brand.example.com/guide' },
      ],
      indexability: {
        has_noindex: false,
        has_nosnippet: false,
        meta_robots: 'index, follow',
        meta_googlebot: null,
        x_robots_tag: null,
      },
      canonical: {
        status: 'self',
        label: '自指规范（canonical 与当前最终地址一致）',
        resolved_url: 'https://www.brand.example.com/guide',
      },
      sitemap: {
        exists: true,
        valid_xml: true,
        url: 'https://www.brand.example.com/sitemap.xml',
        url_count: 18,
        contains_target_url: true,
      },
      evidence_snippets: {
        http_response: 'HTTP 200 · https://www.brand.example.com/guide',
        title_tag: '<title>星河套件选型指南</title>',
        canonical_tag: '<link rel="canonical" href="https://www.brand.example.com/guide">',
      },
      fetched_at: '2026-11-30T08:30:00+08:00',
      crawl_disclaimer: '成功抓取不等于已被搜索引擎收录或被 AI 引用；真实爬虫还会受 CDN/WAF 与质量评估影响。',
      ...(overrides.crawl_facts || {}),
    },
    robots_diagnosis: {
      target_path: '/guide',
      search_status: 'all_allowed',
      training_status: 'all_restricted',
      separation_notice: '搜索检索爬虫与模型训练爬虫控制目的相互独立，切勿为提升搜索可见性而无差别放行训练爬虫。',
      guidance: '搜索检索爬虫全部放行；训练爬虫（GPTBot）已受限，无需为提升搜索可见性而放行训练爬虫。',
      search_bots: [
        {
          bot: 'OAI-SearchBot',
          category: 'search',
          allowed: true,
          matched_agent: 'OAI-SearchBot',
          line_number: 5,
          raw_rule_line: 'Allow: /guide',
          purpose_label: 'OpenAI 搜索检索与来源链接展示',
        },
        {
          bot: 'Googlebot',
          category: 'search',
          allowed: true,
          matched_agent: '*',
          line_number: 2,
          raw_rule_line: 'Allow: /',
          purpose_label: 'Google 搜索与 Search AI 功能索引',
        },
      ],
      training_bots: [
        {
          bot: 'GPTBot',
          category: 'training',
          allowed: false,
          matched_agent: 'GPTBot',
          line_number: 8,
          raw_rule_line: 'Disallow: /',
          purpose_label: 'OpenAI 生成式模型训练语料采集',
        },
      ],
      ...(overrides.robots_diagnosis || {}),
    },
    json_ld_diagnosis: {
      status: 'conflict_or_invalid',
      block_count: 1,
      invalid_block_count: 0,
      detected_types: ['Organization', 'Article'],
      syntax_errors: [],
      fact_conflicts: [
        {
          field: 'Article.headline',
          message: '第 1 块 Article.headline 与页面可见标题冲突。',
          json_ld_value: '2021 历史旧标题',
          expected_evidence: '<title>: 星河套件选型指南',
        },
      ],
      missing_fields: [
        {
          field: 'Article.datePublished',
          message: '第 1 块 Article 缺少 datePublished（首次发布日期）。',
        },
      ],
      recommended_script_html: '<script type="application/ld+json">\n{"@context":"https://schema.org","@type":"Organization","name":"星河科技"}\n</script>',
      deployment_notice: '请人工核对后交由网站管理员部署，言及不会自动修改客户站点。',
      manual_review_notes: ['未提供已确认的官方外部主页链接，已安全省略 Organization.sameAs。'],
      ...(overrides.json_ld_diagnosis || {}),
    },
    llms_txt_draft: null,
    ...overrides,
  };
}

function createHarness({ clipboardImpl = undefined, fetchImpl = undefined } = {}) {
  const ids = [
    'projectSiteAuditSection',
    'siteAuditReloadButton',
    'siteAuditForm',
    'siteAuditUrlInput',
    'siteAuditSameAsInput',
    'siteAuditSubmitButton',
    'siteAuditMessage',
    'siteAuditHistoryWrap',
    'siteAuditHistoryList',
    'siteAuditEmptyState',
    'siteAuditResultWrap',
    'siteAuditSummaryBar',
    'siteAuditExportMdButton',
    'siteAuditExportJsonButton',
    'siteAuditCrawlDisclaimer',
    'siteAuditCrawlFacts',
    'siteAuditCrawlEvidence',
    'siteAuditRobotsNotice',
    'siteAuditSearchBotsTable',
    'siteAuditTrainingBotsTable',
    'siteAuditJsonLdFindings',
    'siteAuditSnippetWrap',
    'siteAuditSnippetNotice',
    'siteAuditCopyJsonLdButton',
    'siteAuditDownloadJsonLdButton',
    'siteAuditCopyJsonLdStatus',
    'siteAuditJsonLdCode',
    'siteAuditLlmsNotice',
    'siteAuditLlmsForm',
    'siteAuditLlmsEntriesInput',
    'siteAuditFillAuditedUrlButton',
    'siteAuditLlmsConfirmPublic',
    'siteAuditGenerateLlmsButton',
    'siteAuditCopyLlmsButton',
    'siteAuditDownloadLlmsButton',
    'siteAuditLlmsMessage',
    'siteAuditLlmsPreviewWrap',
    'siteAuditLlmsPreviewCode',
  ];

  const nodes = Object.fromEntries(ids.map((id) => [id, new MockElement(id)]));
  nodes.siteAuditHistoryWrap.hidden = true;
  nodes.siteAuditResultWrap.hidden = true;
  nodes.siteAuditSnippetWrap.hidden = true;
  nodes.siteAuditLlmsPreviewWrap.hidden = true;
  nodes.siteAuditCopyLlmsButton.hidden = true;
  nodes.siteAuditDownloadLlmsButton.hidden = true;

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
  let apiResponder = async () => ({ data: [], latest: null });

  const GEO = {
    state,
    tenantSubdomain: () => state.session?.tenant?.subdomain || '',
    authHeaders: () => ({ Authorization: 'Bearer test-token', 'X-Tenant': state.session?.tenant?.subdomain || '' }),
    downloadBlob: (blob, filename) => { downloads.push({ blob, filename }); },
    downloadText: (text, filename) => { downloads.push({ text, filename }); },
    renderProjectHome: () => { baseHomeCalls++; },
    api: async (path, options = {}) => {
      apiCalls.push({ path, options });
      return apiResponder(path, options);
    },
  };

  const contextGlobals = {
    console,
    Date,
    JSON,
    Number,
    String,
    Boolean,
    Array,
    Object,
    Promise,
    encodeURIComponent,
    window: { GEO },
    document: {
      getElementById: (id) => nodes[id] || null,
    },
    navigator: clipboardImpl === null ? {} : { clipboard: clipboardImpl },
    fetch: fetchImpl,
  };

  const ctx = createContext(contextGlobals);
  runInContext(scriptSource, ctx);

  return {
    nodes,
    state,
    GEO,
    apiCalls,
    downloads,
    baseHomeCalls: () => baseHomeCalls,
    setResponder: (fn) => { apiResponder = fn; },
    setNavigatorClipboard: (clip) => {
      contextGlobals.navigator = clip === null ? {} : { clipboard: clip };
    },
  };
}

test('workbench templates and routes wire geo-site-audit.js, four audit modules, and API endpoints', () => {
  assert.match(welcomeBlade, /<script src="\/geo-site-audit\.js\?v=\{\{\s*\\App\\Support\\PublicAssetVersion::for\('geo-site-audit\.js'\)\s*\}\}" defer><\/script>/);
  assert.match(projectBlade, /id="projectSiteAuditSection"/);
  assert.match(projectBlade, /id="siteAuditSearchBotsTable"/);
  assert.match(projectBlade, /id="siteAuditTrainingBotsTable"/);
  assert.match(projectBlade, /可选信息整理实验交付 · 不计入评分/);
  assert.match(routesPhp, /projects\/\{projectId\}\/site-audits/);
  assert.match(routesPhp, /projects\/\{projectId\}\/site-audits\/\{auditId\}\/llms-txt/);
  assert.match(routesPhp, /projects\/\{projectId\}\/site-audits\/\{auditId\}\/export\/\{format\?\}/);
});

test('double-click mutex blocks duplicate audit submissions while request is in flight', async () => {
  const h = createHarness();
  h.state.selectedProject = { id: 11, name: '星河项目', brand_url: 'https://brand.example.com' };
  await h.GEO.renderProjectHome(h.state.selectedProject);
  await Promise.resolve();
  h.apiCalls.length = 0;

  const pendingAudit = deferred();
  h.setResponder((path, options) => {
    if (path === '/api/v1/projects/11/site-audits' && options.method === 'POST') {
      return pendingAudit.promise;
    }
    return {};
  });

  h.nodes.siteAuditUrlInput.value = 'https://brand.example.com/guide';
  h.nodes.siteAuditSameAsInput.value = 'https://github.com/example-org/xinghe';

  const firstSubmit = h.nodes.siteAuditForm.dispatch('submit')[0];
  const secondSubmit = h.nodes.siteAuditForm.dispatch('submit')[0];

  assert.equal(await secondSubmit, false, 'Second concurrent click must be rejected immediately');
  assert.equal(h.apiCalls.length, 1, 'Exactly one POST request is sent');
  assert.equal(h.nodes.siteAuditSubmitButton.disabled, true);
  assert.match(h.nodes.siteAuditSubmitButton.textContent, /正在只读体检/);

  pendingAudit.resolve({ data: sampleAudit(), message: '已完成客户官网只读技术体检。' });
  assert.equal(await firstSubmit, true);
  assert.equal(h.nodes.siteAuditSubmitButton.disabled, false);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, false);
});

test('renders search vs training bot tiers, separates JSON-LD conflicts from missing fields, guards clipboard, and exports llms.txt', async () => {
  const copiedTexts = [];
  const exportedUrls = [];
  const h = createHarness({
    clipboardImpl: {
      writeText: async (text) => { copiedTexts.push(text); },
    },
    fetchImpl: async (url, opts) => {
      exportedUrls.push({ url, headers: opts.headers });
      return {
        ok: true,
        status: 200,
        headers: { get: (k) => (k === 'Content-Disposition' ? 'attachment; filename="schema-701.jsonld.html"' : '') },
        blob: async () => ({ type: 'application/ld+json', text: async () => '<script></script>' }),
      };
    },
  });

  h.state.selectedProject = { id: 11, name: '星河项目', brand_url: 'https://brand.example.com' };
  h.setResponder(async (path, options = {}) => {
    if (path === '/api/v1/projects/11/site-audits' && !options.method) {
      const latest = sampleAudit();
      return { data: [latest], latest };
    }
    if (path === '/api/v1/projects/11/site-audits/701/llms-txt' && options.method === 'POST') {
      return {
        message: '已生成可选实验交付 llms.txt 草案。',
        data: {
          is_experimental: true,
          experimental_notice: '可选信息整理实验交付：不作为硬性评分项，不宣称可提升排名或收录。',
          entries: [{ url: 'https://www.brand.example.com/guide', title: '星河套件选型指南', section: '核心公开页面' }],
          markdown: '# 星河科技\n\n## 核心公开页面\n\n- [星河套件选型指南](https://www.brand.example.com/guide)\n',
        },
      };
    }
    return {};
  });

  h.GEO.renderProjectHome(h.state.selectedProject);
  await new Promise((r) => setImmediate(r));

  // Module 1: Crawl facts & disclaimer
  assert.match(h.nodes.siteAuditCrawlDisclaimer.textContent, /成功抓取不等于已被搜索引擎收录/);
  assert.match(h.nodes.siteAuditCrawlFacts.innerHTML, /自指规范/);
  assert.match(h.nodes.siteAuditCrawlEvidence.innerHTML, /2026-11-30T08:30:00\+08:00/);

  // Module 2: Search crawlers vs Training crawlers strictly separated
  assert.match(h.nodes.siteAuditSearchBotsTable.innerHTML, /OAI-SearchBot/);
  assert.match(h.nodes.siteAuditSearchBotsTable.innerHTML, /允许检索抓取/);
  assert.match(h.nodes.siteAuditTrainingBotsTable.innerHTML, /GPTBot/);
  assert.match(h.nodes.siteAuditTrainingBotsTable.innerHTML, /已限制训练采集/);
  assert.doesNotMatch(h.nodes.siteAuditTrainingBotsTable.innerHTML, /md-badge--danger/, 'Restricted training bot must not render as a danger error');
  assert.match(h.nodes.siteAuditRobotsNotice.innerHTML, /无需为提升搜索可见性而放行训练爬虫/);

  // Module 3: JSON-LD fact conflicts vs missing fields + snippet copy & download
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /1 项事实冲突/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /Article\.headline/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /2021 历史旧标题/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /1 项待补全/);
  assert.match(h.nodes.siteAuditJsonLdFindings.innerHTML, /Article\.datePublished/);
  assert.match(h.nodes.siteAuditJsonLdCode.textContent, /"@type":"Organization"/);

  // Clipboard success
  h.nodes.siteAuditCopyJsonLdButton.dispatch('click');
  await new Promise((r) => setImmediate(r));
  assert.equal(copiedTexts.length, 1);
  assert.match(h.nodes.siteAuditCopyJsonLdStatus.textContent, /已复制/);

  // Clipboard missing (LESSONS.md R10 boundary): must NEVER claim "已复制"
  h.setNavigatorClipboard(null);
  h.nodes.siteAuditCopyJsonLdButton.dispatch('click');
  await new Promise((r) => setImmediate(r));
  assert.doesNotMatch(h.nodes.siteAuditCopyJsonLdStatus.textContent, /已复制/);
  assert.match(h.nodes.siteAuditCopyJsonLdStatus.textContent, /手动复制/);

  // Authenticated snippet file export
  h.nodes.siteAuditDownloadJsonLdButton.dispatch('click');
  await new Promise((r) => setImmediate(r));
  assert.equal(exportedUrls[0].url, '/api/v1/projects/11/site-audits/701/export/jsonld');
  assert.equal(exportedUrls[0].headers.Authorization, 'Bearer test-token');
  assert.equal(h.downloads[0].filename, 'schema-701.jsonld.html');

  // Module 4: llms.txt requires explicit public confirmation checkbox
  h.nodes.siteAuditFillAuditedUrlButton.dispatch('click');
  assert.match(h.nodes.siteAuditLlmsEntriesInput.value, /https:\/\/www\.brand\.example\.com\/guide \| 星河套件选型指南/);
  h.nodes.siteAuditLlmsConfirmPublic.checked = false;
  assert.equal(await h.nodes.siteAuditLlmsForm.dispatch('submit')[0], false);
  assert.match(h.nodes.siteAuditLlmsMessage.textContent, /请先勾选确认/);

  h.nodes.siteAuditLlmsConfirmPublic.checked = true;
  assert.equal(await h.nodes.siteAuditLlmsForm.dispatch('submit')[0], true);
  assert.equal(h.nodes.siteAuditLlmsPreviewWrap.hidden, false);
  assert.match(h.nodes.siteAuditLlmsPreviewCode.textContent, /# 星河科技/);
  assert.match(h.nodes.siteAuditLlmsNotice.textContent, /可选信息整理实验交付/);
});

test('switching project or workspace discards late list and submit responses without cross-contamination', async () => {
  const h = createHarness();
  const slowProjectAList = deferred();
  const slowWorkspaceAlphaSubmit = deferred();

  h.setResponder((path, options = {}) => {
    if (path === '/api/v1/projects/11/site-audits' && !options.method) return slowProjectAList.promise;
    if (path === '/api/v1/projects/22/site-audits' && !options.method) return Promise.resolve({ data: [], latest: null });
    if (path === '/api/v1/projects/22/site-audits' && options.method === 'POST') return slowWorkspaceAlphaSubmit.promise;
    return Promise.resolve({ data: [], latest: null });
  });

  // 1. Start loading Project 11, then immediately switch to Project 22 before Project 11 resolves
  h.state.selectedProject = { id: 11, name: '项目甲', brand_url: 'https://alpha-project.example.com' };
  const p11Load = h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  h.state.selectedProject = { id: 22, name: '项目乙', brand_url: 'https://beta-project.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);
  assert.equal(h.nodes.siteAuditUrlInput.value, 'https://beta-project.example.com');

  slowProjectAList.resolve({
    data: [sampleAudit({ id: 901, final_url: 'https://alpha-secret.example.com/' })],
    latest: sampleAudit({ id: 901, final_url: 'https://alpha-secret.example.com/' }),
  });
  assert.equal(await p11Load, false);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, true, 'Late Project A list response must not render into Project B');
  assert.doesNotMatch(h.nodes.siteAuditSummaryBar.innerHTML, /alpha-secret/);

  // 2. Submit audit in Workspace Alpha, then switch tenant to Workspace Beta while POST is in flight
  h.nodes.siteAuditUrlInput.value = 'https://beta-project.example.com/landing';
  const alphaSubmit = h.nodes.siteAuditForm.dispatch('submit')[0];

  h.state.session.tenant = { id: 2, subdomain: 'ws-beta' };
  h.state.selectedProject = { id: 33, name: '乙工作区项目', brand_url: 'https://ws-beta.example.com' };
  await h.GEO.loadProjectSiteAudits(h.state.selectedProject);

  slowWorkspaceAlphaSubmit.resolve({
    data: sampleAudit({ id: 999, final_url: 'https://ws-alpha-leak.example.com/' }),
    message: '旧工作区结果',
  });

  assert.equal(await alphaSubmit, false);
  assert.equal(h.nodes.siteAuditResultWrap.hidden, true, 'Late Workspace Alpha POST response must be discarded');
  assert.doesNotMatch(h.nodes.siteAuditMessage.textContent, /旧工作区结果/);
  assert.doesNotMatch(h.nodes.siteAuditSummaryBar.innerHTML, /ws-alpha-leak/);
});
