<?php

namespace Webkul\Shop\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 买家提交的对公转账凭证登记（不自动将订单翻为已付款，仍须双人财务复核）。
 */
class OrderCorporatePayment extends Model
{
    protected $table = 'order_corporate_payments';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'order_id',
        'customer_id',
        'payer_name',
        'bank_reference',
        'amount_cents',
        'transferred_at',
        'remark',
        'status',
    ];

    protected $casts = [
        'order_id'       => 'integer',
        'customer_id'    => 'integer',
        'amount_cents'   => 'integer',
        'transferred_at' => 'datetime',
    ];
}
