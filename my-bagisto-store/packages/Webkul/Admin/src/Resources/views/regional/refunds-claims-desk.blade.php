@php
    $definition = [
        'title' => 'desk_refund_claims',
        'route' => 'refunds.claims',
        'permission' => 'after_sale.read',
        'read' => 'PC_INTL_CLAIM_ADMIN',
        'write' => 'PC_INTL_CLAIM_REVIEW',
        'columns' => ['type', 'status', 'ticket_ref'],
        'filters' => ['status'],
        'forms' => [
            [
                'title' => 'decide_claim',
                'permission' => 'after_sale.review',
                'method' => 'POST',
                'suffix' => '/review',
                'fields' => [
                    ['name' => 'decision', 'required' => true, 'options' => ['approve', 'reject']],
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'when' => ['status' => ['reviewing']],
            ],
        ],
        'inline' => true,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
