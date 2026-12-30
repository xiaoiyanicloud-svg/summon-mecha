@php
    $definition = [
        'route' => 'orders.index',
        'title' => 'desk_orders',
        'permission' => 'order.read',
        'read' => 'PC_ADMIN_ORDER_MARKETS',
        'write' => 'PC_ADMIN_ORDER_MARKETS',
        'columns' => ['display_no', 'placed_at', 'flow', 'bucket', 'status', 'payment_state', 'fulfillment_state'],
        'filters' => [
            ['name' => 'status', 'label' => 'order_status'],
            ['name' => 'from', 'type' => 'date'],
            ['name' => 'to', 'type' => 'date'],
        ],
        'inline' => false,
        'forms' => [
            [
                'title' => 'submit_refund',
                'permission' => 'finance.refund',
                'method' => 'POST',
                'suffix' => '/refunds',
                'fields' => [
                    ['name' => 'attempt_ref', 'required' => true],
                    ['name' => 'amount', 'required' => true, 'parse' => 'json', 'type' => 'area', 'max' => 12000],
                    ['name' => 'lines', 'required' => true, 'parse' => 'json', 'type' => 'area', 'max' => 12000],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                    'evidence_ref',
                ],
                'confirm' => true,
                'gate' => 'PC_INTL_REFUND_MARKETS',
                'when' => ['source' => ['pc.intl']],
                'notice' => 'refund_help',
            ],
        ],
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
