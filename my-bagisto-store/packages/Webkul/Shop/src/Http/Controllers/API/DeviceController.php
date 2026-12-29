<?php

namespace Webkul\Shop\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Product\Models\ProductProxy;
use Webkul\Sales\Models\OrderProxy;
use Webkul\Shop\Models\Device;
use Webkul\Shop\Models\DeviceBinding;
use Webkul\Shop\Models\DeviceModel;
use Webkul\Shop\Models\OperationLog;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Deploy\DeviceCredentialService;
use Webkul\Shop\Services\Ops\OperationLogger;
use Webkul\Shop\Services\SkillDelivery\DeviceBindingService;
use Webkul\Shop\Services\SkillDelivery\SkillDeliveryCompensator;
use Webkul\Shop\Services\SkillDelivery\SkillDeliveryManager;

/**
 * 我的设备 —— 用户登记/管理自己实际拥有的机器。
 *
 * 这是项目里第一个「设备」接口:在此之前只有"机型"(商品),没有"实例"。
 * 技能要"用到机器上",缺的就是这一层。
 *
 * ⚠ 所有查询一律按 customer_id 过滤。项目里有一个反面教材:
 *   OrderController::guestIndex() 用 whereNull('customer_id'),会返回**所有游客的订单**,
 *   没有任何本机过滤 —— 那个坑绝不能在这里复现。
 *
 * ⚠ 语义边界(务必守住,别在界面上说成"绑定"):
 *   SN 由用户自填,平台**没有任何渠道验证这台机器真实存在** —— 填什么 SN 都算数。
 *   所以这里做的是「登记」,不是「绑定」;对外文案也必须这么写。
 *   等厂商开放设备接口(参考宇树/智元那种"机器人播报验证码、厂商云校验"的机制)
 *   之后,才能把 devices.verify_status 写成 verified,那时才谈得上"绑定"。
 *   状态字段见 Device::VERIFY_REGISTERED / VERIFY_VERIFIED。
 *
 * 唯一键按 (customer_id, sn) 划,避免被人抢注别人的 SN。
 */
class DeviceController extends APIController
{
    public function __construct(protected OperationLogger $oplog) {}

