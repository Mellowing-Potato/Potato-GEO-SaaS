<section class="workspace-view project-workspace is-active md-app" id="projectWorkspacePanel" data-workspace-view="projects">
            <section class="md-panel project-directory" id="projectDirectoryPanel" hidden>
                <div class="project-directory-heading"><div><h2 tabindex="-1" id="projectDirectoryTitle">项目管理</h2><p>选择项目查看概览、编辑档案或继续工作。</p></div><button type="button" class="md-btn md-btn--primary" id="directoryNewProject">新建项目</button></div>
                <label for="directoryProjectSearch">搜索项目</label><input type="search" class="md-input" id="directoryProjectSearch" placeholder="项目名称或品牌">
                <div class="project-directory-list" id="directoryProjectList"></div>
            </section>
            <section class="project-trash-page" id="projectTrashSection" hidden aria-labelledby="projectTrashTitle">
                <div class="project-directory-heading"><div><h2 tabindex="-1" id="projectTrashTitle">回收站</h2><p>查看已删除的项目和文章；到期但尚未清理的内容也会保留在列表中。</p></div><button type="button" class="md-btn md-btn--secondary" id="projectTrashRefresh">刷新</button></div>
                <p class="project-trash-note">项目和文章保留 <b id="projectTrashRetention">7</b> 天。恢复项目会找回其本地内容和自动化任务；文章会回到删除前的状态。已撤回的外站内容需要重新发布。</p>
                <div class="project-trash-list" id="projectTrashList"><p class="muted">正在读取回收站…</p></div>
                <p class="md-status" id="projectTrashMessage" role="status" aria-live="polite"></p>
            </section>
            <p class="md-status" id="projectDetailMessage"></p>
            <div class="workspace-grid project-detail-grid" id="projectEditorViews">
                <section class="md-panel create-panel" id="createProjectPanel">
                    <div class="pj-sheet">
                        <section class="onboarding-guide" id="onboardingGuide" aria-label="首次使用指引">
                            <div class="onboarding-guide-head">
                                <div>
                                    <p class="md-eyebrow md-eyebrow--lead">快速上手</p>
                                    <h2>3 步开启首次 AI 搜索诊断</h2>
                                </div>
                                <span class="md-badge md-badge--neutral" id="onboardingModelBadge">检查模型状态…</span>
                            </div>
                            <ol class="onboarding-steps">
                                <li class="onboarding-step" id="onboardingStepModel" data-step-state="current">
                                    <span class="onboarding-step-ix" aria-hidden="true">01</span>
                                    <div class="onboarding-step-body">
                                        <strong>配置文本模型</strong>
                                        <p id="onboardingModelCopy">先填自己的 API Key 或连接本机 Magpie，配好文本模型即可驱动诊断与写作。</p>
                                        <button class="md-btn md-btn--primary md-btn--sm" id="onboardingGoModels" type="button" data-open-workspace-view="aikeys">去配置文本模型</button>
                                    </div>
                                </li>
                                <li class="onboarding-step" id="onboardingStepProject" data-step-state="todo">
                                    <span class="onboarding-step-ix" aria-hidden="true">02</span>
                                    <div class="onboarding-step-body">
                                        <strong>建立第一个项目</strong>
                                        <p>填项目名称、品牌与目标市场即可创建，官网与竞品可在项目设置里随时补全。</p>
                                    </div>
                                </li>
                                <li class="onboarding-step" id="onboardingStepSkill" data-step-state="todo">
                                    <span class="onboarding-step-ix" aria-hidden="true">03</span>
                                    <div class="onboarding-step-body">
                                        <strong>运行首个 GEO 技能</strong>
                                        <p>执行意图挖掘或综合诊断，生成可导出的 Markdown / HTML / DOCX 报告。</p>
                                    </div>
                                </li>
                            </ol>
                        </section>
                        <div class="pj-lead pj-lead-fresh">
                            <p class="md-eyebrow md-eyebrow--lead">第 2 步</p>
                            <h2>建立你的第一个项目</h2>
                            <p>先填核心信息即可创建，之后的诊断、内容和分发都会围绕这份档案展开。</p>
                        </div>
                        <div class="pj-lead pj-lead-new">
                            <p class="md-eyebrow md-eyebrow--lead">新建项目</p>
                            <h2>填一张项目档案</h2>
                            <p>先填核心信息即可创建，其余诊断输入可稍后在项目设置里补充。</p>
                        </div>
                        <div class="stage-rail pj-create-rail rail-ghost" id="pjCreateRail" aria-hidden="true" hidden>
                            <div class="stage-node"><i></i><b>研究</b></div>
                            <div class="stage-node"><i></i><b>策略</b></div>
                            <div class="stage-node"><i></i><b>内容</b></div>
                            <div class="stage-node"><i></i><b>发布</b></div>
                            <div class="stage-node"><i></i><b>监测</b></div>
                            <div class="stage-node"><i></i><b>迭代</b></div>
                        </div>
                        <div class="rail-caption" id="pjCreateRailCaption" hidden>创建后，项目会沿这条工作流推进</div>
