@php
    $definition = [
        'title' => 'desk_tool_permissions',
        'permission' => 'advisor.policy',
        'route' => 'advisor.tools',
        'read' => 'PC_ADVISOR_POLICY_MARKETS',
        'write' => 'PC_ADVISOR_POLICY_MARKETS',
        'inline' => true,
        'columns' => ['role', 'action', 'enabled', 'expires_at', 'version'],
        'filters' => [['name' => 'role', 'options' => ['guest', 'customer']]],
        'forms' => [
            [
                'title' => 'new_tool',
                'notice' => 'tool_notice',
                'permission' => 'advisor.policy',
                'create' => true,
                'payload' => ['version' => 0, 'enabled' => false],
                'fields' => [
                    ['name' => 'role', 'options' => ['guest', 'customer'], 'required' => true],
                    [
                        'name' => 'action',
                        'options' => ['technical.read', 'business.read', 'supply.lookup', 'order.status', 'model.extract'],
                        'required' => true,
                    ],
                    ['name' => 'scope', 'type' => 'area', 'required' => true, 'parse' => 'json'],
                    ['name' => 'reason', 'max' => 160, 'required' => true],
                ],
            ],
            [
                'title' => 'save_tool',
                'notice' => 'tool_notice',
                'permission' => 'advisor.policy',
                'method' => 'PUT',
                'confirm' => true,
                'copy' => ['role' => 'role', 'action' => 'action'],
                'fields' => [
                    ['name' => 'enabled', 'options' => ['false', 'true'], 'parse' => 'boolean', 'required' => true],
                    ['name' => 'scope', 'type' => 'area', 'required' => true, 'parse' => 'json'],
                    ['name' => 'reason', 'max' => 160, 'required' => true],
                ],
            ],
        ],
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
