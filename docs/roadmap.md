# 路线图

维护者确认过的待办，按顺序做。AI 编程助手每次只领最上面一个未完成的事项，一个事项一个 PR；做完在同一个 PR 里把它勾掉。未列在这里的功能不要自行添加。

未交付的事项不作可用承诺。

## 公开推广之前

- [ ] **R1 首个版本 v0.1.0**：补版本号和更新日志；核对 Linux amd64 的安装和主要流程，把 README 里 amd64 的验证状态改成实际结果。版本标签由维护者本人推送，助手不打标签。
  - 已发布 `v0.1.0`（含双架构 Docker 镜像与四平台免 Docker 便携包，原生 `linux-x86_64` 便携全链路已通过）；剩余 Linux amd64 Docker 的完整手工安装及主要业务流程实测，取得结果后更新验证状态并关闭本项。
- [x] **R2 上手说明**：README 增加三分钟上手流程、SEO/GEO 检索结构与界面截图位置说明；新增英文 README（`README.en.md`），内容与中文版一致，不新增承诺。
- [x] **R3 Issue 与 PR 模板**：缺陷、功能建议两个 Issue 模板和一个 PR 模板；PR 模板把“跑过的检查”和“没跑的检查”设为必填。
  - 已新增 `.github/ISSUE_TEMPLATE/{bug_report.yml,feature_request.yml,config.yml}`、`.github/PULL_REQUEST_TEMPLATE.md`、`scripts/checks/pr_body.py`、`.github/workflows/pr-body-check.yml` 及对应纯标准库回归测试 `scripts/checks/test_templates_and_pr_body.py`；本地模板/校验单测、YAML 语法与隐私/C1–C3 检查已通过，GitHub 网页端表单渲染与真实 PR 触发待推仓开 PR 后实测确认。
- [x] **R4 清理停用代码**：README 已说明没有充值和订购功能。核对 `app/Services` 下计费和旧账号对接相关目录是否仍被引用；确认无引用的删除，仍被引用的在 PR 里列出引用位置，不强行删除。
  - 已全量核对 `app/Services/Billing/`（13 个文件：BYOK 模型用量记录与未知调用结果防重发/恢复链）、`app/Services/Account/AccountDeletionService.php`（本地账号注销与 `geo:account-purge` 每日排程）及 `app/Services/Auth/LocalAccounts.php`（本地账号与会话/便携认证），15/15 均存在真实生产代码引用；旧商业计费与旧外部账号绑定已无业务实现残留（`c1`–`c3` 静态扫描 0 命中），全 `app/Services/` 目录 0 个零引用类文件。依本项要求不强行删除，完整引用位置已列于提交与 PR 说明中。

## 功能

- [x] **R5 更换向量模型时保留材料**：更换向量模型后可对已有材料重新向量化，不必先删除再导入。重新向量化期间和失败后，检索不能混用两个模型的向量。
  - 已随 PR #43（`7f43f55`）实现双库（SQLite JSON / PostgreSQL `pgvector`）代际影子表 `knowledge_chunk_embeddings`、令牌绑定确认、原子切换、`paused_unknown` 未知不重发及与 R6 清空纪元联动；双架构自动化测试与 JS 回归已通过，真实外部付费向量 API 与桌面浏览器手工走查待验收。
- [x] **R6 知识库一键清空**：在知识库页面清空当前工作区的全部已入库材料，需要二次确认，只影响当前工作区。
  - 已随 PR #40（`a057fc6`）实现工作区级知识材料清空协调器（`knowledge_purge_epoch` 屏障、HMAC 二次确认令牌与严格锁序），保留空知识库壳、项目、文章、模型 Key 与用量记录；双架构自动化测试与 JS 回归已通过，桌面浏览器手工走查待验收。
- [x] **R7 长文报告质量**：解释型长文未通过长度和研究依据检查的问题。先用测试固定当前失败的检查项，再改生成流程；失败结果仍然保留，不记为可交付。
  - 已随 PR #41（`22a67e3`）统一 4 段科普解释文质量契约、早期止损与真实本地 Python 渲染器端到端回归，未放宽既有长度/证据/门禁断言且失败产物仍完整保留；真实外部付费 LLM 在线生成待验收。
