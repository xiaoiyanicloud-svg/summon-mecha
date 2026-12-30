@php
    $definition = [
        'title' => 'desk_payments',
        'route' => 'finance.payments',
        'permission' => 'finance.read',
        'read' => 'PC_FINANCE_MARKETS',
        'write' => 'PC_FINANCE_REVIEW_MARKETS',
        'columns' => ['display_no', 'method', 'operation', 'status'],
        'filters' => ['ref', 'status'],
        'forms' => [
            [
                'title' => 'record_receipt',
                'permission' => 'finance.record',
                'method' => 'POST',
                'suffix' => '/record',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'when' => ['status' => ['submitted', 'awaiting_transfer'], 'operation' => ['bank', 'bank_deposit']],
            ],
            [
                'title' => 'review_funds',
                'permission' => 'finance.review',
                'method' => 'POST',
                'suffix' => '/review',
                'fields' => [
                    ['name' => 'decision', 'required' => true, 'options' => ['approve', 'reject']],
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'when' => ['status' => ['recorded', 'under_review'], 'can_review' => [true]],
            ],
            [
                'title' => 'verify_return',
                'permission' => 'finance.review',
                'method' => 'POST',
                'suffix' => '/bank-return',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'when' => ['status' => ['awaiting_return'], 'can_review' => [true]],
            ],
        ],
        'inline' => true,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
