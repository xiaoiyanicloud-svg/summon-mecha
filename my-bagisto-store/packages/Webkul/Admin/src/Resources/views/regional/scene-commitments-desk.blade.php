@php
    $definition = [
        'title' => 'desk_commitments',
        'route' => 'scene.commitments',
        'permission' => 'scene.read',
        'read' => 'PC_PROJECT_ADMIN_MARKETS',
        'write' => 'PC_PROJECT_HOLDS_MARKETS',
        'columns' => ['quote_no', 'status', 'revision', 'expires_at'],
        'filters' => [],
        'forms' => [
            [
                'title' => 'hold_group_new',
                'permission' => 'scene.reserve',
                'method' => 'POST',
                'suffix' => '/holds',
                'fields' => [['name' => 'resource_refs', 'required' => true, 'parse' => 'list', 'max' => 2400]],
                'confirm' => true,
                'when' => ['status' => ['accepted']],
            ],
            [
                'title' => 'release_group',
                'permission' => 'scene.reserve',
                'method' => 'POST',
                'suffix' => '/release',
                'fields' => [['name' => 'hold_group', 'required' => true]],
                'confirm' => true,
                'gate' => 'PC_PROJECT_RELEASE_MARKETS',
            ],
            [
                'title' => 'record_commercial',
                'permission' => 'scene.commercial.record',
                'method' => 'POST',
                'suffix' => '/commercial-record',
                'fields' => [['name' => 'evidence_ref', 'required' => true]],
                'confirm' => true,
                'gate' => 'PC_PROJECT_RECORD_MARKETS',
                'when' => ['status' => ['accepted']],
            ],
            [
                'title' => 'review_commercial',
                'permission' => 'scene.commercial.review',
                'method' => 'POST',
                'suffix' => '/commercial-review',
                'fields' => [
                    ['name' => 'commercial_ref', 'required' => true],
                    ['name' => 'decision', 'required' => true, 'options' => ['approve', 'reject']],
                    ['name' => 'evidence_ref', 'required' => true],
                ],
                'confirm' => true,
                'gate' => 'PC_PROJECT_REVIEW_MARKETS',
                'when' => ['status' => ['accepted']],
            ],
        ],
        'inline' => false,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