- [x] **R8 检查器豁免边界回归测试**：固定公开地址允许、同一行其他禁用内容仍拒绝、非豁免内容仍拒绝三例；载入 `d96302d^` 时公开地址例失败。linked worktree 的 `.git` 指针和未跟踪的框架生成物不当作源码，已跟踪文件及本地 `.env` 仍检查。
- [x] **R9 发布上传脚本回归测试**：针对 `17c33ea` 的上传步骤，用假 `gh` 在无远端配置的临时仓库验证显式仓库选择、已有版本上传、创建后上传、瞬断后重试和持续失败时最多 4 次后非零退出；至少无仓库上下文与瞬断两例在旧版脚本上失败。测试不得使用真实令牌、发送外部请求或创建真实发行。
  - 已随 `e055a09` 将发布上传步骤抽离为 `scripts/runtime/publish-portable-release.py` 并新增离线回归 `scripts/checks/test_portable_release_publish.py`（使用假 `gh` 与无远端临时仓库，覆盖显式 `--repo`、已有版本先备份后上传、新建后上传、首次瞬断重试及持续失败 4 次后报错退出，无真实令牌与网络请求）；本轮静态核对代码与断言，宿主机 Python 3.9.6 未重跑该 Python 3.11+ 单测，留待 CI Python 3.12 执行。

- [x] **R10 复制链接缺失浏览器接口时不得误报成功**：`e666261` 新增、`9042903` 保留的 URL 导入详情复制处理，在 `navigator.clipboard` 不存在时仍提示“已复制”。先用真实处理器固定接口缺失、`writeText` 拒绝及成功三种情况；缺失或拒绝时提供手动复制提示，只有确实完成复制才提示成功。接口缺失用例必须在当前旧实现上因误报成功而失败；不改动源站直达、详情查看及协议过滤边界。
  - 已随 `156ebaf`（PR #35）在 `public/geo-entry-url-import-detail.js` 校验 `typeof clipboard?.writeText === "function"` 并在 `tests/js/url-import-link-summary.test.mjs` 固定接口缺失、方法缺失/不可调用、`writeText` 拒绝、异步成功及成功后失败回退用例；本轮实跑 `node tests/js/url-import-link-summary.test.mjs` 6/6 通过，并在内存还原旧 `navigator.clipboard?.writeText` 确认缺失接口会误报“已复制”；真实桌面浏览器手工点击未跑。
- [x] **R11 固定分页测试的时间基准**：`tests/Feature/KnowledgePaginationContractTest.php:129` 的 `document()` 仍在循环中调用 `now()->subSeconds($index)`，存在与 `AiVisibilitySourceOverviewTest`（`9ca09ec` 修复前）相同的跨整秒时钟排序抖动隐患。在 `setUp()` 锚定固定 `CarbonImmutable` 时间基准，保留全部既有分页、跨项目与跨租户边界断言。
- [x] **GEO-05 品牌事实卡与幻觉确定性核查（一期）**：新增项目级品牌事实卡（主语/谓语/值/数值单位/别名/常见误述、自报与第三方证据分层、有效期与人工审批、公开脱敏导出）、零额外模型费用的确定性规则幻觉核查（官网域名、数字单位、资质与禁用误述；未提及=未覆盖、证据不足=待核实、疑似错误由人工最终确认）、与 R5 向量重建/R6 工作区清空联动，以及项目主页独立工作区面板与回归测试；本地 JS 回归与隐私/C1–C3 静态检查已通过，PHP 双库自动化（SQLite + PostgreSQL）留待 CI 实跑，真实桌面浏览器手工走查与真实外部监测样本现场复核待验收。

## TASK-002 便携部署（本地开发顺序）

维护者授权以下分项按列出顺序开发；保留 Docker 部署、开发流程和现有功能。完成代码及自动化不等于各平台已经实测，也不替代 R1 的 Linux amd64 安装验收。

- [x] **P4 SQLite**：实例独立配置；1024 维检索覆盖全部合格切片并拒绝坏向量；并发记账可恢复锁冲突，模型调用未知结果不得自动重发。
- [x] **P5 渲染与材料入库**：Python/技能/字体路径配置化，随包内置 Python 3.12.16 与开源字体；11 个实际渲染入口在 macOS arm64、原生 Windows x64 与双架构 Linux 通过（无宿主机 Python）；缺可选 PDF 引擎或 Poppler 明确降级与提示。
- [x] **P2/P3 安装与托管**：跨平台本地安装入口（`install-local.sh` / `install-local.ps1` 与固定摘要引导脚本）；macOS/Linux/Windows Web、独立 PHP CLI 队列和调度器托管；一致快照备份恢复、改密、升级；在 macOS arm64 实机与原生 Windows x64 CI 通过独立冷实例隔离、404 护栏、超时接替、热停排水及分钟心跳。
- [x] **P6 模型接入**：保留双模型及第三方直连；本机 Magpie 探测默认拒绝、显式授权且按实际工作区合并配置；macOS arm64 便携版真实浏览器已核对 `#aikeys` 双入口。
- [ ] **P1/P7 发布验收**：已完成无 Mercure/Vulcain Web 运行时自建（macOS arm64、Linux aarch64/x86_64、Windows x64，Brotli 升至 1.2.1）、14 项 C 依赖 CVE 核对、随包 Python/字体审计及发布工作流（`.github/workflows/release.yml`）全绿发行 `v0.1.0`（四平台原生冷安装验收含 `linux-x86_64` 均已通过）；Intel Mac (`macos-x64`) 不纳入首批范围；剩余 Windows 本机桌面浏览器手工复核。

