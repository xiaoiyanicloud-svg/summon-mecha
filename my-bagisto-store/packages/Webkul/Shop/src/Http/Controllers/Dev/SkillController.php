<?php

namespace Webkul\Shop\Http\Controllers\Dev;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Webkul\Shop\Http\Controllers\Controller;
use Webkul\Shop\Models\AuditRecord;
use Webkul\Shop\Models\DeveloperProfile;
use Webkul\Shop\Models\OperationLog;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Models\SkillCompatibilityEvidence;
use Webkul\Shop\Models\SkillVersion;
use Webkul\Shop\Services\Developer\DeveloperSkillService;
use Webkul\Shop\Services\Ops\OperationLogger;
use Webkul\Shop\Services\SkillAudit\ReviewGate;
use Webkul\Shop\Services\SkillAudit\SkillPublisher;
use Webkul\Shop\Services\SkillPackage\SkillManifest;

/**
 * 开发者门户 · 我的技能 / 版本 / 传包 / 提审 —— v3.4 步骤 9。
 *
 * ⚠ 本控制器只做"校验 + 调 service + 渲染"。**归属校验一次都不在这里写** ——
 *   全部在 DeveloperSkillService 的 findOwned* 里，且一律是查询层过滤。
 *   控制器拿到的 null 一律映射成 404（不用 403，避免枚举他人资源 id）。
 */
class SkillController extends Controller
{
    public function __construct(
        protected DeveloperSkillService $skills,
        protected ReviewGate $gate,
        protected SkillPublisher $publisher,
        protected OperationLogger $ops,
    ) {}

    public function index(Request $request)
    {
        $profile = $this->profile($request);

        return view('shop::dev.skills.index', [
            'profile' => $profile,
            'skills'  => $this->skills->listSkills($profile),
            // 列表页的「创建技能」按钮据此决定：未实名不跳创建页，改为打开实名引导弹窗（S-12d）。
            // 判定统一走 service（唯一实现），门户不另判一套。弹窗只是引导，服务端拦截在 store()。
            'createGate' => $this->skills->canCreateSkill($profile),
        ]);
    }

    public function create(Request $request)
    {
        $profile = $this->profile($request);

        // 入口页如实说明"还差不差实名"（S-12a）—— 判定统一走 service，门户不另判一套。
        // 弹窗是 S-12d，本卡只在页面上如实提示。
        return view('shop::dev.skills.create', [
            'createGate' => $this->skills->canCreateSkill($profile),
        ]);
    }

