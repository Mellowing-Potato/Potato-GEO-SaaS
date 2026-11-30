@php
    /* GEO AI 可见性监测面板 · 租户侧净新增看板（Phase 1）
       同构 platform-ops / analytics：blade 空壳 + public/geo-visibility.js（vanilla fetch）+ config 门控。
       红线：
         - 真实权限门在 API 层（/v1/visibility/* 已挂 auth:sanctum）；
         - 页面首屏先显「连接中」，前端 session-login 后切台面或 403 守卫态；
         - 仅消费真实端点，前端无 fixture 静默兜底（守 geo-frontend-backend-integration-discipline）。 */
    $geoVisibilityConfig = [
        'accountLoginUrl' => url('/login'),
        'accountUrl' => url('/#personal-settings'),
        'maxQuestions'    => max(1, (int) config('geo.visibility.max_questions', 10)),
        'maxCohortQuestions' => max(1, min(20, (int) config('geo.visibility.max_cohort_questions', 20))),
        'maxSampleCount'  => max(1, min(5, (int) config('geo.visibility.max_sample_count', 3))),
        'maxEnginesPerBatch' => max(1, min(8, (int) config('geo.visibility.max_engines_per_batch', 4))),
        'dailyMaxCalls'   => max(1, (int) config('geo.visibility.daily_max_calls', 200)),
    ];
    $cssVersion = file_exists(public_path('geo-visibility.css')) ? \App\Support\PublicAssetVersion::for('geo-visibility.css') : time();
    $jsVersion  = file_exists(public_path('geo-visibility.js'))  ? \App\Support\PublicAssetVersion::for('geo-visibility.js')  : time();
    $sovJsVersion = file_exists(public_path('geo-visibility-sov.js')) ? \App\Support\PublicAssetVersion::for('geo-visibility-sov.js') : time();
    $enginesJsVersion = file_exists(public_path('geo-visibility-engines.js')) ? \App\Support\PublicAssetVersion::for('geo-visibility-engines.js') : time();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="robots" content="noindex,nofollow">
    <title>智能回答可见性 · 言及</title>
    <link rel="icon" href="/brand/yanji/v1/favicon.svg" type="image/svg+xml">
    <script nonce="{{ $cspNonce }}">
        window.GEO_VISIBILITY_CONFIG = @json($geoVisibilityConfig);
    </script>
    {{-- 设计令牌：必须排在页面自身样式表【前面】，页面里的覆盖才压得住。 --}}
    <link rel="stylesheet" href="/geo-tokens.css?v={{ file_exists(public_path('geo-tokens.css')) ? \App\Support\PublicAssetVersion::for('geo-tokens.css') : time() }}">
    <link rel="stylesheet" href="/geo-shell.css?v={{ \App\Support\PublicAssetVersion::for('geo-shell.css') }}">
    <link rel="stylesheet" href="/geo-components.css?v={{ \App\Support\PublicAssetVersion::for('geo-components.css') }}">
    <link rel="stylesheet" href="/geo-fonts.css?v={{ \App\Support\PublicAssetVersion::for('geo-fonts.css') }}">
    <link rel="stylesheet" href="/geo-brand-pages.css?v={{ \App\Support\PublicAssetVersion::for('geo-brand-pages.css') }}">
    <link rel="stylesheet" href="/geo-visibility.css?v={{ $cssVersion }}">
    <link rel="stylesheet" href="/geo-typography.css?v={{ \App\Support\PublicAssetVersion::for('geo-typography.css') }}">
    <link rel="stylesheet" href="/geo-page-navigation.css?v={{ \App\Support\PublicAssetVersion::for('geo-page-navigation.css') }}">
</head>
<body class="geo-visibility geo-app geo-standalone">

<!-- 连接中 / 守卫态遮罩 -->
<div class="ops-state" id="guardState" hidden>
    <div class="ops-state-box">
        <div class="ob-spinner" id="guardIcon" aria-hidden="true"></div>
        <div class="ob-icon" id="guardGlyph" hidden>!</div>
        <h2 id="guardTitle">连接中…</h2>
        <p id="guardText">正在校验可见性面板访问权限</p>
        <a class="btn" id="guardLink" href="#" hidden>登录言及</a>
    </div>
