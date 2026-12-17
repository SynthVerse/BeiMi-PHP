# 踩坑索引

按根因去重。每条记录必须指向实际防线；仅有“不要这样做”的提醒不算已防护。

## PIT-0121：旧后端会把新版素材删除预览当作正式删除

- 状态：已防护（本地请求契约）
- 首次发生：2026-12-17
- 最近发生：2026-12-17
- 复发次数：0
- 适用范围：平台后台素材文件夹删除、PHP 与网页的切换及回滚
- 相关问题：无

### 触发场景

新版后台页面访问旧版 PHP，或管理员打开删除确认后 PHP 回滚。旧接口收到带 `id` 的预览或确认请求。

### 根因

旧接口只要求 `id`，随后直接删除。它不读取用来区分预览和确认的 `mode`，也不验证素材范围的 `version`。浏览器缓存或已经打开的页面会使两个版本交错。

### 错误做法

沿用旧删除请求的必填标识，只追加模式和版本。

### 正确做法

新版预览和确认请求均使用 `folder_id`。旧接口因缺少 `id` 在删除前拒绝。新版确认要求预览给出的版本，并重新核对当前文件夹范围。

### 防线

- PHP：`tests/unit/PlatformFolderDeletionContractTest.php` 覆盖旧验证场景拒绝新版请求，以及新版控制器拒绝旧请求和非法参数。
- 网页：`tenant/scripts/file-cate-delete-contract.test.mjs` 断言两次调用向同一权限入口发送的实际请求。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-12-17 | 宝塔统一发布验证 | 预发布确认版本交错会进入旧版删除路径 | 原测试覆盖当前 PHP 的预览和版本校验，未验证新版网页与旧 PHP 的请求边界 |

## PIT-0119：交易单据的秒级日期范围被通用校验拒绝

日期：2026-12-06

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`（自动调用）、`Matt Pocock / tdd`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）、`Matt Pocock / diagnosing-bugs`（自动调用）
- 说明：在实现商品搜索时，用真实列表 GET 参数复现日期筛选异常，并在同一入口验证修复。

- 状态：已防护（本机隔离 MySQL）
- 首次发生：2026-12-06
- 最近发生：2026-12-06
- 复发次数：0
- 适用范围：`/api/order/lists`、`/api/supply/lists`
- 相关问题：无

### 触发场景

小程序查询某日的销售单或采购单，将自然日两端换成秒级 Unix 时间戳，通过 `start_time` 和 `end_time` 传入。销售统计通过销售单接口传入已格式化的日期文本。

### 根因

通用列表校验将这两个字段交给 `strtotime()` 按日期文本解析，秒级时间戳会在查询前被拒绝。列表查询原先对日期文本直接转整数，也得不到对应的业务时间。

### 错误做法

直接沿用文本日期规则或只接受整数，在同一个端点产生互相冲突的输入契约。

### 正确做法

在交易单据列表入口把两种输入统一成秒级时间戳后再比较范围和查询，包含起止时刻，未设置的边界沿用无条件查询。

### 防线

- 自动化防线：`tests/unit/TradeOrderListSearchTest.php` 验证秒级单日范围、销售统计的日期文本，以及混合日期格式的倒序报错。修复前秒级参数在 `BaseDataLists` 校验抛出 `HttpResponseException`。修复后使用本机隔离测试库运行商品搜索及销售单类型回归，7 项测试、24 条断言通过。
- 架构防线：`TradeOrderLists` 复用同一个时间戳转换规则进行请求校验和查询，通用列表校验继续供其他端点使用。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-12-06 | 销售单与采购单商品搜索 | 输入商品并限定到货日期 | 原检查覆盖前端日期计算，缺少使用列表 GET 参数检验查询结果的场景 |

## PIT-0118：开始经营后从记账准备补建的账户遗漏在截止日余额清单之外

日期：2026-12-03

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / diagnosing-bugs`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）、`Matt Pocock / code-review`（自动调用）
- 说明：定位可重复的账户候选遗漏，记录回归用例，并独立复核补登记的财务与身份边界。

- 状态：已防护（本地隔离库公开业务回归及 HTTP 身份回归通过）
- 首次发生：2026-12-03
- 最近发生：2026-12-03
- 复发次数：0
- 适用范围：经营资金准备、新增资金账户回执、开始经营后的截止日余额候选及核清
- 相关问题：PIT-0117（从冻结名单中剔除已删除账户）

### 触发场景

门店开始经营时尚无资金账户，后来从记账准备补建实际用于截止日之前经营的账户。账户档案已出现“门店现金”，经营资金清单仍返回零个可填写余额的账户，重读也无法进入余额录入。

### 根因

开始经营时，`FinanceOpeningService` 冻结账户候选。`FinanceOpeningGuide::accountCandidates()` 在有基线时只读取当时的名单并排除已删除账户。此后建档会生成账户和成功回执，原准备流程缺少将这一个补建账户纳入当前草稿账簿的动作。

### 错误做法

将创建回执当作入选证明，或在开业后把门店全部新增账户重新算作期初账户。前者会让前端显示服务端无法核实的对象，后者会把开业后的日常账户也带入截止日清单。

### 正确做法

在准备入口用原建档回执核实门店、操作者和账户，显式纳入当前可编辑的准备账簿。清单和核清检查使用同一集合。纳入时余额留空，只有经营者核实后才填写。

### 防线

- 自动化防线：`tests/unit/FinanceAccountLifecycleTest.php` 的 `test_account_registered_after_operating_can_take_its_cutoff_balance` 复现档案中有账户而准备清单为空，原实现运行 1 项测试、6 条断言，在候选断言处失败。新增断言覆盖显式纳入、清单回读、填写余额与重复请求。
- 身份防线：`tests/unit/PreparationHttpWorkflowTest.php` 的 `test_miniapp_owner_recovers_its_opening_account_but_same_id_admin_cannot_use_its_receipt` 通过真实 HTTP 路由验证小程序店主能恢复自己的回执，同编号后台管理员不能代用，账户删除后原请求重放会被拒绝。
- 验证结果：上述两个用例在隔离测试库中通过，共 59 条断言；覆盖开业后普通开户留在日常账、截止日余额草稿可保存且不产生实际收付款，以及发布后拒绝再次纳入。独立复核提出的小程序与后台同编号身份用例已补齐。测试站生效情况以实际站点和微信验收为准。
- 架构防线：`FinanceSetupLogic::includeOpeningAccount()` 在当前门店核实原建档回执，以幂等的 `opening.account.include` 记录保存纳入结果。`FinanceOpeningGuide::accountCandidates()` 将它与开业基线合并，并剔除本门店已确认删除的账户。余额核清继续使用同一集合。
- 决策与知识：与 PIT-0117 配合验证同一门店账户的纳入和退出。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-12-03 | 经营资金补建后直接填写截止日余额 | 建档成功，准备清单持续返回零个账户 | 原生命周期测试验证已冻结账户删除后的退出，未覆盖空基线之后从准备入口补建 |

## PIT-0117：冻结期初账户候选未排除已经删除的档案

日期：2026-12-02

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / tdd`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）
- 说明：为经营资金的「没有这项，下一步」补充删除账户后的公开入口回归。

- 适用范围：开始经营后的期初导览、经营资金余额校验和确认没有。
- 相关问题：PIT-0118（开始经营后从准备入口补建账户的显式纳入）
- 根因：经营基线会冻结旧账户。成功删除档案虽留下本门店删除回执，原候选和余额阻碍仍分别直接读取冻结名单。
- 防线：两处共用有效账户候选。只排除本门店已确认删除的档案，停用但仍存在的账户仍须核对。
- 自动化防线：`tests/unit/FinanceAccountLifecycleTest.php` 的 `test_operating_store_can_confirm_no_opening_funds_only_after_its_last_account_is_deleted` 验证停用、删除、导览回读和确认没有。

## PIT-0115：前端协议测试与后端测试并发清理同一隔离库

日期：2026-11-15（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：统一保存验收期间确认跨测试执行者的夹具竞争，补充执行入口守卫后返回业务回归。

- 状态：已防护
- 首次发生：2026-11-15
- 最近发生：2026-11-15
- 复发次数：0
- 适用范围：PHPUnit 与调用 PHP 行为用例的前端协议测试
- 相关问题：PIT-0083（单执行者夹具清理遗漏，根因不同）

### 触发场景与根因

前端 `scripts/pricing-preference-contract.test.mjs` 会启动真实 PHPUnit；它与后端报货测试使用同一个 `chengxing_test_*` 数据库及固定测试租户。并行执行会互相清理夹具。端口与数据库名守卫只能证明目标是隔离库，不能证明当前执行者独占该库。

### 正确做法与防线

- `tests/bootstrap.php` 在框架初始化和任何清理前，通过 `IsolatedDatabaseGuard::acquireLease()` 取得该库的文件锁，持有到进程退出。相同数据库的第二个执行者立即拒绝，不接触夹具。
- 锁位于仓库 `.scratch/phpunit-leases`，使 Windows 用户与 sandbox 的不同 TEMP 目录仍共享同一把锁。锁文件保留，避免删除后出现双锁。
- 受控测试子进程通过继承的本次执行令牌共享父执行者持锁，独立执行者仍立即拒绝；令牌元数据单独存放，避免 Windows 强制文件锁阻断读取。`putenv` 与 `$_SERVER` 同步传递令牌，覆盖 PHPUnit 独立进程及普通 `proc_open` 两种方式。
- `tests/unit/IsolatedDatabaseGuardTest.php::testSameDatabaseCannotBeUsedByTwoTestRunnersAtOnce` 覆盖占用时拒绝、受控子进程共享及释放后重新取得。新增用例先以缺少方法失败；守卫与真实独立进程错误封装合跑 22 项、87 个断言通过。受限沙箱中的 PHPUnit 子进程通信不能完成，同组在宿主用户环境通过，因此完整套件使用宿主上下文。
- 完整前端协议测试与后端整套测试串行执行。已有数据库地址、租户隔离和生产准入规则保持有效。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-11-15 | 报货详情统一保存 | 前端全量用例启动 PHP，同时后端新增用例在提交夹具时失败 | 测试库守卫缺少跨执行者独占检查；已停止并发并串行复验受影响用例 |

## PIT-0106：确认没有只检查已保存资料，遗漏门店未完成稿

日期：2026-10-24（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（本次定向修订与自动防护调用）。
- 说明：协调验收指出 U04 后，经真实服务与 HTTP 红例确认，再补事务内门槛；完成防护后返回必要 PHP 定向交付。

- 状态：已防护（当前相关190项／2127断言通过，含真实HTTP19项／471断言／125请求；独立两轴确定遗留均为0；全套导出限制单列）。
- 首次发生／最近发生：2026-10-24；复发次数：0。
- 适用范围：接续模式 `saveGuideCard(choice=none)` 及共用该方法的类别核对入口。
- 相关问题：PIT-0104 是不同入口未共用生命周期；本项入口已经共用，但同一门槛遗漏未完成稿这一状态来源，根因不同。PIT-0053 是零余额推导遗漏业务组成，不合并。

### 触发场景与根因

同事项已有本人、他人或另一认证身份的门店未完成稿，候选和已保存行仍为空。旧 `none` 门槛只检查候选、记录与存在声明，未检查 `unfinished_editor_counts`，会写入没有的成功事实并推进位置。事后 blocker 降回待核对不能代替请求时拒绝。

### 正确做法与防线

- 在现有门店事务锁内、任何结论／位置／版本／回执写入前，用快照跨全部操作者的同事项稿计数拒绝 `none`；异事项和真正空态不串拦。
- 只返回通用未完成输入提示，不返回他人原稿、金额或身份。普通放弃不替他人清稿。
- 保持 `mutate` 既有当前权限检查和原成功回执重放顺序；新稿不能抹掉原成功事实，新键必须按当前门槛校验。
- `FinanceOpeningGuideWorkflowTest::test_none_rejects_same_category_drafts_without_mutating_any_preparation_state`、`test_none_accepts_a_real_empty_category_without_interfering_with_other_category_drafts` 覆盖两个公开入口、拒绝无副作用与空态。
- `PreparationHttpWorkflowTest::test_none_http_uses_all_same_category_drafts_and_preserves_state`、`test_none_success_replay_keeps_original_fact_and_current_permission_after_another_actor_drafts` 覆盖真实鉴权、不同身份同数字 ID、脱敏、原键重放与撤权。
- 修复前 13 项／98 断言、9 项失败；修复后同一 13 项／152 断言通过，原 testing guard 未改，只使用既有隔离库和合成数据。

### 发生记录与验证边界

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-24 | `hb-20261024T093909-backend-none-draft-guard` | 既有测试覆盖 complete 对未完成稿的阻挡，未覆盖 none 对跨操作者稿的请求时拒绝。 |

前端组合与全套导出限制仍单列，不能把本条定向绿例扩大为全项目验收通过。

## PIT-0105：核清关联时用来源文字替代已保存的真实记录 ID

日期：2026-10-24（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（自动防护流程调用）。
- 说明：必要 PHP 配套阶段以公开保存、移除、再建入口稳定复现后补回归；已有精确失败接缝，未另行扩大排障。完成防护后返回真实 HTTP 和隔离回归验证。

- 状态：已防护（本地最终相关回归 177 项／1975 断言通过，含 12 项真实 HTTP；独立双轴确定遗留 0。全套另有导出临时文件错误，未记全过）。
- 首次发生／最近发生：2026-10-24；复发次数：0。
- 适用范围：`FinanceOpeningAssets::payableBlockers()`、分月费用关联费用待付款。
- 相关问题：PIT-0103 是删除后写入悬空账户引用；本项是已保存来源 ID 在后继核清中被弱化为文字，校验阶段与根因不同。

### 触发场景与根因

分月费用已保存真实费用待付款 A 的 `payable_item_id`。A 被删除后，新记录 B 使用同收款方和相同 `source_reference`；旧核清只按收款方与文字汇总额度，遗漏 ID，导致指向 A 的旧关联重新有效。

### 错误做法与正确做法

不得以相同文字、名称或足额余额替换明确记录身份。正 ID 必须同时匹配当前集合内的真实 ID、费用应付类别、收款方和来源标识；额度用同一最新集合合计。没有提供 ID 的不完整文字资料仍可保存，但正未付金额必须明确关联真实来源 ID 才可核清，即使文字恰好匹配现有足额来源也不能代替选择。

### 防线及验证边界

- 自动化防线：`FinanceOpeningWorkflowTest::test_recreated_payable_with_same_reference_cannot_replace_a_deleted_link_identity`。修复前 `payableBlockers` 错误返回空数组；修复后阻挡旧 A ID，且保留原关联资料。
- 独立 Spec 复核补强：`PreparationHttpWorkflowTest::test_deferred_matching_text_source_stays_incomplete_until_real_id_is_selected`。真实 HTTP 红例证明纯文字匹配足额来源仍错误核清；新约束要求明确正 ID，保留不完整保存能力。
- 原逐月计划回归夹具同步为先保留文字未核实、再明确选择真实费用应付 ID；不以保留旧文字核清行为或兼容分支让旧测试通过。
- `payableBlockers` 先按当前真实费用应付建立 ID 索引，再核对已声明 ID；没有扩表、自动改写其他分月记录或重复生成债务。
- 测试限定既有隔离库。服务回归不能替代前端恢复、共享部署或真实客户端验证。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-24 | `preparation-development-20261024-01:customer_refund:phase-a` | 保存时验证了正 ID，后继核清只按文字聚合；原测试只覆盖删除后无替代来源。 |

## PIT-0104：期初的独立核对与日期入口绕过准备状态生命周期

日期：2026-10-19（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / code-review`（主任务独立复审）
- 说明：准备页重构中，使用现有公开接口回归复现两个独立入口的状态遗漏；建立共享核对与截点失效防线后返回页面实施。

- 状态：已防护（本地回归与独立双轴复审通过；部署后联调另行验证）
- 首次发生：2026-10-19
- 最近发生：2026-10-19
- 复发次数：0
- 适用范围：`FinanceOpeningService::execute('review')`、`FinanceSetupLogic::savePreparation()`、接续已有经营的准备卡片。
- 相关问题：无；与 PIT-0052 的投影字段遗漏、PIT-0053 的零余额推导不同，本项根因为同一状态的多个写入口未共用生命周期规则。

### 触发场景

准备卡片已经接续已有经营时，从类别核对入口确认有候选或未知金额的事项；或者已经完成核对后，从准备设置入口修改启用日期。另一个可重复路径是在期初待确认时直接修改准备设置。

### 根因

类别入口只写 `state/evidence`，未执行准备卡片的来源覆盖和阻断校验，也未记录 `candidate_basis`。准备设置入口只更新日期与准备版本，没有撤销旧截点的核对记录、提升期初版本或拒绝待确认编辑。两个入口均能绕过原有正常流程的状态转换。

### 错误做法

把“已核清”作为可独立赋值的字段；只修复新页面操作，不覆盖同一业务的其他公开写入口；改日期只提升准备版本，使旧期初编辑器仍可提交。

### 正确做法

接续模式下，类别的完成和无资料确认共用 `saveGuideCard()`。不同日期入口共用类别核对失效逻辑，保留真实明细与事实声明，撤销旧核对依据，同时提升期初版本。待确认须先退回草稿，正式启用后历史只读；同日期补充说明不撤销完成状态。原请求的幂等重放仍返回同一结果，不重复提升版本。

### 防线与已验证的事实

- 自动化防线：`tests/unit/FinanceOpeningGuideWorkflowTest.php` 的 `test_category_review_*`、`test_preparation_*`；使用现有公开 Logic 接口验证，不为实现增加测试专用入口。
- 架构防线：`FinanceOpeningService::saveGuideCard()` 与 `reviewsForChangedCutoff()`；准备资料与期初变更在现有同门店事务锁中完成。
- 红测：隔离库运行新增 5 项、41 个断言，4 项失败，分别证明候选与未知金额被错误确认、日期变化未提升期初版本、待确认仍能改日期。
- 绿测：`scripts/test-finance.ps1 -Filter 'FinanceOpeningGuideWorkflowTest|FinanceOpeningWorkflowTest|FinanceSetupWorkflowTest|FinanceAccountLifecycleTest'` 在本机隔离测试库通过 81 项、1,168 个断言，耗时 2 分 12 秒，覆盖新增回归及合法原流程。
- 两个修改源文件的 PHP 语法检查和 `git diff --check` 已通过；Codegraph 已确认无待同步文件。
- 主任务独立 Standards 与 Spec 双轴复审均未发现后端问题，确认两个根因与公开接口回归防线覆盖充分。

### 尚未验证与后续建议

尚未部署服务器或在真实小程序中走两个独立入口。本地接口与隔离数据库验证不能替代部署后的联调；新增同类写入口时应纳入同一状态生命周期和版本回归。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-19 | 记账准备页模板重构与关联问题修复 | 类别核对直接完成、准备设置修改截点 | 原用例主要覆盖卡片确认与 start 改日期，没有覆盖两者的替代公开入口。 |

## PIT-0103：档案删除与宽松业务草稿保存之间缺少引用校验

日期：2026-10-17（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：
  - `Matt Pocock / implement`（自动调用）
  - `Matt Pocock / tdd`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / diagnosing-bugs`（踩坑流程调用）
- 说明：实施资金账户删除时，以公开业务保存入口复现“删除成功后旧页面仍能保存指向已删除账户的草稿”，补充共享门店锁内的存在性与归属校验后返回账户生命周期验证。

- 状态：防护中（本地自动化防线通过；部署及真实客户端联调待完成）
- 首次发生：2026-10-17
- 最近发生：2026-10-17
- 复发次数：0
- 适用范围：`FinanceSetupLogic::removeAccount()`、`FinanceBusinessLogic::action()` 的业务草稿写入，以及 `FinanceOpeningService::execute('editor')` 的期初暂存。
- 相关问题：PIT-0099 为移除期初行时遗留原编辑，本项为删除完成后另一个业务编辑器重新写入悬空引用，根因不同，不合并。

### 触发场景

用户在旧页面选中账户 A；另一页面删除尚未被引用的 A 后，旧页面继续保存业务草稿。单看删除前引用检查不能阻止这个顺序。

### 根因

业务草稿允许部分填写，但原保存入口同时接受已经失效或跨门店的正数账户标识。虽然删除与保存共用门店锁，删除先完成时缺少后继写入校验，锁只保证串行而不能保证引用有效。

### 错误做法

只检查删除前是否存在引用；把零余额视为未使用；等正式确认再拒绝失效账户；删除时静默清理其他业务草稿。

### 正确做法

删除前检查正式事实、业务草稿、互转双方、期初来源及编辑引用；业务写入在同一个门店锁内校验已填写的账户存在且属于本门店。空白或零值仍允许作为未完成输入。已有业务引用保留原文档，仅允许停用账户。

### 防线与已验证的事实

- `tests/unit/FinanceAccountLifecycleTest.php::test_stale_business_editor_cannot_reference_an_account_after_deletion` 通过公开账户删除和业务保存入口验证。修复前错误返回成功草稿，修复后明确拒绝。
- `FinanceAccountLifecycle::assertDraftAccounts()` 覆盖账户字段、互转目标及账户主体类型，位于业务写入事务持有的门店锁内。
- 账户生命周期专项 6 项、56 个断言通过，包括原子移除期初草稿、版本、跨店和权限、重放授权、业务草稿引用、零额确认期初、互转和历史在途快照目标保护，以及删除后旧期初编辑器不能重新暂存引用。
- 真实 Request/Controller 的删除选择合同 2 项、4 个断言通过，验证 JSON `remove_opening_draft` 的 `true` / `false` 不被默认过滤改变。
- 账户与相邻期初、核对专项合计 18 项、299 个断言通过。较广的 353 项财务测试和后续业务测试快速失败运行因耗时主动中断，未形成完整结论，不宣称全量通过或把未定位的中途错误归为既有失败。

### 尚未验证与后续建议

尚未部署服务器或验证真实小程序请求；本地业务入口和数据库验证不代表线上联调通过。后续其他主数据引入真实删除时，应同时检查删除前引用与删除后的旧编辑器写入顺序。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-17 | 资金账户删除与准备页交互实施 | 删除后旧业务页面继续保存指向原账户的草稿 | 既有校验推迟到正式确认，共享事务锁未补充后继保存的引用有效性校验。 |

## PIT-0102：新增商品把空维度数组当作缺项，阻断既有基准 SKU 契约

日期：2026-10-17（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / diagnosing-bugs`（自动调用）、`Matt Pocock / tdd`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）、`Matt Pocock / code-review`（由整体任务安排独立双轴复审）。
- 说明：财务同页建档的真实接口验收发现单规格商品被入口拒绝；确认与既有基准 SKU 规则冲突后，补真实请求边界防线，返回上传包准备及整体业务验收。

- 状态：防护中（本地防线及独立双轴复审已完成；线上待同步与原路径复验）
- 首次发生：2026-10-17
- 最近发生：2026-10-17
- 复发次数：0
- 适用范围：商品新增 `GoodsController::add()`、`GoodsValidate::sceneAdd()`，独立商品创建与财务同页商品建档。
- 相关问题：PIT-0030 同属新增场景与共享校验冲突，但该项根因为 ID 正数规则的移除语义；PIT-0100 根因为请求过滤改变标记类型，均不合并。

### 触发场景

用户创建没有业务规格的商品。两种前端均按既有契约发送 `dimensions: []`、`combinations: []`，真实服务却在 Validator 阶段返回“商品维度不能为空”，尚未进入能够生成基准 SKU 的领域逻辑。

### 根因

`GoodsValidate` 的共享 `require|array` 规则把空数组视为缺项，新增场景未覆盖该规则。领域层已明确把缺省维度或空维度解释为一个真实基准 SKU，并已有数据库回归；原测试绕过实际 Request、Controller 与 Validator，未暴露入口和领域契约相互冲突。

仅移除 `require` 仍不完整：ThinkPHP 会跳过部分空值的一般规则；JSON 对象又被框架解成 PHP 数组，使 `{}` 或带数字键的对象可能冒充合法数组。

### 错误做法

在前端补造规格、SKU 或业务维度绕过入口；修改独立创建页的正常空维度协议；只删除 `require` 而让显式 `null`、空字符串或对象进入基准 SKU 路径；用领域层绿色测试代表 HTTP 请求契约已通过。

### 正确做法

只在新增场景移除维度的非空要求，并追加总会执行的校验：缺省沿用既有领域默认值；显式值必须为数组列表，JSON 请求还要保留数组与对象的区别。其他商品场景及全局请求过滤不变。空维度继续交由 `GoodsDimensionLogic`、`GoodsBaseSkuService` 生成真实基准 SKU，前端只选用服务返回的 SKU 标识。

### 防线与已验证的事实

- 自动化防线：`tests/unit/GoodsCreateRequestContractTest.php` 使用实际 JSON `app\Request`、路由 Controller 与实际 Validator；仅以进程隔离的领域派发记录器在持久化之前停止。覆盖显式空数组、缺省、既有非空数组，以及 `null`、空／非空字符串、数值、布尔、空对象、普通对象和数字键对象。
- 红测：14 项、25 个断言中 4 项失败，见 `.scratch/inline-master-20261017/goods-create-request-red.log`。原入口拒绝空／缺省维度，并错误放行两种对象形状。
- 绿测：同组 14 项、32 个断言全部通过，见同目录 `goods-create-request-green.log`。
- 旧表单兼容：以实际 `application/x-www-form-urlencoded` Request 补充 9 项，空／非空数组列表和缺省通过，错误标量及关联数组拒绝；完整入口合同为 23 项、50 个断言通过，见 `goods-create-request-form-green.log`。原 JSON 红绿证据保留。
- 持久化及邻近回归：真实数据库的两个既有基准 SKU 用例，与商品创建约束、维护授权、控制器合同及新增请求合同组合执行，36 项、210 个断言通过，见 `goods-single-sku-targeted-green.log`。
- 补齐旧表单合同后的同一组合最终为 45 项、228 个断言全部通过，见 `goods-single-sku-targeted-with-form-green.log`；未重跑完整仓库 PHPUnit。
- 前端行为防线：`ChengXing-uniapp/scripts/finance-inline-master.test.mjs` 确认单规格发送既有空维度协议，并只选用服务端返回的真实基准 SKU；与独立创建流程合跑 29 项通过。此次未修改前端运行时代码。
- `GoodsValidate.php` 及新增合同测试语法检查通过；精确修改前快照保留于同目录 `GoodsValidate.php.before`。
- 独立双轴复审：Standards 与 Spec 均为 0 项发现。Standards 独立复跑完整入口合同 23 项、50 个断言；Spec 独立复跑 JSON 合同 14 项、32 个断言及前端单规格 1 项，并核对旧表单协议和领域实际基准 SKU 路径。新增场景范围、严格类型、原权限、普通字段过滤及测试替身隔离均已核对。

### 尚未验证与后续建议

本次修改尚未上传服务器，需部署后复验原单规格建档及当前任务自动选用；尚未验证线上商品创建成功。此前全量 973 项、19,101 个断言通过发生在本次 Validator 修复之前；本次修复后仅宣称上述针对性验证与独立双轴复审通过，不将其扩张为全量或线上完整链路通过。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-17 | 财务任务同页建档与真实接口验收 | 默认单规格商品保存被拒绝“商品维度不能为空” | 已有数据库用例直接调用领域保存，未验证真实请求经过新增 Validator 后是否仍保持合法空数组契约。 |

## PIT-0101：业务主体名直接进入建档白名单，漏掉账户任务的本页入口

日期：2026-10-17（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / tdd`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：财务同页任务实施中，按全部业务策略审查首次无档案路径；确认类型命名映射缺口，建立公开业务接口回归后返回整体构建与真实接口验收。

- 状态：防护中（本地防线已验证，独立复审及线上原路径待完成）
- 首次发生：2026-10-17
- 最近发生：2026-10-17
- 复发次数：0
- 适用范围：`FinanceBusinessLogic::options()` 的 `master_create_kinds`，全部 `subject = account` 的财务任务。
- 相关问题：PIT-0100 属于 JSON 请求过滤改变类型，本项属于业务枚举命名未映射，根因不同。

### 触发场景

门店尚无资金账户时进入互转转出、到账、返还、账户月末核对、在途核对或现金短款任务。页面需要提供本页新建资金账户，但接口返回的 `master_create_kinds` 没有 `finance_account`，用户无法在当前任务补齐所需账户。

### 根因

业务策略使用 `subject = account` 表示资金账户主体，建档接口使用 `finance_account` 表示档案类型。`options()` 把前者直接交给后者的白名单过滤，导致被删除。发生资金流入／流出的任务又由 `direction` 偶然补上账户入口，掩盖了 `direction = none` 的六种遗漏。原测试没有枚举全部账户主体策略的首次空档案路径。

### 错误做法

直接复用两个边界中同义但不同名的枚举值；用资金流向推断全部建档依赖；只验证已有账户后的业务动作而遗漏首次补档案。

### 正确做法

在生成建档能力时把 `account` 显式映射为 `finance_account`，继续由原 `FinanceAccess::owner()` 过滤入口。账户创建仍由原 `FinanceSetupLogic::saveAccount()` 的最高权限校验执行，业务策略、确认权限及资金动作均不改变。

### 防线与已验证的事实

- 自动化防线：`tests/unit/FinanceBusinessMasterOptionsTest.php` 经真实公开 `catalog()`、`options()` 和账户保存授权入口检查；数据库边界仅提供空门店只读结果，拒绝未列举操作，不执行 SQL。
- 目录覆盖：公开目录共 80 种任务；所有七种账户主体由策略数据提供器枚举，互转与核对任务不依赖偶然的资金方向。
- 红测：9 项、39 断言中 6 项失败，见 `.scratch/inline-master-20261017/master-options-red.log`。
- 绿测：9 项、45 断言全部通过，见同目录 `master-options-green.log`；覆盖非老板仅有准备权限时不能建账户、不能获得老板确认权限。
- 两个新增／修改 PHP 文件语法检查通过。修改前 `FinanceBusinessLogic.php.before` 快照保留在同目录，未覆盖既有脏改。

### 尚未验证与后续建议

需要整体独立复审，并在同步 PHP 后从真实前端互转和核对任务验证本页新增账户入口；本地公开接口回归不代表已上线或完整记账链路通过。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-17 | 财务任务同页完成 | 全目录检查发现六个无资金方向的账户任务缺建档入口 | 建档白名单未映射业务主体别名；原用例依赖已有账户或资金方向兜底。 |

## PIT-0100：请求过滤改变 JSON 标记类型，直调领域层的测试遗漏真实入口

日期：2026-10-17（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / diagnosing-bugs`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）、`Matt Pocock / tdd`（由防护流程调用）、`Matt Pocock / code-review`（由防护流程调用）。
- 说明：原任务是前端连接真实接口后的业务验收；在期初暂存和保存入口确认根因，建立请求边界回归后返回线上验收。发布和原路径复验仍受环境限制。
- 2026-11-20 采购补记由 `Matt Pocock / ask-matt`（用户指定）进入故障诊断，沿用本条的诊断、防护、测试与复审流程。
- 2026-11-21 待定退货补记由 `Matt Pocock / ask-matt`（用户指定）进入 `diagnosing-bugs`，实施使用 `Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / prevent-repeat-pitfalls` 和 `Matt Pocock / code-review`。

- 状态：防护中（含采购收回入口的本地防线已验证，线上原路径待复验）
- 首次发生：2026-10-16
- 最近发生：2026-11-21
- 复发次数：3
- 适用范围：`FinanceSetupController::saveOpeningItem()`、`FinanceBusinessController::action()` 和 `preview()`、`WorkforceController::saveEmployee()`、`PurchasePlanController::recall()`
- 相关问题：无相同根因记录；PIT-0074 同属真实 HTTP 入口覆盖问题，但根因为路由优先级，不合并。

### 触发场景

真实小程序在期初准备中发送 JSON `editing_draft: true` 暂存未选账户的输入，再进入新增账户页；或者发送 `entry_contract: 2` 保存老板核对的账户余额。线上分别返回“对象不存在、不属于当前门店或不是主客户”和“请填写期初来源标识和核对依据，不补造历史交易”。日常财务 `continue_later` 使用同类布尔契约，本地请求入口也可复现类型丢失；该日常路径尚未在线上走到。

2026-10-17 同页建档继续验收时，真实 `Request → WorkforceValidate → 路由 Controller → WorkforceLogic` 合同再次确认：JSON `mobile_unknown: 1` 为历史人员明确选择手机号未知，但过滤后失去整数身份，被错误拒绝为“员工姓名和手机号不能为空”。此项在本地请求入口确认，尚未声称线上复现或建档成功。

2026-11-20 收回旧采购单时，小程序发送的两个确认布尔值均为 `true`，接口仍返回“请确认采购员已停止旧指令”。本地用相同 JSON 复现，控制器读取后把两个确认值都转成了字符串 `'1'`。

2026-11-21 待定货物已核对原到货并填写 105 斤，线上三次预览仍提示核对供应商、仓库与原到货。真实请求的嵌套 `payload.pending_source_confirmed` 为整数 `1`，Request 默认过滤将它转成字符串。此前验证停在来源选择，现有领域预览测试直接使用 PHP 整数，已存在的财务请求测试只覆盖顶层提醒字段。

### 根因

`app/Request.php` 的默认递归 `trim` 将 JSON `true`、`false`、整数 `2` 分别转换为 `'1'`、`''`、`'2'`。期初控制器严格比较编辑标记，导致暂存错误走正式行保存；领域层严格比较整数契约，导致新版录入错误走旧资料要求。日常财务的 `is_bool(continue_later)` 同样无法接受被过滤后的字符串。既有测试直接调用 Logic，绕开了真实 Request 和 Controller。

同一过滤也把员工的整数 `mobile_unknown: 1` 转成字符串 `'1'`，不满足领域层 `=== 1`。已有历史员工用例直接调用 `WorkforceLogic::saveEmployee()`，未经过 Validator 取得的过滤参数，因而原防线未覆盖这条员工入口。

### 错误做法

只凭领域层绿色测试认定 HTTP 契约正确；用 `(int)` 或宽松布尔转换把无效输入提升成有效标记；关闭全局过滤；在前端伪造旧来源和核对依据绕过错误。

### 正确做法

在控制器边界仅恢复原始 `entry_contract`（顶层及编辑表单）、`continue_later`、员工保存动作的 `mobile_unknown` 类型，保留领域层严格校验；编辑分发只识别明确列举的启用值。普通文本仍走原过滤器，租户、权限、版本和持久化规则不变。

采购收回在请求边界恢复 `old_instruction_stopped`、`paper_recovered`、`owner_exception` 的原始 JSON 类型。每项确认只在收到布尔 `true` 时成立。无法收回纸单时还须核验最高权限并填写作废原因。

财务预览和操作从原始请求恢复嵌套退货核对值。生成财务单据及返回已有请求回执前校验原始标记，避免 JSON 把浮点 `1.0` 转为确认整数 `1`。未核对的待退草稿可稍后继续，转待确认时校验，实际退走时仍按数据库资料复核来源和数量。

### 防线与已验证的事实

- 自动化防线：`tests/unit/FinanceOpeningRequestContractTest.php`、`tests/unit/FinanceBusinessRequestContractTest.php` 经真实 `app\Request` 和实际路由包装控制器分发，覆盖未选对象暂存、未知金额、新版契约、非法类型、舍弃命令及普通文本过滤。测试进程内的派发记录器在领域持久化前停止，不访问数据库。
- 红测：保留修复前两个控制器快照，以 `.scratch/live-controller-fix-20261016/red-bootstrap.php` 加载后运行新增回归，37 项、54 断言、20 项失败，见同目录 `root-before-red.log`。没有临时覆盖工作树业务文件。
- 绿测：当前代码连同原路由契约为 38 项、83 断言全部通过，见 `root-green.log`；本次 4 个 PHP 文件语法检查通过。
- 员工入口新增防线：`tests/unit/WorkforceEmployeeRequestContractTest.php` 执行真实请求、Validator、路由控制器和员工领域校验；仅在数据库事务调用边界记录闭包输入并停止，不执行 SQL。先得到 1 项失败（`workforce-red.log`），修复后 12 项、43 断言通过（`workforce-green.log`），覆盖严格整数标记、非法字符串／布尔／浮点／数组、普通字段过滤及历史人员禁止绑定账号或授予权限。日志与原文件 `.php.before` 备份位于 `.scratch/inline-master-20261017/`。
- 2026-10-17 扩展复验：三类财务请求边界、原期初路由、员工实际入口及原员工／工序 Validator 合计 56 项、132 断言通过（`request-contracts-green.log`）；新增控制器改动及员工合同测试的 PHP 语法检查通过。三个上传源文件逐一校验 ZIP 内 SHA256 后组成 `.scratch/inline-master-20261017/真实接口修复-3个PHP-20261017.zip`，原两文件包保留。
- 独立复审：规范（Standards）0 项发现，需求（Spec）0 项发现；不以派发测试冒充真实持久化或完整业务链路通过。
- Codegraph：对已有索引完成增量同步，最终 CLI 返回 `[OK] Index is up to date`；快照保留为 `.php.before`，不作为当前业务实现入索引。
- 线上原复现：`BeiMi-uniapp/.scratch/live-interface-20261016/live-create-master-red.log` 保留测试门店 4 的失败。本次真实建成的账户 ID 2 不等于期初余额保存成功。
- 采购收回回归覆盖 `tests/unit/PurchaseReadHttpContractTest.php` 的实际 JSON 请求、路由、登录中间件、控制器和隔离数据库。正常收回在修复前复现停单提示，修复后保留桂鱼已买和已核实满足的 50 条，仅释放桂鱼 150 条、鲈鱼 110 斤，已发纸单作废，同一原请求重试返回相同结果。用例也覆盖缺失或非布尔确认、普通采购调度员越权作废以及最高权限人员的作废原因校验。
- 待定退货回归扩展现有请求契约测试，真实 Request 和控制器在修复前出现 3 条整数被拒的断言失败，修复后 14 项、110 断言通过。最终主工作流在隔离库通过 125 个断言，覆盖预览回滚、草稿与提交、无效标记重放和实际退走只扣一次。前端退货测试 71 项通过，使用真实请求构造验证发送字段和失败后的输入保留。

### 尚未验证与后续建议

三个控制器尚未由本任务同步到服务器。宝塔所在 QQ 浏览器的 Computer Use 访问被工具拒绝，项目内未发现现成 SSH/SFTP 发布配置。待覆盖控制器后，从原账户暂存、同页新建档案选用、历史人员手机号未知及未知金额保存继续，再完成期初确认与稍后继续提醒全链路；在原路径复验前保留“防护中”。

采购收回的本地回归使用隔离测试库，线上修复结果待发布后复验。

待定退货已部署并复验原页面。105 斤桂鱼的真实预览通过，重新读取线上待退仍为 105 斤、实际退离事实为零。微信开发者工具停在最终确认前，真实数据上的正式退货未执行。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-16—2026-10-17 | 真实接口完整业务验收 | 期初账户暂存和新版保存均失败；同根因影响日常提醒布尔契约 | 测试绕开 Request 的默认过滤和控制器分发，未覆盖线上 JSON 类型经过框架后的变化。 |
| 2026-10-17 | 财务同页任务与同页建档 | 明确选择历史人员手机号未知，在真实请求入口仍被拒绝 | 原员工用例直接调用 Logic；现新增真实 Request、Validator、路由 Controller 和 Logic 的回归防线。 |
| 2026-11-20 | 收回旧采购单 | 两项确认都已勾选，仍报未确认采购员停单 | 原采购收回测试直接传递 PHP 布尔值，采购 HTTP 回归只覆盖读取入口。现从真实收回路由验证布尔确认与采购结果。 |
| 2026-11-21 | 待定货物登记实际退走 | 105 斤桂鱼已选中并核对原到货，预览仍拒绝 | 请求契约只覆盖顶层标记，领域测试绕过请求过滤，现场首次验收未进入预览。扩展嵌套标记回归及隔离业务验证。 |

## PIT-0098：首次实物零数量通过准备检查但不满足库存写入原语

日期：2026-10-15

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（本次开发及自动防护流程调用）。
- 说明：独立审核已确认根因，原任务补行为防线；验证后返回首次记账准备最终验收。

- 状态：已防护
- 首次发生：2026-10-15
- 最近发生：2026-10-15
- 复发次数：0
- 适用范围：首次实物登记和既有零库存承接
- 相关问题：无相同业务根因记录

### 触发场景与根因

准备层允许首次 quantity=0/amount=0，库存入库原语只接受正数量，直到最终确认才出现笼统失败。

### 错误做法与正确做法

FinanceOpeningAssets 在提交前给具体阻断；FinanceOpeningInventory 确认时再次保护正数量，不放宽全局入库原语。已有系统零余额走承接路径，继续允许0/0。

### 防线及已验证的事实

FinanceOpeningWorkflowTest 的 zero_first_physical_inventory 红测缺少阻断；owner-review-inventory-zero-green.log 为1项28断言通过，existing_zero_inventory 用例验证旧0/0仍可启用。 自动化防线位于 tests/unit/FinanceOpeningWorkflowTest.php；仅隔离测试数据库，未执行生产写入。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-15 | 首次记账准备独立审核返修 | 原行为用例未覆盖本条边界及完整恢复状态。 |

## PIT-0099：移除已保存期初行时保留其未完成编辑造成孤立草稿

日期：2026-10-15

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（本次开发及自动防护流程调用）。
- 说明：独立审核已确认根因，原任务补行为防线；验证后返回首次记账准备最终验收。

- 状态：已防护
- 首次发生：2026-10-15
- 最近发生：2026-10-15
- 复发次数：0
- 适用范围：准备页已保存行移除和服务端 _editors
- 相关问题：无相同业务根因记录

### 触发场景与根因

旧移除只删除行与明细，没有清除引用该 id 的未完成编辑；刷新会恢复已删除行的编辑，继续阻挡启用或表达替换。

### 错误做法与正确做法

复用 removeOpeningItem 的权限、版本、draft状态和审计；只清除同类别且 id 匹配的编辑，不清除其他未完成输入。新版按钮明确区别于放弃未完成输入。相关待摊义务仍保留并由关联检查阻断。

2026-10-24 当前模板契约调整：用户要求删除后保留未保存原稿、原记录 ID 和冲突证据，只能明确放弃或另存为新记录。上述“自动清除匹配编辑”的旧处置已由新契约取代，不再作为当前要求。服务端暂存新增服务器确认的 `base_item`／`base_version`；重复暂存保留原基线，只有 `rebase_version` 显式匹配当前版本才重建。移除保留编辑，旧 ID 不能保存成记录；明确 `clear` 或本人成功保存才清除当前稿，未解决稿继续阻挡核清。不得把保留原稿理解为自动复活已删除记录。

### 防线及已验证的事实

owner-review-removal-back-red.log 为 receivable 编辑仍存在；owner-review-note-removal-back-green.log 中2项25断言通过；新增边界用例另验证越权、已提交、待摊关联及汇总替换。 自动化防线位于 tests/unit/FinanceOpeningWorkflowTest.php；仅隔离测试数据库，未执行生产写入。

当前防线更新为 `test_removing_saved_opening_preserves_its_editor_until_explicit_discard_or_save_as_new`、`test_editor_retains_server_baseline_across_other_actor_changes_and_explicitly_rebases` 及真实 HTTP 的 `test_remote_change_and_delete_preserve_original_draft_and_never_resurrect_deleted_item`。旧日志仅代表当时契约，不能当作当前恢复流程已验证。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-15 | 首次记账准备独立审核返修 | 原行为用例未覆盖本条边界及完整恢复状态。 |


## PIT-0097：测试夹具按文件名重放已执行的增量迁移

日期：2026-10-15

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（本次开发及自动防护流程调用）。
- 说明：首次记账准备开发的全量回归暴露夹具问题；防护后返回最终验收。

- 状态：已防护
- 首次发生：2026-10-15
- 最近发生：2026-10-15
- 复发次数：0
- 适用范围：`FinanceFundsWorkflowTest::setUp` 的财务迁移夹具
- 相关问题：PIT-0002（测试库结构准备问题，根因不同）

### 触发场景与根因

资金测试每次准备时通过 `*finance*.sql` 重放迁移，旧文件以幂等建表为主。新增 `finance_draft_continuation` 是由正式迁移历史控制的一次性 ALTER；前序测试已创建 `resume_requested` 列时，夹具再次执行 ALTER，12 个测试在业务断言前报重复列错误。

### 错误做法与正确做法

不能把所有迁移当作可任意重复执行的建表脚本，也不能为测试修改生产迁移历史。该夹具仅在目标列尚不存在时执行这条增量迁移；其他迁移及业务断言保持原样。正式发布继续通过既有迁移执行器管理历史。

### 防线及验证

- 自动化防线：`tests/unit/FinanceFundsWorkflowTest.php` 针对该迁移查询实际目标列，避免共享测试库中的重复 ALTER。资金测试自身每次 `setUp` 都会再次经过该分支。
- 红测证据：`.scratch/owner-backend-full.log` 中 12 项重复列错误。
- 绿测证据：`.scratch/owner-backend-relevant-final.log`，资金、期初、默认资料、设备余款、员工及待办相关 99 项、1,398 个断言通过。
- 验证边界：仅隔离测试库；没有执行生产迁移，也没有改成吞掉所有 SQL 错误。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-15 | 首次记账准备开发验收 | 文件名通配夹具默认迁移可重入，没有覆盖一次性新增列迁移。 |

## PIT-0096：用纸票准备历史判断采购计划已经存在

日期：2026-10-10

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / tdd`（流程调用）
  - `Matt Pocock / code-review`（流程调用）
- 说明：采购票已打印但缺失计划的兼容诊断及回归防线；完成后返回本任务验证和交付。

- 状态：已防护
- 首次发生：2026-10-10
- 最近发生：2026-10-10
- 复发次数：0
- 适用范围：`FulfillmentTaskLogic::printData` 中的缺货采购计划准备
- 相关问题：前端 PIT-0085（采购计划列表返回后不刷新，根因不同）

### 触发场景与根因

旧版本已经生成并打印采购工票，未创建 `purchase_plan_source`。现有自动建计划只在 `preparedCopies === 0` 时执行，纸票历史因此阻止真正缺失的计划被补建。首次打印测试保护新数据，没有覆盖旧票与计划历史不一致的存量状态。

### 错误做法与正确做法

不能把纸票存在当作采购计划存在。仍有真实缺货、且该任务从未关联采购计划时，打印准备可幂等归集计划来源；已存在任何计划来源历史时保留原终止或完成事实，不因补打自动创建替代计划。缺口已补足的旧票允许正常补打，但不生成无需求采购计划。原来源显式重建仍须通过采购计划管理接口和权限校验。

### 防线

- 自动化防线：`PurchasePlanTest::test_legacy_printed_purchase_recovers_only_remaining_shortage_when_reprinted` 在隔离数据库模拟有纸票、无计划的旧数据，通过打印准备与计划列表公开逻辑验证仍缺货时补建、缺货补足时不建计划。
- 既有防线：`test_first_purchase_print_prepares_one_plan_and_reprint_does_not_duplicate_source` 保留首次生成、补打不重复、终止后不复活断言。
- 事务边界：沿用打印准备事务和采购计划的租户、仓库、SKU、批次范围及活动计划幂等约束。

### 已验证的事实

原旧票复现失败：计划列表 `0 !== 1`。修复后边界复现进一步发现缺货补足时返回“只能选择仍有缺口的库存不足采购任务”；增加实时缺口判断后两个数据集均通过。完整采购计划套件 8 项、115 条断言通过，PHP 语法检查通过。

相关履约打印与纸票回归 9 项、157 条断言通过；双轴复核最终 Standards 及 Spec 均无剩余确定问题。

### 尚未验证或受环境限制的事项

以上是隔离测试库的代码行为证据；没有查询或修改本次用户线上票据，没有部署本次 PHP 变更，不能写成正式环境已经补建。

### 后续建议

发布后核对旧采购票仍有缺货且没有计划历史。已有终止记录应由有权限人员明确选择新的采购安排，不能批量自动复活历史计划。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-10 | 采购票已打印但采购计划不可见 | 首次打印与终止回归默认纸票和计划同时产生，未模拟旧版已打印无计划。 |

## PIT-0091：路由检查只检查已声明项，遗漏前端正在调用的业务入口

日期：2026-10-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / ask-matt`（用户指定）
  - `Matt Pocock / grill-with-docs`（路由调用）
  - `Matt Pocock / grilling`（流程调用）
  - `Matt Pocock / domain-modeling`（流程调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
- 说明：履约工序全链路审查留档；本轮完成事实核查和复现，记录供统一修复使用，尚未实施防护。

- 状态：已防护
- 首次发生：2026-10-09
- 最近发生：2026-10-09
- 复发次数：0
- 适用范围：采购计划全部接口、加工称重接口与 JXC 公开路由
- 相关问题：PIT-0016（公开适配器缺失，根因不同）；前端 PIT-0005（调用已退役契约，根因不同）

### 触发场景与根因

前端已有采购计划六个入口和 customer_report/processing_weights，内部实现及公开控制器也存在，但 app/api/route/jxc.php 没有注册这七条路由。既有路由检查仅从已写出的路由枚举控制器，不能发现完全遗漏的路由。

### 错误做法与正确做法

不能以 Logic、控制器存在或已声明路由检查通过证明页面可达。公开契约应同时核对客户端实际调用的路径、HTTP 方法、框架分派、控制器动作与认证边界。

### 防线与验证

- 已验证事实：前端 79 个 JXC 常量入口中 7 个缺失；七条路径经本地真实 ThinkPHP dispatch 和线上无 token 请求均为 HTTP 404。任务看板、打印准备和自送确认对照路由返回 HTTP 200 的缺 token JSON。现有 route_controller_contract 24 个控制器通过，既有两项路由测试 69 断言通过。
- 尚未验证或受环境限制的事项：未执行线上带登录态的业务写入；七条路由尚未补齐，线上问题仍在。
- 后续建议／自动化防线：统一补齐路由并加入可随客户端入口变化的完整契约清单及实际分派回归；保留未授权请求拒绝检查，避免仅增加控制器文件存在性断言。
- 原任务恢复位置：返回本轮全工序审查的汇总处理阶段；这条记录和失败用例不代表缺陷已修复。

### 2026-10-10 续修验证

`app/api/route/jxc.php` 已补齐七条公开业务路由；`FulfillmentPublicRouteTest` 同时检查客户端路径对应的路由声明与真实 ThinkPHP 未授权分派，8 个入口（另含打印恢复入口）共 32 项断言通过。线上仍需部署新代码后复验，不能把本地通过写成线上已修复。本轮续修实际使用 `Matt Pocock / implement` 与 `Matt Pocock / tdd`。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-09 | 履约工序全链路审查 | 仅测试已知路由及内部业务逻辑，没有把新增公开入口加入路由分派覆盖。 |

## PIT-0092：明细减量沿用整行数量，破坏加工分组与各工票数量

日期：2026-10-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / ask-matt`（用户指定）
  - `Matt Pocock / grill-with-docs`（路由调用）
  - `Matt Pocock / grilling`（流程调用）
  - `Matt Pocock / domain-modeling`（流程调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
- 说明：履约工序全链路审查留档；本轮完成事实核查和复现，记录供统一修复使用，尚未实施防护。

- 状态：已防护
- 首次发生：2026-10-09
- 最近发生：2026-10-09
- 复发次数：0
- 适用范围：FulfillmentChangeLogic::reduce 与 FulfillmentTaskLogic::applyItemContentChange
- 相关问题：PIT-0082（新分组模型的下游夹具漂移）

### 触发场景与根因

含加工分组的报货沿用旧整明细减量入口；代码把整行 target_base_qty 写入该明细的每一张任务票，却没有同步 customer_report_processing_group 的数量。

### 错误做法与正确做法

不能把整行目标数量广播给不同加工分组或采购缺口任务。减量必须明确受影响的分组和数量，并在同一事务内保持明细、分组、任务、预留和来源关联一致。

### 防线与验证

- 已验证事实：隔离 MySQL 3307 中，10 件分为 7＋3，减至 8 后明细为 8、分组仍为 7＋3、两张工票均为 8。复现保留在 .scratch/AuditFulfillmentProcessConsistencyTest.php 的 test_reducing_grouped_item_keeps_group_and_ticket_quantities_consistent，断言失败于第 66 行。
- 尚未验证或受环境限制的事项：这是直接调用现存变更入口的行为复现；新 V2 页面动作入口另受 PIT-0094 阻断。未自行选择分组减量分摊规则，未修改业务代码。
- 后续建议／自动化防线：把复现迁入正式回归，补按分组减量及采购缺口任务的断言；统一修复时让用户指定受影响分组，禁止未定义的自动平均分摊。
- 原任务恢复位置：返回本轮全工序审查的汇总处理阶段；这条记录和失败用例不代表缺陷已修复。

### 2026-10-10 续修验证

减量请求现在携带受影响的 `processing_group_id`；多组未指定时拒绝，事务内同步明细、该分组和各工票的计划数量。正式回归 `FulfillmentProcessConsistencyTest` 覆盖 7＋3 减至 8、遗漏分组拒绝及工票数量一致。本轮续修实际使用 `Matt Pocock / implement` 与 `Matt Pocock / tdd`。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-09 | 履约工序全链路审查 | 原减量纸票测试主要采用旧单组夹具，没有验证分组总量及各工序票数量。 |

## PIT-0093：任务重同步未过滤明细终态，使未交货任务重新激活

日期：2026-10-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / ask-matt`（用户指定）
  - `Matt Pocock / grill-with-docs`（路由调用）
  - `Matt Pocock / grilling`（流程调用）
  - `Matt Pocock / domain-modeling`（流程调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
- 说明：履约工序全链路审查留档；本轮完成事实核查和复现，记录供统一修复使用，尚未实施防护。

- 状态：已防护
- 首次发生：2026-10-09
- 最近发生：2026-10-09
- 复发次数：0
- 适用范围：FulfillmentTaskLogic::syncForReport、upsertTask 与未交货后的同单同步
- 相关问题：无

### 触发场景与根因

markUndelivered 取消明细任务后，syncForReport 仍遍历所有未软删除明细而未排除 undelivered；upsertTask 又允许将同一来源键的 cancelled 任务改回 printable。其他明细的到货补缺会重同步整单。

### 错误做法与正确做法

不能只在未交货动作当下取消任务。派生任务同步必须尊重来源明细终态，合法新需求应使用明确的新来源身份。

### 防线与验证

- 已验证事实：隔离库真实报货中，A 明细设为未交货后活动任务为 0；随后同单重同步，A 仍为 undelivered，但原任务变为 printable，活动任务为 1。临时审计回归断言失败于 .scratch/AuditFulfillmentProcessConsistencyTest.php:96。
- 尚未验证或受环境限制的事项：未运行线上重同步；未修改同步实现。复现直接执行真实同步函数，未额外完整操作采购到货 UI。
- 后续建议／自动化防线：增加未交货后其他明细补缺／重复同步的回归，并按来源终态生成 desired 集合；同时核对整单取消、已完成和补报边界。
- 原任务恢复位置：返回本轮全工序审查的汇总处理阶段；这条记录和失败用例不代表缺陷已修复。

### 2026-10-10 续修验证

`syncForReport` 跳过已标记未交货的明细及 `fulfilled_undelivered` 整单。正式回归分别在同单另一明细仍有效、整单均未交货时重同步，确认原工序及送货任务不复活。本轮续修实际使用 `Matt Pocock / implement` 与 `Matt Pocock / tdd`。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-09 | 履约工序全链路审查 | 既有测试只验证未交货动作当下的取消结果，没有继续执行正常任务同步。 |

## PIT-0094：新任务取消旧结算标识后，履约变更动作仍依赖该标识

日期：2026-10-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / ask-matt`（用户指定）
  - `Matt Pocock / grill-with-docs`（路由调用）
  - `Matt Pocock / grilling`（流程调用）
  - `Matt Pocock / domain-modeling`（流程调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
- 说明：履约工序全链路审查留档；本轮完成事实核查和复现，记录供统一修复使用，尚未实施防护。

- 状态：防护中
- 首次发生：2026-10-09
- 最近发生：2026-10-09
- 复发次数：0
- 适用范围：新 V2 报货的减量、未交货及异常处理入口
- 相关问题：无

### 触发场景与根因

新生成任务的 is_settlement_task 均为 0，但 settlementTaskIdsForItems 仍用 is_settlement_task=1 找减量／未交货的主处理任务。于是有 task.control 的管理员也没有任何允许的动作。V2 交付同时拒绝用旧 loss_weight／remaining_action=undelivered 代替子组异常事实。

### 错误做法与正确做法

领域模型替换旧结算任务时必须同步迁移动作资格。不能仅移除旧标识而保留以其为授权锚点的按钮投影，也不能直接开放尚未适配新子组模型的旧写接口。

### 防线与验证

- 已验证事实：新增隔离红测确认 quantity_contract_version=2、has_task_control=true，已生成备货与整单交付 2 项任务；reduce_allowed_tasks 和 undelivered_allowed_tasks 均为 0，阻断原因均为“请从该商品的主处理任务操作”。单独运行 1 test / 10 assertions / 1 failure，失败行 141。
- 尚未验证或受环境限制的事项：未设计或实现 V2 子组减量、损耗和未交货事实模型；不能把直接调用旧 API 视为 V2 异常闭环已可用。
- 后续建议／自动化防线：统一定义可操作的明细／子组身份，迁移服务端动作投影和前端入口；加入真实 V2 报货、合法权限、异常操作、纸票及库存一致性的端到端回归。
- 原任务恢复位置：返回本轮全工序审查的汇总处理阶段；这条记录和失败用例不代表缺陷已修复。

### 2026-10-10 续修进展

动作投影已按每个加工分组的首张任务授予入口；正式回归验证 V2 管理员可看到减量和整行未交货动作。运输中的 V2 子组损耗及部分未交货仍缺独立实物事实模型，保持“防护中”，不可把旧重量字段直接套用到 V2。本轮续修实际使用 `Matt Pocock / implement` 与 `Matt Pocock / tdd`。

用户于 2026-10-10 确认过渡规则：运输中损坏或未交付的 V2 子组保留待核实，现场确认后再处理。交付端改为逐组主动选择；未选子组不进入本次交付 payload，服务端拒绝新请求省略子组 ID，不能以旧 `loss_weight`／`remaining_action=undelivered` 自动扣库存或成本。全部待核实则不提交交付事件；部分实际交付可在交接说明中记录异常。正式异常去向、损耗归责及成本处理仍需独立事实模型和回归，因此本 PIT 继续保持“防护中”。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-09 | 履约工序全链路审查 | 旧动作测试绕过新的公开投影，或仍采用 is_settlement_task=1 的历史夹具。 |

## PIT-0095：工票打印准备无可恢复身份，响应丢失后留下无法继续的待回执

日期：2026-10-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / ask-matt`（用户指定）
  - `Matt Pocock / grill-with-docs`（路由调用）
  - `Matt Pocock / grilling`（流程调用）
  - `Matt Pocock / domain-modeling`（流程调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
- 说明：履约工序全链路审查留档；本轮完成事实核查和复现，记录供统一修复使用，尚未实施防护。

- 状态：已防护
- 首次发生：2026-10-09
- 最近发生：2026-10-09
- 复发次数：0
- 适用范围：FulfillmentTaskLogic::printData 与小程序工票打印准备
- 相关问题：PIT-0027（销售单打印已有可恢复准备方案，原根因是计数身份）

### 触发场景与根因

printData 先持久化 pending 日志；客户端仅在收到响应后保存 print_log_id。准备响应丢失时，服务端已有 pending，本地没有编号，后续准备又因上一张回执未确认被拒绝。当前入口缺少准备幂等键与按授权恢复 pending 的查询路径。

### 错误做法与正确做法

不能依赖客户端收到服务器生成编号才获得恢复身份。打印准备应使用请求前持久化的稳定身份，并支持授权恢复；回执重传不能重新发送硬件打印。

### 防线与验证

- 已验证事实：代码路径确认后端先写 pending 并拒绝新的准备（FulfillmentTaskLogic.php:715），前端在响应之后才保存编号（sub-tasks/list/index.vue:1896）；详情只提供已发出的副本，未提供该 pending 恢复入口。
- 尚未验证或受环境限制的事项：尚未用真实数据库和网络丢包动态复现本项；本条为静态路径确认，状态保持防护中，不记为修复或回归通过。
- 后续建议／自动化防线：增加准备成功但响应丢失的回归，再补稳定幂等键和待回执恢复接口；借鉴销售单打印方案但保留工票自己的授权和副本身份。
- 原任务恢复位置：返回本轮全工序审查的汇总处理阶段；这条记录和失败用例不代表缺陷已修复。

### 2026-10-10 续修验证

新 `pending_print` 入口按租户、任务和权限恢复唯一待确认日志；客户端在准备前和准备响应失败后查询，先让操作员核实出纸并上传原回执，再允许后续打印。数据库回归验证查询返回已持久化编号；小程序模拟“响应丢失”验证仅上传原回执、不触发第二次硬件打印。真实蓝牙断线与线上部署仍待复验。本轮续修实际使用 `Matt Pocock / implement` 与 `Matt Pocock / tdd`。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-09 | 履约工序全链路审查 | 现有用例覆盖收到准备结果后的硬件失败和回执重传，没有覆盖准备响应本身丢失。 |

## PIT-0090：测试动态改表后沿用 ORM 已缓存的字段元数据

日期：2026-10-04

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / implement`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `Matt Pocock / tdd`（防护工作流调用，在现有测试入口复现并修复）
  - `Matt Pocock / code-review`（实现工作流要求的双轴审查）
- 说明：本条记录仅覆盖生鲜数量改造全套回归中发现的测试元数据缓存问题。原任务锚点为 `implement` 的最终验证；防护完成后继续功能回归、构建与索引同步。

- 状态：已防护
- 首次发生：2026-10-04
- 最近发生：2026-12-17
- 复发次数：1
- 适用范围：同进程临时增删字段或使用同名临时表替换测试数据的 ThinkORM 集成测试
- 相关问题：PIT-0002（遗漏实际迁移）、PIT-0003（数据库静态连接污染）；二者与本条根因不同

### 触发场景

全套测试的前置用例已查询 `la_user_session` 字段，随后 `TenantClosureWorkflowTest` 临时添加 `terminal`。数据库实际已有该字段，但同一 ORM 连接仍持有旧字段列表，导致租户注销测试插入会话失败；仅单独运行该类可能无法复现。

`PlatformOperationScopeTest` 用同名临时表遮蔽 `la_tenant_admin` 时也会触发同一问题。临时表已包含 `disable_before_recycle`，恢复店铺时 ORM 仍按先前查询正式测试表得到的字段列表检查更新。

### 根因

原测试只执行 `ALTER TABLE`，未刷新 ThinkORM 连接的字段元数据。实际表结构变化不会自动使当前连接已缓存的 schema 失效。

### 错误做法

通过直接 SQL 确认字段存在，就认定同进程 ORM 已识别新字段；只单独运行测试类，未模拟先读 schema 后改表的顺序。

### 正确做法

临时 DDL 完成后调用 `Db::connect()->getSchemaInfo('la_user_session', true)` 强制刷新元数据。清理阶段删除临时字段后同样刷新，避免旧字段信息影响后续用例。

### 防线

- 自动化防线：`tests/unit/TenantClosureWorkflowTest.php` 在改表前预读字段列表，改表并刷新后通过 ORM 断言 `terminal` 可见，稳定覆盖全套测试的缓存前置条件。
- 自动化防线：`tests/unit/PlatformOperationScopeTest.php` 在创建同名临时表前预读 `la_tenant_admin`，创建后刷新元数据并验证新字段可见，再验证店铺恢复。清理临时表后再次刷新该表的元数据。
- 生命周期防线：测试仅删除由自身添加的字段，并在清理后刷新元数据。

### 已验证事实

新增预热与断言、尚未刷新时，测试稳定在 `terminal` 字段断言失败；加入强制刷新后，`TenantClosureWorkflowTest` 的 10 项测试、58 项断言通过。标准审查确认刷新参数覆盖当前连接及外部 schema 缓存路径。

在 `127.0.0.1:3307` 隔离库先读取正式测试表，再创建同名临时表。直接 SQL 查到 `disable_before_recycle`，ORM 字段列表仍缺失。强制刷新后 ORM 查到该列，店铺恢复用例通过。

### 尚未验证

该防线覆盖本测试类的临时字段生命周期，并未逐一审计所有历史测试中的动态 DDL。它不代表生产数据库已执行任何迁移。

### 后续建议

新增需要临时改表的测试时复用“预读、DDL、强制刷新、ORM 断言、清理后刷新”的顺序；若再次出现同类缓存根因，更新本条记录。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-04 | 生鲜称重采购与多单位销售 V2 | 全套测试中的租户注销用例报字段不存在 | 原测试未模拟已缓存 schema，临时 DDL 后也未刷新元数据。 |
| 2026-12-17 | 秤星发布前 PHP 快验 | 平台店铺恢复报 `fields not exists:[disable_before_recycle]` | 店铺恢复测试的同名临时表尚未执行租户注销测试已验证的刷新步骤。 |

## PIT-0089：复制主数据时遗漏其关联业务聚合

日期：2026-10-04

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / tdd`（用户确认公开接口测试边界）
  - `Matt Pocock / implement`（实现、验证与提交工作流）
  - `Matt Pocock / code-review`（实现工作流要求的双轴审查）
- 说明：云端商品加载只复制商品主记录与别名，遗漏通用维度、选项和有效 SKU 组合；本记录保留关联聚合复制边界及验收限制。

- 状态：防护中
- 首次发生：2026-10-04
- 最近发生：2026-10-04
- 复发次数：0
- 适用范围：`POST /goods/cloud/load` 及以后所有“模板／云端主数据 → 租户主数据”的复制流程
- 相关问题：无

### 触发场景

租户从公共云端商品库加载商品。云端模板在 `tenant_id=0` 的通用维度表中包含自定义维度、选项与已启用 SKU 组合，但本地商品只得到 `goods`、别名和基准 SKU，详情读取为空后退回旧“品质／规格”兼容区。

### 根因

加载服务把“商品”误当作单张 `goods` 记录处理，没有定义云端商品复制聚合的完整边界。通用维度功能晚于云端加载功能加入，新增的 `goods_spec_value`、`goods_dimension_setting`、`goods_sku` 与 `goods_sku_spec_value` 没有进入加载快照和租户映射。

### 错误做法

复制主表后创建一个基准 SKU 就宣称商品加载完成；或只复制维度名称和值，重新生成全部笛卡尔积，从而把云端已排除的 SKU 组合重新启用。

### 正确做法

把云端商品视为聚合：读取 `tenant_id=0 + goods_id=cloud_goods_id` 的维度定义引用、商品选项、用途设置和同时启用销售／采购的 SKU 组合；在租户内按稳定维度编码复用或创建定义，再通过正式商品维度保存入口生成本地选项与 SKU。整个复制仍位于云端加载事务中，任一步失败都回滚主商品。

### 防线

- 自动化防线：`GoodsCreationConstraintTest` 直接验证维度快照、两个选项和唯一已启用组合可完整导入；`tests/cloud_goods_disabled_api_test.php` 验证本版本公开加载入口返回明确的禁用提示。
- 架构防线：`CloudGoodsDimensionService` 集中生成云端维度快照与租户映射；`CloudGoodsService::loadToTenant()` 在同一事务内调用，并把快照写入 `cloud_goods_import.load_snapshot`。
- 静态接线防线：`GoodsCreationControllerContractTest` 要求云端加载同时调用快照和导入边界，并复用 `GoodsDimensionLogic::saveProductDimensions()`。

### 已验证事实

代码结构检查确认原 `loadToTenant()` 仅创建商品、别名和基准 SKU，没有读取任何通用维度表。修复后 PHP 语法检查通过；`GoodsCreationControllerContractTest` 3 tests / 36 assertions 与 `SkuInventoryContractTest` 3 tests / 29 assertions 通过。

### 尚未验证

本机 MySQL `localhost:3306` 未启动，公开 HTTP 用例和数据库集成用例均在登录／建表前因 `SQLSTATE[HY000] [2002]` 连接拒绝而停止，未形成业务层绿色结果；不得据此声明端到端通过。尚未在部署环境验证既有云端商品是否已写入 `tenant_id=0` 的维度模板数据。

### 后续建议

恢复测试 MySQL 后先运行 `php tests/cloud_goods_disabled_api_test.php`，再运行 `GoodsCreationConstraintTest`。未来重新开放功能前，抽查一个具有排除组合的云端商品，确认加载后维度和值完整，且未启用组合没有被重新生成。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-04 | 云端商品自定义规格检查与修复 | 云端加载后详情只显示旧品质／规格 | 云端加载测试只覆盖权限、去重、别名与基准 SKU，没有用公开维度读取接口核对关联聚合。 |

## PIT-0075：关联查询用 `column()` 覆盖限定字段导致 SQL 列歧义

日期：2026-09-21

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Codex 内建 .system / computer-use`（自动调用）
- 说明：诊断微信小程序 `GET /api/finance/opening` 的 HTTP 500；已通过 ORM 实现确认字段覆盖机制，并补充库存名称查询的回归测试。

- 状态：防护中
- 首次发生：2026-09-21
- 最近发生：2026-09-21
- 复发次数：0
- 适用范围：ThinkORM 关联查询在已有 `field(...)` / 列别名时调用 `column()` 的读取路径
- 相关问题：PIT-0074（同一财务期初入口曾出现不同根因的请求异常）

### 触发场景

期初快照包含至少一条仓库 SKU 余额、需要把库存余额 ID 映射为“仓库 / SKU”名称时，
`FinanceOpeningService::snapshot()` 调用 `FinanceOpeningAssets::inventoryNames()`。小程序请求
`GET /api/finance/opening` 因此收到 HTTP 500。

### 根因

`inventoryQuery()` 已用 `b.id` 和 `CONCAT(...) AS name` 限定字段；随后调用 ThinkORM
`column('name', 'id')`。该 ORM 的 `PDOConnection::column()` 会移除原有 `field` 选项，再以未限定的
`name,id` 重建字段。查询同时关联 `warehouse_sku_balance`、`warehouse` 和 `goods_sku`，所以 MySQL 无法判定
`id` 属于哪张表并抛出列歧义异常；控制器只转换领域异常，PDO 异常最终成为 HTTP 500。

### 错误做法

在多表关联的已定义字段查询上调用 `column()`，假设它会保留原先的表前缀和别名；或只在没有库存余额的
空结果上验证期初快照。

### 正确做法

保留 `inventoryQuery()` 中的 `b.id` 与 `name` 别名，使用 `select()->toArray()` 读取结果后以 PHP
`array_column(..., 'name', 'id')` 建立名称映射。关联查询需要按列聚合时，先确认 ORM 是否会替换现有字段选项。

### 防线

- 自动化防线：`tests/unit/FinanceOpeningWorkflowTest.php::test_inventory_names_preserve_the_joined_id_and_name_aliases`
  构造真实仓库、SKU 与库存余额，并直接断言库存 ID 到 `仓库 / SKU` 名称的映射；修复前该查询会由
  未限定 `id` 触发 SQL 列歧义。
- 架构防线：`FinanceOpeningAssets::inventoryNames()` 保留统一的 `inventoryQuery()` 字段契约，不再由 ORM
  重新定义投影字段。
- 决策与知识：本机隔离 MySQL `127.0.0.1:3307` 当前拒绝连接，新增 PHPUnit 防线尚无法执行；仅完成
  PHP 语法与静态差异检查，不能宣称数据库回归或线上接口已经验证。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-21 | 小程序财务期初待办修复 | 页面存在 47 项库存待办时刷新期初快照，`/api/finance/opening` 返回 500 | 既有测试覆盖空库存、库存期初保存和待办结构，但没有直接执行多表关联名称映射；本机隔离数据库也不可用，无法运行 PHPUnit。 |

## PIT-0074：非完全匹配下短路由抢占更具体的财务路由

日期：2026-09-17

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（自动调用）。
- 说明：微信小程序期初对象列表请求收到整份期初快照；通过路由层红—绿回归确认并防止同类静态前缀路由再次被较短规则抢占。

- 状态：已防护
- 首次发生：2026-09-17
- 最近发生：2026-09-17
- 复发次数：0
- 适用范围：`app/api/route/jxc.php` 中存在静态前缀关系、且未显式开启完全匹配的 ThinkPHP 路由
- 相关问题：无

### 触发场景

小程序请求 `GET /api/finance/opening/subjects?category=inventory&page=1`，HTTP 与业务状态均成功，
但 `data` 返回含 `status`、`version`、`categories`、`items` 和 `blockers` 的期初快照，缺少对象列表
契约要求的 `lists`。同一现象在客户应收和库存对象选择器中稳定复现。

### 根因

项目配置 `route_complete_match=false`。ThinkPHP 对无变量静态路由允许前缀匹配，并按声明顺序返回
第一个命中的规则。`finance/opening` 原先声明在 `finance/opening/subjects` 前，因此较长请求被短路由
抢先分派到 `FinanceSetupController::opening()`；对象列表控制器与 `FinanceOpeningService::subjects()`
本身均正确，逻辑层测试无法覆盖这个路由分派错误。

### 错误做法

只验证控制器和业务逻辑能返回 `lists`，却把更短的静态路由写在共享前缀的具体路由之前；或看到
业务成功响应后在前端把缺失的 `lists` 静默降级为空数组，掩盖服务端分派错误。

### 正确做法

在当前非完全匹配配置下，始终按“更具体的长路由在前、共享前缀的短路由在后”声明；列表接口
继续返回显式的 `lists`、`page` 和 `has_more` 契约，前端继续拒绝错误形状而不是吞掉异常。

### 防线

- 自动化防线：`tests/unit/FinanceOpeningRouteContractTest.php` 固定要求 `finance/opening/subjects`
  的声明位置早于 `finance/opening`；红测为 `1 test / 3 assertions / 1 failure`，修复后同一测试为
  `1 test / 3 assertions` 通过。
- 业务回归：`tests/unit/FinanceOpeningWorkflowTest.php` 完整通过 `31 tests / 511 assertions`，其中对象
  查询继续覆盖门店隔离、主客户过滤、分页和库存对象列表。
- 架构防线：`app/api/route/jxc.php` 将具体对象路由置于快照路由之前；`sub-finance/opening/edit.vue`
  继续对 `lists` 执行数组契约校验，避免错误响应再次扩散为模板崩溃。
- 决策与知识：当前修复尚未部署到 `lantu.makesgoal.com`；部署后必须用登录态重新验证真实 HTTP
  响应和微信页面。受当前协作限制未调用需要子代理的 `code-review` Skill，已执行聚焦差异复核，
  不把未部署状态写成线上通过。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-17 | 财务一期测试环境留痕验收 | 客户与库存对象接口成功返回期初快照而非对象列表 | 原有测试直接调用 `FinanceSetupLogic::opening(..., true)`，绕过了 HTTP 路由匹配；没有约束共享前缀静态路由的声明顺序。 |

## PIT-0073：迁移使用隔离库不支持的索引条件语法

日期：2026-09-13

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：互转结清重投影唯一键需要扩展承接来源维度。隔离 MySQL 在执行迁移时拒绝 `DROP INDEX IF EXISTS`，修复兼容语法并返回互转更正交付。

- 状态：已防护
- 首次发生：2026-09-13
- 最近发生：2026-09-13
- 复发次数：0
- 适用范围：`database/migrations` 与隔离 MySQL 迁移回归
- 相关问题：无

### 触发场景

为既有唯一索引改为含来源的复合唯一键，并在隔离 MySQL 上从测试初始化路径执行迁移。

### 根因

迁移采用当前隔离 MySQL 不支持的 `ALTER TABLE ... DROP INDEX IF EXISTS` 方言；在真正执行迁移前没有验证该版本的 DDL 语法。

### 错误做法

把较新 MySQL 的条件索引语法写进必须由项目隔离数据库执行的迁移，只依赖静态检查。

### 正确做法

使用该隔离 MySQL 支持的原子 `DROP INDEX` 加 `ADD UNIQUE KEY`，并通过真实初始化路径反复执行迁移和业务写入。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::setUpBeforeClass` 连续执行迁移 `20260913_000053` 与 `20260913_000054`；互转更正定向用例在隔离库中实际创建复合唯一索引并写入多段承接事件。
- 架构防线：迁移 054 在单条 `ALTER TABLE` 中删除并重建同名唯一键，避免迁移重跑留下缺失索引窗口。
- 已验证事实：修复前定向测试在 0 条断言时报 MySQL `1064`；改为兼容语法后 `test_rebased_arrival_correction_moves_to_latest_transfer_source` 通过，且后续多段承接写入用例继续覆盖该索引。
- 尚未验证：生产库迁移与部署。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-13 | 财务一期互转结清重投影 | 为重投影事件唯一键加入承接来源时隔离 MySQL 拒绝条件删索引语法 | 此前迁移只建表，没有覆盖既有索引替换的实际 DDL。 |

## PIT-0072：把关联资金更正重计为当期真实收支

日期：2026-09-13

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：互转到账与返还的关联更正进入完整财务回归前，规格复查发现资金报表把内部冲销误当成本月真实手续费支出；已建立公开业务接口回归后返回互转更正交付。

- 状态：已防护
- 首次发生：2026-09-13
- 最近发生：2026-09-13
- 复发次数：1
- 适用范围：`FinanceReports::cash`、账户互转到账/返还关联更正与资金报表
- 相关问题：PIT-0056

### 触发场景

已结月到账 600 元、代扣手续费 5 元；后续更正为到账 500 元、代扣 3 元，再读取更正入账月资金报表。

### 根因

资金报表根据原业务类型把关联冲销和替代单都纳入互转手续费汇总。它没有区分真实发生的收付款与仅重述原真实交易的内部更正，因此把本月费用差额 -2 元误列为本月对外收支。首次修复仅把账户 `cash` 分录归入调整，又遗漏了同一更正对应的 `transit` 分录，导致门店总资金的净调整不完整。

### 错误做法

只因分录原始类型为到账、返还或转出，就把关联冲销和替代分录当作新的内部互转或对外手续费；或用真实退款解释录入更正。

### 正确做法

真实互转与手续费仍按实际发生日期单列；关联冲销和替代单仅进入内部账面调整。资金报表保留分录追溯，但不得把它们新增为当期对外收支或新的内部资金移动；同一更正的账户与在途分录必须共同计入净调整。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_transfer_settlement_correction_preserves_money_identity_and_closed_month_composition` 通过公开动作、月结、关联更正和 `monthlyReport`，断言对外流出为 0、账户与在途净差额 `2.00` 共同进入 `cash_adjustment`，并且更正文档不进入 `internal_transfers`。
- 架构防线：`FinanceReports::cash` 在报表投影层以 `correction_reversal` 和 `corrects_document_id` 识别互转内部更正，保留分录至 `adjustments`，不跨越真实资金事实边界。
- 已验证事实：修复前的 `finance-73-green.log` 以旧断言接受本月 `external_out=-2.00`；首次报表修复的 `finance-73-report-green.log` 只有 83 条断言，未覆盖同一更正的在途净差额。补齐后，聚焦用例通过（1 test、87 assertions），`FinanceBusinessWorkflowTest.php` 完整回归通过（247 tests、10212 assertions，exit 0）。
- 尚未验证：生产报表历史数据、微信真机以及部署后的资金报表展示。完整仓库 PHPUnit 运行到 633 tests 后存在 16 errors、8 failures（商品分类、商品维度、用户路由契约等非财务既有测试），因此不能写成全仓通过。`finance-73-report-red.log` 因隔离 MySQL 3307 暂停而在 0 assertions 处连接失败，不能作为业务失败证据。
- 后续建议：新增带真实资金交易的关联更正类型时，必须同时验证真实收支、内部账面调整、内部资金移动和已结期间快照四种报表口径。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-13 | 财务一期互转到账与返还更正 | 跨已结月把到账和手续费改正后，报表把内部冲销差额列为本月对外支出 | 既有 PIT-0056 只覆盖零金额到账仍须识别真实手续费，没有覆盖“更正不是新真实资金事实”的投影边界。 |
| 2026-09-13 | 财务一期互转到账与返还更正复审 | 首次修复将手续费 5→3 的账户变动计入调整，却遗漏在途恢复 2 元 | 初版防线只断言对外收支归零和账户分录，未断言账户与在途组成的总资金净变化。 |

## PIT-0071：用最新处理结果替代完整月结调整证据链

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第71批误摊取消审查发现历史流水展示缺口；修复后返回摊销取消交付，继续未摊计划调整。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：1。
- 触发场景：旧月带未摊事项结账，后续先确认摊销、再取消，随后重新确认。
- 根因：遗留状态与证据共用最新月份结果，只读取最后一笔单据；后续调整流水查询依据这些单据ID，较早的正反变化因此消失。
- 错误做法：认为当前余额和状态正确就可以省略历史处理链。
- 正确做法：状态由最新月份结果判断；证据取该来源月份完整历史链，再按这些单据读取跨期分录。原结账快照保持不变。
- 自动防线：`FinanceBusinessWorkflowTest::test_deferred_amortization_cancellation_restores_balance_and_reconfirmation_preserves_history` 检查取消后的两份证据、再确认后的三份证据及各阶段调整单据ID全集。
- 已验证事实：`finance-71-followup-red.log` 为1 test、46 assertions、1 failure，证据实际1份而应2份；修复后 `finance-71-php-final.log` 29 tests、1112 assertions通过，exit 0。Spec定点复审关闭本项。
- 尚未验证：业务库迁移、原生页面与生产历史规模。
- 后续建议：新增可反复处理的月结事项时，分别验证当前状态、有效余额和完整追溯链。

第72批同根因复发：最新摊销状态不能表达后续计划已移出原月份，计划取消后遗留永久待处理。原摊销链防线没有覆盖计划修订。现同时合并同来源的全部计划修订证据，以最新计划是否保留原月判断是否仍需摊销，后续义务调整流水一并可追溯。`finance-72-followup-red.log` 为1 test、57 assertions、1 failure，实际pending而应resolved；修复后专项 `finance-72-php-final-targeted.log` 30 tests、1172 assertions通过；完整财务回归 `finance-72-finance-full.log` 339 tests、11121 assertions、1 skipped，exit 0。首次／最近发生仍为2026-09-09，累计复发次数现为1；本批两轴定点源码复审均通过，跳过项不计为已验证。完成后返回计划调整交付。

## PIT-0070：未来规则待确认沿用操作日期，误阻止历史月结账

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第70批周期计划审查确认月份归属缺口；修复并验证后继续周期计划交付。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 触发场景：提交下月起生效的计划变更，检查本月结账清单。
- 根因：通用待确认清单只识别费用月、操作日期与服务起始月，没有按新类型读取 `effective_month`；无日期时阻止所有旧月，有操作日期时错误归到操作月份。
- 错误做法：所有单据统一按客户端任意日期猜测业务月份。
- 正确做法：未来规则变更只使用生效月份；缺失有效月份的待确认输入继续保留未决状态。
- 自动防线：`FinanceBusinessWorkflowTest::test_recurring_plan_changes_only_future_schedule_and_stop_keeps_processed_month_history` 同时检查有无 `actual_date` 的未来待确认计划不阻止本月。
- 已验证事实：`finance-70-month-red.log` 为1 test、45 assertions、1 failure，实际错误列出1项阻塞；修复后 `finance-70-final-php.log` 28 tests、1047 assertions通过，exit 0，覆盖周期、待摊与月结。Spec定点复审关闭本项。
- 尚未验证：业务数据库迁移与原生验收。
- 后续建议：新增有未来生效规则的单据时，同步检查未确认单据的期间归属。

## PIT-0069：历史关联查询复用新建候选展开，受无关容量限制阻断

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（自动调用）。
- 说明：第67批 Standards 审查定位已确认验收回看失败，建立红绿防线后继续退货退款关联开发。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 适用范围：`FinanceBusinessLogic::options` 的已确认退货关联记录查询。
- 相关问题：PIT-0065（写入容量，根因不同）。
- 触发场景：客户销售单商品超过1000项，读取某个已确认验收的贷项与退款记录。
- 根因：按单据定位的历史查询先执行全客户的新建验收候选展开，候选的容量拒绝在真正历史读取前抛出。
- 错误做法：给历史查询附加一个ID参数，却继续无条件执行新建候选查询。
- 正确做法：历史入口按可信原凭据单独读取关联事实；新建候选仍保留原容量门槛。
- 自动防线：`FinanceBusinessWorkflowTest::test_customer_refund_links_verified_physical_return_to_original_sale_credit_without_repeating_income_or_stock` 增加1001销售明细后回看已有退货，不展开候选。
- 已验证事实：`.scratch/finance-67-history-capacity-red.log` 为2 tests、103 assertions、1 failure；修复后 green 日志2 tests、104 assertions通过，包含旧销售与分次交付销售、退款和更正链。
- 尚未验证：业务库、生产规模压测与原生客户端。
- 后续建议：新增历史回看入口应验证新业务候选已失效或超容量时仍可读取原事实。

## PIT-0068：历史单据未写新数量字段，导致已发生实物被漏计

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第65批客户退货在验证旧来源额度时发现字段迁移边界；修复后继续实物验收页面及完整财务验证。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0；相关问题：PIT-0067。
- 触发场景：旧销售退货入口保存 `number=2` 并实际入库2，但没有填写后来新增的 `base_quantity`，新退货将其当作未退。
- 根因：直接汇总新字段的默认零值，误当成历史业务真实零数量。
- 防线：`FinanceCustomerReturns::legacyReturned()` 按原退货单关联的实际库存流水汇总正反方向，并与旧入口保存的 `number` 核对；不一致时明确要求核实，不能把缺失证据当作零。新旧退回共同约束有效交付量，实重更正也不能降到已退量以下。
- 已验证事实：`.scratch/finance-65-legacy-return-red.log` 为3 tests、152 assertions、3 failures，期望可退4而实际6；修复后 `.scratch/finance-65-return-final-targeted.log` 为7 tests、289 assertions通过，含同仓、跨仓、未知成本、历史补录及盘点关联。
- 尚未验证：业务库迁移、生产历史数据完整性和原生验收，不代表全仓测试通过。
- 后续建议：消费历史事实前，确认该时期的真实写入字段和实物单位，不能只依据现版表结构。

## PIT-0067：以原始交付流水量代替更正后的可关联实重

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第64批 Spec 审查发现销售实重已更正但盘点关联仍引用原流水数量；固定当前盘点关联交付位置，建立真实业务回归后继续完整财务验证。

第69批补充来源：财务一期实物退货更正，实际使用 `Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`。两轴审查发现新增撤销能力未同步到原事实消费者；补齐当前有效性检查后继续实物更正验证与提交。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：1。
- 根因：原库存流水为不可变事实；直接用其数量，或仅用订单SKU总实重减已关联量，均不能表达某次交付被后续实重更正冲回的份额。
- 触发场景：原出库10改为4后仍可关联10；更隐蔽的情况是原截止前已出库6，后来补录4又把总实重10改8，后补可关联量应为2而不是4。
- 防线：`FinanceInventoryCountCorrections::salesQuantities()` 顺序投影每次真实出库，减少实重从最近有效交付扣减，后来新交付独立保留；原单当前总实重再作上限。确认关联和后续销售实重更正均逐流水检查有效数量与已关联份额。受影响份额先追加撤回记录，原业务流水保持不变。
- 已验证事实：单交付红测 `.scratch/finance-64-sale-correction-red.log` 为3 tests、132 assertions、1 failure；多交付红测 `.scratch/finance-64-multi-sale-red.log` 为1 test、32 assertions、1 failure。最终专项 `.scratch/finance-64-final-targeted.log` 为27 tests、566 assertions通过，覆盖真实交付、实重更正、分次关联、撤回、跨月及成本重放；Spec 对销售有效量投影定点复审 clear。
- 尚未验证：业务库迁移、部署、原生页面和生产并发，专项不代表全仓通过。
- 后续建议：任何消耗历史业务份额的功能，都应同时验证“原事实量”“当前有效量”“此前已使用量”，并包含同一订单多次交付。

第69批发生记录：实物退货更正保留原验收 `confirmed` 与原流水，但其当前有效量已被冲回。原防线仅覆盖销售实重变化；退款草稿确认、盘点关联、旧售成本候选及已结月待补成本仍按原事实读取。现由 `FinanceCustomerReturnCorrections::assertCurrent` 统一约束新业务确认，候选排除撤销来源；历史查询保留；月结遗留把匹配的撤销事件作为解决证据，不伪造已补价。

- 已验证事实：`finance-69-stale-source-red.log` 为3 tests、110 assertions、3 failures，覆盖退款草稿及盘点候选；`finance-69-return-boundary.log` 为2 tests、81 assertions、1 failure，复现成本候选阻断；修复后 `finance-69-return-boundary-green.log` 为5 tests、233 assertions通过。
- 已验证事实：月结遗留红测 `finance-69-followup-red.log` 为1 test、41 assertions、1 failure；`finance-69-followup-green.log` 为3 tests、104 assertions通过，原月冻结快照不变。客户退货与纯成本回归 `finance-69-return-regression.log` 为32 tests、670 assertions通过。两轴复审发现均关闭。
- 完整回归：`finance-69-finance-full.log` 为336 tests、10935 assertions、1 skipped，退出码0；跳过项不计通过。业务库、部署及原生客户端未验收。
- 后续建议：新建“冲回原事实”能力时，除正向阻止已有下游，还需校验相反操作顺序、当前候选及旧月遗留，不把原单永久保留等同于原单仍可消耗。

## PIT-0066：新增持久化标识超过既有数据库字段长度

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第64批盘点反向实际写库存时发现持久化类型长度不兼容；保留当前业务锚点，修复并执行真实数据库路径后恢复关联页面工作。

- 状态：已防护；首次发生：2026-09-09；最近发生：2026-09-13；复发次数：1。
- 根因：将超出既有列上限的业务标识直接写入持久化字段，未在真实数据库路径验证字段长度。首次是 `stock_flow.order_type` 的 `varchar(30)`；本次是 `finance_entry.purpose`，`transfer_settlement_rebase_release` 超过该字段上限并被 MySQL 拒绝。
- 防线：库存层采用独立的 `finance_count_reverse` 类型（21字符）；互转重投影余额释放使用短用途 `transfer_rebase_release`。`FinanceBusinessWorkflowTest::test_transfer_out_correction_rebases_each_settlement_event_across_multiple_replacements` 走真实隔离库写入，覆盖该分录用途、两笔结清事实和连续更正，不以纯内存断言代替数据库契约。
- 已验证事实：本次隔离库红态为 1 test、28 assertions，`SQLSTATE[22001]` 报 `finance_entry.purpose` 数据截断；改用短用途并补齐测试清理后，绿色终态为 1 test、37 assertions通过。未扩大业务表字段长度。
- 尚未验证：业务库迁移与部署；没有据此称业务库已更新。
- 后续建议：新增持久化类型、用途或枚举值时检查既有字段约束，并执行至少一条完整真实写入路径。

## PIT-0065：展示快照随写入命令回传耗尽单据容量

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第62批 Standards 审查发现全SKU盘点容量边界；保留当前盘点交付位置，建立规模防线后继续财务一期后续核实与关联反向开发。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 触发场景：建立250个SKU范围后，页面把商品名、账面数量、成本和截止事件编号等展示依据连同实盘输入全部回传。
- 根因：读模型直接用作写命令，未先检查新建范围的输入容量；范围占用后才触发通用65536字节上限。
- 防线：前端 `businessPayload` 同时投影预览与保存输入；服务端 `FinanceInventoryCounts::input()` 再次裁剪，`present()` 从原截止快照补齐可信展示；建立范围前检查合法数量及简短说明的输入容量，超大范围明确要求分批且不产生占用。
- 已验证事实：真实页面方法250行输出114404字节；前端容量测试稳定失败。PHP `.scratch/finance-62-capacity-red.log` 1 test、27 assertions复现保存超限。最终 `.scratch/finance-62-final-php.log` 12 tests、471 assertions通过，包含250SKU全部范围保存提交和750SKU建立前无占用拒绝；前端财务脚本171 tests通过。Standards复审已关闭本项。
- 尚未验证：原生长列表、键盘与触控、业务库迁移和部署。容量检查保证基本输入可提交，不保证任意多行都能填满1000字原因；较长说明仍受单据总容量限制，输入不静默截断。
- 后续建议：新建会占用业务资源的大范围操作，应同时覆盖建立、录入、提交与退出的容量边界。

第70批同根因复发：前端未来规则把完整计划及月份历史随命令提交。原盘点输入投影没有覆盖新类型。现新增九字段 `businessPayload`，预览和保存共用；容量 RED 为 `finance-70-payload-red.log`，GREEN 同组通过，最终前端205 tests通过。后端本批未放宽65536字节上限；保护位于前端仓库，详见其 PIT-0044。首次／最近发生仍为2026-09-09，本项累计复发次数现为1。修复后返回周期计划开发。

## PIT-0064：未知成本判断只覆盖正向数量

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第62批盘点实现的提前审查发现负向盘盈分录未继承未知成本标记；通过公开业务入口复现并修复，随后返回盘点页面开发。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 触发场景：原可靠单位成本缺失，确认盘盈后生成负数量损耗对方分录，来源金额仍为 null。
- 根因：旧判断仅将正净数量的未知来源视为成本待确认，漏掉新盘盈的负净数量。
- 防线：`FinanceReports::pendingCost()` 对非零净份额保留未知状态，完全归零不误报；`test_inventory_count_unknown_gain_keeps_profit_and_inventory_cost_pending` 验证实际盘点确认后的利润、损耗和库存金额仍为 null。
- 已验证事实：`.scratch/finance-62-review-red-final.log` 复现预期 null、实际 0.00；`.scratch/finance-62-review-green.log` 盘点专项9 tests、345 assertions通过。
- 尚未验证：业务库迁移、部署和原生页面；本记录不代表第62批整体完成。
- 后续建议：新增反向或对方分录时，同时覆盖正净额、负净额和完全归零的状态判断。

## PIT-0063：混合短缺分摊把正常允差成本转给异常损失

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第61批 Spec 审查后，从已有公开业务场景修正预期并复现成本偏移，建立防线后恢复财务一期剩余流程。没有把功能最初不支持分次核实本身记作独立坑。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 适用范围：到货异常损失、正常允差、分次确认及后续结算补价；相关问题：无。
- 触发场景：供应商报重100、实收90，其中损失4加2，另4经人工核实为正常允差，最终按100乘3元结算。
- 根因：用实收加已核实异常损失重新归一化全部来源成本，把正常允差的份额也摊到异常损失。
- 错误做法：用90加6为分母，得到损失18.75、库存281.25；总额守恒不能证明业务归属正确。
- 正确做法：用原完整到货数量基准划分异常损失份额，正常允差成本留在完好库存；本例损失18、库存282，两次损失各12和6，原实收90不变。
- 防线：`FinancePurchaseCosts::value()` 按原完整短缺量保存分摊基准，每笔损失保留独立成本来源；`test_arrival_shortage_allows_separate_loss_causes_and_keeps_the_remaining_difference_pending` 从真实到货、分次损失、剩余允差及正式结算验证两类成本和旧确认快照。
- 已验证事实：`.scratch/finance-61-normal-cost-red.log` 1 test、46 assertions，预期188实际187.5失败；修复后 `.scratch/finance-61-final-php.log` 36 tests、1107 assertions 通过，两轴复审关闭发现项。前端63 tests、source integrity通过，页面源码审查 ship、native partial。
- 尚未验证：业务库迁移45、部署、原生构建和真机流程；没有执行这些操作。
- 后续建议：新增混合分类时，分别验证每类成本去向，不能仅验证总金额与库存数量守恒。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-09 | 财务一期第61批 | 同一短缺包含多个异常原因及正常允差 | 原测试仅有全部短缺为异常损失，初始混合测试又沿用了旧分母推导预期。 |

## PIT-0062：Excel 单元格容量造成导出依据静默截断

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（第58批自动调用）。
- 说明：财务报表导出测试确认截断后保留防线；原任务恢复位置为完成导出页面审查并继续原凭据追溯。已具备最小失败测试及库源码证据，诊断未重复猜测和插入日志。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 适用范围：六类报表 XLSX、冻结月份原文及嵌套组成；相关问题：无。
- 触发场景：冻结依据或嵌套 JSON 超过 Excel 单元格的字符串容量。
- 根因：PhpSpreadsheet `DataType::checkString()` 按 `MAX_STRING_LENGTH=32767` 截断，并不会因数据不完整而使导出失败。
- 错误做法：仅验证文件可打开，把成功写入单元格当作全文保留。
- 正确做法：超过安全长度的内容分段写入“长文本续页”，原单元格保留明确工作表与单元格定位；所有业务原文显式按字符串写入。
- 防线：`FinanceReportExports::longText()` 保留按序片段，超出工作表总行数则明确失败；`FinanceBusinessWorkflowTest::test_report_export_preserves_long_frozen_evidence_and_never_executes_formula_text` 从正式导出接口生成实际 XLSX，重新打开后重组长文本并校验哈希，检查全部单元格都不是公式类型。
- 已验证事实：`.scratch/finance-58-long-red.log` 缺完整续页失败；修复后 `.scratch/finance-58-long-green.log` 1 test、369 assertions 通过；报表相关回归 `.scratch/finance-58-php-final.log` 6 tests、569 assertions 通过。
- 尚未验证：业务库部署、微信真机预览和手动转发。
- 后续建议：其他新增导出也应重新打开实际文件验证业务关键内容，不仅检查文件头或 HTTP 成功。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-09 | 财务一期第58批 | 导出包含超长原始依据的冻结月报 | 首个测试只验证短金额和文件可打开，没有覆盖库的单元格容量。 |

## PIT-0061：新增展示元数据改变历史核对的业务指纹

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（第55批自动调用）。
- 说明：已结月在途后续核实开发中先完成升级兼容防护，再恢复页面与业务验收；与 PIT-0023 的非业务字段进入指纹问题相关，但触发源为展示结构升级。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 触发场景：升级前已保存正常月末核对，新版增加冻结金额和后续调整等展示字段后，没有资金变化也显示需要重新核对。
- 根因：对整个展示结果散列，将新增元数据误当作在途业务组成变化；同版本写入与读取的测试无法发现旧版快照兼容问题。
- 防线：业务组成计算指纹后才附加展示元数据；回归模拟旧版持久核对结构，要求无事实变化时保持 normal、真实补录时变为 needs_review。
- 已验证事实：旧版快照回归修复前 normal 对 needs_review 稳定失败；修复后在途专项4 tests、158 assertions通过。
- 尚未验证：业务库部署与小程序原生体验。
- 后续建议：扩展持久业务指纹前，使用已发布的历史结构检查版本兼容性；不把展示元数据加入相等性判断。

## PIT-0059：只追踪原引用，遗漏分类转移或调整后的派生来源

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（第53批自动调用）。
- 说明：统一遗留进度审查与关联边界复现后建立自动化防线，完成后继续资金核实及报表开发。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：1。
- 触发场景：待核实实物减少先缺来源，结账后确认归为损失，原成本引用清空而新损失去向仍缺成本。
- 根因：按原 reference 是否还有缺口判断完成，忽略 reclassify 的 to_reference 承接未知份额；责任核实被误当作成本核实。
- 防线：沿同仓库、SKU 的正式 reclassify 事件追踪后续引用，并合计各去向缺口及未知成本份额；回归覆盖重分类前后分次补齐。
- 已验证事实：对应回归在修复前稳定失败；修复后月结与遗留相关18 tests、703 assertions通过。
- 尚未验证：业务库部署、原生小程序操作及账户在途专项遗留核实。
- 后续建议：派生清单沿完整业务状态与后续引用判断，不以原记录消失或历史状态保持不变推断完成。

### 第59批补充（2026-09-09）

#### 报告来源

- 生成原因：工作流要求；主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（自动调用，沿用已读取流程）。
- 说明：报表来源追溯再次出现只查原引用的缺口，保留测试防线后恢复财务一期开发。

- 发生记录：费用300元已付250元，调减到180元产生退款70元；从原费用来源进入能看到调整单，却遗漏新退款来源的实际到账。原防线仅覆盖遗留成本投影，没有覆盖新报表追溯入口。
- 自动防线：`FinanceReportTrace` 对各入口共同迭代“原单与更正关系、派生来源、后续流水和调整单”直至来源集合稳定；输出仍逐单鉴权。原来源不被新来源替代。
- 已验证事实：`test_expense_reduction_after_partial_payment_creates_only_excess_refund_and_preserves_original_cost` 已结与未结两例在 `.scratch/finance-59-chain-red.log` 中均漏掉到账凭据；修复后 `.scratch/finance-59-chain-green.log` 3 tests、201 assertions通过，包含原月冻结报表不变。
- 尚未验证：业务库部署与微信原生追溯体验；后续建议：发现派生来源后必须继续追踪其后续处理，不能只把调整单加入展示列表。

## PIT-0060：周期暂估状态遗漏于统一核实进度的分支

日期：2026-09-09

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（第53批自动调用）。
- 说明：统一遗留进度审查与关联边界复现后建立自动化防线，完成后继续资金核实及报表开发。

- 状态：已防护；首次／最近发生：2026-09-09；复发次数：0。
- 触发场景：月结时周期费用未处理，结账后登记 estimated，再通过最终核实完成或核实最终金额为零。
- 根因：统一投影只识别 none/expense，业务月份合法且保留不变的 estimated 被遗漏，最终核实表中的证据也没有读取。
- 防线：将 estimated 纳入费用分支，按原类别核实明细判定部分或全部完成，不能要求历史 outcome 改名；回归走真实月结与最终零金额核实。
- 已验证事实：对应回归在修复前稳定失败；修复后月结与遗留相关18 tests、703 assertions通过。
- 尚未验证：业务库部署、原生小程序操作及账户在途专项遗留核实。
- 后续建议：派生清单沿完整业务状态与后续引用判断，不以原记录消失或历史状态保持不变推断完成。

## PIT-0056：仅从非零现金分录识别实际转账手续费

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（第51批自动调用）。
- 说明：月报审查问题已稳定复现，建立回归后返回报表及月结开发。

- 状态：已防护；首次／最近发生：2026-09-08；复发次数：0。
- 触发场景：到账金额为零、剩余在途全部代扣手续费。
- 根因：FinanceLedger 不保存零金额现金分录，月报按现金分录枚举业务，遗漏仍有在途和费用影响的合法单据。
- 防线：资金月报同时读取现金和在途影响，按单据去重识别手续费；互转测试覆盖到账零元及正常部分到账。
- 已验证事实：修复前失败；修复后相关月报及互转回归9 tests、327 assertions通过；两轴定点复核关闭原问题。
- 尚未验证：正式业务库部署与完整月结界面验收。
- 后续建议：新增期间汇总沿用同一分录、来源与期间口径，并保留这些边界用例。

## PIT-0057：反向费用使用更正记录自身字段分类

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（第51批自动调用）。
- 说明：月报审查问题已稳定复现，建立回归后返回报表及月结开发。

- 状态：已防护；首次／最近发生：2026-09-08；复发次数：0。
- 触发场景：设备付款100元更正为80元后读取费用分类。
- 根因：通用反向分录只保存原分录引用与原因，分类读取忽略原分录依据，形成设备180元与未分类负100元。
- 防线：费用月报沿租户内原费用分录追溯分类，保持冲正原因与原引用；回归断言唯一设备类别80元。
- 已验证事实：修复前失败；修复后相关月报及互转回归9 tests、327 assertions通过；两轴定点复核关闭原问题。
- 尚未验证：正式业务库部署与完整月结界面验收。
- 后续建议：新增期间汇总沿用同一分录、来源与期间口径，并保留这些边界用例。

## PIT-0058：历史成本金额和未知状态使用不同时间边界

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（第51批自动调用）。
- 说明：月报审查问题已稳定复现，建立回归后返回报表及月结开发。

- 状态：已防护；首次／最近发生：2026-09-08；复发次数：0。
- 触发场景：上月未知成本入库，本月确认金额后再读取未结上月库存。
- 根因：金额按所选月份成本影响累计，未知状态却读取当前来源金额，使缺失成本被显示为合法零。
- 防线：库存状态从初始金额和截至该月调整事件投影，显式零保留为已知；回归覆盖历史未知及当前已核实金额。
- 已验证事实：修复前失败；修复后相关月报及互转回归9 tests、327 assertions通过；两轴定点复核关闭原问题。
- 尚未验证：正式业务库部署与完整月结界面验收。
- 后续建议：新增期间汇总沿用同一分录、来源与期间口径，并保留这些边界用例。

## PIT-0054：汇总读取使用不可变原对象限制已更正的当前费用

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（本批按此顺序自动调用）。
- 说明：第50批 Spec 审查后用原费用更正测试复现；防护后恢复月结开发。

- 状态：已防护；首次／最近发生：2026-09-08；复发次数：0。
- 触发场景：费用已关联更正收款对象，随后读取任意月份的整店月结清单。
- 根因：把原账单 vendor_id 传给 current 的当前对象校验，历史身份被误用为当前读取约束。
- 防线：整店聚合调用 current(documentId, 0)，租户范围仍由领域查询保证；操作入口的当前对象校验不放宽。
- 已验证事实：原费用更正测试的未结／已结两组均稳定失败，修复后通过；第50最终相关 PHP 回归 21 tests、853 assertions。
- 尚未验证：业务库部署与完整六报表月结闭环。
- 后续建议：聚合读取与特定对象操作分别使用正确身份，不以不可变历史字段断言当前对象未改变。

## PIT-0055：统一未决清单把不同成本来源导向同一业务入口

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（本批按此顺序自动调用）。
- 说明：第50批旧售退回成本的处理路由回归；防护完成后返回月结与快照开发。

- 状态：已防护；首次／最近发生：2026-09-08；复发次数：0。
- 触发场景：启用承接了原售价日期已知或未知的旧售退回，原成本仍待核实。
- 根因：汇总依据共同的成本未决状态指定采购结算入口，忽略来源是旧售退回。
- 防线：按来源快照 cost_basis_pending 选择 legacy_return_cost，携带 stock_flow_id；前端精确读取该来源且保留已有单据和选择。
- 已验证事实：两组原启用承接测试修复前均定位到错误路由；修复后 PHP 最终相关回归 21 tests、853 assertions，前端 164 tests 与源码完整性检查通过。
- 尚未验证：小程序原生深链操作；HBuilderX 已退出。
- 后续建议：未决事项的业务分类同时约束展示、处理入口及来源身份。

## PIT-0052：期初投影遗漏已有核实字段，错误开放重新填写

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（按本批顺序自动调用）。
- 说明：第49批审查在途投影，直接入口回归已定位字段映射遗漏，未增加临时日志；防护完成后继续月结开发。

- 状态：已防护；首次／最近发生：2026-09-08；复发次数：0。
- 根因：将期初额外手续费统一投影为 `null`，遗漏合法的 `details.additional_fee`，导致已知金额也可被新核对输入替代。
- 防线：`FinanceTransitReviews::atMonth` 优先保留已知额外手续费；仅缺失时允许补核实，确认结果不会用客户端冲突值覆盖已知值。
- 已验证事实：`test_transit_reconciliation_preserves_known_opening_extra_fee_and_zero_does_not_hide_unknown_facts` 修复前为 `null` 对预期 `5.00`；修复后原值5不受输入0覆盖。最终在途、互转、账户及短款专项 11 tests、430 assertions 通过。
- 尚未验证：当前小程序实际构建、原生布局与触控，HBuilderX 已退出。
- 后续建议：历史来源的投影按实际期初字段逐项映射，不能以“历史来源”统一推断未知。

第50批补充（2026-09-08）：同类期初字段映射错误在待认领月结聚合中复现，合法 `account_inclusion` 值为字符串 `confirmed`，误按整数1判断导致已核实资金被阻断。改用正式枚举，新增 `test_period_checklist_accepts_formal_opening_unclaimed_acknowledgement_and_keeps_unknown_date_blocking` 验证合法已知日期为提醒、日期未知仍阻断；修复前稳定失败，最终相关 PHP 21 tests、853 assertions 通过。本次来源为 Matt Pocock 的 implement、tdd、code-review、diagnosing-bugs，用户级 impeccable、prevent-repeat-pitfalls；仍未完成原生与业务库验收。

## PIT-0053：零余额状态绕过业务事实完整性的核实门槛

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（按本批顺序自动调用）。
- 说明：与 PIT-0052 同批，但根因为完成状态推导遗漏知识完整性，独立记录；防护后继续月结。

- 状态：已防护；首次／最近发生：2026-09-08；复发次数：0。
- 根因：没有核对历史时，只依据剩余在途为零自动判为已结清，忽略来源组成和手续费仍可能未知，绕过普通月结的核实要求。
- 防线：自动已结清必须同时满足组成已知、额外手续费已知、余额为零；其他情形仍保留未核对。已知金额和知识状态分别参与判定。
- 已验证事实：上述真实入口回归第二阶段复现 `ordinary_close_allowed=true` 对预期false；修复后零余额未知来源仍为 `unreviewed`。最终专项 11 tests、430 assertions 通过。
- 尚未验证：完整月结集成属后续批次，不能把本批允许标志视为月结全流程已完成；实际构建与原生验收仍受限。
- 后续建议：任何“余额清零即完成”的状态转换，单独检查证据与组成是否仍有未知项。

## PIT-0051：核对差额处置只限制原记录金额，忽略后续账面与核对版本

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill（本批顺序）：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第48批核对与现金短款审查发现可重复处置原差额；通过真实确认入口复现并建立防线，随后返回月末核对开发。确定性回归已隔离到原核对金额校验，因此未追加临时日志或重复排查基础设施。

- 状态：已防护
- 首次发生／最近发生：2026-09-08
- 复发次数：0
- 适用范围：基于核对快照分次处理损失，以及跨核对版本的关联更正。

### 根因与触发场景

原实现只限制同一核对记录下的累计损失。其他业务补录改变原截点账面后，旧差额仍可登记损失；原差额分两次核对处理完，再调增第一笔，也会重复消耗已经处理的短款。仅检查最新核对 ID 不能替代账面基准校验，仅按原记录汇总也不能约束后续版本。

### 防线与验证

- 自动化防线：`FinanceBusinessWorkflowTest::test_cash_shortage_cannot_reuse_stale_or_superseded_difference` 覆盖补录改变账面，以及原差额100分别处理50后调增旧损失为100的真实事务。
- 架构防线：最新核对的新登记及调增，比较当前截点账面与原账面加本核对已关联处置的净变化；其他业务变动要求重核对。已有后续核对的旧损失只允许同来源不增额纠错，调增必须从最新核对处理。闭月比较沿用实际入账月份过滤。
- 已验证事实：两个样本修复前均失败；修复后核对、短款、闭月、权限与更正专项 6 tests、214 assertions 通过。早期综合回归 25 tests、890 assertions 发生在修复前，不能代表最终全仓回归。
- 尚未验证：当前源码实际小程序编译和原生布局、触控；HBuilderX 已退出，旧产物不能替代本批验收。
- 后续建议：其他以历史快照为依据的分次处置，同步校验基准变化及后续版本的消耗，避免只校验单记录剩余额度。

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务账户核对第48批 | 补录后旧差额登记、跨核对调增原损失 | 测试原来只覆盖同一核对内的分次和更正，没有引入其他业务或下一版核对。 |

## PIT-0050：跨主体更正用新用途类型筛选原单据的影响对象

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill（本批顺序）：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：第47批跨用途认领审查确认原客户逾期关联历史遗漏；建立真实事务测试后恢复认领纠错开发。

- 状态：已防护
- 首次发生／最近发生：2026-09-08
- 复发次数：0
- 适用范围：允许业务类型或主体类型变化的关联更正。

### 根因

确认入口原先假定更正前后主体类型相同，使用新用途的 `policy.subject` 决定是否收集新旧客户。客户认领改为供应商退款时，原客户欠款正确恢复，但整组客户观察被跳过；反方向可能把供应商 ID 当成客户 ID。后来列表刷新只能补普通观察，不能代替同事务的更正关联与核销时间说明。

### 防线与验证

- 自动化防线：`FinanceBusinessWorkflowTest::test_unclaimed_customer_to_vendor_correction_records_reopened_customer_overdue_history` 通过真实到账、客户认领及供应商退款更正，断言原客户事件保留本次更正 `document_id`、客户 ID 和非空 `timing`。
- 已验证事实：修复前该事件为 `null`；分别按新旧单据自己的类型筛选客户并去重后，认领与逾期回归 15 tests、489 assertions 通过。原子跨用途/通用更正回归修复前另有 20 tests、702 assertions 通过，不能把该早期回执写成最终全仓验证。
- 架构防线：关联操作的两端各自解释自己的主体类型，再合并受影响对象；前后观察仍调用现有同事务原语，不增加独立提交边界。
- 尚未验证：微信真机及本批实际编译。HBuilderX 桌面进程已退出，本批构建明确失败；源码检查不能替代编译。
- 后续建议：将来允许其他业务跨类型更正时，同步核验两端对象、权限及观察关系，避免只恢复余额遗漏关联历史。

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务认领跨用途纠错第47批 | 客户收款认领改为供应商退款认领 | 原测试只在同主体类型内更正，没有验证跨客户／供应商身份空间的关联观察。 |
## PIT-0049：独立查看权限没有贯通关联记录与私密材料

日期：2026-09-08

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill（按本批顺序）：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（均自动调用）。
- 说明：第40批审查工资读写权限后，以公开读取入口稳定复现并补防线，完成后继续工资开发。确定性调用栈已指向读取误用写权限，因此跳过重复假设和临时日志阶段；Codegraph 为代码工具，不是 Skill。

- 状态：已防护
- 首次发生：2026-09-08
- 最近发生：2026-09-08
- 复发次数：0
- 适用范围：工资结果、工资发放及工资私密材料读取
- 相关问题：PIT-0036、PIT-0038（均为不同根因）

### 触发场景与根因

员工只有 `finance.salary.view`。工资结果允许查看，但关联发放及材料仍通过经办授权，要求 `finance.salary.prepare`，导致合法查看被拒。原材料保护测试同时授予查看和经办，未覆盖两种权限独立存在。

### 错误做法与正确做法

不要把独立查看权限的例外只加在主记录详情。工资结果、发放及材料内容统一使用读取策略；上传、保存和退回仍要求经办，正式确认仍只允许店主。

### 防线与验证

- 自动化防线：`FinanceBusinessWorkflowTest::test_salary_view_only_can_read_results_payments_and_private_material_without_preparation_rights` 覆盖两个工资类型的详情、只读能力、材料读取、上传与退回拒绝，以及撤权后材料不可读。
- 架构防线：`FinanceDocumentPolicy::read` 统一两类工资读取；材料仅在工资分支使用该读取策略，不放宽上传授权。
- 已验证：新增测试先在 `FinanceEvidence::content` 报“没有对应财务业务权限”；修复后连同工资确认和原私密材料测试共4项、163条断言通过。
- 尚未验证：真实小程序读屏、触控及私密图片展示；测试通过不代表这些验收完成。
- 后续建议：新增只读角色时，同时覆盖关联记录及附件读取，独立测试查看、经办和确认。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务一期第40批 | 工资仅查看者读取附件及发放 | 旧凭证测试同时拥有经办与查看权限 |

## PIT-0048：取消清空当前明细后历史恢复错误依赖主数据现版

- 状态：已防护
- 首次发生：2026-09-08
- 最近发生：2026-09-08
- 复发次数：0
- 适用范围：周期费用取消与沿原费用重述
- 相关问题：PIT-0047（月份联动，根因不同）

### 报告来源

- 生成原因：工作流要求
- 主工作流：用户级自定义
- 实际使用的 Skill：
  - `Matt Pocock / implement`（自动调用）
  - `Matt Pocock / tdd`（自动调用）
  - `用户级自定义 / impeccable`（自动调用）
  - `Matt Pocock / code-review`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
- 说明：第37批两轴审查发现类别版本路径，公开业务测试复现后补自动防线，再返回本批验收与财务一期开发。

### 触发场景

周期费用已确认，后来被取消为零并重新恢复待核实。期间费用类别合法停用再启用，类别版本由1变3；重述最终金额时报“费用类别已变化”，重新加载计划仍无法继续。

### 根因

取消把当前费用明细置为空，重述仍从计划创建时取类别版本，通用明细校验找不到历史行而回退到当前主数据。计划版本、原费用类别快照与类别现版三个身份被混用。

### 错误做法

用已取消的空明细承接历史上下文，或让已确认业务的关联恢复强制追随可变主数据。

### 正确做法

周期重述限定原计划、原对象、原月份和原类别，并从不可变原费用账单取得类别快照及版本。普通新增费用继续校验当前启用类别，不放宽该入口。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_recurring_paid_expense_can_be_cancelled_and_restated_without_recreating_payment` 覆盖类别1→停用2→启用3后的取消、恢复、重述；同时核对原付款不变、费用及应付/退款差额。
- 架构防线：`FinanceExpenseAdjustments::recurring` 的类别版本来自原账单，私有 `apply` 仅在专用周期路径使用原类别上下文。
- 已验证事实：新增类别启停步骤后，同一用例在 `FinancePreview::calculate` 报类别变化；修复后连同零额暂估取消共2项测试、87条断言通过。
- 尚未验证：小程序原生触控、键盘和读屏；全仓既有失败未修复。
- 后续建议：其他取消后恢复路径明确区分当前投影与不可变原记录，避免空投影丢失历史身份。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务一期第37批 | 周期取消后类别启停导致重述无法继续 | 首条往返用例未改变主数据版本，只验证费用和付款余额。 |

## PIT-0047：原业务范围改变后派生待办仍保留已处理状态

- 状态：已防护
- 首次发生：2026-09-08
- 最近发生：2026-09-08
- 复发次数：0
- 适用范围：周期费用月份结果与普通费用关联调整
- 相关问题：无

### 报告来源

- 生成原因：工作流要求
- 主工作流：用户级自定义
- 实际使用的 Skill：
  - `Matt Pocock / implement`（自动调用）
  - `Matt Pocock / tdd`（自动调用）
  - `用户级自定义 / impeccable`（自动调用）
  - `Matt Pocock / code-review`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
- 说明：工程审查发现原费用调整与周期待办联动缺口，经公开业务接口复现后补充边界防护，继续周期更正开发。

### 触发场景

周期月份已确认800元费用，随后从普通费用调整把归属移到别月或取消，原月份仍显示已处理且不能重新处理。

### 根因

周期结果以初次费用确认记录为来源，但原费用调整没有检查其下游周期范围是否仍成立。

### 错误做法

允许通用业务更正改变派生待办的对象、类别、月份或有效费用存在性，却保留派生状态不变。

### 正确做法

普通调整限于原周期范围内的正金额和说明。改变范围或取消须使用关联周期更正，同时处理月份状态和财务差额，并保留原事实。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_recurring_month_requires_expense_estimate_or_reasoned_none_and_cannot_be_consumed_twice` 的 final/estimated 两条路径，覆盖移月拒绝、取消拒绝及800元调整为900元成功。
- 架构防线：`FinanceExpenseAdjustments::confirm` 对周期来源按原计划对象、类别、受益月及正金额校验。
- 已验证：原实现实际确认移月，测试红；修复后费用专项18 tests、812 assertions通过，Spec reviewer关闭P2。
- 尚未验证：周期专用关联更正与月结阻断集成尚未完成；此处防护不等于这些功能已交付。
- 后续建议：实现周期专用更正时，同一账簿事务内更新合法差额与当前月份结果，原月份历史不得覆盖。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务一期第35批 | 普通费用更正移走原周期已确认费用 | 既有费用更正测试没有周期派生待办 |

## PIT-0046：财务启用只加载期初成本，遗漏截点之后的实物去向

- 状态：已防护
- 首次发生：2026-09-08
- 最近发生：2026-09-08
- 复发次数：0
- 适用范围：财务期初确认与库存成本承接
- 相关问题：PIT-0032（截点数量校验）、PIT-0044（实际日期重放）

### 触发场景

期初截点库存 100 单位、历史成本 200 元，正式确认财务前已销售 10 单位。实物库存为 90，但启用后的成本账仍保留 100 单位、200 元。

### 根因

未启用门店的库存钩子按设计跳过新成本账；期初确认仅创建截点来源，没有承接截点至确认之间已发生的实物流水。已有截点测试只校验期初保存数量，没有验证正式成本余额与销售去向。

### 错误做法

把期初数量改成当前量掩盖缺失；或再次执行库存出入库；或将无法配对的旧调拨当成已知零成本入库。

### 正确做法

在期初确认的同一事务和门店锁内承接原流水，沿原事实日期建立成本去向，校验成本数量与现存量一致；原销售退回恢复原份额，截点前退回的未知成本明确保留。无可靠入库成本、实物去向或调拨配对时阻断启用并回滚正式成本。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest` 的 `test_activation_carries_cutoff_stock_then_replays_intervening_sales_cost_without_moving_stock_again`、`test_activation_keeps_return_from_pre_cutoff_sale_unpriced_without_borrowing_opening_unit_cost`、`test_activation_rejects_unverified_inbound_cost_or_unpaired_stock_destination_atomically`。
- 架构防线：`FinanceCostBootstrap::withinTransaction`、既有 `FinanceCostLedger` 幂等事件、期初确认外层事务与 SKU 锁。
- 已验证：原红灯为预期 90、实际 100；增加交付更正退回后预期 188 元、实际未知；修复后期初与启用边界 39 tests、767 assertions 通过，两轴复审关闭发现项。
- 尚未验证：真实旧流水的完整迁移；旧入库、调拨核实入口以及旧售退回后续补价仍在开发，正式租户名单保持关闭。
- 后续建议：新增承接种类须覆盖启用前后连续事件，不只校验期初资料保存成功。
- 本次来源：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / prevent-repeat-pitfalls`、`Matt Pocock / code-review`；防重复工作流保存证据后继续财务一期开发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务一期启用衔接 | 期初数量正确但确认后的成本未减去已销售部分 | 既有测试验证截点数量，未贯通成本余额和启用后下一次销售。 |

## PIT-0044：补录历史实物流仍按确认顺序计算移动平均成本

- 状态：已防护
- 首次发生：2026-09-08
- 最近发生：2026-09-08
- 复发次数：2
- 适用范围：财务成本事件、采购实际退货和受其影响的后续库存去向
- 相关问题：PIT-0032（历史截点与实时状态混淆，计算层不同）

### 触发场景

先录入第一天到货 100 × 2 元及第三天到货 100 × 4 元，再补录第二天实际退离 10。原实现按确认时均价扣 30 元，实际应扣 20 元。

### 根因

成本事件保留了实际日期，但计算器只读取当前持仓。实际日期只用于期间归属，没有用于实物事件排序，后到货的成本参与了更早的退货。

返回入库和损失确认再次暴露历史重放边界：事件中间结果在后续补价前生成，新确认入口误将其作为最终成本快照；成本持仓已更新，业务结果却保留旧金额或待确认标记。

启用成本承接又把实物流水录入时间当作原交付日期，绕过正式交付入口已建立的事实日期规则；期初数量回退也会把晚录的截点前旧交付误算成本期变动。

### 错误做法

仅修改成本流水的业务日期，继续用当前混合成本计算历史退货。

### 正确做法

同一 SKU 出现乱序实物事件时，从期初按实际日期重放实物变化，同日保留确认顺序；后续成本确认沿重建后的来源去向补差。逐事件计算分录，再按来源、仓库、SKU、去向和业务日期比较原累计分录，只追加差额。后续销售及其库存对应差额均保留销售日期，已关闭期间通过现有规则前滚。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_backdated_purchase_return_replays_actual_cost_order_and_keeps_later_stock`，覆盖 20 元退货、后续销售由 285 重算为 290、原日期、幂等及后续采购价格调整。
- 架构防线：`FinanceCostLedger::recordWithinTransaction` 检测乱序并在同一账套锁与事务内重放；统一 `applyEvent`，不另建退货专用估价算法。
- 启用衔接防线：`FinanceStockFactTime::resolve` 供截点数量与成本承接共用，交付及运输损耗读取原交付事件日期。`FinanceBusinessWorkflowTest::test_activation_carries_cutoff_stock_then_replays_intervening_sales_cost_without_moving_stock_again` 的运输损耗样本修改前预期 `2026-08-11`、实际 `2026-09-08`；修复后启用边界 8 tests、245 assertions 通过。必要日期或来源无法核实则阻断，不按录入日补造事实。
- 返回和损失防线：`FinancePurchaseReturnResolutions` 从重放完成后的原退货去向差额或独立损失去向取得成本，不保存事件中间估价。`test_purchase_return_dispute_restores_original_cost_to_actual_warehouse_and_reclassifies_loss_without_stock_change` 覆盖已知暂估及未知成本补价、跨仓恢复和确认快照；初次红灯为预期 12、实际 8，扩展后与定向负量用例共 3 tests、132 assertions 通过。第23批财务、销售结算与仓库专项 192 tests、4418 assertions、1 skipped；两轴复审已关闭本次 P2，跳过项不计通过。
- 2026-09-09 客户实物退回扩展：同一原销售可包含多次交付，整单去向前后差会混入后续交付重估，不能视为本次退回成本；直接读取本次 `restore` 的中间结果又会漏掉本段最后执行的补价。`FinanceCustomerReturns::returnedCost()` 使用本次真实退回的来源份额，按重放后的原来源总价值核算；全部重算影响仍另列 `cost_impacts`。两条红测分别为预期4、实际5.666668和补价后预期6、实际4，保存在 `.scratch/finance-65-return-cost-red.log` 与 `.scratch/finance-65-return-reprice-red.log`。最终专项 `.scratch/finance-65-return-final-targeted.log` 为7 tests、289 assertions通过。来源：Matt Pocock / implement、tdd、code-review、diagnosing-bugs；用户级自定义 / impeccable、prevent-repeat-pitfalls。该段更新相同重放边界问题，完成后返回第65批页面与整体验证；尚未验证业务库和生产并发。
- 已验证：最小用例修改前预期 20、实际 30；修改后与负库存用例合计 2 tests、87 assertions 通过。
- 已验证补充：跨月测试保护上月库存 180、本月销售及剩余库存各 290，专项 2 tests、88 assertions；串行财务、销售、仓库及负库存回归 195 tests、4329 assertions、1 skipped。两轴复审已关闭跨月库存补差问题；一次并发干扰测试库的运行已作废，不计入通过结果。
- 尚未验证：业务库迁移和真机验收。
- 后续建议：新增实物事件复用成本事件入口，继续覆盖历史调拨与退回的依赖顺序。
- 本次来源：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / prevent-repeat-pitfalls`、`Matt Pocock / code-review`。因防重复工作流保存红绿证据，完成后继续采购退货开发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务一期采购实际退货 | 到货后补录更早退离 | 原成本测试覆盖混批均价和后补价格，未覆盖实物事件录入顺序不同于发生顺序。 |
| 2026-09-08 | 财务一期退货争议处置 | 历史返回或损失的确认快照保留补价前成本 | 既有防线验证最终持仓及实际退离，未验证返回、损失入口对重放中间结果的消费。 |
| 2026-09-08 | 财务一期启用成本承接 | 晚录交付或运输损耗错入录入月 | 正式交付入口已沿原事件日期，新增启用入口自行采用实物流水创建时间。 |

## PIT-0045：新增允许负库存的实物入口遗漏异常待办

- 状态：已防护
- 首次发生：2026-09-08
- 最近发生：2026-09-08
- 复发次数：1
- 适用范围：采购实际退货及返回入库、负库存来源和最高权限异常待办
- 相关问题：无

### 触发场景

商品实际从漏记调拨的空仓退离，原实现保存负现存量和成本缺口，但既有负库存待办列表为空。

### 根因

新实物路径只接入库存及成本服务，没有把新增负量连接到既有归因和待办模型；成本缺口记录不能替代可处理的业务待办。

返回入库阶段再次暴露同一归因链路缺口：普通后续入库只补平等待入库的来源，不能表达原退货实际运回对其自身开放来源的定向恢复。

### 错误做法

把确认结果中的负库存提示视为异常处理已完成，或把已有负量全部重复归因到本次退货。

### 正确做法

按本次操作前后负现存量的增加额，在同一事务创建原始归因和待办，引用退货单及明细。非交付来源使用空的交付明细引用，保留真实交付明细的唯一约束。

原商品实际返回同仓时，从原退货不可变确认结果定位归因，优先核减该来源；恢复量取实际负现存量减少额，不删除来源记录，并追加自动处理动作。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_purchase_return_retains_unknown_cost_and_negative_source_and_rejects_duplicate_or_excess_quantity` 通过公开待办接口验证来源可见，连续两次退货分别产生 10 的未解决量。
- 架构防线：`StockService::outboundFinancePurchaseReturnWithinTransaction` 在实物流和成本入账事务内调用 `NegativeInventoryLogic::purchaseReturnWithinTransaction`，任一步失败整体回滚。
- 已验证：修改前待办预期 1 条、实际 0 条；修改后与历史成本用例合计 2 tests、87 assertions 通过。
- 已验证补充：串行财务、销售、仓库及负库存回归 195 tests、4329 assertions、1 skipped；两轴复审确认来源、事务和空交付引用约束。
- 返回入库防线：`FinanceBusinessWorkflowTest::test_return_back_heals_its_own_negative_source_before_an_earlier_unrelated_return` 初次预期原来源剩余 0、实际仍为 10；接入定向补平后，与争议处置及成本专项合计 15 tests、164 assertions 通过。第23批扩大专项最终 192 tests、4418 assertions、1 skipped，两轴复审关闭问题；前述 195 项为原退离批次证据，不能与本次计数混用。
- 尚未验证：业务库迁移和真机验收。
- 后续建议：所有新增的允许真实负库存的入口都必须验证归因与待办，不用成本缺口代替业务闭环。
- 本次来源：与 PIT-0044 相同。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-08 | 财务一期采购实际退货 | 空仓真实退离 | 初始测试只断言库存与成本未知，未断言用户可访问的异常待办。 |
| 2026-09-08 | 财务一期退货争议返回 | 第二次退离实际返回，原开放负量没有关闭 | 原防线只覆盖负量创建，未覆盖同源返回对开放及保留状态的定向恢复。 |

## PIT-0043：提前截断精度改变金额或阈值判断

第62批补充（2026-09-09）：盘盈来源金额直接截断到分，截止300件共800元、盘盈1件时，库存成本应为1202.67元（含盘点后100件400元入库），却为1202.66元。按现有来源金额精度先四舍五入到分，并保留快照中的六位差额原额。`test_inventory_count_confirmation_applies_cutoff_difference_at_original_cost_after_later_inbound` 的 `rounded_gain` 数据集在 `.scratch/finance-62-review-red-final.log` 稳定复现，修复后盘点专项9 tests、345 assertions通过。最近发生2026-09-09，累计复发次数2；本次实际来源依次为 Matt Pocock / implement、tdd，用户级自定义 / impeccable，Matt Pocock / code-review、diagnosing-bugs，用户级自定义 / prevent-repeat-pitfalls。完成防线后返回盘点前端；业务库与原生仍未验收。

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-09
- 复发次数：2
- 适用范围：已启用财务的销售逐行金额计算、小程序显示、采购重量差阈值判断及盘盈金额舍入
- 相关问题：无

### 触发场景

客户结算重量 2.0050 斤、单价 1.23 元，采用逐行四舍五入到分。

采购差量 10000.0001、基数 1000000，比例略大于 1%，显示截断到六位后仍为 1.000000%，不得因此降低复核权限。

### 根因

`bcmul(..., 2)` 是截断运算，不能表达四舍五入；前端多个金额入口如果只传行数据、遗漏当前精度，也会继续走旧账套截断分支。

同一根因在采购复核复发：业务判断前先把精确比值截为显示精度，再比较阈值，丢失了决定是否超限的尾数。

### 错误做法

直接把保留两位小数当作四舍五入，或只修改总额而保留商品行头的旧算法。

### 正确做法

先保留六位原额，再按本次规则逐行四舍五入；显示与合计统一使用相同规则。原额、自动取整差和人工抹零分别保留，旧正式快照不重算。

比例阈值使用精确交叉相乘比较 `绝对差 × 100` 与 `基数 × 比例上限`，显示格式只影响展示。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_sales_precision_rounds_each_line_and_preserves_automatic_difference_separately_from_manual_rounding` 初次实际 2.46、预期 2.47，修正后通过；另覆盖默认版本冲突、专项权限和撤权重试。
- 自动化防线补充：`FinancePurchaseDifferenceTest::test_review_threshold_uses_exact_ratio_before_display_rounding` 在旧实现中应升级但返回 false；改为八位精度交叉乘法后通过，专项 2 tests、11 assertions。Standards 轴确认覆盖了恰好相等和显示相同但真实超限两个边界。
- 架构防线：`FinanceSalesPrecision::amount` 统一后端计算；小程序 `calculateSettlementLineAmount` 统一行头、行内与合计，`scripts/finance-sales.test.mjs` 实际执行两处组件方法验证结果一致。
- 已验证：精度专项 4 tests、125 assertions；包含财务及销售结算的回归 121 tests、2589 assertions；前端精度与销售流程 25 tests。
- 尚未验证：业务库迁移、微信实际排版和触控验收。
- 后续建议：采购金额计算复用同等精确的逐行四舍五入规则，不能用截断代替。
- 本次来源：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / prevent-repeat-pitfalls`、`Matt Pocock / code-review`；依照防重复工作流保留验证证据，完成后继续分次交付结算开发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务一期销售精度 | 新精度遇到第三位及以下小数，后端和旧行头显示截断 | 旧测试主要覆盖能精确到分的乘积，没有跨显示入口验证本次规则。 |
| 2026-09-08 | 财务一期采购结算 | 极小幅度超限被截断后的比例掩盖 | 原防线只覆盖金额四舍五入，未覆盖使用显示精度比较权限门槛；已新增真实规则函数红绿测试。 |

## PIT-0042：用订单首次日期代替分次实际交付日期

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：1
- 适用范围：客户对账交付附表、按期间汇总的交付查询、旧整单收入和默认付款日、后续交付后的原版本覆盖量
- 相关问题：PIT-0028（来源身份选择）

### 触发场景

同一订单同一商品在两天分别交付 2 斤和 3 斤，查询第二天的对账交付附表。

### 根因

履约会复用销售订单并累计销售行实重，但订单日期仍为首次交付。按订单日期筛选累计数量无法表达每次交付的时间。

### 错误做法

使用 `sales_order.datetimesingle` 与 `order_goods.base_quantity` 直接生成按日交付附表。

### 正确做法

按 `fulfillment_delivery_event.delivered_time` 和 `fulfillment_delivery_item` 保存实际日期、重量及来源，先关联正式版本覆盖，再筛对账期间；实重纠错使用独立纠错记录。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_statement_keeps_each_partial_delivery_on_its_actual_day`；首次执行实际返回 0 项而预期 1 项，修正后返回第二天 3 斤。
- 架构防线：`FinanceStatementSnapshot::pendingDeliveries` 从交付事件读取，不从销售累计行推测日期。
- 复发防线：`FinanceLegacySales` 以真实交付日期建立初次结算上下文；跨日首次转入逐项分次结算，已有原正式版遇后来交付时保留原覆盖量，`SalesSettlementLogic` 更新金额时不覆盖后来累计实交。上下文在修改库存及商品行之前取得并传入记账，避免把自己的合法实重纠错当作后来交付。
- 2026-09-07 已验证：初次失败的默认付款日为9月12日、期望9月6日；跨日整单错误地确认250元；后来交付使原版实交从2斤变为5斤。修复后新增日期、分次引导、旧版调价及合法实重纠错测试通过，专项5 tests、155 assertions；原禁止覆盖量变更不会生成无法确认的重量差待办。
- 本轮验证来源：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / prevent-repeat-pitfalls`、`Matt Pocock / code-review`、`用户级自定义 / impeccable`。相同根因扩展到旧金额入口，更新原记录而不新建；完成后返回财务第十四批编译与采购开发。
- 已验证：上述隔离数据库回归完成红绿验证；本批前端来源标识使用真实交付明细 ID。
- 尚未验证：生产迁移和微信真机显示。
- 后续建议：采购与履约报表也应先明确事件粒度，再按期间汇总。
- 本次来源：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`Matt Pocock / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`；本记录依照防重复工作流保存，完成后继续财务对账开发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务第九批 | 跨日追加交付在对账期间丢失 | 首轮用例只有一次交付，未覆盖订单身份复用后的事件日期。 |
| 2026-09-07 | 财务第十四批 | 旧整单首次金额确认仍取开单日，后来交付累计量又覆盖旧版展示 | 原防线仅保护对账附表，新分次入口也未覆盖旧金额确认和旧版调价路径。 |

## PIT-0041：已消费预收整笔替换导致合法纠错无路可走

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：原收款关联更正与已使用预收
- 相关问题：PIT-0038（通用来源边界）

### 触发场景

预收 100 元已真实退回 20 元，仅更正原到账的错录账户也被阻止；真实退回不能当作不存在而撤销。

### 根因

更正统一撤销旧派生来源再新建，但后续业务已经引用旧来源，余额保护把合法录错更正也变成不可恢复的阻断。

### 错误做法

要求用户先撤销真实退回，或覆盖旧来源及既有处理关系。

### 正确做法

保留已消费预收身份，追加核定金额及业务日期版本；新金额覆盖已消费额，客户保持一致，日期不晚于有效的使用或真实退回日期。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_consumed_advance_keeps_its_reference_when_original_receipt_account_amount_or_date_is_corrected` 红绿覆盖账户、日期、金额及连续更正；来源原行保持 100，退回 20 后核定 120 再改 110，余额依次为 100、90，实际交易总数始终为 2。
- 架构防线：`FinanceAdvanceRevisions` 追加版本，`FinanceLedger` 当前投影，通用更正不重复撤销前次金额差额。
- 已验证：专项数据库回归及标准、规格定向复核通过。
- 尚未验证：生产数据迁移与真机操作。
- 后续建议：其他已消费派生余额的纠错先明确来源身份及有效版本，避免无操作路径的保护。
- 本次来源：`Matt Pocock / implement`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`Matt Pocock / prevent-repeat-pitfalls`；完成防线后继续原收款退回交付。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务第八批 | 真实退回后的原预收更正 | 旧测试只覆盖未消费来源整体替换，没有验证后续事实不能撤销时的合法纠错路径。 |

## PIT-0039：JSON 数字与绑定字符串比较导致额度漏计

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：财务 JSON 快照中的主体、真实交易关联查询
- 相关问题：无

### 触发场景

原收款已退回 200 元，再申请超过剩余 800 元的退回。

### 根因

`JSON_EXTRACT` 返回 JSON 数字，ORM 参数按字符串绑定，直接等值比较没有匹配原退回记录，额度累计变为零。

### 错误做法

假定 JSON 数字与普通 SQL 整数列使用同样的隐式类型转换。

### 正确做法

对已受正整数校验的业务身份，将 JSON 解包并显式 CAST AS UNSIGNED 后比较。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_partial_receipt_return_reopens_only_selected_debt_and_preserves_receipt_and_source_dates`；修复前错误接受 801 元，修复后拒绝，余额和资金不变，并覆盖客户记录筛选。
- 已验证：真实数据库红绿测试通过。
- 尚未验证：不同 MySQL 发行版本；部署前仍需执行迁移和关联查询验收。
- 后续建议：JSON 身份查询保持显式类型，不靠隐式比较。
- 本次来源：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / prevent-repeat-pitfalls`、`Matt Pocock / code-review`；完成防线后继续原收款退回批次。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务第八批 | 原退回未计入可退额度 | 原核销测试按普通列关联，未覆盖 JSON 交易身份查询。 |

## PIT-0040：构建出的子查询被 ORM 当作普通值

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：财务更正后有效单据集合
- 相关问题：PIT-0039（关联查询结果漏计）

### 触发场景

退回中的应收恢复由 200 更正为 250 元，查询原收款剩余可退额度。

### 根因

把 `buildSql()` 返回的子查询字符串交给 `whereNotIn` 值参数，旧更正记录没有被有效排除，累计同时包含 200 和 250。

### 错误做法

把 SQL 表达式字符串与查询值参数互换。

### 正确做法

使用明确的 SQL 表达式入口嵌入 Query Builder 构建的子查询；身份已由服务器租户上下文约束，不拼接客户端字符串。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_receipt_return_and_its_correction_share_original_capacity_without_second_cash_transaction`；修复前剩余为 550，修复后为 750。原收款版本选择也覆盖更正后的有效记录。
- 已验证：真实数据库红绿测试通过。
- 尚未验证：生产执行计划与大数据量；不将本地测试当压测。
- 后续建议：子查询集合使用原生表达式或闭包，不传普通值参数。
- 本次来源：与 PIT-0039 相同。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务第八批 | 退回更正后的有效累计 | 旧测试未验证更正后再次计算剩余可退额度。 |

## PIT-0038：通用来源引用绕过业务类别的读取权限

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：财务草稿关联来源投影
- 相关问题：PIT-0036（敏感凭证独立授权）

### 触发场景

只有应收经办权限的员工保存应收付款日草稿，将来源引用填写为同店工资来源，再读取草稿详情。

### 根因

通用账本解析器只负责租户隔离；详情投影未再核对来源类别和主体，误将同店来源都当作当前业务可读对象。

### 错误做法

对入口业务授权后直接展开任意草稿中的来源引用。

### 正确做法

返回关联来源前同时校验其类别属于入口业务 policy.sources，且主体与当前草稿匹配。租户校验不能替代业务权限。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_due_draft_cannot_read_salary_source_through_current_date_projection` 使用真实逻辑入口；修复前返回测试工资金额和姓名，修复后明确拒绝。
- 架构防线：`FinanceBusinessLogic::detail` 使用授权后的业务策略校验关联来源。
- 已验证：数据库回归已红绿验证。
- 尚未验证：真实微信页面及生产权限配置。
- 后续建议：新增通用来源展开保持同一类别和主体边界。
- 本次来源：`Matt Pocock / implement`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`Matt Pocock / prevent-repeat-pitfalls`；审查确认根因后建立防线，返回客户往来批次验证。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务客户往来第七批 | 应收日期草稿读取同店工资来源 | 原授权测试覆盖直接工资入口，未覆盖新增的草稿关联来源投影。 |

## PIT-0034：业务更正后丢失已变化的判重身份

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-08
- 复发次数：1
- 适用范围：财务实际收付、渠道更正及普通费用收款对象更正
- 相关问题：无

### 触发场景

银行到账误选现金，关联更正为银行后再次按同交易号登记。

### 根因

判重键含渠道，但更正只沿用交易ID、不保留新渠道身份，导致已有事实换一个键后被当作新交易。

### 错误做法

只检查最初交易行，或覆盖旧键而释放原身份。

### 正确做法

`finance_transaction_identity` 追加并永久保留新旧渠道别名，唯一键与锁定读取保证归属同一真实交易。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_correction_registers_new_channel_identity_and_preserves_old_alias`；修复前真实路径错误允许第二次登记，修复后新旧渠道均拒绝。
- 已验证：专项回归通过；规格定向复核 resolved。
- 尚未验证：生产跨店并发负载；不将本地验证冒充压测。
- 后续建议：新增渠道仍使用同一身份登记边界。
- 本次来源：`Matt Pocock / implement`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`Matt Pocock / prevent-repeat-pitfalls`；审查发现后保留原开发步骤，建立失败用例并修复，随后返回财务一期实现。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务收付款 | 同交易更正账户渠道 | 原判重测试没有改变渠道。 |
| 2026-09-08 | 费用关联调整 | A对象的费用来源X改为B，再登记B/X重复产生费用与应付 | 原防线只覆盖真实资金交易渠道别名，没有覆盖费用来源的收款对象身份变化。 |

2026-09-08 费用身份防线：`FinanceExpenseIdentities::claim` 在账套事务内保留原对象及历次更正对象的来源编号，`finance_expense_identity` 以门店、对象和来源编号联合唯一约束，同一别名只能归属同一费用。`FinanceBusinessWorkflowTest::test_expense_reduction_after_partial_payment_creates_only_excess_refund_and_preserves_original_cost` 从公开接口复现原实现允许再次登记B/X，修复后拒绝；同时检查更正对象不能撞入另一笔独立费用。实际使用 `Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / prevent-repeat-pitfalls`，防护后返回费用调整开发。尚未验证生产并发压测；后续来源身份变更沿用别名保留规则。

## PIT-0035：同一次核销的两侧余额落在不同月份

日期：2026-09-09（第60批补充）

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（自动调用）。
- 说明：原任务为财务一期已用预收跨月更正；在月报与资金期间不一致处补充回归防护，然后返回采购及其他未完成流程。以下来源只说明本次补充，不追认早期记录的执行顺序。
- 页面补充实际使用 `用户级自定义 / impeccable`，沿既有报表明细展示期间更正组成；源码审查通过，原生验收仍受限。
- 2026-10-12 利息补充来源：沿用 `Matt Pocock / implement` 主任务；实际使用 `用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`Matt Pocock / code-review`，按已授权的 `FinanceBusinessLogic` 公开入口做隔离红—绿验证及独立双轴静态复审。Codegraph 是结构分析工具，不列为 Skill。

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-10-12
- 复发次数：8
- 适用范围：预收抵扣、已用预收跨月更正、后续资金认领、历史销售贷项、未知日期客户和供应商贷项冲销、账户互转结清事实重投影与期间对账快照，以及借款利息费用受益月与实际付款月的独立归属
- 相关问题：PIT-0032（时点含义不同）

### 触发场景

上月预收抵扣本月应收，上月尚未结账。

### 根因

应收采用较晚的核销生效日，预收却按到账月份一次汇总消耗，两侧期间不一致。

### 错误做法

先按来源到账月减少全部预收，再分别确定应收核销月份。

### 正确做法

逐项把已确认核销的业务日期、生效日和入账月用于对应预收消耗，并保留核销明细关联。
历史销售更正还必须把关联贷项核销与收入差额统一放入本次调整期间；原业务日期和生效日期继续保留，不能把启用日当作当前确认日。
未知日期期初贷项抵扣后月应付时，冲销必须以原分录实际入账月为基准，再按关账规则转入开放期间；不能由业务日期重新推导原期。
对账读取同类核销时也必须以已记录的目标月份约束截止范围，不能用启用日提前减少旧期余额；只能确定月份时按月展示，未知生效日期继续保留为空。
已用预收更正保留来源身份时，月报按每次资金冲销和替代分录的实际入账月投影原预收组成移出及新组成移入，金额差额不得再叠加一次。已结账原资金的替代影响与反向影响都进入当前确认月，原业务日期仍保留。
利息费用与现金不是必须配对到同月的两侧余额：新发生利息按真实受益月及关账规则入费用，现金与归还本金按实际付款日及资金关账规则入账。不能复用付款 `$month` 确认旧受益月费用；启用前已核定利息须沿合法期初费用待付结清，不新增启用期费用。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_advance_consumption_and_receivable_allocation_use_same_effective_period`；修复前实际得到8月与9月错配，修复后两侧均为9月。
- 已验证：专项通过，规格复核 resolved。
- 销售复发防线：`FinanceBusinessWorkflowTest::test_historical_sales_credit_posts_both_sides_in_confirmation_month_even_when_activation_month_open`。移除历史差额期间修正的临时缺陷变体实际出现 `2026-09` / `2026-08`，正式源码同一用例通过；不以余额总额守恒替代期间配对验证。
- 供应商贷项复发防线：`FinanceBusinessWorkflowTest::test_unknown_date_opening_supplier_credit_uses_target_month_and_rejects_foreign_or_excess_allocation`。新增未知日期抵后月应付再冲销的组合断言，修复前实际得到 `2026-08` 而期望 `2026-09`；修复后 1 项测试、45 条断言通过，两侧原入账期与余额恢复均获验证。
- 供应商对账复发防线：同一公开用例增加旧期与当期快照断言；修复前旧期应退款实际 `20.00` 而期望 `50.00`，修复后 1 项测试、49 条断言通过。写入期间正确不能替代对读取截止口径的验证。
- 尚未验证：完整月报快照尚在后续开发范围。
- 后续建议：待认领核销沿用两侧期间配对，不重复实现日期推导。
- 本次来源：与 PIT-0034 相同；使用实际失败用例防止期间含义混淆复发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 预收抵扣 | 不同业务月份的预收和应收 | 原金额守恒测试仅覆盖同月。 |
| 2026-09-07 | 销售新账套接入 | 启用后跨月更正历史销售，启用月仍开放 | 原防线覆盖预收的两侧核销，没有覆盖历史销售收入差额与贷项核销的期间一致性。 |
| 2026-09-08 | 供应商贷项抵扣 | 日期不详期初贷项抵后月应付后反向，启用月仍开放 | 原测试分别覆盖已知日期反向与未知日期正向，遗漏组合场景；反向从业务日期重推期间，丢失原分录实际入账月。 |
| 2026-09-08 | 供应商对账 | 后月抵扣之后生成启用月份快照，旧期应退款提前减少 | 原防线检查了正反分录月份，未覆盖快照读取仍回落到启用日的期间筛选。 |
| 2026-09-08 | 普通费用调整 | 上月费用已结账，本月调减产生的应退款仍用原发生日进入旧期对账 | 原测试仅让受益月在上月，原发生日仍为今天，未覆盖新增义务来源的截止时点。 |
| 2026-09-09 | 财务一期第60批 | 已退回部分预收后向前／向后改到账月份，或原已结月改为另一个未结月 | 原防线验证当前余额及同月日期对账，没有验证保留来源身份后的月报归属；替代入账只看新业务日期，未承接原现金已封账的确认月边界。 |
| 2026-09-09 | 财务一期第68批 | 未知日期期初客户贷项抵扣本月应收后，生成上月对账时贷项余额提前由50降为20 | 原快照月份防线仅作用于供应商；新增客户抵扣虽保存正确月份，读取仍回落到启用日。 |
| 2026-10-12 | 完整财务引导及资金新增功能的最终 Spec 复核 | 本月实际归还借款时，上月未结的新利息费用错误入付款月；启用前利息也可被重复确认为新费用 | 原资金测试只覆盖同月新利息及已确认待付利息，没有同时覆盖受益月未结、已结和早于启用月；误把付款月复用于费用分录。 |
| 2026-09-13 | 财务一期账户互转更正 | 已结月存在到账和返还后更正转出，本金替代来源进入当前月而重投影余额仍写入旧月 | 原防线覆盖历史资金更正和快照，但没有覆盖“重投影来源与其余额分录必须经过同一关账路由”。 |

2026-09-09 第68批补充：`FinanceStatementSnapshot::capture` 对 `customer_credit_allocate` 的未知生效日分录按保存的归属月份限制截止范围，关联反向沿用同一规则；其他客户真实资金业务仍保留其原日期口径。`test_unknown_date_customer_credit_keeps_effective_date_unknown_and_limits_staff_foreign_and_excess_allocations` 覆盖旧期50、本期20、明细仅显示已知月份及撤销后两期50。原红 `E:/object/BeiMi/.scratch/finance-68-credit-targeted.log` 为5 tests、241 assertions、1 failure；修复后 `finance-68-credit-targeted-green.log` 为5 tests、257 assertions通过，包含贷项退款共享余额及供应商回归。一次重跑因隔离服务停止产生5 errors、0 assertions，恢复3307服务后得到上述绿色终态，该环境失败不计为业务验证。实际使用 `Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`，两轴静态复核clear。尚未验证本批生产部署和真机；后续新增无真实日期的核销类型须同时核对正反分录与期间读取。防护后返回客户贷项抵扣提交与剩余财务功能。

2026-09-09 自动防线：`test_consumed_advance_date_correction_keeps_cash_and_customer_months_consistent` 覆盖向前／向后移动、已结来源、改回已结月、连续日期更正和更正后再封账；金额不变时不生成零分录。原红 `.scratch/finance-60-date-red.log` 4 tests、126 assertions、3 failures；修复后相关回归 `.scratch/finance-60-regression.log` 14 tests、523 assertions 通过。当前总余额正确并不能证明各月正确，测试同时比较客户预收、现金、相邻月承接及原冻结快照。尚未验证：本批生产部署及真机；后续建议：其他保留来源身份的日期更正也须核对关联分录期间，不能从最新业务日期重推历史入账。

审查补充：暂估结账必须与普通结账同样冻结；`.scratch/finance-60-review-red.log` 同时复现暂估旧月错入和并发关账旧快照错入。期间更正明细缺失由 `.scratch/finance-60-movement-red.log` 两例复现，现按资金分录保存的入账月提供可追溯的组成；季年汇总、Excel 和页面均接入。最终 `.scratch/finance-60-final-php.log` 28 tests、1409 assertions 通过，前端专项 14 tests 与 source integrity 通过，两轴复审关闭全部发现项。

2026-09-08 费用时点防线：原发生日保留在费用快照与分录业务日期；本次义务生效日独立保存为 `obligation_date`，用于新增应付/应退款及对应余额调整的生效日。费用仍按真实受益月及关账规则入账，不能把本次退款倒灌旧期。上述费用公开用例增加原发生日在已结上月的供应商对账：修复前上月应退款为70.00（应为0.00），修复后上月应退款0.00、费用应付300.00保持。本次实际使用 `Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / prevent-repeat-pitfalls`。完成防护后继续费用调整页面；完整月报尚未完成。

2026-09-13 账户互转重投影复发：已结月的转出先发生到账与返还、再关联更正转出本金时，`FinanceAccountTransfers::rebaseSettlements()` 曾把原结清快照的 `posting_month` 直接写入新余额分录。新来源本身已按 `FinanceLedger::postingMonth()` 进入当前开放月，余额分录却倒灌到已结月，导致同一更正的来源与余额期间分裂。现保留原到账／返还的日期和月份于重投影快照与明细中，但余额分录统一通过 `FinanceLedger::postingMonth($actualDate)` 进入当前合法入账月。自动防线 `FinanceBusinessWorkflowTest::test_closed_month_transfer_out_correction_rebases_settlements_without_rewriting_history` 覆盖到账、返还、已结月、关联更正和历史资金报表冻结，断言旧来源替代、替代来源承接 650 元、重投影余额分录入当前月且历史账户与在途快照仍为 4250/750。修复前用例的旧断言会在新来源被归入当前月时错误读取已结月；补充当前入账月断言后，修复版本以 1 test、45 assertions 通过。实际使用 `Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`；后续新增“历史结清事实重投影”能力必须同时验证事实日期、分录入账月、当前余额和冻结快照。

2026-10-12 利息费用月份复发防护：`FinanceFunds::confirm` 对 `new_expense` 先拒绝早于启用月份的受益月，再以 `$ledger->postingMonth(max($benefitMonth . '-01', $activation))` 独立确定费用期间；现金与本金仍沿真实付款日。公开防线 `FinanceFundsWorkflowTest::test_new_interest_uses_benefit_month_and_respects_closed_period` 的未结/已结两个 provider 检查前月费用归属及冻结快照不变；`test_pre_activation_interest_cannot_be_recognized_as_new_expense` 检查拒绝、借款与账户余额回滚及无新费用。只在已授权隔离库执行 `.scratch/finance-interest-period-red-green.ps1`：临时移除该新边界并复用付款月时，`.scratch/finance-interest-period-red.log` 为 3 tests / 10 assertions / 2 failures，准确暴露 `2026-09` 费用错入 `2026-10` 及启用前利息被确认为新费用；正确源码经 `finally` 按原字节恢复后，`.scratch/finance-interest-period-green.log` 为 12 tests / 81 assertions，通过全部资金用例并确认源码字节恢复。Standards 与 Spec 两轴独立静态复审均 clear，未把合法的现金/费用跨月误报为缺陷。主任务较早的完整组合回归为 419 tests / 13,986 assertions，通过；本次新增三个利息场景由最终 12 项资金专项验证，两轮包含重叠用例，不相加为新的总数；没有访问真实门店、部署或调整生产时钟。最终 Codegraph 同步由主任务在全部文件写入后统一执行，生产和原生交互验收仍按主任务限制汇报。防护后返回主任务最终验证与交付。

## PIT-0036：敏感凭证复用公共上传或缓存存储

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：工资与其他财务核验图片
- 相关问题：无

### 触发场景

工资查看权限被撤销后继续访问原图，或日常运行框架清缓存命令。

### 根因

公共静态图片绕过控制器授权；把私密图片迁入 `runtime` 又使长期证据落入框架默认递归清理范围。

### 错误做法

仅隐藏素材列表，返回永久公共URL；或把“非公开目录”等同“持久目录”。

### 正确做法

凭证存于非公开、非缓存的 `storage/finance-evidence`，元数据仅暴露图片ID，每次内容读取重新检查身份、门店及对应业务权限，工资继续独立授权。原图须与数据库一起纳入业务备份。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_salary_evidence_is_private_and_each_read_rechecks_identity_store_and_permission`；覆盖匿名、跨店、撤权、无公开URL及实际存储边界。去掉读取授权的临时缺陷变体稳定失败于 revoked，正式实现通过。
- 前端防线：`scripts/finance-business.test.mjs` 验证每次预览调用鉴权API，拒权后不回退旧图片链接。
- 已验证：授权与存储边界测试通过；标准复核已确认原公共URL绕过消除。
- 尚未验证：生产存储权限、备份恢复和微信真机预览；正式部署验收仍须完成。
- 后续建议：敏感附件统一复用私密读取边界，不借用公开素材上传。
- 本次来源：与 PIT-0034 相同；对审查确认的可重复泄露路径建立代码及测试防线后返回原任务。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 工资付款凭证 | 撤权后旧URL仍可读；私密迁移初版落入runtime | 原测试仅校验单据读取，没有校验原图读取和长期存储范围。 |

## PIT-0037：重复登记纠错强制保留正数替代交易

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：实际收付款的误录重复处理
- 相关问题：PIT-0034

### 触发场景

无外部交易号的一笔收款被误登记两次，需要消除多余影响。

### 根因

关联更正仅支持正数替代收付款，缺少以保留真实记录为依据的完整反向路径。

### 错误做法

把更正金额填零套入实际收付，或用真实退款减少误录资金。

### 正确做法

专用重复反向动作关联同门店仍有效、同业务类型及账户金额日期的保留记录，只追加反向账务影响，保留原始登记和核验理由，不新增退款事实。

### 防线

- 自动化防线：`FinanceBusinessWorkflowTest::test_duplicate_reversal_keeps_one_transaction_effect_and_does_not_create_refund`；实现前缺少动作而失败，修复后保持一份有效金额且没有新增资金交易。
- 已验证：专项通过，规格定向复核 resolved。
- 尚未验证：生产重复样本迁移和真机操作。
- 后续建议：真实退票继续走独立资金业务，不能借用内部重复反向。
- 本次来源：与 PIT-0034 相同；补齐实际业务纠错类型，避免万能余额修改。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 原交易更正 | 重复记录须完整消除影响 | 原测试仅覆盖3000更正为1000，没有覆盖多录一份记录。 |

## PIT-0032：期初截点数量被实时库存替代

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：期初库存承接与历史截点核对
- 相关问题：无

### 触发场景

启用日前有10单位库存，启用后出库至8或售罄，再补录期初。

### 根因

校验直接采用实时 `on_hand_qty`，并只枚举当前非零库存，混淆历史截点与查询时点。

### 错误做法

要求用户把已核实的历史数量改成当前量，或把当前售罄等同截点无库存。

### 正确做法

回退启用截点之后实际库存流水的净变动，对全部库存余额记录计算 `cutoff_qty`；按截点数量核对、承接成本，不重复入库。

### 防线

- 自动化防线：`tests/unit/FinanceOpeningWorkflowTest.php` 的 `test_inventory_cutoff_reverses_later_movements_and_does_not_omit_sold_out_sku` 覆盖余8、售罄0、错误填当前量与正确期初确认。
- 已验证：隔离进程加载“改回实时量”的临时缺陷变体时用例失败；正式实现通过。期初专项30项、489断言通过，规格复核 resolved。
- 尚未验证：真实门店旧流水的迁移完整性；正式启用仍受迁移验收门禁控制。
- 后续建议：其他时点报表复用明确截点与来源净变动的计算方式。
- 本次来源：`Matt Pocock / implement`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`Matt Pocock / prevent-repeat-pitfalls`；工程审查发现可复发根因后建立防线留档，随后返回财务一期开发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 完整期初承接 | 启用后发生库存变动再核对期初 | 原测试只有截点后无变动的数量样本。 |

## PIT-0033：确认快照锁未覆盖权威库存写入

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：期初确认与库存变动并发
- 相关问题：PIT-0022（事务快照可见性，根因不同）

### 触发场景

期初确认读取库存之后，另一事务对已有或新建库存余额执行入出库。

### 根因

确认只锁准备资料行，与权威库存写入口的SKU、仓库和余额锁不相交；普通读取还可能沿用较早的一致性快照。

### 错误做法

把对准备资料的事务锁或旧快照哈希校验当成对库存事实的并发保护。

### 正确做法

确认先锁定门店SKU和仓库范围及库存余额，再用锁定当前读核对库存和流水，保护已有SKU新增余额的情况。

### 防线

- 自动化防线：`FinanceOpeningWorkflowTest::test_opening_stock_lock_blocks_the_shared_sku_lock_even_before_a_balance_exists` 使用两个独立PDO连接，验证持锁期间另一个连接取得1205、释放后成功。
- 已验证：隔离进程加载“移除共享锁”的临时缺陷变体时测试失败；正式实现通过，标准复核 resolved。
- 尚未验证：生产并发量下的锁等待性能；当前不宣称已完成生产压测。
- 后续建议：其他确认快照明确列出共享写入锁，避免仅对草稿加锁。
- 本次来源：`Matt Pocock / implement`、`用户级自定义 / impeccable`、`Matt Pocock / code-review`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`Matt Pocock / prevent-repeat-pitfalls`；工程审查发现可复发根因后建立自动化防线，随后返回财务一期开发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 完整期初承接 | 确认与库存写入交错 | 原单连接测试无法证明不同模块使用同一把事务锁。 |

## PIT-0031：跨身份表的同号 ID 进入员工权限查询

- 状态：已防护
- 首次发生：2026-09-07
- 最近发生：2026-09-07
- 复发次数：0
- 适用范围：财务启用准备 API 的小程序员工权限与后台身份边界
- 相关问题：PIT-0020（不同根因：该项是正确用户令牌被拒绝）

### 触发场景

非 root 后台管理员 ID 恰好与本门店获授权的小程序员工用户 ID 相同，访问财务准备接口。

### 根因

调用通用员工权限查询前只传递数字身份，未先确认 `jxcFromUserToken`。后台 `adminId` 被当成 `userId`，导致两张独立身份表发生碰撞。最高权限分支区分身份类型，并不能保护其后的员工权限回退。

### 错误做法

把后台管理员 ID 与小程序用户 ID 视为同一身份空间，或以拥有全部可分配权限推导最高权限。

### 正确做法

财务接口先辨别由认证中间件注入的身份类型。只有小程序用户身份进入员工权限分支，后台身份仅按当前门店 root 校验；客户端参数不能选择身份类型。

### 防线

- 自动化防线：`tests/unit/FinanceSetupWorkflowTest.php::test_nonroot_backend_identity_cannot_inherit_a_same_number_employee_permission`；修复前返回准备资料，修复后拒绝并隐藏能力。
- 架构防线：`FinanceSetupLogic::authorize` 和工作台能力输出共用 `isUserIdentity` 限制。
- 决策与知识：本记录。通用 `WorkforceLogic` 其他调用处不属于本批修复范围，未宣称全仓同类风险已消除。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-07 | 财务首批开发 / code-review | 新准备接口复用员工授权 | 原测试未构造后台身份与小程序员工同号；此次经 `diagnosing-bugs` 复现，`prevent-repeat-pitfalls` 建立公开接口回归，随后返回 `implement` 验证。 |

## PIT-0001：PHPUnit 隔离数据库端口字段与示例不一致

- 状态：已防护
- 首次发生：2026-07-28
- 最近发生：2026-07-28
- 复发次数：0
- 适用范围：`ChengXing-PHP` 的 PHPUnit 启动、`.env.testing` 配置
- 相关问题：无

### 触发场景

开发者根据 `.example.env` 创建 `.env.testing`，保留 `DATABASE.HOSTPORT = 3307` 后运行 PHPUnit。

### 根因

`.example.env` 使用 ThinkPHP 实际读取的 `DATABASE.HOSTPORT`，但 PHPUnit 启动保护只检查不存在的 `DATABASE.PORT`，导致安全护栏在任何数据库连接前错误拒绝测试。

### 错误做法

复制示例配置后，假定 PHPUnit 启动保护会读取同一个端口字段。

### 正确做法

启动保护优先读取 `DATABASE.HOSTPORT`，并仅为兼容旧配置回退读取 `DATABASE.PORT`；测试环境仍必须显式启用隔离标记、使用 `chengxing_test_*` 数据库和本机 3307 端口。

### 防线

- 自动化防线：`tests/bootstrap.php` 使用 `HOSTPORT` 并兼容 `PORT`，使示例配置与启动保护共用同一端口语义。
- 架构防线：PHPUnit 在初始化框架前拒绝非隔离数据库，避免测试继承根目录 `.env`。
- 决策与知识：本记录；实际运行前仍需配置并启动独立的本机 MySQL 3307 测试库。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-28 | Project #1 / 仓库级库存余额与统一库存原语 | 首次运行 PHPUnit | 示例与启动保护读取不同端口字段，护栏错误拒绝。 |

## PIT-0002：测试复用旧表时未实际执行新迁移

- 状态：已防护
- 首次发生：2026-07-29
- 最近发生：2026-10-01
- 复发次数：2
- 适用范围：新增表的 SQL 迁移、`CustomerReportTestSupport` 共享 schema 与 PHPUnit 集成测试
- 相关问题：PIT-0001

### 触发场景

测试数据库已残留同名旧表，测试再次执行 `CREATE TABLE IF NOT EXISTS` 形式的新迁移。

### 根因

`IF NOT EXISTS` 只保证表存在，不会把新增列、索引或约束补到既有表；此前临时测试表缺少 `available_qty`，导致余额服务写入时失败。

### 错误做法

在同一个隔离测试库中直接复用可能由旧测试创建的同名表，并把迁移重复执行误认为结构已同步。

### 正确做法

涉及建表迁移的 PHPUnit 用例先在已由启动保护锁定的 `chengxing_test_*` / `3307` 隔离库中删除目标测试表，再通过实际迁移重建；随后才验证重复执行的幂等性。

### 防线

- 自动化防线：`tests/unit/WarehouseGoodsBalanceServiceTest.php` 的 `resetWarehouseGoodsBalanceSchema()` 在每个用例前重建目标表，并从实际迁移文件执行建表 SQL。
- 2026-10-01 扩展：`tests/support/GoodsCategoryTestSchema.php` 在隔离库守卫通过后、测试事务开启前重建商品分类表，连续执行分类基线、默认分类与平台默认分类三份正式迁移。四组分类相关测试共用此入口，删除 `GoodsCreationConstraintTest` 手写的缺 `sort` 建表片段。既有默认分类服务测试从 6 个字段异常恢复通过，分类及商品创建相关回归为 30 tests / 172 assertions。
- 2026-08-18 扩展：`CustomerReportTestSupport` 不再手抄 `goods_supplier` 最终结构；它从 `database/sql/jxc_phase1_schema.sql` 抽取权威基线建表，并通过生产同款 `MigrationSqlPreprocessor` 连续执行 `20260603_000002_aquatic_goods_v1.sql` 中供应商/SKU 相关迁移段。`WarehouseSkuBalanceServiceTest` 实际运行同商品多 SKU、跨租户 SKU 与基准 SKU 三类隔离行为。
- 架构防线：生产迁移仍只做建表，不对无历史数据项目的旧库存进行回填或猜测性修复。
- 决策与知识：本记录及 `docs/adr/0001-客户报货库存边界.md`。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-29 | Project #1 / 仓库级库存余额与统一库存原语 | 首次执行余额服务测试 | 测试库保留了开发初期临时表，但测试未重建目标 schema。 |
| 2026-08-18 | ChengXing-PHP#6 | SKU 报货回归调用商品维度保存 | 共享测试 schema 只截取水产迁移前 5 条语句，遗漏其后才使用的 `goods_supplier.sku_id` 最终结构。 |
| 2026-10-01 | 客户送货功能接手修复 | 完整 PHPUnit 基线在默认分类初始化处报 `fields not exists:[sort]` | 旧防线只覆盖库存/SKU 表，商品分类仍手写简化 DDL；其余分类测试假设表已正确迁移。 |

## PIT-0003：临时 ThinkPHP App 污染 ORM 静态数据库状态

- 状态：已防护
- 首次发生：2026-07-29
- 最近发生：2026-07-29
- 复发次数：0
- 适用范围：`ChengXing-PHP` PHPUnit 中创建临时 `think\App` 并执行路由 dispatch 的契约测试
- 相关问题：PIT-0001

### 触发场景

契约测试在当前 PHPUnit 进程中创建、初始化临时 `think\App`，随后继续运行依赖 ORM 模型的集成测试。

### 根因

`App::initialize()` 会调用 `Model::setDb()` 和 `Model::setInvoker()` 修改 ORM 静态引用。旧测试在初始化后才保存容器，并且只恢复容器，未恢复模型层静态 DbManager 与调用器；后续模型查询因此使用临时 App 的连接配置，而 `Db::name()` 仍使用原测试连接，造成连接错误或阻塞。

### 错误做法

把“恢复 `think\Container`”视为临时 App 路由 dispatch 的完整清理，不恢复 ThinkORM 的静态状态。

### 正确做法

创建临时 App 前先保存原容器及其 DbManager；临时 App 结束时恢复容器，并调用 `Model::setDb()`、`Model::setInvoker()` 恢复模型静态引用。

### 防线

- 自动化防线：`tests/unit/JxcLoginMiddlewareAuthorityContractTest.php` 的 `test_temporary_dispatch_keeps_orm_bound_to_the_test_connection()` 在 dispatch 后立即执行模型查询，验证仍使用 PHPUnit 测试连接。
- 架构防线：所有临时 App dispatch 测试都采用相同的容器与 ThinkORM 状态恢复顺序。
- 决策与知识：本记录。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-29 | Project #1 / 仓库级库存余额与统一库存原语 | 完整 PHPUnit 在销售预定测试前执行路由契约测试后阻塞或走错连接 | 原契约测试只恢复容器，遗漏了 ThinkORM 静态 DbManager 与调用器。 |

## PIT-0004：外层业务事务中再次开启嵌套事务

日期：2026-09-09（第64批来源展示补充）

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（自动调用）。
- 说明：本次只扩展财务期间的旧快照防线，原任务及恢复位置见 PIT-0035；不重写此前记录。

- 状态：已防护
- 首次发生：2026-07-29
- 最近发生：2026-09-09
- 复发次数：13
- 适用范围：`CustomerReportLogic`、`FulfillmentChangeLogic`、`FulfillmentTaskLogic`、`DeliveryInventoryLogic`、`DeliveryVariantLogic`、`LineVehicleLogic`、`NegativeInventoryLogic`、`SalesSettlementLogic`、`FinanceService`、`FinanceCostLedger`、`FinancePurchaseArrivals` 等已开启业务事务后调用库存、财务原语或写入幂等事实的路径
- 相关问题：PIT-0022

### 触发场景

两个独立客户报货请求同时对同一租户、仓库和商品提交预留；外层报货事务内调用会自行 `Db::transaction()` 的库存服务方法，或使用会隐式开启事务的 `Model::create()`。

### 根因

ThinkPHP 在嵌套事务中依赖保存点。仓库余额服务的独立事务入口，以及 `CustomerReport` 模型的 `create()` 隐式事务，都可能在外层客户报货事务中创建内层保存点；并发路径会丢失内层保存点并抛出 `SAVEPOINT trans2 does not exist`。修正保存点问题后，两个请求又会在“不存在的幂等键”或“不存在的客户商品偏好键”的悲观查询上互相持有间隙锁，插入不同键或同一偏好键时触发 MySQL `1213` 死锁。即使唯一动作最终提交，竞争请求仍可能从事务旧快照返回动作前状态；因此“唯一键没有重复”不等于调用者已经得到可重放的权威结果。

### 错误做法

在已开启的业务事务中调用 `WarehouseGoodsBalanceService::reserveUpTo()`、`reserve()`、`release()` 或 `consumeReserved()` 等会自行开启事务的入口；或调用会自行管理事务的 ORM 创建接口；或对尚不存在的幂等键、客户商品偏好键做悲观锁查询后插入。

### 正确做法

外层业务事务应调用库存服务的 `*WithinTransaction` 同事务入口，并通过 `Db::name(...)->insert()` 写入报货主从表；只有没有外层事务的调用者才使用服务的独立事务入口。多商品操作必须以库存原语的实际取锁顺序排序。幂等键先以普通查询判断，依靠唯一键兜底；客户商品偏好以唯一键上的原子 upsert 写入，不先锁不存在记录；写状态转换先锁定稳定来源实体，再复查幂等事实，对 MySQL `1213`/`1205` 做有界重试，并在事务结束后按请求指纹读取已提交的追加动作。只有追加动作已经可见时才能向调用者返回成功。

### 防线

- 2026-09-09 盘点关联展示扩展：`FinanceInventoryCountCorrections::present()` 在保存、提交的既有事务内调用候选读取，候选最初无条件再次开启事务。规范审查确认调用链，未声称现场复现保存点错误。统一改为 `readConsistently()`：已有事务直接读取，无事务时才开启；`CustomerReportRouteContractTest::test_inventory_count_source_presentation_reuses_the_callers_transaction` 限制候选通过统一入口，真实草稿保存与预览回滚由盘点关联专项覆盖。旧入口枚举防线未覆盖新增展示读取方法，防护完成后返回第64批完整回归。
- 2026-09-08 库内损耗扩展：`StockService::outboundFinanceInventoryLossWithinTransaction` 曾调用会自行开事务的 `WarehouseSkuBalanceService::outbound`。新增禁止负量的 `outboundWithinTransaction` 并改用它；`CustomerReportRouteContractTest::test_finance_stock_loss_never_starts_an_inner_stock_transaction` 在旧调用上明确失败，保护同事务调用和原语不再开事务、不放开负量。行为用例继续覆盖可用量不足整体回滚、原事件幂等和核实不二扣。来源为 Matt Pocock / implement、tdd、code-review、diagnosing-bugs、prevent-repeat-pitfalls；此为原入口枚举防线未覆盖新损耗路径的复发，不另建 PIT，防护后返回财务一期开发。
- 2026-09-09 收款更正扩展：新增原现金入账月冻结判断时曾使用普通 `count()`，漏掉外层 RR 快照之后另一连接提交的关账；`test_receipt_correction_reads_original_period_closed_after_outer_snapshot` 用真实双连接复现替代进入旧开放月，原冲销却进入本月。改为原期间 `lock(true)->find()`，同时识别普通和暂估月结；最终财务专项 28 tests、1409 assertions 通过。既有成本入口当前读测试没有覆盖新的付款更正入口。业务库部署与生产并发压测尚未验证；后续期间判断继续复用当前读边界。
- 2026-09-08 财务成本扩展：成本原语在外层事务内先取得稳定的门店准备行锁，再对成本来源、份额和待补数量使用当前读，避免沿外层已创建的 RR 快照覆盖其他事务已提交的成本。`FinanceBusinessWorkflowTest::test_cost_confirmation_reloads_committed_facts_after_an_outer_transaction_created_an_older_snapshot` 与 `tests/fixtures/finance_cost_worker.php` 用两个真实 PHP 连接固定先建快照、另一个事务出库 2、原事务再出库 3 的交错；修复前剩余成本错误为 70，修复后为 50，且两次销售成本分别为 20 和 30。此次只更新同根因记录；来源为 Matt Pocock / implement、tdd、code-review、diagnosing-bugs、prevent-repeat-pitfalls，完成后返回财务一期成本与采购接线。
- 同批期间边界：`FinanceLedger::lockBook` 与 `postingMonth` 同样采用当前读；`test_cost_confirmation_cannot_ignore_a_month_closed_after_outer_transaction_snapshot` 用第二连接在快照创建后关闭当前月，修复前成本确认未抛异常，修复后明确拒绝已结账月份。此为同一 RR 旧快照根因的边界扩展，不另记复发次数。
- 2026-09-08 采购到货扩展：审查发现多商品到货按客户端行序取库存锁，与报货预留的 SKU 升序相反，存在交叉等待路径。`FinancePurchaseArrivals` 现在先去重并按 SKU 升序调用既有 `lockBalanceWithinTransaction`，再按原单据行序追加到货和成本快照；单一收货仓下 SKU 唯一决定商品维度。`test_multi_sku_arrival_preserves_document_order_and_stock_when_lock_order_differs` 核对反向输入时各商品实收量、展示顺序及禁止覆盖实物记录。尚未进行此场景的双进程压力复现，不能把顺序检查当作并发验收。来源为 Matt Pocock / implement、tdd、code-review、diagnosing-bugs、prevent-repeat-pitfalls；后续继续供应商正式结算，并在整体并发验收中覆盖到货与报货交错。

- 2026-09-07 财务第十批扩展：`FinanceOverdue` 拆分独立事务包装与 `captureWithinTransaction`，财务确认和销售确认只调用同事务原语。`test_overdue_finance_write_paths_use_existing_transaction_primitive` 保护调用边界，`test_overdue_preview_failure_and_permission_revocation_do_not_leave_or_expose_observations` 验证预览与失败不留下观察。来源为 Matt Pocock / implement、tdd、code-review、prevent-repeat-pitfalls；完成防护后继续财务一期。

- 2026-07-30 扩展：跨仓转换在创建任何销售单前，按 `goods_id` 升序预锁本次涉及的全部商品；销售单、订单商品、库存流水和应收／应付在外层事务中统一使用 Query Builder 写入，禁止重新引入 ORM 隐式事务。
- 自动化防线扩展：`tests/unit/CustomerReportWorkflowTest.php` 的多仓后置计价失败用例断言销售单、库存流水、应收及报货状态整体回滚；`tests/unit/CustomerReportRouteContractTest.php` 禁止外层事务路径重新引入 `Model::create()`，并断言商品预锁早于任何标准销售单发布。
- 自动化防线：`tests/unit/CustomerReportWorkflowTest.php` 的 `test_two_concurrent_submissions_cannot_over_reserve_one_warehouse_balance()` 使用两个 PHP 进程同时提交，断言一单 `submitted_ready`、一单 `submitted_shortage`，且总预留不超过余额。
- 2026-08-18 扩展：`FulfillmentChangeLogic` 对不存在的履约变更幂等键只做普通查询，依靠 `(tenant_id,idempotency_key)` 唯一键解决竞态；减量和未交货事务统一只对 MySQL `1213`/`1205` 做最多三次有界重试。`CustomerReportRouteContractTest::test_fulfillment_change_idempotency_never_locks_an_absent_key_and_retries_deadlocks()` 固定这一结构契约，并要求作废控制按 `item_change_id` 精确关联幂等事实；`FulfillmentWorkflowTest::test_concurrent_reduction_with_one_idempotency_key_applies_inventory_once()` 用两个 PHP 进程证明同一减量请求只生成一条变更事实且库存只释放一次。
- 2026-08-19 扩展：交付确认和负库存处理都先普通查询幂等键，交付明细按 `(sku_id, goods_id, warehouse_id, id)` 排序；负库存处理按 SKU、商品、仓库、余额、来源归因的统一顺序取锁，锁后复查幂等事实。余额缺行时只用 Query Builder 插入，事务拥有者只对 MySQL `1213`/`1205` 最多重试三次；事务结束后由 `replayAfterConcurrentCommit()` 按请求指纹读取已提交事实。`FulfillmentWorkflowTest::test_concurrent_same_delivery_key_returns_one_event_and_one_inventory_side_effect()`、`test_two_reports_can_concurrently_create_one_missing_sku_balance_in_canonical_order()`、`test_concurrent_same_negative_resolution_key_appends_one_action()` 与 `test_concurrent_regular_inbound_and_negative_resolution_share_one_lock_order()` 使用真实 PHP 进程固定一次交付只出库一次、无余额并发建账、一次负库存处理只追加一个动作以及普通入库/人工处理共享锁序；`CustomerReportRouteContractTest::test_delivery_and_negative_actions_use_canonical_locks_then_replay_the_committed_idempotent_fact()` 固定结构边界。
- 2026-08-19 Ticket #10 扩展：变体交付与改派返回门店在取得稳定业务锁后仍只普通查询幂等事实，唯一键竞争异常统一在事务结束后按指纹重放；多商品变体交付按 `(sku_id, goods_id, warehouse_id, id)` 获取库存锁。新建趟次改为先锁报货单再普通查询活动分配，不再锁不存在的活动行间隙。`CustomerReportRouteContractTest::test_delivery_variant_and_return_actions_do_not_lock_absent_idempotency_keys()` 固定这些结构边界，双进程交付与改派竞态行为测试固定真实结果。
- 2026-08-19 Ticket #11 扩展：销售结算事务改用 `FinanceService::addReceivableWithinTransaction()` / `reduceReceivableWithinTransaction()`，两个原语只以 Query Builder 锁定并更新客户、追加应收流水，不开启内层事务或调用 ORM 模型。`CustomerReportRouteContractTest::test_sales_settlement_uses_query_builder_receivable_primitives_inside_its_transaction()` 固定结算入口不得退回普通财务方法，并检查同事务原语不含 `Customer::` 或 `Db::transaction()`。
- 2026-08-19 Ticket #11 锁序扩展：实际交付重量减少时仍先持有余额锁，再按 `(occurred_time,id)` 全局 FIFO 对全部负库存来源执行 `FOR UPDATE`；本单／本行优先级只能在来源全部锁定后于内存排序。`CustomerReportRouteContractTest::test_directed_sales_correction_locks_negative_sources_in_global_fifo_order_before_prioritizing_allocation()` 固定这一顺序，避免定向冲销把优先级下推到 SQL 后与普通入库形成反向锁序。
- 2026-08-19 ChengXing-PHP #11 接线扩展：`FulfillmentTaskLogic::bill()` 保持 report→bookkeeping task 锁序，并只对 MySQL `1213`/`1205` 最多重试三次。`FulfillmentWorkflowTest::test_bill_retries_one_recoverable_task_lock_timeout_without_duplicate_side_effects()` 用第二连接持有记账任务锁 1.8 秒，断言主连接以 1 秒锁等待上限、在剩余持锁时间大于 1 秒时进入并跨过首次超时后成功；worker 设有有界终止和临时文件清理。
- 架构防线：`WarehouseGoodsBalanceService` 明确提供 `reserveWithinTransaction()`、`reserveUpToWithinTransaction()`、`releaseWithinTransaction()` 与 `consumeReservedWithinTransaction()`；`CustomerReportLogic` 在外层事务内只调用这些入口，并以 Query Builder 写入主表、明细和预留记录。`CustomerReportPreferenceService::remember()` 用唯一键原子 upsert 保存建议数据，不加间隙锁。`transactionWithRetry()` 统一包裹提交外的编辑、补预留、取消与转换销售事务；明细按 `(goods_id, warehouse_id)` 排序后才触发库存原语。
- 决策与知识：本记录及 `docs/adr/0001-客户报货库存边界.md`。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-29 | Project #1 / 客户报货新链路 | 第 7 张并发提交验收 | 既有实现未区分外层事务与 ORM 隐式事务，也对不存在的幂等键和客户商品偏好键加悲观锁。 |
| 2026-07-30 | 客户报货旧链路删除与标准销售单桥接 | 外层报货转换调用标准销售发布时重新使用 ORM `create()`，并按仓循环触发库存锁 | 原防线只覆盖报货主从表和直接库存原语，没有覆盖新接入的销售、库存流水、财务副作用，也没有对跨仓转换建立“先预锁全部商品”的结构契约。 |
| 2026-08-18 | ChengXing-PHP #7 履约工票闭环 | 履约减量与未交货事务再次对尚不存在的幂等键执行 `FOR UPDATE`，并缺少 `1213`/`1205` 有界重试 | 原防线只约束 `CustomerReportLogic` 的提交、编辑、补预留、取消和转销售路径，未把新增的追加式履约变更入口纳入静态结构契约。 |
| 2026-08-19 | ChengXing-PHP #8 自配送交付与真负库存 | 同交付键/同处理键竞争会读到旧快照；无余额交付重新使用 ORM `create()`；人工核销与普通入库形成来源→余额/余额→来源反向锁序 | 原防线已覆盖报货与履约减量，但没有把新增交付、负库存处理、余额缺行和普通入库交叉流程纳入统一结构与双进程防线，也没有要求成功返回必须来自事务后可见的追加事实。 |
| 2026-08-19 | ChengXing-PHP #10 第三方与部分交付 | 变体交付和返回门店在稳定业务锁后重新对缺失幂等键执行 `FOR UPDATE`，返回门店唯一键竞争异常也没有事务后重放 | #8 防线只覆盖旧 `DeliveryInventoryLogic` 和负库存入口，新增写入口没有自动继承“缺失键普通查询 + 唯一键兜底 + 事务后重放”的结构契约。 |
| 2026-08-19 | ChengXing-PHP #11 销售结算与版本快照 | 结算外层事务直接调用使用 ORM 锁定/更新客户的普通应收方法 | 原结构契约只枚举报货、履约、交付和负库存事务入口，没有要求新增结算模块必须使用显式 `*WithinTransaction` 财务原语。 |
| 2026-08-19 | ChengXing-PHP #11 → ChengXing-ERP #11 接口接线 | 记账完成新增 report→task 写事务，但首次实现遇到 `1213`/`1205` 直接失败 | 原防线覆盖了交付、结算与财务写入口，却没有把新迁移职责后的 `FulfillmentTaskLogic::bill()` 纳入有界重试结构与可恢复锁等待行为测试。 |
| 2026-09-07 | 财务第十批 | 逾期待办观察服务被外层确认事务调用 | 旧结构防线未包含新接入的财务观察服务，独立读取入口与确认原语未拆分。 |
| 2026-09-08 | 财务第26批库内损耗 | 新增同事务库存流水入口却调用独立出库包装 | 原结构防线未覆盖新损耗写入口；新增同事务普通出库原语并用结构测试与真实业务回归共同保护。 |
| 2026-09-08 | 财务第29批调拨成本承接 | 调拨外层事务仍调用独立仓库调拨事务 | 既有结构防线没有覆盖调拨；新增 `transferWithinTransaction`，对基线 `904c8b9` 的独立事务调用探针失败，现结构测试 1 test、6 assertions 通过。调入无效仓库时真实两仓实物与成本保持不变；调拨、仓库和成本专项 29 tests、219 assertions 通过。两侧流水共用一次发生时间，避免午夜被拆到不同截点；来源为 Matt Pocock / implement、tdd、diagnosing-bugs、prevent-repeat-pitfalls、code-review，防护后继续财务一期。 |

## PIT-0005：迁移静态探针替换前缀但真实执行器保留占位符

- 状态：已防护
- 首次发生：2026-07-29
- 最近发生：2026-07-30
- 复发次数：1
- 适用范围：`scripts/migrate.php`、`scripts/migrate_probe_core.js`、测试数据库辅助器与包含 `{{prefix}}` 的 SQL 迁移
- 相关问题：无

### 触发场景

通过 `scripts/migrate.php` 执行包含 `{{prefix}}` 的采购退货迁移，或绕过预处理直接导入该 SQL；phpMyAdmin 随后显示字面量表 `{{prefix}}purchase_return_order` 和 `{{prefix}}purchase_return_order_lists`。

### 根因

真实迁移执行器读取 SQL 后直接拆分并交给 PDO，没有把 `{{prefix}}` 替换成 `.env` 的 `DATABASE.PREFIX`；静态迁移探针却只对两份已知迁移硬编码替换为 `la_`，使验证路径与生产执行路径不一致，无法阻止未解析占位符进入数据库。

### 错误做法

在静态探针中维护迁移文件特例并自行替换前缀，或把包含 `{{prefix}}` 的原始 SQL 直接交给 PDO／phpMyAdmin。

### 正确做法

真实迁移执行器与迁移探针必须复用同一个 SQL 预处理边界：按当前配置替换全部 `{{prefix}}`，并在执行前拒绝任何残留占位符；迁移验证应覆盖非默认前缀，证明结果来自配置而不是硬编码。

### 防线

- 2026-07-30 扩展：24 份正式迁移源文件全部只保存 `{{prefix}}`，`scripts/migrate_probe_metadata_contract.test.js` 逐份以 `tenantx_` 处理并拒绝 `la_` 泄漏；`scripts/rebuild_dev_database_contract.test.js` 动态验证错库名、非开发环境和非白名单库均被拒绝。
- 2026-07-30 扩展：`CustomerReportTestSupport::prepareMigration()` 与 `WarehouseGoodsBalanceServiceTest` 的测试数据库建表路径也统一调用 `MigrationSqlPreprocessor`；禁止测试辅助器自行 `str_replace` 或直接执行带占位符 SQL。
- 2026-07-30 扩展：`public/install/db/like.sql` 与 `database/sql/jxc_phase1_schema.sql` 也只保存 `{{prefix}}`；`scripts/rebuild-dev-database.ps1` 通过 `scripts/prepare-sql.php` 调用同一 PHP 预处理器后才导入基础结构，并把同一配置显式传给迁移执行器。使用临时 `-ConfigPath` 时强制 `-SkipSeed`，防止种子误写默认 `.env` 的数据库。
- 开发库重建由 `scripts/lib/RebuildDatabaseSafety.ps1` 额外绑定 `.env` 库名、显式 `-ExpectedDatabase`、`APP_ENV=development` 与开发库白名单。
- 自动化防线：`tests/unit/MigrationSqlPreprocessorTest.php` 验证非默认前缀、残留模板拒绝和危险前缀拒绝；`scripts/migrate_probe_metadata_contract.test.js` 比对 PHP 与 JavaScript 预处理输出并验证两端契约；全部 `scripts/*contract.test.js` 与静态迁移探针覆盖 26 份迁移、185 条语句和 99 张最终表；`scripts/rebuild_dev_database_contract.test.js` 验证开发库必须先备份再重建，并固定基础结构、JXC 结构和正式迁移的执行顺序；`scripts/nondefault_prefix_rebuild_integration.test.js` 在 3307 隔离测试库上以 `tenantx_` 实际重建、核验 99 张表与 26 条迁移历史，再恢复原测试库。
- 2026-08-05 扩展：`scripts/migrate_probe_metadata_contract.test.js` 在调用静态探针前逐份验证迁移源的占位符和非默认前缀转换；`scripts/migrate_probe_core.js` 的静态与受控运行时清单同步为 26 份迁移、185 条语句和 99 张最终表，并固定商品别名迁移的预处理后校验值。
- 2026-08-19 扩展：固定线车趟次迁移加入时，静态探针先以 `migration_count_mismatch` 阻断了未同步清单；同一变更同步静态与受控运行时的迁移数、语句数、最终表数和哈希清单，并由元数据契约固定为 39 份迁移、382 条语句和 121 张最终表。
- 架构防线：`scripts/lib/MigrationSqlPreprocessor.php` 是真实 PHP 迁移执行器进入拆分与 PDO 前的统一边界；`scripts/migrate_probe_core.js` 的静态与固定运行时路径共同调用其唯一 JavaScript 契约实现，不再按迁移文件名特判。前缀安全校验在数据库连接与迁移历史表名拼接前执行。
- 决策与知识：本记录；数据库前缀当前以 `config/database.php` 和运行环境 `DATABASE.PREFIX` 为准。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-29 | 非 `la_` 表归属与旧链路迁移调查 | phpMyAdmin 出现两个字面量 `{{prefix}}*` 表；只读数据库连接不可用，现场行数与迁移历史尚未核验 | 静态探针在测试内部硬编码替换，真实执行器没有同等预处理与残留占位符拒绝。 |
| 2026-07-30 | 客户报货新链路全量回归 | 两条测试数据库建表路径仍各自读取迁移并替换固定前缀 | 原防线只覆盖正式执行器与静态探针，没有把测试数据库消费者纳入统一预处理边界。 |
| 2026-07-30 | 最终双轴审查 | 基础结构 SQL 仍硬编码 `la_`，非默认前缀只有静态替换、不能实际从零重建 | 原防线只覆盖正式迁移和测试辅助器，遗漏重建脚本导入的 `like.sql`／JXC 基础结构。 |
| 2026-08-05 | 三仓未提交改动审查 | 商品别名迁移被改为硬编码 `la_`，而静态探针因受控清单仍为 25 份迁移提前退出 | 新增商品别名迁移时未同步静态与受控运行时的数量、语句、表数及哈希清单，源文件前缀断言位于探针调用之后。 |

旧链路代码和新建库结构已不再包含字面量占位符表。2026-07-30 已在受隔离的
本地开发实例上实际执行 `scripts/rebuild-dev-database.ps1 -ConfirmRebuild
-ExpectedDatabase lantu`：24 份迁移全部成功，`lantu` 包含 98 张表，且旧链路
表与字面量占位符表均为零。旧 XAMPP 数据目录在先生成并校验原始备份后已删除；
代码防线与现场开发库清理均已完成。

## PIT-0006：本地 MySQL 启动脚本把认证当作端口就绪探针

- 状态：已防护
- 首次发生：2026-07-30
- 最近发生：2026-07-30
- 复发次数：0
- 适用范围：`scripts/start-local-dev-mysql.ps1`、隔离开发 MySQL 初始化与账号配置
- 相关问题：无

### 触发场景

脚本以 `--initialize-insecure` 创建新的数据目录后，立即以 TCP `root` 登录作为
服务就绪判断。

### 根因

MySQL 初始账户仅为 `root@localhost`；经 `127.0.0.1` 的 TCP 登录属于不同主机项。
服务其实已启动时，认证仍会失败并让脚本持续等待或误判为启动失败。将账号授权与
端口存活混为一个检查，导致启动脚本依赖尚未完成的账号引导状态。

### 错误做法

以某个数据库账号通过 TCP 的登录成功作为本地 MySQL 是否已监听的唯一判断。

### 正确做法

启动阶段仅检查目标 TCP 端口可连接并检测 `mysqld` 是否提前退出；账号创建或授权
作为独立、显式的引导步骤完成，随后再用应用 `.env` 的只读连接确认可用性。

### 防线

- 自动化防线：`scripts/local_dev_mysql_contract.test.js` 断言启动脚本使用无认证的 TCP 就绪探针、保留提前退出诊断，并禁止重新引入 MySQL 客户端登录轮询。
- 架构防线：`start-local-dev-mysql.ps1` 只负责实例启动；账号配置不再隐式耦合到端口探针。
- 决策与知识：本记录；开发实例固定为 `.local/mysql/my-dev-lantu.ini` 的 3306 端口，PHPUnit 隔离实例继续使用 3307。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-30 | 客户报货旧链路删除与开发库重建 | 新隔离实例初始化后，启动脚本通过 TCP 登录 `root` 等待就绪 | 原脚本没有区分“服务器已监听”和“账号已获 TCP 授权”。 |

## PIT-0007：迁移动态 SQL 的结果集未释放

- 状态：已防护
- 首次发生：2026-07-30
- 最近发生：2026-07-30
- 复发次数：0
- 适用范围：`scripts/migrate.php` 与使用 MySQL `PREPARE`／`EXECUTE` 的 SQL 迁移
- 相关问题：PIT-0005

### 触发场景

迁移以动态 SQL 回退执行 `SELECT 1`，随后迁移执行器继续执行下一条 SQL。

### 根因

`PDO::exec()` 不会消耗动态 `EXECUTE` 产生的结果集；即使启用 PDO 缓冲查询，未释放的
结果集仍会让 MySQL 8 在下一条语句抛出 `SQLSTATE[HY000] 2014`。

### 错误做法

在迁移循环中对所有语句一律调用 `PDO::exec()`，并假定只有显式 `SELECT` 才会产生
需要关闭的结果集。

### 正确做法

所有迁移语句通过同一执行边界 `prepare()`／`execute()` 运行，逐行集消耗结果，最后
始终 `closeCursor()`；动态 SQL 的回退查询与 DDL 因而具有相同的资源释放语义。

### 防线

- 自动化防线：`scripts/migrate_executor_contract.test.js` 断言迁移循环只能调用统一执行边界，且该边界包含 `fetchAll()`、`nextRowset()` 与 `closeCursor()`；实际干净重建已覆盖含动态回退的 `20260602_000003_platform_goodscat_and_cloud_goods_category.sql`。
- 架构防线：`executeMigrationStatement()` 是 `scripts/migrate.php` 的唯一迁移语句执行边界，迁移历史记录仅在所有语句成功后写入。
- 决策与知识：本记录及 PIT-0005 的迁移预处理边界。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-30 | 客户报货旧链路删除与开发库重建 | 重建执行 `20260602_000003_platform_goodscat_and_cloud_goods_category.sql` 后继续下一条语句 | 原执行器仅缓冲连接级查询，未在每条动态 SQL 后消费并关闭结果集。 |

## PIT-0008：原始数据库恢复归档未排除在 Git 之外

- 状态：已防护
- 首次发生：2026-07-30
- 最近发生：2026-07-30
- 复发次数：0
- 适用范围：`storage/backups` 下的本地 MySQL 原始恢复归档
- 相关问题：无

### 触发场景

在仓库工作区内生成原始 MySQL 数据目录 ZIP，用于在损坏实例无法逻辑备份时保留恢复证据，
随后执行宽泛的 `git add .`。

### 根因

归档位于项目目录而 `.gitignore` 没有排除 `storage/backups/*.zip`；原始数据目录可能包含
业务数据、用户记录或认证元数据，因此无意提交会造成数据泄露风险。

### 错误做法

把原始数据库恢复归档当作普通项目产物留在未忽略目录中。

### 正确做法

恢复归档可本地保留以支持隔离灾难恢复，但必须由 Git 忽略规则排除；版本库只保留归档
路径、校验值和恢复说明，不保存归档内容。

### 防线

- 自动化防线：`scripts/backup_archive_ignore_contract.test.js` 通过 `git check-ignore` 验证原始恢复归档以及 `.env*`、`.local`、`vendor` 均始终被忽略。
- 架构防线：`/.gitignore` 在保留既有本地凭据、依赖和运行数据排除规则的基础上，额外排除 `/storage/backups/*.zip`；正常开发库备份继续存放在仓库外的 `.local/backups`。
- 决策与知识：本记录及 `.scratch/customer-report-new-workflow/数据库前缀与旧链路迁移审计报告.md` 中的归档 SHA-256。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-30 | 客户报货旧链路删除与开发库重建的最终审查 | 发现 `storage/backups/xampp-mysql-data-raw-20260730-1430.zip` 未被忽略 | 原重建安全边界覆盖备份生成和恢复，没有覆盖版本控制泄露风险。 |

## PIT-0009：宝塔切换站点目录后 open_basedir 仍指向旧发布目录

- 状态：已防护
- 首次发生：2026-07-31
- 最近发生：2026-07-31
- 复发次数：0
- 适用范围：宝塔站点目录从旧发布目录切换到新发布目录的 PHP-FPM 部署
- 相关问题：无

### 触发场景

将 `lantu.makesgoal.com` 的宝塔网站目录从 `server/public` 切换为
`server-next/public`，但保留已启用的“防跨站攻击（open_basedir）”。

### 根因

宝塔保留了旧目录的 `open_basedir` 白名单
`/www/wwwroot/lantu.makesgoal.com/server/:/tmp/`，PHP-FPM 因而拒绝读取新的
`server-next/public/index.php`。nginx 对外表现为 404，虽然站点根目录、入口文件和
迁移数据库均已正确。

### 错误做法

只修改宝塔的网站目录与运行目录后直接访问域名，未重新生成 `open_basedir` 白名单，或
仅因看到 nginx 404 就回滚代码／数据库。

### 正确做法

新发布目录准备完成后，先切换网站目录和 `/public` 运行目录；再关闭并立即重新开启
“防跨站攻击（open_basedir）”，使宝塔按新目录生成白名单。随后在服务器本机以 TLS
SNI 请求根路径和 `/index.php`，两者必须不再返回 404，才将发布目录视为可用。

### 防线

- 自动化防线：待在已确认的“服务器本机 HTTPS 响应码”公共接口上补充可复用部署校验脚本。
- 架构防线：发布目录采用 `server-next` 并保留旧 `server` 作为未激活回滚副本；不在原目录上覆盖上传，从而可把代码同步问题与站点运行环境问题分开验证。
- 决策与知识：当前服务器已通过
  `curl --resolve lantu.makesgoal.com:443:127.0.0.1 https://lantu.makesgoal.com/`
  验证根路径为 `302`，并验证 `/index.php` 为 `200`。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-31 | 客户报货新链路宝塔发布 | `server-next/public` 已存在且 nginx `root` 正确，站点仍返回 404 | 发布流程只验证了代码、依赖和数据库迁移，没有验证宝塔对新发布目录保留的 `open_basedir` 白名单。 |

## PIT-0010：数据库菜单组件路径未纳入静态平台前端发布契约

- 状态：防护中
- 首次发生：2026-07-31
- 最近发生：2026-07-31
- 复发次数：0
- 适用范围：`ChengXing-PHP` 的平台菜单迁移、`public/platform` 静态前端发布及其部署验收
- 相关问题：无

### 触发场景

在空库中导入基础结构并应用 24 份正式迁移后，平台超级管理员登录
`lantu.makesgoal.com`，打开“微信用户列表”“公共商品库”“商品归档列表”或“分类管理”。

### 根因

迁移向 `la_system_menu` 写入了 `tenant/wechat_user/index`、
`goods/cloud_goods/index`、`goods/cloud_goods/archive` 与 `goods/cate/index` 等组件路径，
但已发布的 `public/platform` 静态构建包不包含对应组件映射。前端在解析菜单时直接报
“找不到组件”，因此页面主体未挂载，且不会发起列表 API 请求。

### 错误做法

只以迁移数量、表数量、入口 HTTP 响应和登录成功作为发布验收通过条件，未验证迁移新增的
平台菜单组件是否能由实际发布的前端包解析。

### 正确做法

平台菜单迁移与平台前端必须作为同一发布单元：构建并部署包含对应页面组件的前端包；发布前
对迁移会激活的每个菜单组件路径执行前端组件清单校验，发布后以管理员登录态逐项验证页面
至少完成组件挂载和列表请求。

### 防线

- 自动化防线：待在获授权的 `tenant` 前端子项目中建立“活动菜单 `component` 字段必须存在于
  平台前端构建组件清单”的构建／发布契约测试，并将其加入发布校验。
- 架构防线：前端组件清单与后端菜单迁移必须具有可验证的显式契约；不允许仅依靠运行时
  `import.meta.glob` 失败后再由浏览器提示缺失组件。
- 决策与知识：2026-07-31 的生产浏览器控制台已确认四个路径均报“找不到组件”；同次网络
  记录显示 `mySelf`、`getConfig` 均为 `200`，但没有任何对应列表 API 请求。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-31 | 客户报货新链路宝塔发布 | 新库、迁移、PHP 入口及平台登录均成功后，迁移新增的菜单页面全为空白 | 发布流程没有把独立前端子项目的组件构建结果与数据库菜单配置进行匹配验证。 |

## PIT-0011：认证会话写入字段未同步到存量迁移和新租户模板

- 状态：已防护
- 首次发生：2026-07-31
- 最近发生：2026-07-31
- 复发次数：0
- 适用范围：`UserTokenService`、`la_user_session` 迁移与 `TenantCreatService` 的新租户建表
- 相关问题：PIT-0005、PIT-0007

### 触发场景

微信小程序用户首次为当前终端创建会话；`UserTokenService` 向 `la_user_session` 写入 `create_time`。

### 根因

认证会话写入代码在 2026-06-06 增加 `create_time`，但既有数据库没有补列迁移，
`app/platformapi/db/tenant.sql` 的新租户会话表也未同步该字段。ThinkPHP 严格字段校验因而在
写入前抛出 `fields not exists:[create_time]`。

### 错误做法

只修改会话写入代码，假定已有表或新租户模板会自动获得新增字段。

### 正确做法

为存量 `{{prefix}}user_session` 提供幂等补列迁移，并在同一变更中更新新租户的
`la_user_session_{tenantSn}` 建表模板；两者必须一起通过 schema 契约测试。

### 防线

- 自动化防线：`tests/unit/UserSessionSchemaContractTest.php` 断言迁移检查并补齐
  `{{prefix}}user_session.create_time`，同时断言新租户会话表模板包含该列。
- 架构防线：`database/migrations/20260731_000001_add_user_session_create_time.sql` 使用
  `information_schema` 条件补列，并通过 `scripts/migrate.php` 的统一迁移执行边界运行。
- 决策与知识：本记录；所有认证会话字段变更必须同时覆盖存量库迁移与租户初始化模板。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-07-31 | 微信小程序登录字段错误修复 | 终端会话首次创建 | 原有迁移防线只覆盖既有业务表，未建立认证会话字段与租户模板的一致性契约。 |

## PIT-0012：JXC 显式路由覆盖小程序既有用户信息入口

- 状态：已防护
- 首次发生：2026-08-01
- 最近发生：2026-08-01
- 复发次数：0
- 适用范围：`app/api/route/jxc.php`、小程序 `GET /api/user/info` 与 JXC 新用户入店流程
- 相关问题：无

### 触发场景

在 JXC 新用户入店白名单中注册 `Route::get('user/info', 'jxc.Auth/info')`，随后小程序微信登录成功后按既有协议请求 `GET /api/user/info`。

### 根因

JXC 路由与既有小程序个人信息路由使用了相同的 HTTP 方法和路径。显式 JXC 路由优先命中 `app\api\controller\jxc\AuthController`，而不是常规 `UserController::info()`。新小程序 token 的 `tenant_id=0` 在 `enforce-onboarding` 模式下不会建立 JXC 管理员身份，因此 JXC `AuthController::info()` 返回“登录超时，请重新登录”。

### 错误做法

在共享 `/api` 命名空间中为 JXC 新入口添加未加前缀的 `user/info` 路由，并假定它只会被 JXC 客户端调用。

### 正确做法

保留 `/api/user/info` 给常规用户控制器，并显式绑定常规 `LoginMiddleware`，确保 token 解析结果注入 `userId`；JXC 身份信息必须使用独立且不冲突的路径，并同步更新对应 JXC 客户端调用。

### 防线

- 自动化防线：`JxcUserTokenStoreSetAuthorityContractTest::test_onboarding_routes_are_an_exact_method_and_path_whitelist` 在 2026-10-01 补齐约束：仅截取 onboarding 组，核对十条白名单与入口数量，要求专用 `jxc/auth/info`；组外 `user/info` 必须绑定普通 `User/info` 和 `LoginMiddleware`。与商品维度回归合跑 33 tests / 262 assertions 通过，未修改生产路由。
- 架构防线：JXC 专用接口使用显式 `jxc/` 路径前缀，避免与用户端历史路由共享同一命名空间。
- 决策与知识：本记录；生产复现命令为携带有效小程序 token 的 `GET /api/user/info?trace=...`。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-01 | 微信小程序登录故障诊断 | `mnpLogin` 成功后 `GET /api/user/info` 返回 `code=-1` | 没有覆盖路由冲突与目标控制器的契约测试。 |

## PIT-0013：Codex 运行快照与压缩归档被纳入 PHP Git 历史

- 状态：防护中
- 首次发生：2026-08-02
- 最近发生：2026-08-02
- 复发次数：0
- 适用范围：`ChengXing-PHP` 工作区的运行快照、压缩归档与 Git 暂存／推送入口
- 相关问题：PIT-0008

### 触发场景

在 PHP 仓库工作区内生成 `.codex/retirement-snapshots/**` 运行快照或 `BeiMi-PHP.rar`，
随后执行宽泛的 `git add .` 并推送包含这些文件的本地提交。

### 根因

`.gitignore` 只排除了 `storage/backups/*.zip`，没有排除 `.codex` 运行快照或 RAR
归档；仓库也没有检查 Git 暂存区中文件类别及大小的自动化防线。结果是一个 227 MB
的 ZIP 快照和一个 88 MB 的 RAR 被纳入历史，前者超过 GitHub 100 MB 单文件上限，
并导致首次推送约 371 MiB 对象时 HTTPS 上传中断。

### 错误做法

将运行快照和本地压缩归档保留在未忽略的工作区路径中，并把 GitHub 推送阶段当作
大文件提交的唯一检查。

### 正确做法

运行快照与归档必须存放在版本控制外，或由 `.gitignore` 明确排除；提交前应自动拒绝
暂存区中的 `.codex` 运行产物、压缩归档和接近 GitHub 限制的常规文件。

### 防线

- 自动化防线：待在用户确认的公共 CLI 入口 `node scripts/git_artifact_guard.js` 上先建立红—绿测试；随后由版本化 Git Hook 调用该入口，检查暂存文件路径、归档扩展名及低于 GitHub 100 MB 的安全阈值。
- 架构防线：运行快照与恢复归档应使用仓库外或已忽略的本地目录，业务源码目录不保存此类二进制产物。
- 决策与知识：本记录、`.gitignore` 与 PIT-0008；2026-08-02 已通过重写历史删除 227 MB ZIP 与 88 MB RAR 并恢复远程推送。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-02 | PHP Git 远程推送恢复 | 历史包含 227 MB `.codex/retirement-snapshots/**.zip` 与 88 MB `BeiMi-PHP.rar` | 既有忽略规则仅覆盖数据库恢复 ZIP，且没有暂存区大文件拒绝检查。 |

## PIT-0014：商品别名匹配前保留了尾随报货状态词

- 状态：已防护
- 首次发生：2026-08-08
- 最近发生：2026-08-08
- 复发次数：0
- 适用范围：`CustomerReportCandidateLogic::goodsNeedle()` 与 `/jxc/customer_report/recognize`
- 相关问题：PIT-0015

### 触发场景

报货原文以“商品别名 + 数量 + 活的/鲜活/活鲜”描述商品，例如“鳜鱼15条活的”。

### 根因

解析器会移除数量，但会保留尾随的商品状态词，使查询键从配置的别名“鳜鱼”变成“鳜鱼活的”；别名唯一约束使用规范化后的完整匹配，因此无法选中标准商品“桂鱼”。

### 错误做法

仅删除数量和加工方式，并把剩余文本直接作为商品名称或别名查询键。

### 正确做法

在商品查询键规范化前移除已知的尾随状态词；别名查询始终使用剥离数量、加工方式和状态词后的商品名称。

### 防线

- 自动化防线：`tests/unit/GoodsAliasRecognitionTest.php::test_customer_report_uses_the_standalone_customer_header_and_matches_an_alias_with_a_live_condition()` 覆盖“大学”报货头与“鳜鱼15条活的”从别名到标准商品“桂鱼”的完整识别结果。
- 架构防线：`CustomerReportCandidateLogic::goodsNeedle()` 是报货识别进入商品名称、编码和别名查询前的唯一文本清洗边界。
- 决策与知识：`CONTEXT.md` 中“商品别名”与“报货识别校对”的定义。
- 验证结果：2026-08-08 已启动隔离 MySQL `127.0.0.1:3307`，上述完整别名识别测试通过（3 个用例、26 条断言）；`CustomerReportWorkflowTest` 通过（20 个用例、191 条断言），`CustomerReportRouteContractTest` 通过（4 个用例、52 条断言）。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-08 | 客户报货识别修复 | “大学\\n鳜鱼15条活的”未命中配置为“桂鱼”的别名“鳜鱼” | 既有别名测试只覆盖纯别名输入，未覆盖数量后的尾随状态词。 |

## PIT-0015：未匹配的首行客户标题退化为商品行

- 状态：已防护
- 首次发生：2026-08-08
- 最近发生：2026-08-08
- 复发次数：0
- 适用范围：`CustomerReportCandidateLogic::firstLineHeader()` 与 `/jxc/customer_report/recognize`
- 相关问题：PIT-0014

### 触发场景

多行报货原文的第一行是无数量的客户简称或尚未建档客户，例如“大学”；后续行包含明确的商品数量。

### 根因

旧实现只在首行精确选中客户时返回客户标题，并用 `null` 同时表达“不是客户标题”和“客户标题尚未匹配”。后者因此继续进入逐行商品解析，被错误标记为无商品候选。

### 错误做法

用客户是否已精确选中来判断首行的业务角色；客户未匹配时直接把原文交给商品解析。

### 正确做法

先根据结构确定首行业务角色：首行无数量、没有商品候选，且后续存在数量行时，将其保留为 `customer_header`。客户唯一匹配时应用到商品行；无匹配或歧义时保留客户候选状态和恢复路径，不能退化为商品行。

### 防线

- 自动化防线：`tests/unit/CustomerReportWorkflowTest.php` 覆盖未匹配客户标题、唯一模糊客户标题、精确客户标题，以及首行真实商品不得被误判四类场景。
- 架构防线：`CustomerReportCandidateLogic::firstLineHeader()` 独立返回客户标题记录，标题角色与客户是否已选中不再共用 `null`。
- 决策与知识：`CONTEXT.md` 中“报货识别校对”和“待处理识别项”的定义。
- 验证结果：2026-08-08 红灯稳定复现 `header=null`；修复后 `CustomerReportWorkflowTest` 通过（20 个用例、191 条断言），`GoodsAliasRecognitionTest` 通过（3 个用例、26 条断言），`CustomerReportRouteContractTest` 通过（4 个用例、52 条断言）。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-08 | 客户报货首行识别复发修复 | 生产截图中“大学”仍显示为无商品候选行 | PIT-0014 只覆盖了精确客户标题与商品别名尾词，没有覆盖客户未匹配或仅模糊匹配时的首行业务角色。 |

## PIT-0016：JXC 路由检查把内部控制器误当作公开适配器

- 状态：已防护
- 首次发生：2026-08-11
- 最近发生：2026-10-14
- 复发次数：1
- 适用范围：`app/api/route/jxc.php`、JXC 控制器适配器与路由完整性检查
- 相关问题：PIT-0009

### 触发场景

新增 `/api/jxc/tasks/*` 与 `/api/jxc/workforce/*` 路由及内部控制器后，静态检查全部通过；生产请求却返回 404。绕过 Nginx 后，ThinkPHP 明确报告不存在 `\app\api\controller\jxc\FulfillmentTaskController` 与 `\app\api\controller\jxc\WorkforceController`。

### 根因

`jxc.Name/method` 路由由 ThinkPHP 解析到公开入口 `app/api/controller/jxc/NameController.php`。新功能只创建了 `app/api/jxc/controller` 下的内部控制器，没有像既有 JXC 模块一样增加公开薄适配器；`scripts/ci-check.ps1` 又错误检查内部目录，因此把不可达路由误报为完整。

### 错误做法

只要 `app/api/jxc/controller/NameController.php` 存在就认为 `jxc.Name/method` 可路由，或只检查路由字符串和内部实现文件而不验证框架实际解析的类名。

### 正确做法

内部控制器继续放在 `app/api/jxc/controller`；每个被 `jxc.Name/method` 公开引用的控制器必须在 `app/api/controller/jxc` 提供同名适配器，并使用 `app\api\controller\jxc` 命名空间。路由完整性检查必须按这一公开解析目录验证文件、命名空间和类名。

### 防线

- 自动化防线：`scripts/route_controller_contract.test.js` 解析全部 `jxc.Name/method` 路由并验证对应公开适配器文件、命名空间和类名；`scripts/ci-check.ps1` 的既有路由检查同步改为公开适配器目录。
- 复发后的行为防线：`tests/unit/FulfillmentPublicRouteTest.php` 将待定货品的 5 个 GET/POST 入口纳入真实 `MultiApp` 路由回归。发布准备同时执行上述全局路由契约；财务业务专项通过不能代替公开路由完整性检查。
- 架构防线：`app/api/controller/jxc` 只承担 ThinkPHP 路由适配，业务实现仍复用 `app/api/jxc/controller`，不复制控制器逻辑。
- 决策与知识：本记录；生产路由是否可达以未携带 token 时返回应用 JSON 为最小验收信号。
- 验证结果：修复前路由控制器契约稳定报告缺少两个适配器；修复后通过并覆盖 17 个 JXC 控制器，迁移核心契约同时通过。2026-08-11 生产环境上传适配器、清理缓存并重启 PHP-FPM 后，任务看板与员工权限接口均返回 HTTP 200、`application/json` 和“请求参数缺token”，原 404 不再复现。
- 2026-10-14 本地验证：缺少 `PendingGoodsController` 公开适配器时，真实路由回归为 1 test、2 assertions、1 failure（404）；只补空继承适配器后同一用例为 1 test、4 assertions，通过。完整入口组合为 13 tests、52 assertions，通过；全局路由契约覆盖 27 个控制器，通过，新增适配器语法检查通过。这里只证明本地公开入口进入既有认证链，没有访问生产服务器或执行真实业务。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-11 | 任务看板与员工系统宝塔发布 | 路由与内部控制器已上传，但任务和员工接口返回“控制器不存在” | 既有 CI 路由检查使用了错误的内部目录，未验证 ThinkPHP 实际解析的公开适配器。 |
| 2026-10-14 | 财务与待定货品配套发布准备 | 新增待定货品内部控制器和路由后，遗漏公开适配器；发布前复查复现 404 | 全局路由契约本身能够检出遗漏，但此前财务专项验证没有执行该契约；原公开路由回归只覆盖采购计划与履约，未覆盖待定货品。 |

## PIT-0017：SKU 组合状态与运营可售状态共用同一组字段

- 状态：已防护
- 首次发生：2026-08-11
- 最近发生：2026-08-11
- 复发次数：0
- 适用范围：`GoodsDimensionLogic::syncSkus()`、商品维度组合维护与 SKU 人工停用
- 相关问题：无

### 触发场景

运营人员通过 `GoodsSkuLogic::status()` 停用一个 SKU，随后只保存或重排商品维度。该 SKU 仍在有效组合中，却被维度同步逻辑自动恢复采购和销售。

### 根因

维度同步曾把 `status`、`purchase_status`、`sale_status` 同时当作“组合是否启用”和“运营是否可采购/销售”的唯一状态来源。为了让因组合移除而保留的历史 SKU 能在重新勾选后恢复，代码对所有既有组合无条件写回三个启用状态；测试也把这一副作用误写成了正确预期，因此没有守住人工停用语义。

### 错误做法

根据 SKU 是否出现在本次维度组合中，直接覆盖运营状态；或者只断言重新勾选组合会恢复，而不覆盖“未移除组合的人工停用必须保持”这一对照场景。

### 正确做法

组合生命周期与运营状态必须分开记录。组合移除但存在业务引用时，先把原三个运营状态编码到 `dimension_disabled_snapshot`，再将 SKU 置为不可用；只有该快照存在且组合被重新勾选时才恢复原状态。快照为 `0` 的既有 SKU 由运营状态控制，普通维度保存不得改写。

### 防线

- 自动化防线：`tests/unit/GoodsDimensionLogicTest.php` 同时覆盖“重排维度保持人工停用”“组合移除后所有旧写接口不能激活或删除”“legacy 转 generic 正确处置手工 SKU”“报货拒绝已移除组合”和“历史 SKU 经重复保存后重新加入仍恢复原状态”；`GoodsDimensionLogicTest` 当前 25 个用例、153 条断言通过。
- 架构防线：`goods_sku.dimension_disabled_snapshot` 是组合移除状态的唯一标记；`GoodsSkuLogic::status()` 只维护运营状态且不能激活已移除组合；`dimension_mode=generic` 时旧 SKU 保存、笛卡尔生成、品质写入和规格写入均拒绝，只保留兼容读取；`GoodsSkuReferenceService` 为通用维度和全部旧 SKU 删除入口提供统一的业务引用保护。
- 决策与知识：本记录；新增任何 SKU 状态转换时必须明确其所有者是“组合配置”还是“运营控制”。
- 验证结果：修复前审查稳定复现保存维度后人工停用被恢复；修复后相关单元测试通过，迁移静态探针通过（32 个迁移、228 条语句、106 张最终表）。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-11 | 商品自定义维度与报货 SKU 链路 | 保存或重排维度后，人工停售 SKU 被自动恢复 | 原测试只验证“重新加入已移除组合”，并把普通人工停用也写成应自动恢复，缺少状态所有权的对照断言。 |

## PIT-0018：PHP `trim` 多字节字符掩码截断中文商品名

- 状态：已防护
- 首次发生：2026-08-11
- 最近发生：2026-08-11
- 复发次数：0
- 适用范围：`CustomerReportCandidateLogic` 的客户前缀、商品名、数量边界与备注清洗
- 相关问题：PIT-0014、PIT-0015

### 触发场景

报货原文使用“子客户名称 + 商品名称 + 数量”，例如“采购部 桂鱼 2斤”。识别结果把商品候选截成包含替换字符的“采购部 桂�”，导致商品和客户都无法匹配。

### 根因

PHP `trim($value, $characterMask)` 的第二参数按字节集合处理，不理解 UTF-8 字符。把“，、；：”等中文标点直接放进字符掩码后，中文商品名末尾字节只要与掩码中的任一字节相同，就可能被单独移除并产生非法 UTF-8。原测试环境又未维护数量单位，未稳定进入该清洗分支。

### 错误做法

使用包含中文字符的 `trim` 字符掩码清理业务分隔符，或只断言最终无候选而不保留被清洗后的商品名作为失败证据。

### 正确做法

多字节业务分隔符统一通过带 `/u` 的 Unicode 正则从字符串两端移除；数量边界通过捕获组取得前后文本，不混用字符偏移和字节切片。测试必须显式维护识别所需的单位主数据。

### 防线

- 自动化防线：`CustomerReportWorkflowTest` 覆盖唯一子客户自动映射，以及不同主客户下同名子客户保持歧义并返回“主客户 / 子客户”展示名；相关 2 个用例、16 条断言通过。
- 架构防线：`CustomerReportCandidateLogic::trimBusinessSeparators()` 是报货识别业务分隔符的统一 Unicode 清洗入口。
- 决策与知识：本记录；PHP `trim` 的字符掩码仅允许单字节字符，中文标点必须使用 Unicode 正则。
- 验证结果：修复前稳定得到“采购部 桂�”；修复后唯一子客户与同名子客户场景均通过。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-11 | 子客户直接报货名称识别 | “采购部 桂鱼 2斤”同时丢失客户和商品候选 | 既有用例没有维护数量单位，未稳定触发数量边界后的多字节清洗。 |

## PIT-0019：相似测试辅助方法让局部补丁落入错误方法

- 状态：已防护
- 首次发生：2026-08-17
- 最近发生：2026-08-17
- 复发次数：0
- 适用范围：使用局部上下文修改包含多个相似数据库插入片段的 PHP 测试辅助文件
- 相关问题：无

### 触发场景

给 `createCustomerReportGoods()` 增加基准 SKU 创建逻辑时，补丁只依赖通用的 `insertGetId([...]);` 收尾作为上下文。文件中另一个 `createCustomerReportUnit()` 具有几乎相同的收尾，新增代码因此落在后者的 `return` 之后；同时前者改成局部变量后没有返回商品 ID。

### 根因

补丁定位没有包含方法声明或业务唯一语句，匹配条件不足以区分相邻的相似方法。PHP 语法检查只能证明代码可解析，无法发现 `return` 后的不可达语句和缺失的业务返回值，所以单靠 `php -l` 会误判为安全。

### 错误做法

在一个包含多个相似方法的文件中，只用数组结尾、括号或通用数据库调用作为补丁锚点；补丁完成后只跑语法检查，不核对目标方法的完整源码和关键业务顺序。

### 正确做法

局部补丁必须把目标方法声明和至少一条业务唯一语句纳入上下文。修改返回值或在 `return` 附近插入逻辑后，应读取目标方法完整范围，并用契约测试断言关键调用与返回语句位于同一方法且顺序正确。

### 防线

- 自动化防线：`tests/unit/SkuInventoryContractTest.php::test_goods_fixture_keeps_base_sku_creation_inside_the_goods_method` 通过反射读取两个相邻方法，断言基准 SKU 创建与 `return $goodsId` 同处 `createCustomerReportGoods()`，且不会落入 `createCustomerReportUnit()`。
- 架构防线：测试商品的基准 SKU 统一调用 `GoodsBaseSkuService::ensure()`，不再复制一大段 SKU 插入字段。
- 决策与知识：本记录；相似方法中的补丁必须使用方法级唯一上下文。
- 验证结果：修复前源码检查明确显示基准 SKU 插入位于 `createCustomerReportUnit()` 的 `return` 之后，且 `createCustomerReportGoods()` 没有返回值；修复后 `SkuInventoryContractTest` 通过。当前扩充守卫后的最新结果为 3 个测试、29 条断言。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-17 | SKU 级库存权威余额改造 | 给测试商品自动创建基准 SKU 时补丁落入相邻单位方法 | 只执行 `php -l`，没有方法范围和关键语句顺序契约。 |

## PIT-0020：商品维护权限只识别后台管理员令牌

- 状态：防护中
- 首次发生：2026-08-18
- 最近发生：2026-08-18
- 复发次数：0
- 适用范围：`GoodsMaintenancePermissionService`、小程序商品创建、商品维度维护与 `/api/jxc/workforce/me/permissions`
- 相关问题：PIT-0012

### 触发场景

店铺创建者使用小程序用户令牌新建商品。创建页先保存租户级商品维度，服务端返回“当前账号没有商品维护权限”，商品和 SKU 均未落库。

### 根因

商品维护服务只按后台 `tenant_admin` 的根管理员或菜单权限授权，并对所有带 `jxcFromUserToken` 标记的请求直接返回拒绝；员工电子权限目录同时没有 `goods.maintain`，因此店主身份和可绑定员工权限都无法进入商品维护授权链路。

### 错误做法

把“来自用户令牌”直接等同于“没有商品维护权限”，或只在后台菜单权限中定义业务能力，却让小程序页面依赖另一套不含该能力的电子权限目录。

### 正确做法

商品维护授权必须按令牌来源分流：后台管理员继续使用根管理员和菜单权限；小程序用户先校验当前租户与用户身份，再允许店铺 owner/admin，或允许已绑定且显式拥有 `goods.maintain` 的员工。`/me/permissions` 必须返回与写接口一致的权限键，供页面在任何写请求前预检。

### 防线

- 自动化防线：`tests/unit/GoodsMaintenanceAuthorizationContractTest.php` 固定用户令牌到店铺成员授权链路和 `goods.maintain` 目录契约；`tests/unit/GoodsCreationConstraintTest.php` 保留真实数据库行为测试，覆盖店主通过用户令牌保存商品维度。
- 架构防线：`GoodsMaintenancePermissionService` 是商品、分类、维度、云端加载与报货快速建品共用的唯一商品维护授权入口；两种令牌在该入口显式分流。
- 决策与知识：本记录；前端商品创建必须在租户级维度和商品写入前调用 `/api/jxc/workforce/me/permissions`。
- 验证证据：契约测试 `2 tests / 7 assertions`；店主、绑定员工及原后台管理员行为测试 `3 tests / 17 assertions`；前端创建流程 `14 tests` 全部通过；双轴 `code-review` 未发现硬性规范违规或规格偏差。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-18 | ChengXing-PHP#2 / ChengXing-ERP#3 | 测试账号预览 4 个 SKU 后保存失败 | 原权限测试只覆盖后台根管理员和菜单授权，没有覆盖小程序用户令牌与店铺 owner/admin 身份。 |

## PIT-0021：并发测试子进程遗漏权威身份上下文

- 状态：已防护
- 首次发生：2026-08-18
- 最近发生：2026-08-18
- 复发次数：0
- 适用范围：`tests/fixtures` 中独立启动 ThinkPHP 的并发 worker、员工电子权限校验
- 相关问题：PIT-0022

### 触发场景

`CustomerReportWorkflowTest` 使用两个 PHP 子进程并发提交报货，父进程已配置最高权限
测试管理员，但 worker 只写入 `tenantId`、`adminId` 和 `userId`。

### 根因

`WorkforceLogic::requirePermission()` 以 `request()->adminInfo.root` 和令牌来源作为权威
身份上下文。worker 没有复用父测试的完整上下文，权限服务因此退回租户成员数据库
查询；测试最小 schema 又不包含 `tenant_member`，两个子进程均在进入报货事务前退出。

### 错误做法

在并发或隔离进程测试中只复制租户 ID 和用户 ID，并假定权限服务会把该身份视为
根管理员；同时丢弃 worker 的 stderr，使夹具错误表现为业务结果为空。

### 正确做法

独立 worker 必须显式建立与测试场景一致的权威身份上下文，包括令牌来源和
`adminInfo`；并发断言应保留每个 worker 的 stdout/stderr 作为失败诊断。

### 防线

- 自动化防线：`tests/unit/CustomerReportWorkflowTest.php::test_two_concurrent_submissions_cannot_over_reserve_one_warehouse_balance()` 验证两个真实子进程均进入公开提交 seam，并在失败时输出各自 stdout/stderr。
- 架构防线：`tests/fixtures/customer_report_submit_worker.php` 显式设置 `jxcFromUserToken=false` 和根管理员 `adminInfo`，不依赖缺省权限回退。
- 决策与知识：本记录；测试身份必须与生产权限入口使用相同的权威字段。
- 验证结果：修复前两个 worker 均报 `la_tenant_member` 不存在；修复后 worker 进入真实并发事务，夹具根因不再复现。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-18 | ChengXing-PHP#6 | 并发 SKU 预留验收 | 既有并发测试丢弃子进程 stderr，且 worker 没有完整身份上下文。 |

## PIT-0022：默认工序惰性初始化使用先查后插

- 状态：已防护
- 首次发生：2026-08-18
- 最近发生：2026-08-18
- 复发次数：0
- 适用范围：`WorkforceLogic::ensureInitialProcesses()`、首次报货生成履约任务
- 相关问题：PIT-0004、PIT-0021

### 触发场景

一个新测试租户尚无默认工序，两个报货请求同时提交并在各自事务中生成履约任务。

### 根因

默认工序初始化按每个工序执行普通查询，再在不存在时插入。两个事务可以同时看到
`purchase` 不存在，随后一个事务提交，另一个事务因唯一键
`uk_tenant_work_process_code` 冲突而让整张报货单回滚；该冲突不是可重试死锁，提交层
只能返回通用失败。

### 错误做法

把数据库唯一键当作“先查再插”的并发兜底，却不在同一 SQL 中处理重复键；或者在
事务快照中捕获重复键后再做普通查询，后者仍可能看不到刚提交的并发行。

### 正确做法

默认工序首次写入必须使用原子 upsert。重复键分支只对唯一键中的 `code` 做同值更新，
保留既有工序名称、关键词和运营配置；核心工序的触发类型再按既有规则显式校准。

### 防线

- 自动化防线：`tests/unit/CustomerReportWorkflowTest.php::test_two_concurrent_submissions_cannot_over_reserve_one_warehouse_balance()` 在空默认工序状态下同时启动两个提交，断言一单 `submitted_ready`、一单 `submitted_shortage`，总预留为 1.0000。
- 架构防线：`WorkforceLogic::ensureInitialProcesses()` 通过 `duplicate(['code'])` 生成原子 `ON DUPLICATE KEY UPDATE`，不再使用“先查再插”。
- 决策与知识：本记录及 PIT-0004；所有位于报货事务内的惰性初始化都必须具备并发首写语义。
- 验证结果：修复前第二个事务稳定报默认 `purchase` 工序唯一键冲突；修复后并发测试通过（1 个测试、10 条断言）。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-18 | ChengXing-PHP#6 | 新租户首次并发报货 | PIT-0004 已保护库存事务和幂等键，但未覆盖履约任务依赖的默认工序惰性初始化。 |

## PIT-0023：服务端生成时间进入请求幂等指纹

- 状态：已防护
- 首次发生：2026-08-19
- 最近发生：2026-08-19
- 复发次数：0
- 适用范围：交付、结算及其他“客户端事实 + 服务端生成事实”共同落库的幂等写入口
- 相关问题：PIT-0004、PIT-0021

### 触发场景

两个进程使用同一幂等键并发确认同一次自配送客户交接。自配送没有客户端交接时间，
服务端在每个进程中各自读取当前秒；一个事务提交后，另一个进程按同键重放时跨过秒
边界，被错误判定为“同一幂等键提交了不同事实”。

### 根因

请求指纹混入了服务端当前时间。该字段是落库时由服务端生成的结果，不是客户端声明
且可稳定重放的输入，因此同一请求的指纹会随执行时刻变化。数据库唯一键正确阻止了
重复副作用，但不稳定指纹又拒绝返回已经提交的权威事实。

### 错误做法

把 `now()`、自动编号、数据库默认值或其他服务端生成结果直接放入请求指纹；或者只验证
“只有一条记录”，没有验证竞争请求和跨时钟重放都返回同一权威记录。

### 正确做法

请求指纹只包含客户端可重复声明、经过确定性规范化的业务输入。服务端生成时间可以保存
为首次提交事实，但不得参与后续请求相等性判断；客户端必须声明的实际时间仍应进入指纹。
提交竞争失败后，调用者按这个稳定指纹读取并返回已提交的追加事实。

### 防线

- 自动化防线：`FulfillmentWorkflowTest::test_self_delivery_replay_ignores_server_generated_handoff_clock()` 使用可控服务端时钟，在相同请求两次执行之间推进五秒，断言重放同一事件且库存只出库一次。
- 并发防线：`FulfillmentWorkflowTest::test_concurrent_same_delivery_key_returns_one_event_and_one_inventory_side_effect()` 使用两个真实 PHP 进程提交同一交付键，断言都返回同一事件，且交付事件、库存流水和负库存来源均只产生一次。
- 架构防线：`DeliveryVariantLogic` 只对固定线车和第三方配送这两类客户端必须声明的交接时间生成指纹；自配送的服务端交接时间只写入首次事件。
- 决策与知识：本记录及 PIT-0004。
- 验证结果：修复前双进程重放跨秒时稳定返回“同一幂等键不能提交不同的交付事实”；修复后原双进程用例通过（1 个测试、16 条断言），可控时钟回归通过（1 个测试、10 条断言）。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-19 | ChengXing-PHP#10 | 同一自配送交付键由两个进程并发确认 | PIT-0004 已约束锁序、事务后重放和请求指纹比对，但没有约束指纹只能包含可稳定重放的客户端事实。 |

## PIT-0024：待审批版本草案覆盖当前权威销售单

- 状态：防护中
- 首次发生：2026-08-19
- 最近发生：2026-08-19
- 复发次数：0
- 适用范围：销售结算 V1/V2、计费重量差待办、版本审批与拒绝恢复
- 相关问题：无

### 触发场景

已经形成正式 V1 的销售单提交 V2 更正。V2 包含非零计费重量差，需要最高权限审批；
服务端正确返回 `pending_weight_review`，但审批前的商品重量、金额和应收投影已经被
V2 草案覆盖。此时客户看到的当前详情不再是已批准的 V1，拒绝草案也无法可靠证明
权威版本从未被污染。

### 根因

待审批提案与已批准版本共用了同一组可变 `sales_order` / `sales_order_goods` 投影。
提交层先调用正式版本使用的 `applyDraft()`，再把动作标为待审批；状态字段虽然是
pending，权威明细和金额却已经发生了副作用。代码缺少“草案只保存于追加式动作快照，
批准后才应用到权威投影”的事务边界。

### 错误做法

先覆盖当前销售单投影，再依靠 `settlement_status=pending_weight_review` 表示尚未批准；
或者拒绝时再尝试从历史版本反向恢复。前者让未批准事实进入打印、分享、金额和应收
读取路径，后者增加恢复遗漏和并发覆盖风险。

### 正确做法

已有正式版本时，待审批 V2 只能把规范化明细、抹零、偏好、版本基线和原因保存到
`sales_settlement_action` 的不可变提案快照。当前 `sales_order`、
`sales_order_goods`、应收及债务快照在批准前保持 V1 不变；最高权限批准时在同一事务
中校验乐观版本并一次性应用提案，拒绝只关闭提案，不写回权威订单。首次 V1 尚无正式
版本时可以使用 `pending` 投影表达待审批，并在拒绝后恢复为未结算状态。

### 防线

- 自动化防线：`tests/unit/SalesSettlementWorkflowTest.php::test_pending_v2_weight_proposal_never_overwrites_authoritative_v1_and_reject_restores_it()` 先形成 V1，再提交需审批的 V2，断言待审批详情仍展示 V1、草案仅从 `pending_proposal` 读取、拒绝后 V1 明细与金额不变。
- 架构防线：`SalesSettlementLogic` 对已有正式版本的待审批分支只写追加式 action/todo；正式投影统一在批准或无需审批的正式化路径中应用，V2 拒绝路径不更新 `sales_order.update_time`。
- 决策与知识：`E:\object\ChengXing\CONTEXT.md` 中“待确认销售结算”“销售单编辑”“销售结算幂等”和“销售单版本冲突”的冻结定义。
- 当前验证证据：回归测试在修复前稳定暴露 V1 明细被 V2 覆盖和拒绝动作改写 V1 `update_time`；修复后 `SalesSettlementWorkflowTest` 20 个测试、204 条断言通过，Standards/Spec 双轴最终复审均无 P0-P2。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-19 | ChengXing-PHP#11 | 正式 V1 提交带计费重量差的 V2 草案 | 首版结算测试覆盖待审批 V1 和正式版本幂等，但未覆盖已有正式版本上的待审批更正是否保持权威投影不变。 |

## PIT-0025：派生幂等键遗漏独立业务动作身份

- 状态：防护中
- 首次发生：2026-08-19
- 最近发生：2026-08-19
- 复发次数：0
- 适用范围：负库存自动核销、库存更正及其他由业务事实派生内部幂等键的追加动作
- 相关问题：PIT-0004、PIT-0023

### 触发场景

同一销售单对同一负库存来源先减少实际交付重量、再加回、随后再次减少到相同重量。
两次合法减少会产生相同的余额前后值和分摊数量，但分别属于不同的销售结算动作。

### 根因

自动核销动作键只包含来源、订单、余额前后值和分摊数量，没有包含本次结算动作身份。
业务状态往返后，两个独立事实可以拥有完全相同的数值快照，第二个事实因此撞上第一个
事实的唯一键并回滚整次结算。稳定的状态字段不能代替业务动作身份。

### 错误做法

仅以“来源 ID + 订单 + before/after + 数量”派生内部幂等键，并假设同一状态变化不会在
后续合法业务动作中再次出现。

### 正确做法

内部派生幂等键必须同时包含调用链上已持久化、稳定且唯一的业务事实身份，例如
`settlement_action_id`；状态快照继续用于识别该事实的副作用内容，但不能单独充当事实身份。

### 防线

- 自动化防线：`SalesSettlementWorkflowTest::test_repeated_decrease_increase_decrease_uses_each_settlement_action_as_a_distinct_offset_fact()` 通过“减→加→减”回到相同余额前后值，断言两次核销动作均追加成功且结算推进到 V4。
- 架构防线：`settlement_action_id` 从 `SalesSettlementLogic` 经 `StockService` 传入 `NegativeInventoryLogic`，并进入 `sales_delivery_correction_offset` 的派生指纹；唯一约束仍以租户和派生动作键防止同一事实重复。
- 决策与知识：本记录、PIT-0004 与 PIT-0023；服务端生成时间不得进入请求指纹，独立业务动作身份也不得从内部派生键中遗漏。
- 验证结果：修复前目标测试稳定触发 `uk_tenant_negative_action_idempotency` 重复键并回滚；修复后 PHP #11 全部 20 个测试、204 条断言通过，Standards/Spec 双轴最终复审均无 P0-P2。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-19 | ChengXing-PHP#11 | 同一来源两次合法减少实重产生相同余额差量 | 既有 PIT-0023 只禁止不稳定的服务端时间进入请求指纹，没有要求内部派生键必须包含独立业务动作身份。 |

## PIT-0026：交付完成入口继续调用旧转销售链路

- 状态：防护中
- 首次发生：2026-08-19
- 最近发生：2026-08-19
- 复发次数：0
- 适用范围：真实交付后的记账工票完成、待结算销售单身份与销售结算入口
- 相关问题：PIT-0004

### 触发场景

真实交付已经按实际交付重量出库并创建 pending 销售单身份，记账工票随后进入
`ready_to_bill`。用户点击“确认开单”时，服务端却返回“交付已经完成出库，请在后续
销售结算中正式确认”，前端无法取得进入结算页所需的销售单 ID。

### 根因

交付模块接管“真实交付即出库并建立待结算身份”后，记账工票的完成入口仍调用旧
`CustomerReportLogic::convert()`。旧入口的职责是从报货单创建并出库销售单，它正确
拒绝已存在的 pending 身份；调用方却没有随领域职责迁移为“返回已存在身份”。原测试
把这条拒绝当成预期结果，因而保护了断链而不是保护主业务闭环。

### 错误做法

在交付后再次调用“报货转销售”入口，或把“旧入口正确拒绝二次出库”当作记账完成的
成功语义。

### 正确做法

记账完成必须锁定报货单和记账任务，读取交付事务已经创建的同租户 pending／pending_weight_review／formal
销售单身份，完成履约任务并返回 `settlement_orders`；响应丢失后的 completed 状态重放
仍返回同一身份。该入口不得再次扣库存、增加应收或创建平行销售单。

### 防线

- 自动化防线：`FulfillmentWorkflowTest::test_customer_report_delivery_creates_pending_order_without_running_sales_settlement()` 覆盖真实交付、记账完成和丢响应重放，断言返回同一 pending order、交付出库流水仍只有一条且应收仍为零。
- 边界防线：`test_mixed_delivered_and_undelivered_items_only_outbound_and_stage_the_delivered_lines()` 断言混合未交货只返回包含实际交付行的待结算身份。
- 架构防线：`FulfillmentTaskLogic::bill()` 按 report→task 稳定顺序加锁，只读取 `source_type=customer_report` 的既有销售单，不调用旧 `convert()`。
- 决策与知识：根目录 `CONTEXT.md` 中“交付出库”“待确认销售结算”和“赶线后补结算”的冻结定义。
- 当前验证证据：修复前两条公开行为测试稳定返回旧转换拒绝；修复后 `FulfillmentWorkflowTest` 58 个测试、868 条断言，`SalesSettlementWorkflowTest` 20 个测试、204 条断言，`CustomerReportRouteContractTest` 9 个测试、137 条断言通过，Standards/Spec 双轴最终均无 P0-P3。Codegraph 无 pending，但仍搜索不到本次新增重试方法与既有 `SalesSettlementLogic`，因此本 PIT 保持“防护中”。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-19 | ChengXing-PHP#11 → ChengXing-ERP#11 接口接线 | 任务看板确认开单无法取得待结算销售单 ID | PHP #8 测试只验证交付创建 pending 身份和防止二次出库，却把后续 bill 拒绝固化为预期，没有断言主链路能继续进入销售结算。 |

## PIT-0027：跨版本业务计数降级为前端本机缓存

日期：2026-11-06（保留2026-08-19原始记录及后续资格、卡片投影记录）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / code-review`（2026-10-25自动防护流程）。
- 说明：本轮更新“人工租户字段掩盖真实响应”的相同防线失效模式，不把客户资格投影修复当作原打印问题整体完成。
- 2026-11-02增补来源：`Matt Pocock / ask-matt`（用户指定）、`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（工作流调用）；复用原记录的真实响应投影遗漏分支，完成P15后返回剩余页面验收。
- 2026-11-06增补来源：`Matt Pocock / ask-matt`（用户指定）、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / tdd`、`Matt Pocock / code-review`（工作流调用）；本轮为历史单价查询及其前端消费者补充真实生产到消费的契约防线。

- 状态：防护中
- 首次发生：2026-08-19
- 最近发生：2026-11-06
- 复发次数：3
- 适用范围：客户销售单打印身份、跨版本累计计数与跨设备操作；客户建档返回的租户资格投影；记账准备卡片的未处理事项声明投影；客户成交偏好历史单价及报货、结算消费
- 相关问题：PIT-0001、PIT-0024

### 触发场景

同一客户销售单的 V1 已成功打印，随后编辑保存为 V2；页面却重新显示“首次打印”。
换手机、切换小程序存储或清理缓存后也会丢失既有重打次数。

### 根因

重打次数被保存在小程序本机 storage，且存储键包含销售单版本。客户销售单身份实际沿用
同一订单号，版本只是当前权威内容；设备缓存和版本都不是该业务计数的权威归属。测试又
手工注入并不存在于真实详情响应的租户字段，保护了辅助函数而没有保护公开接线。

### 错误做法

把需要跨设备、跨版本连续的业务事实保存在客户端缓存，或通过人工 fixture 构造生产响应
没有的身份字段，再以纯字符串键测试声称已经覆盖真实语义。

### 正确做法

打印前由服务端锁定同一租户下的当前正式销售单，以稳定幂等键准备并恢复同一打印回执，
按订单身份统计成功纸质副本并返回本次首次／重打编号；蓝牙打印完成后提交可重放的成功
或失败回执。客户端本地队列只保存待重传回执，不保存或覆盖权威计数；未知出纸结果必须
由用户确认。详情和下一次打印都只读取服务端累计结果，版本更新不得清零。

### 防线

- 自动化防线：`SalesSettlementWorkflowTest::test_print_receipts_accumulate_for_one_sales_order_across_versions_and_devices()` 先成功打印 V1，再保存 V2，断言详情和下一次打印仍连续累计，并覆盖成功回执重放与失败不增计数；`test_lost_v1_print_prepare_can_be_replayed_and_closed_after_v2_is_saved()` 证明 V1 准备响应丢失后即使已保存 V2，仍可按原键找回并关闭回执，再开始 V2 打印；`test_late_success_receipt_remains_replayable_after_another_device_reserves_the_next_copy()` 证明旧设备已出纸但回执迟到超过十分钟时，服务端不会把事实强制改成失败，新设备使用单调票次，两个迟到成功最终都能累计。
- 公开契约防线：`CustomerReportRouteContractTest::test_customer_sales_printing_exposes_prepare_and_result_receipt_routes()` 与前端 `sales-settlement-flow.test.mjs` 固定准备／回执路由、HTTP 动词和响应归一化。
- 架构防线：`customer_sales_print_log` 以租户和销售单订单身份保存准备与回执，`version` 只记录该副本所用内容，不参与累计身份分割。
- 决策与知识：根目录 `CONTEXT.md` 中“销售单重打”和“销售单编辑”；同一销售单沿用销售单号，版本变化不得重置重打次数。
- 当前验证证据：修复前前端测试明确固化按版本 storage 隔离且真实详情没有 tenant；复审继续证明打印准备响应丢失会留下无法恢复的 pending。修复后后端销售结算 23 个测试、255 条断言与路由契约 10 个测试、144 条断言通过，前端销售结算 15 项行为测试和 UI 契约通过。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-19 | ChengXing-ERP#11 | V1 打印后编辑成 V2 或换设备时重打次数归零 | 既有输出测试只检查某一次纸票标签，没有覆盖同一销售单跨版本、跨设备的权威累计；前端契约使用人工 tenant fixture 掩盖了真实详情响应。 |
| 2026-10-25 | takeover-20261025-customer-refund-frontend-01 | 客户已建成功，但真实详情缺 tenant_id，原生资格检查拒绝回填 | 隔离前端夹具自行提供 tenant_id；既有HTTP只验证建档幂等，未把真实详情交给原生资格检查 |
| 2026-11-02 | P15其他未处理事项逐页验收 | 声明有未处理事项后，真实review已有declared_has，但卡片漏字段，确认没有按钮仍可打开 | 既有防线未在真实HTTP回读上同时断言review与页面实际消费的card字段；服务端拒绝写入不能证明前端按钮已正确阻止 |
| 2026-11-06 | 商品单位与历史成交价优化 | 正式成交快照已有单价，偏好查询未返回，前端测试却自行提供price并自动填价 | 模拟响应没有经过真实成交确认与偏好读取；前后端各自通过不能证明字段实际可取得 |

### 2026-10-25资格投影复发与防线

已验证根因：`CustomerLogic::formatItem()` 重建详情与建档结果时遗漏租户字段；真实原生 `finishOpeningCustomer()` 需要核对 `tenant_id`，合成夹具却自行补齐了该权威字段。首轮真实退款桥接在9次传输后稳定失败，固定诊断为资格“不可用”。不放宽前端校验，由后端返回已经过权限验证的当前 `$tenantId`，不用来源行中的不可信租户值。

- 自动防线：`PreparationHttpWorkflowTest::test_customer_add_detail_and_creation_result_expose_current_tenant_without_cross_store_reads()`，实际 add／detail／结果回执的 ID 与租户一致，异店 detail 不可取、回执 unknown。与完整客户表单回归合计2项／63断言通过。
- 接线防线：应退客户款 implementation 的真实HTTP client 装载原客户列表、完整建档弹窗、根页与字段 methods，直接使用真实 PHP 响应，不由适配器补租户字段。最终20/20项、100次传输通过，含原键查询、主客户资格及回填。
- 边界：此客户投影分支已验证；原打印累计记录仍保持“防护中”，本轮未执行或重新宣称其打印机、跨设备及原生平台验收。

### 2026-11-02未处理事项卡片投影复发与防线

- 原任务锚点：P15真实HTTP验收在`excluded_declared_unresolved_cannot_none`失败；完成本次投影修复与防护后，继续P16至P18，不重做已完成页面。
- 已验证根因：`FinanceOpeningGuide::cards()`重建卡片时漏掉实际`review.declared_has`。真实HTTP回读中`categoryInfo.review.declared_has`为`true`，页面消费的`currentCard.declared_has`却为`undefined`；`index.vue`依赖后者禁用确认没有按钮。修复仅投影已有布尔事实，并按查看权限屏蔽受限卡片，不改声明写入、接口或数据库结构。
- 自动防线：`ChengXing-uniapp/docs/ui-previews/remaining-preparation-20261102/implementation/remaining-http-client.mjs`的固定P15检查，经真实Page→API→HTTP声明有未处理事项，再重新GET，同时断言`categoryInfo.review.declared_has === true`和`currentCard.declared_has === true`；直接尝试确认没有仍由真实服务端拒绝，回读保留原声明，未解决事项继续阻止完成。不在适配器补卡片字段，不用合成投影替代该公开接线。
- 已验证事实：首轮真实HTTP保留6项通过、声明投影及随后未执行项失败的红证据；最小修复后固定8项核心及2项权限／租户补充通过，Standards与Spec两轴确定发现均为0。最终同源重验同时确认91张现有业务表及旧档案金额比较未变；新建档案业务金额为零，授权范围、schema、范围外对照和权限均恢复，自有HTTP已停止。
- 证据：`../../../.scratch/p10-p18-acceptance-20261102/excluded/http-first-red.json`与`../../../.scratch/p10-p18-acceptance-20261102/excluded/http-result.json`。三张本机未安装的旧收付款表单独列于`missingLegacyTables`，不计作已执行；当前正式资金表已经实际比较。
- 未验证边界：本次只确认P15投影分支；原打印累计分支仍保持本条“防护中”状态，不据此宣称打印机、跨设备或原生平台验收通过。

### 2026-11-06历史成交价投影复发与防线

- 原任务锚点：商品单位交互、历史单价缺失诊断及新增商品审计；完成防护后继续三项修复的运行时验收，其他审计建议不扩入实施。
- 已验证根因：偏好事实只记录单位和来源，`latest()`也只投影这些字段；单价实际保存在`finance_document.confirmed_result.lines`。前端用手写`pricing_preference.price`模拟响应，测试固化自动填价，遗漏了真实生产者根本不返回该字段。
- 正确做法：偏好查询按租户、主客户、商品和SKU取得有效事实，再严格匹配确认快照中的交付明细与计价单位；只返回两位小数价格或`null`，保留真实零价。报货和结算展示日期及成交单来源，只有同单位、空白且可编辑时由用户明确采用。
- 自动防线：`tests/unit/FinanceBusinessWorkflowTest.php`覆盖真实保存、提交、确认、同单多明细、缺失或错配快照、客户与租户隔离、失效绑定、更正及零价原因；`../ChengXing-uniapp/scripts/pricing-preference-contract.test.mjs`调用该隔离库测试，直接把`GoodsLogic::detail()`返回的偏好交给真实报货与结算页面方法，不在适配器补造价格。PHPUnit正常运行不输出夹具；契约测试只在显式测试环境变量下接收合成测试业务的查询结果。
- 红绿证据：新增确认后偏好断言在修复前执行30条断言后因`null`不等于`35.00`失败；修复后原路径通过。两处前端自动填价和采用行为分别保留失败、通过记录；异常快照测试另捕获并修复宽松整数转换导致错配身份被接受。
- 已验证事实：本轮历史价格分支已防护。相关后端回归55项、592断言通过；实际后端响应经两处前端消费者的跨仓库契约测试1项通过；前端相关回归111项、320和375像素宽度布局测试1项通过。需求复核发现采用零价后的报货载荷仍丢弃零价，补充“采用零价→构建提交载荷”红绿回归后关闭；最终规范与需求两轴未关闭发现均为0。最终小程序生产构建与全部产物检查通过。
- 运行时验证：复用现有HBuilderX开发目录项目，经MCP点击基础单位并断言弹窗状态、默认单位、绑定和未修改标志；MCP截图只返回2×2像素，视觉步骤降级使用`computer-use / computer-use` Skill，已看到解释弹窗、新文案及示例，并实际关闭弹窗后确认状态不变。
- 尚未验证或受环境限制：当前门店的销售结算入口自动转到记账准备页，未进行真实成交操作，也未将隔离库与页面方法契约测试写成完整HTTP或生产运行时联调通过。本条继续保留原打印累计分支的“防护中”状态，不据此声称打印机或跨设备验收通过。

## PIT-0028：同一销售单身份在详情和批量入口各自选择来源

- 状态：已防护
- 首次发生：2026-08-26
- 最近发生：2026-08-26
- 复发次数：0
- 适用范围：销售结算列表、重量差待办、销售单详情与客户销售单打印身份

### 触发场景

一个销售单含有多条来源于不同报货明细的商品行。批量入口按 `order_goods.id` 取第一条来源，详情按
`customer_report_item.id` 取第一条有效来源；当两张表的自增顺序不同，或前一条报货明细已经软删除时，
用户在列表、待办和纸票上会看到不一致的子客户。

### 根因

同一“首条有效报货明细”业务规则在详情和批量映射中各自实现，排序字段和软删除回退逻辑发生分叉。

### 正确做法

所有入口通过同一解析器，以 `customer_report_item.id ASC` 选择每个销售单首条未软删除的来源；无有效
来源时才回退到销售单主客户。禁止根据 `order_goods` 的插入顺序决定客户销售单身份。

### 防线

- 自动化防线：`SalesSettlementWorkflowTest::test_customer_identity_uses_first_valid_report_item_identically_for_detail_and_list()` 构造 `order_goods` 与 `customer_report_item` 反序，并将较小报货明细软删除，断言详情和列表始终选择同一有效子客户。
- 架构防线：`SalesSettlementLogic::firstValidCustomerReportItemsForOrderSources()` 是详情、列表和重量差待办唯一的来源选择器。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-26 | ChengXing-ERP#11 终审 | 多子客户销售单在不同入口显示不同身份 | 原有打印回执测试保护版本累计，不覆盖来源排序与软删除回退。 |

## PIT-0029：沙箱内命令不可见被误判为 Codegraph 安装缺失

更新日期：2026-10-03

### 本次补充来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock / 用户级自定义
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / code-review`（自动调用）
- 说明：注销验收期间复核索引遗漏，沿用本条已有的子项目监视器缺失根因及同步脚本，不创建重复记录。

- 状态：复发，防护中
- 首次发生：2026-08-27
- 最近发生：2026-10-03
- 复发次数：2
- 适用范围：Codex 受限终端中对 `ChengXing-PHP`、`ChengXing-uniapp` 的 Codegraph 增量同步与新符号验证
- 相关问题：无

### 触发场景

Codegraph MCP 可以读取旧索引，但新增 `PurchaseBatchLogic` 尚未进入索引。受限终端执行
`where codegraph` 和 `Get-Command codegraph` 均无结果，于是错误判断本机没有安装
Codegraph，未继续尝试宿主机权限下的同步命令。

### 根因

Codegraph 0.9.7 及其 npm 命令垫片实际存在于用户级 `%APPDATA%\npm`，但 Codex
工作区沙箱不能读取该目录；沙箱内的命令解析结果只反映当前权限视图，不能证明宿主机
未安装工具。当前 MCP 配置只启动 `codegraph serve --mcp`，没有固定 `--path`；服务按
客户端 `rootUri` 运行在未初始化的项目族根目录，而两个既有索引位于子项目目录。通过
`projectPath` 可以查询这些子索引，但不能据此证明当前服务已为每个子索引建立文件监听；
Codegraph 文档也明确把沙箱环境列为需要手动同步的场景。因此原监听器没有消费本次
子项目变更，需要显式执行增量同步。Vue2
Options API 对象方法（例如 `savePurchaseBatch`）不会被当前解析器展开为方法节点，也
不能单独作为索引新鲜度探针。

### 错误做法

仅根据沙箱内 `where`／`Get-Command` 失败就声明 Codegraph 未安装；或者只用 Vue2
Options API 对象方法是否可搜索判断整个前端索引是否陈旧。

### 正确做法

先用 `codegraph_status` 和只读 SQLite 探针确认索引库健康、目标文件是否存在及
`modified_at` 是否与磁盘一致。沙箱内命令不可见时，在明确授权下以提升后的宿主机
权限运行 `codegraph --version`，再对已初始化项目执行 `codegraph sync .` 和
`codegraph status .`；不得因此重复 `codegraph init`。PHP 使用新增类或方法验证，
Vue2 使用新文件、组件或顶层常量验证，不以 Options API 对象方法作为唯一探针。

### 防线

- 可重复探针：只读查询 `.codegraph/codegraph.db` 的 `files`／`nodes` 表，要求 PHP 新类进入节点；前端目标文件的索引 `modified_at` 与磁盘时间一致、`errors` 为空，并能检索新增顶层常量或组件。
- 运行防线：沙箱内解析不到用户级 CLI 时，先验证宿主机 `%APPDATA%\npm` 命令垫片，再在授权下进入每个已初始化子项目运行 `codegraph sync .`；全局 MCP 未固定该子项目 `--path` 时，不把无 pending 的查询结果等同于文件监听已覆盖该索引。禁止把权限隔离误报成安装丢失或擅自重建索引。
- 2026-09-14：新增 `scripts/sync-codegraph.ps1`，显式解析项目路径、拒绝未初始化仓库，并在 PATH 查询失败后检查宿主用户 npm 垫片；实际执行增量同步和状态校验。前端使用 `-ProjectPath ../ChengXing-uniapp`。脚本不可见时须在宿主用户权限下运行，不得把沙箱视图当作安装检测结论。
- 自动化限制：仓库测试不能自行取得 Codex 沙箱外权限，当前无法把宿主机 CLI 可见性变成无人值守测试，因此本 PIT 保持“防护中”。
- 决策与知识：本记录及用户级 `C:\Users\ASUS\.codex\AGENTS.md` 的 Codegraph 增量同步规则。
- 验证结果：两个索引库 `quick_check=ok`；同步后 PHP 可检索 `PurchaseBatchLogic`，前端可检索 `purchaseBatchAPI` 及三个采购批次组件，目标 Vue 文件索引时间晚于修改时间且无解析错误。
- 2026-09-14 复发：财务修复任务只查询无 pending 状态后把同步留为限制；宿主机确认 Codegraph 0.9.7，PHP 增量同步补入 19 个变化文件后可检索 `FinanceManagedScopeGuard`。原防线停留在操作约定，未提供能直接执行的宿主 CLI 解析与子项目同步入口。
- 2026-10-03 复发：会话根目录为没有索引的 `E:\object\ChengXing`；默认 `codegraph_status` 明确返回未加载项目。指定 PHP `projectPath` 仅打开旧索引，工具实现 `mcp/tools.js::getCodeGraph()` 使用 `openSync()`，没有启动该子项目的监视器。PHP 索引及 WAL 停在 10 月 1 日，新增的 `TenantClosureService` 文件与符号查询均无结果。执行 `codegraph sync E:/object/ChengXing/ChengXing-PHP` 补入 20 个变化文件后，同一 MCP 查询立即能找到该类。此前未调用已有同步脚本，单靠无 pending 误判同步状态，原操作防线没有被执行。
- 当前可执行防线：项目族根目录会话通过 `projectPath` 查询子索引时，先运行已有 `scripts/sync-codegraph.ps1 -ProjectPath <已初始化子项目>`；同步后以本次新增类或文件确认可检索。该脚本不负责启动持续监视器，因此后续编辑完成仍须同步；本次没有修改全局 MCP 配置，不能宣称永久解决自动监视问题。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-27 | 采购批次与供应商子进货单 | 提交后检查 Codegraph 增量同步 | 原规则要求检查状态，但没有区分沙箱命令可见性与宿主机安装状态，也没有说明 Vue2 Options API 方法不是可靠的新鲜度探针。 |
| 2026-10-03 | 租户注销继续验收 | PHP 新增类无法检索，索引无 pending | 子项目查询不创建监视器；既有同步脚本没有执行，状态检查无法发现尚未进入监视队列的变更。 |

## PIT-0030：新建保存场景继承更新 ID 的正数校验

### 报告来源（2026-10-09 复发）

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / tdd`（由防复发流程调用）
- 说明：新增执行工序复现了已有的新建 ID 校验根因；本次更新原 PIT 并把自动化防线扩展到工序保存场景。

- 状态：已防护
- 首次发生：2026-08-29
- 最近发生：2026-10-09
- 复发次数：2
- 适用范围：`ChengXing-PHP` 中同时承担新建与编辑的 Workforce 保存场景，当前包括员工档案与执行工序
- 相关问题：无

### 触发场景

小程序新增员工或执行工序时，前端按既定新建语义提交 `id: 0`。员工保存曾因此被拒绝；2026-10-09 新增“采购”工序时再次出现“id必须大于 0”。

### 根因

`WorkforceValidate` 的全局 `id` 规则为 `require|integer|gt:0`。ThinkPHP 在执行验证规则时先把 `gt:0` 标准化为规则类型 `gt`，再以该类型匹配 `remove()` 项。员工场景曾因错误使用 `remove('id', 'require|gt:0')` 残留 `gt`；工序场景则只移除了 `require`，同样残留 `gt`。两者都会在控制器进入逻辑层的新增分支之前拒绝 `id: 0`，造成前后契约不一致。

### 错误做法

为可新建也可编辑的保存场景只移除 ID 的必填规则；只修复一个相邻场景而不检查同一验证器中的其他保存场景；误以为 `remove()` 可以按带参数的 `gt:0` 删除规则；或把前端的 `id: 0` 改成伪造的正数 ID。

### 正确做法

保存场景以规则类型移除 `require|gt`，再追加 `egt:0`，使 ID 成为“可缺省或为非负整数”：`0` 表示新建，正数表示编辑，负数仍被拒绝。保持现有读取和状态切换入口的正数 ID 约束不变。

### 防线

- 自动化防线：`tests/unit/WorkforceValidateSaveEmployeeTest.php` 与 `tests/unit/WorkforceValidateSaveProcessTest.php` 分别覆盖员工和执行工序的 `id: 0` 新建、正数 ID 编辑和负数 ID 拒绝。
- 架构防线：`WorkforceValidate::sceneSaveEmployee()` 与 `sceneSaveProcess()` 都按 ThinkPHP 规则类型显式移除继承的 `require|gt`，再追加 `egt:0`，与对应逻辑层的新增／编辑分支一致。
- 决策与知识：根目录 `CONTEXT.md` 中“员工档案”“员工工序能力”和“员工电子权限”的独立定义。
- 验证结果：修正前用 `D:\xampp\php\php.exe vendor\bin\phpunit tests\unit\WorkforceValidateSaveEmployeeTest.php --colors=never` 稳定复现 3 例中的 `id: 0` 失败；修正后同一聚焦命令通过（3 tests, 3 assertions）。本机可使用 `D:\xampp\php\php.exe`；完整 PHPUnit 因等待外部依赖而在约 9 分钟、CPU 约 0.64 秒后被终止，未完成且不得写成通过。真实微信开发者工具回归仍待部署后完成。
- 2026-10-09 复发验证：`C:\Users\ASUS\AppData\Local\Programs\PHP\8.2\php.exe vendor/bin/phpunit tests/unit/WorkforceValidateSaveProcessTest.php` 修复前稳定得到“id必须大于 0”（1 failure），修复后 3 tests / 3 assertions 通过；尚未在部署后的微信小程序使用真实账号完成保存验收。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-08-29 | 冻结 V1 真实数据验收 / 员工工序能力配置 | 新增只具备“杀鱼”能力的纸质员工被保存接口拒绝 | 既有履约测试直接调用逻辑层，绕过控制器校验；没有覆盖小程序实际提交的 `id: 0` 保存契约。 |
| 2026-08-29 | 新增员工保存校验回归 | 首版候选补丁写为 `remove('id', 'require|gt:0')`，聚焦 PHPUnit 仍拒绝 `id: 0` | 当时未使用可用的 `D:\xampp\php\php.exe` 执行聚焦测试，未暴露 ThinkPHP `remove()` 只按标准化规则类型匹配的细节。 |
| 2026-10-09 | 新增执行工序保存修复 | 新增“采购”工序提交 `id: 0` 后弹出“id必须大于 0” | 原防线只覆盖 `sceneSaveEmployee()`，没有约束同一验证器内同样承担新增／编辑的 `sceneSaveProcess()`。 |

## PIT-0031：业务回归未执行到断言，留下无效测试夹具

- 状态：复发
- 首次发生：2026-09-14
- 最近发生：2026-11-13
- 复发次数：1
- 适用范围：财务工作台、跨店报表与导出、采购待办的 PHPUnit 验收
- 相关问题：PIT-0002、PIT-0029

### 触发场景与根因

隔离 MySQL 3307 停止时，新财务用例在连接阶段以 0 assertions 退出，夹具一直没有实际执行。恢复实例后依次发现：清理和查询 `tenant_relation` 前未创建测试表；分店期初余额引用了不存在的账户；声称重试旧导出的断言每次生成新的幂等键。前端通过和 PHP 语法通过均无法发现这些问题。

### 防线

- `scripts/test-finance.ps1` 固定恢复既有、仅监听本机 3307 的 `data-test` 实例，给予崩溃恢复 180 秒；拒绝不符合隔离配置的数据目录，自动解析实际 PHP，并保留 PHPUnit 失败退出码。`tests/bootstrap.php` 继续强制 `.env.testing`、`chengxing_test_*` 库名和隔离标记。
- `FinanceBusinessWorkflowTest::setUp` 从正式门店关系迁移抽取建表语句；跨店用例建立分店真实账户并复用同一导出命令验证撤权重取，另验证缩小范围的新命令可成功。
- `test_purchase_todo_finds_exact_arrival_beyond_first_page_and_rechecks_scope_and_remaining_quantity` 经公开业务逻辑创建 21 笔到货，验证精确来源、异店与异供应商隔离、分次结算余量以及结清后不可选。

### 验证证据

2026-09-14：连接失败为 1 test / 0 assertions / 1 error；恢复后完整 Finance 测试通过 328 tests / 11470 assertions，无跳过。采购回归加载旧 `FinancePurchaseBatches` 时稳定失败（预期第21条来源、实际为空），当前实现通过 1 test / 59 assertions。全程仅使用本机隔离测试库；不以这些结果宣称生产部署或实体手机验收已完成。

### 2026-11-13 复发与诊断补证

- 原任务锚点：核对收付款后续验收，排查实际接口缺少新规则及隔离数据库连接被拒绝；补证后返回环境原因诊断，不扩大机型检查。
- 已验证：宿主 Windows 最近启动于 2026-11-13 11:53:16；隔离 MySQL 上次就绪日志为 2026-11-11 14:09:18（Asia/Shanghai），遗留 PID 已不存在，没有 MySQL Windows 服务、进程或 3307 监听。`.env.testing` 与 `my-test.ini` 均指向 `127.0.0.1:3307`，不是端口配置不一致。
- 原防线未阻止的原因：验收直接调用 PHPUnit，没有使用已有 `scripts/test-finance.ps1` 恢复测试实例；将可恢复的本地依赖停止留为环境阻塞。现有脚本没有被所有直接 PHPUnit 调用强制经过，不能宣称这一执行缺口已永久解决。
- 实际恢复与验证：使用现有入口 `scripts/test-finance.ps1 -PhpPath <本机 PHP 8.2> -Filter FinanceBusinessValidationWorkflowTest`，只恢复既有 `data-test`；没有重新初始化、清库或重建开发库。测试从 3 tests / 0 assertions / 3 errors 变为 **3 tests / 19 assertions 通过**；命令退出后 TCP 3307 仍可连接。证据：`.finance-diagnosis-workflow.log`。
- 验收边界：恢复本机数据库不发布 PHP 代码，也不改变微信实际请求的远程域名；远程 `validation_rules` 缺失仍需独立完成部署与真实接口核验。
- 后续防线建议：统一数据库验收入口，在直接 PHPUnit 的数据库依赖失败时提示现有恢复命令；本次仅验证已有入口，不新增后台服务或开机启动配置。

## PIT-0076：宝塔站点 PHP 与终端 CLI PHP 版本不一致

- 状态：防护中
- 首次发生：2026-09-25
- 最近发生：2026-09-25
- 复发次数：0
- 适用范围：宝塔生产发布、`scripts/migrate.php` 及其他 PHP CLI 运维命令
- 相关问题：PIT-0016

### 触发场景

宝塔站点已经选择 PHP 8.x，但 SSH 终端直接执行 `php scripts/migrate.php --dry-run`
时，系统 PATH 仍解析到 PHP 7.x；迁移器在解析 `--env=` 参数时调用 PHP 8 才提供的
`str_starts_with()`，因此在访问数据库前报 `Call to undefined function`。不带参数执行时，
空参数列表没有触发回调，可能表现为迁移成功，从而掩盖 CLI 运行时仍不受支持。

### 根因

宝塔 PHP-FPM 站点版本与 shell 中的 `php` 命令是两套独立选择。项目
`composer.json` 要求 PHP `>=8.0`，但发布步骤只提示执行迁移，没有在所有迁移命令前
验证实际 CLI 可执行文件和版本，也没有阻止操作人员把站点面板版本误认为终端版本。

### 错误做法

看到宝塔站点使用 PHP 8.x 就直接运行 PATH 中的 `php`；或因为无参数迁移偶然成功，
就认定 `--dry-run`／`--status` 报错只是迁移器功能问题。

### 正确做法

发布前先执行 `php -v` 和 `which php`。若 PATH 不是项目要求的版本，使用宝塔安装目录中
明确的 PHP 8 可执行文件，例如 `/www/server/php/82/bin/php`，依次执行
`--dry-run`、正式迁移和 `--status`；同时确认站点 PHP-FPM 与 CLI 均满足
`composer.json` 的版本约束。

### 防线

- 现有人工防线：`docs/deployment-guide.md` 已写明 PHP `>=8.0`，但只放在 Composer 故障排查中，尚未覆盖迁移前置检查和 PHP-FPM／CLI 分离。
- 自动化防线：待后续发布任务在迁移器或宝塔发布脚本入口增加清晰的 `PHP_VERSION_ID` 前置失败，并用契约测试固定“版本检查先于参数解析和数据库连接”。本次仅诊断生产现象，未获授权修改发布代码，因此状态保持“防护中”。
- 临时运行约束：生产运维命令显式使用经 `-v` 验证的 `/www/server/php/8x/bin/php`，不依赖 shell PATH。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-25 | 客户重量范围迁移宝塔发布 | `--dry-run` 因 `str_starts_with()` 未定义而失败，无参数迁移随后成功 | 部署文档没有在迁移步骤验证 CLI PHP，且无参数路径没有调用参数过滤回调，造成环境兼容的假象。 |

## PIT-0077：待办查询预算只绑定输出项导致候选扫描绕过上限

- 状态：已防护
- 首次发生：2026-09-28
- 最近发生：2026-09-28
- 复发次数：0
- 适用范围：统一待办来源适配器中的数据库分页与外部候选分页循环
- 相关问题：无

### 触发场景

统一待办读取采购到货差或在途资金候选时，候选行会先经过业务条件过滤；当大量行不生成待办时，
请求仍会持续翻页扫描，但候选数量和执行时间没有进入 `TodoQueryBudget`。

### 根因

请求预算的计费点主要放在 `TodoItemBuffer::add()` 和两个通用 `chunks()` 辅助方法中，边界实际表达的是
“输出待办”而不是“扫描候选”。手写分页循环没有统一迭代入口，提前 `continue` 的候选因此完全绕过
20 万行和 8 秒预算；相同模式同时出现在采购差异与在途核对路径，具备继续扩散的现实路径。

### 错误做法

只在成功生成待办时调用 `checkpoint()`，或依赖每页 500 条误认为完整请求天然有界；分页数量本身并不限制
总页数，也不能约束候选解码和业务过滤所消耗的时间。

### 正确做法

所有来源适配器的候选集合都必须通过 `TodoQueryBudget::candidates()` 迭代，在业务过滤和任何
`continue` 之前逐行计费。`TodoItemBuffer` 仍保留输出身份和结果项边界，两层防线分别约束扫描量与输出量。

### 防线

- 自动化防线：`TodoRouteContractTest::test_all_todo_provider_candidate_loops_use_the_request_budget_iterator()`
  禁止两个来源适配器出现裸 `foreach ($rows as $row)`，并固定在途候选使用同一预算迭代器；同时断言
  迭代 3 个候选会把请求预算行数增加到 3。该契约同时要求在途核对分页使用 `presentMany()`，并禁止
  恢复逐来源 `present()` 映射。
- 架构防线：`TodoQueryBudget::candidates()` 成为任务域与财务域来源适配器的统一候选迭代边界；
  通用分页和手写分页均不再各自决定是否计费。`FinanceTransitReviews::presentMany()` 与
  `FinanceAccountTransfers::settlementsMany()` 按当前 20 个来源批量加载事实，单条入口也委托批量实现，
  避免预算检查前出现每来源约 14—16 次查询的 N+1。
- 验证结果：新增契约测试修复前稳定失败；接入统一迭代器与在途批量边界后通过；15 个在途核对、
  互转更正和承接回归用例共 646 条断言通过。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-28 | 统一待办事项终审 | S10 大量零差异行与 S18 正常在途行被过滤时可绕过请求预算 | 原预算测试覆盖结果项和部分失败语义，没有约束每一个候选扫描循环必须在过滤前计费。 |

## PIT-0078：隔离库守卫分叉使数据库行为测试永久跳过

- 状态：已防护
- 首次发生：2026-09-28
- 最近发生：2026-09-28
- 复发次数：0
- 适用范围：`ChengXing-PHP` PHPUnit 启动保护、数据库行为测试与多进程测试子进程
- 相关问题：PIT-0031（业务回归未执行到断言）

### 触发场景与根因

PHPUnit 启动保护只允许本机 3307 的 `chengxing_test_*` 数据库，但退货并发测试和租户隔离行为测试各自复制了一份守卫，只接受 `chengxing_full_suite_*`。两个规则没有交集，导致这些测试在所有合法环境中都以 skipped、0 assertions 结束。并发子进程还自行初始化默认环境，绕过父进程的 `.env.testing` 保护；夹具同时缺少采购退货表、SKU 库存和供应商绑定，恢复执行后无法到达业务断言。

### 错误做法

在每个测试类里复制库名、端口和凭据规则；把环境不匹配写成跳过；多进程测试只加载 `vendor/autoload.php` 和默认应用环境；以测试文件存在或 PHPUnit 绿色但含 skip 作为并发行为已验证的证据。

### 正确做法与防线

- `tests/support/IsolatedDatabaseGuard.php` 是启动阶段与运行阶段唯一的隔离库判定边界，同时只接受显式 TCP 地址 `127.0.0.1:3307`、`chengxing_test_*`、`la_` 前缀、非空测试密码和显式隔离标记；拒绝可能绕过 TCP 端口限制的 `localhost` Unix socket 语义。
- `tests/bootstrap.php` 与行为测试共用该守卫；启动保护已经放行而运行配置不一致时明确失败，不再静默跳过。并发子进程直接加载同一 bootstrap。
- `IsolatedDatabaseGuardTest` 固定安全配置两种表示的一致性，并覆盖标记、库名、主机、端口、前缀和密码的拒绝路径。双 worker 测试使用文件 barrier，父进程确认两个子进程都就绪后同时放行，并在 `finally` 中回收进程和临时文件。
- 退货行为夹具从正式迁移提取缺失表定义，并建立真实 SKU、仓库 SKU 余额和供应商绑定；财务写入失败改用测试租户专属 CHECK 约束注入，不再依赖开启 binary log 时需要 SUPER 权限的触发器。
- 验证结果：修复前并发过滤为 2 tests / 0 assertions / 2 skipped；修复后 `IsolatedDatabaseGuardTest` 为 8 tests / 9 assertions，完整 `SalesReturnRollbackGuardTest` 为 12 tests / 450 assertions，`TenantAuthorizationRemediationContractTest` 为 4 tests / 52 assertions，均无跳过。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-28 | 统一待办事项终审 | 要求实际并发验证时发现两条多进程测试从未执行 | 启动保护和类内保护分别演化，完整套件只统计 skipped，没有断言“关键行为测试必须进入断言”。 |

## PIT-0079：已取得业务锁但业务校验仍读取事务旧快照

- 状态：已防护
- 首次发生：2026-09-28
- 最近发生：2026-11-17
- 复发次数：3
- 适用范围：销售退货、采购退货、采购入库的并发幂等与可退数量校验；商品名称及别名冲突判定；订单取消后待定/待退实物保护；采购需求的安排数量校验
- 相关问题：PIT-0078

### 触发场景与根因

两个进程并发把同一原单下的两张退货单从 3 编辑为 6。事务虽然依次锁住租户、退货单和原单，但 `FinanceIntegration::installed()` 在锁前做了普通查询，可能已经建立 MySQL `REPEATABLE READ` 快照；后续幂等键和累计退货量仍用普通一致性读，因此等待者取得锁后仍看见前一事务提交前的数据，两次编辑都成功，合计退货超过原单数量。相同快照窗口也会让并发同幂等键创建落入唯一键异常，而不是重放已提交结果。

### 错误做法

认为事务中只要出现过 `FOR UPDATE`，之后的所有普通查询就会自动读取最新提交；或只锁原单，不把真正参与判定的幂等记录和累计明细纳入当前读。

### 正确做法与防线

- 供应单、销售退货单和采购退货单的幂等键重放查询使用锁定当前读。
- 2026-10-01 扩展：`GoodsAliasService::resolveTenantCreateConflict()` 在租户写锁内，对名称、别名及最终商品记录使用当前读。实际双进程重复复现“一次创建成功、另一次别名唯一键异常”；仅修改这三个读点后，既有 `GoodsCreationConstraintTest::test_two_concurrent_creations_return_one_goods_id_without_duplicate_rows` 变绿，验证两个调用返回同一商品且只保留一条别名（1 test / 9 assertions）。临时 SQL 探针已移除。
- 销售退货累计查询锁定退货单与明细；采购退货明细使用锁定当前读后按四位小数在 PHP 中累加，避免带 `GROUP BY` 的锁语义不明确。
- 实际双进程回归同时覆盖同键创建只产生一份主单、明细、库存流水和审计，以及两张退货单并发扩量时恰好一成一败且失败码为 `RETURN_QTY_EXCEEDS_AVAILABLE`。
- 验证结果：修复前销售退货并发扩量两个响应均成功；修复后并发过滤 2 tests / 211 assertions 通过，完整退货行为测试 12 tests / 450 assertions 通过。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-28 | 统一待办事项终审 | 实际双进程验证退货编辑与同键创建 | 并发测试被 PIT-0078 的互斥环境守卫永久跳过，既有静态锁顺序断言无法发现一致性读仍使用旧快照。 |
| 2026-10-01 | 客户送货功能接手修复 | 商品创建双进程取得租户锁后仍漏掉前一事务刚提交的同名商品与别名 | 旧防线只覆盖退货/库存数量；商品冲突查询仍用普通一致性读。 |

### 2026-10-12 待定货物扩展

- 来源：用户级自定义 / prevent-repeat-pitfalls、Matt Pocock / diagnosing-bugs、tdd、code-review；发现于模板 3 待定货物实现复审，完成后返回该任务的构建及验收。
- 触发与根因：出库事务先建立 RR 快照，另一连接随后把待定量改为待退并提交。主记录虽用当前读，待退明细仍以普通 `sum()` 读旧快照，导致持有量漏算。
- 红色证据：`.scratch/pending-goods-concurrent-red.log`，1 test / 1 assertion / 1 failure；真实 `deliverAttributedWithinTransaction` 错误将持有的 5 斤扣成 4 斤。
- 自动化防线：`PurchasePlanTest::test_pending_return_hold_uses_current_read_after_another_connection_plans_return` 使用真实第二 PDO 连接固定交错；`permitsOutboundWithinTransaction` 对主记录与待退明细都采用锁定当前读，四位小数累加。
- 绿色证据：`.scratch/pending-goods-final-targeted.log` 为 2 tests / 48 assertions 全部通过，其中双连接用例验证拒绝越过待退锁定；财务用例验证抵扣、撤销与再次抵扣。状态：已防护；两轴定点复审通过，未进行生产并发压测。
- 原防线未覆盖原因：既有双连接用例覆盖原单可退量及商品名称冲突，没有覆盖新增待定主记录与待退子记录的持有量组合。

### 2026-11-17 采购安排扩展

日期：2026-11-17（Asia/Shanghai）

#### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement-spec`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（自动调用）。
- 说明：原任务为任务调度与采购计划实施；在多采购员防重复安排的公开接口回归发现同根因，补齐防线后返回打印及到货整体验证。

- 触发条件：两个真实 PHP 进程同时为同一来源100斤各安排60斤。幂等键预查已经建立RR快照，后取得报货明细锁的进程仍以普通一致性读累计已安排来源。
- 根因：稳定来源锁并不刷新事务此前建立的快照；需求覆盖与已安排量的普通聚合读取看不见前一事务刚提交的60斤。
- 红色证据：`.scratch/purchase-snapshot-red.log` 在隔离库用同一公开create接口的旧快照读取对照复现，两个请求都成功，总安排120斤。对照只替换派生来源读取并固定进程交错，未改共享业务库。
- 正确做法：取得稳定来源锁后，覆盖事实及安排来源统一使用锁定当前读，再以四位小数计算尚未安排量；同请求指纹的重放也在稳定来源锁之后核对。可用库存及核实依据按当前库存记录核对。
- 自动化防线：`PurchaseArrangementTest::test_two_real_connections_cannot_arrange_overlapping_source_quantities` 与 `tests/fixtures/purchase_arrangement_worker.php`，断言仅一份60斤成功，剩余40斤；同套测试覆盖重试不增加安排及库存核实。
- 绿色证据：`.scratch/purchase-snapshot-green.log`；只证明隔离测试中的双进程竞争，未进行线上并发压力验收。
- 原防线遗漏：原双连接测试覆盖退货和待定持有量，没有覆盖新增采购安排的派生需求数量。
- 旧防线引用更新：2026-10-12 的待退锁定回归现位于 `PendingGoodsRegressionTest::test_pending_return_hold_uses_current_read_after_another_connection_plans_return`，原自动建采购计划测试已经被当前契约替换。


## PIT-0080：统一待办适配器复制业务规则后与权威写模型漂移

- 状态：已防护（本轮本地权限回归与独立双轴复核通过，不代表服务部署完成）
- 首次发生：2026-09-29
- 最近发生：2026-11-15
- 复发次数：2
- 适用范围：统一待办财务来源适配器、待办目标路由、打印恢复权限与报货详情开单能力投影
- 相关问题：无

### 触发场景与根因

统一待办为了生成只读投影，在适配器内重新猜测了业务完成状态、付款授权、可操作主体、打印操作人和盘点单据身份。权威写模型把负库存待办写为 `open`／`closed`，适配器却排除从未写入的 `resolved`；付款来源在 `FinanceDocumentPolicy` 中分属供应商、员工和客户动作，适配器却用一组宽泛权限并统一跳到供应商页面；打印回执的写接口按“数字 ID + 身份类型”或门店最高权限校验，适配器只校验查看权限；盘点开始单与盘点结果单又被当成两种待办身份。适配层复制规则后没有以权威动作闭环做行为测试，因而在原业务继续演化时静默漂移。

### 正确做法与防线

- 待办只投影权威业务状态：负库存仅查询 `open`，完成仍由既有处理逻辑写入 `closed`。
- 同一个可执行动作必须使用同一个规范身份和唯一来源：待确认盘点仅由 S05 以 `result_document_id` 对应的 `finance-document:{id}` 投影，S12 只处理确认后的差额复核。不同来源的分页候选批次不能保证同时包含同一动作，即使规范身份相同也不足以跨页去重。
- 到期付款按类别映射到 `supplier_payment`、`salary_payment`、`reimbursement_payment`、`customer_refund`、`equipment_payment`，同时按各动作的真实准备权限筛选，并保留 `source`、`subject_id`、`category`、`action` 与主体类型。
- 打印恢复来源沿用写接口的完整边界：先要求 `settlement.view`，再校验非最高权限人员只能看到由同一数字 ID 和同一身份类型发起的待回执记录。单独拥有 `settlement.bill` 不代表有恢复打印权限。
- 自动化防线：`UnifiedTodoQueryTest` 覆盖 `open`／`closed` 生命周期、S05/S12 跨页去重、六类付款的逐动作授权、相同数字 ID 的后台／小程序身份隔离和最高权限兜底；`unified-todo.test.mjs` 固定六类付款到现有业务处理页的受控路由。
- 验证结果：修复前聚焦测试稳定出现 5 个业务失败；修复后 `UnifiedTodoQueryTest` 17 tests / 158 assertions 通过，前端统一待办测试 10 tests 全部通过。完整套件结果以后续任务终态记录为准。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-29 | 统一待办复核缺陷修复 | S09、S12、S13、S22 同时出现状态、动作、身份与权限漂移 | 原测试分别验证来源能产出待办，没有从权威写接口的完成状态、执行动作和身份空间反向约束投影。 |

### 2026-09-29 接手修复补充

- 报告来源：工作流要求；主工作流 Matt Pocock；本轮实际使用 `Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`。
- 已确认根因：原盘点回归夹具额外填入真实 `FinanceInventoryCounts::input()` 不会输出的 `actual_date`，掩盖了 S05 与 S12 排序日期不同导致的跨页重复；原打印权限矩阵未覆盖同一操作人只剩 `settlement.bill` 的情况。
- 自动防线：测试使用权威盘点输入构造不含 `actual_date` 的载荷，组合昨天的盘点及今天的 21 张费用单，在每页 1/20 条时核对全量身份、无重复、无漏项和摘要一致性；打印测试实际撤销 `settlement.view` 后仅授予 `settlement.bill`，断言恢复事项消失。
- 红—绿证据：盘点原实现返回 24 项、唯一身份/摘要均为 23，修复后通过；仅开单权限的原操作人原实现仍看到 1 条恢复事项，修复后为 0。专项回归合计 20 tests / 370 assertions 通过。游标版本升级为 3，使修复前可能已消费重复来源位置的游标失效。
- 尚未验证：本补充的完整套件、真机及生产数据验收不能由专项通过推定；完整结果见统一待办实施与验证报告的接手修复记录。
- 返回位置：继续三项待办缺陷修复的完整验证与交付。

### 2026-11-15 报货详情开单能力补充

日期：2026-11-15

#### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `Matt Pocock / tdd`（自动调用）
  - `Matt Pocock / code-review`（自动调用，由主执行者组织独立双轴复核）
- 说明：对当前报货详情的公开查询与开单边界补充权限回归；不把隔离库通过解释为远端发布完成。

- 已验证根因：报货详情的 `issue_sales_document` 使用 `WorkforceLogic::hasPermission`，真实签发和 `sales_options` 使用 `FinanceAccess`。当有效权限快照只保留查看权时，详情投影仍按后台 root 放行开单，随后用 `can_revise` 拦截，返回“已入账的销售单请走正式更正”，与未入账且无开单权限的事实不符。
- 防线：`CustomerReportLogic::actionStates()` 的开单能力统一使用 `FinanceAccess::has('settlement.bill')`；`CustomerReportSalesDocumentTest::test_shortage_detail_keeps_current_sales_contract_and_allows_pricing_before_delivery()` 从公开详情和签发方法验证缺货可提前开单、权限撤销后明确只读。重量差异能力通过 `sales_options.can_adjust_weight_quantity` 投影最高权限，真实提交继续执行既有重量、计件和差异原因校验。
- 已验证事实：全销售单回归先出现 10 tests / 120 assertions / 1 failure（权限原因与实际身份不符）；统一权限来源后同一命令通过 10 tests / 120 assertions。公开路由回归通过 12 tests / 157 assertions。全部数据库行为只运行于守卫确认的 `127.0.0.1:3307`、`chengxing_test_inventory`。
- 独立复核：主执行者组织的 Standards 与 Spec 双轴复核均确认 PHP 权限和契约实现没有剩余问题。
- 尚未验证：远端发布后的真实接口仍待用户更新服务后验证。
- 后续建议：新增可操作投影继续调用对应写接口的权限来源，不能仅凭同名权限键认定两个授权器等价。
- 原任务恢复位置：返回报货详情商品卡、计价输入和工票操作的联调验收。

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-11-15 | 报货详情交互修订 | 有效快照撤销开单权限后，详情返回“已入账”原因 | 旧回归覆盖实际签发授权，未验证公开详情动作与同一授权来源的一致性 |

## PIT-0081：把有限看板预览当成定向定位和完整业务入口

- 状态：已防护
- 首次发生：2026-09-29
- 最近发生：2026-09-29
- 复发次数：0
- 适用范围：统一待办任务分支、任务调度看板的深链定位
- 相关问题：无

### 触发场景与根因

任务调度看板为了首屏性能只返回有限异常预览，但统一待办深链进入看板后仅在这批预览和当前日期任务中查找目标；第 21 条及之后的任务或负库存事项会被误报为已处理。统一待办的“任务”标签同时只实现列表过滤，没有提供完整调度入口，因此待办数量为零时尤其无法进入按日期查看历史与执行现场操作。根因是把“摘要／预览”“按 ID 定位”和“业务分支入口”三个不同接口职责合并成同一个有限数组。

### 正确做法与防线

- 预览只负责首屏展示；深链未命中本地数据时，任务调用受 `task.view` 保护的详情接口，负库存按精确 `attribution_id` 调用既有列表接口。
- 任务详情对异常状态返回与看板一致的受控 `action`，定向读取后仍走原有异常处理入口。
- 统一待办摘要显式返回任务调度入口可见性；任务标签在数量为零时仍为具备 `task.view` 的账号展示“进入完整任务调度”，无权限账号不展示。
- 自动化防线：`task-focus.js` 的单元测试用 20 条预览和第 21 条目标固定回退查询；`UnifiedTodoQueryTest` 固定详情动作、负库存精确过滤和零计数下的入口权限；统一待办页面契约固定完整调度按钮与既有页面路由。
- 验证结果：后端聚焦回归 17 tests / 158 assertions 通过，前端统一待办 10 tests 全部通过；实际构建与运行时导航以后续任务终态记录为准。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-29 | 统一待办复核缺陷修复 | 第 21 条任务／负库存无法从待办深链定位，零任务时没有调度入口 | 既有测试只覆盖预览内命中和待办卡片跳转，没有制造超出预览窗口的目标，也没有区分分支过滤与完整业务入口。 |

## PIT-0082：下游工作流测试复制报货夹具后与加工分组契约漂移

- 状态：已防护
- 首次发生：2026-09-30
- 最近发生：2026-11-30
- 复发次数：4
- 适用范围：客户报货下游交付、固定线收尾等 PHPUnit 行为夹具
- 相关问题：无

### 触发场景与根因

加工分组成为报货明细必填契约后，客户车辆测试曾单独补上结构化加工分组，但固定线测试仍复制旧版平铺载荷，
没有 `processing_groups`。执行固定线完整工作流时，12 个用例中 11 个在业务断言前统一失败；该夹具随后还直接
修改最终重量字段，继续绕过正式的分组称重入口。根因是多个下游测试各自维护报货前置状态，没有共用已经随
报货契约升级的测试支持边界。

### 错误做法

在每个交付测试中手写报货明细，或直接更新 `customer_report_item.final_actual_weight` 与结算任务来伪造加工完成；
这种夹具即使短期通过，也不会随报货必填结构和正式状态推进规则同步演化。

### 正确做法与防线

- 所有单明细下游交付夹具统一通过 `CustomerReportTestSupport::fulfillmentPayload()` 生成当前报货契约，
  由该边界保证存在有效加工工序与 `processing_groups`。
- `finishSingleGroupProcessing()` 统一把加工任务推进为已回收，并调用正式
  `CustomerReportLogic::saveProcessingWeights()` 写入最终重量；禁止下游夹具直接篡改报货明细终态。
- 自动化防线：`LineVehicleWorkflowTest` 与 `CustomerVehicleDeliveryTest` 都使用上述共享边界；任一报货必填契约、
  加工任务状态或分组称重入口变化，两个真实交付工作流会在业务断言前明确失败。
- 2026-10-01 扩展：`FulfillmentWorkflowTest`、财务加工成本和 SKU 报货快照也接入共享载荷；多明细称重通过 `finishProcessingGroups()` 一次提交完整分组实重。新流程断言不再依赖记账工票、最终工序回录或固定初始化工序。仍支持的历史纸票与记账接口，改由显式旧数据夹具独立覆盖；不让新报货绕过生产分组校验。跨 SKU 库存并发夹具同时保持余额与预留事实一致。
- 2026-10-01 复审补强：保留新分组同步测试，独立恢复旧 `resolveException()` 的有效工序、采购拒绝与稳定源键回归；历史减量纸票同时通过 `convert()` 和 `bill()` 验证精确纸票门禁。禁止用更早的无关拒绝原因替代原防线。组合回归 79 tests / 1,398 assertions、两项历史防线 2 tests / 34 assertions 通过，最终双轴复审无未关闭发现；完整套件结果见最终验收报告。
- 2026-11-30 本版改期回归采用零工序报货。旧共享载荷仍以 `unit_id=0` 和单位名称创建测试品，改期测试在提交报货时提前失败。改期夹具按当前契约建立本店有效的商品单位、SKU 基础单位和绑定，验收从报货提交开始，继续核对改期结果、已交付快照和审计记录。原失败用例修复后单独通过 1 个测试、18 条断言。
- 验证结果：修复前固定线工作流稳定出现 11/12 个用例因缺少加工分组而失败；接入共享边界后
  `LineVehicleWorkflowTest` 12 tests / 328 assertions、`CustomerVehicleDeliveryTest` 8 tests / 121 assertions 均通过，
  Standards 复核确认防线闭环后状态改为“已防护”。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-09-30 | 客户车辆交付 | 新报货契约要求加工分组后，车辆交付夹具需要单独补齐结构 | 当时只修复当前夹具，没有把正式报货和称重路径收敛为共享边界。 |
| 2026-09-30 | 旧固定线车退役 | 完整固定线回归 12 个用例中 11 个因缺少加工分组失败 | 固定线夹具复制旧载荷并直接伪造最终重量，未使用已有的共享报货载荷。 |
| 2026-10-01 | 接手修复后的完整 PHPUnit | 大量旧履约用例缺少分组，后续仍依赖已取消的新单记账工票和工序回录 | 上轮只修复车辆与旧线车用例，没有执行完整套件发现其他复制夹具；当前新流程与历史兼容测试原先混在一起。 |
| 2026-11-30 | 水产生鲜小微商户首版 | 改期用例在提交报货时提示「商品单位配置缺失」 | 原共享夹具负责工序和需求结构，商品只带文本单位，缺有效基础单位和 SKU 绑定。 |
| 2026-11-30 | 报货工作区交付回归 | 取消工序后，两项已交事实测试仍从空任务列表取交付 ID，另一项取消不存在的任务后期望交付失败。 | 工作区已按报货 ID 交付，三项测试仍依赖任务。现用同一交付事务建立已交事实，用未核库存触发真实拒绝，同时核对数量、库存、销售单及交付事件。隔离库复测 3 项、36 条断言通过。 |

## PIT-0083：测试夹具清理不完整导致重复运行污染

日期：2026-10-01

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / implement`（自动调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `Matt Pocock / tdd`（由踩坑防护流程调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / code-review`（自动调用）
- 说明：跨客户车辆列表新增租户隔离行为测试后，连续第二轮执行暴露其他租户夹具未清理；本条记录红—绿复现、自动清理防线和双轴审查结果。

- 状态：已防护
- 首次发生：2026-10-01
- 最近发生：2026-10-16
- 复发次数：3
- 适用范围：使用固定其他租户 ID 或员工手机号/账号写入数据库、并依赖 `CustomerReportTestSupport::cleanCustomerReportData()` 的 PHPUnit 行为测试
- 相关问题：PIT-0031、PIT-0082

### 触发场景

`CustomerDeliveryVehicleTest` 新增跨客户汇总与租户隔离用例后，第一次执行为绿色；同一测试文件立即再次执行时，
其他租户的车辆由 1 条累积为 2 条，稳定触发 `Failed asserting that 2 is identical to 1`。

### 根因

共享清理器只清理默认测试租户；新用例把请求上下文切换到 `OTHER_TENANT_ID` 并写入客户与车辆，却没有为该固定
跨租户夹具建立前后对称的清理边界。PHPUnit 的 `tearDown()` 虽执行成功，但调用的清理器无法覆盖这批数据。

### 错误做法

在租户隔离用例中写入固定其他租户数据，却假设默认租户清理器会自动覆盖；或只跑一次测试，把首次绿色当成稳定证据。

### 正确做法

跨租户用例必须为自己创建的固定标识数据提供幂等的前置清理与 `tearDown()` 清理，并在验收时连续执行同一数据库
测试至少两轮，确认第二轮不会继承第一轮状态。

### 防线

- 自动化防线：`CustomerDeliveryVehicleTest::cleanCrossTenantVehicleFixtures()` 在 `setUp()` 和 `tearDown()` 中按固定租户、
  车牌和客户名清理本类创建的跨租户数据；前置清理还能恢复被中断或旧版本测试留下的残留。
- 验证结果：连续两轮执行 `php vendor/bin/phpunit tests/unit/CustomerDeliveryVehicleTest.php --colors=never`，均为
  7 个测试、45 个断言；规格符合性与仓库规范双轴审查均无发现项。
- 架构防线：不扩大共享清理器到整个其他租户，避免误删相邻测试数据；由拥有夹具标识的测试类负责精确回收。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-01 | 跨客户车辆汇总页面追加需求 | 同一数据库测试文件第一次绿色、第二次出现其他租户记录累积 | 原测试只验证单轮租户隔离，默认清理器仅覆盖主测试租户，没有连续重复运行守卫。 |
| 2026-10-01 | 客户送货功能接手修复 | 三项财务行为测试重复报员工手机号或绑定账号已存在 | 共享清理器删除了员工权限和工序绑定，却漏掉员工主表，固定手机号在不同用例间碰撞。 |
| 2026-10-12 | 财务首次记账、采购来源与统一待办完整回归 | 独立引导测试曾通过，414 项串行组合回归中两个零起步用例被旧采购事实阻断 | 同用 `882101` 测试租户；共享清理器和引导类的财务表清理未覆盖旧 `purchase_arrival`、`purchase_arrival_detail`、`goods_batch`。生产空白检查正确发现残留，不能为测试放宽该检查。 |

2026-10-01 自动防护补充：共享清理器按主测试租户清理 `employee` 主记录，保持其他租户不变。三项原失败的财务用例修复前为 3 failures，修复后为 3 tests / 144 assertions。执行诊断、踩坑防护和 TDD 后返回客户送货接口联调；完整套件及双轴审查结果以本次最终验收报告为准。

2026-10-12 自动防护补充：沿用 `Matt Pocock / implement`，本次实际使用 `Matt Pocock / diagnosing-bugs` 和 `用户级自定义 / prevent-repeat-pitfalls`，恢复位置为最终串行财务回归。只读诊断 `.scratch/finance-guide-fixture-counts.php` 经 `tests/bootstrap.php` 强制限定 `beimi_test_*`、`127.0.0.1:3307` 后，观察到测试租户 `882101` 的 `purchase_arrival=3`、`purchase_arrival_detail=7`、`goods_batch=3`，`zeroConflicts` 明确指向旧到货头表。`FinanceOpeningGuideWorkflowTest::clean()` 在前置及 `tearDown()` 中按实际存在表和两个固定测试租户补充清理这三张旧采购表；没有改动真实空白门店规则，也没有删除真实门店数据。原两个空白行为用例继续作为防线；主任务随后串行完成稳定引导重跑及完整 419 tests / 13,986 assertions 的绿色终态，本条已恢复已防护状态。完整套件中的 `S22 missing table` 输出来自专门注入的容错场景，不是失败；不得将其误写成真实数据库故障。原有其他历史验证证据继续保留。

### 2026-10-16 基线失败修复

#### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / diagnosing-bugs`（自动调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）、`Matt Pocock / tdd`（由踩坑防护流程调用）、`Matt Pocock / code-review`（由踩坑防护流程调用）。
- 说明：用户要求修复既有 6 项后端失败；本段只记录此次补强，保留上方历次事实。

已验证的根因：`WarehouseGoodsBalanceServiceTest` 只清理余额表，留下其他测试租户的商品 `stock=8`，使后续测试意外获得旧业务准入。4 项跨租户用例及 2 项零库存包装用例本身又没有显式准备已有经营状态，在干净数据上先被记账准入拒绝，尚未到达原断言的目标。

自动化防线：6 项用例显式调用 `prepareLegacyOperatingStore()`，通过独立历史客户欠款建立既有经营场景；共享清理器只按两个测试租户及专用客户标识回收该夹具。仓库测试在前后按其他测试租户及 `WH-TENANT-B-%` 商品标识、专用仓库名清理商品、SKU、余额和仓库，并在原租户隔离用例中断言商品、SKU、仓库全部清除。未放宽生产准入、租户隔离或包装精度规则。

已验证的事实：原 6 项稳定失败；补齐门店状态后 6 项通过，同时新清理断言在修复前失败（商品仍有 1 条）。补齐清理后，包含数量、仓库、旧业务准入和原跨租户断言的定向回归为 42 项、337 个断言通过。Standards 与 Spec 两轴只读审查均无发现。验证仅使用 bootstrap 守卫限定的 `127.0.0.1:3307`、`chengxing_test_*` 隔离数据库。

最终验证：后端全量 915 项、18,933 个断言全部通过；随后同一隔离库倒序执行上述 42 项，仍为 337 个断言全部通过。红测、清理红测、定向、全量和倒序日志分别保存在 `.scratch/existing-failures-20261016/` 的 `backend-red.log`、`backend-fixture-green-cleanup-red.log`、`backend-targeted-green.log`、`backend-all.log`、`backend-reverse.log`。已有索引增量同步 5 个修改文件后，新夹具方法可检索。

尚未验证的事项：本次没有部署、真机验收或真实接口完整链路写入。后续新增跨租户夹具仍需精确前后清理，并显式声明所测门店的记账状态。

## PIT-0084：关联列表在聚合外去重导致分页总数按绑定重复计算

日期：2026-10-01

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock / 用户级自定义
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / tdd`（由踩坑防护流程调用）
  - `Matt Pocock / code-review`（由踩坑防护流程调用）
- 说明：客户车辆真实接口验收时，列表两辆车却显示总数三辆；记录 SQL 聚合层的根因及公开查询入口回归。

- 状态：已防护
- 首次发生：2026-10-01
- 最近发生：2026-10-01
- 复发次数：0
- 适用范围：车辆主档关联多条客户绑定后的分页总数
- 相关问题：PIT-0075（同为 ORM 查询选项语义，但字段覆盖与聚合去重是不同根因）

### 触发场景与根因

两辆车共绑定三个客户关系时，列表查询按 `vehicle.id` 分组返回两行，而总数查询使用 `distinct(true)->count('vehicle.id')`。本仓库 ThinkORM 的 `PDOConnection::aggregate()` 仅在 `count` 参数以 `DISTINCT ` 开头时把去重放进聚合；原写法生成 `SELECT DISTINCT COUNT(vehicle.id)`，对单行计数结果去重，不能排除关联产生的重复车辆。截图显示“共 3 辆”但只有两行，新增真实数据库测试稳定复现实际 3、预期 2。

### 错误做法与正确做法

不能用查询结果集的 `distinct(true)` 推断聚合内部已去重。主档列表的总数应与列表实体保持一致，在原筛选条件上执行 `count('DISTINCT vehicle.id')`；不把所有绑定取回 PHP 后计数，也不在前端用当前页长度替换总数。

### 防线与验证

- 自动化防线：`CustomerDeliveryVehicleTest::test_shared_vehicle_pagination_counts_vehicles_instead_of_customer_bindings` 创建两辆主档、三条绑定，验证分页第 1/2/3 页、同牌搜索、启用筛选、无结果，以及共享车辆绑定人数。
- 红测：`.local/repair-vehicle-count-red.log`，1 test / 4 assertions / 1 failure，实际 3 而预期 2。
- 绿测：`.local/repair-vehicle-count-green.log`，客户车辆整组 10 tests / 82 assertions，通过。
- 页面防线：本地真实接口脚本同时断言服务返回总数和页面标题“共 2 辆”，最终截图与 `real-api-acceptance.json` 保存在根目录验收证据中。
- 架构边界：修复只改变总数聚合，沿用原租户隔离、筛选、分组和分页查询。
- 尚未验证：物理真机。完整套件和双轴复审结果以最终验收报告为准。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-01 | 客户车辆功能接手修复 | 两份主档、三条绑定显示总数三辆 | 既有分页测试每个车牌只对应一个客户；共享绑定用例未断言车辆列表总数，界面脚本也只检查行数。 |

## PIT-0085：日期夹具把本月固定日误当作过去日期

日期：2026-10-01

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock / 用户级自定义
- 实际使用的 Skill：
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / tdd`（由踩坑防护流程调用）
  - `Matt Pocock / code-review`（自动调用）
- 说明：完整回归在月初复现日期相关失败，保留真实日期规则，仅修复测试场景的时间安排。

- 状态：已防护
- 首次发生：2026-10-01
- 最近发生：2026-10-01
- 复发次数：0
- 适用范围：财务跨日对账、到账日期更正与逾期待办测试
- 相关问题：无

### 根因与防线

测试以 `date('Y-m-02')` 代表已发生的第二天业务，以 `date('Y-m-01')` 代表已逾期日期；每月 1 日运行时，前者是未来，后者是今天。正式业务正确拒绝未来业务且不把当天到期认定逾期，导致两个对账案例与四个逾期案例失败。

六个场景改为上月第 1/2 日，启用日一同前移，保留原始跨日差异、历史快照、更正后余额及逾期生命周期断言。包含今天退回款的完整对账显式覆盖上月到今天，避免默认本月窗口遗漏已更正的到账。

2026-10-01 实际月初验证：这六项与加工成本夹具回归合计 7 tests / 221 assertions 通过，见 `.local/repair-finance-calendar.log`。不修改生产时钟，不跳过月初测试，不放宽未来日期或逾期判断。双轴复审与完整套件最终结果见根目录最终验收报告。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-01 | 客户车辆接手修复后的全量回归 | 月初跨日对账和逾期待办失败 | 用本月固定日表示过去，没有保证这些日期在运行日之前。 |

## PIT-0086：租户清理按 tenant_id 扫描时遗漏间接关联

日期：2026-10-03

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock / 用户级自定义
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（均自动调用）
- 说明：把注销验收的已确认根因转为正式行为回归，修复后返回注销验收。

- 状态：已防护
- 首次发生、最近发生：2026-10-03
- 复发次数：0
- 适用范围：共享表租户永久注销
- 相关问题：无

### 触发场景与根因

租户角色表有 `tenant_id`，角色菜单表仅含 `role_id/menu_id`。仅扫描 `tenant_id` 会删掉角色但留下菜单关系，残留校验使用同一不完整范围也会误报成功。

### 正确做法与防线

先在事务内锁定并保存目标角色 ID，清理角色菜单和角色管理员绑定，再删除主表，提交前用保存的角色 ID 验证无残留。禁止删除全部角色菜单或以角色主表已消失推断关系已清空。

`TenantClosureWorkflowTest::test_closure_removes_role_menu_links_and_preserves_other_tenants` 使用真实表结构，通过公开注销服务验证目标关系归零且另一租户关系保留。红测为实际残留 1 行、预期 0；绿测 1 test / 5 assertions。删除、统计和版本校验中的 `tenant_id` 表范围统一由 `deletableTenantTables()` 提供。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-03 | 注销验收修复 | 旧测试只检查源码包含删除函数，没有验证真实间接关联。 |

## PIT-0087：使用可变当前租户定位已受理的幂等请求

日期：2026-10-03

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock / 用户级自定义
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（均自动调用）
- 说明：保留请求重放的身份边界及真实认证入口回归。

- 状态：已防护
- 首次发生、最近发生：2026-10-03
- 复发次数：0
- 适用范围：注销首次提交与成功响应丢失后的重放
- 相关问题：无

### 触发场景与根因

首次注销会迁移当前租户。响应丢失后，旧请求却按新当前租户寻找凭据；最后一个租户注销后还会被强制成员路由拒绝。仅固定旧租户 ID 直接重复调用服务的测试不能覆盖真实入口。

### 正确做法与防线

已受理请求按签名目标、已登录发起人和原幂等键恢复；首次提交仍要求当前目标一致、有效老板身份、准确店名和未过期预览。认证路由允许无当前店铺的已登录用户进入服务，不允许匿名调用。不同用户、篡改签名或不同幂等键均不能取回结果。

`TenantClosureWorkflowTest` 覆盖最后一个店铺及其他店铺替代、首次切店拒绝、老板降权拒绝、不同用户/键/签名拒绝。`test_authenticated_route_replays_after_last_store_closes_and_rejects_anonymous` 加载真实路由配置，执行登录中间件和控制器；红测第二次返回登录超时，绿测返回同一凭据。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-03 | 注销验收修复 | 服务层重放测试固定旧租户，没有模拟当前身份迁移和认证路由。 |

## PIT-0088：把计数和最大时间当作完整业务内容版本

日期：2026-10-03

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock / 用户级自定义
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / code-review`（均自动调用）
- 说明：记录旧预览校验缺口及修复时发现的小数编码边界。

- 状态：已防护
- 首次发生、最近发生：2026-10-03
- 复发次数：0
- 适用范围：注销数据预览内容摘要
- 相关问题：无

### 触发场景与根因

原地更新可能不改变行数、最大 ID、最大时间，导致旧预览继续有效。仅断言源码存在 `MAX(update_time)` 不能证明内容变化可被检测。修复时直接 `HEX(decimal)` 又会先按整数转换，10.01 和 10.02 产生相同结果。

### 正确做法与防线

待删除记录按全部列生成内容摘要；先 `CAST(column AS BINARY)` 再 `HEX()`，用 JSON 保留列边界及 NULL，与空字符串区分，按每行摘要排序后流式累积最终哈希。个人身份等保留表不纳入业务删除版本。摘要不保存业务明文。

`TenantClosureWorkflowTest::test_report_edit_with_unchanged_timestamp_invalidates_preview` 覆盖真实报货表备注/版本改变，以及数量 `10.01 → 10.02` 而更新时间不变。两场景均先复现旧预览误受理，再验证拒绝、租户保持启用、无凭据及修改后业务仍保留。大租户全量摘要的性能与并发写入仍需专项验证，不把该回归扩张为并发安全证明。

### 发生记录

| 日期 | 任务 | 原防线为何未阻止 |
|---|---|---|
| 2026-10-03 | 注销验收修复 | 静态 MAX 契约没有内容碰撞案例；首次内容编码未考虑 DECIMAL 的 HEX 语义，复审和小数红测捕获。 |

## PIT-0107：前置核对失败后仍启动依赖执行

日期：2026-10-25

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`（自动防护流程）。
- 说明：本条记录工具编排问题，不归因于业务API。

- 状态：复发（防护中，尚无约束任意工具编排的自动化接缝）
- 首次发生：2026-10-25
- 最近发生：2026-10-27
- 复发次数：1
- 适用范围：来源冻结核对与真实隔离联合执行的依赖顺序
- 相关问题：未找到相同控制流根因；与客户端wire别名断言分别记录。

### 触发、根因与正确做法

渲染来源使用file，运行来源使用path；临时核对器读取错误字段抛KeyError并退出1。后续工具编排仍继续await执行命令，忽略前一返回的exit_code。顺序await并不构成前置成功门禁。advance首尝试真实执行8次，1/15通过，不能改写成未执行或倒填后补核对为执行前证据。

正确方式是前置独立调用、非零立即退出编排，确认通过后另发执行调用；显式接受受支持的file/path字段，其他schema失败关闭。保留首轮结果、退出码和新时点清理。

### 防线与边界

- 本轮已使用显式exit_code检查和独立调用；修正后88／10／24／46项来源匹配。本次08:51:10Z新清理证明scope／session0、锁释放、原64行不变。
- 证据位于`.local/advance-source-binding-20261025`：attempt-01结果／退出码／cleanup、joint-sources-before.json；后者明示为首次执行后核对。真实KeyError、调用控制流和已执行结果直接支持根因，不再额外跑真实HTTP制造复现。
- 仓库测试没有正确接缝约束代理任意工具编排；未用浅层单测声称自动防护，因此保持防护中。受控runner原子绑定核对与执行可作为后续建议，不在本次扩大driver/前端范围。
- 原任务恢复位置：PHP与driver已停写。原作者修订并重新冻结后，第二次正式派发 `takeover-20261025-advance-joint-http-02` 已先独立完成来源及安全前置exit0，再单独执行真实联合；15项／67次请求／exit0，新的范围／会话／锁及进程清理均通过。首次失败证据继续保留。本条仍为防护中，不把本轮正确编排当作仓库自动门禁已建立。
- 2026-10-27复发：新lease的冻结核对把同时属于runtime与related来源的测试夹具误当作禁止变化项，命令exit1；同一工具编排仍发起隐藏PHP启动。独立目录尚未建立，夹具在写基线时失败，未发布ready；最终结果文件也未能写入。随后独立核对进程0、scope／session0、锁释放、原64行与同实例配置保持，完整peer前后hash未保存，不宣称该项已验证。第二次启动改为独立调用，PowerShell设置`ErrorActionPreference=Stop`，先检查独立目录、精确冻结SHA和12+18实际来源再启动。上述修正已实际执行，但没有把人工正确编排当成自动防线；受控runner仍是后续建议，本服务保留期间不扩写运行源码。
- 本次证据：`.local/final-runtime-backend-20261026/service-attempt-02-start-01-failure-observation.json`、`service-attempt-02-start-01-processes-after.json`、`service-attempt-02-start-01-scope-after.json`、`service-attempt-02-start-02-launch.json`及两轮stdout／stderr。恢复原任务位置：attempt-02已prepared，继续按精确就绪条件等待，不重跑业务HTTP。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-25 | takeover-20261025-advance-joint-http-01 | 来源前置失败仍启动 | 数据库范围／协议guard生效，但来源校验在外部，非零退出码未门控后继调用 |
| 2026-10-27 | takeover-20261027-native-lease-02 | 冻结核对失败后启动，缺少目录导致夹具退出 | 原防线仍是外部编排纪律，顺序await未检查非零；已独立清理并在重试命令内增加强制前置检查，自动runner未建立 |


## PIT-0108：来源身份宽松整数转换把损坏快照判为可信

日期：2026-10-25

### 报告来源

- 生成原因：自动防护工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / implement`、`Matt Pocock / tdd`、`Matt Pocock / code-review`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / diagnosing-bugs`。
- 说明：在供应商退款必要PHP实现中，以真实HTTP红绿证据确认相邻来源投影的类型误判并加固共用校验。

- 状态：已防护
- 首次发生／最近发生：2026-10-25
- 复发次数：0
- 适用范围：FinanceOpeningService的advance／supplier_refund来源投影及门店稿基线
- 相关问题：PIT-0105的来源文字替代真实ID发生在业务关联门槛；本条是已选择真实来源后的数值类型强转，根因不同。

### 触发、根因与正确做法

真实来源存在时，将冻结source_snapshot.subject_id或id改成“原IDjunk”，新鲜读取仍被判为linked。原比较先执行(int)，尾随字符被丢弃，损坏值与当前记录意外相等；既有测试只覆盖租户矛盾，未覆盖类型损坏。

共用sourceBindingId先检查正整数或规范十进制字符串及JavaScript安全整数上限，再比较租户、明细、类别、主体和人工reference。任何缺失或矛盾为nullunknown，不以宽松强转制造可信关系；数据库规范数字字符串可读取，但输出ID始终为number。

### 自动防线及验证

- tests/unit/PreparationHttpWorkflowTest.php的test_source_binding_confirmed_projection_and_fault_injected_identity_guards，按advance／supplier_refund参数化，真实确认生成来源，再注入tenant/category/subject/reference缺失或矛盾、ID尾随字符等损坏。
- 门店稿base_item过时false和损坏来源也必须经新鲜GET派生为true或null，原form、base_version、reviews和confirmed_snapshot保持。
- .local/supplier-refund-source-binding-20261025/backend-red.log记录原advance读取将损坏快照误报linked的失败；backend-green.log为5例／629断言通过，backend-http-regression.log为36例／2300断言通过，后者已包含专项，不相加。
- 独立Standards／Spec只读复核无剩余确定问题；复核人员没有代跑测试。Codegraph最终同步证据随本阶段机器交接保存。
- 原任务恢复位置：完成本阶段必要PHP交接并停写，等待前端冻结及协调正式联合派发，不执行变化中的前端客户端。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-25 | takeover-20261025-supplier-refund-source-binding-php-01 | 冻结ID尾随字符仍返回linked | 关系匹配前先强转整数，既有用例缺少类型损坏边界 |


## PIT-0109：代理只扫描压缩前文本时漏掉响应凭据

- 状态：已防护
- 首次发生：2026-10-26
- 最近发生：2026-10-26
- 复发次数：0
- 适用范围：最终原生验收的本机隔离HTTP代理与同类响应凭据过滤
- 相关问题：无

### 触发场景

上游把含会话凭据的JSON编码为gzip响应。代理若只在收到的字节中搜索明文凭据，就会把压缩内容当作无秘密的业务响应透传。此次由新增代理的本地fake-upstream反例确认，未发生真实业务凭据泄露。

### 根因

过滤层把传输编码后的字节视为明文语义。JSON转义与Content-Encoding都会改变待匹配表示，仅字节匹配不是完整的出口防线。gzip专项红测21项中2项失败（子项及父项计数）锁定该路径，不需要扩大生产调查。

### 错误做法

未验证Content-Encoding就透传响应；或只扫描原始UTF-8字节而不识别JSON转义后的值。

### 正确做法

固定上游Accept-Encoding为identity，并拒绝任何非identity Content-Encoding，返回固定错误并关闭本轮代理；对可接受JSON同时检查原字节、解析后的语义值及响应头。实际会话凭据始终只留后端stdin/内存，前端只获得独立短期代理能力。

### 防线

- 自动化防线：`tests/bridge/preparation-native-runtime-broker.test.mjs` 的压缩、转义及响应头泄漏反例；`tests/fixtures/preparation_native_runtime_broker.mjs` 的编码门槛、凭据出口过滤及停止逻辑。
- 验证证据：`.local/final-runtime-backend-20261026/broker-compressed-response-red.log`、`broker-security-final-green-04.log`与对应exit；最终21/21通过。只使用内存合成凭据和本地fake-upstream，不访问数据库。
- 架构防线：仅本机合成scope、固定方法/路径与lease；真实数据库会话不交付模拟器。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-26 | takeover-20261026-final-runtime-backend-01 | 新增测试代理gzip响应反例红后修复 | 首轮只做明文/JSON语义扫描，未约束传输编码；已加入编码门槛及自动化反例 |


## PIT-0110：新增隔离会话入口遗漏原桥接的禁日志边界

- 状态：已防护
- 首次发生：2026-10-26
- 最近发生：2026-10-26
- 复发次数：0
- 适用范围：最终原生隔离后端的父CLI、PHP请求router及Db查询缓存
- 相关问题：PIT-0109（同为代理隐私，根因不同）

### 触发场景

复用原合成会话fixture新建长期服务CLI，却遗漏原bridge在创建会话前关闭日志的步骤。前两轮启停自检的两个专属父进程SQL日志各记录4个合成会话值。数据库会话已清除，已只对这两个确属本轮PID的日志去敏8个值；未接触真实窗口凭据，未发布正式服务。

### 根因

把去敏误认为HTTP router和stdout的局部职责，未覆盖创建会话的父进程SQL日志；默认文件缓存及DbManager已保留的旧文件driver还会绕过只替换全局cache的处理。

### 错误做法

在生成token之后才关日志；只给子请求换内存cache；认为正常退出或scope/session清零就证明凭据没有落盘。

### 正确做法

父CLI在造会话前、router在鉴权前统一调用PreparationNativeRuntimePrivacy::install：关闭日志、禁SQL记录、所有cache store使用内存，并重新绑定DbManager和已有mysql连接的查询缓存。最早记录父子runtime目录；启动ready前及独立finally中用进程内会话值检查本轮目录，异常也执行，检测失败则不发布ready。检查结果只输出布尔/计数，不输出凭据。

### 防线

- 自动化：`tests/bridge/PreparationNativeRuntimeSafetyTest.php` 覆盖全局及Db内部cache绑定、无鉴权意义canary文件反例、异常停机不可记成功；当前6例/55断言通过。
- 架构：`tests/support/PreparationNativeRuntimePrivacy.php` 父子共享安装；Supervisor在ready前检查，fixture在停PHP之后独立finally检查后再clean/放锁。
- 真实验证：`.local/final-runtime-backend-20261026/repaired-runtime-safety-gate.json`，attempt04完整启停exit0、启动/停机凭据文件检查0、独立scope/session0、锁释放、进程结束、64行及peer全字段恢复；前后source一致。早期缺陷和去敏事实保留在`parent-sql-logging-incident.json`，不改写为从未落盘。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-26 | takeover-20261026-final-runtime-backend-01 | 新父CLI两次合成会话自检SQL日志落盘 | 只复用SQLfixture，未继承原bridge父进程Log.close；已统一父子隐私边界、Db缓存与进程内落盘断言 |

## PIT-0111：就绪文件结果路径另行相对解析导致证据漂移

- 状态：已防护（统一入口与回归已验证，后续服务尚未运行）
- 首次发生：2026-10-27
- 最近发生：2026-10-27
- 复发次数：0
- 适用范围：原生隔离服务的公开就绪文件观察和结果记录
- 相关问题：无

### 触发场景

watcher在项目族根目录使用前端相对路径；结束记录在PHP目录重新计算`Path('../ChengXing-uniapp/...').resolve()`。本机对这个不存在的文件返回了包含`ChengXing-PHP/ChengXing`的错误路径，使结果字段与原派发不一致。

### 根因

同一观察对象没有复用批准的绝对路径，记录阶段依赖另一cwd和一次新的物理路径解析。本机可重复复现`resolve/realpath`与正确`abspath`不一致；底层Windows／沙箱原因尚未验证，不作进一步归因。旧watch行没有记录cwd和实际路径，不能单靠这些行还原每次绝对路径。

### 错误做法

将错误路径的不存在解释为批准目标不存在；重新生成或覆盖旧结果掩盖差异；在错误目录补文件；用当前不存在证明历史持续不存在。

### 正确做法

检查和结果记录共用同一个批准绝对路径，拒绝相对路径、父级跳转和其他绝对目标；每次公开观察记录该路径、cwd、时间和存在性。保留原结果与日志，用独立更正审计界定历史证据的有效范围。路径支撑不读取ready内容或凭据，也不执行arm。

### 防线

- 自动化：`tests/bridge/test_preparation_native_consumer_evidence.py`通过实际CLI子进程覆盖根目录、PHP、前端和测试目录，及错误／相对目标的拒绝。
- 统一入口：`tests/support/preparation_native_consumer_evidence.py`。后续watcher须调用该入口并保留其观察行，不再另行计算结果路径；本轮没有启动新watcher或服务。
- 红绿：`.local/final-runtime-backend-20261026/consumer-path-02-red.log`为原表达式4个cwd失败；`consumer-path-04-green.log`为2例、8个子场景通过。
- 独立Standards／Spec只读复核均无确定发现；未代跑。Codegraph已实际增量索引两个Python文件，1371文件、pending added／modified／removed均0。
- 原任务恢复位置：保留已关闭lease状态，完成路径更正审计后，等待协调后续持久化派发；不重跑业务HTTP或数据库探针。

### 发生记录

| 日期 | 任务或 Issue | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-27 | takeover-20261027-native-expired-lease-review-01 | 到期结果的路径字段与批准目标不一致 | watcher与结束记录分别计算路径，日志只存存在性而没有路径／cwd |

## PIT-0112：状态替换冲突触发静默退出，失败队列又阻断终态

日期：2026-10-27

### 报告来源

- 生成原因：已确认可复发缺陷的自动防护流程。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / diagnosing-bugs`、`Matt Pocock / tdd`、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：此条记录无数据库反例确认的缺陷，不把它写成03轮历史早退的唯一原因。

- 状态：已防护（针对已复现缺陷；03历史触发仍未唯一证实）
- 首次发生：2026-10-27
- 最近发生：2026-10-27
- 复发次数：0
- 适用范围：原生验收测试代理的原子心跳、终态证据及父进程验收
- 相关问题：PIT-0107为前置失败后仍启动，本条为运行期写入队列与退出验收缺口，根因不同。

### 触发场景

在隔离测试目录中，以Windows只读句柄短暂打开`state.json`且不共享删除。两次最小反例均得到rename `EPERM`：45分钟期限尚余44分钟以上、已claim的代理关闭，而正式文件仍为armed。测试只用本机假上游和惰性标记，不连接数据库。

### 根因

原子替换没有有界处理暂态共享错误；`stateWrites.then(...)`拒绝后未恢复，后续终态任务被跳过。`loadControl`把控制读取／验证和状态写入异常统一转成无原因close，close又吞终态持久化失败。父监督器只看已发布加exit0，无法辨认预期停止与异常退出。

03轮遗留的正式文件accepted43、较新`.tmp` accepted44与此机制相容；当时没有错误码或stopReason，因此03轮实际触发原因仍未唯一证实。

### 错误做法

以exit0或旧心跳证明服务成功；重用已拒绝的写入Promise链；失败后不留终态；为避免异常关闭而放宽授权、EOF安全退出或45分钟期限。

### 正确做法与防线

- 原子rename仅对`EPERM/EACCES/EBUSY`最多8次、间隔20ms重试；期限在异步等待前后继续检查，持续失败仍关闸。
- 后续终态写入恢复队列，并独立写`terminal.json`，记录固定stopReason、阶段／时间、脱敏I/O码和方法计数；等待已接入处理完成后才取最终计数，不写URL、正文、鉴权头或异常原文。
- 父监督器必须核对本lease／pid／期限、完整终态与实际停止条件，缺失或异常终态不能因exit0通过；记录父关闭stdin时间及此前子进程是否已结束。
- 自动化：`tests/bridge/preparation-native-runtime-broker.test.mjs`的Windows短／持续读锁、期限穿越、现有实际出口和方法计数；`tests/bridge/PreparationNativeRuntimeTerminalTest.php`的预期终态与真实PHP→Node管道；无DB探针为`tests/fixtures/preparation_native_lifecycle_probe.mjs`。
- 红绿证据位于`.local/final-runtime-backend-20261026/native-early-exit-03`，保留两次最小红测、暂态绿色、持续失败终态红绿及父终态红绿。旧03原始文件不覆盖。
- 双轴复核补强：到期按关闭触发时刻判断；异步状态写返回后及最终转发入口重新检查关闭状态，真实竞态反例由停机后1次GET降为0次；测试失败先释放读者主动关闭，不等待45分钟。相关问题与复现均在本轮交接分项记录，不用它们推定03唯一原因。
- 最终无DB验证：Node 40/40、父终态／真实PHP→Node管道4例／53断言、既有退出／强停单例14断言通过。双轴确定发现均已关闭；Codegraph实际增量同步后1373文件，pending added／modified／removed均0。真实长期保活及新窗口业务验收没有由这些测试替代。
- 原任务恢复位置：完成早退诊断交接和复核后停写；不启动第四真实lease，后续由协调明确派发。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-27 | takeover-20261027-native-early-exit-03 | 无DB共享读句柄反例导致未到期代理关闭且磁盘仍armed | 原测试未覆盖Windows读者与原子rename冲突，队列拒绝后跳过终态，父只验exit0 |

## PIT-0113：当前来源清单未进入仍绑定历史冻结的测试驱动

日期：2026-11-01

### 报告来源

- 生成原因：已确认可复发缺陷的自动防护流程。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / diagnosing-bugs`、`用户级自定义 / prevent-repeat-pitfalls`、`Matt Pocock / tdd`、`Matt Pocock / code-review`（自动调用）。
- 说明：初次修复 P04 供应商待退款，随后扩展 P05 工资待发、P06 员工垫付和 P07 费用待付款；本次 P08 分月费用同类阻塞继续扩展已授权测试来源准入及无数据库回归，不修改产品业务逻辑。完成后返回当前页正式 HTTP 验收。

- 状态：已防护（P04/P05/P06/P07/P08 公开接缝红绿、无数据库边界回归及双轴复核通过）。
- 首次发生：2026-10-31
- 最近发生：2026-11-01
- 复发次数：4
- 适用范围：`tests/fixtures/preparation_http_bridge.php` 的 `supplier_refund`、`salary`、`reimbursement`、`expense_payable`、`deferred` 当前来源准入。
- 相关问题：PIT-0107 是前置失败后仍启动执行；本项为已选当前清单未被外层固定来源门消费，根因不同。

### 触发场景

前端已经增加当前来源清单校验，调用方提供完整新清单和文件 SHA，外层 PHP 仍只校验 20261025 的供应商冻结交接。公开 `--target=supplier_refund --preflight` 稳定返回 `supplier-refund-frozen-sources=false`。历史交接本身 SHA 正确，其中 15 条来源已随已授权开发变化；不能覆写历史证据或删除来源门来换取执行。

### 根因

来源准入分属两层：前端客户端消费 `CHENGXING_PREPARATION_HTTP_SOURCE_MANIFEST/SHA256`，PHP 的固定目标分支没有读取这对选择，继续把历史来源当作唯一当前来源。此前 advance 不属于该旧固定目标分支，其通过不能外推为供应商退款已支持当前清单。

### 错误做法

把前一页命令只替换 target 后视为可用；覆写旧交接、只改摘要或跳过外层来源门；当前选择无效时退回历史门；以零请求来源准入代替真实 HTTP 业务验收。

### 正确做法

仅已授权的 P04/P05/P06/P07/P08 在显式 current 选择存在时调用固定的 `current-http-freeze.mjs`，复用其 generation、对应固定 18/22/30/32 项及顺序、规范路径和全部 135 条实际来源 SHA 检查。缺少选择任一半或任何检查失败都关闭准入，不回退。未选择 current 时仍执行历史门；P08 的原交接、契约、来源清单及客户端 pin 均保留，旧客户端漂移仍拒绝执行。P08 六条外部组件工具链按固定历史 manifest 的 SHA、精确绝对路径及文件 SHA 独立核验，不加入项目模块来源。记录选中的文件 SHA 与完整来源指纹，并在实际执行结束后继续核对来源未变。

### 防线

- 自动化：`tests/bridge/PreparationCurrentHttpSourceTest.php` 经真实 PHP CLI 子进程对 P04/P05/P06/P07/P08 分别验证有效当前清单、缺项、错 SHA、来源漂移、重复或越界路径、错目标、缺 ID 或乱序、非本页依赖漂移均按契约准入或拒绝；并核对五页旧无选择路径。P07 无 current 选择保留历史 81 条白名单（74 条生产来源及 7 条客户端/支持来源）和原交接 SHA；P08 无选择时保留原 32 项顺序、三份文档 SHA 和六条工具链，旧客户端 SHA 不符则来源门拒绝且模块白名单为空。结构夹具为仓库内 `tests/fixtures/preparation_current_http_manifest.json`，SHA 零占位在运行时重算，不依赖历史 scratch，不作为验收证据。所有用例只运行预检，不加载应用、数据库或 HTTP。
- 接线：`tests/support/PreparationCurrentHttpSource.php` 只调用仓库固定来源校验器，不从清单执行代码，不传认证、不输出原文错误，15 秒有界退出。驱动将该支持文件和选中清单纳入执行指纹。
- 已验证事实：首个公开接缝红例为 1 test／9 assertions／1 failure；有效 current 的首绿为 1 test／13 assertions，最终边界回归 19 tests／218 assertions 通过。原协议回归排除全部 deferred 名称案例后为 63 tests／1014 assertions 通过。Standards／Spec 确定发现为 0；Standards 指出的历史 scratch 夹具依赖已改为仓库内结构夹具并复核关闭。受限沙箱 Node `realpath` 返回 EPERM，使用获准的同 Windows 用户本机上下文执行；没有放宽规范路径校验。
- P05 已验证事实：同一前端严格来源门对当前 salary 清单返回 `sourceCount=135/requestCount=0`，PHP 公开预检仍仅 `salary-frozen-sources=false`，确认遗漏该目标接线。新增公开回归先得到 1 test／9 assertions／1 failure，最小修复后 1 test／15 assertions 通过；完整来源准入边界为 33 tests／372 assertions 通过，三个改动 PHP 文件语法检查通过。排除 deferred 名称的既有桥协议回归为 63 tests／1014 assertions 通过；本轮 Standards／Spec 复核确认缺陷均为 0。红绿、边界和协议原始日志见 `../../../.scratch/p05-acceptance-20261031/gate-red-test.txt`、`../../../.scratch/p05-acceptance-20261031/gate-green-test.txt`、`../../../.scratch/p05-acceptance-20261031/gate-tests.txt`、`../../../.scratch/p05-acceptance-20261031/gate-protocol-tests.txt`；这些零请求结果不替代本页真实 HTTP 验收。
- P06 已验证事实：同一当前清单经前端严格门返回 `target=reimbursement/sourceCount=135/requestCount=0`，PHP 公开预检却仅 `reimbursement-frozen-sources=false`，确认仍未消费本页 current 选择。公开 CLI 回归先得到 1 test／9 assertions／1 failure，最小修复后 1 test／15 assertions 通过；完整边界为 47 tests／526 assertions，排除 deferred 名称的共享协议为 63 tests／1014 assertions，三个改动 PHP 文件语法检查通过。主执行者完成的 Standards／Spec 两轴复核对本轮 PHP 代码及 PIT 内容的确定缺陷均为 0。零请求红绿及原始日志见 `../../../.scratch/p06-acceptance-20261101/gate-red-preflight.json`、`../../../.scratch/p06-acceptance-20261101/gate-front-admission.json`、`../../../.scratch/p06-acceptance-20261101/gate-red-test.txt`、`../../../.scratch/p06-acceptance-20261101/gate-green-test.txt`、`../../../.scratch/p06-acceptance-20261101/gate-tests.txt`、`../../../.scratch/p06-acceptance-20261101/gate-protocol-tests.txt`；真实 HTTP 由本页主执行者继续，未据预检声明业务通过。
- P07 已验证事实：主执行者的公开预检仅 `expense-payable-frozen-sources=false`；本页公开 CLI 回归先得到 1 test／9 assertions／1 failure，两处目标名单扩展后同一回归为 1 test／15 assertions 通过。完整来源准入边界为 61 tests／680 assertions，包含 P07 全部 13 类拒绝反例；排除 deferred 名称的共享协议为 63 tests／1014 assertions，三个改动 PHP 文件语法检查通过。原始日志见 `../../../.scratch/p07-acceptance-20261101/gate-red-preflight.json`、`../../../.scratch/p07-acceptance-20261101/gate-red-test.txt`、`../../../.scratch/p07-acceptance-20261101/gate-green-test.txt`、`../../../.scratch/p07-acceptance-20261101/gate-tests.txt`、`../../../.scratch/p07-acceptance-20261101/gate-protocol-tests.txt`、`../../../.scratch/p07-acceptance-20261101/gate-syntax.txt`。本轮 Standards／Spec 双轴复核及主执行者对本轮精确差分核对，确定缺陷均为 0；上述结果均为零请求验证，不证明本页真实 HTTP 业务通过。
- P08 已验证事实：公开 CLI 回归先得到 1 test／9 assertions／1 failure，最小 current 接线和独立工具链核验后首绿为 1 test／29 assertions。完整来源边界为 75 tests／852 assertions，包含 P08 全部 13 类拒绝反例。保留两条旧 SHA 断言的全桥红证据为 70 tests／1070 assertions／2 failures；修正历史路径预期为原 pin 拒绝当前源码后，不排除任何 deferred 案例，70 tests／1134 assertions 全部通过。随后将 P08 回归与结构夹具加入执行指纹，聚焦回归为 1 test／31 assertions，四个改动 PHP 文件语法通过。原始日志见 `../../../.scratch/p08-acceptance-20261101/php-gate-red-test.txt`、`../../../.scratch/p08-acceptance-20261101/php-gate-green-test.txt`、`../../../.scratch/p08-acceptance-20261101/php-gate-tests.txt`、`../../../.scratch/p08-acceptance-20261101/php-protocol-red.txt`、`../../../.scratch/p08-acceptance-20261101/php-protocol-tests.txt`、`../../../.scratch/p08-acceptance-20261101/php-gate-final-test.txt`。独立 Standards／Spec 双轴复核的确定发现均为 0；未据零请求回归声明业务通过。
- 未验证事项：上述零请求测试不证明真实 HTTP 或真机通过；本轮 P08 真实 HTTP 由主执行者继续。
- 原任务恢复位置：本轮 P08 来源门诊断、红绿、全桥协议回归及独立双轴复核已完成；由主执行者确认 Codegraph 同步并冻结最终来源后，继续本轮固定 32 项真实 HTTP 执行。零请求回归不据此宣称 HTTP 已通过。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-10-31 | P04 供应商待退款逐页验收 | 当前 135 来源已准备，PHP 外层仍绑定过期 80 来源交接 | 前端新增当前清单校验后没有同步 PHP 固定目标接线；旧门正确阻止执行，但缺少新清单的公开准入回归 |
| 2026-10-31 | P05 工资待发逐页验收 | 显式当前清单和 22 项 ID 均通过前端来源门，PHP 外层仍使用历史 81 来源 | 原防线按 P04 授权仅接入供应商退款，salary 被有意列为后续历史目标；本页放行后尚无对应 current 接线及通过/拒绝回归 |
| 2026-11-01 | P06 员工垫付逐页验收 | 同一 current 清单前端 135 来源准入，PHP 外层忽略本页选择，继续校验历史 81 来源 | 原防线按 P04/P05 授权保留 P06 历史门；本页获准执行后尚未补对应 current 接线及公开准入/拒绝回归 |
| 2026-11-01 | P07 费用待付款逐页验收 | 已选 current 清单，PHP 外层仍只认历史 81 来源，公开预检仅费用来源门失败 | 原防线按 P04/P05/P06 授权保留 P07 历史门；本页获准执行后尚未补对应 current 接线及完整 30 项顺序、通过/拒绝回归 |
| 2026-11-01 | P08 分月费用逐页验收 | 已选 current 清单，PHP 仍以旧客户端 pin 拒绝且工具链核验被绑定于旧项目来源有效性 | 原防线按前页授权保留 P08 历史门；本页获准后未接入 current，也缺少独立外部工具链与完整 32 项顺序的公开回归 |

## PIT-0114：新页面把服务契约缺失静默当作业务不可操作

日期：2026-11-15

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `Matt Pocock / tdd`（自动调用）
  - `Matt Pocock / code-review`（自动调用，由主执行者组织独立双轴复核）
- 说明：记录现场响应与当前源码契约不一致的已知事实及本地防线；远端部署原因和修复效果仍须独立核实。

- 状态：防护中（本地详情及采购读取防线已补齐；目标服务当前采购契约尚未对齐）
- 首次发生：2026-11-15
- 最近发生：2026-11-17
- 复发次数：1
- 适用范围：报货详情的计价、开单、实际交付能力、采购安排读取及前后端联调
- 相关问题：PIT-0080 为同一版本内权限投影不一致，本项为运行服务与页面契约不一致。

### 触发场景

微信开发实例加载新报货详情页面，实际请求 `https://lantu.makesgoal.com`。现场报货单的原始详情响应缺少 `sales_document`、`sales_options`、`actions.issue_sales_document` 和 `actions.confirm_delivery`，只返回旧 `convert` 动作。页面的 `salesEditable` 对缺字段直接取 `false`，表现为单价输入没有反应，底栏又退化为与顶部重复的调度入口。

### 根因与证据边界

页面依赖的契约没有经过完整性准入，把“服务没有提供当前能力字段”和“当前用户确实没有权限”合并为同一静默禁用状态。本地 `3a23724` 提交已实现上述四个字段，详情方法会始终输出字段（无单据或无权限时可以为 `null`），旧 `convert` 拒绝文案已不在当前源码；现场原响应因此不能来自与本地一致的执行行为。

尚无远端代码版本、站点目录或 PHP 缓存证据，不能把“部署未更新”“路由错误”或“缓存未刷新”中的某一个写成已验证根因。

### 错误做法

- 直接移除输入框的禁用属性，或用旧 `convert` 作为新动作别名，掩盖服务契约缺失。
- 仅以本地构建、隔离数据库回归通过宣称远端页面业务恢复。
- 把 `scripts/migrate.php --status` 或 `--dry-run` 当作无写入查询；当前迁移器在这些分支之前执行 `CREATE TABLE IF NOT EXISTS migration_history`。

### 正确做法与防线

- 详情先区分契约是否完整，再依据服务端当前权限与业务状态决定输入和提交；契约缺失必须给出可见原因和刷新入口，不以另一个导航按钮替代异常。
- PHP 自动化防线：`CustomerReportSalesDocumentTest::test_shortage_detail_keeps_current_sales_contract_and_allows_pricing_before_delivery()` 通过真实详情和开单边界验证缺货状态仍返回完整新契约、允许有权人员提前开单、无权人员的字段为明确只读状态；路由继续由 `CustomerReportRouteContractTest` 验证。
- 前端自动化防线：同轮 `ChengXing-uniapp` 的 `reportSalesContractError` 与 `scripts/customer-report-detail-page.test.mjs` 中“契约不完整时禁止新编辑与开单，不把允许动作当作完整接口”用例；数量辅助函数测试也覆盖缺失新版开单字段。实际运行服务仍须在用户更新后重新读取验证，不能用本地防线代替服务对齐。
- 发布核对必须覆盖 `3a23724` 的完整提前开单调用链及 `20261114_000001_customer_report_sales_document.sql`，不能只上传详情控制器。本轮未发现可用 SSH 连接或具体发布脚本，未执行远端操作。

### 已验证事实、限制与后续建议

- 本地销售单测试通过 10 tests / 120 assertions，公开路由通过 12 tests / 157 assertions；全部数据库测试受隔离库守卫约束。
- 配套迁移仅创建销售单和不可变修订两张表，使用 `IF NOT EXISTS` 和租户业务唯一键；未改写或清理已有业务数据。远端结构是否已具备尚未核实。
- 用户已选择自行更新后端。交付时提供提前开单完整调用链及迁移范围；更新前由用户核对站点执行目录、已发布版本、对应 PHP 版本和现有结构，并审核待迁移清单、备份范围和代码差异。以原业务账号再次读取详情并核对字段作为运行时恢复判据。
- 原任务恢复位置：继续报货详情修改的本地验证及原微信窗口验收，明确区分本地通过和远端尚未对齐。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-11-15 | 报货详情交互修订 | 新页面访问缺少提前开单契约的实际服务，计价输入静默禁用 | 本地测试人工提供新字段，没有对现场服务契约缺失提供明确准入错误 |
| 2026-11-17 | 安排／查看采购报错 | 当前页面请求复数采购接口收到 nginx HTML 404，旧单数 lists 仍返回 JSON 成功 | 采购测试在 API 层替换响应，原公开路由测试仍断言旧单数契约；本地业务通过未覆盖目标服务的新能力准入 |

### 2026-11-17 采购读取防线与发布范围补充

日期：2026-11-17（Asia/Shanghai）

#### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：`Matt Pocock / ask-matt`（用户指定）、`Matt Pocock / diagnosing-bugs`（自动调用）、`Matt Pocock / tdd`（工作流调用）、`用户级自定义 / prevent-repeat-pitfalls`（自动调用）。
- 说明：复用本条服务契约不一致的记录，补充本轮真实读取边界及可审阅发布集合；Codegraph 与微信 MCP 属于工具。

- 已验证事实：主执行者在现有小程序会话使用同一身份读取旧 `/api/jxc/purchase_plan/lists`，得到 HTTP 200 / `code: 1`；当前复数 `lists`、`demands`、无业务参数的 `buyers` 均得到 nginx HTML 404。本地新路由接受当前日期、来源报货编号，采购员查询没有必填业务参数。不能以添加参数或退回旧路径修复当前能力。
- 自动化防线：`PurchaseReadHttpContractTest` 贯通真实 GET 请求、多应用路由、登录中间件、控制器、采购 Logic 与隔离数据库，覆盖来源／日期／仓库／关键字／分页、空参数采购员、权限拒绝与显式授权、查询参数不能改变认证租户。专项为 5 tests / 121 assertions；普通员工未绑定账号使用当前模型的 `null`，不使用破坏唯一约束的 0。
- 原防线修正：`FulfillmentPublicRouteTest` 的旧采购 6 例先因要求单数路径而失败；更新为当前 13 个动作后，连同原履约入口共 20 tests / 80 assertions 通过。该红绿属于过时测试契约修正，不冒称是远端 404 的本地业务红绿。
- 发布防线：`scripts/purchase-release-manifest.json` 固定 9 个发布文件、1 个旧文件删除、13 个当前路由和已有结构依赖；`node scripts/check-purchase-release.cjs` 仅读取本地文件并输出 SHA256 摘要，`--expect-digest` 拒绝审批后变化。预检 4 项通过，始终输出 `remoteChecked=false`、`databaseChecked=false`、`deploymentReady=false`。
- 尚未验证事项：未读取远端站点目录、代码版本、缓存及结构，尚不能区分未上传、错误执行目录、rewrite 或缓存原因；未发布 PHP，未运行远端迁移。SQL 包含 ALTER TABLE 和 DROP INDEX，不能按纯建表对待；迁移器的 `--status`／`--dry-run` 仍不是只读入口。
- 后续建议与恢复位置：只对批准的完整集合准备结构并启用后端，再使用原账号核验新 GET JSON 和小程序原入口。完成本地防线后继续本轮前端错误提示、完整重试及最终验收；目标接口未对齐前不把本 PIT 标为完成。

## PIT-0115：商品规格词被当成客户名前缀，阻断首行客户继承

日期：2026-11-17（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求。
- 主工作流：Matt Pocock。
- 实际使用的 Skill：
  - `Matt Pocock / ask-matt`（用户指定）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
  - `用户级自定义 / impeccable`（自动调用，规划配套校对状态）
  - `Matt Pocock / implement`（自动调用）
  - `Matt Pocock / tdd`（自动调用）
  - `Matt Pocock / code-review`（自动调用）
  - `Matt Pocock / writing-for-agents`（自动调用）
- 说明：记录已确认解析根因与回归防线；原任务同时补齐商品简称、规格、数量及校对页状态，完成防护后返回该任务验证。

- 状态：已防护（本地识别公共边界回归与双轴审查通过；服务端部署和线上端到端验证未执行）
- 首次发生：2026-11-17
- 最近发生：2026-11-17
- 复发次数：0
- 适用范围：`CustomerReportCandidateLogic::recognize()` 的商品规格、行内客户与首行客户衔接
- 相关问题：PIT-0014、PIT-0015；二者分别处理商品尾词和客户标题角色，本条是规格前缀与客户表达混用，根因不同。

### 原任务与恢复位置

原任务为实施报货识别及校对体验方案。先在识别公共边界补回归并修正解析，再验证真实工作区回填、草稿恢复及原微信开发者工具窗口。

### 触发场景与根因

原文为“独立客户\n活鲈鱼100斤\n冰鲜桂鱼100斤”。只读接口确认首行唯一匹配“独立客户1”，两种商品也唯一匹配，但两行客户均返回 `none`。去掉“活／冰鲜”后两行正确继承；只给第一行加回“活”时仅第一行失败。

解析器把标准商品名前的所有文本作为客户名称查询，把“活”“冰鲜”变成客户查询词；查不到返回 `none`，首行继承又仅接受 `missing`。规格身份没有独立解析，导致商品匹配成功仍失去客户，已有规格也无法带入。

### 错误做法与正确做法

- 错误做法：将任意商品前缀当作客户名，或把全部 `none`／歧义行强制归给首行客户；前者误分类规格，后者掩盖明确但无效的行内客户。
- 正确做法：按商品实际启用的规格词段区分客户表达；没有独立行内客户时继承唯一首行客户，明确不存在或歧义客户继续待确认。规格通过当前商品有效可售的真实 SKU 匹配，多候选与无匹配分别保留，不用单 SKU 默认值替代原文明示要求。

### 防线与验证结论

- 自动化防线：`tests/unit/CustomerReportRecognitionTest.php` 在识别公共边界覆盖“首行客户＋规格前缀”、显式无效／歧义客户、商品别名、规格唯一／多候选／无匹配及停售组合；`CustomerReportWorkflowTest` 与 `GoodsAliasRecognitionTest` 回归既有使用者，并通过真实前端工作区验证客户和 SKU 回填。
- 已验证事实：修改前只读接口对照稳定复现规格前缀触发的行客户缺失；完整商品名“老虎斑”可选中，简称“老虎”返回候选但状态仍为无候选，数量也未提取。
- 本地验证：新增回归分别以客户缺失、规格为空、数量未提取等预期失败开始；修复后 `php vendor/bin/phpunit --filter 'CustomerReportRecognitionTest|GoodsAliasRecognitionTest|CustomerReportWorkflowTest::test_(candidate|recognition|duplicate_child|identical_customer)' --colors=never` 通过 24 项、200 条断言。PHP 语法及空白检查通过，Standards 与 Spec 两轴未发现剩余确定缺陷。
- 基线限制：完整 `CustomerReportWorkflowTest` 仍有 14 项失败；原始 `fd214c1` 识别器及原始测试同样失败 14 项，涉及旧单位夹具和并发 worker 载荷，不能写为全量测试通过。
- 尚未验证事项：未部署 PHP 服务，未将线上识别接口标记为已修复；小程序构建与运行时另按前端本次记录说明。
- 后续建议：识别测试同时覆盖原文、匹配方式、商品身份、客户继承、规格与数量状态，不只断言商品候选中存在目标名称。

### 发生记录

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-11-17 | 报货识别与校对页修改 | 首行客户唯一，带“活／冰鲜”的商品行却丢失客户 | 既有客户标题、商品别名和数量测试没有组合规格前缀与首行继承，也没有把规格作为独立识别事实 |

## PIT-0116：报货原文中途换收货人时，后续商品继续归给首行客户

- 状态：已防护（本地自动化验证）
- 首次发生：2026-11-18
- 最近发生：2026-11-18
- 复发次数：0
- 适用范围：`/api/jxc/customer_report/recognize` 和报货识别校对工作区
- 相关问题：PIT-0015 只覆盖首行分类，本条覆盖中途换收货人。

### 触发场景与根因

原文按“主客户1、桂鱼100条、子客户1、鲈鱼100条”分四行录入。原实现只处理首行客户标题，将后续独立客户名生成待选商品，并继续把鲈鱼归给首行主客户。一主两子的样例有三条商品，旧识别逻辑返回五条商品行。

### 防线

- 识别按原文顺序区分独立客户标题、待定用途和商品。标题无法唯一确定时暂停该段的默认归属，由校对人员确认；明确写在商品行里的收货人仅适用于本行。
- 后端 `tests/unit/CustomerReportRecognitionTest.php` 断言一主两子的商品行数、收货归属、候选歧义和商品恢复资料；小程序 `scripts/customer-report-single-page.test.mjs` 覆盖本段确认、原位转商品、手工归属、草稿恢复、分组提交及补报原单收货人。
- 分段识别与校对按根目录 `CONTEXT.md` 的报货识别规则验证。生产服务部署和真实门店分单另行核实。

## PIT-0120：报货待核库存时仍展示可交货按钮

日期：2026-12-08（Asia/Shanghai）

### 报告来源

- 生成原因：工作流要求
- 主工作流：Matt Pocock
- 实际使用的 Skill：
  - `Matt Pocock / ask-matt`（用户指定）
  - `Matt Pocock / diagnosing-bugs`（自动调用）
  - `用户级自定义 / prevent-repeat-pitfalls`（自动调用）
- 说明：记录现场拒绝原因和交货可用状态冲突，供后续接口回归使用。

- 状态：防护中
- 首次发生：2026-12-08
- 最近发生：2026-12-08
- 复发次数：0
- 适用范围：报货详情、`CustomerReportWorkspace::present()` 及保存并整单交货
- 相关问题：PIT-0114 涉及服务契约缺失，本条涉及同一详情响应内的状态冲突。

### 根因与验证

微信开发者工具的测试站网络记录显示，两张待交报货的商品行均为 `submitted_pending_stock`，详情同时返回 `actions.confirm_delivery.allowed = false` 和 `workspace.can_deliver = true`。其中一张两次调用 `save_workspace` 均被 `DeliveryVariantLogic` 拒绝，返回「请先核实本单商品库存再交付」。

同门店的记账准备只读接口显示，门店已在接续已有经营模式下开始经营，「现有存货」仍待确认。报货详情已经返回新版货源字段。

`CustomerReportWorkspace::present()` 只用老板权限生成 `can_deliver`，小程序依该字段启用主按钮。交货事务另行检查库存状态，所以报货详情与实际提交对同一张单给出了相反的交货状态。

### 防线与后续建议

- 本次完成现场诊断和部署核对，自动化防线待实现。后续在报货详情公开接口增加回归，覆盖老板打开待核库存报货单、核清实际仓库和规格后重新读取两种状态。校验详情动作及提交前置条件一致，并保留事务内的库存检查。
- 小程序使用服务端给出的业务阻塞原因，在点击前提示需核对的商品及入口。完成后用测试单验证待核、解除、交货三个阶段。真实报货与库存数据未修改。

| 日期 | 任务 | 场景 | 原防线为何未阻止 |
|---|---|---|---|
| 2026-12-08 | 排查报货详情库存提示与 PHP 部署 | 老板能点击待核库存报货单的交货按钮，提交被后端拒绝 | 详情展示的可交货状态与交货事务的库存门禁分别维护 |