<form class="pj-formbody" id="createProjectForm">
                            <div class="md-legend pj-legend">核心信息<small>填完这几项就能创建项目并开始诊断。</small></div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-name">项目名称 <span class="req">*</span></label>
                                <div class="md-field"><input id="createProject-name" aria-describedby="createProject-name-help" class="md-input" name="name" required maxlength="255" placeholder="例如：2026 AI 搜索可见性增长"><div class="md-field-hint" id="createProject-name-help">用于在工作台里区分不同品牌或优化阶段。</div></div>
                            </div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-brand_name">品牌名称</label>
                                <div class="md-field"><input id="createProject-brand_name" aria-describedby="createProject-brand_name-help" class="md-input" name="brand_name" maxlength="255" placeholder="例如：言及"><div class="md-field-hint" id="createProject-brand_name-help">希望在 AI 回答中被提及和推荐的品牌或产品名。</div></div>
                            </div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-target_market">目标市场</label>
                                <div class="md-field"><input id="createProject-target_market" aria-describedby="createProject-target_market-help" class="md-input" name="target_market" maxlength="255" placeholder="例如：国内 B2B SaaS 企业 / 华东制造业"><div class="md-field-hint" id="createProject-target_market-help">填写目标客户群、所在行业或主要服务地区。</div></div>
                            </div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-product_description">产品说明</label>
                                <div class="md-field"><textarea id="createProject-product_description" class="md-textarea" name="product_description" maxlength="2000" rows="2" placeholder="一句话说明产品解决什么问题、核心功能和服务对象"></textarea></div>
                            </div>
                            <details class="pj-more-fields" id="createProjectMoreFields">
                                <summary class="pj-more-summary">
                                    <span class="pj-more-title">更多诊断输入（选填 · 官网 / 关键词 / 竞品 / 目标）</span>
                                    <span class="pj-more-hint">建好项目后也可在「项目设置」里补充或用 AI 推荐</span>
                                </summary>
                                <div class="pj-more-body">
                                    <div class="pj-field">
                                        <label class="md-field-label" for="createProject-brand_url">官网地址（可选）</label>
                                        <div class="md-field"><input id="createProject-brand_url" aria-describedby="createProject-brand_url-help" class="md-input" name="brand_url" type="url" maxlength="500" autocomplete="off" placeholder="https://example.com"><div class="md-field-hint" id="createProject-brand_url-help">没有正式官网可留空，请勿填写测试地址。</div></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="createProject-target_keywords">目标关键词</label>
                                        <div class="md-field"><textarea id="createProject-target_keywords" aria-describedby="createProject-target_keywords-help" class="md-textarea" name="target_keywords" rows="3" placeholder="AI 搜索优化&#10;GEO 内容诊断"></textarea><div class="md-field-hint" id="createProject-target_keywords-help">每行填写一个目标问题或关键词。</div></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="createProject-competitors">竞品</label>
                                        <div class="md-field"><textarea id="createProject-competitors" aria-describedby="createProject-competitors-help" class="md-textarea" name="competitors" rows="3" placeholder="竞品品牌名或官网地址"></textarea><div class="md-field-hint" id="createProject-competitors-help">每行填写一个主要竞品，便于做对比诊断。</div></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="createProject-goals">目标</label>
                                        <div class="md-field"><textarea id="createProject-goals" class="md-textarea" name="goals" maxlength="2000" rows="2" placeholder="例如：提升核心场景问答里的品牌提及率与引用准确率"></textarea></div>
                                    </div>
                                </div>
                            </details>
                            <div class="md-formfoot pj-formfoot">
                                <button class="md-btn md-btn--primary" type="submit">创建项目</button>
                                <button class="md-btn md-btn--secondary" id="cancelCreateProjectButton" type="button">取消</button>
                                <p class="md-status" id="createProjectMessage"></p>
                            </div>
                        </form>
                    </div>
                </section>

                <section class="detail-panel" id="projectDetail" hidden>
                    <div class="project-home">
                    <header class="ws-head">
                        <div class="ws-head-top">
                            <div class="ws-title">
                                <div class="ws-title-row"><h1 id="detailTitle">项目详情</h1><div class="ws-head-actions"><button class="md-btn md-btn--secondary md-btn--sm" id="reloadProjectsButton" type="button">刷新</button><button class="md-btn md-btn--secondary md-btn--sm" id="projectSettingsButton" type="button">项目设置</button></div></div>
                                <p class="ws-meta" id="projectHomeMeta"></p>
                            </div>
                            <div class="ws-metrics" aria-label="项目数据">
                                <a class="md-panel md-stat ws-metric" id="projectHomeVisibilityLink" href="/visibility"><span class="ws-metric-label">智能回答监测</span><strong class="ws-metric-value" id="projectHomeVisibilityValue">—</strong><span class="ws-metric-delta" id="projectHomeVisibilityDelta"></span></a>
                                <a class="md-panel md-stat ws-metric" id="projectHomeCrawlerLink" href="/analytics"><span class="ws-metric-label">AI 爬虫访问 · 近 7 天 <span class="md-badge md-badge--neutral">全工作区</span></span><strong class="ws-metric-value" id="projectHomeCrawlerValue">—</strong><span class="ws-metric-delta" id="projectHomeCrawlerDelta"></span></a>
                                <a class="md-panel md-stat ws-metric" id="projectHomePublishedLink" href="#content-library"><span class="ws-metric-label">已发布文章</span><strong class="ws-metric-value" id="projectHomePublishedValue">—</strong><span class="ws-metric-delta" id="projectHomePublishedDelta"></span></a>
                            </div>
                        </div>
                    </header>
                    <section class="md-panel ws-stage" aria-label="项目阶段">
                        <div class="stage-rail" id="pjStageRail" aria-label="项目阶段进度"></div>
                        <button class="md-btn md-btn--secondary md-btn--sm" id="openAnalysisButton" type="button">执行综合诊断</button>
                    </section>
                    <section class="md-panel pj-day1-card" id="projectHomeDay1Card" hidden aria-labelledby="projectHomeDay1Title">
                        <div class="pj-day1-body">
                            <div class="pj-day1-head">
                                <span class="md-badge md-badge--primary" id="projectHomeDay1Badge">推荐第一步</span>
                                <h2 id="projectHomeDay1Title">运行你的第一个 GEO 技能</h2>
                            </div>
                            <p class="pj-day1-desc" id="projectHomeDay1Desc">项目档案已就绪。先执行意图挖掘或综合诊断，摸清目标客户在 AI 搜索里最常问的问题。</p>
                            <ul class="pj-day1-facts">
                                <li>按你自己的模型供应商账户计费，单次消耗少量 tokens</li>
                                <li>后台异步执行，切换页面不中断；结果未知时不会自动重发</li>
                                <li>完成后自动归档，支持导出 Markdown / HTML / DOCX</li>
                            </ul>
                            <div class="pj-day1-actions">
                                <button class="md-btn md-btn--primary" id="projectHomeDay1Primary" type="button">运行第一个技能</button>
                                <button class="md-btn md-btn--secondary" id="projectHomeDay1Secondary" type="button">执行综合诊断</button>
                            </div>
                        </div>
                    </section>
                    <section class="md-panel" aria-labelledby="projectHomeQueueTitle">
                        <div class="md-panel-head"><h2 id="projectHomeQueueTitle">接下来做什么</h2><span id="projectHomeQueueCount"></span></div>
                        <p class="project-home-notice" id="projectHomeArticleNotice" hidden></p>
                        <p class="project-home-notice" id="projectHomeStageNotice" hidden></p>
                        <ol class="queue" id="projectHomeQueue"></ol>
                        <div class="md-empty" id="projectHomeQueueEmpty" hidden><div class="md-empty-title">现在没有需要你处理的事</div><p>新的审核、被拦下的文章和该执行的技能会出现在这里。</p></div>
                        <div class="project-home-foot"><button class="md-link" id="projectHomeQueueToggle" type="button" hidden></button></div>
                    </section>
                    <section class="md-panel sa-panel" id="projectSiteAuditSection" aria-labelledby="projectSiteAuditTitle">
                        <div class="md-panel-head">
                            <div class="sa-head-title">
                                <h2 id="projectSiteAuditTitle">官网 GEO 技术体检</h2>
                                <span class="md-badge md-badge--neutral">只读诊断 · 零模型费</span>
                            </div>
                            <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditReloadButton" type="button">刷新记录</button>
                        </div>
                        <div class="md-panel-body sa-body">
                            <p class="sa-intro">输入客户现有官网公开 URL，确定性核验可抓取性、索引指令、机器人路径规则与 JSON-LD 一致性。全程只读不改站、不执行第三方脚本、不消耗模型额度。</p>
                            <form class="sa-form" id="siteAuditForm">
                                <div class="sa-url-row">
                                    <div class="md-field sa-url-field">
                                        <label class="md-field-label" for="siteAuditUrlInput">目标公开页面 URL</label>
                                        <input class="md-input md-input--mono" id="siteAuditUrlInput" name="url" type="text" inputmode="url" maxlength="2000" autocomplete="off" placeholder="https://example.com/products">
                                    </div>
                                    <div class="sa-submit-slot">
                                        <button class="md-btn md-btn--primary" id="siteAuditSubmitButton" type="submit">一键只读体检</button>
                                    </div>
                                </div>
                                <details class="pj-more-fields sa-sameas-details" id="siteAuditSameAsDetails">
                                    <summary class="pj-more-summary">
                                        <span class="pj-more-title">已确认的官方外部主页（选填 · 用于生成 JSON-LD sameAs）</span>
                                        <span class="pj-more-hint">每行一条公开 http(s) 链接；不填则安全省略，绝不自动编造</span>
                                    </summary>
                                    <div class="pj-more-body sa-sameas-body">
                                        <label class="md-field-label" for="siteAuditSameAsInput">官方主页链接列表</label>
                                        <textarea class="md-textarea md-input--mono" id="siteAuditSameAsInput" rows="2" placeholder="https://github.com/example-org"></textarea>
                                    </div>
                                </details>
                                <p class="md-status" id="siteAuditMessage" role="status" aria-live="polite"></p>
                            </form>

                            <div class="sa-history-block" id="siteAuditHistoryWrap" hidden>
                                <div class="md-history">
                                    <div class="md-history-head">本项目历史体检快照</div>
                                    <div id="siteAuditHistoryList"></div>
                                </div>
                            </div>

                            <div class="md-empty md-empty--sm" id="siteAuditEmptyState">
                                <div class="md-empty-title">当前项目还没有官网技术体检快照</div>
                                <p>填入客户官网首页或核心落地页地址，即可生成可导出的只读技术诊断与修复代码片段。</p>
                            </div>

                            <div class="sa-result" id="siteAuditResultWrap" hidden>
                                <div class="sa-result-toolbar">
                                    <div class="sa-result-summary" id="siteAuditSummaryBar"></div>
                                    <div class="sa-result-actions">
                                        <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditExportMdButton" type="button">导出 Markdown 报告</button>
                                        <button class="md-btn md-btn--ghost md-btn--sm" id="siteAuditExportJsonButton" type="button">导出 JSON 快照</button>
                                    </div>
                                </div>

                                <section class="sa-module" id="siteAuditCrawlModule" aria-labelledby="siteAuditMod1Title">
                                    <h3 class="sa-module-title" id="siteAuditMod1Title">① 可抓取与索引事实</h3>
                                    <div class="md-note" id="siteAuditCrawlDisclaimer"></div>
                                    <div class="sa-kv-grid" id="siteAuditCrawlFacts"></div>
                                    <div class="sa-evidence" id="siteAuditCrawlEvidence"></div>
                                </section>

                                <section class="sa-module" id="siteAuditRobotsModule" aria-labelledby="siteAuditMod2Title">
                                    <h3 class="sa-module-title" id="siteAuditMod2Title">② robots.txt 机器人精确路径诊断（RFC 9309 最长路径匹配）</h3>
                                    <div class="md-note" id="siteAuditRobotsNotice"></div>
                                    <div class="sa-bots-split">
                                        <div class="sa-bot-tier">
                                            <div class="sa-tier-head">
                                                <h4>搜索检索爬虫</h4>
                                                <span class="md-badge md-badge--primary">决定搜索收录与回答引用</span>
                                            </div>
                                            <div class="md-tablewrap" id="siteAuditSearchBotsTable"></div>
                                        </div>
                                        <div class="sa-bot-tier">
                                            <div class="sa-tier-head">
                                                <h4>模型训练爬虫</h4>
                                                <span class="md-badge md-badge--neutral">控制训练语料 · 与搜索可见性独立</span>
                                            </div>
                                            <div class="md-tablewrap" id="siteAuditTrainingBotsTable"></div>
                                        </div>
                                    </div>
                                </section>

                                <section class="sa-module" id="siteAuditJsonLdModule" aria-labelledby="siteAuditMod3Title">
                                    <h3 class="sa-module-title" id="siteAuditMod3Title">③ JSON-LD 结构化数据与页面可见事实一致性</h3>
                                    <div id="siteAuditJsonLdFindings"></div>
                                    <div class="sa-snippet-box" id="siteAuditSnippetWrap" hidden>
                                        <div class="sa-snippet-head">
                                            <div>
                                                <h4>建议部署的 JSON-LD 修复代码片段</h4>
                                                <p class="sa-hint" id="siteAuditSnippetNotice"></p>
                                            </div>
                                            <div class="sa-snippet-actions">
                                                <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditCopyJsonLdButton" type="button">复制代码片段</button>
                                                <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditDownloadJsonLdButton" type="button">下载片段文件</button>
                                            </div>
                                        </div>
                                        <p class="md-status" id="siteAuditCopyJsonLdStatus" role="status" aria-live="polite"></p>
                                        <pre class="sa-codeblock"><code id="siteAuditJsonLdCode"></code></pre>
                                    </div>
                                </section>

                                <section class="sa-module" id="siteAuditLlmsModule" aria-labelledby="siteAuditMod4Title">
                                    <div class="sa-tier-head">
                                        <h3 class="sa-module-title" id="siteAuditMod4Title">④ 可选实验交付：llms.txt 公开页面导航草案</h3>
                                        <span class="md-badge md-badge--neutral">可选信息整理实验交付 · 不计入评分</span>
                                    </div>
                                    <div class="md-note" id="siteAuditLlmsNotice">可选信息整理实验交付：llms.txt 不作为硬性评分项，不宣称可提升排名或收录。系统绝不会自动读取私有知识库内容，仅根据您下方显式确认的公开 URL 生成预览。</div>
                                    <form class="sa-llms-form" id="siteAuditLlmsForm">
                                        <div class="md-field">
                                            <div class="sa-llms-label-row">
                                                <label class="md-field-label" for="siteAuditLlmsEntriesInput">已公开的关键页面列表（每行格式：URL | 标题 | 简述 | 分组）</label>
                                                <button class="md-btn md-btn--ghost md-btn--sm" id="siteAuditFillAuditedUrlButton" type="button">填入本次体检公开页</button>
                                            </div>
                                            <textarea class="md-textarea md-input--mono" id="siteAuditLlmsEntriesInput" rows="3" placeholder="https://example.com/ | 官网首页 | 核心产品与服务概览 | 核心公开页面"></textarea>
                                        </div>
                                        <label class="sa-checkbox-row" for="siteAuditLlmsConfirmPublic">
                                            <input id="siteAuditLlmsConfirmPublic" type="checkbox">
                                            <span>我确认以上链接均为公网可访问的已公开页面，不含内部知识库或私有未公开资料</span>
                                        </label>
                                        <div class="md-formfoot">
                                            <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditGenerateLlmsButton" type="submit">生成 llms.txt 预览</button>
                                            <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditCopyLlmsButton" type="button" hidden>复制 llms.txt</button>
                                            <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditDownloadLlmsButton" type="button" hidden>下载 llms.txt</button>
                                            <p class="md-status" id="siteAuditLlmsMessage" role="status" aria-live="polite"></p>
                                        </div>
                                    </form>
                                    <pre class="sa-codeblock" id="siteAuditLlmsPreviewWrap" hidden><code id="siteAuditLlmsPreviewCode"></code></pre>
                                </section>
                            </div>
                        </div>
                    </section>
                    <section class="md-panel pr-panel" id="projectPeriodicReportSection" aria-labelledby="projectPeriodicReportTitle">
                        <div class="md-panel-head">
                            <div class="pr-head-title">
                                <h2 id="projectPeriodicReportTitle">客户周期战报</h2>
                                <span class="md-badge md-badge--neutral">不可变快照 · 零模型费</span>
                            </div>
                            <button class="md-btn md-btn--secondary md-btn--sm" id="periodicReportReloadButton" type="button">刷新战报</button>
                        </div>
                        <div class="md-panel-body pr-body">
                            <p class="pr-intro">按指定统计周期将本项目已入库的固定问集监测样本、分层回答声量（SOV）、双轨信源榜与真实已公开链接一次性冻结为不可变客户交付快照。全程零模型调用、缺数诚实标「缺数 / 无样本」，重开或重新导出历史战报永不随后续数据漂移。</p>
                            <form class="pr-form" id="periodicReportForm">
                                <div class="pr-form-grid">
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportStartInput">周期开始日期 <span class="req">*</span></label>
                                        <input class="md-input md-input--mono" id="periodicReportStartInput" name="period_start" type="date" required>
                                    </div>
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportEndInput">周期结束日期 <span class="req">*</span></label>
                                        <input class="md-input md-input--mono" id="periodicReportEndInput" name="period_end" type="date" required>
                                    </div>
                                    <div class="md-field pr-field-wide">
                                        <label class="md-field-label" for="periodicReportTitleInput">战报标题（选填）</label>
                                        <input class="md-input" id="periodicReportTitleInput" name="title" type="text" maxlength="200" autocomplete="off" placeholder="留空自动按「品牌 + 周期范围」生成标题">
                                    </div>
                                </div>
                                <div class="pr-form-grid">
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportCohortSelect">固定问集同口径切片（选填）</label>
                                        <select class="md-input" id="periodicReportCohortSelect" name="cohort_key">
                                            <option value="">自动识别本周期唯一同口径切片（无样本标监测缺数）</option>
                                        </select>
                                    </div>
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportBaselineSelect">同口径上期对比战报（选填）</label>
                                        <select class="md-input" id="periodicReportBaselineSelect" name="baseline_report_id">
                                            <option value="">不对比上期（仅展示当期冻结数据）</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="pr-notes-grid">
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportSummaryInput">本期行动总结（选填）</label>
                                        <textarea class="md-textarea" id="periodicReportSummaryInput" name="notes_summary" rows="2" maxlength="5000" placeholder="总结本周期完成的资料完善、内容生产与官网修复动作（不编造因果结论）"></textarea>
                                    </div>
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportNextActionsInput">下期行动计划（选填）</label>
                                        <textarea class="md-textarea" id="periodicReportNextActionsInput" name="notes_next_actions" rows="2" maxlength="5000" placeholder="规划下一周期拟补充的事实材料、待审文章或固定问集复测安排"></textarea>
                                    </div>
                                </div>
                                <details class="pj-more-fields pr-limit-details" id="periodicReportLimitationsDetails">
                                    <summary class="pj-more-summary">
                                        <span class="pj-more-title">局限与外部环境补充说明（选填）</span>
                                        <span class="pj-more-hint">记录行业事件、客户改版窗口或样本局限，随 HTML / JSON 同步冻结导出</span>
                                    </summary>
                                    <div class="pj-more-body pr-limit-body">
                                        <label class="md-field-label" for="periodicReportLimitationsInput">局限补充备注</label>
                                        <textarea class="md-textarea" id="periodicReportLimitationsInput" name="notes_limitations" rows="2" maxlength="5000" placeholder="例如：本周期客户官网处于域名切换期，部分历史页面尚未完成 301 对齐"></textarea>
                                    </div>
                                </details>
                                <div class="md-formfoot">
                                    <button class="md-btn md-btn--primary" id="periodicReportSubmitButton" type="submit">冻结快照并生成战报</button>
                                    <p class="md-status" id="periodicReportMessage" role="status" aria-live="polite"></p>
                                </div>
                            </form>

                            <div class="pr-history-block" id="periodicReportHistoryWrap" hidden>
                                <div class="md-history">
                                    <div class="md-history-head">本项目历史冻结战报</div>
                                    <div id="periodicReportHistoryList"></div>
                                </div>
                            </div>

                            <div class="md-empty md-empty--sm" id="periodicReportEmptyState">
                                <div class="md-empty-title">当前项目还没有客户周期战报快照</div>
                                <p>选择统计起止日期即可一键冻结当前证据快照，支持私密鉴权导出单文件 HTML 战报与 CSV / JSON 明细。</p>
                            </div>

                            <div class="pr-result" id="periodicReportResultWrap" hidden>
                                <div class="pr-result-toolbar">
                                    <div class="pr-result-summary" id="periodicReportSummaryBar"></div>
                                    <div class="pr-result-actions">
                                        <button class="md-btn md-btn--primary md-btn--sm" id="periodicReportExportHtmlButton" type="button">导出 HTML 战报</button>
                                        <button class="md-btn md-btn--secondary md-btn--sm" id="periodicReportExportCsvButton" type="button">导出 CSV 明细</button>
                                        <button class="md-btn md-btn--ghost md-btn--sm" id="periodicReportExportJsonButton" type="button">导出 JSON 快照</button>
                                    </div>
                                </div>
                                <p class="md-status" id="periodicReportExportMessage" role="status" aria-live="polite"></p>

                                <div class="md-note" id="periodicReportDisclaimers"></div>
                                <div class="pr-kpi-grid" id="periodicReportKpiGrid"></div>

                                <section class="pr-module" id="periodicReportComparisonModule" aria-labelledby="periodicReportCompTitle">
                                    <h3 class="pr-module-title" id="periodicReportCompTitle">① 同口径跨期变化守卫</h3>
                                    <div id="periodicReportComparisonBox"></div>
                                </section>

                                <section class="pr-module" id="periodicReportSovModule" aria-labelledby="periodicReportSovTitle">
                                    <h3 class="pr-module-title" id="periodicReportSovTitle">② 分层样本回答声量（SOV · 非市场份额）与高频信源双榜</h3>
                                    <div class="pr-split-grid" id="periodicReportSovWrap"></div>
                                    <div class="pr-split-grid" id="periodicReportCitationsWrap"></div>
                                </section>

                                <section class="pr-module" id="periodicReportWorkModule" aria-labelledby="periodicReportWorkTitle">
                                    <h3 class="pr-module-title" id="periodicReportWorkTitle">③ 本期已完成工作（严格区分真实已公开链接与草稿/未公开）</h3>
                                    <div id="periodicReportWorkWrap"></div>
                                </section>

                                <section class="pr-module" id="periodicReportNotesModule" aria-labelledby="periodicReportNotesTitle">
                                    <h3 class="pr-module-title" id="periodicReportNotesTitle">④ 行动总结、局限说明与下期计划</h3>
                                    <div class="pr-notes-preview" id="periodicReportNotesWrap"></div>
                                </section>
                            </div>
                        </div>
                    </section>
                    <section class="md-panel" aria-labelledby="projectHomeActivityTitle">
                        <div class="md-panel-head"><h2 id="projectHomeActivityTitle">最近动态</h2><a class="md-link" href="#asset">全部报告与文章 →</a></div>
                        <ol class="timeline" id="projectHomeActivity" hidden></ol>
                        <div class="md-empty md-empty--sm" id="projectHomeActivityEmpty"><div class="md-empty-title" id="projectHomeActivityEmptyTitle">正在读取动态…</div></div>
                    </section>
                    </div>
                </section>
            </div>
            <section class="project-settings-page" id="projectSettingsSection" hidden aria-labelledby="projectSettingsTitle">
                <div class="project-directory-heading"><div><h2 id="projectSettingsTitle" tabindex="-1">项目设置</h2><p id="projectSettingsName"></p></div><button class="md-btn md-btn--secondary md-btn--sm" id="projectSettingsBackButton" type="button">返回工作台</button></div>
                <section class="md-panel">
                    <div class="md-panel-head"><h3>项目档案</h3><button class="md-btn md-btn--secondary md-btn--sm" id="editProjectButton" type="button" aria-expanded="false" aria-controls="settingsWrap">编辑</button></div>
                    <div class="md-panel-body">
                            <dl class="dossier" id="pjDossier"></dl>
                            <div class="settings-wrap" id="settingsWrap" hidden>
