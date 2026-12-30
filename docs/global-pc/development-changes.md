# 本地分支提交和文件清单

[交付报告](./DEVELOPMENT-HANDOFF.md) · 两仓分支均为 `feature/global-pc-dual-region`

以下按各仓库接管点至交付版本列示。核心仓的 P11-C.2 交付记录属于本文件所在提交，避免在文件中写入自身哈希。可用 `git log -1 --diff-filter=A -- docs/global-pc/DEVELOPMENT-HANDOFF.md` 定位该提交。更早的临时环境、未入库凭据和历史 stash 不属于本清单。

## M 核心系统

接管点 `f99644e29e330c30bb822801a86a20de80cac7bd`，共 83 次本地提交，新增 763 项，修改 17 项，删除 0 项。包括代码、文档和已有隔离证据。A 为新增，M 为修改。

### 按时间先后列出的提交

```text
f1964d950639511a936aea363279432003f13d77  docs(global-pc): P00-A.1 verify repository and dependency baselines
758a4e36aa8f09ee94111ef8c632a443c0982bcf  docs(global-pc): P00-A.2 map legacy routes and storage boundaries
33e6460bd98f6821a0e24511d1b97ed1496993ce  test(global-pc): P00-C.1 verify two isolated MySQL instances before application boot
5d38f6b73156af7f3f926034e1e9f197d6519a6c  test(global-pc): P00-C.2 constrain PHP transports and verify website isolation
4689d20d72c47957723c93fa78ad373459aa51a7  test(global-pc): P00-B.1 record mobile contracts and browser baselines
8b2f24e332347907a982dcc1d3a30db6dd192015  test(global-pc): P00-B.2 freeze admin and website behavior with role evidence
512b6dca13e5f765c40cd42c7cdaccbf1dd100b5  test(global-pc): P00-B.3 record performance and recovery baselines
a3bffd6462d56083082c045a9e659648853bdfb8  feat(global-pc): P01-A.1 bind regional processes and verify live database identity
6cd1754724e56af448fe1ff84e3c387c2480d4c2  feat(global-pc): P01-A.2 isolate PC routes sessions and market boundaries
ed37b5debf7e9b17350b1b75b3c4cd16cbc0507b  feat(global-pc): P01-B.1 guard regional migrations and bootstrap clean dictionaries
b2d943071cb10a4b81282a4420191c2500bb893b  feat(global-pc): P01-B.2 enforce market eligibility and verify isolated rollback
08a9180a3c5d42af3570e0ef6ccda059d8d398be  feat(global-pc): P01-C.1 bind regional resources and verify shared inventory locks
2989f7edf22ca03bd96a8eb769b2175a97d5febe  feat(global-pc): P01-C.2 isolate regional workers and recover transactional events
d56bbf32e955de4d32c1407311b71510f5553963  feat(global-pc): P01-C.3 limit PC connections and verify isolated recovery
dfc1769d2f646248a65005b0316be8c4e1ce6d8e  feat(global-pc): P02-A.1 scope admin contexts and preserve domestic navigation
ddd1d8eac2845b1a3a03369b31f215455658347e  feat(global-pc): P02-A.2 isolate international admin login and market lists
ab0fcc8ff6809831cde34ec8221a7e321c2952c3  feat(global-pc): P02-B.1 audit regional grants and issue scoped single-use tickets
ca2015abfa9e9ec298676f02522901273c574893  feat(global-pc): P02-B.2 exchange and revoke scoped admin sessions with audited handoff
1462c40fff141d9b7be05e8de0d80c1f9579fc73  feat(global-pc): P02-C.1 enforce regional permissions and version market settings
b04d7589e3a8416f6f21fb23f3cb6f402dda4e35  feat(global-pc): P02-C.2 secure tab transfers and revocable audit exports
901828874c817fd94eedbe873649e991abc06a6e  feat(global-pc): P03-A.1 validate technical master drafts and version review
ff2a04ce869b242f81227c241001d911c675b628  feat(global-pc): P03-A.2 review, publish and withdraw technical versions atomically
4bf3b34085bd02dd414e95df27b0430910b384b3  feat(global-pc): P03-B.1 review local SKU mappings and preserve regional catalog state
c9f20cfaaec324dea860694a1096c2ffaaf789e4  feat(global-pc): P03-B.2 validate licensed media and approved regional packages
85f16e5a5d1f09ea7968479cac3c20f0d7cb57b5  feat(global-pc): P03-C.1 isolate catalog consumers and preserve withdrawal barriers
c69e45ef4bfc89949bebf775ca94adced664f6ed  feat(global-pc): P03-C.2 reconcile catalog history and guard expired permissions
53143a3f90eb9ab283cc2fb93bcccdf6bb6d93f0  feat(global-pc): P04-A.1 verify regional partners and suspend new supply independently
0510494405643974e19cbdc0ae35fb5663a2ca45  feat(global-pc): P04-A.2 bind reviewed market listings to verified local offers
05820abfd569b00abcace91bea147e9929e191f8  feat(global-pc): P04-B.1 verify domestic terms and approve versioned regional prices
5fa9d8b81b5b43678b671efca9cd409712ea1384  feat(global-pc): P04-B.2 reconcile stock paths and pause scoped resources
e492804042a62c14138ba0112a8d5c85ff17e4c5  feat(global-pc): P04-B.3 bind market calendars and apply shared resource locks
6163feffe634fa93194eaf8f4468c100ae4c111b  feat(global-pc): P04-C.1 resolve availability through one market scoped decision
afdf0ab03a5f4387013003bd0258a47b9a9ade49  feat(global-pc): P04-C.2 share evidence revisions and regional supply cases
9d18d00b8ab98033abd3494ff415e61f7439bcab  feat(global-pc): P05-A.1 record multilingual product navigation
463939f6499dceae91d31ead0d1684ad0516176e  feat(global-pc): P05-A.2 record six service paths and area selector
1947b466b8945328e6c46b4265104489e7cf01d8  feat(global-pc): P05-B.1 record responsive catalog and product details
a73b8434720d12891260500d51d95f2275550c8f  feat(global-pc): P05-B.2 add local service dates and checkout summaries
76effb5691b67db1931afcf380c29023ec6ed8c4  feat(global-pc): P05-C.1 serve approved regional catalogs with scoped pagination
065784a5817efabf78c69a31712a401f46350257  feat(global-pc): P05-C.2 authorize public technical records and withdrawal history
101cb367f79a98cc9c69a64c640d3b94a85d49f4  feat(global-pc): P05-C.3 document publication matrix and visual review
5abfdfc6e56298b31f69169bb160e4598a0728b4  feat(global-pc): P06-A.1 add regional account authentication and single use challenges
06cfa8cc69c5a1c85f375d395943c0b2521fda59  feat(global-pc): P06-A.2 connect scoped customer assets and regional staff views
9587a1fc43ece9688273eb4ca3fe13e063cf84c3  feat(global-pc): P06-B.1 accept scoped inquiries with durable replay and notices
757a0ec77f79f0b740853ebc0a581f4c727b00cd  feat(global-pc): P06-B.2 protect regional inquiry receipts and private attachments
cef47fc013093901601f9385c05993000f08066e  feat(global-pc): P06-B.3 track scoped inquiry followups and public replies
5dc9554c233cea27d23c743f1d4ac6ead29fc9aa  feat(global-pc): P06-C.1 bind a single verified receipt to a formal scene request
dc5da1f85e08dcb7600c77c99fba48d1117cfdc4  feat(global-pc): P06-C.2 separate domestic and international partner applications
adfd8d588506de7a7d83e6251e83a8f24d9035a8  feat(global-pc): P07-A.1 persist isolated advisor facts and versioned turns
696363c8dcc62f004d928a1c4e75635037801773  feat(global-pc): P07-A.2 connect regional advisor conversations and scoped interaction events
d7cc0a18a7671a491f71065735544223a8ff3902  feat(global-pc): P07-B.1 publish and withdraw market specific advisor knowledge
b052a9c5fe63c7cd123c4259db2927df04959075  feat(global-pc): P07-B.2 gate advisor extraction and signed in read tools
c287086a07dcb9507028dbe0b58ab9ee1a07bf43  feat(global-pc): P07-C.1 verify advisor suggestions against current local supply
4457c012ce49ee2d9ef7577b51d9fca9ca1f8d7e  feat(global-pc): P07-C.2 bind reviewed advisor drafts to one local inquiry
a3e2bf4ac03983139851abbb7fdb40030d507cd5  feat(global-pc): P08-A.1 reuse domestic pricing for scoped read only checkout previews
abb047552c902b6f3c65d0e6e7497c4e47d7dade  feat(global-pc): P08-A.2 project owned historical orders with mobile status buckets and scoped administration
3853662cd864e5c5ab229988ab7ff4c22693abd8  feat(global-pc): P08-B.1 store domestic orders and immutable line evidence with a single submission receipt
f4fb40dc1172f5f4e6002611df4ea149fcacb371  feat(global-pc): P08-B.2 serialize co-sold stock and reconcile cancellations with original merchant inventory
c4855bcd400fea3866af7956869668a9df338431  feat(global-pc): P08-B.3 coordinate rental calendars and per unit return inspection with merchant fulfillment
63001a5b72984937480aee2ab1b146517e020d69  feat(global-pc): P08-C.1 freeze approved desktop transfer instructions and separate receipts from funds
7168cb0b68bc0039e2900b52594a705b36bcbf63  feat(global-pc): P08-C.2 connect line claims and verified refund progress to existing customer after sales
678f2b31c2beed33e26dda5a64fa05bf383e81db  feat(global-pc): P09-A.1 bound international minor units and decimal storage by market currency
1a9940b968ef962f43402ee2405f9bbe4b18aea8  feat(global-pc): P09-A.2 bind international orders and reservations to approved market contracts
eb33abf4b89dd31a3e6615e7d30df048b3b31cd5  feat(global-pc): P09-A.3 separate bank notices from account approval and independent fund review
8617de29d82417cc67f1b0bb6e9b3e0ff79bdaea  feat(global-pc): P09-B.1 freeze distinct contract charges before asynchronous gateway dispatch
0d78d7f1a0ef1bfa8c1c7c9a8cd8127030fda861  feat(global-pc): P09-B.2 authenticate raw settlement events and deduplicate captured funds
1c9ee10370e5425f8e0fa127725c3741b8184813  feat(global-pc): P09-B.3 reserve refunds against original receipts and reconcile contract statements
ac068553fea504b36218bf4fd2428c3c8092e0c9  feat(global-pc): P09-C.1 guard physical dispatch and track individual rental returns
4cf4d347157d51b3350e64ff8a526a3f6b5ed398  feat(global-pc): P09-C.2 reconcile partner statements and preserve adjustments by currency
21c8844d75a2fea12be559a9b6e545888cf6ec3e  feat(global-pc): P10-A.1 connect scoped project requests and signed quote decisions
b4e7e206eb2102b51fbd8feff04ee84f19aa8076  feat(global-pc): P10-A.2 bind reservation groups and independent commercial review to accepted quotes
a9d78f9529808de977d536c33e5251cf332e2c70  feat(global-pc): P10-A.3 convert signed quotes to linked projects and order snapshots atomically
239e4c66f5f4f8242d9d66939e7fefe9e25bd3c7  feat(global-pc): P10-B.1 separate device ownership licensing and skill compatibility decisions
a1093d09ff23a00502eaa54dacbec994f1efb2b3  feat(global-pc): P10-B.2 connect licensed skill orders and single use manual package delivery
1d3e17330298e5a309054d037c28379a67b4a3d2  feat(global-pc): P10-B.3 retain skill histories and stop grants on refunds or ownership disputes
50506e3bd36356e59f26cbebadec82745daa8a4f  feat(global-pc): P10-C.1 scope field tickets and staff assignments to service markets
2799b72896fa232efc64bf8e093f752d59d153df  feat(global-pc): P10-C.2 bind project acceptance changes and closure to reviewed evidence
6227025047e34f6ad888f77a584e79f50729321e  feat(global-pc): P11-A.1 publish scoped original currency metric snapshots
613b09bc53250ccedaccc1cc35f14b4a6f66c6f0  feat(global-pc): P11-A.2 show authorized HQ projections without live cross-region queries
eba98486f345baf7b729a4fa86b4b5dc85f35747  docs(global-pc): P11-B.1 map legacy administration operations and retention responsibilities
b829b7aa549db2c10b29db1a0d46baa70aacb6a6  feat(global-pc): P11-B.2 reconcile scoped synthetic lead snapshots and immutable history
96242b8cab3b4b1f8c9c20bbb3e8ffeabe35b655  feat(global-pc): P11-B.3 fence legacy intake and preserve writer epochs through handover
d469347dad6e2c026e1ea080281fe4bd457804aa  feat(global-pc): P11-C.1 enforce per-capability retirement and restricted archive access
本报告所在提交  feat(global-pc): P11-C.2 keep site startup and isolated recovery independent after handover
```