    /**
     * GET /api/device-models —— 平台标准机器人机型字典（18 款基线 + 诚实 L1/L2/L3 兼容性分级）。
     *
     * 严守红线（ai-project-brief §2.3）：
     *   - active + 具备可用交付通道 -> L1 可交付（承诺可用通道下发）
     *   - display_only             -> L3 仅展示（不承诺开箱即用、不发售）
     */
    public function models(): JsonResponse
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('device_model')) {
            return response()->json(['data' => []]);
        }

        $rows = DeviceModel::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $rows->map(function (DeviceModel $m) {
                $channels = is_array($m->comm_channels) ? $m->comm_channels : [];
                $isActive = $m->status === DeviceModel::STATUS_ACTIVE;
                $hasAgent = in_array(SkillAsset::DELIVERY_AGENT, $channels, true);
                $hasManual = in_array(SkillAsset::DELIVERY_MANUAL, $channels, true) || $channels !== [];

                if (! $isActive) {
                    $tier = 'L3';
                    $tierLabel = 'L3 仅展示';
                } elseif ($hasAgent || $hasManual) {
                    $tier = 'L1';
                    $tierLabel = 'L1 可交付';
                } else {
                    $tier = 'L2';
                    $tierLabel = 'L2 可适配';
                }

                return [
                    'id'                 => $m->id,
                    'brand'              => $m->brand,
                    'model_code'         => $m->model_code,
                    'model_name'         => $m->model_name,
                    'vendor_code'        => $m->vendor_code,
                    'degrees_of_freedom' => $m->degrees_of_freedom,
                    'compute_platform'   => $m->compute_platform,
                    'comm_channels'      => $channels,
                    'status'              => $m->status,
                    'support_level'       => $tier,
                    'support_level_label' => $tierLabel,
                    'compatibility_tier'  => $tier,
                    'compatibility_label' => $tierLabel,
                ];
            })->values(),
        ]);
    }

    /**
     * 我的设备列表,每台带上已获得的技能。
     */
    public function index(): JsonResponse
    {
        $customer = auth()->guard('customer')->user();

        $devices = Device::query()
            ->where('customer_id', $customer->id)
            ->where('bind_status', Device::STATUS_BOUND)
            ->with(['product', 'entitlements.product'])
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $devices->map(fn (Device $device) => $this->format($device))->values(),
        ]);
    }

    /**
     * 登记一台设备。
     *
     * ⚠ 注意措辞:平台无法核验这台机器真实存在,这是「登记」不是「绑定」。
     *   返回体里的 verify_status 会如实标出「未核验」。
     */
    public function store(Request $request): JsonResponse
    {
        $customer = auth()->guard('customer')->user();

        $payload = $request->validate([
            'sn'            => ['required', 'string', 'max:64'],
            'product_id'    => ['nullable', 'integer'],
            'model_id'      => ['nullable', 'integer'],
            'display_name'  => ['nullable', 'string', 'max:191'],
            // B-19:一机一码(工信部编码)。可选 —— 拿到就录,拿不到不拦登记。
            'national_code' => ['nullable', 'string', 'max:40'],
        ]);

        $sn = trim($payload['sn']);

        if ($sn === '') {
            return $this->fail(ApiErrorCode::DEVICE_SN_REQUIRED, '请填写设备 SN。', 422);
        }

        // B-19:一机一码的录入与校验。平台无法向工信部核验真伪(无外部通道),
        //   只保证两件事:形状合法、且**全局唯一**(一机一码的本义)。
        $national = $this->validateNationalCode($payload['national_code'] ?? null);

        if (! $national['ok']) {
            return $this->fail(ApiErrorCode::DEVICE_NATIONAL_CODE_INVALID, '一机一码格式不正确(应为 8–40 位字母、数字或连字符)。', 422);
        }

        $nationalCode = $national['code'];

        if ($nationalCode !== null && DeviceBinding::query()->where('national_code', $nationalCode)->exists()) {
            return $this->fail(ApiErrorCode::DEVICE_NATIONAL_CODE_DUPLICATE, "一机一码 {$nationalCode} 已被其他设备占用。", 422);
        }

        // 同一账号下 SN 不能重复。这里显式查一次是为了给前端一句人话,
        // 数据库上还有 uk_devices_owner_sn 唯一键兜底并发。
        $exists = Device::query()
            ->where('customer_id', $customer->id)
            ->where('sn', $sn)
            ->where('bind_status', Device::STATUS_BOUND)
            ->exists();

        if ($exists) {
            return $this->fail(ApiErrorCode::DEVICE_SN_DUPLICATE, "设备 {$sn} 已经登记过了。", 422);
        }

        $device = Device::create([
            'customer_id'  => $customer->id,
            'sn'           => $sn,
            'product_id'   => $this->validProductId($payload['product_id'] ?? null),
            'display_name' => $payload['display_name'] ?? null,
            'bind_status'  => Device::STATUS_BOUND,
            'bound_at'     => now(),
        ]);

        // v3.4 步骤 2.3:同步补建 device_binding(设备唯一真相源),回填 devices.binding_id。
        // ⚠ 吞异常:这只是"补建绑定",失败不应影响"登记设备"这条主链路
        //   (与 Listeners/SkillDelivery 同样的防御姿态)。
        try {
            $binding = app(\Webkul\Shop\Services\SkillDelivery\DeviceBindingService::class)->ensureForDevice($device, $nationalCode);
            if ($binding && ! empty($payload['model_id']) && \Illuminate\Support\Facades\Schema::hasTable('device_model')) {
                if (DeviceModel::query()->whereKey((int) $payload['model_id'])->exists()) {
                    $binding->model_id = (int) $payload['model_id'];
                    $binding->save();
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // 登记后可自动认领:把该用户此前"待指派"的技能授权落到这台设备上。
        // 认领里每条都有 try/catch(见 claimPendingEntitlements),不会把登记整体打成 500。
        $claim = $this->claimPendingEntitlements($customer->id, $device);

        // X4 · 设备登记留痕(D1 设备真相源)。设备绑定/解绑此前 Shop 侧一处不留痕,
        //   出事要追"谁改绑了设备"时查无此人。log() 非 logOrFail:登记是用户的正常动作,
        //   审计写不进去不该让登记失败。
        $this->oplog->log(
            OperationLog::ACTOR_CUSTOMER,
            $customer->id,
            'device.register',
            'device',
            $device->id,
            ['sn' => $device->sn, 'product_id' => $device->product_id],
            $request->ip(),
        );

        return response()->json([
            // 有技能没下来就直说 —— 否则用户看到"已登记"、却发现技能页还是"待安装",无从判断
            'message' => $claim['failed'] > 0
                ? "设备已登记,但有 {$claim['failed']} 个技能交付待平台处理。"
                : '设备已登记。',
            'data'    => $this->format($device->fresh(['product', 'entitlements.product'])),
            'claim'   => $claim,
        ], 201);
    }

    /**
     * 改备注 / 换机型。
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $customer = auth()->guard('customer')->user();

        $device = $this->findOwned($customer->id, $id);

        if (! $device) {
            return $this->fail(ApiErrorCode::DEVICE_NOT_FOUND, '设备不存在。', 404);
        }

        $payload = $request->validate([
            'product_id'    => ['nullable', 'integer'],
            'model_id'      => ['nullable', 'integer'],
            'display_name'  => ['nullable', 'string', 'max:191'],
            // B-19:补录一机一码(登记时漏填的,这里可补)
            'national_code' => ['nullable', 'string', 'max:40'],
        ]);

        // B-19:补录一机一码 —— 形状 + 全局唯一,与登记同一套判据。
        // ⚠ 只写真相源(binding),不写 devices:该列本就在 binding 上(计划 §3.2)。
        $nationalCode = null;
        $hasNationalInput = array_key_exists('national_code', $payload) && trim((string) $payload['national_code']) !== '';

        if ($hasNationalInput) {
            $national = $this->validateNationalCode($payload['national_code']);

            if (! $national['ok']) {
                return $this->fail(ApiErrorCode::DEVICE_NATIONAL_CODE_INVALID, '一机一码格式不正确(应为 8–40 位字母、数字或连字符)。', 422);
            }

            $nationalCode = $national['code'];

            // 别的设备占了同一个码 → 拒(排除自己已占的那条)
            $taken = DeviceBinding::query()
                ->where('national_code', $nationalCode)
                ->where('devices_id', '!=', $device->id)
                ->exists();

            if ($taken) {
                return $this->fail(ApiErrorCode::DEVICE_NATIONAL_CODE_DUPLICATE, "一机一码 {$nationalCode} 已被其他设备占用。", 422);
            }
        }

        if (array_key_exists('display_name', $payload)) {
            $device->display_name = $payload['display_name'];
        }

        if (array_key_exists('product_id', $payload)) {
            $device->product_id = $this->validProductId($payload['product_id']);
        }

        $device->save();

        $hasModelInput = array_key_exists('model_id', $payload);
        if ($hasNationalInput || $hasModelInput) {
            $binding = app(\Webkul\Shop\Services\SkillDelivery\DeviceBindingService::class)->ensureForDevice($device);
            if ($binding) {
                if ($hasNationalInput) {
                    $binding->national_code = $nationalCode;
                }
                if ($hasModelInput) {
                    $mid = $payload['model_id'] ? (int) $payload['model_id'] : null;
                    $binding->model_id = ($mid && \Illuminate\Support\Facades\Schema::hasTable('device_model') && DeviceModel::query()->whereKey($mid)->exists())
                        ? $mid
                        : null;
                }
                $binding->save();
            }
        }

        // X4 · 设备改动留痕(改机型会影响兼容性判定,值得留痕)
        $this->oplog->log(
            OperationLog::ACTOR_CUSTOMER,
            $customer->id,
            'device.update',
            'device',
            $device->id,
            ['sn' => $device->sn, 'product_id' => $device->product_id, 'display_name' => $device->display_name],
            $request->ip(),
        );

        return response()->json([
            'message' => '已更新。',
            'data'    => $this->format($device->fresh(['product', 'entitlements.product'])),
        ]);
    }

    /**
     * 解绑。
     *
     * 移除(软处理,置 revoked)而不是物理删:skill_entitlements.device_id 还指着它,
     * 删了会让历史授权失去归属。真正要回收授权请走订单取消那条路。
     */
    public function destroy(int $id): JsonResponse
    {
        $customer = auth()->guard('customer')->user();

        $device = $this->findOwned($customer->id, $id);

        if (! $device) {
            return $this->fail(ApiErrorCode::DEVICE_NOT_FOUND, '设备不存在。', 404);
        }

        // D1 · 一次事务写两处真相:登记视图(`devices`)与唯一真相源(`device_binding`)。
        // 此前只改 `devices.bind_status` —— 界面显示"已解绑",而下发链路**只认 binding**
        // (见 `DeployTaskService::dispatch()`),于是同一台机器"平台说解绑了、却还能收到下发"。
        // 两处必须一起翻,任一失败一起回滚,不留半解绑的分叉态。
        DB::transaction(function () use ($device) {
            $device->bind_status = Device::STATUS_REVOKED;
            $device->save();

            app(DeviceBindingService::class)->unbind($device);
        });

        // X4 · 解绑留痕:谁在何时把哪台设备解绑了 —— 这是事故复盘时的高频问题。
        $this->oplog->log(
            OperationLog::ACTOR_CUSTOMER,
            $customer->id,
            'device.unbind',
            'device',
            $device->id,
            ['sn' => $device->sn],
            request()->ip(),
        );

        return response()->json(['message' => '已解绑。']);
    }

    /**
     * 签发一次性 Agent 安装 token(v3.4 步骤 8)。
     *
     * 装 Agent 前设备还没有共享密钥,先用这个一次性 token 到 /api/agent/enroll 换身份。
     * token **只存哈希**(meta.agent_enroll),过期即废、用完即清。
     */
    public function agentToken(int $id): JsonResponse
    {
        $customer = auth()->guard('customer')->user();

        $device = $this->findOwned($customer->id, $id);

        if (! $device) {
            return $this->fail(ApiErrorCode::DEVICE_NOT_FOUND, '设备不存在。', 404);
        }

        // 确保 binding 存在(登记时补建若被吞掉异常,这里再兜一次)
        $binding = ($device->binding_id ? DeviceBinding::find($device->binding_id) : null)
            ?: app(\Webkul\Shop\Services\SkillDelivery\DeviceBindingService::class)->ensureForDevice($device);

        if (! $binding) {
            return $this->fail(ApiErrorCode::DEVICE_BINDING_MISSING, '设备绑定尚未建立,请重新登记设备。', 422);
        }

        $plain = bin2hex(random_bytes(24));
        $expiresAt = now()->addMinutes(30);

        $meta = is_array($binding->meta) ? $binding->meta : [];
        $meta['agent_enroll'] = [
            'token_hash' => hash('sha256', $plain),
            'expires_at' => $expiresAt->toDateTimeString(),
        ];
        $binding->meta = $meta;
        $binding->save();

        // X4 · 一次性 Agent 安装 token 的签发留痕(不记明文 token —— 那等于把凭据抄进审计表)。
        $this->oplog->log(
            OperationLog::ACTOR_CUSTOMER,
            $customer->id,
            'device.agent_token_issue',
            'device',
            $device->id,
            ['sn' => $device->sn, 'expires_at' => $expiresAt->toDateTimeString()],
            request()->ip(),
        );

        $base = rtrim(config('app.url'), '/');

        return response()->json([
            'message' => '安装 token 已签发(30 分钟内有效,一次性)。',
            'data'    => [
                'token'      => $plain,
                'expires_at' => $expiresAt->toDateTimeString(),
                'server_url' => $base,
                // ⚠ 两处易错:
                //   1. 路径是 /agent/setup.sh 而非 install.sh —— 含 `/install` 的路径会被
                //      Bagisto Installer 的 CanInstall 中间件重定向到 /admin(见 store-front-routes.php);
                //   2. `--token` 必须经 `bash -s --` 传入,否则被 bash 自己当选项吃掉。
                'command'    => "curl -fsSL {$base}/agent/setup.sh | bash -s -- --token {$plain}",
            ],
        ]);
    }

    /**
     * 吊销某台设备的 per-device Agent 凭据(§4.22 F1 / B-12)。
     *
     * 换机 / 疑似泄露时**单独吊销这一台** —— 不影响其它设备。吊销后该设备的证书与 secret
     * 一律失效,且中间件**不回退共享密钥**(否则吊销形同虚设)。吊销后需重新取安装 token 配对。
     */
    public function revokeAgentCredential(int $id): JsonResponse
    {
        $customer = auth()->guard('customer')->user();

        $device = $this->findOwned($customer->id, $id);

        if (! $device) {
            return $this->fail(ApiErrorCode::DEVICE_NOT_FOUND, '设备不存在。', 404);
        }

        $binding = ($device->binding_id ? DeviceBinding::find($device->binding_id) : null)
            ?: DeviceBinding::query()->where('sn', $device->sn)->first();

        if (! $binding) {
            return $this->fail(ApiErrorCode::DEVICE_BINDING_MISSING, '设备绑定尚未建立。', 422);
        }

        if (! app(DeviceCredentialService::class)->revoke($binding)) {
            return $this->fail(ApiErrorCode::AGENT_CREDENTIAL_INVALID, '该设备当前没有可吊销的凭据。', 404);
        }

        $this->oplog->log(
            OperationLog::ACTOR_CUSTOMER,
            $customer->id,
            'device.agent_credential_revoke',
            'device',
            $device->id,
            ['sn' => $device->sn],
            request()->ip(),
        );

        return response()->json(['message' => '设备凭据已吊销,需重新配对。']);
    }

    /**
     * 取本账号下的一台设备 —— 永远带 customer_id 条件。
     */
    protected function findOwned(int $customerId, int $id): ?Device
    {
        return Device::query()
            ->where('customer_id', $customerId)
            ->where('id', $id)
            ->first();
    }

    /**
     * 校验机型商品存在,否则置 NULL(用户没选机型是合法状态)。
     */
    protected function validProductId($productId): ?int
    {
        if (! $productId) {
            return null;
        }

        $exists = ProductProxy::modelClass()::whereKey($productId)->exists();

        return $exists ? (int) $productId : null;
    }

    /**
     * 把该用户尚未指派设备的技能授权,认领到刚登记的这台设备上。
     *
     * 只在该用户名下且 device_id 为空的授权上生效 —— 多台设备时不会互相抢。
     * 认领后仅对没有未解决失败的授权交付,已有失败周期交给平台补偿。
     *
     * @return array{claimed:int, failed:int} 下发成功 / 失败的条数
     */
    protected function claimPendingEntitlements(int $customerId, Device $device): array
    {
        $pending = SkillEntitlement::query()->where('customer_id', $customerId)
            ->whereNull('device_id')->where('status', SkillEntitlement::STATUS_PENDING_BIND)
            ->orderBy('product_id')->orderBy('id')->get(['id', 'order_id', 'order_item_id', 'product_id']);
        $manager = app(SkillDeliveryManager::class);
        $compensator = app(SkillDeliveryCompensator::class);
        $claimed = 0;
        $failed = 0;

        foreach ($pending as $identity) {
            try {
                $outcome = DB::transaction(function () use ($identity, $customerId, $device, $manager, $compensator) {
                    if ($identity->order_id) {
                        OrderProxy::modelClass()::query()->whereKey($identity->order_id)->lockForUpdate()->first();
                    }
                    if ($identity->order_item_id) {
                        DB::table('order_items')->where('id', $identity->order_item_id)->lockForUpdate()->first();
                    }
                    // Match recovery and kill-switch order before nested recordFailure.
                    DB::table('products')->where('id', $identity->product_id)->lockForUpdate()->first();
                    $entitlement = SkillEntitlement::query()->whereKey($identity->id)->where('customer_id', $customerId)
                        ->where('order_id', $identity->order_id)->where('order_item_id', $identity->order_item_id)
                        ->where('product_id', $identity->product_id)->lockForUpdate()->first();
                    // A competing registration may already have claimed it.
                    if (! $entitlement || $entitlement->device_id !== null
                        || $entitlement->status !== SkillEntitlement::STATUS_PENDING_BIND || ! $entitlement->isUsable()
                        || ! $entitlement->isOrderPaid()
                        || app(\Webkul\Shop\Services\Deploy\KillSwitchService::class)->isBlockedFor((int) $entitlement->product_id, 'new', true)) {
                        return ['claimed' => 0, 'failed' => 0];
                    }
                    $currentDevice = Device::query()->whereKey($device->id)->where('customer_id', $customerId)
                        ->where('bind_status', Device::STATUS_BOUND)->lockForUpdate()->first();
                    if (! $currentDevice) {
                        return ['claimed' => 0, 'failed' => 1];
                    }
                    $resolved = app(DeviceBindingService::class)->resolveForCustomer($currentDevice, $customerId, heal: true);
                    if (! $resolved['ok']) {
                        return ['claimed' => 0, 'failed' => 1];
                    }
                    $binding = $resolved['binding']
                        ? DeviceBinding::query()->whereKey($resolved['binding']->id)->lockForUpdate()->first()
                        : null;
                    if ($binding && (($binding->owner_customer_id !== null && (int) $binding->owner_customer_id !== $customerId)
                        || $binding->bind_status !== DeviceBinding::BIND_STATUS_BOUND)) {
                        return ['claimed' => 0, 'failed' => 1];
                    }

                    $entitlement->device_id = $currentDevice->id;
                    $meta = (array) $entitlement->meta;
                    if ($binding) {
                        $meta['bound_did'] = $binding->did;
                    }
                    $entitlement->meta = $meta;
                    $entitlement->save();
                    if ($compensator->hasFailureState($entitlement)) {
                        // Record the binding, but leave failure evidence and the
                        // existing retry cycle untouched for platform recovery.
                        return ['claimed' => 0, 'failed' => 1];
                    }

                    try {
                        $result = $manager->channel($entitlement->delivery_channel)
                            ->deliver($entitlement, ['device_id' => $currentDevice->id]);
                        $entitlement->refresh();
                        $meta = (array) $entitlement->meta;
                        $meta['delivery'] = $result->toArray();
                        if ($result->ok) {
                            $meta['delivery_failed'] = null;
                        }
                        $entitlement->meta = $meta;
                        $entitlement->save();

                        return ['claimed' => (int) $result->ok, 'failed' => (int) ! $result->ok];
                    } catch (\Throwable $error) {
                        report($error);
                        $compensator->recordFailure((int) $entitlement->id, $error);

                        return ['claimed' => 0, 'failed' => 1];
                    }
                });
                $claimed += $outcome['claimed'];
                $failed += $outcome['failed'];
            } catch (\Throwable $error) {
                // A failure before the row is claimed also stays item-local.
                report($error);
                $failed++;
            }
        }

        return ['claimed' => $claimed, 'failed' => $failed];
    }

    /**
     * 规范化并校验一机一码(B-19)。
     *
     * 统一大写后再校验 —— 一机一码是标识符,大小写不同不该被当成两台机器(同一码只准占一次)。
     *
     * @return array{ok: bool, code: ?string} ok=false 表示形状非法;code=null 表示本次未提供
     */
    private function validateNationalCode(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return ['ok' => true, 'code' => null];
        }

        $code = strtoupper(trim($raw));

        if (! preg_match(DeviceBinding::NATIONAL_CODE_PATTERN, $code)) {
            return ['ok' => false, 'code' => null];
        }

        return ['ok' => true, 'code' => $code];
    }

    /**
     * 统一的输出结构 —— 设备 + 它已获得的技能。
     */
    protected function format(Device $device): array
    {
        $binding = $device->binding_id
            ? DeviceBinding::find($device->binding_id)
            : DeviceBinding::query()->where('devices_id', $device->id)->first();

        $deviceModel = ($binding && $binding->model_id && \Illuminate\Support\Facades\Schema::hasTable('device_model'))
            ? DeviceModel::find($binding->model_id)
            : null;

        $meta = is_array($binding?->meta) ? $binding->meta : [];
        $hasCredential = ! empty($meta['agent_credential']) && empty($meta['agent_credential']['revoked_at']);

        return [
            'id'                   => $device->id,
            'sn'                   => $device->sn,
            'display_name'         => $device->display_name,
            'bind_status'          => $device->bind_status,
            'national_code'        => $binding?->national_code,
            'verify_status'        => $device->verify_status,
            'verify_label'         => $device->verifyLabel(),
            'verified_via'         => $device->verified_via,
            'verified_at'          => optional($device->verified_at)->toDateTimeString(),
            'bound_at'             => optional($device->bound_at)->toDateTimeString(),
            'agent_paired'         => (bool) ($binding && $binding->source === DeviceBinding::SOURCE_AGENT),
            'has_agent_credential' => $hasCredential,
            'agent_online'         => (bool) $binding?->isOnlineNow(),
            'last_online_at'       => optional($binding?->last_online_at)->toDateTimeString(),
            'model_id'             => $binding?->model_id ? (int) $binding->model_id : null,
            'device_model'         => $deviceModel ? [
                'id'         => $deviceModel->id,
                'brand'      => $deviceModel->brand,
                'model_code' => $deviceModel->model_code,
                'model_name' => $deviceModel->model_name,
                'status'     => $deviceModel->status,
            ] : null,
            'product'              => $device->product ? [
                'id'   => $device->product->id,
                'name' => $device->product->name,
            ] : null,
            'skills'        => $device->entitlements->map(fn (SkillEntitlement $e) => [
                'id'          => $e->id,
                'product_id'  => $e->product_id,
                'name'        => $e->product?->name,
                'status'      => $e->isUsable() && ! $e->isOrderPaid() ? 'payment_pending' : $e->status,
                'license_key' => $e->canRevealLicense() ? $e->license_key : null,
                'granted_at'  => optional($e->granted_at)->toDateTimeString(),
                'expires_at'  => optional($e->expires_at)->toDateTimeString(),
            ])->values(),
        ];
    }
}
