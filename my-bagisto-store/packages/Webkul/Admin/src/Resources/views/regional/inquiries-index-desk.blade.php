@php
    $definition = [
        'title' => 'desk_inquiries',
        'route' => 'inquiries.index',
        'permission' => 'inquiry.read',
        'read' => 'PC_INQUIRY_ADMIN_MARKETS',
        'write' => 'PC_INQUIRY_FOLLOW_MARKETS',
        'columns' => ['received_at', 'kind', 'source', 'flow', 'status', 'stage', 'ref'],
        'filters' => [
            ['name' => 'kind', 'options' => ['client', 'partner', 'project']],
            ['name' => 'status', 'options' => ['new', 'contacted', 'closed', 'won']],
            ['name' => 'stage', 'options' => ['needs_info', 'pending_vendor', 'quotable', 'quoted', 'won', 'lost']],
            'source',
            'flow',
            ['name' => 'owner', 'options' => ['me', 'unassigned']],
        ],
        'forms' => [
            [
                'permission' => 'inquiry.follow',
                'title' => 'follow',
                'notice' => 'explain',
                'suffix' => '/followups',
                'fields' => [
                    [
                        'name' => 'status',
                        'initial' => 'status',
                        'required' => true,
                        'options' => ['new', 'contacted', 'closed', 'won'],
                    ],
                    [
                        'name' => 'stage',
                        'initial' => 'stage',
                        'required' => true,
                        'options' => ['needs_info', 'pending_vendor', 'quotable', 'quoted', 'won', 'lost'],
                        'when' => ['kind' => 'project'],
                    ],
                    'owner_ref',
                    [
                        'name' => 'reason',
                        'options' => ['budget', 'timing', 'coverage', 'scope', 'no_response', 'alternative', 'other'],
                    ],
                    ['name' => 'note', 'type' => 'area'],
                    ['name' => 'reply', 'type' => 'area', 'max' => 2000],
                ],
            ],
        ],
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
