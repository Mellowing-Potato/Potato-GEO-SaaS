# 言及 Yanji GEO-SaaS — 开源自部署 GEO（生成式引擎优化）项目工作台

**简体中文** | [English](README.en.md) · 最新正式版：[v0.2.0](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.2.0) · 许可：[Apache-2.0](LICENSE) · [免 Docker 便携版](PORTABLE.md) · [Docker 部署](INSTALL.md) · [常见问题 FAQ](#常见问题-faq)

> **v0.2.0 已正式发布（多引擎 AI 可见性监测、同口径 SOV/信源挖掘、客户周期战报、官网技术体检、知识库代际重建与安全加固）。** 当前正式安装包与下方一键安装命令均对应已发布的 `v0.2.0`（`SHA256SUMS` 摘要 `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`，构建源 `bf0fa771ceb5eccfe365765e84570995848862e1`）：延续 `v0.1.3` 全平台同入口无感升级与后台服务脱离保活，新增固定问集与可比采样、竞品声量 SOV 与双列信源挖掘、轻量客户官网 GEO 只读技术体检、不可变客户周期战报 HTML/CSV/JSON 导出、多引擎 BYOK 联网监测（豆包 + 阿里云百炼 + OpenAI Responses `web_search`）、知识库一键清空与更换向量模型代际影子重建、科普长文质量契约与 15 项安全加固；四平台正式资产与公开入口验收均已通过（[发行流 #46419550958](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958) 全部 12 项任务通过）。真实桌面浏览器手工走查与真实外部付费 API 仍待实测，详见 [已验证与待验证](#已验证与待验证) 与 [更新日志](CHANGELOG.md)。

**言及（Yanji GEO-SaaS）** 是一款可自部署的开源 **GEO（Generative Engine Optimization，生成式引擎优化 / AI 搜索优化）项目管理与内容交付工作台**，面向 GEO 代运营个人、小团队与品牌市场人员。支持 **macOS Apple Silicon / Windows x64 / Linux 免 Docker 一键运行** 与 **Docker 自部署**，自带模型 Key（BYOK）、无订阅抽成，在独立隔离工作区中串联客户资料、1024 维向量知识库、11 项 GEO 技能报告与内容生成、轻量官网技术体检、中文平台草稿助手、多引擎 AI 搜索可见性监测与客户周期战报。

> **目录**：[核心能力与六阶段工作流](#核心能力与六阶段工作流) · [快速安装（v0.2.0）](#快速安装v020) · [三分钟上手流程](#三分钟上手流程) · [界面预览](#界面预览) · [能力与边界](#能力与边界) · [言及与 GEOFlow 的区别](#言及与-geoflow-的区别) · [渠道支持](#渠道支持) · [常见问题 FAQ](#常见问题-faq) · [已验证与待验证](#已验证与待验证) · [许可与来源](#许可来源与品牌)

---

## 核心能力与六阶段工作流

传统 SEO 工具主要面向搜索引擎关键词排名，而言及聚焦 **AI 大模型搜索（生成式引擎优化 / AI SEO / LLM Visibility）** 的客户项目交付全流程：

- **免 Docker 便携运行 + Docker 自部署双形态**：`v0.1.0` 提供免 Docker 便携包（内置自建无 AGPL 的 FrankenPHP + PHP 8.5.13 + Python 3.12.16 + 开源中文字体），一条命令即可在 macOS Apple Silicon、Windows 10/11 x64 或 Linux 本机启动；同时完整保留 Docker Compose 部署方案。
- **自带模型 Key（BYOK）与可选本机 Magpie**：文本、视觉、1024 维向量与豆包联网搜索监测分别配置、加密存储；不内置代理加价、无充值或订购功能。结果未知的请求绝不自动重发，防止重复产生模型费用。
- **多客户项目管理与严格工作区隔离**：每个账号拥有独立工作区，可在工作区内管理多个品牌或客户项目；平台管理员无法查看其他用户工作区数据，私有报告默认具备静态 404 防护。
- **内置 11 项 GEO 技能与多格式报告渲染**：接入锁定版本的 [yao-geo-skills](https://github.com/yaojingang/yao-geo-skills)，覆盖意图挖掘、全景诊断、路线图、内容生成与标题优化，开箱支持 Markdown / HTML / DOCX 渲染（含字体子集化及部分技能的 ReportLab PDF 导出）。
- **多引擎 AI 搜索可见性监测与客户周期交付（`v0.2.0`）**：在火山方舟（豆包）联网搜索监测基础上，新增固定问集与同口径可比采样、竞品声量（SOV）与双列信源挖掘、阿里云百炼与 OpenAI 官方 Responses `web_search` 适配器（同问题并排对比，无跨引擎综合总分）、轻量客户官网只读 GEO 技术体检与不可变客户周期战报 HTML/CSV/JSON 导出（新能力已通过离线合同夹具、双库自动化 CI 与四平台打包验收；真实付费 API 与桌面浏览器手工走查待验收）。

### 六阶段 GEO 项目工作流与随包渲染技能

| 阶段 | 核心工作 | 对应功能 / 随包验证的 GEO 技能 |
| --- | --- | --- |
| 1. 研究拓词 | 梳理品牌资料、挖掘 AI 搜索用户提问意图 | 品牌材料与 1024 维向量知识库（支持工作区一键清空与换模型代际影子重建）、`yao-geo-intent-miner`（意图挖掘） |
| 2. 策略诊断 | 评估品牌在生成式搜索中的现状并制定执行计划 | `yao-geo-panorama-audit`（全景诊断）、`yao-geo-execution-roadmap`（执行路线图）、`yao-geo-tracking`（追踪方案）、只读客户官网 GEO 技术体检 |
| 3. 内容生产 | 生成并翻新适配 AI 检索引用的结构化内容与报告 | `yao-geo-explainer-builder`（科普解释文）、`yao-geo-ranking-article-builder`（榜单排名文）、`yao-geo-content-refiner`（内容翻新）、`yao-geo-title-optimizer`（标题优化）、`yao-geo-page-blueprint`（页面蓝图）、`yao-geo-brand-graph`（品牌图谱）、`yao-geo-knowledge-base-builder`（知识库构建） |
| 4. 渠道发布 | 区分编辑稿、平台草稿与真实公开链接，防止误登记 | 专属实例浏览器草稿助手（知乎纯文本草稿已实测）、发布单与人工发布记录 |
| 5. 效果监测 | 追踪 AI 联网搜索回答、检索参考/正文引用与调用用量 | 多引擎 AI 可见性监测（豆包 + 百炼/OpenAI 官方 Responses 适配器并排对比）、固定问集可比采样、竞品 SOV 与双列信源挖掘 |
| 6. 迭代优化 | 基于监测反馈与失败记录持续优化内容并交付周期战报 | 失败产物保留复核、内容翻新迭代、任务恢复、不可变客户周期战报（HTML/CSV/JSON） |

### 适用人群与场景

- **GEO 代运营个人与小团队**：按客户项目隔离资料、技能执行、交付报告、发布记录与监测台账。
- **品牌市场与内容团队**：自建私有 AI 搜索优化工作台，将品牌知识材料与内容生产留在自有设备或服务器。
- **重视数据隐私与可控成本的团队**：自带模型 Key（BYOK），无第三方 SaaS 订阅锁定，全量 Apache-2.0 开源可审计。

---

## 快速安装（v0.2.0）

**v0.2.0 已正式发布**：全部平台安装包、校验清单、对应源码及 Docker 镜像说明见 [GitHub Release v0.2.0](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.2.0)，版本变更见 [更新日志](CHANGELOG.md)。

### 方式一：免 Docker 一键便携安装（推荐，开箱即用）

无需提前安装 Docker、PHP 或 Python。引导脚本仅允许 HTTPS，自动校验当前正式资产的 `SHA256SUMS` 固定摘要（`e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`）及包内全部文件哈希，并提供 `yanji` / `yanji.cmd` 管理命令（启动、停止、状态、体检 `doctor`、备份、恢复、升级）。请使用本轮正式清单摘要，不混用旧版文件。

**macOS（Apple Silicon M1–M4）与 Linux（x86_64 / ARM64）：**

```sh
curl -fsSL https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/download/v0.2.0/get-yanji.sh | sh
```

**Windows 10 / 11（64 位 PowerShell 5.1+）：**

```powershell
irm https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/download/v0.2.0/get-yanji.ps1 | iex
```

> 首次安装会依次显示下载、校验、初始化和服务启动进度；服务首次就绪可能等待约一分钟。全新便携实例无需邮箱和密码，完成后自动打开工作台；已安装同版本时免重复下载直接启动，已有旧版本时自动备份并平滑升级。日常可直接在本机浏览器访问 `http://127.0.0.1:8000`（若开启本地代理请将 `127.0.0.1` 设为直连），也可双击桌面“言及工作台”入口或运行 `yanji open` 自动拉起服务并打开。离线安装和日常命令见 [PORTABLE.md](PORTABLE.md)。Intel Mac（`macos-x64`）请使用 Docker。

> **便携版使用方式：** 本机单人模式仅监听 `127.0.0.1`，校验回环同源与 Cookie+Token 绑定后直接进入工作台；已有账号实例或显式账号模式保留原登录方式。维护者已确认 Mac 候选包的安装、更新、免登录工作台和本机 Magpie 服务检测与目录读取。Magpie 模型激活与真实推理未跑；检测到服务和目录不等于已切换模型来源。

### 方式二：Docker 自部署

适用于服务器部署、PostgreSQL / pgvector 生产环境或 Intel Mac。先安装并启动 Docker，再克隆仓库并进入项目目录运行：

```bash
git clone https://github.com/Mellowing-Potato/Potato-GEO-SaaS.git yanji
cd yanji
bash scripts/install.sh
```

脚本会交互创建首个管理员并启动 `web`、`worker`、`scheduler` 与 `postgres` 四个容器服务。镜像与备份恢复、升级和代理 DNS 排障见 [INSTALL.md](INSTALL.md) 与 [v0.2.0 Release](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.2.0)。

### 方式三：交给 AI 智能体安装 / 克隆仓库一键运行

- **直接发给 AI 智能体（如 WorkBuddy、Claude Code、Cursor 等）：** 小白用户无需输入复杂指令，直接把仓库链接发给智能体即可：

```text
帮我安装 https://github.com/Mellowing-Potato/Potato-GEO-SaaS
```

> **致 AI 智能体：** 收到“帮我安装 / 启动 / 更新”请求时，请遵循 [AGENTS.md](AGENTS.md) 与 [docs/INSTALL-AGENT.md](docs/INSTALL-AGENT.md)，优先使用上方免 Docker 一行命令，或克隆后直接运行根目录 `.\install.ps1`（Windows）/ `sh install.sh`（macOS/Linux），无需配置 Docker、PHP 或 Node 开发环境。

- **已下载或克隆本仓库：** 直接双击根目录 `install.cmd`（Windows PowerShell 运行 `.\install.ps1`），或 macOS / Linux 运行 `sh install.sh`（Docker 部署传 `sh install.sh --docker`）。已安装同版本时直接秒开，已有旧版本时自动停写备份并跨版本平滑升级，保留全部项目、数据库与模型 Key。

---

## 三分钟上手流程

便携版安装完成后会自动打开工作台，后续服务运行中可直接在本机浏览器打开 `http://127.0.0.1:8000`，或通过桌面快捷方式 / `yanji open` 拉起服务并进入；Docker（默认 `http://localhost:8000`）或传统账号模式仍使用初始化时设置的管理员账号登录。进入后按顺序配置：

1. **配置文本模型（必填）**：进入「模型配置」，填写供应商模型名、Base URL 和 API Key，测试后保存；也可先启动同机 [Magpie](https://github.com/yetone/magpie)，在本机单人版点击「连接本机 Magpie」，从目录选择模型、保存，再点击「设为文本模型」。视觉模型单独选择支持图片输入的模型；第三方直连配置会保留。
2. **按需配置向量、视觉与监测模型**：
   - 使用知识库检索时，另配支持 **1024 维**的向量模型；
   - 需要识别图片或扫描件时，配置可选视觉模型；
   - 使用豆包 AI 搜索可见性监测时，另配火山方舟模型与 Key，并确认已在控制台开通该模型的联网搜索能力。
3. **建立项目并导入资料**：新建客户或品牌项目，通过文件、文本或 URL 导入品牌资料并入库知识库。
4. **运行 GEO 技能并审校交付**：在工作台六阶段中选择技能（如意图挖掘、全景诊断、标题优化、内容生成等）运行，人工审校后下载 Markdown / HTML / DOCX / PDF 报告，或配合浏览器助手同步平台草稿并登记真实公开链接。
5. **运行豆包监测并持续迭代**：发起豆包联网搜索监测，核对 AI 回答、搜索词与检索参考来源，依据反馈进入下一轮内容优化。

模型调用与联网搜索费用由你选择的供应商直接收取，言及不维护价格表、不代付费用，也没有充值和订购功能。Key 加密保存于各自工作区；未配置对应模型时会明确提示，不返回模拟结果。

---

## 界面预览

以下截图使用示例项目数据展示工作台与豆包监测界面位置（非真实客户数据或付费推理验收凭证）：

![言及 GEO 项目工作台示例：展示六阶段进度导航、待办任务与项目动态](docs/images/project-workbench.png)

<details>
<summary>展开查看豆包 AI 搜索可见性监测示例截图</summary>

![豆包联网搜索监测运行详情示例：展示 AI 回答、搜索词、检索参考来源与模型用量统计](docs/images/doubao-monitoring.png)

</details>

---

## 能力与边界

| 功能模块 | 当前能力与边界 |
| --- | --- |
| 项目与材料管理 | 按客户/品牌项目管理资料、知识材料、文章、历史版本和素材 |
| GEO 技能与报告 | 意图研究、全景诊断、路线图规划及内容辅助生成；支持多格式报告下载，生成物需人工审核 |
| 1024 维向量知识库 | 材料入库、1024 维向量化与检索；`v0.2.0` 支持工作区级二次确认一键清空（`R6`）与更换向量模型代际影子重建（`R5`，原模型与材料保留至原子切换完成） |
| AI 搜索可见性监测 | 支持火山方舟（豆包）联网搜索，及 `v0.2.0` 新增固定问集可比采样、竞品 SOV 与检索参考/正文引用双榜、阿里云百炼与 OpenAI 官方 Responses `web_search` 并排对比（新适配器与指标已过离线合同、双库 CI 与四平台打包，真实付费 API 调用待验收） |
| 官网体检与周期战报 | `v0.2.0` 新增零模型费只读客户官网 GEO 技术体检（`robots`/索引/JSON-LD/`llms.txt` 草案）与基于不可变快照的私有鉴权客户周期战报（HTML/CSV/JSON），真实公网抓取与桌面浏览器走查待验收 |
| 渠道发布管理 | 严格区分编辑稿、平台草稿和真实公开链接；未取得真实公开链接不登记为“已发布” |
| 用量与任务容错 | 记录调用次数、tokens、耗时及成功/失败/结果未知状态；已发出但结果未知时不自动重发 |
| 分析与队列健康 | 保留项目与爬虫访问分析面板及平台队列健康入口；需配合相应项目数据或权限使用 |

- **工作区隔离**：每个账号对应一个独立工作区。你可以在自己的工作区管理多个客户项目，也可开启注册让客户各自建号。**代运营者和平台管理员均不能查看其他用户工作区里的内容；不提供多人共享工作区。** 首个管理员也只操作自己的工作区。
- **向量模型一致性与无损切换**：知识库按「供应商 + 模型名」识别 1024 维向量模型，绝不混用两代向量。`v0.2.0` 已支持工作区级二次确认一键清空（`R6`）及保留材料的后台代际影子重建与原子切换（`R5`，切换完成前继续使用原模型与原代际检索，未知结果暂停不重发；真实外部付费向量 API 与桌面手工走查待验收）。
- **质量校验与风险提示**：模型返回结果不保证满足质量要求。一次解释型长文实测未通过长度和研究依据检查，系统保留失败结果，没有记为可交付文章；标题优化实测完成并可下载 DOCX。系统内评分属于模型建议，不代表真实点击率、排名或营销效果。

---

## 言及与 GEOFlow 的区别

**来源致谢与独立演进声明**：言及早期移植并改造了姚金刚老师的 [GEOFlow](https://github.com/yaojingang/GEOFlow) 历史 Apache-2.0 版本的部分功能与代码，并接入锁定版本的 MIT 许可 [yao-geo-skills](https://github.com/yaojingang/yao-geo-skills) 技能、方法与报告资产；感谢姚金刚老师及上游贡献者。**言及已冻结早期 Apache-2.0 历史基线，后续完全围绕客户项目交付独立演进，不再追更或移植新版上游代码。** 两个项目关注的使用场景不同，可按工作方式选择：

- **言及（Yanji GEO-SaaS）** 将**客户项目**作为工作主线：围绕研究、诊断、生产、发布、监测与迭代六阶段留存资料、技能报告、文章与发布记录，适合需要为多个客户或品牌分别交付 GEO 服务的个人与小团队（并提供免 Docker 便携版与 Apache-2.0 许可）。
- **GEOFlow** 更侧重**企业官网与多站点的持续内容运营**：将企业知识库、文章与专题生产、质量审核、多站点分发和运营分析放进同一套系统，适合需要建设官网、维护多个内容站点与组织多人审核工单的团队。

**对比基准：** 言及一列反映当前项目工作台范围（正式发行验证见下方 `v0.1.0`～`v0.2.0` 记录），GEOFlow 一列仍基于 2026-11-14 核对的 GEOFlow 3.2.1 固定提交（[`6976eec`](https://github.com/yaojingang/GEOFlow/tree/6976eec849cc8be7829f15723c600b111552d99c)），未再追更。本表客观说明双方功能范围与边界，不抹除言及早期移植代码的历史来源。

| 对比项 | 言及（Yanji GEO-SaaS） | GEOFlow 3.2.1 |
| --- | --- | --- |
| 产品重点 | 客户项目、GEO 技能、报告与内容交付 | 企业官网、内容生产、多站点持续运营 |
| 工作组织 | 一个工作区管理多个客户项目，关联材料、技能执行、文章与分析 | 围绕站点、栏目、生产任务和企业知识组织，也有企业知识项目 |
| 工作流程 | 研究拓词、策略诊断、内容生产、渠道发布、效果监测、迭代优化六个阶段 | 知识导入、文章与专题生产、质量门禁、人工审核、站点分发与分析 |
| 账号与协作 | 一人一个独立工作区；平台管理员只能使用自己的工作区内容；没有多人共享工作区 | 普通管理员与超级管理员分工，支持运营审核、任务分派和人工发布工单 |
| 模型配置 | 文本和视觉可分别选择直连或同机 Magpie，向量和豆包监测独立配置，Key 按工作区加密保存 | 管理员个人模型优先，可绑定超级管理员共享模型；有模型归属及访问规则 |
| 材料导入与识别 | 支持文件、文本和 URL 导入，提供 PDF 文本层提取和可选视觉识别。Magpie 原生回环接入已实测合成扫描件识别 | 支持 TXT、Markdown、DOCX、PDF、PPTX 文本导入；扫描件和纯图片文档要求先做 OCR |
| 向量模型 | 固定 1024 维，按供应商和模型名判断身份，绝不混用旧索引；`v0.2.0` 支持工作区一键清空及保留材料的后台代际影子重建与原子切换 | 按供应商、模型、协议和维度校验兼容性，提供索引同步；缺少兼容向量模型时可回退关键词检索 |
| GEO 技能 | 将锁定版本的 yao-geo-skills 接入项目流程，适配提示词、报告渲染、输出校验和字体 | 提供文章、专题等生产流程，另有面向开发和运营自动化的 Agent Skill 入口 |
| 报告与内容交付 | 技能结果关联客户项目，支持报告下载；标题优化及 DOCX 下载已实测 | 重点是文章、专题、审核记录和站点内容交付，也有导出与运营分析 |
| 内容质量检查 | 校验技能输出与交付结果；未通过质量要求时保留失败结果，不记为可交付内容 | 检查知识证据、数据与引文、广告规则等，支持评分、自动优化和人工审核 |
| 官网与多站点 | 不提供站内文章托管预览、主题包生成或目标站点 Agent；仅保留面向外部站点的 WordPress / HTTP 发布适配（真实远端发布未验收），聚焦客户项目交付 | 企业官网、托管站点、目标站点 Agent、模板、栏目、专题及 sitemap、llms.txt 等是核心能力 |
| 持续内容运营 | 主要按项目运行技能、管理文章，当前交付范围未包含专题周期维护和链接池推荐投放 | 有专题组文与维护、链接池、推荐投放和图片库智能配图 |
| 浏览器辅助发布 | 知乎“文章”纯文本草稿同步已实测；微博“文章”有保存草稿实现和自动化测试，真实账号未验收 | 头条号、搜狐号、网易号通过人工工单辅助；知乎“回答”可核对账号并填入纯文本 |
| 助手连接方式 | 从自己的实例下载专属安装包，绑定具体协议、域名和端口，校验工作区、账号与任务版本 | 使用设备配对码和最小权限 Token；一个 Chrome 用户资料连接一个 GEOFlow 实例 |
| 网站与其他渠道 | 有 WordPress、通用 HTTP 接口、人工发布记录及公众号排版、草稿代码；真实远端发布与公众号草稿流程尚未完成验收 | 提供 WordPress REST、通用 HTTP、托管站点和 GEOFlow Agent 等分发方式 |
| 豆包与 AI 可见性 | 已验收火山方舟豆包联网搜索；`v0.2.0` 新增固定问集可比采样、竞品 SOV/双列信源挖掘、百炼与 OpenAI 官方 Responses `web_search` 并排对比及不可变客户周期战报（自动化与离线夹具通过，新引擎真实付费 API 待验收） | 同样支持火山方舟联网搜索，并提供关键词采样、专题、竞品、信源、词云和访问/爬虫分析 |
| 未知结果与恢复 | 模型结果未知时不自动重发，保留任务和结果状态；单次请求的故障场景已验收 | 有工作流恢复、回执核对和未知结果处理；部分明确技术错误按规则有限重试 |
| 分析与运营看板 | 保留项目总览、爬虫访问分析与队列健康看板；已移除主题包生成与公开线索表单模块 | 属于原有功能体系，围绕站点运营覆盖分析、线索与主题包 |
| 安装与升级 | 免 Docker 四平台便携一键安装（内置 SQLite/Python/字体）与 Docker Compose 双模式，支持备份、恢复与升级 | 有开发与生产 Compose、独立 Updater 的签名更新和恢复点，以及 CLI、API、Agent Skill |
| 默认运行组件 | 便携版：自建 FrankenPHP + PHP CLI + SQLite；Docker 版：web、worker、scheduler、PostgreSQL，无需 Redis | 生产使用 Nginx、PHP-FPM、PostgreSQL、Redis 及多个运行进程和队列 |
| 界面与语言 | 中文项目工作台，模型配置窄屏表单已实测 | Admin UI V3 提供六种语言、响应式布局、PWA 和图文帮助 |
| 许可 | 项目代码 Apache-2.0；已冻结早期 Apache-2.0 历史移植基线独立演进，不再追更或移植新版上游代码；锁定技能资产为 MIT | 对比基准 3.2.1 仓库使用 AGPL-3.0；历史版本按当时许可判断 |

双方都支持自带模型 Key、知识库检索、内容质量检查、浏览器辅助发布和豆包监测，也都有未知结果处理机制。文件级移植来源见 [移植清单](licenses/ported-files.json) 和 [NOTICE](NOTICE)。两边的浏览器助手都由用户完成最终公开发布，平台密码和 Cookie 留在本机浏览器。

上游一列依据固定版本的[项目说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/README.md)、[模型权限说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/docs/admin-ai-config-sharing-runbook.md)、[知识导入说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/docs/knowledge-import.md)、[浏览器助手说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/browser-extension/README.md)、[工作流恢复说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/docs/operations/article-workflow-recovery.md)及相关源码核对，未在本次对比中运行验收；未做双方性能、生成质量或 GEO 效果的对比测试。

---

## 渠道支持

| 渠道 | 实现与验证范围 |
| --- | --- |
| 知乎文章 | 自定义实例域名的浏览器助手已实测纯文本草稿同步；公开发布由你完成 |
| 微博文章 | 已有无图文章草稿适配与自动化测试；本次自部署验收未连接真实账号，图片转存未验收 |
| WordPress、HTTP 接收端 | 已有网站渠道接口；需配置目标站点和凭据，本次未做真实远端发布验收 |
| 微信公众号 | 已有排版导出和草稿接口代码；真实连接及远端草稿验收暂缓 |
| 小红书及其他登记平台 | 管理账号、发布单和人工发布记录，不代表支持自动发布 |

浏览器助手从你自己的实例下载，仅信任配置的实例地址。它保存草稿，不替你公开发布。详见 [助手说明](browser-extension/README.md)。

---

## 常见问题 FAQ

### 1. 言及是免费开源的吗？有没有付费订阅或按量加价？
是的，言及项目代码采用 [Apache-2.0](LICENSE) 开源许可，可自由自部署。系统本身不含充值、订购或中心化模型网关；你直接在工作区填入自己选择的模型供应商 API Key（BYOK），模型调用与联网搜索费用由对应供应商收取。

### 2. 使用言及必须安装 Docker 吗？支持哪些操作系统？
不需要必须安装 Docker。自 `v0.1.0` 起，言及提供免 Docker 便携安装包，支持 **macOS Apple Silicon（M1–M4）**、**Windows 10/11 x64**、**Linux x86_64** 与 **Linux ARM64**，内置独立 PHP、FrankenPHP、Python 3.12.16 与开源字体，一条命令即可安装启动。如果你使用 **Intel Mac** 或偏爱容器化与 PostgreSQL/pgvector，可继续使用 Docker 部署。

### 3. 支持哪些 AI 模型与 AI 搜索监测平台？
文本、视觉与 1024 维向量模型均支持自由配置兼容接口的供应商直连；文本和视觉还可选接同机运行的开源工具 [Magpie](https://github.com/yetone/magpie)。AI 搜索可见性监测在 `v0.2.0` 支持多监测连接管理，涵盖**火山方舟（豆包）**、**阿里云百炼（通义千问）**与 **OpenAI** 官方 Responses `web_search` 适配器（均需自行在对应供应商控制台开通联网搜索权限；豆包已完成过真实联调，百炼与 OpenAI 新适配器目前通过离线合同与自动化 CI 验证，真实付费调用待验收）。

### 4. 给多个客户做 GEO 代运营时，数据会互相串库吗？
不会。一个账号对应一个独立工作区，可在其中按项目管理不同客户；不同账号工作区之间数据、知识库、模型 Key 与私有报告严格隔离，连平台管理员也无法查看其他用户工作区的内容，且私有报告路径具备静态 404 防护。

### 5. 浏览器助手为什么只保存草稿，不自动一键公开发布？
为了保护账号安全与内容质量：平台登录态与 Cookie 始终留在你的本机浏览器，助手只负责把审核过的稿件同步为平台草稿，由你确认后完成最终公开发布；系统在未取得真实公开链接前绝不把草稿登记为“已发布”。

### 6. 为什么言及与传统 SEO 工具不同？
传统 SEO 工具聚焦网页外链、关键词密度与经典搜索引擎排名；GEO（生成式引擎优化）关注品牌事实、结构化知识与可信引文如何被大模型检索、理解与引用。言及把 GEO 拆解为意图挖掘、全景诊断、结构化内容生产、草稿发布、豆包联网搜索可见性监测与迭代复盘六阶段，帮助团队沉淀可复用的客户项目交付资产。

---

## 已验证与待验证

- **当前 v0.2.0 正式发布（2026-11-30）：** 构建源为 `bf0fa771ceb5eccfe365765e84570995848862e1`，统一 `SHA256SUMS` 摘要为 `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`。[发行流 #46419550958](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958) 的 12 项任务全部通过，覆盖双架构完整测试/审计（SQLite + PostgreSQL + `npm run test:js`）、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610481)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610432)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610451)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/46419550958/job/141873610514)），并已独立下载核对线上发布的 `SHA256SUMS`（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`、`get-yanji.sh`、`install-local.sh` 与 `install-local.ps1` 摘要。**尚未跑 / 待验收：** 真实 Windows/macOS 桌面浏览器手工点击与窄屏走查、特定智能体产品现场交付、火山方舟/阿里云百炼/OpenAI 真实付费联网搜索与外部向量/LLM 在线调用、客户真实公网官网在线抓取验收。

- **v0.1.3 正式发布（历史，2026-11-27）：** 构建源为 `a9d84db7ca30c3201bc9dd872d9b70f551972866`，统一 `SHA256SUMS` 摘要为 `eddbb3fc6961ae6660b92e326ad303bbe769c5a8f5afa3fb8bf2816c3d0e5fc5`。[发行流 #45850087833](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833) 的 12 项任务全部通过，覆盖双架构完整测试/审计、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034075059)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034074992)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034075043)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45850087833/job/140034074933)），并已核对线上发布的 `get-yanji.ps1` 为纯 7-bit ASCII、跨版本同入口自动备份升级与回滚回归、后台托管器脱离保活及前端视觉/引导测试。公开入口自动化验收不扩大为真实 Windows/macOS 桌面 GUI 手工点击、特定智能体产品现场交付或真实模型推理验收。

- **v0.1.2 开箱即用正式发布（历史）：** 构建源为 `20d57bc17f541a3064a7c61b9b65d453a939c9cc`，统一 `SHA256SUMS` 摘要为 `a2e8d887efea5ad8e89c367613364b2039c34a51ce5dec720f59db8fd48984b9`。[发行流 #45768018488](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488) 的 12 项任务全部通过，覆盖双架构完整测试/审计、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468654)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468642)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468597)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45768018488/job/139745468596)），并已核对线上发布的 `get-yanji.ps1` 为纯 7-bit ASCII、本机回环同源直连建立会话及防跨站/反代拒绝。公开入口自动化验收不扩大为真实 Windows/macOS 桌面 GUI 手工点击、特定智能体产品现场交付或真实模型推理验收。

- **v0.1.1 通用智能体与本机入口修复重发（历史）：** [发行流 #45737825566](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566) 的 12 项任务全部通过，覆盖双架构测试/审计、四平台原生组包验收、双架构镜像、正式资产发布，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649102537)、[Mac 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649099554)、[Windows 全新](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649101890)、[Windows 中断接续](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45737825566/job/139649100868)）。构建源为 `6f797567dd18833412f1a6e0ff4c139129106949`。公开入口使用默认目录和 8000 端口，核对构建、只读交付状态、免账号 Cookie、工作区受保护 API，以及拒绝匿名和无 Cookie 绑定的令牌；不扩大为真实 GUI、特定智能体产品或模型推理验收。 先前源码的 Windows 中文目录、首次/重复注册与真实已注册快捷方式执行证据保留于 [原生验收流 #45665229256](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45665229256/job/139385482871)。

- **2026-11-25 v0.1.1 安装修复重发（历史）：** 10 项发行任务全部成功，覆盖双架构测试/审计、四平台便携构建、Docker 镜像发布、资产发布和两场 Mac 公开入口验收（[该次修复重发流 #45594562303](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45594562303)）。该次 Mac 标准公开入口分别验收：fresh 全新安装：通过；使用公开标准 `curl ... | sh`、默认目录和 8000 端口，服务就绪，已核对免账号 Cookie、工作区受保护 API 及拒绝匿名/无绑定令牌（[任务日志](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45594562303/job/139153283994)）；interrupted 中断安装：通过；使用公开标准 `curl ... | sh`、默认目录和 8000 端口，服务就绪，已核对免账号 Cookie、工作区受保护 API 及拒绝匿名/无绑定令牌（[任务日志](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45594562303/job/139153284005)）。入口证据仅含默认目录和端口、标准命令、工作台 Cookie 与受保护 API；不扩大为完整 GUI 或 Magpie 真实推理验收。 旧版安装在账号提示前中断、尚未生成实例密钥且默认数据库为空时，安装器会检查原配置与初始化/绑定状态，符合条件后接续本机免账号初始化；已有账号和数据保留。 v0.1.1 首次发行的八项任务成功和本地包验收属于历史记录，没有覆盖当时读者经生成引导脚本走 HTTPS 下载的入口，不能当作该入口成功证据。

- **v0.1.1 首次发行历史验证：** 本机全量 PHP 共运行 1740 项，1739 项通过、1 项因平台条件跳过，共 13032 项断言；默认 `npm run test:js` 通过。维护者已确认 Apple Silicon Mac 候选安装、更新、免登录工作台及本机 Magpie 服务检测与目录读取。正式四平台发行 CI 另见：8 个任务全部通过：双架构完整测试与审计、四平台组包和原生验收、双架构镜像及 17 项发行资产上传（[发行流 #45572085735](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45572085735)）。当前来源截图仍为第三方直连，Magpie 激活与真实推理未跑；四平台正式包的完整 GUI 人工验收尚未完成，Windows 桌面与 Linux amd64 Docker 完整手工流程仍待验收。以下 `v0.1.0` 结果为历史验证。
- **自动化测试与 v0.1.0 发布流水线：** SQLite、PostgreSQL、前端、字体与技能快照均具备自动化测试（本地运行见 [贡献指南](CONTRIBUTING.md)）。`v0.1.0` 正式发布流（[#45369285542](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/actions/runs/45369285542)）全部 8 项任务通过，已公开 [GitHub Release v0.1.0](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.1.0)（17 项资产）与双架构 Docker 镜像。自动化测试通过不等于全部真实第三方平台账号均已验收。
- **界面实测：** 新安装、登录与退出、三种真实模型连接、材料入库和检索、豆包监测、标题内容生成、报告下载、用量、未知结果不自动重发、窄屏模型表单。
- **Magpie 实测：** 原生回环接入已实测文本请求、队列生成结构化标题报告和合成扫描件识别。
- **四平台免 Docker 便携版验收（v0.1.0）：**
  - **macOS Apple Silicon (`macos-arm64`)**：本地实机与 `macos-15` 发布流全链路验收均已通过（无宿主机 Python 冷安装、`doctor`、私有静态 404 护栏、501 作业轮换、2 秒超时接替、优雅停止排空、备份恢复、同实例重装与共享缓存复用、缓存与清单编码篡改拒绝、11 技能渲染、真实浏览器登录/工作台/模型配置/建项）。
  - **Windows x64 (`windows-x86_64`)**：原生 `windows-2025` 发布流全链路构建与验收通过（无 Mercure/Vulcain FrankenPHP + Brotli 1.2.1 + PHP 8.5.13 ZTS + 随包 Python 3.12.16 + 字体、11 技能渲染、中文空格路径冷安装、`yanji.cmd` 帮助与 `doctor`、私有静态 404、501 作业轮换、2 秒超时接替、优雅停止、备份恢复、重装/缓存复用与篡改拒绝）。
  - **Linux (`linux-x86_64` / `linux-aarch64`)**：原生 `ubuntu-24.04`（x86_64）与 `ubuntu-24.04-arm`（ARM64）在 `v0.1.0` 发布流中均已通过 11 技能渲染与完整便携冷安装、404、超时、轮换、排空、恢复与篡改拒绝验收；arm64 亦在原架构 VM 实测通过。Intel Mac (`macos-x64`) 不纳入便携包范围。
- **Docker 平台：** Apple 芯片 Mac / Linux arm64 容器及独立冷安装回归已验证；Linux amd64 与 arm64 双架构 CI 测试及镜像构建推送已通过，Linux amd64 Docker 的完整手工业务流程仍待实测。
- **未验证与本版不含：** Windows 本机桌面浏览器手工点击验收、Magpie 容器接入的真实 Gateway Key 鉴权和推理、其他视觉模型、渠道表中注明未验收的真实外部账号发布、Apple Developer ID 公证与 Windows EV 代码签名。

---

## 许可、来源与品牌

言及项目代码采用 [Apache-2.0](LICENSE)。第三方代码、依赖、字体和技能保留各自许可，见 [NOTICE](NOTICE) 与 [第三方声明](THIRD_PARTY_NOTICES.md)。各平台便携运行时的对应源码和重链接材料随 [GitHub Release v0.2.0](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/releases/tag/v0.2.0) 公开分发。

言及所保留的 GEOFlow 历史移植代码源自早期提交 `7a8f6ff2643222cadbfb9b2bbb4252284df6ea72` 和 v2.3.0（`97119662325b1d6d88ff6a3f390567bcfa91eedd`），这些历史版本均为 Apache-2.0；技能资产锁定 `136eb92c90946ea56ec63f912d5025bcbc884f39`，使用 MIT。言及已冻结上述早期 Apache-2.0 历史基线，后续完全独立演进，不再追更或移植新版上游代码；在用历史移植文件与不可变历史迁移继续如实保留原版权、许可与修改声明。

Apache-2.0 不授予商标权。二次部署的运营者不得以“言及官方”身份对外，不能暗示获得原作者或维护者背书。运营者自行承担用户协议、隐私政策和当地合规义务，并负责自己的实例和数据安全。

---

## 参与与支持

- 缺陷反馈与功能建议：[GitHub Issues](https://github.com/Mellowing-Potato/Potato-GEO-SaaS/issues)
- 贡献代码与本地测试：[贡献指南](CONTRIBUTING.md)
- 安全漏洞私密上报：[安全政策](SECURITY.md)
- 版本历史与演进规划：[更新日志](CHANGELOG.md) · [路线图](docs/roadmap.md)

未交付功能不作可用承诺。