### 相对接管点的路径

```text
M  docs/global-pc/06-ACCEPTANCE-PROGRESS.md
A  docs/global-pc/co-sell.md
A  docs/global-pc/development-changes.md
A  docs/global-pc/DEVELOPMENT-HANDOFF.md
A  docs/global-pc/development-interfaces.md
A  docs/global-pc/development-schema.md
A  docs/global-pc/development-status.md
A  docs/global-pc/evidence/admin-access/access.json
A  docs/global-pc/evidence/admin-access/admin.json
A  docs/global-pc/evidence/admin-access/all-account.jpg
A  docs/global-pc/evidence/admin-access/all-catalog-products.jpg
A  docs/global-pc/evidence/admin-access/all-customers.jpg
A  docs/global-pc/evidence/admin-access/all-dashboard.jpg
A  docs/global-pc/evidence/admin-access/all-login.jpg
A  docs/global-pc/evidence/admin-access/all-reporting-sales.jpg
A  docs/global-pc/evidence/admin-access/all-sales-orders.jpg
A  docs/global-pc/evidence/admin-access/authorized-1024.jpg
A  docs/global-pc/evidence/admin-access/authorized-1440.jpg
A  docs/global-pc/evidence/admin-access/authorized-375.jpg
A  docs/global-pc/evidence/admin-access/authorized-720.jpg
A  docs/global-pc/evidence/admin-access/ordinary-dashboard.jpg
A  docs/global-pc/evidence/admin-access/ordinary-login.jpg
A  docs/global-pc/evidence/admin-boundaries/audit.jpg
A  docs/global-pc/evidence/admin-boundaries/exports.json
A  docs/global-pc/evidence/admin-boundaries/guards.json
A  docs/global-pc/evidence/admin-boundaries/matrix.json
A  docs/global-pc/evidence/admin-boundaries/offline.jpg
A  docs/global-pc/evidence/admin-boundaries/queued.jpg
A  docs/global-pc/evidence/admin-boundaries/ready.jpg
A  docs/global-pc/evidence/admin-boundaries/registry.json
A  docs/global-pc/evidence/admin-boundaries/reverse.jpg
A  docs/global-pc/evidence/admin-boundaries/revoked.jpg
A  docs/global-pc/evidence/admin-boundaries/rolled-back.jpg
A  docs/global-pc/evidence/admin-boundaries/settings-en.jpg
A  docs/global-pc/evidence/admin-boundaries/settings-ja.jpg
A  docs/global-pc/evidence/admin-boundaries/settings-zh_CN.jpg
A  docs/global-pc/evidence/admin-boundaries/source.jpg
A  docs/global-pc/evidence/admin-boundaries/tabs.json
A  docs/global-pc/evidence/admin-boundaries/target.jpg
A  docs/global-pc/evidence/admin-boundaries/written.jpg
A  docs/global-pc/evidence/admin-exchange/cookies.json
A  docs/global-pc/evidence/admin-exchange/exchange.json
A  docs/global-pc/evidence/admin-exchange/forward.jpg
A  docs/global-pc/evidence/admin-exchange/guards.json
A  docs/global-pc/evidence/admin-exchange/manager.jpg
A  docs/global-pc/evidence/admin-exchange/reverse.jpg
A  docs/global-pc/evidence/admin-grants/grants.json
A  docs/global-pc/evidence/admin-grants/guards.json
A  docs/global-pc/evidence/admin-grants/review.jpg
A  docs/global-pc/evidence/admin-grid/candidate-all-back.jpg
A  docs/global-pc/evidence/admin-grid/candidate-all-grid.jpg
A  docs/global-pc/evidence/admin-grid/candidate-all-home.jpg
A  docs/global-pc/evidence/admin-grid/candidate-ordinary-home.jpg
A  docs/global-pc/evidence/admin-grid/candidate.json
A  docs/global-pc/evidence/admin-grid/compare.json
A  docs/global-pc/evidence/admin-grid/original-all-back.jpg
A  docs/global-pc/evidence/admin-grid/original-all-grid.jpg
A  docs/global-pc/evidence/admin-grid/original-all-home.jpg
A  docs/global-pc/evidence/admin-grid/original-ordinary-home.jpg
A  docs/global-pc/evidence/admin-grid/original.json
A  docs/global-pc/evidence/admin-matrix/audit.jpg
A  docs/global-pc/evidence/admin-matrix/grant-replay.json
A  docs/global-pc/evidence/admin-matrix/guards.json
A  docs/global-pc/evidence/admin-matrix/matrix.json
A  docs/global-pc/evidence/admin-matrix/registry.json
A  docs/global-pc/evidence/admin-matrix/settings-en.jpg
A  docs/global-pc/evidence/admin-matrix/settings-ja.jpg
A  docs/global-pc/evidence/admin-matrix/settings-zh_CN.jpg
A  docs/global-pc/evidence/admin-shell/agent.jpg
A  docs/global-pc/evidence/admin-shell/expired.jpg
A  docs/global-pc/evidence/admin-shell/manager-1024.jpg
A  docs/global-pc/evidence/admin-shell/manager-1440.jpg
A  docs/global-pc/evidence/admin-shell/manager-375.jpg
A  docs/global-pc/evidence/admin-shell/manager-720.jpg
A  docs/global-pc/evidence/admin-shell/shell.json
A  docs/global-pc/evidence/admin/admin.json
A  docs/global-pc/evidence/admin/all-account.jpg
A  docs/global-pc/evidence/admin/all-catalog-products.jpg
A  docs/global-pc/evidence/admin/all-customers.jpg
A  docs/global-pc/evidence/admin/all-dashboard.jpg
A  docs/global-pc/evidence/admin/all-login.jpg
A  docs/global-pc/evidence/admin/all-reporting-sales.jpg
A  docs/global-pc/evidence/admin/all-sales-orders.jpg
A  docs/global-pc/evidence/admin/customer-evidence.json
A  docs/global-pc/evidence/admin/earlier-attempts.json
A  docs/global-pc/evidence/admin/ordinary-dashboard.jpg
A  docs/global-pc/evidence/admin/ordinary-login.jpg
A  docs/global-pc/evidence/admin/pest.json
A  docs/global-pc/evidence/admin/role.json
A  docs/global-pc/evidence/admin/schema.json
A  docs/global-pc/evidence/catalog-assets/assets.json
A  docs/global-pc/evidence/catalog-assets/control.json
A  docs/global-pc/evidence/catalog-links/links.json
A  docs/global-pc/evidence/catalog-links/registry.json
A  docs/global-pc/evidence/catalog-publication/author.jpg
A  docs/global-pc/evidence/catalog-publication/comparison.jpg
A  docs/global-pc/evidence/catalog-publication/publication.json
A  docs/global-pc/evidence/catalog-publication/registry.json
A  docs/global-pc/evidence/catalog-publication/review.jpg
A  docs/global-pc/evidence/catalog-publication/withdrawn.jpg
A  docs/global-pc/evidence/catalog-recovery/legacy-website.json
A  docs/global-pc/evidence/catalog-recovery/recovery.json
A  docs/global-pc/evidence/catalog-registry/payload.json
A  docs/global-pc/evidence/catalog-registry/registry.json
A  docs/global-pc/evidence/catalog-stream/preflight.json
A  docs/global-pc/evidence/catalog-stream/stream.json
A  docs/global-pc/evidence/entry/direct.json
A  docs/global-pc/evidence/entry/integrated.json
A  docs/global-pc/evidence/events/cn.json
A  docs/global-pc/evidence/events/intl.json
A  docs/global-pc/evidence/events/recovery.json
A  docs/global-pc/evidence/events/rollback.json
A  docs/global-pc/evidence/identity/cn.json
A  docs/global-pc/evidence/identity/intl.json
A  docs/global-pc/evidence/load/first.json
A  docs/global-pc/evidence/load/initial.json
A  docs/global-pc/evidence/load/inventory.json
A  docs/global-pc/evidence/load/profile.json
A  docs/global-pc/evidence/load/schema.json
A  docs/global-pc/evidence/load/window-1.json
A  docs/global-pc/evidence/load/window-2.json
A  docs/global-pc/evidence/load/window-3.json
A  docs/global-pc/evidence/market-listings/cn-review-zh_CN.jpg
A  docs/global-pc/evidence/market-listings/cn-source.jpg
A  docs/global-pc/evidence/market-listings/cn-stop.jpg
A  docs/global-pc/evidence/market-listings/gates.json
A  docs/global-pc/evidence/market-listings/intl-review-en.jpg
A  docs/global-pc/evidence/market-listings/intl-review-ja.jpg
A  docs/global-pc/evidence/market-listings/intl-source.jpg
A  docs/global-pc/evidence/market-listings/listings.json
A  docs/global-pc/evidence/market-pricing/cn-read-only.jpg
A  docs/global-pc/evidence/market-pricing/domestic-assertions.json
A  docs/global-pc/evidence/market-pricing/gates.json
A  docs/global-pc/evidence/market-pricing/jpy-active.jpg
A  docs/global-pc/evidence/market-pricing/pricing.json
A  docs/global-pc/evidence/market-pricing/usd-review.jpg
A  docs/global-pc/evidence/market-stock/cn-available.jpg
A  docs/global-pc/evidence/market-stock/cn-paused.jpg
A  docs/global-pc/evidence/market-stock/gates.json
A  docs/global-pc/evidence/market-stock/intl-available.jpg
A  docs/global-pc/evidence/market-stock/intl-paused.jpg
A  docs/global-pc/evidence/market-stock/stock.json
A  docs/global-pc/evidence/markets/cn.json
A  docs/global-pc/evidence/markets/intl.json
A  docs/global-pc/evidence/markets/rollback.json
A  docs/global-pc/evidence/markets/samples.json
A  docs/global-pc/evidence/mobile/client-tests.json
A  docs/global-pc/evidence/mobile/h5-guest.jpg
A  docs/global-pc/evidence/mobile/h5-login.jpg
A  docs/global-pc/evidence/mobile/h5-rent.jpg
A  docs/global-pc/evidence/mobile/h5-request.jpg
A  docs/global-pc/evidence/mobile/h5-signed-in.jpg
A  docs/global-pc/evidence/mobile/h5.json
A  docs/global-pc/evidence/mobile/http.json
A  docs/global-pc/evidence/mobile/offline.jpg
A  docs/global-pc/evidence/mobile/old-schema.json
A  docs/global-pc/evidence/mobile/pest.json
A  docs/global-pc/evidence/P00-A.1.md
A  docs/global-pc/evidence/P00-A.2.md
A  docs/global-pc/evidence/P00-B.1.md
A  docs/global-pc/evidence/P00-B.2.md
A  docs/global-pc/evidence/P00-B.3.md
A  docs/global-pc/evidence/P00-C.1-preflight.json
A  docs/global-pc/evidence/P00-C.1.md
A  docs/global-pc/evidence/P00-C.2-outbound.json
A  docs/global-pc/evidence/P00-C.2.md
A  docs/global-pc/evidence/P01-A.1.md
A  docs/global-pc/evidence/P01-A.2.md
A  docs/global-pc/evidence/P01-B.1.md
A  docs/global-pc/evidence/P01-B.2.md
A  docs/global-pc/evidence/P01-C.1.md
A  docs/global-pc/evidence/P01-C.2.md
A  docs/global-pc/evidence/P01-C.3.md
A  docs/global-pc/evidence/P02-A.1.md
A  docs/global-pc/evidence/P02-A.2.md
A  docs/global-pc/evidence/P02-B.1.md
A  docs/global-pc/evidence/P02-B.2.md
A  docs/global-pc/evidence/P02-C.1.md
A  docs/global-pc/evidence/P02-C.2.md
A  docs/global-pc/evidence/P03-A.1.md
A  docs/global-pc/evidence/P03-A.2.md
A  docs/global-pc/evidence/P03-B.1.md
A  docs/global-pc/evidence/P03-B.2.md
A  docs/global-pc/evidence/P03-C.1.md
A  docs/global-pc/evidence/P03-C.2.md
A  docs/global-pc/evidence/P04-A.1.md
A  docs/global-pc/evidence/P04-A.2.md
A  docs/global-pc/evidence/P04-B.1.md
A  docs/global-pc/evidence/P04-B.2.md
A  docs/global-pc/evidence/P04-B.3.md
A  docs/global-pc/evidence/P04-C.1.md
A  docs/global-pc/evidence/P04-C.2.md
A  docs/global-pc/evidence/P05-A.1.md
A  docs/global-pc/evidence/P05-A.2.md
A  docs/global-pc/evidence/P05-B.1.md
A  docs/global-pc/evidence/P05-B.2.md
A  docs/global-pc/evidence/P05-C.1.md
A  docs/global-pc/evidence/P05-C.2.md
A  docs/global-pc/evidence/P05-C.3.md
A  docs/global-pc/evidence/P05-visual-review.md
A  docs/global-pc/evidence/P06-A.1.md
A  docs/global-pc/evidence/P06-A.2.md
A  docs/global-pc/evidence/P06-B.1.md
A  docs/global-pc/evidence/P06-B.2.md
A  docs/global-pc/evidence/P06-B.3.md
A  docs/global-pc/evidence/P06-C.1.md
A  docs/global-pc/evidence/P06-C.2.md
A  docs/global-pc/evidence/P07-A.1.md
A  docs/global-pc/evidence/P07-A.2.md
A  docs/global-pc/evidence/P07-B.1.md
A  docs/global-pc/evidence/P07-B.2.md
A  docs/global-pc/evidence/P07-C.1.md
A  docs/global-pc/evidence/P07-C.2.md
A  docs/global-pc/evidence/P08-A.1.md
A  docs/global-pc/evidence/P08-A.2.md
A  docs/global-pc/evidence/P08-B.1.md
A  docs/global-pc/evidence/P08-B.2.md
A  docs/global-pc/evidence/P08-B.3.md
A  docs/global-pc/evidence/P08-C.1.md
A  docs/global-pc/evidence/P08-C.2.md
A  docs/global-pc/evidence/P09-A.1.md
A  docs/global-pc/evidence/P09-A.2.md
A  docs/global-pc/evidence/P09-A.3.md
A  docs/global-pc/evidence/P09-B.1.md
A  docs/global-pc/evidence/P09-B.2.md
A  docs/global-pc/evidence/P09-B.3.md
A  docs/global-pc/evidence/P09-C.1.md
A  docs/global-pc/evidence/P09-C.2.md
A  docs/global-pc/evidence/P10-A.1.md
A  docs/global-pc/evidence/P10-A.2.md
A  docs/global-pc/evidence/P10-A.3.md
A  docs/global-pc/evidence/P10-B.1.md
A  docs/global-pc/evidence/P10-B.2.md
A  docs/global-pc/evidence/P10-B.3.md
A  docs/global-pc/evidence/P10-C.1.md
A  docs/global-pc/evidence/P10-C.2.md
A  docs/global-pc/evidence/P11-A.1.md
A  docs/global-pc/evidence/P11-A.2.md
A  docs/global-pc/evidence/P11-B.1.md
A  docs/global-pc/evidence/P11-B.2.md
A  docs/global-pc/evidence/P11-B.3.md
A  docs/global-pc/evidence/P11-C.1.md
A  docs/global-pc/evidence/P11-C.2.md
A  docs/global-pc/evidence/partner-coverage/domestic-coverage.jpg
A  docs/global-pc/evidence/partner-coverage/gates.json
A  docs/global-pc/evidence/partner-coverage/intl-approval.jpg
A  docs/global-pc/evidence/partner-coverage/intl-coverage.jpg
A  docs/global-pc/evidence/partner-coverage/intl-paused-en.jpg
A  docs/global-pc/evidence/partner-coverage/intl-paused-ja.jpg
A  docs/global-pc/evidence/partner-coverage/intl-paused-zh_CN.jpg
A  docs/global-pc/evidence/partner-coverage/partners.json
A  docs/global-pc/evidence/recovery/comparison.json
A  docs/global-pc/evidence/recovery/entry.json
A  docs/global-pc/evidence/recovery/first.json
A  docs/global-pc/evidence/recovery/initial.json
A  docs/global-pc/evidence/recovery/isolation.json
A  docs/global-pc/evidence/recovery/profile.json
A  docs/global-pc/evidence/recovery/rejected-profile.json
A  docs/global-pc/evidence/recovery/rejected-window-3.json
A  docs/global-pc/evidence/recovery/restoration.json
A  docs/global-pc/evidence/recovery/rollback.json
A  docs/global-pc/evidence/recovery/window-1.json
A  docs/global-pc/evidence/recovery/window-2.json
A  docs/global-pc/evidence/recovery/window-3.json
A  docs/global-pc/evidence/resources/checks.json
A  docs/global-pc/evidence/resources/comparison.json
A  docs/global-pc/evidence/resources/entry.json
A  docs/global-pc/evidence/resources/first.json
A  docs/global-pc/evidence/resources/initial.json
A  docs/global-pc/evidence/resources/inventory.json
A  docs/global-pc/evidence/resources/profile.json
A  docs/global-pc/evidence/resources/window-1.json
A  docs/global-pc/evidence/resources/window-2.json
A  docs/global-pc/evidence/resources/window-3.json
A  docs/global-pc/evidence/schema/cn.json
A  docs/global-pc/evidence/schema/intl.json
A  docs/global-pc/evidence/schema/regression.json
A  docs/global-pc/evidence/schema/replay.json
A  docs/global-pc/evidence/staff-load/compare.json
A  docs/global-pc/evidence/staff-load/first.json
A  docs/global-pc/evidence/staff-load/initial.json
A  docs/global-pc/evidence/staff-load/profile.json
A  docs/global-pc/evidence/staff-load/staff.json
A  docs/global-pc/evidence/staff-load/window-1.json
A  docs/global-pc/evidence/staff-load/window-2.json
A  docs/global-pc/evidence/staff-load/window-3.json
A  docs/global-pc/field-service.md
A  docs/global-pc/fixtures/availability-v1.json
A  docs/global-pc/hq-subscriptions.md
A  docs/global-pc/international-money.md
A  docs/global-pc/legacy-continuity.md
A  docs/global-pc/legacy-migration.md
A  docs/global-pc/legacy-retirement.md
A  docs/global-pc/legacy-writer.md
A  docs/global-pc/regional-admin.md
A  docs/global-pc/regional-advisor.md
A  docs/global-pc/regional-catalog.md
A  docs/global-pc/regional-events.md
A  docs/global-pc/regional-listings.md
A  docs/global-pc/regional-metrics.md
A  docs/global-pc/regional-partners.md
A  docs/global-pc/regional-pricing.md
A  docs/global-pc/regional-runtime.md
A  docs/global-pc/regional-schema.md
A  docs/global-pc/regional-stock.md
A  docs/global-pc/skill-recovery.md
A  my-bagisto-store/bootstrap/region-admin-exports.php
A  my-bagisto-store/bootstrap/region-admin-manage.php
A  my-bagisto-store/bootstrap/region-admin-revoke.php
A  my-bagisto-store/bootstrap/region-admin.php
A  my-bagisto-store/bootstrap/region-catalog-asset.php
A  my-bagisto-store/bootstrap/region-catalog-draft.php
A  my-bagisto-store/bootstrap/region-catalog-internal.php
A  my-bagisto-store/bootstrap/region-catalog-map.php
A  my-bagisto-store/bootstrap/region-catalog-worker.php
A  my-bagisto-store/bootstrap/region-events.php
A  my-bagisto-store/bootstrap/region-hq.php
A  my-bagisto-store/bootstrap/region-http.php
A  my-bagisto-store/bootstrap/region-market-record.php
A  my-bagisto-store/bootstrap/region-metrics-internal.php
A  my-bagisto-store/bootstrap/region-metrics.php
A  my-bagisto-store/bootstrap/region-migration.php
A  my-bagisto-store/bootstrap/region-partner-record.php
A  my-bagisto-store/bootstrap/region-payment-hook.php
A  my-bagisto-store/bootstrap/region-payment-worker.php
A  my-bagisto-store/bootstrap/region-pc-scan.php
A  my-bagisto-store/bootstrap/region-pc-verification.php
A  my-bagisto-store/bootstrap/region-reconcile.php
A  my-bagisto-store/bootstrap/region-schema.php
A  my-bagisto-store/bootstrap/region-staff-internal.php
A  my-bagisto-store/bootstrap/region-writer.php
M  my-bagisto-store/config/admin_route_permissions.php
A  my-bagisto-store/config/admin.php
A  my-bagisto-store/config/pc.php
M  my-bagisto-store/packages/Webkul/Admin/src/Config/acl.php
M  my-bagisto-store/packages/Webkul/Admin/src/Config/menu.php
A  my-bagisto-store/packages/Webkul/Admin/src/DataGrids/Regional/MarketDataGrid.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/AdvisorKnowledgeController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/AdvisorPolicyController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/CommitmentController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/ContextController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/CustomerController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/ExchangeController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/ExportController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/FieldServiceController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/FinanceController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/FulfillmentController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/GrantController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/HeadquartersController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/InquiryController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/InternationalClaimController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/ListingController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/MarketsController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/MasterController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/MigrationController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/PartnerApplicationController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/PartnerController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/ProjectReviewController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/ProposalController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/RefundController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/RegionalOrderController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/ResourceController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/RunsMarketDesk.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/RunsRegionalOperation.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/SettlementController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/SkillLicenseController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Controllers/Regional/WorkspaceController.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Middleware/RegionalApiSession.php
A  my-bagisto-store/packages/Webkul/Admin/src/Http/Middleware/RegionalAuthorization.php
M  my-bagisto-store/packages/Webkul/Admin/src/Providers/AdminServiceProvider.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/lang/en/regional.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/lang/ja/regional.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/lang/zh_CN/regional.php
M  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/components/layouts/header/index.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/components/layouts/header/region.blade.php
M  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/components/layouts/index.blade.php
M  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/dashboard/index.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/advisor-knowledge-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/advisor-tools-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/closed.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/cooperations-index-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/customers.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/finance-accounts-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/finance-cases-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/finance-payments-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/fulfillments-index-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/grants.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/headquarters.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/home.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/inquiries-index-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/listings.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/login.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/marketdesk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/markets.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/masters.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/migration-index-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/orders-index-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/partners.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/policies.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/refunds-claims-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/review-panel-style.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/scene-commitments-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/scene-requests-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/scope.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/service-projects-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/service-reviews-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/service-tickets-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/settlements-index-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/skills-decisions-desk.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Resources/views/regional/switch.blade.php
A  my-bagisto-store/packages/Webkul/Admin/src/Routes/regional.php
A  my-bagisto-store/packages/Webkul/Admin/src/Routes/workspace.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminAccess.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminAudit.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminExchange.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminExports.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminExportWorker.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminGrants.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminHttp.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminInstallation.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminMarketFeatures.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminProvisioning.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminRevocations.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminSessions.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminTickets.php
A  my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/BusinessScope.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalBaseline.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000001_create_regional_runtime.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000002_create_admin_region_access.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000003_create_admin_region_transfers.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000004_create_admin_switch_sessions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000005_create_admin_audit_exports.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000006_create_master_releases.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000007_create_master_records.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000008_create_catalog_sync_cursors.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000009_create_catalog_release_decisions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000010_create_local_catalog_links.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000011_create_catalog_asset_receipts.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000012_create_catalog_inbox.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000013_create_partner_coverage.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000014_create_merchant_partner_links.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000015_create_regional_partners.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000016_create_market_listings.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000017_create_offer_prices.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000018_create_market_resource_pauses.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000019_create_market_calendars.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000020_create_catalog_aliases.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000021_create_pc_identity.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000022_create_pc_assets.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000023_create_pc_inquiries.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000024_create_pc_proofs.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000025_create_pc_followups.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000026_create_pc_conversions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000027_create_pc_cooperation.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000028_create_pc_advisor.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000029_create_pc_advisor_events.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000030_create_advisor_knowledge.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000031_create_advisor_tools.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000032_create_advisor_receipts.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000033_create_pc_orders.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000034_create_pc_cancellations.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000035_create_pc_rentals.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000036_create_pc_transfers.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000037_create_pc_claims.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000038_create_intl_orders.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000039_create_intl_funds.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000040_create_intl_gateway.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000041_create_intl_refunds.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000042_create_intl_delivery.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000043_create_intl_settlements.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000044_create_pc_quotes.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000045_create_pc_reservations.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000046_create_pc_projects.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000047_create_pc_skills.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000048_create_pc_packages.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000049_create_pc_skill_safety.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000050_create_pc_services.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000051_create_pc_project_actions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000052_create_region_metrics.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000053_create_hq_summary.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000054_create_pc_migration.php
A  my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000055_create_pc_writer.php
M  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/API/TobOrderController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/AccountController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/AdvisorController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/CancelOrderController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/CatalogController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/CheckoutController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/ContextController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/ConversionController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/CustomerController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/InquiryController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/OrderClaimController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/OrderPaymentController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/PcAction.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/ProjectActionController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/ProjectOrderController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/ProjectQuoteController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/ProofController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/ServiceTicketController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/SkillAccessController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/SkillPackageController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/Pc/SupplyController.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Middleware/PcBoundary.php
A  my-bagisto-store/packages/Webkul/Shop/src/Http/Middleware/PcSession.php
M  my-bagisto-store/packages/Webkul/Shop/src/Providers/EventServiceProvider.php
M  my-bagisto-store/packages/Webkul/Shop/src/Providers/ShopServiceProvider.php
A  my-bagisto-store/packages/Webkul/Shop/src/Routes/pc.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorFacts.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorHandoff.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorInteraction.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorKnowledge.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorModel.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorQuestions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorSupply.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/AdvisorTools.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Ai/Regional/RegionalAdvisor.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogAssetFiles.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogAssets.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogAuthority.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogChannel.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogConsumer.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogEvent.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogFeed.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogFields.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogInternal.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogPublication.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/CatalogTransport.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/LocalCatalog.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/LocalProduct.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/MasterDirectory.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/MasterDrafts.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/MasterPayload.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/MasterPublication.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Catalog/PublicCatalog.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Inquiries/CooperationIntake.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Inquiries/InquiryClaim.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Inquiries/InquiryDesk.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Inquiries/RegionalRequests.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/Availability.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/DomesticPrice.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/ListingActions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/ListingDesk.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/MarketCalendar.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/MarketCeiling.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/MarketIntake.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/MarketProduct.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PartnerCoverage.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PartnerDecisions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PartnerDesk.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PartnerEvidence.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PartnerRules.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PriceBook.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PricingTerms.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PublicSupply.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/RentalWindow.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/ResourceDesk.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/StockSource.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Market/SupplySource.php
M  my-bagisto-store/packages/Webkul/Shop/src/Services/Merchant/MerchantTenantService.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/AccountAccess.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/CustomerAssets.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/CustomerOrders.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/CustomerRecords.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/BankReview.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/DeliveryDesk.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/DeliveryUnits.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/GatewayInbox.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/GatewayTransport.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/GatewayWorker.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/InternationalClaims.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/InternationalOrder.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/InternationalPayment.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/InternationalPricing.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/LocalMoney.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/MarketContract.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/MoneyBook.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/PartnerBill.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/PaymentAccount.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/RefundOrder.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/International/StatementMatching.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Migration/LegacyLead.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Migration/MigrationBatches.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Migration/WriterFence.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Migration/WriterTransfer.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/CheckoutPolicy.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticAfterSales.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticCheckout.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticEngine.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticMethods.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticPayment.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticPricing.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/OrderGrouping.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/OrderLedger.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/PreviewBook.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/RentalAllocations.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/SharedInventory.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/PcIdentity.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/PrivateProof.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/FieldDispatch.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/MarketOrderWriter.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/MarketProposal.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectActions.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectCommercial.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectDetails.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectEvidence.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectHolds.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectOrders.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectQuotes.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectReview.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProjectScope.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ProposalDesk.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Projects/ServiceTickets.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/Headquarters.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/MetricChannel.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/MetricFacts.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/MetricInternal.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/MetricPolicy.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/MetricSnapshots.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/MetricSubscription.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Reporting/MetricTransport.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/DeviceRights.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/ManualDelivery.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/SkillAccess.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/SkillLicenses.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/SkillPurchase.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/SkillRecovery.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/SkillRights.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/Deployment.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/MarketDirectory.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/PcCursor.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/PcResponse.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionAdmission.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalCommand.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalConsumer.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalDatabase.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalDictionary.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalEventPolicy.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalEvents.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalFailure.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalFiles.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalLog.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalModules.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalResources.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalSchema.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalWake.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionHttp.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionRuntime.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/StaffChannel.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/StaffInternal.php
A  my-bagisto-store/packages/Webkul/Shop/src/Services/Region/StaffTransport.php
M  my-bagisto-store/packages/Webkul/Shop/src/Services/Scenes/SceneAttachmentService.php
M  my-bagisto-store/packages/Webkul/Shop/src/Services/Scenes/SceneCommercialService.php
M  my-bagisto-store/packages/Webkul/Shop/src/Services/Scenes/SceneOrderWriter.php
M  my-bagisto-store/packages/Webkul/Shop/src/Services/Scenes/SceneProposalService.php
M  my-bagisto-store/packages/Webkul/Shop/src/Services/Scenes/SceneReservationService.php
A  my-bagisto-store/qa/global-pc/admin-access-fixture.php
A  my-bagisto-store/qa/global-pc/admin-access.mjs
A  my-bagisto-store/qa/global-pc/admin-exchange.mjs
A  my-bagisto-store/qa/global-pc/admin-exports.mjs
A  my-bagisto-store/qa/global-pc/admin-grants.mjs
A  my-bagisto-store/qa/global-pc/admin-grid.mjs
A  my-bagisto-store/qa/global-pc/admin-matrix.mjs
A  my-bagisto-store/qa/global-pc/admin-pressure.mjs
A  my-bagisto-store/qa/global-pc/admin-shell.mjs
A  my-bagisto-store/qa/global-pc/admin-tabs.mjs
A  my-bagisto-store/qa/global-pc/admin-tools.mjs
A  my-bagisto-store/qa/global-pc/admin.mjs
A  my-bagisto-store/qa/global-pc/admin.php
A  my-bagisto-store/qa/global-pc/backend.mjs
A  my-bagisto-store/qa/global-pc/baseline.mjs
A  my-bagisto-store/qa/global-pc/browser.mjs
A  my-bagisto-store/qa/global-pc/build-h5.mjs
A  my-bagisto-store/qa/global-pc/catalog-access.php
A  my-bagisto-store/qa/global-pc/catalog-asset.php
A  my-bagisto-store/qa/global-pc/catalog-assets.mjs
A  my-bagisto-store/qa/global-pc/catalog-bridge.mjs
A  my-bagisto-store/qa/global-pc/catalog-draft.php
A  my-bagisto-store/qa/global-pc/catalog-fault.php
A  my-bagisto-store/qa/global-pc/catalog-links.mjs
A  my-bagisto-store/qa/global-pc/catalog-map.php
A  my-bagisto-store/qa/global-pc/catalog-media.mjs
A  my-bagisto-store/qa/global-pc/catalog-observe.php
A  my-bagisto-store/qa/global-pc/catalog-payload.php
A  my-bagisto-store/qa/global-pc/catalog-proof.php
A  my-bagisto-store/qa/global-pc/catalog-publication.mjs
A  my-bagisto-store/qa/global-pc/catalog-recovery.mjs
A  my-bagisto-store/qa/global-pc/catalog-registry.mjs
A  my-bagisto-store/qa/global-pc/catalog-site.mjs
A  my-bagisto-store/qa/global-pc/catalog-stream.mjs
A  my-bagisto-store/qa/global-pc/catalog-stream.php
A  my-bagisto-store/qa/global-pc/catalog-tools.mjs
A  my-bagisto-store/qa/global-pc/checkpoint.php
A  my-bagisto-store/qa/global-pc/child.mjs
A  my-bagisto-store/qa/global-pc/co-sell.mjs
A  my-bagisto-store/qa/global-pc/compare-admin.mjs
A  my-bagisto-store/qa/global-pc/compare-load.mjs
A  my-bagisto-store/qa/global-pc/compare-load.test.mjs
A  my-bagisto-store/qa/global-pc/compare-mobile.mjs
A  my-bagisto-store/qa/global-pc/customer-evidence.php
A  my-bagisto-store/qa/global-pc/deploy.php
A  my-bagisto-store/qa/global-pc/entry-fixture.php
A  my-bagisto-store/qa/global-pc/entry.mjs
A  my-bagisto-store/qa/global-pc/events.mjs
A  my-bagisto-store/qa/global-pc/events.php
A  my-bagisto-store/qa/global-pc/fault.php
A  my-bagisto-store/qa/global-pc/fixtures.php
A  my-bagisto-store/qa/global-pc/gateway.mjs
A  my-bagisto-store/qa/global-pc/grid-fixture.php
A  my-bagisto-store/qa/global-pc/guard.php
A  my-bagisto-store/qa/global-pc/h5.mjs
A  my-bagisto-store/qa/global-pc/hold.php
A  my-bagisto-store/qa/global-pc/identity.mjs
A  my-bagisto-store/qa/global-pc/lab.mjs
A  my-bagisto-store/qa/global-pc/laravel.php
A  my-bagisto-store/qa/global-pc/listings-fixture.php
A  my-bagisto-store/qa/global-pc/listings.mjs
A  my-bagisto-store/qa/global-pc/LOAD.md
A  my-bagisto-store/qa/global-pc/load.mjs
A  my-bagisto-store/qa/global-pc/local-money-cases.php
A  my-bagisto-store/qa/global-pc/market-fixture.php
A  my-bagisto-store/qa/global-pc/market-record.php
A  my-bagisto-store/qa/global-pc/market-tools.mjs
A  my-bagisto-store/qa/global-pc/markets.mjs
A  my-bagisto-store/qa/global-pc/migrate.php
A  my-bagisto-store/qa/global-pc/MOBILE.md
A  my-bagisto-store/qa/global-pc/mobile.mjs
A  my-bagisto-store/qa/global-pc/outbound.test.mjs
A  my-bagisto-store/qa/global-pc/pair.mjs
A  my-bagisto-store/qa/global-pc/partner-access.php
A  my-bagisto-store/qa/global-pc/partner-fixture.php
A  my-bagisto-store/qa/global-pc/partner-layout.mjs
A  my-bagisto-store/qa/global-pc/partner-record.php
A  my-bagisto-store/qa/global-pc/partners.mjs
A  my-bagisto-store/qa/global-pc/pest-bootstrap.php
A  my-bagisto-store/qa/global-pc/pest.mjs
A  my-bagisto-store/qa/global-pc/policy-registry.php
A  my-bagisto-store/qa/global-pc/portals.mjs
A  my-bagisto-store/qa/global-pc/preflight.php
A  my-bagisto-store/qa/global-pc/preflight.test.mjs
A  my-bagisto-store/qa/global-pc/previous.mjs
A  my-bagisto-store/qa/global-pc/price-access.php
A  my-bagisto-store/qa/global-pc/price-caption.mjs
A  my-bagisto-store/qa/global-pc/price-math.php
A  my-bagisto-store/qa/global-pc/price-tools.mjs
A  my-bagisto-store/qa/global-pc/price-vectors.mjs
A  my-bagisto-store/qa/global-pc/pricing.mjs
A  my-bagisto-store/qa/global-pc/profile.mjs
A  my-bagisto-store/qa/global-pc/profile.php
A  my-bagisto-store/qa/global-pc/README.md
A  my-bagisto-store/qa/global-pc/recovery.mjs
A  my-bagisto-store/qa/global-pc/region-fixture.php
A  my-bagisto-store/qa/global-pc/region-router.php
A  my-bagisto-store/qa/global-pc/region-scope.php
A  my-bagisto-store/qa/global-pc/regional.mjs
A  my-bagisto-store/qa/global-pc/rental-reconciliation.mjs
A  my-bagisto-store/qa/global-pc/resources.mjs
A  my-bagisto-store/qa/global-pc/resources.php
A  my-bagisto-store/qa/global-pc/role-evidence.mjs
A  my-bagisto-store/qa/global-pc/role-evidence.php
A  my-bagisto-store/qa/global-pc/router.php
A  my-bagisto-store/qa/global-pc/sandbox-gateway.mjs
A  my-bagisto-store/qa/global-pc/schema-inspect.php
A  my-bagisto-store/qa/global-pc/schema.mjs
A  my-bagisto-store/qa/global-pc/staff-approval.php
A  my-bagisto-store/qa/global-pc/staff-cookie.mjs
A  my-bagisto-store/qa/global-pc/staff-fixture.php
A  my-bagisto-store/qa/global-pc/staff-internal-router.php
A  my-bagisto-store/qa/global-pc/staff-pair.mjs
A  my-bagisto-store/qa/global-pc/staff-worker.php
A  my-bagisto-store/qa/global-pc/staff.mjs
A  my-bagisto-store/qa/global-pc/stock-access.php
A  my-bagisto-store/qa/global-pc/stock-lock.mjs
A  my-bagisto-store/qa/global-pc/stock-tools.mjs
A  my-bagisto-store/qa/global-pc/stock.mjs
A  my-bagisto-store/qa/global-pc/vendor-slot.mjs
A  my-bagisto-store/qa/global-pc/vendor-slot.test.mjs
A  my-bagisto-store/qa/global-pc/workspace-fixture.php
A  my-bagisto-store/qa/global-pc/workspace-router.php
A  my-bagisto-store/qa/global-pc/workspace.mjs
```

