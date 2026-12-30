@php
    $definition = [
        'title' => 'desk_accounts',
        'route' => 'finance.accounts',
        'permission' => 'finance.read',
        'read' => 'PC_FINANCE_MARKETS',
        'write' => 'PC_ACCOUNT_ENROLL_MARKETS',
        'columns' => ['provider', 'beneficiary', 'status'],
        'filters' => ['ref', 'status'],
        'forms' => [
            [
                'title' => 'enroll_account',
                'permission' => 'finance.account.record',
                'method' => 'POST',
                'suffix' => '',
                'fields' => [
                    ['name' => 'account_ref', 'required' => true],
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'create' => true,
            ],
            [
                'title' => 'check_account',
                'permission' => 'finance.account.review',
                'method' => 'POST',
                'suffix' => '/review',
                'fields' => [
                    ['name' => 'decision', 'required' => true, 'options' => ['approve', 'reject']],
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'when' => ['status' => ['submitted'], 'can_review' => [true]],
            ],
            [
                'title' => 'pause_account',
                'permission' => 'finance.account.review',
                'method' => 'POST',
                'suffix' => '/review',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'payload' => ['decision' => 'pause'],
                'when' => ['status' => ['approved']],
            ],
        ],
        'inline' => true,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