</div>

<div class="geo-page-shell">
    @include('partials.workspace-topbar', ['mode' => 'page'])
    @include('partials.tenant-workspace-sidebar', ['currentPage' => 'visibility'])
    <div class="geo-page-content">

<nav class="section-nav" aria-label="监测视图">
    <a href="#sec-list" class="on">监测历史</a>
    <a href="#sec-new">发起监测</a>
    <a href="#sec-detail">运行详情</a>
</nav>

<main class="wrap">
    <div class="view-title">
        <h1>智能回答可见性</h1>
        <span class="vt-sub" id="gvSub">当前接入豆包（支持配置阿里云百炼与 OpenAI 官方联网引擎），监测品牌在 AI 回答里的曝光与信源</span>
    </div>
    <p class="monitoring-scope">这里观察品牌是否出现在智能回答及其信源中；结果与站点的爬虫访问量分别统计。</p>

    <p class="form-msg" id="monitoringConfigNotice">未配置豆包监测，请先在<a href="{{ url('/#aikeys') }}">设置中填写模型配置</a>。</p>
    <p class="form-msg" id="formMsg" role="status" aria-live="polite"></p>

    <!-- ============ 一、监测历史 ============ -->
    <section id="sec-list">
        <div class="panel" id="cohortsSummaryPanel">
            <div class="panel-head">
                <h2 tabindex="-1">固定问集同口径分母概览</h2>
                <span class="hint">仅对相同「问集版本 + 配置版本」汇总比较；失败与待核对样本单列，不计入品牌提及率合格分母</span>
                <div class="spacer"></div>
                <div class="toolbar">
                    <select id="summaryProjectId" aria-label="概览所属项目" disabled>
                        <option value="">正在加载项目…</option>
                    </select>
                    <button type="button" class="btn ghost" id="refreshCohortsBtn">刷新概览</button>
                </div>
            </div>
            <div class="panel-body" id="cohortsSummaryHost">
                <div class="state-tpl"><div class="st-icon">○</div><p>正在加载固定问集可比概览…</p></div>
            </div>
        </div>

        <div class="panel" id="entityConfigPanel">
            <div class="panel-head">
                <h2 tabindex="-1">品牌与竞品实体配置</h2>
                <span class="hint">人工确认本品牌及最多 10 个竞品的名称、别名与官方独立域名；不盲猜，零额外模型调用</span>
                <div class="spacer"></div>
                <div class="toolbar">
                    <span class="pill neutral" id="entityConfigBadge">读取中</span>
                    <button type="button" class="btn ghost" id="toggleEntityConfigBtn" aria-expanded="false">展开配置</button>
                </div>
            </div>
            <div class="panel-body" id="entityConfigBody" hidden>
                <p class="fld-help" id="entityConfigVersionInfo">正在读取当前项目的品牌与竞品实体配置…</p>
                <p class="form-msg" id="entityConfigMsg" role="status" aria-live="polite"></p>
                <form id="entityConfigForm" class="run-form">
                    <div class="gv-form-grid">
                        <label class="fld" for="entityBrandName">
                            <span class="fld-label">本品牌名称（必填）</span>
                            <input type="text" id="entityBrandName" maxlength="120" placeholder="例如：青松智造" required>
                        </label>
                        <label class="fld" for="entityBrandAliases">
                            <span class="fld-label">本品牌别名（逗号或顿号分隔）</span>
                            <input type="text" id="entityBrandAliases" placeholder="例如：QingSongMES, 青松工业软件">
                        </label>
                        <label class="fld" for="entityBrandDomains">
                            <span class="fld-label">官方确认域名（逗号分隔，仅限独立域名/子域名）</span>
                            <input type="text" id="entityBrandDomains" placeholder="例如：qingsong.example.com, docs.qingsong.example.com">
                        </label>
                    </div>
                    <div class="gv-inline-hint" id="entityDomainSuggestionRow" hidden>
                        <span class="fld-help" id="entityDomainSuggestionText"></span>
                        <button type="button" class="btn ghost" id="applySuggestedDomainBtn">填入候选域名</button>
                    </div>
                    <div class="gv-budget-box" id="entityAmbiguityNotice" hidden aria-live="polite"></div>

                    <div class="gv-comp-header">
                        <span class="fld-label">对比竞品列表（可选，最多 10 个，支持各自别名与官方域名）</span>
                        <button type="button" class="btn ghost" id="addCompetitorBtn">新增竞品</button>
                    </div>
                    <div class="gv-items-list" id="competitorRowsHost"></div>

                    <label class="gv-check-row" for="entityConfigConfirmed">
                        <input type="checkbox" id="entityConfigConfirmed">
                        <span>我已人工核对以上本品牌与竞品的名称、别名及官方独立域名（不含第三方平台子目录），确认保存并生成实体配置版本</span>
                    </label>
                    <div class="form-actions">
                        <button type="submit" class="btn primary" id="saveEntityConfigBtn" disabled>确认保存实体配置</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="panel" id="sovCitationPanel">
            <div class="panel-head">
                <h2 tabindex="-1">竞品声量（SOV）与高频信源挖掘</h2>
                <span class="hint">口径：样本回答声量（SOV），非市场份额；仅统计合格联网回答，检索参考与正文引用严格分离</span>
                <div class="spacer"></div>
                <div class="toolbar">
                    <select id="sovScopeSelect" aria-label="选择同口径版本或单轮批次" disabled>
                        <option value="">正在加载同口径切片…</option>
                    </select>
                    <div class="gv-switch-group" role="group" aria-label="品牌词分组切换">
                        <button type="button" class="gv-switch-btn is-active" id="sovStratumUnbrandedBtn" data-sov-stratum="unbranded" aria-pressed="true">非品牌词（unbranded）</button>
                        <button type="button" class="gv-switch-btn" id="sovStratumBrandedBtn" data-sov-stratum="branded" aria-pressed="false">含品牌词（branded）</button>
                    </div>
                    <button type="button" class="btn ghost" id="refreshSovBtn">刷新声量</button>
                </div>
            </div>
            <div class="panel-body" id="sovCitationHost">
                <div class="state-tpl"><div class="st-icon">○</div><p>正在加载同口径声量与信源统计…</p></div>
            </div>
        </div>

        <div class="panel" id="multiEngineComparisonPanel">
            <div class="panel-head">
                <h2 tabindex="-1">同问题多引擎并排对比</h2>
                <span class="pill warn" id="comparisonSamplingBadge">供应商联网 API 采样（非消费端 App 排名）</span>
                <span class="hint">按题目并排对照各引擎回答证据、正文引用与检索参考计数；不计算跨引擎综合评分</span>
                <div class="spacer"></div>
                <div class="toolbar">
                    <select id="comparisonGroupSelect" aria-label="选择多引擎对比批次" disabled>
                        <option value="">正在加载对比批次…</option>
                    </select>
                    <button type="button" class="btn ghost" id="refreshComparisonBtn">刷新对比</button>
                </div>
            </div>
            <div class="panel-body" id="multiEngineComparisonHost">
                <div class="state-tpl"><div class="st-icon">○</div><p>正在加载同问题多引擎并排对比…</p></div>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head"><h2 tabindex="-1">监测历史</h2><div class="spacer"></div>
                <button class="btn ghost" id="refreshBtn">刷新</button>
            </div>
            <div class="panel-body">
                <div class="tbl-wrap">
                    <table class="tbl">
                        <thead><tr>
                            <th>ID</th><th>问题</th><th>状态</th>
                            <th>搜索次数</th><th>Tokens</th><th>耗时</th><th>时间</th>
                        </tr></thead>
                        <tbody id="runListBody">
                            <tr><td colspan="7" class="state-td"><div class="skeleton" role="status" aria-label="加载中"><div class="sk w80"></div><div class="sk w60"></div><div class="sk w40"></div></div></td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="pager" id="runListPager"></div>
            </div>
        </div>
    </section>

    <!-- ============ 二、发起监测 ============ -->
    <section id="sec-new">
        <div class="panel" id="engineConnectionsPanel">
            <div class="panel-head">
                <h2 tabindex="-1">多引擎监测连接管理（BYOK）</h2>
                <span class="hint">仅允许官方 Responses 联网搜索接口；密钥加密存储、界面仅显脱敏掩码，新增或保存不会自动启用或自动发起付费探针</span>
                <div class="spacer"></div>
                <div class="toolbar">
                    <span class="pill neutral" id="engineConnectionsBadge">读取中</span>
                    <button type="button" class="btn ghost" id="refreshEngineConnectionsBtn">刷新连接</button>
                    <button type="button" class="btn ghost" id="toggleEngineConnFormBtn" aria-expanded="false">新增监测连接</button>
                </div>
            </div>
            <div class="panel-body">
                <div class="gv-budget-box" id="engineDailyBudgetBanner" aria-live="polite">正在读取今日工作区监测调用预算…</div>
                <p class="form-msg" id="engineConnectionMsg" role="status" aria-live="polite"></p>
                <div class="gv-conn-list" id="engineConnectionsListHost">
                    <div class="state-tpl"><div class="st-icon">○</div><p>正在加载可用监测连接…</p></div>
                </div>
                <form id="engineConnectionForm" class="run-form gv-conn-form" hidden>
                    <div class="gv-comp-header">
                        <strong id="engineConnFormTitle">新增官方联网监测连接</strong>
                        <button type="button" class="btn ghost" id="cancelEngineConnEditBtn">收起表单</button>
                    </div>
                    <div class="gv-form-grid">
                        <label class="fld" for="engineConnProvider">
                            <span class="fld-label">供应商（必填，仅官方联网搜索）</span>
                            <select id="engineConnProvider">
                                <option value="volces">火山方舟（豆包 Responses）</option>
                                <option value="dashscope">阿里云百炼（通义 Responses）</option>
                                <option value="openai">OpenAI（Responses）</option>
                            </select>
                        </label>
                        <label class="fld" for="engineConnLabel">
                            <span class="fld-label">连接名称</span>
                            <input type="text" id="engineConnLabel" maxlength="120" placeholder="例如：阿里云百炼千问联网">
                        </label>
                        <label class="fld" for="engineConnModel">
                            <span class="fld-label">模型名称（必填）</span>
                            <input type="text" id="engineConnModel" maxlength="120" placeholder="例如：doubao-seed-2-0-lite-260215" required>
                        </label>
                    </div>
                    <div class="gv-form-grid">
                        <label class="fld" for="engineConnBaseUrl">
                            <span class="fld-label">官方 HTTPS 接入地址（必填，严格校验分供应商白名单）</span>
                            <input type="url" id="engineConnBaseUrl" maxlength="2048" placeholder="https://ark.cn-beijing.volces.com/api/v3" required>
                            <span class="fld-help" id="engineConnHostHint">仅允许对应供应商官方 HTTPS 域名，跨供应商主机将被拒绝。</span>
                        </label>
                        <label class="fld" for="engineConnApiKey">
                            <span class="fld-label" id="engineConnApiKeyLabel">API Key（必填，加密保存）</span>
                            <input type="password" id="engineConnApiKey" maxlength="500" autocomplete="off" placeholder="填入该供应商 API Key">
                            <span class="fld-help" id="engineConnApiKeyHelp">界面仅展示脱敏尾号；修改供应商或接入地址时必须重新输入新 Key。</span>
                        </label>
                    </div>
                    <div class="gv-form-grid">
                        <label class="fld" for="engineConnLocale">
                            <span class="fld-label">默认语言/地区</span>
                            <select id="engineConnLocale">
                                <option value="zh-CN" selected>中文（zh-CN）</option>
                                <option value="en-US">英文（en-US）</option>
                            </select>
                        </label>
                        <label class="fld" for="engineConnRegion">
                            <span class="fld-label">接入地域备注（可选）</span>
                            <input type="text" id="engineConnRegion" maxlength="64" placeholder="例如：cn-beijing">
                        </label>
                    </div>
                    <label class="gv-check-row" for="engineConnIsActive">
                        <input type="checkbox" id="engineConnIsActive">
                        <span>保存后启用此监测连接（新增默认不自动启用；保存不会自动发送付费联网测试）</span>
                    </label>
                    <div class="form-actions">
                        <button type="submit" class="btn primary" id="saveEngineConnBtn">保存监测连接</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="panel" id="cohortRunPanel">
            <div class="panel-head">
                <h2 tabindex="-1">按固定问集发起可比采样</h2>
                <span class="hint">锁定不可变问集版本与冻结连接快照；发起前确认本轮总计划样本上限</span>
            </div>
            <div class="panel-body">
                <form id="cohortRunForm" class="run-form">
                    <label class="fld" for="cohortProjectId">
                        <span class="fld-label">当前项目</span>
                        <select id="cohortProjectId" disabled>
                            <option value="">正在加载项目…</option>
                        </select>
                    </label>
                    <div class="gv-form-grid">
                        <label class="fld" for="cohortSetSelect">
                            <span class="fld-label">固定问集（必填）</span>
                            <select id="cohortSetSelect" disabled>
                                <option value="">当前项目暂无固定问集</option>
                            </select>
                        </label>
                        <label class="fld" for="cohortVersionSelect">
                            <span class="fld-label">问集版本（必填，默认最新不可变版本）</span>
                            <select id="cohortVersionSelect" disabled>
                                <option value="">请先创建或选择固定问集</option>
                            </select>
                        </label>
                        <label class="fld" for="cohortSampleCount">
                            <span class="fld-label">每题重复采样次数（1–{{ max(1, min(5, (int) config('geo.visibility.max_sample_count', 3))) }} 次）</span>
                            <select id="cohortSampleCount">
                                @for ($s = 1; $s <= max(1, min(5, (int) config('geo.visibility.max_sample_count', 3))); $s++)
                                    <option value="{{ $s }}" @if($s === 1) selected @endif>每题采样 {{ $s }} 次{{ $s === 1 ? '（默认）' : '（独立入队观测波动）' }}</option>
                                @endfor
                            </select>
                        </label>
                    </div>
                    <div class="gv-engine-picker" id="cohortEnginePickerHost"></div>
                    <div class="gv-budget-box" id="cohortBudgetPreview" aria-live="polite">
                        请先在下方创建并确认保存当前项目的固定问集，即可在此预览本轮计划样本总数与配置版本。
                    </div>
                    <label class="gv-check-row" for="cohortBudgetConfirmed">
                        <input type="checkbox" id="cohortBudgetConfirmed" disabled>
                        <span id="cohortBudgetConfirmLabel">我已核对问集版本、配置版本与总计划样本数，确认冻结本轮调用预算</span>
                    </label>
                    <div class="form-actions">
                        <button type="submit" class="btn primary" id="cohortSubmitBtn" disabled>冻结预算并发起可比采样</button>
                        <a class="btn ghost" href="#sec-list">查看同口径分母概览</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="panel" id="questionSetPanel">
            <div class="panel-head">
                <h2 tabindex="-1">固定问集管理</h2>
                <span class="hint">最多 {{ max(1, min(20, (int) config('geo.visibility.max_cohort_questions', 20))) }} 条核心问题；修改文本、品牌词标记或意图分层后自动保存为新版本，不覆盖历史版本</span>
            </div>
            <div class="panel-body">
                <div class="toolbar gv-editor-toolbar">
                    <select id="editorSetSelect" aria-label="选择要查看或编辑的固定问集" disabled>
                        <option value="new">+ 新建固定问集</option>
                    </select>
                    <button type="button" class="btn ghost" id="newQuestionSetBtn">新建问集</button>
                    <button type="button" class="btn ghost" id="importSuggestionsToSetBtn">导入项目候选问题（草稿）</button>
                    <button type="button" class="btn ghost" id="addQuestionSetItemBtn">新增一题</button>
                </div>
                <p class="fld-help" id="editorVersionInfo">正在新建固定问集：人工确认保存后将生成不可变版本 v1。</p>
                <p class="form-msg" id="questionSetMsg" role="status" aria-live="polite"></p>
                <form id="questionSetForm" class="run-form">
                    <div class="gv-form-grid">
                        <label class="fld" for="questionSetName">
                            <span class="fld-label">问集名称（必填）</span>
                            <input type="text" id="questionSetName" maxlength="120" placeholder="例如：核心品类与品牌对比基准问集" required>
                        </label>
                        <label class="fld" for="questionSetLocale">
                            <span class="fld-label">测试语言/地区</span>
                            <select id="questionSetLocale">
                                <option value="zh-CN" selected>中文（zh-CN）</option>
                                <option value="en-US">英文（en-US）</option>
                            </select>
                        </label>
                    </div>
                    <div class="gv-items-list" id="questionSetItemsHost"></div>
                    <span class="fld-help cost-help" id="questionSetCountHelp">已配置 0 / {{ max(1, min(20, (int) config('geo.visibility.max_cohort_questions', 20))) }} 题。</span>
                    <label class="gv-check-row" for="questionSetConfirmed">
                        <input type="checkbox" id="questionSetConfirmed">
                        <span>我已人工核对以上题目文本、是否含品牌提示（branded / unbranded）与意图分层（研究 / 对比 / 购买），确认保存不可变版本</span>
                    </label>
                    <div class="form-actions">
                        <button type="submit" class="btn primary" id="saveQuestionSetBtn" disabled>确认保存问集版本</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head"><h2 tabindex="-1">发起一轮监测</h2><span class="hint">单问题通常 1–4 分钟；最多 {{ max(1, (int) config('geo.visibility.max_questions', 10)) }} 个问题，每个问题独立执行</span></div>
            <div class="panel-body">
                <form id="newRunForm" class="run-form">
                    <label class="fld" for="projectId">
                        <span class="fld-label">项目（必填）</span>
                        <select name="project_id" id="projectId" required disabled aria-describedby="projectHelp">
                            <option value="">正在加载项目…</option>
                        </select>
                        <span class="fld-help" id="projectHelp">从工作台进入时会自动使用当前项目。</span>
                    </label>
                    <label class="fld" for="questions">
                        <span class="fld-label">问题（必填，每行一个；每个 ≤500 字，最多 {{ max(1, (int) config('geo.visibility.max_questions', 10)) }} 个）</span>
                        <textarea name="questions" id="questions" rows="4" placeholder="可点击下方项目问题加入，也可以自己填写；每行一个问题。" required aria-describedby="questionCount"></textarea>
                        <span class="fld-help cost-help" id="questionCount">已填写 0 个问题。提交后每个问题独立执行。</span>
                    </label>
                    <div class="question-suggestions" id="questionSuggestions" aria-live="polite">
                        <div class="suggestions-head">
                            <strong>可选监测问题</strong>
                            <span id="suggestionHint">正在读取当前项目已有的问题库，不调用模型。</span>
                        </div>
                        <div class="suggestion-list" id="suggestionList"></div>
                    </div>
                    <div class="gv-engine-picker" id="freeRunEnginePickerHost"></div>
                    <div class="gv-budget-box" id="freeRunBudgetPreview" aria-live="polite" hidden></div>
                    <div class="form-actions">
                        <button type="submit" class="btn primary" id="submitBtn" disabled>发起监测</button>
                    </div>
                </form>
            </div>
        </div>
    </section>

    <!-- ============ 三、运行详情 ============ -->
    <section id="sec-detail">
        <div class="panel">
            <div class="panel-head"><h2 tabindex="-1">运行详情</h2><div class="spacer"></div>
                <button class="btn ghost" id="downloadMd" hidden>下载 Markdown</button>
                <button class="btn ghost" id="downloadHtml" hidden>下载 HTML</button>
            </div>
            <div class="panel-body" id="runDetailHost">
                <div class="state-tpl"><div class="st-icon">○</div><p>从「监测历史」选择一条运行查看详情。</p><a class="btn ghost" href="#sec-list">查看监测历史</a></div>
            </div>
        </div>
    </section>
</main>
    </div>
</div>

<script src="/geo-page-navigation.js?v={{ \App\Support\PublicAssetVersion::for('geo-page-navigation.js') }}" defer></script>
<script src="/geo-visibility.js?v={{ $jsVersion }}" defer></script>
<script src="/geo-visibility-sov.js?v={{ $sovJsVersion }}" defer></script>
<script src="/geo-visibility-engines.js?v={{ $enginesJsVersion }}" defer></script>
</body>
</html>
