# 版本变化

## v0.2.0（2026-11-30，已发布）— 多引擎 AI 可见性监测、同口径 SOV/信源挖掘、客户周期战报、官网技术体检与知识库代际重建

已通过 [GitHub Release v0.2.0](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.2.0) 正式发布，对应构建源 `bf0fa771ceb5eccfe365765e84570995848862e1`，统一 `SHA256SUMS` 摘要为 `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`；`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **多引擎 AI 可见性监测一期（BYOK，GEO-01 · PR #49）**：抽象官方联网搜索适配器契约，在保留并兼容既有火山方舟/豆包（`volces`）槽位的基础上，新增**阿里云百炼/通义（`dashscope`）**与 **OpenAI（`openai`）** 官方 Responses `web_search` 适配器；新增多监测连接表与脱敏管理界面，支持多引擎勾选、事务锁每日调用硬上限（含 `reconciliation_required` 未知尝试）、连接变更/停用后排队任务 0 外发终止、独立 `GET /responses/{id}` 未知回执恢复及同问题并排对比视图（明确标注“供应商联网 API 采样，无跨引擎综合评分”）。全部适配器经 `SafeOutboundHttpClient` 与分供应商 HTTPS 主机白名单强隔离并纳入 `OutboundEntryPointGuardTest` 守护。
- **固定问集、意图分层与可比采样（GEO-07 · PR #42）**：新增不可变问集版本与研究/对比/购买、品牌词/非品牌词分层管理，按 `(question_set_version_id, config_version)` 严格切分同口径分母概览，单列失败、待核对与缺失率，支持发起前预算确认与 CSV/JSON 分母导出（含防公式注入转义）。
- **竞品声量（SOV）与高频信源挖掘（GEO-02 · PR #45）**：基于本项目已入库回答与来源做零额外模型费的确定性统计；支持人工确认品牌/竞品别名与官方独立域名，严格区分「检索参考（`retrieval_sources`）」与「可对齐正文引用（`answer_citations`）」，零样本标“无样本”不伪装 `0%` 市占率，附可回溯原文证据与机会清单。
- **一键客户周期战报（GEO-06 · PR #48）**：在项目工作台新增不可变周期战报快照（模型层 `updating()` 禁止原地篡改），确定性聚合当期同口径监测指标、已完成技能、官网体检与真实已公开链接（草稿单列绝不冒充已发布），支持同口径跨期对比守卫与私有鉴权单文件 HTML（严格 CSP `script-src 'none'` 与全量转义）/ 防公式注入 CSV / JSON 导出（0 次额外模型调用）。
- **轻量客户官网 GEO 技术体检（GEO-04 · PR #46）**：基于 `SafeOutboundHttpClient` 与只读抓取能力，提供单 URL 及同源 `robots.txt` / `sitemap` 确定性诊断，按 RFC 9309 最长路径区分搜索检索爬虫与模型训练爬虫规则、核验 `noindex`/canonical 与 JSON-LD 页面可见事实一致性，支持导出修复代码片段、Markdown/JSON 诊断及可选实验交付 `llms.txt` 草案（不建站、不自动改客户官网、零模型费）。
- **知识库代际影子重建与一键清空（R5 · PR #43 / R6 · PR #40）**：更换 1024 维向量模型时可保留全部已有材料并启动后台代际影子重建（支持 SQLite JSON 与 PostgreSQL `pgvector`），切换完成前继续使用原模型与原代际检索、未知结果暂停不重发、全部就绪后原子切换；新增带 `knowledge_purge_epoch` 屏障与 HMAC 二次确认的工作区级知识材料一键清空（仅清空当前工作区材料，保留项目、文章、模型 Key 与用量记录）。
- **科普解释长文质量契约与早止损（R7 · PR #41）**：统一 4 段结构化生成契约与早期质量止损，补充真实本地 Python 渲染器端到端回归，未放宽既有长度/研究依据门禁，失败产物仍保留供复核。
- **安全边界修复、退场清理与构建稳定性（PR #35–#39、#47、#50）**：修复跨工作区运营接口、机器令牌缓存、监测配置快照、上传幂等与项目来源统计等缺陷；移除历史 CMS/主题包/公开线索表单/旧 `/workbench` 外壳并同步 `NOTICE` 与 `licenses/ported-files.json`；锁定 Dockerfile `lxml==6.1.3` 修复 Alpine Python 3.14 源码回退构建失败；锚定 `KnowledgePaginationContractTest` 时钟基准消除跨整秒分页抖动（R11）。

**本轮与正式发行 CI 已跑：** 上述全部 PR（#35–#51）合并前均通过 GitHub Actions 双架构 `Tests`（Linux amd64/arm64 SQLite + PostgreSQL 全量 PHPUnit 与 `npm run test:js`）及 3/3 `Portable Runtime Verification`；正式 [发行流 #46419550958](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958) 的 12 项任务全部通过：双架构完整测试与依赖审计（SQLite 与 PostgreSQL/Redis 隔离套件）、四平台原生组包和冷安装验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610481)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610432)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610451)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610514)）；线上发布的 `SHA256SUMS` 摘要（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`、`get-yanji.sh`、`install-local.sh`、`install-local.ps1` 及 `v0.1.3` 历史资产保留状态已独立下载核对通过；本收尾 PR 另行运行全部 `scripts/checks` Python 守门单测、便携素材单测、`npm run test:js`、隐私及 C1–C3 扫描、`composer audit --locked`、`npm audit --package-lock-only` 与 `git diff --check`。

