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
- Done right: `e666261` 已有捕获拒绝并提示手动复制的分支；本轮令 `writeText` 拒绝，确认显示手动复制提示且未显示“已复制”。后续需同时固定成功、接口缺失和拒绝三种行为，见路线图 R10；本轮不改业务代码或固定测试。
- Seen 1× (2026-11-27).

**分页或排序测试构造多条数据时，必须在初始化阶段锚定固定时间基准，不能在循环内调用 now() 计算偏移。**
- 修完又返工、验证太弱：`ee60778`（PR #35）新增的 `AiVisibilitySourceOverviewTest::createRun()` 在循环中调用 `now()->subSeconds($this->sequence++)`；当循环跨越整秒边界时，相邻两条记录获得相同的 `created_at` 秒级时间戳，导致按 `created_at desc, id desc` 分页顺序反转并偶发失败。
- 修复：`9ca09ec`（PR #42）在 `setUp()` 初始化固定 `$this->anchorTime = CarbonImmutable::now()->startOfSecond()` 锚定偏移基准，完整保留全部既有断言。
- 仍存在同类未修项：`tests/Feature/KnowledgePaginationContractTest.php` 第 129 行 `document()` 仍在多页循环中调用 `now()->subSeconds($index)` 并断言精确 ID 顺序，已记录于路线图 R11；本轮未直接修改测试代码。
- Seen 1× (2026-11-30).

**Python 用 importlib.util.find_spec 探测子模块前必须先确认父包存在，且单测要覆盖缺失可选依赖的纯标准库环境。**
- 验证太弱：`skill-overlays/yao-geo-explainer-builder/scripts/render_yao_geo_explainer_builder.py` 原先直接调用 `importlib.util.find_spec("fontTools.subset")`；在未安装 `fontTools` 的纯标准库环境中会直接抛出 `ModuleNotFoundError` 中断，未能进入 `review()` 写出 `quality-report.json`。既有 `tests/python/test_explainer_font_subset.py` 在文件顶层直接导入 `fontTools.ttLib.TTFont`，未覆盖缺失 `fontTools` 场景（本轮在无 `fontTools` 的宿主机运行该文件仍在模块导入阶段报错，说明它依赖容器环境运行）。
- 修复：`9366d59`（PR #41）改为先判断 `importlib.util.find_spec("fontTools") is not None` 再探测 `fontTools.subset`，并在 `tests/python/test_explainer_font_subset.py` 新增 `test_missing_fonttools_falls_back_cleanly_without_import_crash`（通过 `patch.dict(sys.modules, {"fontTools": None})` 锁定降级返回 `{}`）。
- Seen 1× (2026-11-30).

**并行开发合并到主干后，要同步核对路线图勾选状态与 README 边界描述，防止文档继续宣称“暂未支持”或引导助手重复领单。**
- 违反约定：`docs/roadmap.md` 规定“每次只领最上面一个未完成的事项，做完在同一个 PR 里把它勾掉”，但 2026-11-29 同日合并的 PR #40（R6）、PR #41（R7）、PR #43（R5）为避让并发冲突均未勾选 `docs/roadmap.md` 对应条目；同时 PR #38（`8a3a0ea`）早先更新的中英文 `README` 仍保留“存在已入库材料时禁止切换模型 / 当前版本暂未提供一键清空”的表述，合并后主干代码与 `README` / 路线图状态不一致。
- Done right：`8a3a0ea`（PR #38）与 `37e7f35`（PR #39）在移除旧能力时同步收口了 `README.md`、`README.en.md`、`NOTICE`、`browser-extension/NOTICE` 与 `licenses/ported-files.json`，同时原样保留 `v0.1.0`～`v0.1.3` 发行与未验收边界。
- Seen 1× (2026-11-30).
