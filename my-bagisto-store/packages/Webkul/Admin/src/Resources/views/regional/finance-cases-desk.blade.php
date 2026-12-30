@php
    $definition = [
        'title' => 'desk_cases',
        'route' => 'finance.cases',
        'permission' => 'finance.read',
        'read' => 'PC_FINANCE_MARKETS',
        'write' => 'PC_FINANCE_REVIEW_MARKETS',
        'columns' => ['display_no', 'reason', 'status'],
        'filters' => ['ref', 'status'],
        'forms' => [
            [
                'title' => 'assign_case',
                'permission' => 'finance.resolve',
                'method' => 'POST',
                'suffix' => '/resolve',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'when' => ['status' => ['open']],
                'payload' => ['resolution' => 'investigate'],
            ],
            [
                'title' => 'close_case',
                'permission' => 'finance.resolve',
                'method' => 'POST',
                'suffix' => '/resolve',
                'fields' => [
                    [
                        'name' => 'resolution',
                        'required' => true,
                        'options' => ['matched', 'no_transfer', 'duplicate_verified'],
                    ],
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