**未跑 / 待验收：** 真实桌面浏览器手工点击、焦点流转与窄屏视觉走查；特定智能体产品现场交付；火山方舟 / 阿里云百炼 / OpenAI 真实付费联网搜索 API、真实外部向量模型重建与付费 LLM 长文在线调用；客户真实公网官网在线抓取验收；以及历史待验收的 Linux amd64 Docker 完整手工业务流程与未验收第三方发布渠道。

## v0.1.3（2026-11-27，已发布）— 跨平台同入口无感升级、智能体后台保活与工作台视觉/引导升级

已通过 [GitHub Release v0.1.3](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.1.3) 正式发布，对应构建源 `a9d84db7ca30c3201bc9dd872d9b70f551972866`，统一 `SHA256SUMS` 摘要为 `eddbb3fc6961ae6660b92e326ad303bbe769c5a8f5afa3fb8bf2816c3d0e5fc5`；`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **根治跨版本重跑安装命令报“覆盖拒绝”问题（macOS / Windows / Linux 全平台）**：普通用户或智能体在已有旧版实例的电脑上运行标准一行安装命令、仓库根 `install.cmd` / `install.ps1` / `install.sh` 或本地 `install-local.sh` / `install-local.ps1` 时，自动检测已初始化的合法言及实例并转入 `Upgrade::run()` 完整安全升级流程（停写自动备份 `.yanji-recovery-*/instance.zip`、切换新版本、执行数据库迁移并校验就绪、异常自动回滚至原版本与原数据），不再报错要求手工拼接 `yanji upgrade --manifest ...`；同版本重跑在线命令亦跳过重复下载大包直接启动。非言及目录、损坏缺库实例及显式冲突参数继续严格拒绝。
- **根治 macOS / Linux 与 Windows 智能体命令退出后后台服务被回收或挂起问题**：
  - **macOS / Linux**：`Supervisor::start()` 改为标准双 `fork` + `setsid` + `SIGHUP` 忽略，使后台托管器立即脱离调用方进程树归属系统初始化进程（macOS `launchd` / Linux `init`），并在 `exec` 前关闭全部继承自智能体宿主的非标准管道文件描述符（`FD >= 3`），防止智能体工具等待管道 EOF 卡死超时或关闭终端时连带终止服务（保留内部 `services.lock` 共享租约继承）。
  - **Windows**：`Platform::spawnDetachedWindows()` 升级为三级脱离策略（优先 `CreateProcessW` `CREATE_BREAKAWAY_FROM_JOB`，若智能体沙箱 Job Object 禁止 breakaway 则通过 WMI `Win32_Process.Create` 在宿主 `KILL_ON_JOB_CLOSE` 作业对象外以当前用户身份拉起无窗口后台托管器，受限环境回退标准 `CreateProcessW`），解决智能体单步命令结束后后台服务变回 `stopped` 的问题。
- **补充极简智能体路由指引**：在 `AGENTS.md` 顶部与 `README.md` 明确区分“协助用户安装/更新”与“二次开发”，用户仅发送仓库链接与“帮我安装”时，智能体可直接走免 Docker 标准入口完成首次安装或跨版本升级。
- **全站素白与深松视觉收敛、首次上手 3 步引导与模型分段配置**：全站设计令牌统一收口为素白底面 + 单一中性墨阶 + 深松绿主色，同步更新品牌 SVG 与顶栏 `GEO` 标识；优化 `/local-start` 本机启动恢复页 3 步流程预览与命令一键复制；重构 `#aikeys` 模型配置页，突出必填文本模型的供应商直连 / 本机 Magpie 分段切换（保留双侧未保存草稿）并将 1024 维向量、视觉与豆包监测归入可折叠摘要卡；新增首次建项目 3 步引导、Day-1 首个技能启动卡、32 寸宽屏居中布局与报告阅读页字阶抽屉排版。
- **URL 导入可读短链直达源站与分析概览改版**：知识库 URL 导入列表展示可读域名与首末路径摘要，点击安全直达原始网页；分析概览升级为 Tremor 风格 KPI 指标卡、双序列 AreaChart（区分主趋势与虚线基线）、Donut + CategoryBar 占比条与 BarList 排行。
- **Symfony 安全更新**：升级 `symfony/http-foundation`、`symfony/http-kernel`、`symfony/mailer` 与 `symfony/routing` 至 `v8.1.12` 并同步第三方许可声明，`composer audit --locked` 零已知漏洞。

