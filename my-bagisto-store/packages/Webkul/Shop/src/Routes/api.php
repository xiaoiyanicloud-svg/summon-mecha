<?php

use Illuminate\Support\Facades\Route;
use Webkul\Shop\Http\Controllers\API\AddressController;
use Webkul\Shop\Http\Controllers\API\AccessoryCatalogController;
use Webkul\Shop\Http\Controllers\API\AiAnalyticsController;
use Webkul\Shop\Http\Controllers\API\AiConversationController;
use Webkul\Shop\Http\Controllers\API\AfterSaleController;
use Webkul\Shop\Http\Controllers\API\AgentController;
use Webkul\Shop\Http\Controllers\API\AgentPackageController;
use Webkul\Shop\Http\Controllers\API\DeployController;
use Webkul\Shop\Http\Controllers\API\RobotSupportMatrixController;
use Webkul\Shop\Http\Controllers\API\NotificationController;
use Webkul\Shop\Http\Controllers\API\PaymentCallbackController;
use Webkul\Shop\Http\Controllers\API\PaymentController;
use Webkul\Shop\Http\Controllers\API\AsrController;
use Webkul\Shop\Http\Controllers\API\BrandController;
use Webkul\Shop\Http\Controllers\API\CatalogController;
use Webkul\Shop\Http\Controllers\API\CartController;
use Webkul\Shop\Http\Controllers\API\CategoryController;
use Webkul\Shop\Http\Controllers\API\CmsPageController;
use Webkul\Shop\Http\Controllers\API\ContentController;
use Webkul\Shop\Http\Controllers\API\CompetitionPublicController;
use Webkul\Shop\Http\Controllers\API\CompetitionAppealController;
use Webkul\Shop\Http\Controllers\API\CompetitionShowcaseController;
use Webkul\Shop\Http\Controllers\API\CompetitionSubmissionController;
use Webkul\Shop\Http\Controllers\API\CompetitionTeamController;
use Webkul\Shop\Http\Controllers\API\EventController;
use Webkul\Shop\Http\Controllers\API\EventRegistrationController;
use Webkul\Shop\Http\Controllers\API\EcosystemMediaController;
use Webkul\Shop\Http\Controllers\API\FavoriteController;
use Webkul\Shop\Http\Controllers\API\CompareController;
use Webkul\Shop\Http\Controllers\API\CooperationController;
use Webkul\Shop\Http\Controllers\API\CoreController;
use Webkul\Shop\Http\Controllers\API\CustomerController;
use Webkul\Shop\Http\Controllers\API\Dev\AgreementController as DevAgreementController;
use Webkul\Shop\Http\Controllers\API\Dev\AuditController as DevAuditController;
use Webkul\Shop\Http\Controllers\API\Dev\AuthController as DevAuthController;
use Webkul\Shop\Http\Controllers\API\Dev\DeveloperSkillController;
use Webkul\Shop\Http\Controllers\API\Dev\ProfileController as DevProfileController;
use Webkul\Shop\Http\Controllers\API\Merchant\MerchantApiController;
use Webkul\Shop\Http\Controllers\API\PortalBackendController;
use Webkul\Shop\Http\Controllers\API\DeviceController;
use Webkul\Shop\Http\Controllers\API\GrayReleaseController;
use Webkul\Shop\Http\Controllers\API\IncidentController;
use Webkul\Shop\Http\Controllers\API\InvoiceController;
use Webkul\Shop\Http\Controllers\API\OnepageController;
use Webkul\Shop\Http\Controllers\API\OrderController;
use Webkul\Shop\Http\Controllers\API\ProductController;
use Webkul\Shop\Http\Controllers\API\ReviewController;
use Webkul\Shop\Http\Controllers\API\RiskController;
use Webkul\Shop\Http\Controllers\API\SceneController;
use Webkul\Shop\Http\Controllers\API\SkillAdminController;
use Webkul\Shop\Http\Controllers\API\SkillCatalogController;
use Webkul\Shop\Http\Controllers\API\SkillController;
use Webkul\Shop\Http\Controllers\API\SkillReportController;
use Webkul\Shop\Http\Controllers\API\SkillReviewController;
use Webkul\Shop\Http\Controllers\API\SkillSupplyController;
use Webkul\Shop\Http\Controllers\API\SummonAiController;
use Webkul\Shop\Http\Controllers\API\SummonController;
use Webkul\Shop\Http\Controllers\API\TicketController;
use Webkul\Shop\Http\Controllers\API\TobOrderController;
use Webkul\Shop\Http\Controllers\API\TtsController;
use Webkul\Shop\Http\Controllers\API\WishlistController;

