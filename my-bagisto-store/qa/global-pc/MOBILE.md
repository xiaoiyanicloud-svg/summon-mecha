# 旧手机基线复跑

先通过同目录 README 中的双实例隔离和官网预检。只在已有受控授权的隔离环境使用。PHP 需安装与 composer.lock 相符的开发依赖。控制器不复制 .env、bootstrap 缓存、storage、用户数据或原站发布包，不能指定既有业务库。

## 1. 编译 H5

在一个与两仓分离的新工具目录中准备 Node 22、npm 及空的 private package.json。使用 Vue 3 兼容版本。下列命令中的 M、B 和输出目录应替换为本次核实的绝对路径。

```powershell
npm install --ignore-scripts --no-fund --no-audit --save-exact @dcloudio/uni-h5@3.0.0-5030920261208001 @dcloudio/uni-app@3.0.0-5030920261208001 @dcloudio/vite-plugin-uni@3.0.0-5030920261208001 @dcloudio/uni-cli-shared@3.0.0-5030920261208001 @dcloudio/uni-components@3.0.0-5030920261208001 @dcloudio/uni-i18n@3.0.0-5030920261208001 @dcloudio/types@3.4.31 vue@3.4.21 @vue/compiler-sfc@3.4.21 vite@5.2.8 sass@1.77.8 vue-i18n@9.14.5
node B/qa/global-pc/build-h5.mjs M
```

复制 Git 跟踪的客户端源码后，临时构建根将入口路径从 /main.js 对齐到 CLI 的 /src/main.js。脚本打印构建目录及输入摘要。使用新目录中的 dist。不要复用工作树里的旧 unpackage。编译器和 npm 安装不写入原项目。该兼容依赖组合仅用于旧版 H5 对照，安装时出现 vue-i18n 9 的停维护警告。

## 2. 复验旧端

在 M 根目录执行

```powershell
node --test tools/tests/config-consistency.test.mjs tools/tests/product-catalog.test.mjs tools/tests/raas-category.test.mjs tools/tests/core-order-ui.test.mjs tools/tests/skill-market.test.mjs tools/tests/scene-request.test.mjs
```

在 B/qa/global-pc 目录设置临时变量。PC_QA_PLAYWRIGHT 指向已安装的 Playwright 包，PC_QA_CHROME 指向 Chrome。证据父目录单独创建在两仓之外。每次运行产生新的子目录。

```powershell
$env:PC_QA_MYSQLD = '本机 MySQL 目录\bin\mysqld.exe'
$env:PC_QA_PLAYWRIGHT = '隔离依赖目录\node_modules\playwright'
$env:PC_QA_CHROME = '本机 Chrome 目录\chrome.exe'
node outbound.test.mjs W
node h5.mjs H5构建目录/dist 证据父目录
node baseline.mjs B H5构建目录/dist 证据父目录
```

- h5.mjs 单独执行时阻断 API，用于断网回退。联调时，浏览器仅将原 127.0.0.1:8000 的 /api/ 请求交给当批回环 PHP 端口，保留业务状态和响应体，为浏览器测试附加本地允许来源头。未测试生产域名、代理、TLS 或真实 CORS 配置。
- 只在空白且仅有本批标记表的实例首次执行原增量迁移。基础字典复用安装器指定子集。模拟 CNY、zh_CN 和英文回退取自旧环境样例。联调前验证框架解析配置、实际连接和作用域，业务请求改用 DML 账号。没有实际微信支付、邮件、真实客户、远程模型或设备动作。
- 证据仅保存类型、空值、枚举、合成状态与计数。请求身份仅记头名称。Set-Cookie 排除值、有效期和随机项。列表按每种元素结构记录，动态路径按合成 ID 核对。控制器停止时销毁本批不含任何经营数据的独立目录，不还原或清理既有实例。
- H5 是 Chrome 下的真实 Web 构建。不能推导原生 App、微信小程序、微信登录或真机交付已通过。测试矩阵使用 M/docs/global-pc/06-ACCEPTANCE-PROGRESS.md。

Pest 使用 B/qa/global-pc/pest-bootstrap.php。在独立运行副本中临时包装 bootstrap/app.php，验证原启动结果、配置和连接，只改测试进程的传输层和空环境文件路径。Http::fake 命中原用例的返回值，未命中的请求在 Laravel 和 Guzzle 层都拒绝。没有重开 cURL、socket 或 allow_url_fopen。完成后逐字节确认临时 bootstrap 恢复，原源码、原测试及 .env 均不写。定向命令为 `php [child.mjs 定义的启动限制] vendor/bin/pest --colors=never --no-coverage --display-warnings [pest.mjs 中 shopSuite 的 5 个文件]`，仅由上述集成入口调用，不在工作树直接执行。

在同一套合成资料和步骤下，用 `node compare-mobile.mjs M/docs/global-pc/evidence/mobile 候选采集目录` 比较两个 http.json。对比样本顺序、HTTP、头名与 Cookie 作用域、内容类型、空值和字段、错误码及业务计数。缺失、重复、额外或变动样本均非零退出。只输出差异位置，不打印响应值。单独核对 H5 网络、界面与真机，接口对照不能代替它们。
