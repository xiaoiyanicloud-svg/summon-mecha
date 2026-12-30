@php
    $definition = [
        'title' => 'desk_project_work',
        'route' => 'service.projects',
        'permission' => 'service.read',
        'read' => 'PC_SERVICE_ADMIN_MARKETS',
        'write' => 'PC_SERVICE_ASSIGN_MARKETS',
        'columns' => ['display_no', 'status'],
        'filters' => [],
        'forms' => [
            [
                'title' => 'assign_service',
                'permission' => 'service.assign',
                'method' => 'POST',
                'suffix' => '/tasks/{task}/assign',
                'fields' => [
                    ['name' => 'task_ref', 'required' => true],
                    ['name' => 'task_version', 'required' => true, 'type' => 'number', 'min' => 1],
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
                'suffix' => '/tasks/{task}/complete',
                'fields' => [
                    ['name' => 'task_ref', 'required' => true],
                    ['name' => 'task_version', 'required' => true, 'type' => 'number', 'min' => 1],
                    ['name' => 'assignment_ref', 'required' => true],
                    ['name' => 'checks', 'required' => true, 'parse' => 'list', 'max' => 2400],
                    ['name' => 'evidence_refs', 'required' => true, 'parse' => 'list', 'max' => 2400],
                    ['name' => 'note', 'required' => false, 'type' => 'area'],
                ],
                'confirm' => true,
                'gate' => 'PC_SERVICE_COMPLETE_MARKETS',
            ],
        ],
        'inline' => false,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