Route::group(['prefix' => 'api'], function () {
    Route::controller(CoreController::class)->prefix('core')->group(function () {
        Route::get('countries', 'getCountries')->name('shop.api.core.countries');

        Route::get('states', 'getStates')->name('shop.api.core.states');
    });

    Route::controller(CategoryController::class)->prefix('categories')->group(function () {
        Route::get('', 'index')->name('shop.api.categories.index');

        Route::get('tree', 'tree')->name('shop.api.categories.tree');

        Route::get('attributes', 'getAttributes')->name('shop.api.categories.attributes');

        Route::get('attributes/{attribute_id}/options', 'getAttributeOptions')->name('shop.api.categories.attribute_options');

        Route::get('max-price/{id?}', 'getProductMaxPrice')->name('shop.api.categories.max_price');
    });

    // RaaS 品牌与机器人形态字典
    Route::get('brands', [BrandController::class, 'index'])->name('shop.api.brands.index');

    /**
     * 静态内容页（隐私政策 / 使用条款 / 关于我们 …）—— uni-app 的只读出口。
     *
     * ⚠ 公开路由、**不挂鉴权**：这些页面在网页端 `/page/{slug}` 本来就公开可读，
     *   这里是那条路由的 JSON 镜像（同样的频道过滤 + `url_key` 取翻译），
     *   因此**不比网页多暴露一页**。
     *
     * 存在的理由：App 不得在自己代码里写死协议正文，否则就有了第二个正文出处 ——
     * 律师定稿后改了后台，网页端更新了、App 还显示旧条款，没人能发现。
     */
    Route::controller(CmsPageController::class)->prefix('cms/pages')->group(function () {
        Route::get('{slug}', 'show')
            ->where('slug', '[A-Za-z0-9_-]+')
            ->name('shop.api.cms.pages.show');
    });

    Route::get('cms/compliance-filings', [CmsPageController::class, 'complianceFilings'])
        ->name('shop.api.cms.compliance-filings');

    Route::controller(ProductController::class)->prefix('products')->group(function () {
        Route::get('', 'index')->name('shop.api.products.index');

        Route::get('{id}', 'show')->name('shop.api.products.show');

        Route::get('{id}/related', 'relatedProducts')->name('shop.api.products.related.index');

        Route::get('{id}/up-sell', 'upSellProducts')->name('shop.api.products.up-sell.index');
    });

    Route::controller(ReviewController::class)->prefix('product/{id}')->group(function () {
        Route::get('reviews', 'index')->name('shop.api.products.reviews.index');

        // X3:公开可匿名提交的写入口,挂 write 档(游客按 IP,30/分)
        Route::post('review', 'store')->middleware('throttle:write')->name('shop.api.products.reviews.store');

        Route::get('reviews/{review_id}/translate', 'translate')->name('shop.api.products.reviews.translate');
    });

    // 小召·召唤引擎:意图→场景→机型(确定性规则匹配 v1,后续可平滑升级 LLM)
    // X3:公开且耗资源的入口统一挂 AI 档限流(按 IP,60/分)
    Route::post('summon', [SummonController::class, 'summon'])->middleware('throttle:ai')->name('shop.api.summon');

    // 小召·召唤引擎 v2(AI 版,Coze Agent 驱动)——独立新增,不影响上面的 rule-v1
    Route::post('summon-ai', [SummonAiController::class, 'summon'])->middleware('throttle:ai')->name('shop.api.summon-ai');

    // 小召·召唤引擎 v2 流式版(SSE):边生成边返回,改善 8~20 秒的等待体验
    Route::post('summon-stream', [SummonAiController::class, 'summonStream'])->middleware('throttle:ai')->name('shop.api.summon-stream');

    // 语音识别:录音上传 → 腾讯云「一句话识别」→ 文字。
    // 两端共用的兜底链路:H5 的唯一路径;小程序优先走微信「同声传译」插件,插件不可用时走这里。
    // 公开路由(不挂 middleware)——语音是游客也能用的入口,与上面的 summon 一致。
    // 密钥未配置时返回 code=ASR_NOT_CONFIGURED,不报错。
    Route::post('asr', [AsrController::class, 'recognize'])->middleware('throttle:ai')->name('shop.api.asr');

    // 语音合成:AI 回复正文 → 腾讯云「语音合成」→ base64 音频数组,前端顺序播放。
    // 客户端不直连(代理的用意就是不让 AK/SK 进小程序包),超长文本由后端拆段。
    // 公开路由(不挂 middleware),与 asr / summon 一致 —— 朗读是游客也能用的附加功能。
    // 密钥未配置时返回 code=TTS_NOT_CONFIGURED;资源包用尽返回 TTS_FAILED,前端静默跳过。
    // ⚠ 前端可能把它指到**另一个后端进程**(见 utils/config.js 的 TTS_BASE_URL 注释)。
    Route::post('tts', [TtsController::class, 'synthesize'])->middleware('throttle:ai')->name('shop.api.tts');

    // 小召跨设备会话：登录后按客户端更新时间合并；删除用墓碑同步，避免旧设备复活。
    Route::post('ai/conversations/sync', [AiConversationController::class, 'sync'])
        ->middleware(['customer', 'throttle:write'])
        ->name('shop.api.ai.conversations.sync');

    // 小召正式埋点：游客可用，登录时自动归属客户；只入库允许事件与受限属性。
    Route::post('ai/events', [AiAnalyticsController::class, 'store'])
        ->middleware(['api.customer', 'throttle:write'])
        ->name('shop.api.ai.events.store');

    // 赛事(Event):生态中心「赛事活动」tab + 真实报名(平台级闭环)
    // G1-10：公开列表/详情只读 published revision；媒体走受控路由。
    Route::controller(EventController::class)->prefix('events')->group(function () {
        // api.customer 是“可选鉴权”：带 token 时把客户绑定到 customer guard，
        // 公开 DTO 才能按本人状态返回 requires_login / already_registered。
        Route::get('', 'index')->middleware(['api.customer'])->name('shop.api.events.index');
        Route::get('{id}', 'show')->whereNumber('id')->middleware(['api.customer'])->name('shop.api.events.show');
        Route::get('{id}/media/{mediaId}', [EcosystemMediaController::class, 'event'])
            ->whereNumber('id')
            ->whereNumber('mediaId')
            ->name('shop.api.events.media');
        Route::post('{id}/register', 'register')->whereNumber('id')->name('shop.api.events.register')->middleware(['api.customer']);
    });

    // G3 赛务公开读取：活动必须已发布；赛程另有独立开关。
    Route::controller(CompetitionPublicController::class)->prefix('events')->group(function () {
        Route::get('{id}/competition', 'show')
            ->whereNumber('id')
            ->middleware(['api.customer'])
            ->name('shop.api.events.competition.show');
        Route::get('{id}/competition/schedule', 'schedule')
            ->whereNumber('id')
            ->middleware(['api.customer'])
            ->name('shop.api.events.competition.schedule');
        Route::get('{id}/competition/results', 'results')
            ->whereNumber('id')
            ->middleware(['api.customer'])
            ->name('shop.api.events.competition.results');
        Route::get('{id}/competition/showcases', 'showcases')
            ->whereNumber('id')
            ->middleware(['api.customer'])
            ->name('shop.api.events.competition.showcases');
    });

    // G3 队伍与作品（必须登录；队伍归属逐一重检）。
    Route::prefix('customer/competition')->middleware(['customer'])->group(function () {
        Route::controller(CompetitionTeamController::class)->prefix('teams')->group(function () {
            Route::get('', 'index')->name('shop.api.customer.competition.teams.index');
            Route::post('', 'store')->name('shop.api.customer.competition.teams.store');
            Route::post('join', 'join')->name('shop.api.customer.competition.teams.join');
            Route::post('decline', 'decline')->name('shop.api.customer.competition.teams.decline');
            Route::get('{id}', 'show')->whereNumber('id')->name('shop.api.customer.competition.teams.show');
            Route::post('{id}/invites', 'invite')->whereNumber('id')->name('shop.api.customer.competition.teams.invites.store');
            Route::post('{id}/leave', 'leave')->whereNumber('id')->name('shop.api.customer.competition.teams.leave');
            Route::post('{id}/transfer', 'transfer')->whereNumber('id')->name('shop.api.customer.competition.teams.transfer');
            Route::post('{id}/register', 'register')->whereNumber('id')->name('shop.api.customer.competition.teams.register');
        });

        Route::controller(CompetitionSubmissionController::class)->prefix('teams/{teamId}/submission')->group(function () {
            Route::get('', 'workspace')->whereNumber('teamId')->name('shop.api.customer.competition.submission.workspace');
            Route::post('draft', 'saveDraft')->whereNumber('teamId')->name('shop.api.customer.competition.submission.draft');
            Route::post('submit', 'submit')->whereNumber('teamId')->name('shop.api.customer.competition.submission.submit');
            Route::post('attachments', 'uploadAttachment')->whereNumber('teamId')->name('shop.api.customer.competition.submission.attachments.store');
        });

        Route::get('attachments/{attachmentId}', [CompetitionSubmissionController::class, 'downloadAttachment'])
            ->whereNumber('attachmentId')
            ->name('shop.api.customer.competition.attachments.show');

        // G3-09 申诉：本人提交/查看/撤回/证据；规则限定队长。
        Route::controller(CompetitionAppealController::class)->prefix('appeals')->group(function () {
            Route::get('', 'index')->name('shop.api.customer.competition.appeals.index');
            Route::post('', 'store')->name('shop.api.customer.competition.appeals.store');
            Route::get('{id}', 'show')->whereNumber('id')->name('shop.api.customer.competition.appeals.show');
            Route::post('{id}/withdraw', 'withdraw')->whereNumber('id')->name('shop.api.customer.competition.appeals.withdraw');
            Route::post('{id}/attachments', 'uploadEvidence')->whereNumber('id')->name('shop.api.customer.competition.appeals.attachments.store');
        });

        Route::get('appeal-attachments/{attachmentId}', [CompetitionAppealController::class, 'downloadEvidence'])
            ->whereNumber('attachmentId')
            ->name('shop.api.customer.competition.appeals.attachments.show');

        // G3-11 展示授权与技能提审交接（当前队长）。
        Route::controller(CompetitionShowcaseController::class)->prefix('showcases')->group(function () {
            Route::get('', 'index')->name('shop.api.customer.competition.showcases.index');
            Route::post('{id}/consent', 'consent')->whereNumber('id')->name('shop.api.customer.competition.showcases.consent');
            Route::post('{id}/skill-review', 'requestSkillReview')->whereNumber('id')->name('shop.api.customer.competition.showcases.skill_review');
        });
    });

    // 本人报名（G2-05 / G2-07 / G2-10）：必须登录，public_no 不是授权凭证。
    Route::controller(EventRegistrationController::class)
        ->prefix('customer/event-registrations')
        ->middleware(['customer'])
        ->group(function () {
            Route::get('', 'index')->name('shop.api.customer.event-registrations.index');
            Route::get('{publicNo}', 'show')->name('shop.api.customer.event-registrations.show');
            Route::post('{publicNo}/cancel', 'cancel')->name('shop.api.customer.event-registrations.cancel');
            Route::post('{publicNo}/reapply', 'reapply')->name('shop.api.customer.event-registrations.reapply');
            Route::post('{publicNo}/credential', 'credential')->name('shop.api.customer.event-registrations.credential');
            Route::get('{publicNo}/changes', 'changes')->name('shop.api.customer.event-registrations.changes');
            Route::post('{publicNo}/changes/{changeId}/ack', 'ackChange')
                ->whereNumber('changeId')
                ->name('shop.api.customer.event-registrations.changes.ack');
        });

    Route::get('customer/registration-requests/{requestKey}', [EventRegistrationController::class, 'requestStatus'])
        ->where('requestKey', '[A-Za-z0-9._~-]{1,100}')
        ->middleware(['customer'])
        ->name('shop.api.customer.registration-requests.show');

    // 资讯(Content)：G1-10 公开只读域；不借用 CMS 静态页。
    // G4：api.customer 可选鉴权，用于返回本人 favorited 标记（不影响匿名读取）。
    Route::controller(ContentController::class)->prefix('content/posts')->middleware(['api.customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.content.posts.index');
        Route::get('{slug}', 'show')->name('shop.api.content.posts.show');
        Route::get('{slug}/media/{mediaId}', [EcosystemMediaController::class, 'content'])
            ->whereNumber('mediaId')
            ->name('shop.api.content.posts.media');
    });

    // G4-02 我的收藏：必须登录；目标是活动 ID 或资讯 slug。
    Route::controller(FavoriteController::class)
        ->prefix('customer/favorites')
        ->middleware(['customer'])
        ->group(function () {
            Route::get('', 'index')->name('shop.api.customer.favorites.index');
            Route::post('', 'store')->middleware('throttle:write')->name('shop.api.customer.favorites.store');
            Route::delete('{type}/{key}', 'destroy')
                ->where('type', 'event|content')
                ->where('key', '[A-Za-z0-9_-]{1,191}')
                ->middleware('throttle:write')
                ->name('shop.api.customer.favorites.destroy');
        });

    // 场景(Scene):机器页「场景」Tab 卡片列表 + TOB 场景详情(后台维护图 + 描述)
    Route::controller(SceneController::class)->prefix('scenes')->group(function () {
        Route::get('', 'index')->name('shop.api.scenes.index');
        Route::get('{id}', 'show')->name('shop.api.scenes.show');
    });

    require __DIR__.'/scene-workflow.php';

    // 目录聚合:1 个请求返回租用/购买/配件/技能四类商品 + 场景(机器页性能优化,替代 6 连发)
    Route::controller(CatalogController::class)->prefix('tob-catalog')->group(function () {
        Route::get('', 'index')->name('shop.api.tob-catalog.index');
    });

    // 机器详情页服务保障横幅、保障条款与 FAQ 只读配置出口
    Route::get('catalog/detail-config', [CatalogController::class, 'detailConfig'])
        ->name('shop.api.catalog.detail-config');

    Route::controller(CompareController::class)->prefix('compare-items')->group(function () {
        Route::get('', 'index')->name('shop.api.compare.index');

        Route::post('', 'store')->name('shop.api.compare.store');

        Route::delete('', 'destroy')->name('shop.api.compare.destroy');

        Route::delete('all', 'destroyAll')->name('shop.api.compare.destroy_all');
    });

    Route::controller(CartController::class)->prefix('checkout/cart')->group(function () {
        Route::get('', 'index')->name('shop.api.checkout.cart.index');

        Route::post('', 'store')->name('shop.api.checkout.cart.store');

        Route::put('', 'update')->name('shop.api.checkout.cart.update');

        Route::delete('', 'destroy')->name('shop.api.checkout.cart.destroy');

        Route::delete('selected', 'destroySelected')->name('shop.api.checkout.cart.destroy_selected');

        Route::post('move-to-wishlist', 'moveToWishlist')->name('shop.api.checkout.cart.move_to_wishlist');

        Route::post('coupon', 'storeCoupon')->name('shop.api.checkout.cart.coupon.apply');

        Route::post('estimate-shipping-methods', 'estimateShippingMethods')->name('shop.api.checkout.cart.estimate_shipping');

        Route::delete('coupon', 'destroyCoupon')->name('shop.api.checkout.cart.coupon.remove');

        Route::get('cross-sell', 'crossSellProducts')->name('shop.api.checkout.cart.cross-sell.index');
    });

    Route::controller(OnepageController::class)->prefix('checkout/onepage')->group(function () {
        Route::get('summary', 'summary')->name('shop.checkout.onepage.summary');

        Route::post('addresses', 'storeAddress')->name('shop.checkout.onepage.addresses.store');

        Route::post('shipping-methods', 'storeShippingMethod')->name('shop.checkout.onepage.shipping_methods.store');

        Route::post('payment-methods', 'storePaymentMethod')->name('shop.checkout.onepage.payment_methods.store');

        Route::post('orders', 'storeOrder')->name('shop.checkout.onepage.orders.store');
    });

    // TOB 统一下单:租/买/配件/技能等直接创建真实后台订单(不依赖购物车/配送/支付配置)
    // api.customer 中间件:带 token 则绑定登录用户(customer_id 正确→前端订单页能按用户拉到);游客也放行
    Route::controller(TobOrderController::class)->prefix('tob-order')->middleware(['api.customer', \Webkul\Shop\Http\Middleware\SceneWorkflowSafety::class])->group(function () {
        // 只读核价试算（不落库、不锁库存），与 store() 共用同一计价内核
        Route::post('preview', 'preview')->middleware('throttle:60,1')->name('shop.api.tob-order.preview');
        // X3:公开写入口,挂 write 档(带 token 按 customer 计,游客按 IP 计,30/分)
        Route::post('', 'store')->middleware('throttle:write')->name('shop.api.tob-order.store');
    });

    // 游客订单列表(放行,无需登录):返回本机游客单——场景租用游客单也在此通用查询,前端订单页无登录也能显示真实单
    Route::controller(OrderController::class)->prefix('guest-orders')->middleware(['api.customer'])->group(function () {
        Route::get('', 'guestIndex')->name('shop.api.guest-orders.index');
        // 游客自助取消(游客单 customer_id 为空)——api.customer 放行,与登录 cancel 逻辑一致(复用 cancel)
        Route::post('{id}/cancel', 'cancel')->name('shop.api.guest-orders.cancel');
    });

    // 生态合作申请（本体厂商 / RaaS合伙人 / 网红达人 / 合伙人推荐 / 供应链受邀入驻）：带 token 自动绑定 customer_id，游客凭 guest_key 追踪
    Route::controller(CooperationController::class)->prefix('cooperations')->middleware(['api.customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.cooperations.index');
        Route::post('', 'store')->middleware('throttle:write')->name('shop.api.cooperations.store');
        Route::post('attachments', 'uploadAttachment')->middleware('throttle:write')->name('shop.api.cooperations.attachments.store');
        Route::post('verify-invite', 'verifyInvite')->middleware('throttle:write')->name('shop.api.cooperations.verify_invite');
        Route::get('{id}', 'show')->whereNumber('id')->name('shop.api.cooperations.show');
        Route::post('{id}/withdraw', 'withdraw')->whereNumber('id')->middleware('throttle:write')->name('shop.api.cooperations.withdraw');
    });

    // 平台支持的机器本体型号目录（含 L1/L2/L3 诚实适配分级）
    Route::get('device-models', [DeviceController::class, 'models'])
        ->middleware(['api.customer'])
        ->name('shop.api.device-models.index');

    /**
     * 技能上传通道 —— 本项目第一个商品写接口。
     *
     * 鉴权走 internal.key(X-Internal-Key),**不挂 api.customer**:
     * 那是买家身份,上传方是平台/合作方系统,两者身份模型不同。
     * 未配置 SKILL_UPLOAD_KEY 时整组返回 503。
     */
    Route::controller(SkillAdminController::class)->prefix('skill-admin')->middleware(['internal.key'])->group(function () {
        Route::post('skills/{productId}/versions', 'storeVersion')->name('shop.api.skill-admin.versions.store');

        Route::post('versions/{versionId}/assets', 'storeAsset')->name('shop.api.skill-admin.assets.store');

        // 安装指引/变更日志往往在传完包之后才写,而 storeVersion 是幂等的 firstOrCreate,
        // 所以单独开一个更新口
        Route::put('versions/{versionId}', 'updateVersion')->name('shop.api.skill-admin.versions.update');

        Route::post('versions/{versionId}/publish', 'publish')->name('shop.api.skill-admin.versions.publish');

        Route::get('skills/{productId}/manifest', 'manifest')->name('shop.api.skill-admin.manifest');
    });

    /**
     * 我的设备 —— 用户绑定并管理自己实际拥有的机器。
     * 技能交易强制登录,故统一要求 customer 身份。
     */
    Route::controller(DeviceController::class)->prefix('devices')->middleware(['customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.devices.index');

        Route::post('', 'store')->name('shop.api.devices.store');

        Route::put('{id}', 'update')->name('shop.api.devices.update');

        Route::delete('{id}', 'destroy')->name('shop.api.devices.destroy');

        // v3.4 步骤 8:签发一次性 Agent 安装 token(供 agent-setup 页展示安装命令)
        Route::post('{id}/agent-token', 'agentToken')->name('shop.api.devices.agent-token');

        // §4.22 F1(B-12):吊销该设备的 per-device Agent 凭据(换机/疑似泄露时单独吊销)
        Route::delete('{id}/agent-credential', 'revokeAgentCredential')->name('shop.api.devices.agent-credential.revoke');
    });

    /**
     * 我的技能 —— 授权列表与技能包的鉴权下载(文件在 private 盘,无公开 URL)。
     */
    Route::controller(SkillController::class)->prefix('skills')->middleware(['customer', 'throttle:60,1'])->group(function () {
        Route::get('mine', 'index')->name('shop.api.skills.mine');

        // v3.4 步骤 5:兼容性校验(机型 × 技能通道)
        Route::get('{productId}/compatibility', 'compatibility')->name('shop.api.skills.compatibility');

        // B-3 · D4:试用(20 分钟,仅在线通道)。发放带 meta.trial 的授权并直接下发。
        Route::post('{productId}/trial', 'trial')->middleware('throttle:write')->name('shop.api.skills.trial');

        Route::get('entitlements/{entitlementId}/assets', 'assets')->name('shop.api.skills.assets');

        Route::get('entitlements/{entitlementId}/assets/{assetId}/download', 'download')->name('shop.api.skills.download');

        Route::put('entitlements/{entitlementId}/bind', 'bindDevice')->name('shop.api.skills.bind');

        // 兜底通道终点:用户自报"已装到机器上"。平台无法验证,见控制器注释。
        Route::post('entitlements/{entitlementId}/acceptance', 'acceptance')->name('shop.api.skills.acceptance');

        Route::post('entitlements/{entitlementId}/confirm-install', 'confirmInstall')->name('shop.api.skills.confirm-install');

        // 技能执行生命周期（OP_EXECUTE / OP_CANCEL_EXECUTION）
        Route::post('entitlements/{id}/executions', 'triggerExecution')->name('shop.api.skills.executions.trigger');
        Route::get('executions/{id}', 'executionStatus')->name('shop.api.skills.executions.status');
        Route::post('executions/{id}/cancel', 'cancelExecution')->name('shop.api.skills.executions.cancel');
    });

    /**
     * B-5 · 风险告知与留痕(计划 §4.14 / D6)。
     * GET 不带 customer —— 告知要在"买之前"就能看到,游客也该读得到。
     */
    Route::controller(RiskController::class)->prefix('risk')->group(function () {
        Route::get('{productId}', 'profile')->whereNumber('productId')->name('shop.api.risk.profile');

        // 留痕必须登录:留的是"谁确认的",没有主体就无从留起。
        Route::post('acknowledge', 'acknowledge')->middleware(['customer', 'throttle:write'])->name('shop.api.risk.acknowledge');
    });

    /**
     * B-15 · 发票（开票登记与企业抬头簿，用户侧）。Admin 侧只有只读台账，这里是唯一的用户入口。
     */
    Route::controller(InvoiceController::class)->prefix('invoices')->middleware(['customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.invoices.index');
        Route::post('', 'store')->middleware('throttle:write')->name('shop.api.invoices.store');
        Route::get('headers', 'headers')->name('shop.api.invoices.headers.index');
        Route::post('headers', 'storeHeader')->middleware('throttle:write')->name('shop.api.invoices.headers.store');
        Route::put('headers/{id}', 'updateHeader')->whereNumber('id')->middleware('throttle:write')->name('shop.api.invoices.headers.update');
        Route::delete('headers/{id}', 'destroyHeader')->whereNumber('id')->middleware('throttle:write')->name('shop.api.invoices.headers.destroy');
    });

    /**
     * 公开只读支付配置（不含任何密钥）。
     */
    Route::get('payment/config', [PaymentController::class, 'config'])->name('shop.api.payment.config');

    /**
     * v3.4 步骤 4 · 支付下单 + 对公转账凭证登记。
     */
    Route::controller(PaymentController::class)->prefix('payment')->middleware(['customer'])->group(function () {
        Route::post('orders/{orderId}', 'create')->name('shop.api.payment.create');
        Route::post('orders/{orderId}/corporate-notice', 'submitCorporateNotice')->middleware('throttle:write')->name('shop.api.payment.corporate-notice');
    });

    /**
     * 支付回调 —— 不挂 customer 鉴权(来自支付网关)。生产须验签 + 幂等。
     * X3:不挂鉴权的公开写入口,挂 AI 档限流(按 IP),防止被刷。
     */
    Route::post('callback/payment', [PaymentCallbackController::class, 'handle'])->middleware('throttle:ai')->name('shop.api.callback.payment');

    /**
     * v3.4 步骤 4 · 售后/退款/维保(技能虚拟商品政策 + 租售与配件维保统一入口)。
     */
    Route::controller(AfterSaleController::class)->prefix('after-sale')->middleware(['customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.after-sale.index');
        // X3:写入口挂 write 档(按 customer,30/分);同组 GET 不限流,避免翻页被自己限死
        Route::post('', 'store')->middleware('throttle:write')->name('shop.api.after-sale.store');
        Route::post('{id}/cancel', 'cancel')->whereNumber('id')->middleware('throttle:write')->name('shop.api.after-sale.cancel');
        Route::post('{id}/appeal', 'appeal')->whereNumber('id')->middleware('throttle:write')->name('shop.api.after-sale.appeal');
    });

    /**
     * v3.4 步骤 4 · 通知中心(站内信;订阅消息待小程序配置)。
     */
    Route::controller(NotificationController::class)->prefix('notifications')->middleware(['customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.notifications.index');
        Route::post('read-all', 'markAllRead')->middleware('throttle:write')->name('shop.api.notifications.read-all');
        Route::put('{id}/read', 'markRead')->name('shop.api.notifications.read');
    });

    /**
     * 配件皮肤 · 公开目录(公开读取)。
     */
    Route::controller(AccessoryCatalogController::class)->prefix('accessory-catalog')->group(function () {
        Route::get('filters', 'filters')->name('shop.api.accessory-catalog.filters');
        Route::get('search', 'search')->name('shop.api.accessory-catalog.search');
        Route::get('{id}', 'show')->whereNumber('id')->name('shop.api.accessory-catalog.show');
    });

    /**
     * v3.4 步骤 6 · 技能类目/标签(公开读取)。
     */
    Route::controller(SkillCatalogController::class)->prefix('skill-catalog')->group(function () {
        Route::get('categories', 'categories')->name('shop.api.skill-catalog.categories');
        Route::get('tags', 'tags')->name('shop.api.skill-catalog.tags');
        // B-9 · 筛选面板候选项(机型/通道/风险等级)
        Route::get('filters', 'filters')->name('shop.api.skill-catalog.filters');
        // B-16 · 版本历史 + 通道标识(公开只读,买之前就该看到)
        Route::get('versions/{productId}', 'versions')->whereNumber('productId')->name('shop.api.skill-catalog.versions');
        Route::get('search', 'search')->name('shop.api.skill-catalog.search');
    });

    /**
     * 加固计划 §四 A1 · 技能评价（用户侧，增长功能）。
     *
     * 买了才能评（`skill_entitlements`）+ 一人一技能一条；内容安全命中即不可见
     * （不是拒收 —— 落档留痕，人工才改得回误判）。写入口挂 `write` 档，
     * 与售后/工单/事故同档（评价的对象只能是自己的授权，滥用面比举报小）。
     */
    Route::controller(SkillReviewController::class)->prefix('skill-reviews')->middleware(['customer'])->group(function () {
        Route::post('', 'store')->middleware('throttle:write')->name('shop.api.skill-reviews.store');
    });

    /**
     * 加固计划 §四 A1 · 举报（用户侧）—— 违规技能唯一的用户侧通道。
     *
     * 与工单/事故的差别：**不要求持有被举报的技能**（详见 SkillReport 模型注释）。
     * 写入口挂 `report` 档（比 `write` 更紧）：它既是合规通道，也是一条能往后台
     * 灌文本的入口，去重之外还需要一道量的闸门。
     */
    Route::controller(SkillReportController::class)->prefix('skill-reports')->middleware(['customer'])->group(function () {
        Route::post('', 'store')->middleware('throttle:report')->name('shop.api.skill-reports.store');
    });

    /**
     * v3.4 步骤 7 · 客服工单(用户侧)。
     */
    Route::controller(TicketController::class)->prefix('tickets')->middleware(['customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.tickets.index');
        Route::get('online-status', 'onlineStatus')->name('shop.api.tickets.online-status');
        // X3:写入口挂 write 档(按 customer,30/分);同组 GET 不限流
        Route::post('', 'store')->middleware('throttle:write')->name('shop.api.tickets.store');
        Route::post('online', 'online')->middleware('throttle:write')->name('shop.api.tickets.online');
        Route::get('{id}', 'show')->whereNumber('id')->name('shop.api.tickets.show');
        Route::get('{id}/updates', 'updates')->whereNumber('id')->name('shop.api.tickets.updates');
        Route::post('{id}/messages', 'reply')->whereNumber('id')->middleware('throttle:write')->name('shop.api.tickets.messages.store');
        // 输入中心跳：前端约 4 秒一次，单独一档（30/分的 write 档会被正常打字限死）
        Route::post('{id}/typing', 'typing')->whereNumber('id')->middleware('throttle:typing')->name('shop.api.tickets.typing');
        Route::post('{id}/read', 'read')->whereNumber('id')->middleware('throttle:write')->name('shop.api.tickets.read');
        Route::post('{id}/rate', 'rate')->whereNumber('id')->middleware('throttle:write')->name('shop.api.tickets.rate');
        Route::post('{id}/end', 'end')->whereNumber('id')->middleware('throttle:write')->name('shop.api.tickets.end');
    });

    /**
     * 事故上报(用户侧)—— 计划 §4.19。
     *
     * 技能是在真实机器人上物理执行的,出事故必须有可追溯的上报链。
     * 证据链在报案那一刻由 IncidentService::traceFor() 固化。
     */
    Route::controller(IncidentController::class)->prefix('incidents')->middleware(['customer'])->group(function () {
        Route::get('', 'index')->name('shop.api.incidents.index');
        // X3:写入口挂 write 档(按 customer,30/分);同组 GET 不限流
        Route::post('', 'store')->middleware('throttle:write')->name('shop.api.incidents.store');
        Route::get('{id}', 'show')->name('shop.api.incidents.show');
    });

    /**
     * v3.4 步骤 8 · 下发任务(用户侧)。
     */
    Route::controller(DeployController::class)->prefix('deploy')->middleware(['customer'])->group(function () {
        Route::get('tasks', 'tasks')->name('shop.api.deploy.tasks.index');
        Route::post('tasks', 'store')->name('shop.api.deploy.store');
        Route::get('tasks/{taskNo}', 'show')->name('shop.api.deploy.show');
        Route::post('tasks/{taskNo}/cancel', 'cancel')->name('shop.api.deploy.cancel');
        Route::get('devices/{deviceId}/installs', 'installs')->name('shop.api.deploy.installs');
    });

    /**
     * v3.4 步骤 8 · Agent 接入(设备端/模拟器,共享密钥鉴权)。
     */
    Route::controller(AgentController::class)->prefix('agent')->middleware(['agent.key'])->group(function () {
        Route::post('register', 'register')->name('shop.api.agent.register');
        Route::post('heartbeat', 'heartbeat')->name('shop.api.agent.heartbeat');
        Route::post('evt', 'event')->name('shop.api.agent.event');
        Route::get('commands', 'commands')->name('shop.api.agent.commands');
        Route::post('ack', 'ack')->name('shop.api.agent.ack');
        Route::post('reconcile', 'reconcile')->name('shop.api.agent.reconcile');
        // A5：执行前授权回源校验（独立于指令快照）
        Route::post('entitlement/check', 'entitlementCheck')->name('shop.api.agent.entitlement.check');
        // A4：声明式目标状态（只读；自动收敛默认关闭）
        Route::get('desired-state', 'desiredState')->name('shop.api.agent.desired-state');
        // §4.22 F1(B-13):Agent 自更新工件(只提供更高版本,防降级)
        Route::get('self-update', 'selfUpdate')->name('shop.api.agent.self-update');

        /**
         * 任务卡 S-1 · 技能包限时下载。
         *
         * 本组已挂 `agent.key`（Agent 身份）；这里再叠一层 `signed`（Laravel 签名 URL）。
         * **两重控制缺一不可**：签名 URL 会进日志/代理/截图，只靠"地址隐蔽"不构成访问控制；
         * 而只靠 agent 凭据，则任何拿到共享密钥的人可以遍历 versionId 拉走所有包。
         * 文件名 `packages` 而非 `assets`：这是**下发通道**的取包口，与 C 端鉴权下载
         * （`skills/entitlements/.../download`）是两条身份模型不同的通道。
         *
         * URL 由 `DeployTaskService::packageUrlFor()` 签发（有效期见
         * `config/deploy_gateways.package_url_ttl_minutes`）。
         */
        Route::get('packages/{versionId}', [AgentPackageController::class, 'download'])
            ->whereNumber('versionId')
            ->middleware('signed')
            ->name('shop.api.agent.package.download');
    });

    /**
     * v3.4 步骤 8 · Agent 引导(façade)—— 凭一次性 enrollment token,故意**不挂 agent.key**。
     * 装上 Agent 前设备还没有共享密钥,这是唯一入口。
     */
    Route::controller(AgentController::class)->prefix('agent')->group(function () {
        Route::post('enroll', 'enroll')->name('shop.api.agent.enroll');
    });

    /**
     * v3.4 步骤 6 · 技能供给侧管控(internal.key)—— 包检查/导入/编译/提审/审核。
     */
    Route::controller(SkillSupplyController::class)->prefix('skill-supply')->middleware(['internal.key'])->group(function () {
        Route::post('inspect', 'inspect')->name('shop.api.skill-supply.inspect');
        Route::post('import', 'import')->name('shop.api.skill-supply.import');
        Route::post('versions/{versionId}/compile', 'compile')->name('shop.api.skill-supply.compile');
        Route::post('versions/{versionId}/submit', 'submit')->name('shop.api.skill-supply.submit');
        Route::post('versions/{versionId}/review', 'review')->name('shop.api.skill-supply.review');
        Route::get('versions/{versionId}/builds', 'builds')->name('shop.api.skill-supply.builds');
        // A3 适配证据链：声明（清单 compatibility）之外，真正"被验证过"的事实单独记账。
        Route::post('versions/{versionId}/compatibility-evidence', 'storeCompatibilityEvidence')
            ->name('shop.api.skill-supply.compatibility-evidence.store');
        Route::get('versions/{versionId}/compatibility-evidence', 'compatibilityEvidence')
            ->name('shop.api.skill-supply.compatibility-evidence.index');
        // v3.4 步骤 8:熔断
        Route::post('skills/{skillId}/block', 'block')->name('shop.api.skill-supply.block');
        Route::post('skills/{skillId}/lift', 'lift')->name('shop.api.skill-supply.lift');
    });

    /**
     * v3.4 步骤 8 · 灰度发布 / 自动回滚(internal.key,平台端运维)。
     */
    Route::controller(GrayReleaseController::class)->prefix('skill-supply/gray-releases')->middleware(['internal.key'])->group(function () {
        Route::post('', 'store')->name('shop.api.gray-releases.store');
        Route::get('{id}', 'show')->name('shop.api.gray-releases.show');
        Route::post('{id}/metrics', 'metrics')->name('shop.api.gray-releases.metrics');
        Route::post('{id}/abort', 'abort')->name('shop.api.gray-releases.abort');
    });

    /**
     * v3.4 步骤 9 · 开发者门户对外 API（只认 Bearer token，见 ResolveDeveloper）。
     *
     * 放在既有 `api` 组内，继承其 `api.customer` 等中间件 —— 独立新组最容易漏挂中间件。
     * 这一层是**对外合同**：将来门户换 SPA / 小程序 web-view 直接消费，数据层不用动。
     *
     * 留位（本轮不实现，仅登记路径占位）：team / apps / credentials / analytics / finance / tools / beta
     */
    Route::controller(DevAuthController::class)->prefix('dev/auth')->group(function () {
        // 发 token：凭账号密码，故不挂开发者中间件；限流防撞库
        Route::post('token', 'token')->middleware('throttle:10,1')->name('shop.api.dev.auth.token');
        Route::post('logout', 'logout')->middleware(['api.developer.login'])->name('shop.api.dev.auth.logout');
    });

    /**
     * ⚠ 入驻端点挂的是**轻量**中间件 `api.developer.login`（只要求 token 有效）。
     *   曾经挂 `api.developer`，结果是**死锁**：中间件因"没有 developer_profile"返回 403，
     *   而创建 profile 的正是这个请求 —— 新开发者永远无法入驻。
     *   Web 侧一直用 `developer.session` 避开了这个坑（见 Routes/dev.php 注释），
     *   这里补上 API 侧的对应物。
     */
    Route::controller(DevProfileController::class)->prefix('dev')->middleware(['api.developer.login'])->group(function () {
        Route::get('profile', 'show')->name('shop.api.dev.profile.show');
        Route::post('profile', 'store')->name('shop.api.dev.profile.store');
    });

    Route::controller(DevAgreementController::class)->prefix('dev')->middleware(['api.developer'])->group(function () {
        Route::get('agreements', 'index')->name('shop.api.dev.agreements.index');
        Route::post('agreements', 'store')->name('shop.api.dev.agreements.store');
    });

    Route::controller(DeveloperSkillController::class)->prefix('dev')->middleware(['api.developer'])->group(function () {
        Route::get('sales-metrics', 'salesMetrics')->name('shop.api.dev.sales-metrics');
        Route::get('orders', 'orders')->name('shop.api.dev.orders.index');
        Route::get('orders/{id}', 'showOrder')->whereNumber('id')->name('shop.api.dev.orders.show');

        Route::get('skills', 'index')->name('shop.api.dev.skills.index');
        Route::post('skills', 'store')->name('shop.api.dev.skills.store');
        Route::get('skills/{skillId}', 'show')->whereNumber('skillId')->name('shop.api.dev.skills.show');
        Route::post('skills/{skillId}/versions', 'storeVersion')->whereNumber('skillId')->name('shop.api.dev.skills.versions.store');

        Route::put('versions/{versionId}', 'updateVersion')->whereNumber('versionId')->name('shop.api.dev.versions.update');
        Route::post('versions/{versionId}/assets', 'storeAsset')->whereNumber('versionId')->name('shop.api.dev.versions.assets.store');
        Route::post('versions/{versionId}/evidence', 'storeEvidence')->whereNumber('versionId')->name('shop.api.dev.versions.evidence.store');
        Route::post('versions/{versionId}/submit', 'submit')->whereNumber('versionId')->name('shop.api.dev.versions.submit');

        Route::delete('assets/{assetId}', 'destroyAsset')->whereNumber('assetId')->name('shop.api.dev.assets.destroy');
    });

    Route::controller(DevAuditController::class)->prefix('dev')->middleware(['api.developer'])->group(function () {
        Route::get('audits', 'index')->name('shop.api.dev.audits.index');
    });

    /**
     * 统一后台选择入口（Portal Backend Registry）—— 配置化返回商家后台、开发者技能后台、场景合作方后台等。
     */
    Route::controller(PortalBackendController::class)->prefix('portal')->group(function () {
        Route::get('backends', 'index')->name('shop.api.portal.backends.index');
        Route::post('backends/track', 'track')->middleware('throttle:write')->name('shop.api.portal.backends.track');
        Route::post('handoff-ticket', 'handoffTicket')->middleware(['customer', 'throttle:write'])->name('shop.api.portal.handoff-ticket');
        Route::get('summary', 'summary')->middleware(['customer'])->name('shop.api.portal.summary');
    });

    /**
     * 多租户商家后台 REST API（/api/merchant/*）—— 严格按 seller_id 隔离，禁止越权访问。
     */
    Route::controller(MerchantApiController::class)->prefix('merchant')->middleware(['api.merchant'])->group(function () {
        Route::get('context', 'context')->name('shop.api.merchant.context');
        Route::post('shops/switch', 'switchShop')->middleware('throttle:write')->name('shop.api.merchant.shops.switch');
        Route::post('shops', 'createShop')->middleware('throttle:write')->name('shop.api.merchant.shops.store');
        Route::put('shops/current', 'updateCurrentShop')->middleware('throttle:write')->name('shop.api.merchant.shops.update-current');

        Route::get('members', 'members')->name('shop.api.merchant.members.index');
        Route::post('members', 'upsertMember')->middleware('throttle:write')->name('shop.api.merchant.members.store');
        Route::put('members', 'upsertMember')->middleware('throttle:write')->name('shop.api.merchant.members.update');

        Route::get('products', 'products')->name('shop.api.merchant.products.index');
        Route::post('products', 'storeProduct')->middleware('throttle:write')->name('shop.api.merchant.products.store');
        Route::get('products/{id}', 'showProduct')->whereNumber('id')->name('shop.api.merchant.products.show');
        Route::put('products/{id}', 'updateProduct')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.products.update');
        Route::post('products/{id}/submit-review', 'submitReview')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.products.submit-review');
        Route::post('products/{id}/review-decision', 'reviewDecision')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.products.review-decision');
        Route::post('products/{id}/on-shelf', 'onShelf')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.products.on-shelf');
        Route::post('products/{id}/off-shelf', 'offShelf')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.products.off-shelf');

        Route::get('skus', 'skus')->name('shop.api.merchant.skus.index');
        Route::post('skus', 'storeSku')->middleware('throttle:write')->name('shop.api.merchant.skus.store');
        Route::put('skus/{skuId}', 'updateSku')->whereNumber('skuId')->middleware('throttle:write')->name('shop.api.merchant.skus.update');

        Route::get('rental-plans', 'rentalPlans')->name('shop.api.merchant.rental-plans.index');
        Route::post('rental-plans', 'storeRentalPlan')->middleware('throttle:write')->name('shop.api.merchant.rental-plans.store');
        Route::put('rental-plans/{planId}', 'updateRentalPlan')->whereNumber('planId')->middleware('throttle:write')->name('shop.api.merchant.rental-plans.update');

        Route::get('warehouses', 'warehouses')->name('shop.api.merchant.warehouses.index');
        Route::post('warehouses', 'storeWarehouse')->middleware('throttle:write')->name('shop.api.merchant.warehouses.store');

        Route::get('inventory', 'inventory')->name('shop.api.merchant.inventory.index');
        Route::put('inventory/{id}', 'updateInventory')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.inventory.update');
        Route::get('inventory-locks', 'inventoryLocks')->name('shop.api.merchant.inventory-locks.index');

        Route::get('orders', 'orders')->name('shop.api.merchant.orders.index');
        Route::post('orders', 'storeOrder')->middleware('throttle:write')->name('shop.api.merchant.orders.store');
        Route::get('rental-orders', 'rentalOrders')->name('shop.api.merchant.rental-orders.index');
        Route::post('orders/{id}/ship', 'shipOrder')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.orders.ship');
        Route::post('orders/{id}/handover', 'handoverOrder')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.orders.handover');
        Route::post('orders/{id}/return', 'returnOrder')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.orders.return');
        Route::post('orders/{id}/inspect', 'inspectOrder')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.orders.inspect');
        Route::post('orders/{id}/complete', 'completeOrder')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.orders.complete');
        Route::post('orders/{id}/cancel', 'cancelOrder')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.orders.cancel');

        Route::get('after-sales', 'afterSales')->name('shop.api.merchant.after-sales.index');
        Route::post('after-sales', 'storeAfterSales')->middleware('throttle:write')->name('shop.api.merchant.after-sales.store');
        Route::post('after-sales/{id}/resolve', 'resolveAfterSales')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.after-sales.resolve');

        Route::get('settlements', 'settlements')->name('shop.api.merchant.settlements.index');
        Route::post('settlements', 'storeSettlement')->middleware('throttle:write')->name('shop.api.merchant.settlements.store');
        Route::post('settlements/{id}/confirm', 'confirmSettlement')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.settlements.confirm');

        Route::get('invoices', 'invoices')->name('shop.api.merchant.invoices.index');
        Route::post('invoices', 'storeInvoice')->middleware('throttle:write')->name('shop.api.merchant.invoices.store');
        Route::post('invoices/{id}/issue', 'issueInvoice')->whereNumber('id')->middleware('throttle:write')->name('shop.api.merchant.invoices.issue');

        Route::get('audit-logs', 'auditLogs')->name('shop.api.merchant.audit-logs.index');
    });

    /**
     * Login & password recovery routes.
     */
    Route::controller(CustomerController::class)->prefix('customer')->group(function () {
        Route::post('login', 'login')->middleware('throttle:login')->name('shop.api.customers.session.create');

        Route::post('register', 'register')->middleware('throttle:login')->name('shop.api.customers.register');

        Route::post('forgot-password', 'forgotPassword')->middleware('throttle:login')->name('shop.api.customers.forgot-password');

        Route::post('reset-password', 'resetPassword')->middleware('throttle:login')->name('shop.api.customers.reset-password');

        Route::post('wechat-login', 'wechatLogin')->middleware('throttle:login')->name('shop.api.customers.wechat-login');
    });

    Route::get('robot-support-matrix', [RobotSupportMatrixController::class, 'index'])->name('shop.api.robot-support-matrix');

    Route::group(['middleware' => ['customer'], 'prefix' => 'customer'], function () {
        Route::post('logout', [CustomerController::class, 'logout'])->name('shop.api.customers.logout');

        Route::post('wechat-bind', [CustomerController::class, 'wechatBind'])->middleware('throttle:write')->name('shop.api.customers.wechat-bind');

        Route::get('overview', [CustomerController::class, 'overview'])->name('shop.api.customers.overview');

        Route::get('profile', [CustomerController::class, 'profile'])->name('shop.api.customers.profile.show');

        Route::put('profile', [CustomerController::class, 'updateProfile'])->middleware('throttle:write')->name('shop.api.customers.profile.update');

        Route::put('password', [CustomerController::class, 'updatePassword'])->middleware('throttle:write')->name('shop.api.customers.password.update');

        Route::post('deletion-request', [CustomerController::class, 'deletionRequest'])->middleware('throttle:write')->name('shop.api.customers.deletion-request');

        Route::controller(AddressController::class)->prefix('addresses')->group(function () {
            Route::get('', 'index')->name('shop.api.customers.account.addresses.index');

            Route::post('', 'store')->name('shop.api.customers.account.addresses.store');

            Route::put('edit/{id?}', 'update')->name('shop.api.customers.account.addresses.update');

            Route::delete('{id}', 'destroy')->name('shop.api.customers.account.addresses.destroy');
        });

        Route::controller(WishlistController::class)->prefix('wishlist')->group(function () {
            Route::get('', 'index')->name('shop.api.customers.account.wishlist.index');

            Route::post('', 'store')->name('shop.api.customers.account.wishlist.store');

            Route::post('{id}/move-to-cart', 'moveToCart')->name('shop.api.customers.account.wishlist.move_to_cart');

            Route::delete('all', 'destroyAll')->name('shop.api.customers.account.wishlist.destroy_all');

            Route::delete('{id}', 'destroy')->name('shop.api.customers.account.wishlist.destroy');
        });

        Route::controller(OrderController::class)->prefix('orders')->group(function () {
            Route::get('', 'index')->name('shop.api.customers.orders.index');

            Route::get('{id}', 'show')->name('shop.api.customers.orders.show');
            Route::post('{id}/cancel', 'cancel')->name('shop.api.customers.orders.cancel');
        });
    });
});
