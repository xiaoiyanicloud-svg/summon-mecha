@php
    $definition = [
        'title' => 'desk_service_tickets',
        'route' => 'service.tickets',
        'permission' => 'service.read',
        'read' => 'PC_SERVICE_ADMIN_MARKETS',
        'write' => 'PC_SERVICE_ASSIGN_MARKETS',
        'columns' => ['ref', 'purpose', 'status'],
        'filters' => [],
        'forms' => [
            [
                'title' => 'assign_service',
                'permission' => 'service.assign',
                'method' => 'POST',
                'suffix' => '/assign',
                'fields' => [
                    ['name' => 'partner_ref', 'required' => true],
                    ['name' => 'capability_ref', 'required' => true],
                    ['name' => 'assignee_ref', 'required' => true],
                    ['name' => 'starts_at', 'required' => true],
                    ['name' => 'ends_at', 'required' => true],
                    'replaces',
                ],
                'confirm' => true,
            ],
            [
                'title' => 'complete_service',
                'permission' => 'service.task.complete',
                'method' => 'POST',
                'suffix' => '/complete',
                'fields' => [
                    ['name' => 'assignment_ref', 'required' => true],
                    ['name' => 'checks', 'required' => true, 'parse' => 'list', 'max' => 2400],
                    ['name' => 'evidence_refs', 'required' => true, 'parse' => 'list', 'max' => 2400],
                    ['name' => 'note', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'gate' => 'PC_SERVICE_COMPLETE_MARKETS',
            ],
        ],
        'inline' => false,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
