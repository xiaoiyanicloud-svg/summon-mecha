@php
    $definition = [
        'title' => 'desk_batches',
        'route' => 'migration.index',
        'permission' => 'migration.audit',
        'read' => 'PC_MIGRATION_AUDIT_MARKETS',
        'write' => 'PC_MIGRATION_AUDIT_MARKETS',
        'columns' => ['ref', 'partition', 'source_count', 'mapped_count', 'quarantined_count', 'tombstones', 'state'],
        'filters' => [],
        'forms' => [],
        'inline' => false,
        'detailSuffix' => '/reconciliation',
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
