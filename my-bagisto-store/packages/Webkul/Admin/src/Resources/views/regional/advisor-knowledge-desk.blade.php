@php
    $definition = [
        'title' => 'desk_knowledge',
        'route' => 'advisor.knowledge',
        'permission' => 'advisor.read',
        'read' => 'PC_KNOWLEDGE_ADMIN_MARKETS',
        'write' => 'PC_KNOWLEDGE_WRITE_MARKETS',
        'columns' => ['domain', 'status', 'version', 'ref', 'valid_to'],
        'filters' => [['name' => 'domain', 'options' => ['technical', 'business']], 'status'],
        'forms' => [
            [
                'create' => true,
                'permission' => 'advisor.draft',
                'title' => 'add_guide',
                'notice' => 'guide_format',
                'suffix' => '/drafts',
                'fields' => [
                    ['name' => 'domain', 'options' => ['business', 'technical'], 'required' => true],
                    ['name' => 'version', 'type' => 'number', 'min' => 1, 'required' => true],
                    ['name' => 'valid_from', 'required' => true],
                    ['name' => 'valid_to', 'required' => true],
                    ['name' => 'evidence_refs', 'required' => true, 'parse' => 'list', 'max' => 1199],
                    ['name' => 'items', 'type' => 'area', 'max' => 11800, 'required' => true, 'parse' => 'json'],
                ],
            ],
            [
                'permission' => 'advisor.publish',
                'title' => 'publish_guide',
                'when' => ['status' => ['draft']],
                'confirm' => true,
                'fixed' => true,
                'suffix' => '/publish',
                'copy' => [
                    'domain' => 'domain',
                    'draft_ref' => 'ref',
                    'approved_digest' => 'digest',
                    'valid_from' => 'valid_from',
                    'valid_to' => 'valid_to',
                    'evidence_refs' => 'evidence_refs',
                ],
                'fields' => [],
            ],
            [
                'permission' => 'advisor.withdraw',
                'title' => 'withdraw_guide',
                'when' => ['status' => ['draft', 'published', 'superseded']],
                'confirm' => true,
                'gate' => 'PC_KNOWLEDGE_ADMIN_MARKETS',
                'suffix' => '/withdraw',
                'fields' => [['name' => 'reason', 'max' => 160, 'required' => true]],
            ],
            [
                'permission' => 'advisor.reindex',
                'title' => 'reindex',
                'when' => ['status' => ['published']],
                'confirm' => true,
                'suffix' => '/reindex',
                'fields' => [],
            ],
        ],
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
