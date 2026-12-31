# 2026-12-30 双仓全量上线标准验收与修复闭环回执

> **结论判定：当前不具备正式生产上线条件（BLOCKED）。** 本轮已完成双仓基线冻结、`62392` 版本差异根因定位、官网工作区独立副本 PC 全项验收、`https://localhost:8790/products/` 对照检查、全量 55 个区域迁移在全新 MySQL 5.7.30 双实例的安装与幂等复核、`P02` 后台切区与权限矩阵重验、`P04-B.2` 库存与暂停验收，以及 `P04–P11` 核心域守卫校验；但 `P05–P11` 完整端到端 HTTP/并发/浏览器/Worker 链、真机 App/微信小程序（`T02.1`/`T02.2`）、真实支付/大模型/硬件以及 `F01–F14` 业务批准均尚未闭环。

## 1. 进度口径（严格按 83 张工程卡与 90 个场景统计）

- **工程卡**：**`30 / 83` 已验收**（较基线 `29 / 83` 新增 **`P04-B.2`**），**`53 / 83` 待验收**（`0` 待开发）。未完成完整端到端双端联调的卡片一律保留 `待验收`，不以单端/静态/部分核心检查替代整卡通过。
- **综合场景**：**`19 / 90` 通过、`0` 失败、`2` 阻塞（`T02.1`、`T02.2` 缺 App 与微信真机）、`69` 未执行、`0` 不适用**。
- **关键复验**：`P02-C.1`（`admin-matrix.mjs`）、`P02-C.2`（`admin-exports.mjs` + `diag-admin-tabs.mjs`）、`P04-B.2`（`stock.mjs`）均在独立隔离 MySQL 5.7.30 + Chrome 环境复验通过。

## 2. 双仓基线冻结与 `62392` 版本差异根因

### 2.1 冻结基线（排除 `.env`、经营库、密码、会话与私密文件）

完整清单见 `C:\Users\Administrator\.gemini\antigravity\brain\d586b80f-bd31-46e9-9a42-db755debc517\scratch\qa-evidence\frozen-baseline-manifest.json`：

- **`D:\main`**：分支 `feature/global-pc-dual-region`，HEAD `2b165a491c8f50e7a4829143241324f580626216`；工作区仅修改 1 处测试断言文件 `my-bagisto-store/qa/global-pc/admin-matrix.mjs`（SHA-256 `3c8680a8ee05db81caae37c4678761a12445383a449e0aef7ee56ff58b3925b3`）。
- **`D:\召唤机甲-全球官网`**：分支 `feature/global-pc-dual-region`，HEAD `69f4e2a5396fdd95c8063d3dda5b0ad42f4091d7`；工作区包含 **37 个已修改跟踪文件**（保留全部 34 个原有未提交优化 + 本轮修复的 `_tools/ci-gate.mjs`、`_tools/repo-hygiene.mjs`、`assets/js/main.js` 及 3 个首页 HTML 的 `?v=` 版本戳）及 **9 个新增未跟踪真实参考图**（`assets/img/pc-catalog/`）。关键文件 SHA-256：
  - `assets/css/pc-pages.css`：`edbbcd4fa6822c33c6868f949b5823ce0c29ba6f2d92ee0103fde733614686c8`
  - `assets/js/pc-context.js`：`a5f3a0db68b7e5cdcb2d0453f2d78d6516e9db0a07b2c9aa6c44bb624b0d4c84`
  - `assets/js/main.js`：`b35e7467a33e7bb13f0fe258a0f2f294bbd3f810a4ec93164534cd7885635762`
  - `server/pc-pages.js`：`5d64b25446d4d39c81fbcf1f3cf1b7bf5ec9a4f9429f876f8e9594b90f496816`
  - `server/pc-public.js`：`05006e824c2f3ab8ba519be295203aaf0b2313a7c10bfa2671fefff2a0821b29`
  - `assets/img/pc-catalog/`：`battery-dnk.webp`、`camera-mecheye.webp`、`charger-mir.webp`、`dance-agibot.webp`、`gripper-robotiq.webp`、`guide-ubtech.webp`、`hand-ur.webp`、`walker-s2-official.jpg`、`welcome-ubtech.webp`（9 项）。