## W 全球官网

接管点 `867bf4e74463488a676cfb75726a7984e290dbac`，共 44 次本地提交，新增 71 项，修改 49 项，删除 0 项。包括代码、文档和已有隔离证据。A 为新增，M 为修改。

### 按时间先后列出的提交

```text
af562426a7040e3797a0ac5466b9360066454a1a  test(global-pc): P00-C.2 isolate website data and loopback services
552c18ce2d6bec6bef719eb29b8c54d2d9006bc5  test(global-pc): P00-B.2 capture website entry and lead baselines
06b318d9222da798f8bff682445c08351f7d08b6  test(global-pc): P00-B.3 measure legacy site load and restart
717b5d0b60fe67db5e6e3a52b970bffba747cda2  feat(global-pc): P01-A.2 route approved PC markets through isolated gateway
200f0e9391ff6429a11048bf2b10b711d5459047  docs(global-pc): P03-C.2 separate legacy site imports from approved regional releases
3e284310ac4a71272a0d848381fb1612c1ac3e69  docs(global-pc): P04-C.2 share supply input snapshots with the core
2f860f4e3be9fd6fcf1548e818135cb6b9221430  feat(global-pc): P05-A.1 add multilingual product navigation
d80d2c25871d0594757b31b80679e764221be76a  feat(global-pc): P05-A.2 bind service links and verified area selection
d13e597b406a3c9d81742d566097fb59f2b372fd  feat(global-pc): P05-B.1 build responsive catalog and product details
46215b7544f7664d3230dee48831a04b22c66a3e  feat(global-pc): P05-B.2 add six regional service selection flows
a6a86e04801ed45937c045341e878ddfdc7c7ace  feat(global-pc): P05-C.2 publish licensed technical pages and versioned sitemap
6a83aaa359a8f759c6f6e87d7a24c2a7e8f5a41b  feat(global-pc): P05-C.3 guard static packaging and regional publication boundaries
8a855c625cc8e9cf63f776a901d7497ea4c8fc85  feat(global-pc): P06-A.1 add regional sign in and proof based recovery
17b166dda09e2524fe7afb4b91520bcbcf9b8387  feat(global-pc): P06-A.2 connect personal assets addresses and order history
67bf1f96b0d057bbbe81336295f2c9df9318d076  feat(global-pc): P06-B.2 route inquiry receipts and scoped private uploads
83e061938b9e493364948a9b012231d5c0eb6b37  feat(global-pc): P06-C.1 confirm one guest receipt before formal service intake
fdf6dfb2f52f1bcd76d91779c991eb5cbc696325  feat(global-pc): P06-C.2 separate domestic and international partner applications
00a16f201d0c01609f8dcbd2b8a2a6234d909702  feat(global-pc): P07-A.2 connect regional advisor conversations and scoped interaction events
03d3c24bc075a3afb51c6797201e91f0cf9c5bd6  feat(global-pc): P07-B.1 publish and withdraw market specific advisor knowledge
8457a18412533bbc3f20be6fe372216f3d68597f  feat(global-pc): P07-B.2 gate advisor extraction and signed in read tools
2cb37fbbb92199a0a744dec81fb13ae365e8e3eb  feat(global-pc): P07-C.1 verify advisor suggestions against current local supply
d2770757808fde2055bdfc7d96e18cfa437440af  feat(global-pc): P07-C.2 bind reviewed advisor drafts to one local inquiry
43a42a624220e2343a6c291890d136aa8cba92a2  feat(global-pc): P08-A.1 reuse domestic pricing for scoped read only checkout previews
0d1da16a626ae11cfec930ed057072e2e3e0460f  feat(global-pc): P08-A.2 project owned historical orders with mobile status buckets and scoped administration
e72b6526d695a707bbf1b7957e62038f1d55f4cc  feat(global-pc): P08-B.1 store domestic orders and immutable line evidence with a single submission receipt
e67464ecca49999c4c59cff9542d5b1fb85271bf  feat(global-pc): P08-B.2 serialize co-sold stock and reconcile cancellations with original merchant inventory
5685914ee5789e633963767d8d5ef70b2b36b85f  feat(global-pc): P08-B.3 coordinate rental calendars and per unit return inspection with merchant fulfillment
49c25c6c9f5ff9c354c7b051c9366ed49ba49fd3  feat(global-pc): P08-C.1 freeze approved desktop transfer instructions and separate receipts from funds
ba1c65bb0f29ce9998f5e117c1a315a02809a727  feat(global-pc): P08-C.2 connect line claims and verified refund progress to existing customer after sales
4d6cdb0d34a98e7f9bc1a16755db98987ec2319c  feat(global-pc): P09-A.2 bind international orders and reservations to approved market contracts
fff1b54a197ee8c19917f45a638b667e6aaccb9e  feat(global-pc): P09-B.1 freeze distinct contract charges before asynchronous gateway dispatch
88b9a1ef5da6243dcee13f117ffcab6e47187de5  feat(global-pc): P09-C.1 guard physical dispatch and track individual rental returns
5ad753f6dbfc13628f78a04ecda488513f87bcf8  feat(global-pc): P10-A.1 connect scoped project requests and signed quote decisions
f362b41332134ce5889d7b236579ed10ec738366  feat(global-pc): P10-A.3 convert signed quotes to linked projects and order snapshots atomically
627b898bfba27dd816b0b0a08ee35170eb1bf0a2  feat(global-pc): P10-B.1 separate device ownership licensing and skill compatibility decisions
e659955a0294614c9fe526c3bf2fd7718e9ac8d5  feat(global-pc): P10-B.2 connect licensed skill orders and single use manual package delivery
18d4b77626c5be9d446def299b28bb988e742c60  feat(global-pc): P10-B.3 retain skill histories and stop grants on refunds or ownership disputes
fb942965460cd32612bdd49ed6e144dc40d4695b  feat(global-pc): P10-C.1 scope field tickets and staff assignments to service markets
71cf97be157acb135b0f2e7ef777938f967c3654  feat(global-pc): P10-C.2 bind project acceptance changes and closure to reviewed evidence
371e8bc0b395bb1535d95652a1940f95c3c337b0  feat(global-pc): P11-B.1 map legacy administration operations and retention responsibilities
f882cc97d4dcc31a223c270d689884eb90d1a851  feat(global-pc): P11-B.2 reconcile scoped synthetic lead snapshots and immutable history
06dc6320d86fdb661a5161ef4fc1c8aa00f4ba4c  feat(global-pc): P11-B.3 fence legacy intake and preserve writer epochs through handover
a88611613586c497dbde3c615f65db0492927b0e  feat(global-pc): P11-C.1 enforce per-capability retirement and restricted archive access
69f4e2a5396fdd95c8063d3dda5b0ad42f4091d7  feat(global-pc): P11-C.2 keep site startup and isolated recovery independent after handover
```