<form class="pj-formbody settings-form" id="settingsForm">
                                    <div class="md-legend pj-legend">项目与品牌</div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-name">项目名称 <span class="req">*</span></label>
                                        <div class="md-field"><input id="settingsProject-name" class="md-input" name="name" required maxlength="255" placeholder="请输入项目名称"></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-brand_name">品牌名称</label>
                                        <div class="md-field"><input id="settingsProject-brand_name" class="md-input" name="brand_name" maxlength="255" placeholder="请输入要分析的品牌名称"></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-brand_url">官网地址（可选）</label>
                                        <div class="md-field"><input id="settingsProject-brand_url" class="md-input" name="brand_url" type="url" maxlength="500" autocomplete="off" placeholder="没有官网可留空；补真实官网后可重新分析"></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-target_market">目标市场</label>
                                        <div class="md-field"><input id="settingsProject-target_market" class="md-input" name="target_market" maxlength="255" placeholder="请输入目标客户、行业或地区"></div>
                                    </div>
                                    <div class="md-legend pj-legend">给 AI 诊断的输入</div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-product_description">产品说明</label>
                                        <div class="md-field"><textarea id="settingsProject-product_description" class="md-textarea" name="product_description" maxlength="2000" rows="3" placeholder="请说明产品解决的问题、核心功能和服务对象"></textarea></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-target_keywords">目标关键词</label>
                                        <div class="md-field"><textarea id="settingsProject-target_keywords" class="md-textarea" name="target_keywords" rows="3" placeholder="每行一个目标关键词"></textarea></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-competitors">竞品</label>
                                        <div class="md-field"><textarea id="settingsProject-competitors" class="md-textarea" name="competitors" rows="3" placeholder="每行一个竞品名称或网址"></textarea></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-goals">目标</label>
                                        <div class="md-field"><textarea id="settingsProject-goals" class="md-textarea" name="goals" maxlength="2000" rows="2" placeholder="请描述希望通过内容优化改善的业务目标"></textarea></div>
                                    </div>
                                    <div class="md-formfoot pj-formfoot">
                                        <button class="md-btn md-btn--primary md-btn--sm" type="submit">保存设置</button>
                                        <button class="md-btn md-btn--secondary md-btn--sm" id="cancelEditProjectButton" type="button">取消</button>
                                        <p class="md-status" id="settingsMessage"></p>
                                    </div>
                                </form>
                            </div>
                </div></section>
                            {{-- 2026-09-04 拆版式 · 步骤 1：从「诊断与路线」搬过来的「AI 辅助建议」。
                                 落点选这里是因为它写的就是上面这张档案里的「目标关键词」和「竞品」
                                 两栏（两个「填入项目…」按钮走 PATCH /api/v1/projects/{id}）。
                                 ⚠️ 零件全部换成本页的共用件（geo-base.css 的 .md-*）：项目管理页
                                    09-03 已经整页迁过去了，混两套按钮就是老板 09-04 说的
                                    「大的大小的小」。
                                 ⚠️ 标签走 .md-field 的原生竖排（标签在输入上面），不套本页的
                                    .pj-field 横排行：这一列实宽只有 ~314px，130px 的标签列会把
                                    输入框压到 170px，一个网址都看不全。
                                 ⚠️ 所有 id 一个不改 —— geo-entry.js 全部按 id 取元素。 --}}
                <section class="md-panel" id="projectSettingsAiPanel">
                    <div class="md-panel-head"><h3>AI 辅助 · 让 AI 推荐关键词与竞品</h3></div>
                    <div class="md-panel-body">
                            <div class="skill-suggest-section" id="skillSuggestSection">
                                <div class="suggest-forms">
                                    <div>
                                    <h4>推荐关键词</h4>
                                    <form id="suggestKeywordsForm">
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestKeywordDomain">业务领域 / 官网</label>
                                            <input id="suggestKeywordDomain" class="md-input" name="domain" maxlength="500" placeholder="例如：https://example.com 或 SaaS 协作工具">
                                        </div>
                                        <div class="md-formfoot suggest-foot">
                                            <button class="md-btn md-btn--secondary md-btn--sm" type="submit">推荐关键词</button>
                                            <p class="md-status" id="suggestKeywordsMessage"></p>
                                        </div>
                                    </form>
                                    </div>
                                    <div>
                                    <h4>推荐竞品</h4>
                                    <form id="suggestCompetitorsForm">
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestCompetitorBrand">品牌名称</label>
                                            <input id="suggestCompetitorBrand" class="md-input" name="brand_name" maxlength="200" placeholder="例如：示例科技">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestCompetitorUrl">官网（可选）</label>
                                            <input id="suggestCompetitorUrl" class="md-input" name="brand_url" type="url" maxlength="500" placeholder="https://example.com">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestCompetitorDescription">业务描述（可选）</label>
                                            <textarea id="suggestCompetitorDescription" class="md-textarea" name="description" rows="2" maxlength="2000" placeholder="一句话描述业务"></textarea>
                                        </div>
                                        <input type="hidden" name="project_id" value="">
                                        <div class="md-formfoot suggest-foot">
                                            <button class="md-btn md-btn--secondary md-btn--sm" type="submit">推荐竞品</button>
                                            <p class="md-status" id="suggestCompetitorsMessage"></p>
                                        </div>
                                    </form>
                                    </div>
                                </div>
                                {{-- 两个推荐各有自己的结果槽。改前两个函数写的是同一个容器，
                                     先推荐关键词、再推荐竞品，关键词那张卡连同「填入项目关键词」
                                     按钮会被整块抹掉，用户刚拿到的结果就没了。
                                     ⚠️ 外层容器 id 保留：换项目时的整体重置仍然按它来找槽位清空。 --}}
                                <div class="skill-suggest-result" id="skillSuggestResult">
                                    <div id="skillSuggestKeywordsResult"></div>
                                    <div id="skillSuggestCompetitorsResult"></div>
                                </div>
                            </div>
                    </div>
                </section>
                <section class="md-panel" id="projectSettingsDangerPanel"><div class="md-panel-head"><h3>删除项目</h3></div><div class="md-panel-body">
                            <div class="dossier-foot">
                                {{-- 2026-09-21 起：删除 = 进回收站（软删），文章/分析报告原地保留 7 天可恢复，
                                     期满由 geo:projects-purge 才连坐真删；调用流水照旧不删。
                                     客户真正要问的两件事——「文章会不会跟着没」「还有没有后悔药」——
                                     这句话必须同时答上（原版本只说"永久删除不能恢复"，现在不成立了）。 --}}
                                <p>删除后，这个项目会进回收站保留 <b id="deleteProjectRetention">7</b> 天，期内可恢复本地项目、文章、分析报告和自动化任务；已撤回的外站内容需要重新发布。超过保留期后无法恢复，调用流水会保留。</p>
                                <button class="md-btn md-btn--danger md-btn--sm pj-btn-danger" id="deleteProjectButton" type="button" hidden>删除项目</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="openProjectTrash" type="button">查看全局回收站</button>
                            </div>
                </div></section>
            </section>
            </section>
