# 经验记录

本仓库的改动由 AI 编程助手编写、审查和合并。这里记录合并之后才发现的问题，助手开工前必读。

每天复盘一次当天合并的提交，只记三类：修完又返工的、不该合并的、验证太弱的。做对的也记，标成 Done right。

同一条经验在 3 个不同日期出现后，移入 `AGENTS.md` 的「审查要点」，成为每个 PR 都要对照的规则，并从这里删除。

## 格式

```
**<一句话规则>**
- <哪个提交或 Issue 出的事，后果是什么>
- <修复的提交>
- Done right: <做对的例子>
- Seen N× (YYYY-MM-DD, YYYY-MM-DD).
```

## 记录

**可选浏览器接口不存在时也要走失败提示，不能把未执行的操作报成成功。**
- 验证太弱：`e666261` 的复制链接处理使用 `await navigator.clipboard?.writeText(value)`，接口不存在时不会抛错，仍将按钮改为“已复制”；新增测试只提供成功的接口，没有覆盖接口缺失。`9042903` 调整源站链接交互时保留了该处理。本轮在 Node VM 执行真实处理器：原有成功用例通过；移除剪贴板接口后，“不得提示已复制”的断言失败，实际没有复制。此为离线复现，真实浏览器未跑。
- 验证太弱：`ab083f3`（PR #46）新增的 `public/geo-site-audit.js` 第 769–775 行仅判断 `typeof GEO.downloadBlob === "function"` 与 `typeof GEO.downloadText === "function"`，当两个可选导出接口均不存在时跳过下载，仍执行 `showStatus(..., "已导出 ...", "success")` 并返回 `true`（本轮在 Node VM 移除两接口复测确认显示 `已导出 site-audit-701.md。`）；`tests/js/site-audit-client.test.mjs` 也未覆盖下载接口缺失及 `navigator.clipboard.writeText` 拒绝场景（已登记待修于路线图 R12，本轮不改业务代码）。
- Done right: `e666261` 已有捕获拒绝并提示手动复制的分支；本轮令 `writeText` 拒绝，确认显示手动复制提示且未显示“已复制”。后续需同时固定成功、接口缺失和拒绝三种行为，见路线图 R10；本轮不改业务代码或固定测试。
- Done right: `5428cc9`（PR #48）的 `public/geo-periodic-report.js` 在导出前显式核验 `GEO.downloadBlob` 或原生 `URL.createObjectURL` + `document.createElement` + `document.body.appendChild` 可用性，不可用或抛错时直接显示 `danger` 失败提示并返回 `false`，且 `tests/js/periodic-report-client.test.mjs` 专门固定了 Blob 接口缺失和抛错失败用例。
- Seen 2× (2026-11-27, 2026-12-01).

**分页或排序测试构造多条数据时，必须在初始化阶段锚定固定时间基准，不能在循环内调用 now() 计算偏移。**
- 修完又返工、验证太弱：`ee60778`（PR #35）新增的 `AiVisibilitySourceOverviewTest::createRun()` 在循环中调用 `now()->subSeconds($this->sequence++)`；当循环跨越整秒边界时，相邻两条记录获得相同的 `created_at` 秒级时间戳，导致按 `created_at desc, id desc` 分页顺序反转并偶发失败。该隐患随后在 PR #46 与 PR #48 的首轮 PostgreSQL 容器执行中再次偶发复现。
- 修复：`9ca09ec`（PR #42）与 `a3596bb`（PR #50，关闭 R11）分别在 `AiVisibilitySourceOverviewTest` 与 `KnowledgePaginationContractTest` 的 `setUp()` 初始化固定 `$this->anchorTime = CarbonImmutable::now()->startOfSecond()` 锚定偏移基准并在 `tearDown()` 清理测试时钟；PR #50 还新增跨整秒推进测试时钟的回归用例 `test_document_fixture_timestamps_stay_strictly_descending_across_second_boundaries()`（验证放回旧实现 `now()->subSeconds($index)` 会立即失败）。
- Done right：`ffe6813`（PR #48）新增的 `tests/Feature/ClientPeriodicReportTest.php` 第 49 行在 `setUp()` 即锚定 `CarbonImmutable::now('UTC')->startOfSecond()`，双架构两轮全绿通过。
- Seen 2× (2026-11-30, 2026-12-01).

**Python 用 importlib.util.find_spec 探测子模块前必须先确认父包存在，且单测要覆盖缺失可选依赖的纯标准库环境。**
- 验证太弱：`skill-overlays/yao-geo-explainer-builder/scripts/render_yao_geo_explainer_builder.py` 原先直接调用 `importlib.util.find_spec("fontTools.subset")`；在未安装 `fontTools` 的纯标准库环境中会直接抛出 `ModuleNotFoundError` 中断，未能进入 `review()` 写出 `quality-report.json`。既有 `tests/python/test_explainer_font_subset.py` 在文件顶层直接导入 `fontTools.ttLib.TTFont`，未覆盖缺失 `fontTools` 场景（本轮在无 `fontTools` 的宿主机运行该文件仍在模块导入阶段报错，说明它依赖容器环境运行）。
- 修复：`9366d59`（PR #41）改为先判断 `importlib.util.find_spec("fontTools") is not None` 再探测 `fontTools.subset`，并在 `tests/python/test_explainer_font_subset.py` 新增 `test_missing_fonttools_falls_back_cleanly_without_import_crash`（通过 `patch.dict(sys.modules, {"fontTools": None})` 锁定降级返回 `{}`）。
- Seen 1× (2026-11-30).