### 相对接管点的路径

```text
M  _tools/advisor-replay.mjs
M  _tools/advisor-suite.mjs
M  _tools/deploy-manifest.mjs
M  _tools/gen-lang.mjs
A  _tools/global-pc-baseline.mjs
A  _tools/global-pc-entry.mjs
A  _tools/global-pc-guard.cjs
A  _tools/global-pc-lab.mjs
A  _tools/global-pc-load.mjs
A  _tools/legacy-handover.mjs
A  _tools/legacy-projection.mjs
A  _tools/legacy-restore.mjs
M  _tools/package-static.mjs
A  _tools/pc-advisor-contract.mjs
A  _tools/pc-release-matrix.mjs
M  _tools/README.md
M  _tools/static-allowlist.mjs
A  assets/css/pc-advisor.css
A  assets/css/pc-context.css
A  assets/css/pc-pages.css
M  assets/js/i18n.js
M  assets/js/main.js
A  assets/js/pc-account.js
A  assets/js/pc-advisor.js
A  assets/js/pc-catalog.js
A  assets/js/pc-checkout.js
A  assets/js/pc-context.js
A  assets/js/pc-flow.js
A  assets/js/pc-identity.js
A  assets/js/pc-inquiries.js
A  assets/js/pc-payment.js
A  assets/js/pc-projects.js
A  assets/js/pc-tickets.js
A  assets/js/pc-ui.js
A  docs/global-pc/availability-v1.json
A  docs/global-pc/entry.json
A  docs/global-pc/legacy-continuity.md
A  docs/global-pc/legacy-operations.md
A  docs/global-pc/legacy-retirement.md
A  docs/global-pc/legacy-writer.md
A  docs/global-pc/old-load/profile.json
A  docs/global-pc/old-load/window-1.json
A  docs/global-pc/old-load/window-2.json
A  docs/global-pc/old-load/window-3.json
A  docs/global-pc/old-website/contact.jpg
A  docs/global-pc/old-website/en-1024.jpg
A  docs/global-pc/old-website/en-1440.jpg
A  docs/global-pc/old-website/en-1920.jpg
A  docs/global-pc/old-website/en-375.jpg
A  docs/global-pc/old-website/en-advisor.jpg
A  docs/global-pc/old-website/en-restored.jpg
A  docs/global-pc/old-website/ja-1024.jpg
A  docs/global-pc/old-website/ja-1440.jpg
A  docs/global-pc/old-website/ja-1920.jpg
A  docs/global-pc/old-website/ja-375.jpg
A  docs/global-pc/old-website/ja-advisor.jpg
A  docs/global-pc/old-website/ja-restored.jpg
A  docs/global-pc/old-website/leads.jpg
A  docs/global-pc/old-website/website.json
A  docs/global-pc/old-website/zh-1024.jpg
A  docs/global-pc/old-website/zh-1440.jpg
A  docs/global-pc/old-website/zh-1920.jpg
A  docs/global-pc/old-website/zh-375.jpg
A  docs/global-pc/old-website/zh-advisor.jpg
A  docs/global-pc/P00-B.2.md
A  docs/global-pc/P00-B.3.md
A  docs/global-pc/P00-C.2.md
A  docs/global-pc/P01-A.2.md
M  docs/MAIN-CONTRACT.md
M  en/index.html
M  en/privacy.html
M  en/sla.html
M  en/terms.html
M  en/trust.html
M  index.html
M  ja/index.html
M  ja/privacy.html
M  ja/sla.html
M  ja/terms.html
M  ja/trust.html
M  privacy.html
M  README.md
M  server/admin-analytics.js
M  server/admin-leads.js
M  server/admin-ui-assets.js
M  server/admin-ui.js
M  server/admin-ui/app-core.js
M  server/admin-ui/app-dash.js
M  server/admin-ui/app-leads.js
A  server/admin-ui/app-retirement.js
M  server/admin-ui/app-rules.js
M  server/admin-ui/app-settings.js
M  server/admin-ui/app.js
M  server/admin.js
M  server/advisor/index.js
M  server/auth.js
M  server/contact.js
M  server/dochead.js
M  server/index.js
M  server/instance.js
A  server/legacy-continuity.js
A  server/legacy-control.js
A  server/legacy-operations.js
A  server/legacy-retirement.js
A  server/legacy-source.js
A  server/legacy-writer.js
M  server/media-proxy.js
A  server/pc-assets.js
A  server/pc-gateway.js
A  server/pc-home.js
A  server/pc-pages.js
A  server/pc-public.js
M  server/public.js
M  server/recommend.js
M  server/static.js
M  server/store.js
M  server/store/snapshot.js
M  sla.html
M  terms.html
M  trust.html
```