### 2.2 `62392` 副本版本不一致根因（实证）

1. `D:\召唤机甲-全球官网\_tools\global-pc-lab.mjs` 第 29–42 行 `copyTracked()` 仅执行 `git ls-files -z`，**不会复制未跟踪目录 `assets/img/pc-catalog/`**。
2. 现有 `62392` 预览副本（`summon-pc-preview-45b6c96417af4ff1837ec4fbfa943e57` / `summon-web-RRTcd5`）创建于 `2026-12-30 18:37:45–46`，早于工作区修改（`pc-pages.css` `19:24:34`、`assets/img/pc-catalog/` `19:24:38`、`pc-context.js` / `pc-pages.js` / `pc-public.js` `19:33:50`），因此四文件 SHA-256 均与当前工作区不同且缺失 `assets/img/pc-catalog/`。
3. 旧 `62392` 副本已完整保留作为历史证据，**未删除、未计入新版 PC 前端验收**。

## 3. 本机服务职责区分（主项目 vs 临时预发布）

| 入口 | 实际归属 | 本轮核验结果 | 定位说明 |
| --- | --- | --- | --- |
| `http://127.0.0.1:8000/admin/login` | `D:\main\my-bagisto-store`（`.env` 指向 `DB_DATABASE=root`） | HTTP 200，无切区 UI；`/pc-api/v1/markets` 404 | **国内原经营主库（按设计关闭切区）**：未设 `PC_ADMIN_REGION_SWITCH` / `PC_ADMIN_DEPLOYMENT` / `admin.access` |
| `http://127.0.0.1:8788/` | `D:\召唤机甲-全球官网`（无 `pc-gateway.json`） | 经典三语官网 HTTP 200，`/products/` 404 | 原官网进程（未重启/未中断）；本轮已修复磁盘 `assets/js/main.js` 两处回归 |
| `https://localhost:8790/products/` | 本机 TLS 代理临时预发布（`127.0.0.1:8790` 被网关返回 `403 Local staging: read-only routes`） | `zh`/`en`/`ja` 及六入口 HTTP 200；`41 项资料`、13 品牌、9 分类、41 张图（29/29 唯一图 200，`0` `暂无图片`、`0` console/CSP 错误）；`/pc-api/v1/markets` 503 | **临时只读全球参考投影**（非国际经营目录上线；与冻结工作区布局/CSS/JS/三语完全一致） |
| `http://127.0.0.1:62392/products/` | `%TEMP%\summon-pc-preview-45b6c96417af4ff1837ec4fbfa943e57` | 旧 `69f4e2a` 6 项合成演示（无新图/新 CSS） | 旧历史演示，不计入新版前端验收 |
| 独立 QA 双实例（随机回环端口） | 临时 MySQL 5.7.30（`D:\UPUPW_ANK_W64\Modules\MySQL\bin\mysqld.exe`）+ `summon_mecha_step10_test` | 见第 4 节 | 本轮全部隔离验收执行环境，跑完即自动回收 |

## 4. 验收执行矩阵与实测结果