**本轮与正式发行 CI 已跑：** 新增 `PortableCrossVersionUpgradeTest` 与便携单元测试、136 项 `scripts/checks` Python 检查、全量前端 `npm run test:js`、`composer audit --locked`、`npm audit --package-lock-only`、隐私及 C1–C3 检查、`git diff --check`。正式 [发行流 #45850087833](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833) 的 12 项任务全部通过：双架构完整测试与依赖审计（SQLite 与 PostgreSQL/Redis 隔离套件）、四平台原生组包和冷安装验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034075059)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034074992)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034075043)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034074933)）；线上发布的 `SHA256SUMS` 摘要（14 项条目）与纯 7-bit ASCII `get-yanji.ps1`（5753 字节）、`get-yanji.sh`（1317 字节）及 `v0.1.2` 历史清单保留状态已另行下载核对通过。

**未跑 / 待验收：** 真实 Windows / macOS 桌面环境与特定智能体产品现场复测、四平台完整 GUI 人工点击验收、Linux amd64 Docker 完整手工业务流程、网页连接后的 Magpie 模型激活与真实推理、真实外部账号发布仍待实测。

## v0.1.2（2026-11-26，已发布）— 本机 `127.0.0.1` 零门槛直进与 Windows / 智能体开箱即用修复

已通过 [GitHub Release v0.1.2](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.1.2) 正式发布，对应构建源 `20d57bc17f541a3064a7c61b9b65d453a939c9cc`，统一 `SHA256SUMS` 摘要为 `a2e8d887efea5ad8e89c367613364b2039c34a51ce5dec720f59db8fd48984b9`；`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **本机单人模式直接打开本地地址即进工作台**：便携单人实例（仅监听 `127.0.0.1`）不再要求必须持有未消费的一次性启动票据才能进入；直接在本机任意浏览器访问 `http://127.0.0.1:<端口>`，或遇到旧启动票据被后续 `open` 顶替/消费时，前端与后端均自动建立或复用唯一本机工作区会话。完整保留仅回环监听、`Origin` / `Host` / `Sec-Fetch-Site` 同源防跨站校验、拒绝外部反代转发、Cookie+Token 绑定及 Docker/账号模式登录。
- **本机代理误转发明确排障指引**：当本机代理软件或浏览器插件转发 `127.0.0.1` 并注入 `Forwarded` / `X-Forwarded-*` / `X-Real-Ip` 头时，服务端继续严格拒绝（403）并返回 `proxy_detected` 错误码，页面直接提示将 `127.0.0.1` 设为直连/绕过本地地址，不再误报“授权链接已过期或已使用”。
- **修复中文 Windows PowerShell 5.1（GBK）引导解析与代理下载**：`make-release-bootstrap.py` 生成的 `get-yanji.ps1` 改为纯 7-bit ASCII 源码配合 `\uXXXX` 运行时解码，彻底消除无 BOM 脚本在中文 GBK（CP936）及 `irm | iex` 单字节编码下的引号吞噬解析报错；`get-yanji.ps1`、`scripts/install-local.ps1` 与新增根脚本均优先调用系统内置 `System32\curl.exe`（强制 `=https`）并在 `.NET` 回退路径自动接入 `HTTPS_PROXY` 环境变量及系统代理。
- **加固 Windows 快捷方式注册与新增仓库根目录一键入口**：`DesktopEntry` 在无交互桌面外壳（`Shell.Application` 不可用）时自动回退至进程内 `IPersistFile::Load` 核验快捷方式，并在 OneDrive 桌面等不支持 NTFS 硬链接的目录回退至不覆盖已有文件的 `[IO.File]::Move`。仓库根目录新增 `install.ps1`、`install.cmd` 与 `install.sh`（读取 `portable/release-pin.json` 固定摘要，已安装同版本时免重复下载直接启动并打开工作台），方便克隆仓库的普通用户与通用智能体开箱执行。

**本轮与正式发行 CI 已跑：** 本地全量 PHPUnit 共运行 1833 项（1832 项通过、1 项因平台条件跳过，共 13777 项断言，并将新增回归置于旧代码上确认失败）、全量前端 `npm run test:js` 与 `npm run build`、135 项 `scripts/checks` Python 检查（含新增 GBK/CP1252 引号回退对照、纯 ASCII 断言、`curl.exe` HTTPS 参数与根安装器复用/防篡改测试）、隐私及 C1–C3 检查、`git diff --check`。正式 [发行流 #45768018488](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488) 的 12 项任务全部通过：双架构完整测试与依赖审计、四平台原生组包和验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468654)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468642)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468597)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468596)）；线上发布的 `SHA256SUMS` 摘要与纯 7-bit ASCII `get-yanji.ps1`（5753 字节）另行下载核对通过。

**未跑 / 待验收：** 真实 Windows 中文桌面环境（含代理与智能体代理安装）手工点击复核、四平台完整 GUI 人工验收、Linux amd64 Docker 完整手工业务流程、网页连接后的 Magpie 模型激活与真实推理、真实外部账号发布仍待实测。

## v0.1.1 通用智能体安装与本机打开（同版本修复重发，已发布）

版本号保持 `0.1.1`，已通过仓库标准安装入口同版本修复重发，正式资产与标签对应构建源 `6f797567dd18833412f1a6e0ff4c139129106949`。本轮清单 SHA-256 为 `85a34baa058f0957c74915962c40db4f72d2fd28fd76d14a072e7d4e5294ddda`；下方 2026-11-25 历史修复的 `6896e919` / `51e9…` 记录仅用于历史对照，不是当前安装摘要。普通使用者和智能体共用标准在线入口，也可先下载同一正式发行的安装文件再本地安装。

- 本机单人实例生成绑定当前实例的固定双击入口，Windows 提供桌面和开始菜单快捷方式，macOS 提供双击文件，Linux 提供应用入口；继续由原本机启动器启动服务并完成访问授权，不在快捷方式保存凭据。
- 增加只读 `onboarding` 交付状态和显式 `entry` 修复命令，供任意具备本机执行能力的智能体使用。严格区分初始化、服务健康、入口状态与待人类浏览器确认，不将裸地址、HTTP 200 或启动器退出成功视为使用验收完成。
- 本机授权页区分未授权、失效链接与连接异常，提供只复用当前 Cookie 的重新检查；保留一次性授权不重试、固定跳转和迟到响应保护，普通指引使用本机入口，命令仅留在高级排障。
- 随包提供单一通用智能体安装协议，按执行和观察能力交付，保留服务器账号模式，不按智能体品牌开例外或搬运私有启动授权。

**实现阶段已跑：** 本地默认完整 JS 测试与前端构建通过；入口、只读交付及既有相关 PHP 测试共 110 项全部通过，829 项断言、0 跳过（启用 `--fail-on-skipped`）。本机原生入口用例实际执行临时假启动器，验证成功与故意失败，不启动用户服务或浏览器；Windows 原生检查复现了复杂目标路径被拒绝及长参数写入被截为 1023 字符，现改为固定系统程序和受校验的本机脚本，使快捷方式参数保持较短，并通过原生 Unicode Shell 接口创建和保存入口；参数与脚本都完整、严格比对，长度按 UTF-16 代码单元计算。旧实现的对应回归失败；新实现已通过下述 Windows 原生 CI。33 项相关授权/安装/租户路由 Feature 测试（1551 断言）、49 项脚本/源码检查、旧 CLI 与缺少启动器检查的回归对照通过；页面旧代码及移除迟到响应守卫的对照失败，锁定修复行为。过期票据测试固定时钟，保留精确 120 秒断言；受控跨秒对照中旧测试失败、新测试通过。

**原生 CI 已跑：** Windows [原生验收流 #45665229256](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45665229256/job/139385482871) 的构建、完整冷安装与恢复、源码及打包后入口夹具均通过。两轮入口夹具各实际执行 2 项入口文件用例与 4 项桌面/开始菜单快捷方式用例，覆盖中文父目录与文件名、首次/重复注册、描述检查、成功与故意失败、中文/英文错误提示、完整参数与私有脚本的当前实例绑定；不调用用户服务或浏览器。完整冷安装另行验证只读 schema 1 交付状态、不含凭据、恢复后入口绑定新实例，并继续要求浏览器确认。

**正式发行与公开入口已跑：** 本轮 [发行流 #45737825566](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566) 的 12 项任务全部通过，覆盖双架构测试/审计、四平台原生组包验收、双架构镜像、正式资产发布，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649102537)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649099554)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649101890)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649100868)）。构建源为 `6f797567dd18833412f1a6e0ff4c139129106949`。公开入口使用默认目录和 8000 端口，核对本次构建、只读交付状态、免账号 Cookie、工作区受保护 API，以及拒绝匿名和无 Cookie 绑定的令牌；不扩大为真实 GUI、特定智能体产品或模型推理验收。 正式 17 项资产、14 项清单条目、5 个小资产的实际下载字节、固定引导脚本 URL/摘要及双架构镜像另行核对；`v0.1.0` 资产按本轮发布前后对照保持不变。

**验收复跑记录：** 本轮首场 Mac 中断接续任务只输出 `unexpected_acceptance_failure`，未保留具体失败阶段，不能确认其原因；保持正式资产和原有断言重跑后，四场公开标准命令均通过。另以受控时钟回归复现了自动浏览器消费授权与只读快照的竞争，验收脚本增加只读稳定等待及脱敏阶段代码。[第一次独立复验](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45742865421) 的 Windows 接续场景在首次授权读取阶段失败，仅记录文件不可读取，未确认具体原因。验收读取随后增加与 PHP 同构的原生共享锁及固定错误分型；[补强后的独立复验](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45744612636) 对同一批正式资产再跑 Mac/Windows 全新与接续四场，均已通过，全部原有只读、Cookie/API 与拒绝断言保留。131 项脚本回归通过，旧读取逻辑在新增独占写锁对照中失败；这些验收改动未重新打包正式资产，也不作为真实 GUI 结论。

**未跑 / 待验收：** 真实 Windows/macOS 图形桌面双击、特定智能体产品的实际系统浏览器交付、无快捷方式与失败恢复的人类使用体验、Linux 图形桌面、真实模型/Magpie 推理和真实外部内容发布仍未跑。自动化安装与会话/API 验收不替代这些项目；历史结果不作为本轮 GUI 结果。

## v0.1.1 安装修复重发（2026-11-25）

版本号保持 `v0.1.1`，已重建并替换正式安装文件、统一清单及对应引导脚本，下载地址不变。新清单 SHA-256 为 `51e92778fce0c1c2caae9cdf72c650b055623e8c57f1897dddc34ded18b8230a`，标签与发行文件对应构建源 `6896e919`；首次发行的旧摘要不再适用于重发文件。

- 修复 Unix 安装器下载提示中的 Unicode Shell 变量边界，使用 `${name}` 明确变量名，避免 macOS 系统 Shell 在 UTF-8 locale 下于包下载前退出。
- 旧安装若仅留下空密钥配置与空数据库、没有初始化或工作区绑定，重新执行普通安装命令即可接续本机免登录初始化；已有密钥、数据、绑定或显式账号模式不自动切换。
- 补充脚本直调与真实生成的 bootstrap 假 HTTPS 回归，覆盖旧本地包验收漏掉的远程下载分支；保留清单、安装脚本、归档与包内文件的完整校验。
- 正式资产上传后，在独立的全新 macOS 构建机器上验证公开的一行安装入口，分别覆盖全新安装与旧版空配置中断后的重试，并检查服务就绪和工作区会话/API 访问。两种场景均已通过实际公开下载、默认目录与端口安装、服务就绪及免登录工作区 Cookie/API 验收；未使用额外安装参数。

**本轮已跑：** 49 项脚本/源码检查、44 项恢复单元测试（253 断言）与 22 项原运行时测试（104 断言）通过；旧代码在 7 个恢复正例中要求交互，收紧前的判断在 9 个数据库边界用例中失败。Unix 下载旧版/修复版对照与损坏材料拒绝检查通过。正式重发 [发行流 #45594562303](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45594562303) 的 10 个任务全部成功：两架构分别通过 1784 项完整 PHP 测试（13304 断言）及 353 项 PostgreSQL/Redis 相关测试（2524 断言）、JS 与依赖审计、四平台组包和原生验收、双架构镜像、17 项资产上传，以及两项 Mac 公开标准命令验收（全新安装与旧版中断重试）。公开 17 项资产摘要、5 个小文件实际下载字节及双架构镜像索引另行核对通过。

**未跑 / 待验收：** 四平台完整 GUI 人工点击、Windows 桌面浏览器、Linux amd64 Docker 完整手工业务流程及网页 Magpie 激活和真实推理；两项公开入口自动化不替代这些验收。

## v0.1.1 首次发行记录（2026-11-25）— 本机免登录与网页连接 Magpie

**补充安装边界：** v0.1.1 的八项发布任务与本地包验收通过是历史事实，但未覆盖生成引导脚本经 HTTPS 下载平台包的读者入口；不能据此称该入口已验收。

`v0.1.1` 已通过 [GitHub Release v0.1.1](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.1.1) 首次发布；首次发行的旧清单摘要为 `543a9e4227b9a0ecb7534ec50568e15e7f066e6dfa9f2e3a73131118431f23a3`，不能用于本次修复后的文件。首次发行 CI 证据：8 个任务全部通过：双架构完整测试与审计、四平台组包和原生验收、双架构镜像及 17 项发行资产上传（[发行流 #45572085735](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45572085735)）。`v0.1.0` 的历史资产和摘要保持不变。

- 全新便携实例默认无需填写邮箱、设置密码或手动登录，由本机启动器授权打开工作台，新增 `yanji open`；保留仅本机回环访问、正常会话鉴权和独立工作区。已有账号实例和显式账号模式继续使用原登录方式，不覆盖账号与数据。
- 本机单人模式提供网页「连接本机 Magpie」入口，检测服务身份与版本、准备当前用途的连接并读取模型目录，无需手填工作区 ID 或执行授权命令。已有不同连接和未保存内容保留，选模型、保存和切换来源仍由使用者明确操作，不自动发出推理请求。
- 安装入口补充下载、校验、初始化及等待服务就绪的进度提示；传统账号模式补充输入说明与格式错误后的重填提示。Docker 上手步骤明确先克隆并进入仓库目录。
- 本机设置页不再展示登录邮箱、账号密码、注销流程或内部权限代码；Docker 自部署继续保留，由使用者自行管理，不提供收费或中心化服务。
- 修复便携包更新后仍显示旧界面的问题：公共 JS/CSS 的缓存版本改用文件内容摘要，避免归档时间归一化或同大小文件替换时继续命中旧缓存。
- 本机浏览器启动通过当前系统用户私有的启动文件交接短时授权，系统浏览器打开命令只接收本地文件地址，授权票据不进入进程参数或安装日志；新增自动化用 `--no-browser`（PowerShell 安装器为 `-NoBrowser`），仅跳过打开浏览器。

**自动化范围：** 本机全量 PHP 共运行 1740 项，1739 项通过、1 项因平台条件跳过，共 13032 项断言；默认 `npm run test:js` 通过。正式发行 CI 与四平台本轮验收结果为另一项证据：8 个任务全部通过：双架构完整测试与审计、四平台组包和原生验收、双架构镜像及 17 项发行资产上传（[发行流 #45572085735](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45572085735)）。本机自动化不代替原生浏览器或真实模型验收。

**维护者候选验收：** Apple Silicon Mac 上的候选包安装、更新、免登录打开工作台，以及网页检测本机 Magpie 服务并读取模型目录，已由维护者反馈确认。当前来源截图仍为第三方直连；本轮未据此确认 Magpie 模型激活、真实账号可用性或实际推理通过。

**未跑 / 待验收：** 四平台正式发行包的完整 GUI 人工验收尚未完成，Windows 本机桌面浏览器和 Linux amd64 Docker 完整手工业务流程仍待验收；新增网页 Magpie 连接后的模型激活与真实推理未跑。其他真实外部账号发布边界见 [README](README.md#已验证与待验证)。

## v0.1.0（2026-11-24）— 首个正式自部署与免 Docker 便携版

已通过 [GitHub Release v0.1.0](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.1.0)（发布流 [#45369285542](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45369285542)）发布四平台免 Docker 便携包、对应源码/重链接材料、统一 `SHA256SUMS` 与双架构 Docker 镜像（`linux/amd64` + `linux/arm64`）；版本号记录在 [VERSION](VERSION)。

- 新增免 Docker 四平台便携运行时（`macos-arm64`、`windows-x86_64`、`linux-x86_64`、`linux-aarch64`），内置自建无 AGPL FrankenPHP 1.13.6 + PHP 8.5.13 + Python 3.12.16 + 开源字体，提供固定摘要的一键引导脚本 `get-yanji.sh` / `get-yanji.ps1` 与 `yanji` / `yanji.cmd` 托管命令。
- 本地邮箱和密码登录、初始化管理员、独立工作区与会话管理。
- 工作区分别配置文本、视觉、1024 维向量和豆包监测模型（支持第三方直连与可选本机 Magpie）；Key 加密保存。
- 直接接入模型供应商，记录调用次数、tokens、耗时与结果；未知结果不自动重发。
- Docker 包含网站、后台任务、定时任务和 PostgreSQL/pgvector；安装脚本支持重复执行。
- 浏览器草稿助手按实例地址生成；知乎纯文本草稿完成真实同步验收。
- 修复模型配置表单标签错位、保存一个配置影响其他未保存配置的问题；改善豆包连接测试提示。
- 保留项目、知识材料、技能报告、内容、渠道、分析、线索和主题包功能。
- 提供 Apache-2.0 许可、上游和依赖声明、四平台对应源码/重链接材料、贡献与安全说明、公共 CI 定义。
- 更新 Symfony、Vite、pip、Brotli（`v1.2.1`）、PDF 解析和渲染依赖以修复已知漏洞。WeasyPrint 70 与 pypdf 7.0.1 属于安全修复升级，已重新验证报告生成。

已验证范围和未完成事项见 [README](README.md#已验证与待验证)。未承诺所有外部平台账号或付费模型均通过真实验收；Linux amd64 Docker 完整手工业务流程及 Windows 本机桌面浏览器手工复核仍待补充。
