@if (request()->attributes->get(\Webkul\Admin\Services\Regional\AdminAccess::class)?->installation->region === 'INTL')
@php
    $definition = [
        'title' => 'desk_cooperations',
        'route' => 'cooperations.index',
        'permission' => 'partner.read',
        'read' => 'PC_COOPERATION_ADMIN_MARKETS',
        'write' => 'PC_COOPERATION_REVIEW_MARKETS',
        'columns' => ['ref', 'created_at', 'kind', 'status'],
        'filters' => ['status'],
        'forms' => [
            [
                'permission' => 'partner.review',
                'title' => 'check_application',
                'suffix' => '/review',
                'when' => ['status' => ['pending']],
                'confirm' => true,
                'notice' => 'cooperation_note',
                'fields' => [
                    ['name' => 'decision', 'options' => ['verify', 'reject'], 'required' => true],
                    'legal_ref',
                    'evidence_ref',
                    ['name' => 'reason', 'required' => true, 'max' => 120],
                ],
            ],
        ],
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
@endif