    public function store(Request $request)
    {
        $payload = $request->validate([
            'name'              => ['required', 'string', 'max:191'],
            'price'             => ['required', 'numeric', 'min:0'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'description'       => ['nullable', 'string', 'max:5000'],
        ]);

        $profile = $this->profile($request);

        // 主体前置（S-12a）：未过**直接不建**，并给可识别的**固定 key** 错误 ——
        // 不靠前端弹窗兜（前端只是引导）。key 随码固定：未实名 → 'realname'，归属缺失 → 'name'。
        $gate = $this->skills->canCreateSkill($profile);

        if (! $gate['ok']) {
            return back()->withInput()->withErrors([
                $gate['code'] === 'OWNER_NOT_VERIFIED' ? 'realname' : 'name' => $gate['message'],
            ]);
        }

        $product = $this->skills->createSkill($profile, $payload);

        if (! $product) {
            return back()->withErrors(['name' => '开发者主体不完整，无法建技能。']);
        }

        return redirect()
            ->route('shop.dev.skills.show', $product->id)
            ->with('success', '技能已创建（未上架）。接下来创建版本并上传技能包。');
    }

    public function edit(Request $request, int $id)
    {
        // 归属过滤在 skillSummary 的查询层完成；不属于我 → null → 404
        $product = $this->skills->skillSummary($this->profile($request), $id);

        if (! $product) {
            abort(404);
        }

        return view('shop::dev.skills.edit', compact('product'));
    }

    public function update(Request $request, int $id)
    {
        $payload = $request->validate([
            'name'              => ['required', 'string', 'max:191'],
            'price'             => ['required', 'numeric', 'min:0'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'description'       => ['nullable', 'string', 'max:5000'],
        ]);

        $profile = $this->profile($request);

        // 留痕要能回答"从什么改成了什么"，所以改之前先取一份旧值
        // （skillSummary 同样带归属过滤；拿不到就当 null，不阻断本次更新）
        $before = $this->skills->skillSummary($profile, $id);

        $product = $this->skills->updateSkill($profile, $id, $payload);

        if (! $product) {
            abort(404);
        }

        // 改价是"涉及钱的操作"，必须留痕（operation_log 的唯一入口是 OperationLogger）
        $this->ops->log(
            OperationLog::ACTOR_SELLER,
            $profile->seller_id,
            'skill.update',
            'product',
            $id,
            [
                // before 取改前的 flat 值，after 直接取本次提交值 —— 不依赖模型属性解析，读到的就是落库的那个数
                'before' => ['name' => $before->name ?? null, 'price' => $before->price ?? null],
                'after'  => ['name' => $payload['name'], 'price' => $payload['price']],
            ]
        );

        return redirect()
            ->route('shop.dev.skills.show', $id)
            ->with('success', '技能信息已更新。');
    }

    public function show(Request $request, int $id)
    {
        $profile = $this->profile($request);

        // 归属过滤在 skillSummary 的查询层完成
        $product = $this->skills->skillSummary($profile, $id);

        if (! $product) {
            // 他人的技能与不存在的技能**返回同一个 404** —— 状态码差异会变成枚举工具
            abort(404);
        }

        $versions = SkillVersion::query()
            ->where('product_id', $product->id)
            ->where('seller_id', $profile->seller_id)
            ->with(['assets', 'compatibilityEvidence'])
            ->orderByDesc('id')
            ->get();

        // 逐层闸门状态 —— 复用 `ReviewGate`（"能不能发布"的唯一定义处），
        // 门户里**不另写一份判定**：两份判定迟早会不一致，而开发者读到的必须是平台真正在执行的那份。
        // 未接入的层由 ReviewGate 如实报「未接入」，不会伪装成"已通过"。
        $gates = $versions->mapWithKeys(fn ($v) => [
            $v->id => $this->gate->evaluate($product->id, $v->id),
        ])->all();

        // 主体资格（任务卡 D-5）—— 判定的**唯一实现**是 SkillPublisher::ownerQualification()，
        // 门户只调它、不另写一份（两份判定迟早漂移）。上面查版本时已按 seller_id 过滤到本主体，
        // 一页之内所有版本同属一个 seller，故取一次即可。
        $ownerQualification = $versions->isNotEmpty()
            ? $this->publisher->ownerQualification($versions->first())
            : null;

        // 逐版本的「申请上架」时间（任务卡 S-3a）—— 只有一个读法（service 内），
        // 视图据此把「申请上架」按钮换成"已于 … 申请，等待处理"。
        $listingRequestedAt = $this->skills->listingRequestedAt($versions->pluck('id')->all());

        // 逐版本的历史审核记录（含 L0 / L2 驳回原因明细）
        $auditByVersion = AuditRecord::query()
            ->where('skill_id', $product->id)
            ->orderByDesc('id')
            ->get()
            ->groupBy('version_id');

        return view('shop::dev.skills.show', compact(
            'product',
            'versions',
            'gates',
            'ownerQualification',
            'listingRequestedAt',
            'auditByVersion'
        ));
    }

    public function storeVersion(Request $request, int $id)
    {
        $payload = $request->validate([
            'version'             => ['required', 'string', 'max:32'],
            'channel'             => ['nullable', 'string', 'in:'.implode(',', SkillVersion::CHANNELS)],
            'license_mode'        => ['nullable', 'string', 'in:'.implode(',', SkillVersion::LICENSE_MODES)],
            'max_activations'     => ['nullable', 'integer', 'min:1', 'max:100000'],
            'valid_days'          => ['nullable', 'integer', 'min:1', 'max:36500'],
            'min_robot_version'   => ['nullable', 'string', 'max:64'],
            'risk_level'          => ['nullable', 'string', 'in:low,medium,high'],
            'delivery_channels'   => ['nullable', 'array'],
            'delivery_channels.*' => ['string', 'in:'.implode(',', SkillAsset::DELIVERY_CHANNELS)],
            'permissions'         => ['nullable', 'array'],
            'permissions.*'       => ['string', 'in:'.implode(',', SkillManifest::PERMISSION_WHITELIST)],
            'target_models'       => ['nullable', 'string', 'max:500'],
            'changelog'           => ['nullable', 'string', 'max:2000'],
            'install_guide'       => ['nullable', 'string', 'max:5000'],
        ]);

        $version = $this->skills->createVersion($this->profile($request), $id, $payload);

        if (! $version) {
            abort(404);
        }

        return redirect()
            ->route('shop.dev.skills.show', $id)
            ->with('success', '版本已创建（draft）。请上传技能包后提交审核。');
    }

    /**
     * 更新草稿/被驳回版本的配置与说明（三级/四级闭环）。
     */
    public function updateVersion(Request $request, int $versionId)
    {
        $payload = $request->validate([
            'channel'             => ['nullable', 'string', 'in:'.implode(',', SkillVersion::CHANNELS)],
            'license_mode'        => ['nullable', 'string', 'in:'.implode(',', SkillVersion::LICENSE_MODES)],
            'max_activations'     => ['nullable', 'integer', 'min:1', 'max:100000'],
            'valid_days'          => ['nullable', 'integer', 'min:1', 'max:36500'],
            'min_robot_version'   => ['nullable', 'string', 'max:64'],
            'risk_level'          => ['nullable', 'string', 'in:low,medium,high'],
            'delivery_channels'   => ['nullable', 'array'],
            'delivery_channels.*' => ['string', 'in:'.implode(',', SkillAsset::DELIVERY_CHANNELS)],
            'permissions'         => ['nullable', 'array'],
            'permissions.*'       => ['string', 'in:'.implode(',', SkillManifest::PERMISSION_WHITELIST)],
            'target_models'       => ['nullable', 'string', 'max:500'],
            'changelog'           => ['nullable', 'string', 'max:2000'],
            'install_guide'       => ['nullable', 'string', 'max:5000'],
        ]);

        // 当复选框全部取消勾选时，允许清空为 null
        $payload['delivery_channels'] = $request->input('delivery_channels', []);
        $payload['permissions'] = $request->input('permissions', []);

        $result = $this->skills->updateVersion($this->profile($request), $versionId, $payload);

        if (! $result) {
            abort(404);
        }

        if (! $result['ok']) {
            return back()->withErrors(['version_update' => $result['message']]);
        }

        return back()->with('success', $result['message']);
    }

    /**
     * 开发者自检下载自己上传的交付物（四级闭环）。
     */
    public function downloadAsset(Request $request, int $assetId)
    {
        $asset = $this->skills->findOwnedAsset($this->profile($request), $assetId);

        if (! $asset) {
            abort(404);
        }

        if (! $asset->fileExists() || ! $asset->file_path) {
            return back()->withErrors(['asset' => '该交付物不是文件载体或物理文件不存在，无法下载。']);
        }

        return Storage::disk(SkillAsset::disk())->download(
            $asset->file_path,
            $asset->file_name ?: ('skill-asset-'.$asset->id.'.skill')
        );
    }

    /**
     * 移除草稿/被驳回版本的交付物（四级闭环）。
     */
    public function destroyAsset(Request $request, int $assetId)
    {
        $result = $this->skills->deleteAsset($this->profile($request), $assetId);

        if (! $result) {
            abort(404);
        }

        if (! $result['ok']) {
            return back()->withErrors(['asset' => $result['message']]);
        }

        return back()->with('success', $result['message']);
    }

    /**
     * 登记版本自测/仿真/真机适配证据（四级闭环）。
     */
    public function storeEvidence(Request $request, int $versionId)
    {
        $payload = $request->validate([
            'model_code'       => ['required', 'string', 'max:64'],
            'source'           => ['required', 'string', 'in:'.implode(',', SkillCompatibilityEvidence::SOURCES)],
            'evidence_type'    => ['required', 'string', 'in:'.implode(',', SkillCompatibilityEvidence::EVIDENCE_TYPES)],
            'result'           => ['required', 'string', 'in:'.implode(',', SkillCompatibilityEvidence::RESULTS)],
            'firmware_version' => ['nullable', 'string', 'max:64'],
            'sdk_version'      => ['nullable', 'string', 'max:64'],
            'agent_version'    => ['nullable', 'string', 'max:64'],
            'device_did'       => ['nullable', 'string', 'max:64'],
            'asset_id'         => ['nullable', 'integer', 'min:1'],
            'asset_hash'       => ['nullable', 'string', 'size:64'],
            'request_no'       => ['nullable', 'string', 'max:80'],
            'development_version' => ['nullable', 'string', 'max:64'],
            'steps'            => ['nullable', 'string', 'max:2000'],
            'limits'           => ['nullable', 'string', 'max:1000'],
            'summary'          => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->skills->recordCompatibilityEvidence($this->profile($request), $versionId, $payload);

        if (! $result) {
            abort(404);
        }

        if (! $result['ok']) {
            return back()->withErrors(['evidence' => $result['message']]);
        }

        return back()->with('success', $result['message']);
    }

    public function upload(Request $request, int $versionId)
    {
        $payload = $request->validate([
            'carrier_type' => ['required', 'string', 'in:'.implode(',', SkillAsset::CARRIER_TYPES)],
            'entrypoint'   => ['nullable', 'string', 'max:191'],
            'payload_json' => ['nullable', 'string', 'max:10000'],
            'sha256'       => ['nullable', 'string', 'size:64'],
            'file'         => ['nullable', 'file', 'max:'.$this->maxAssetKb()],
        ]);

        if (! empty($payload['payload_json'])) {
            $decoded = json_decode($payload['payload_json'], true);
            if (is_array($decoded)) {
                $payload['payload'] = $decoded;
            } else {
                return back()->withErrors(['payload_json' => '载荷 JSON 格式无效，必须为合法 JSON 对象。']);
            }
            unset($payload['payload_json']);
        }

        $result = $this->skills->uploadAsset(
            $this->profile($request),
            $versionId,
            $payload,
            $request->file('file')
        );

        // null = 版本不存在或不属于我
        if (! $result) {
            abort(404);
        }

        if (! $result->ok) {
            return back()->withErrors(['file' => $result->message]);
        }

        // 用 service 给的提示语，而不是这里另写一句：在审版本被**换包**时，service 会把版本
        // 退回草稿，提示语里必须带上这件事（静默的状态回退会让开发者以为提审还在）。
        return back()->with('success', $result->message);
    }

    /**
     * 下载标准示例 .skill 包（供开发者参考结构或直接改造）。
     */
    public function sample(Request $request, int $versionId)
    {
        $kind = (string) $request->query('kind', 'motion');
        $sample = $this->skills->buildSampleForVersion($this->profile($request), $versionId, ['kind' => $kind]);

        if (! $sample) {
            abort(404);
        }

        return response()->download(
            $sample->getRealPath(),
            $sample->getClientOriginalName(),
            ['Content-Type' => 'application/zip']
        )->deleteFileAfterSend(true);
    }

    public function submit(Request $request, int $versionId)
    {
        $result = $this->skills->submitForReview($this->profile($request), $versionId);

        if (! $result) {
            abort(404);
        }

        if (! $result['ok']) {
            // 驳回理由要让开发者看得见（计划 C 组）
            return back()->withErrors([
                'submit' => $result['message'].(isset($result['errors']) && $result['errors']
                    ? ' '.implode(' / ', (array) $result['errors'])
                    : ''),
            ]);
        }

        return back()->with('success', $result['message']);
    }

    public function audits(Request $request)
    {
        $profile = $this->profile($request);

        return view('shop::dev.audits.index', [
            'records'       => $this->skills->listAudits($profile),
            'operationLogs' => $this->skills->listOperationLogs($profile),
        ]);
    }

    /**
     * 撤回提审（任务卡 D-3 · D）—— 只做校验 + 调 service + 重定向。
     *
     * 归属过滤在 DeveloperSkillService::findOwnedVersion（查询层）；拿不到 → 404。
     */
    public function withdraw(Request $request, int $versionId)
    {
        $profile = $this->profile($request);

        $result = $this->skills->withdrawVersion($profile, $versionId);

        if (! $result) {
            abort(404);
        }

        if (! $result['ok']) {
            return back()->withErrors(['withdraw' => $result['message']]);
        }

        // 撤回是影响"这个版本在不在审核队列里"的动作，留痕（唯一入口 OperationLogger）
        $version = $result['version'];

        $this->ops->log(
            OperationLog::ACTOR_SELLER,
            $profile->seller_id,
            'skill.version.withdraw',
            'skill_version',
            $version->id,
            [
                'product_id' => $version->product_id,
                'version'    => $version->version,
                'from'       => SkillVersion::STATUS_IN_REVIEW,
                'to'         => SkillVersion::STATUS_DRAFT,
            ]
        );

        return back()->with('success', $result['message']);
    }

    /**
     * 下架技能（任务卡 D-3 · E）—— 只做校验 + 调 service + 重定向。
     *
     * 理由必填：这是影响**买家可见性**的动作，留痕要能解释"为什么下架"。
     * 归属过滤在 DeveloperSkillService::findOwnedSkill（查询层）；拿不到 → 404。
     *
     * ⚠ 刻意**没有** online（重新上架）入口：下架是单向的，重新上架走"运营发布"或
     *   "重新提审 → 发布"。不要顺手补一个 self-online 路由。
     */
    public function offline(Request $request, int $id)
    {
        $payload = $request->validate([
            'reason' => ['required', 'string', 'min:2', 'max:500'],
        ]);

        $profile = $this->profile($request);

        $result = $this->skills->takeOffline($profile, $id);

        if (! $result) {
            abort(404);
        }

        if (! $result['ok']) {
            return back()->withErrors(['offline' => $result['message']]);
        }

        $this->ops->log(
            OperationLog::ACTOR_SELLER,
            $profile->seller_id,
            'skill.offline',
            'product',
            $id,
            ['reason' => $payload['reason']]
        );

        return back()->with('success', $result['message']);
    }

    /**
     * 申请上架（任务卡 S-3a）—— 把「闸门已过、还没上架」的版本交接给运营。
     *
     * ⚠ 这不是发布：上架权归运营（2026-10-16 拍板）。本动作**只产生一条交接信号 + 留痕**
     *   （写 `operation_log`），绝不动版本/商品状态、绝不调 `SkillPublisher`。
     *   受理条件（闸门已过、商品尚不可售、同版本未重复申请）全部收敛在
     *   `DeveloperSkillService::requestListing()`，控制器只做校验 + 调 service + 重定向。
     *
     * 归属过滤在 service 查询层；拿不到（不属于我 / 版本不属于该技能）→ 404（不用 403，避免枚举 id）。
     * 版本号由表单 body 传入（技能 id 在 URL）—— 闸门是**逐版本**判的，信号也挂在版本上。
     */
    public function requestListing(Request $request, int $id)
    {
        $payload = $request->validate([
            'version_id' => ['required', 'integer'],
        ]);

        $result = $this->skills->requestListing(
            $this->profile($request),
            $id,
            (int) $payload['version_id']
        );

        if (! $result) {
            abort(404);
        }

        if (! $result['ok']) {
            // 错误码 + 人话（如 GATE_NOT_PASSED / ALREADY_SELLABLE）—— 开发者据此知道下一步做什么
            return back()->withErrors(['request_listing' => $result['message']]);
        }

        return back()->with('success', $result['message']);
    }

    /**
     * 开发者交易与授权订单列表（闭环 L3/L4）。
     */
    public function orders(Request $request)
    {
        $profile = $this->profile($request);
        $filters = $request->only(['status', 'product_id', 'keyword']);
        $orders = $this->skills->listOrders($profile, $filters, (int) $request->input('per_page', 15));
        $metrics = $this->skills->salesMetrics($profile);
        $ownedSkills = $this->skills->listSkills($profile);

        return view('shop::dev.orders.index', [
            'profile'     => $profile,
            'orders'      => $orders,
            'metrics'     => $metrics,
            'filters'     => $filters,
            'ownedSkills' => $ownedSkills,
        ]);
    }

    /**
     * 单个授权订单详情（Anti-IDOR，查不到 404）。
     */
    public function showOrder(Request $request, int $id)
    {
        $profile = $this->profile($request);
        $order = $this->skills->findOwnedOrder($profile, $id);

        if (! $order) {
            abort(404);
        }

        if ($request->wantsJson()) {
            return response()->json(['message' => 'ok', 'data' => $order]);
        }

        return redirect()->route('shop.dev.orders.index', ['view_order_id' => $id]);
    }

    protected function profile(Request $request): DeveloperProfile
    {
        // 由 `developer` 中间件放入（见 AuthenticateDeveloper）
        return $request->attributes->get('developer_profile');
    }

    /**
     * 上传上限与 internal.key 通道**共用同一个配置**，不另立一份，免得上限漂移。
     */
    protected function maxAssetKb(): int
    {
        return (int) config('skill_delivery.max_asset_kb', 51200);
    }
}
