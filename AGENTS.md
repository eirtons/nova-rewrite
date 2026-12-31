# AGENTS.md

`inova/nova-rewrite` 是多站点复用的通用内容改写与采集内核 Composer 包（PHP `~8.2.0` + Laravel 12 + Filament 5 + `inova/nova-admin ^2.20.0` + Orchestra Testbench 10）。**只收 100% 通用能力**，不建表、不跑迁移、不注册前台路由、不内置垂类业务或真实密钥。

> 凡测试已守住的契约（规则正则与防误报样本、`ArticleStatus`/`WorkStatus` 枚举、`HasArticleStatus` Trait、`content:doctor --strict/--check-db`、`NumberCheck`、`OriginalityGate`、`UrlNormalizer`、`ArticleRenderer`、`HtmlAssembler`、`SourceQuota`、`StockImageClient`/`StockImageProcessor`、`Fetch`/`FeedReader`/`PageText`、5 阶段 Prompt 静态性与去垂类词防线、`content:install` 防覆盖等），直接跑 `vendor/bin/phpunit` 验证，不在此重复。

## 仅靠自动化抓不到的核心判断

1. **零垂类与零入侵红线**
   - 严禁写入任何单站垂类词（如足球/汽车/财经/家居专名、栏目名、外部数据源如 FRED/SEC/车型库）及业务 Model/Migration。
   - 站点个性化（人设、专名豁免词、违禁词、追加口癖、禁用规则）一律通过宿主 `config/nova-rewrite.php` 插槽注入；禁止在宿主整段复制包内词表（应使用 `extra_*` 追加与 `disabled_rules` 禁用）。
   - 未显式调用 `->plugin(\Inova\NovaRewrite\NovaRewritePlugin::make())` 时，包不得在后台注入任何菜单或副作用。

2. **网关与密钥唯一真相源（webdeploy）**
   - 5 个环境变量统一由 `webdeploy` 下发与轮换：`REWRITE_API_URL` / `REWRITE_API_KEY` / `REWRITE_MODEL` / `IMAGE_API_URL` / `IMAGE_API_KEY`（兼容回退 `PIXABAY_API_KEY`）。
   - **敏感密钥禁止写入数据库或提交进仓库**，后台 `ContentEngineSettingsPage` 仅保留单站运行态参数（写稿模式、快速写稿、单栏每日上限与 UTC 时间窗、采样与超时、门禁模式）及只读规则清单，排查来源一律走 `php artisan content:doctor`。

3. **Prompt Cache 与规则升级灰度**
   - `PromptTemplates` 与 `PromptBlocks` 的 `system` 消息必须**逐字节静态**，动态参数（`site_profile` / `target_words` / `recent_titles` / `avoid_title_patterns`）一律放入 `user` JSON payload，防止破坏 Prompt Cache。
   - 每次修改 `Wordlists` / `PublishGate` 规则必须同步补充防误报单测并评估递增 `Wordlists::RULES_VERSION`；下游升级新增规则后建议先切 `observe` 观察 20–50 篇再切回 `enforce`。

4. **运行模式与单源上限**
   - 过审稿件统一即时发布（已自 v2.0.0 移除库存缓释队列）；`paused`（暂停自动写稿）开启后停止自动采集与写稿；`fast_fill`（快速写稿）未在后台或 `.env` 覆盖时全环境默认关闭（`false`），且仅跳过节奏/配额限制、**永不跳过质量门禁**。
   - `SourceQuota`（默认同栏 `1` / 全站 `2`）必须先经 `UrlNormalizer::normalize()` 规范化 URL 再计数，防带追踪参数或尾斜杠差异绕过上限；`planPrune()` 同步输出 `redirect_map`（`prune_id => keep_id`），已公开发布的同源冗余稿优先交由 `nova-admin` `UrlGovernance` 做 301 合并而非直接删库。
   - 已下线（`Archived`）稿件流水线口径：防重采靠上游 `WorkStatus` / `SourceQuota` 拦截，但必须排除出 `PublishGate` 近期句式样本、`OriginalityGate` 自重合语料及站内互链白名单。

5. **联调、提交与验收**
   - 本地联调站：`~/novacode/nova-package-demo`（`compose.yaml` bind mount 到容器 `vendor/inova/nova-rewrite`，改包源码容器内实时生效）；测试前跑 `vendor/bin/phpunit` 全绿，不放宽断言。
   - 3 档响应式 WebP（`800/560/320`）在各业务站本地队列处理，不搬运大图到中心服务；图库保持 `Pixabay + 免 Key Commons` 精简方案，暂不自建独立图片网关。
   - 默认分支 `master`，提交信息用中文且禁 AI 署名；未经明确指令不擅自打 tag 或 push。