| 范围 | 脚本 / 入口 | 结果与关键证据 |
| --- | --- | --- |
| 隔离预检 & 外发阻断 | `preflight.test.mjs` / `outbound.test.mjs` | **EXIT=0**：48 项误连拒绝、两区各 12 项外发拒绝，`writeDelta=0` |
| 路由 / ACL / 语法 / 金额纯算 | `policy-registry.php` / `vendor-slot.test.mjs` / `compare-load.test.mjs` / `price-math.php` / 296 PHP `php -l` | **EXIT=0**：国内 ACL 306 / 菜单 83 / 动作 72 哈希不变；113 条区域路由一致；296 PHP 零语法错 |
| 核心前端单测 | `D:\main` `tools/tests/*.test.mjs` | **EXIT=1（既有基线）**：54/56 通过，2 项失败在 `raas-category.test.mjs`（同 `P00-B.1`） |
| 官网工作区门禁 | `D:\召唤机甲-全球官网` 全套 `_tools/*` | 除 `package-static.mjs --check` 与 `http-gate.mjs` 外全部 **EXIT=0**（含修复后 `ci-gate.mjs`、`repo-hygiene.mjs --strict`、`advisor-suite.mjs`） |
| **PC 工作区独立副本全项** | `scratch/qa-accept/verify-pc-workspace-full.mjs` | **EXIT=0 (`WS_PC_ALL_OK`, `errors=0`, `csp=0`)**：启动前校验 5 文件 SHA-256 与工作区一致；9/9 真实 `catalogArt` 图（`scene`=`cover`、`product`=`contain`）、2 张错图替换生效、`blocked_media` 抑制替换、六大业务入口（含 `develop`/`support` `serviceArt`）、11 分类、多品牌筛选、搜索、排序、详情页（`noindex, nofollow`、无 `#pc-content`）、三语、地区弹窗（默认全球、选国家默认全部城市/方式）、`1920/1024/375/360` 无溢出。**发现 1 处缺陷**：`pc-context.js:88,237`（`OTHER` 问题）。证据：`scratch/qa-evidence/ws-pc/ws-pc-report.json` 及截图 |
| PC 工作区发布矩阵 & 1001 代理分页 | `scratch/qa-accept/verify-p05-website.mjs` | **`P05_ALL_OK`**：`pc-release-matrix` OK，代理 1,001 项（24/页 42 页末 17，48/页 21 页末 41，跨市场游标 409），18 未选区 + 36 选区组合，7 视口 `1920..360` 无溢出（脚本末尾因未关占位 server 挂起，已在断言完成后取消） |
| **`P02-C.1` 六角色访问矩阵** | `admin-matrix.mjs`（修复 `hq/summary` 断言后） | **EXIT=0**：`unaffectedDomestic: true`、`unaffectedInternational: true`、`otherMarketUntouched: true`、`cn refused: 13`、`intl refused: 28`。证据：`scratch/qa-evidence/matrix-bUZ7D1/matrix.json` |
| **`P02-C.2` 导出撤权与双标签切换** | `admin-exports.mjs` + `diag-admin-tabs.mjs` | `admin-exports.mjs` **EXIT=0**（`denied: 14, downloaded: 1, queued: 3, ready: 1, revoked: 1`）；原 `admin-tabs.mjs` 8.5s 超时；`diag-admin-tabs.mjs`（35s）**EXIT=0**（`BAD_RES []`，`passed [503, 303, 303]`），测得冷渲染 `/admin/dashboard?market=test-a` 耗时 `11,754ms` / `11,682ms`。证据：`exports-ggACTT/`、`tabs-u14mip/` |
| **`P04-B.2` 库存链路与规格暂停** | `stock.mjs` | **EXIT=0**：`passed 30 [200, 409]`，双区只读核对、异常拦截、并发暂停冲突、旧合同/锁账零副作用均通过。证据：`stock-BB5YHg/`（含 CN/INTL 真实后台弹窗截图） |
| **全量 55 个区域迁移 + `P04–P11` 核心域** | `verify-all-migrations.mjs` + `verify-unit-and-money.php` + `verify-p04-p11-core.php` + `verify-legacy-lead.php` | **EXIT=0 (`MIG_EXIT=0`)**：CN `46` 模块 + `000001` = 47 项、INTL `53` 模块 + `000001` = 54 项全部安装并幂等复核（覆盖全部 55 迁移 `000001–000055`），跨区模块均拒绝；`RentalWindow` DST（纽约春 71h / 秋 73h / 上海与东京 72h / 邻接 / 缓冲 / 4 非法拒绝）、`LocalMoney`（0/2/4 位、余数分摊、拒 CN）、`Availability::plan`（5 非法拒绝）、`InquiryDesk`/`PcIdentity` 守卫、`GatewayInbox` 拒无签名、`DeviceRights::proof` fail-closed（注：运行期内 `paragonie/sodium_compat` 使 `sodiumLoaded=true`，仅 `D:\php.exe` 原生 C 扩展未开启）、`LegacyLead`（7 映射 + 7 幂等重放 + 3 隔离 + 2 墓碑 + 0 通知）、`MetricPolicy` 全过。证据：`scratch/qa-evidence/migrations-and-core.json` |
| 回环 `sandboxGateway` | Node `sandbox-gateway.mjs` | **EXIT=0**：`badSig:400, create:200, settle:'TX-001', conflictHook:400` |