## 等待维护者实测

- [ ] **v0.2.0 核心 GEO 交付能力与安全加固（v0.2.0 已发布，剩余桌面与真实 API 实测见下）**：汇合安全与隔离缺陷修复（PR #35）、历史 CMS/主题包/线索表单/旧 `/workbench` 退场与 Apache-2.0 基线冻结声明（PR #36–#39）、R6 知识库一键清空（PR #40）、R7 科普长文质量契约与早止损（PR #41）、GEO-07 固定问集/意图分层/可比采样与分母导出（PR #42）、R5 更换向量模型代际影子重建与原子切换（PR #43）、GEO-02 竞品声量 SOV 与双列信源挖掘（PR #45）、GEO-04 轻量客户官网 GEO 只读技术体检（PR #46）、Dockerfile `lxml==6.1.3` 锁定（PR #47）、GEO-06 不可变客户周期战报 HTML/CSV/JSON 导出（PR #48）、GEO-01 多引擎 BYOK 联网监测（豆包 + 阿里云百炼 + OpenAI Responses `web_search`，PR #49）及 R11 知识库分页测试时钟基准修复（PR #50）。构建源 `bf0fa771ceb5eccfe365765e84570995848862e1`，清单 SHA-256 `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`；[发行流 #46419550958](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958) 的 12 项任务全部通过（含双架构测试/审计、四平台便携打包、双架构镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.2.0`。但真实桌面浏览器手工点击与窄屏走查、特定智能体产品现场交付、真实付费多引擎/向量/LLM API 在线调用、真实客户站点在线抓取验收均**尚未执行**；不因正式发布或自动化 CI 通过而勾选本项，待维护者完成现场实测后关闭。

