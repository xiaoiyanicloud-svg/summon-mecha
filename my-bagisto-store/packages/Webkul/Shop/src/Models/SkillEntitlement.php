<?php

namespace Webkul\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Webkul\Product\Models\ProductProxy;
use Webkul\Shop\Services\SkillDelivery\SkillEligibility;
use Webkul\Sales\Models\OrderItemProxy;
use Webkul\Sales\Models\OrderProxy;

/**
 * 技能授权 —— 「谁拥有什么技能」的唯一事实源。
 *
 * 为什么不用 Bagisto 原生的 downloadable_link_purchased:
 *   1. 它的状态机绑死发票(只有 InvoiceRepository 会把状态置 available),而本项目的
 *      TOB 下单管道根本不建发票 → 永远停在 pending → 用户永远下不了。这是个死结。
 *   2. 它的 customer_id 是 NOT NULL + 外键,而 TOB 管道允许游客单(is_guest / customer_id=null),
 *      一旦有条目进去会直接抛错并回滚整个建单事务。
 *   3. 没有 device_id / license_key / expires_at / 版本 任何一根轴。
 * 但继承了它的两个好设计:文件落 private 盘、"购买记录即授权记录"。
 *
 * 产生时机:监听 checkout.order.save.after(见 Listeners/SkillDelivery.php),不写在
 * TobOrderController 里 —— 这样后台手工建单、将来其它下单源都能覆盖。
 *
 * 幂等:order_item_id 上有唯一键。监听器在建单事务内触发,且 OrderRepository 失败会重试
 * 最多 2 次,所以 deliver() 必须幂等,这里靠唯一键兜底。
 */
class SkillEntitlement extends Model
{
    /**
     * 授权状态。
     */
    public const STATUS_PENDING_BIND = 'pending_bind';

    public const STATUS_GRANTED = 'granted';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    /**
     * 试用**已到期、回收中**（B-3，计划 §4.7）。
     *
     * 为什么不是直接跳到 `expired`：试用到期要做两件不同的事 ——
     *   ① 授权本身失效（时间到了，用户不能再跑它）；
     *   ② 把设备上的技能**回收**（下发一条 operation=6 的任务）。
     * ②依赖设备在线，可能挂很久（`pending_online`）。若第一步就写成 `expired`，
     * 这段"已到期但还没回收"的中间态在库里没有任何痕迹 —— 运营看不出哪些设备
     * 上还残留着过期试用。`expiring` 就是这段中间态，回收成功后由
     * `DeployTaskService::onEvent()` 落成 `expired`。
     *
     * ⚠ 它**不可用**：`isUsable()` 把 `expired`/`revoked` 判死，`expiring` 也必须一并判死
     *   （时间已到，别让用户借"还没回收完"多跑一会儿）。
     */
    public const STATUS_EXPIRING = 'expiring';

    /** 试用时长（分钟）—— D4：20 分钟。写死为常量，避免散落的魔法数字。 */
    public const TRIAL_MINUTES = 20;

    /** 同一用户、同一技能两次试用之间的冷却（天）—— 计划 §4.15「每用户每技能 7 天内 1 次」。 */
    public const TRIAL_COOLDOWN_DAYS = 7;

    /**
     * The table associated with the model.
     */
    protected $table = 'skill_entitlements';

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'customer_id',
        'order_id',
        'order_item_id',
        'product_id',
        'skill_version_id',
        'device_id',
        'seller_id',
        'status',
        'license_key',
        'delivery_channel',
        'activations',
        'max_activations',
        'granted_at',
        'expires_at',
        'revoked_at',
        'meta',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'activations'     => 'integer',
        'max_activations' => 'integer',
        'granted_at'      => 'datetime',
        'expires_at'      => 'datetime',
        'revoked_at'      => 'datetime',
        'meta'            => 'array',
    ];

    /**
     * 技能商品。
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductProxy::modelClass(), 'product_id');
    }

    /**
     * 下单时锁定的版本;NULL 表示"跟随最新"。
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(SkillVersion::class, 'skill_version_id');
    }

    /**
     * 绑定的设备;NULL 表示尚未绑定。
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }

    /**
     * 来源订单。
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrderProxy::modelClass(), 'order_id');
    }

    /**
     * 来源订单条目。
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItemProxy::modelClass(), 'order_item_id');
    }

    /**
     * 是否仍然有效(未撤销、未过期)。
     */
    public function isUsable(): bool
    {
        if ($this->revoked_at || ! in_array($this->status, [self::STATUS_GRANTED, self::STATUS_PENDING_BIND, self::STATUS_ACTIVE], true)) {
            return false;
        }

        return ! ($this->expires_at && $this->expires_at->lte(now()));
    }

    /**
     * 是不是一条**试用**授权（B-3，计划 D4：`meta.trial=true`）。
     *
     * 单一判据出口 —— 此前 `meta['trial']` 只在 `AfterSaleService` 里就地读了一次，
     * 各处自己拼字符串判断迟早会写歪（少个 true / 判成 '1'）。
     */
    public function isTrial(): bool
    {
        $meta = is_array($this->meta) ? $this->meta : [];

        return ! empty($meta['trial']);
    }

    /**
     * 订单行须有核销凭证，零元技能与场景订单按各自规则核实。
     * 限时试用不走订单，只有服务端创建的有效 Agent 试用可继续使用。
     */
    public function isOrderPaid(): bool
    {
        return app(SkillEligibility::class)->funded($this);
    }

    public function permitsDevice(?string $did = null, bool $current = false): bool
    {
        return app(SkillEligibility::class)->device($this, $did, $current);
    }

    public function canRevealLicense(): bool
    {
        return $this->isUsable() && $this->isOrderPaid()
            && (! $this->device_id || $this->permitsDevice())
            && ! app(\Webkul\Shop\Services\Deploy\KillSwitchService::class)->isBlockedFor((int) $this->product_id, 'download');
    }

    public function remainingActivations(): ?int
    {
        if ($this->max_activations === null) {
            return null;
        }

        return max(0, $this->max_activations - $this->activations);
    }

    /**
     * 生成一个交付凭证。P0 只是落库给用户看,P1 设备拉取会用它做身份。
     */
    public static function newLicenseKey(): string
    {
        return Str::random(32);
    }
}