## 5. 改动与缺陷清单

### 5.1 本轮已修复（均保留工作区原有修改）
1. `D:\召唤机甲-全球官网\assets\js\main.js:2316,2383`（+ 3 首页 HTML `?v=b35e7467a33e`）：修复 P05-A.2 回归 `$(...).forEach` TypeError 与 CSP `style-src 'self'` 违规；`advisor-suite.mjs` 复验 EXIT=0。
2. `D:\召唤机甲-全球官网\_tools\ci-gate.mjs`：限定 `advisor-replay.mjs` 唯一性检查到 `const groups = [...]`；复验 EXIT=0。
3. `D:\召唤机甲-全球官网\_tools\repo-hygiene.mjs`：解析 `server/pc-pages.js` 动态 `styles`/`scripts` 数组；复验 EXIT=0。
4. `D:\main\my-bagisto-store\qa\global-pc\admin-matrix.mjs:95-102`：拆分 `/unregistered-qa-probe`（404）与已登记 `hq/summary`（headquarters=404，其余=403）；复验 EXIT=0。

### 5.2 未修复缺陷与环境/发布阻塞
1. **`assets/js/pc-context.js:88,237`（真实功能缺陷，低影响）**：在非 `/products/` 页面且 `/pc-api/v1/markets` 返回 `[]` 时，回退下拉含 `OTHER`（其他地区），但 `OTHER` 不在 ISO `countryCodes` 中，`browseLabel()` 仍静默回退显示 `全球`（`ws-pc-report.json` 已复现）。按本轮“冻结基线、不做视觉补丁”原则未改代码。
2. **`home.blade.php` / `marketdesk.blade.php` 冷渲染性能回归（真实缺陷）**：P02 后首页挂载约 20 个 desk partial，每个调用 `AdminAccess::current()`，导致首次 `GET /admin/dashboard?market=test-a` 冷渲染约 `11.7s`，超过原 `admin-tabs.mjs` / `browser.mjs` 默认 `8.5s` 超时。建议后续将 `AdminAccess::current()` 缓存至请求属性并评估按需渲染/预编译视图。
3. **`D:\召唤机甲-全球官网\dist\` 陈旧（发布门禁失败）**：`package-static.mjs --check` EXIT=1（`2026-12-28` 产物缺 `pc-*.css` 与 `assets/img/pc-catalog/`；隔离副本打包已通过 27 HTML / 90 文件 / 5.24MB，未覆盖现有 `dist/`）。
4. **`D:\召唤机甲-全球官网\server\index.js` 行数超限（门禁失败）**：`http-gate.mjs` EXIT=1（`355` 行 > `340` 上限，非空行 `337`）。
5. **`D:\main\tools\tests\raas-category.test.mjs`（既有基线失败）**：54/56 通过，2 项失败同 `P00-B.1`。
6. **本机 `D:\php.exe` 原生 `ext-sodium` 未启用**：`D:\ext\php_sodium.dll` 存在但 `D:\php.ini` 未开启（运行时靠 `sodium_compat` 兼容，`DeviceRights::proof()` 无签仍 fail-closed `409 PROOF_REQUIRED`；生产应显式开启原生 `ext-sodium`）。
7. **尚未完成的端到端验证与上线前置**：`P04-B.3`–`P04-C.2` 真实日历互斥与六判定、`P05-C.1` 真实 MySQL 1,001 项 `PublicCatalog.php` 分页、`P06–P11` 完整 HTTP/并发/浏览器/Worker 联调、`T02.1`/`T02.2` App 与微信真机、真实支付/LLM/硬件与 `F01–F14` 人工批准。

## 6. 本机复现与回滚说明

- **隔离后端复现**（不触碰 `root`/`8000`）：
  ```powershell
  $env:PC_QA_MYSQLD='D:\UPUPW_ANK_W64\Modules\MySQL\bin\mysqld.exe'
  $env:PC_QA_PLAYWRIGHT='C:\Users\Administrator\.gemini\antigravity\brain\d586b80f-bd31-46e9-9a42-db755debc517\scratch\qa-pw\node_modules\playwright-core'
  $env:PC_QA_CHROME='C:\Program Files\Google\Chrome\Application\chrome.exe'
  $slot = (node D:\main\my-bagisto-store\qa\global-pc\vendor-slot.mjs create D:\main\my-bagisto-store | ConvertFrom-Json).slot
  $env:PC_QA_VENDOR_SLOT = $slot
  node D:\main\my-bagisto-store\qa\global-pc\admin-matrix.mjs D:\main\my-bagisto-store <输出目录>
  node D:\main\my-bagisto-store\qa\global-pc\stock.mjs D:\main\my-bagisto-store <输出目录>
  node D:\main\my-bagisto-store\qa\global-pc\vendor-slot.mjs dispose $slot
  ```
- **隔离官网工作区复现**（以冻结工作区 + 9 张新图为唯一基准）：
  ```powershell
  node C:\Users\Administrator\.gemini\antigravity\brain\d586b80f-bd31-46e9-9a42-db755debc517\scratch\qa-accept\verify-pc-workspace-full.mjs <输出目录>
  ```
- **回滚**：本轮无 Git 提交、推送、合并或正式库变更。若需回退本轮 4 处隔离修复，仅对上述 4 个文件执行 `git checkout -- <path>`（严禁 `git add -A` 或触碰 `D:\召唤机甲-全球官网` 中今天原有的 34 处修改和 `assets/img/pc-catalog/`）。
- **清理确认**：临时 `vendor-slot`（`f326a36252335d96b10f1ba6d2c45bba`）已释放，临时 MySQL/PHP/Node QA 进程全部退出，原有用户服务（`3306`/`5173`/`5174`/`8000`/`8001`/`8002`/`8090`/`8788`/`8790`）PID 核验未受影响。

## 7. 修复与续验追加记录（2026-12-30 晚）

### 7.1 已修复并复验通过的 2 处真实缺陷
1. **`D:\召唤机甲-全球官网\assets\js\pc-context.js` 第 88、141 行**：`browseLabel()` 与 `countryTitle()` 补齐 `OTHER`（其他地区）处理，消除非 `/products/` 页且 `markets=[]` 回退选择 `其他地区` 后静默显示 `全球` 的缺陷。独立工作区副本复验 **`WS_PC_ALL_OK`**（`bugsFound: 0, errors: 0, csp: 0`，`afterOtherLabel: "其他地区 · 全部城市 · 全部方式"`，证据 `scratch/qa-evidence/ws-pc-fix/ws-pc-report.json`）。
2. **`D:\main\my-bagisto-store\packages\Webkul\Admin\src\Http\Controllers\Regional\WorkspaceController.php` 第 79 行 & `...\Reporting\Headquarters.php` 第 40 行**：`WorkspaceController::home()` 将 `AdminAccess::current($request)` 写入请求级 `$request->attributes` 并在 `Headquarters::panel()` 与 19 个 Blade partial（18 `marketdesk` + `customers`）复用，消除单次首页渲染 20+ 次重复鉴权 SQL。**原版默认 `8.5s` 超时的 `admin-tabs.mjs`（`TABS_EXIT=0`）与 `admin-matrix.mjs`（`MATRIX_EXIT=0`）双双通过**（证据 `tabs-hsJiH9/`、`matrix-Lsxkbx/`）。

### 7.2 新增真实 MySQL 5.7.30 双实例域验收结果
- **真实 `PublicCatalog.php` `1,001+3` 项全量分页（`CAT_DOM_EXIT=0`）**：证据 `scratch/qa-evidence/catalog-1001-and-domains.json`。CN 与 INTL 各自在最小权限 `region` 账号下通过：
  - `limit=24` → `42` 页、末页 `17` 项、唯一 `1,001` 项；`limit=48` → `21` 页、末页 `41` 项、唯一 `1,001` 项；
  - 跨页同名（第 10、25 项）不合并（`duplicateTitlesPreserved: 2`）；
  - `3` 项隐藏/过期/停用（`draft`、`live_to` 过期、`product_flat.status=0`）全部拦截 `404`；
  - 切排序与切语言旧游标均拒 `409 CURSOR_STALE`，日文标题正常。
- **P07 / P10 / P11 域校验（同 `CAT_DOM_EXIT=0`）**：`AdvisorKnowledge::document` 拒绝 `3` 类三语承诺词（库存/价格/保证）；`sodium_compat` 完成 Ed25519 签验往返与篡改拒绝；`WriterFence` 拦截旧写入方代次 `403 STALE_WRITER` 并放行当前代次 `2`；`MetricPolicy` 分币种维度正确。
- **`MetricSubscription` + 跨语言 HMAC + 墓碑防复活（`GW_HQ_EXIT=0`）**：证据 `scratch/qa-evidence/gateway-and-hq.json`。`USD`（`70000` 净额、`20000` 押金）与 `JPY`（`1200`、exponent `0`）独立校验通过；`coverage='missing'` 伪造 `value='0'` 与错币种均拒 `409 PROJECTION_INVALID`；PHP `GatewayTransport::signature()` 与 Node `sandboxGateway` 实时生成钩子 HMAC 完全一致且检出同 `event_id` 篡改冲突；`LegacyLead` 墓碑后非删除覆盖拒 `409 SOURCE_OWNERSHIP_CONFLICT`。

### 7.3 仍未修复 / 仍阻塞项与口径说明
- 保留 `30 / 83` 工程卡已验收、`53 / 83` 待验收、`19 / 90` 场景通过、`0` 失败、`2` 阻塞（`T02.1`、`T02.2`）、`69` 未执行（本轮不以局部/直接服务校验虚报整卡或整场景通过）。
- 仍待处理：`W/dist/` 陈旧（`package-static.mjs --check`）、`W/server/index.js` `355` 行超 `340` 行门禁上限、`M/tools/tests/raas-category.test.mjs` 既有 2 项失败、`D:\php.exe` 原生 `ext-sodium` 未开启、`P04-B.3–P04-C.2` 日历互斥与六判定完整联调、`P05-C.1` 品牌/分类/价格排序 HTTP 补齐、`P06–P11` 完整浏览器+并发+Worker 链路、真机 App/微信、真实支付/LLM/硬件与 `F01–F14` 批准。
- **生产上线判定仍为：BLOCKED（不具备上线条件）。**
- 回滚本轮追加 2 处修复：分别对 `D:\召唤机甲-全球官网\assets\js\pc-context.js`、`D:\main\my-bagisto-store\packages\Webkul\Admin\src\Http\Controllers\Regional\WorkspaceController.php`、`D:\main\my-bagisto-store\packages\Webkul\Shop\src\Services\Pc\Reporting\Headquarters.php` 按单文件路径恢复即可；严禁 `git add -A`。
