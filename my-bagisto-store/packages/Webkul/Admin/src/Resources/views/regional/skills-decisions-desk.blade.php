@php
    $definition = [
        'title' => 'desk_skill_decisions',
        'route' => 'skills.decisions',
        'permission' => 'skill.read',
        'read' => 'PC_SKILL_ADMIN_MARKETS',
        'write' => 'PC_SKILL_LICENSE_MARKETS',
        'columns' => ['kind', 'event', 'status', 'model_key', 'valid_to'],
        'filters' => [],
        'forms' => [
            [
                'title' => 'skill_grant',
                'permission' => 'skill.license.review',
                'method' => 'POST',
                'suffix' => '/licenses',
                'fields' => [['name' => 'evidence_ref', 'required' => true]],
                'confirm' => true,
                'create' => true,
            ],
            [
                'title' => 'claim_hardware',
                'permission' => 'skill.device.review',
                'method' => 'POST',
                'suffix' => '/claims',
                'fields' => [['name' => 'evidence_ref', 'required' => true]],
                'confirm' => true,
                'create' => true,
                'gate' => 'PC_DEVICE_REVIEW_MARKETS',
            ],
            [
                'title' => 'freeze_skill',
                'permission' => 'skill.freeze',
                'method' => 'POST',
                'suffix' => '/freeze',
                'fields' => [],
                'confirm' => true,
                'gate' => 'PC_SKILL_FREEZE_MARKETS',
                'copy' => ['kind' => 'kind'],
                'when' => ['status' => ['approved', 'confirmed']],
            ],
        ],
        'inline' => true,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
