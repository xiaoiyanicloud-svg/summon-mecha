@php
    $definition = [
        'title' => 'desk_requests',
        'route' => 'scene.requests',
        'permission' => 'scene.read',
        'read' => 'PC_PROJECT_ADMIN_MARKETS',
        'write' => 'PC_PROJECT_QUOTE_MARKETS',
        'columns' => ['display_no', 'flow', 'status', 'revision'],
        'filters' => ['flow'],
        'forms' => [
            [
                'title' => 'create_design',
                'permission' => 'scene.design',
                'method' => 'POST',
                'suffix' => '/proposals',
                'fields' => [['name' => 'design_ref', 'required' => true]],
                'confirm' => true,
            ],
            [
                'title' => 'review_design',
                'permission' => 'scene.design.review',
                'method' => 'POST',
                'suffix' => '/proposal-review',
                'fields' => [
                    ['name' => 'proposal_ref', 'required' => true],
                    ['name' => 'proposal_version', 'required' => true, 'type' => 'number', 'min' => 1],
                    ['name' => 'decision', 'required' => true, 'options' => ['approve', 'return']],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
            ],
            [
                'title' => 'draft_quote',
                'permission' => 'scene.quote',
                'method' => 'POST',
                'suffix' => '/quotes',
                'fields' => [
                    ['name' => 'approved_proposal_ref', 'required' => true],
                    ['name' => 'price_refs', 'required' => true, 'parse' => 'list', 'max' => 2400],
                    ['name' => 'terms_ref', 'required' => true],
                    ['name' => 'schedule', 'required' => true, 'parse' => 'json', 'type' => 'area', 'max' => 12000],
                    ['name' => 'expires_at', 'required' => true],
                ],
                'confirm' => true,
                'notice' => 'quote_template',
            ],
            [
                'title' => 'send_quote',
                'permission' => 'scene.quote',
                'method' => 'POST',
                'suffix' => '/quote-transition',
                'fields' => [
                    ['name' => 'quote_ref', 'required' => true],
                    ['name' => 'quote_version', 'required' => true, 'type' => 'number', 'min' => 1],
                    ['name' => 'action', 'required' => true, 'options' => ['review', 'send', 'void']],
                    'reason',
                ],
                'confirm' => true,
            ],
            [
                'title' => 'review_quote',
                'permission' => 'scene.quote.review',
                'method' => 'POST',
                'suffix' => '/quote-review',
                'fields' => [
                    ['name' => 'quote_ref', 'required' => true],
                    ['name' => 'quote_version', 'required' => true, 'type' => 'number', 'min' => 1],
                    ['name' => 'action', 'required' => true, 'options' => ['approve', 'return']],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
            ],
        ],
        'inline' => false,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