- [ ] **macOS / Windows / Linux 跨版本同入口无感升级与智能体后台保活（v0.1.3 已发布，剩余桌面实测见下）**：针对用户从旧版重跑安装入口报“实例已有其他程序版本”及智能体工具退出后后台服务被宿主回收/管道阻塞问题，已在全平台便携安装器与 `yanji.php` 实现合法已有实例自动备份+迁移升级与失败回滚、同版本在线重跑免重下大包秒开、macOS/Linux 双 `fork` 抗 `SIGHUP` + 关闭继承管道 FD、Windows `CREATE_BREAKAWAY_FROM_JOB` + WMI `Win32_Process` 三级脱离宿主 Job Object，并在 `AGENTS.md` / `README` 补充用户仅发仓库链接时的极简智能体安装指引。构建源 `a9d84db7ca30c3201bc9dd872d9b70f551972866`，清单 SHA-256 `eddbb3fc6961ae6660b92e326ad303bbe769c5a8f5afa3fb8bf2816c3d0e5fc5`；[发行流 #45850087833](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833) 的 12 项任务全部通过（含 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.1.3`。不因正式发布或自动化 CI 通过而勾选本项，待真实 macOS / Windows 桌面与智能体环境复测确认后关闭。

- [ ] **Windows 与通用智能体开箱即用修复（v0.1.2 已发布，剩余桌面实测见下）**：针对真实 Windows 用户经智能体安装反馈的中文 PowerShell 5.1（GBK）无 BOM 解析失败、本地代理 `.NET` 下载卡住、沙箱快捷方式创建失败及一次性启动票据被顶替/失效无法进入工作台问题，已将便携本机单人模式升级为 `127.0.0.1` 同源直连免票据进入（保留仅回环监听、`Origin`/`Host`/`Sec-Fetch-Site` 防跨站、外部反代拒绝与 `proxy_detected` 指引、Cookie+Token 鉴权及账号模式），将 `get-yanji.ps1` 改为纯 7-bit ASCII + `System32\curl.exe` 优先下载，加固 OneDrive/无桌面外壳快捷方式回退，并在仓库根目录新增 `install.ps1` / `install.cmd` / `install.sh` 一键入口。构建源 `20d57bc17f541a3064a7c61b9b65d453a939c9cc`，清单 SHA-256 `a2e8d887efea5ad8e89c367613364b2039c34a51ce5dec720f59db8fd48984b9`；[发行流 #45768018488](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488) 的 12 项任务全部通过（含 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.1.2`。不因正式发布或自动化 CI 通过而勾选本项，待真实 Windows 桌面及智能体环境复测确认后关闭。

- [ ] **通用智能体安装与本机打开入口（v0.1.1 已同版本重发，剩余实测见下）**：普通使用者和智能体共用仓库标准在线入口或先下载正式文件后本地安装。本轮构建源 `6f797567dd18833412f1a6e0ff4c139129106949`；[发行流 #45737825566](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566) 的 12 项任务全部成功，包括 macOS/Windows 各 fresh 与 interrupted 两项公开标准命令验收，核对默认路径/端口、本次构建、只读交付状态与受保护会话/API。保留初始化/服务/入口/浏览器确认的区分、既有账号、私有授权和工作区隔离。真实 Windows/macOS 双击、特定智能体产品的系统浏览器交付、不同浏览器/内置预览、无 GUI、多实例和升级恢复的人工使用体验仍未跑；不因正式发布或原生 CI 通过而勾选本项，不以智能体品牌列已支持名单。

- **2026-11-25 v0.1.1 安装修复重发（历史）**：10 项发行任务全部成功，覆盖双架构测试/审计、四平台便携构建、Docker 镜像发布、资产发布和两场 Mac 公开入口验收（[该次修复重发流 #45594562303](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303)）。旧版安装在账号提示前中断、尚未生成实例密钥且默认数据库为空时，安装器会检查原配置与初始化/绑定状态，符合条件后接续本机免账号初始化；已有账号和数据保留。 该次 Mac 标准公开入口分别验收：fresh 全新安装：通过；使用公开标准 `curl ... | sh`、默认目录和 8000 端口，服务就绪，已核对免账号 Cookie、工作区受保护 API 及拒绝匿名/无绑定令牌（[任务日志](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303/job/139153283994)）；interrupted 中断安装：通过；使用公开标准 `curl ... | sh`、默认目录和 8000 端口，服务就绪，已核对免账号 Cookie、工作区受保护 API 及拒绝匿名/无绑定令牌（[任务日志](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303/job/139153284005)）。入口证据仅含默认目录和端口、标准命令、工作台 Cookie 与受保护 API；不扩大为完整 GUI 或 Magpie 真实推理验收。 v0.1.1 首次发行的八项任务成功和本地包验收属于历史记录，没有覆盖当时读者经生成引导脚本走 HTTPS 下载的入口，不能当作该入口成功证据。

- [ ] **本机便携单人模式与网页连接 Magpie（v0.1.1 已发布，剩余实测见下）**：新建便携实例无需填写邮箱、设置密码或手动登录，由本机启动器授权打开工作台；保留仅本机访问、正常会话鉴权和独立工作区，已有账号实例保持原登录。Docker 自部署继续保留，由使用者自行管理，不提供收费或中心化服务。
  - 维护者已在 Apple Silicon Mac 候选包上确认安装、更新、免登录工作台，以及网页检测本机 Magpie 服务和读取模型目录。设置页已移除内部权限代码。
  - 当前来源截图仍为第三方直连；本轮 Magpie 模型激活与真实推理未跑，不能把服务身份和模型目录作为账号及推理验收通过证据。
  - `v0.1.1` 首次发行历史 CI 证据：8 个任务全部通过：双架构完整测试与审计、四平台组包和原生验收、双架构镜像及 17 项发行资产上传（[发行流 #45572085735](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45572085735)）。Linux amd64 Docker 完整手工流程、Windows 桌面浏览器仍待验收；R1 与 P1/P7 保持未勾选。服务与目录检查不替代模型激活和真实推理验收。
- [ ] **全站配色收敛（素白与深松）、首次上手引导与分析/导入可读性优化（v0.1.3 已发布，待本机桌面实测验收）**：独立收口为素白底面 + 单一中性墨阶 + 深松绿主色，同步更新品牌 SVG 与顶栏 `GEO` 标识；优化本机启动页 3 步流程预览、模型配置页分段直连/Magpie 与可选能力折叠、首次建项目 3 步指引、Day-1 首个技能启动卡、大屏居中适配、报告阅读页字阶与折叠区排版，并补充 URL 导入可读短链直达源站与 Tremor 风格分析概览。已随 `v0.1.3`（[#45850087833](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833)）正式打包发布；自动化检查与静态预览浏览器核对不替代真实桌面使用体验验收。

以下事项需要真实账号验收，助手不主动领取：微博文章草稿（含图片转存）、WordPress 与 HTTP 接收端的真实远端发布、微信公众号草稿、视觉模型识别扫描件。