**并行开发合并到主干后，要同步核对路线图勾选状态与 README 边界描述，防止文档继续宣称“暂未支持”或引导助手重复领单。**
- 违反约定：`docs/roadmap.md` 规定“每次只领最上面一个未完成的事项，做完在同一个 PR 里把它勾掉”，但 2026-11-29 同日合并的 PR #40（R6）、PR #41（R7）、PR #43（R5）为避让并发冲突均未勾选 `docs/roadmap.md` 对应条目；同时 PR #38（`8a3a0ea`）早先更新的中英文 `README` 仍保留“存在已入库材料时禁止切换模型 / 当前版本暂未提供一键清空”的表述，合并后主干代码与 `README` / 路线图状态不一致。
- Done right：`8a3a0ea`（PR #38）与 `37e7f35`（PR #39）在移除旧能力时同步收口了 `README.md`、`README.en.md`、`NOTICE`、`browser-extension/NOTICE` 与 `licenses/ported-files.json`，同时原样保留 `v0.1.0`～`v0.1.3` 发行与未验收边界。
- Done right：`e273aae`（PR #51）在波次 1–4 并行功能全部合入后统一勾选 `R5`、`R6`、`R7` 并更新 `VERSION`、`CHANGELOG.md` 与中英文 `README` 能力描述，发行前保持线上下载入口在 `v0.1.3`；待 `v0.2.0` 发行流 `#46419550958` 12/12 通过并独立核对线上 `SHA256SUMS` 后，`7f686d2`（PR #52）再切换 `portable/release-pin.json` 与 8 份安装/发布文档至 `v0.2.0`，同时保留待维护者现场实测的未勾选条目（`R1`、`P1/P7` 与 `v0.2.0` 桌面/真实 API 验收）。
- Seen 2× (2026-11-30, 2026-12-01).

**独立前端单测为共享宿主方法造假桩时，必须核对真实入口的参数顺序与契约，不能按新代码的错误调用反向定制假桩。**
- 验证太弱：`ab083f3`（PR #46）新增的 `public/geo-site-audit.js` 第 770、772、779、784 行以 `GEO.downloadBlob(blob, filename)` 与 `GEO.downloadText(text, filename, ...)` 传参，与真实宿主 `public/geo-entry.js` 第 3127–3140 行定义的 `downloadText(filename, text)` / `downloadBlob(filename, blob)` 参数顺序相反（真实浏览器会把文件名字符串传入 `URL.createObjectURL` 抛出 `TypeError`，导致官网体检的 Markdown / JSON / JSON-LD / `llms.txt` 四类导出全部失败）；而 `tests/js/site-audit-client.test.mjs` 第 226–227 行按错误调用编写了同向假桩 `downloadBlob: (blob, filename)` / `downloadText: (text, filename)`，掩盖了该缺陷。本轮在 Node VM 传入真实 `(filename, blob)` 签名复测确认导出立即报错；已登记待修于路线图 R12，本轮不改业务代码。
- Done right：`5428cc9`（PR #48）的 `public/geo-periodic-report.js` 第 644 行按 `GEO.downloadBlob(filename, blob)` 正确顺序调用，并在 `tests/js/periodic-report-client.test.mjs` 第 302、536 行按真实 `(filename, blob)` 顺序固定校验。
- Seen 1× (2026-12-01).

**容器构建安装 Python 依赖时，传递依赖也要与随包清单对齐精确 == 锁版，并用自动化测试拦截未锁定的传递回退。**
- 修完又返工：`Dockerfile` 仅显式锁定 `python-docx==1.2.0`，未对齐 `licenses/portable-python.json` 已锁定的传递依赖 `lxml==6.1.3`；PyPI 上线缺少 Alpine Python 3.14 `musllinux_1_2` wheel 的 `lxml 6.2.1` 后，PR #45 与 PR #46 的双架构 `Tests` 工作流在 `php-runtime-base` 阶段回退源码编译并因缺少 `libxml2-dev`/`libxslt-dev` 构建失败。
- 修复：`c1f4926`（PR #47）在 `Dockerfile` 显式锁定 `'lxml==6.1.3'`，并新增 `scripts/checks/test_docker_python_pins.py` 校验 `Dockerfile` 全部 `pip install` 依赖均使用 `==` 精确锁版且与 `licenses/portable-python.json` 的 `lxml` 版本一致（用旧版 `Dockerfile` 复测确认新测试会拦截）。
- Seen 1× (2026-12-01).
