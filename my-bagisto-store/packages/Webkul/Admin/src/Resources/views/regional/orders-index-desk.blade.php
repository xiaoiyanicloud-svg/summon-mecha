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
        'forms' => [],
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
