@php
    $definition = [
        'title' => 'desk_bill',
        'route' => 'settlements.index',
        'permission' => 'settlement.read',
        'read' => 'PC_SETTLEMENT_READ_MARKETS',
        'write' => 'PC_SETTLEMENT_REVIEW_MARKETS',
        'columns' => ['display_no', 'partner', 'currency', 'status'],
        'filters' => ['partner_ref'],
        'forms' => [
            [
                'title' => 'bill_prepare',
                'permission' => 'settlement.prepare',
                'method' => 'POST',
                'suffix' => '/prepare',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'notice' => 'manual_only',
                'when' => ['status' => ['unbilled', 'acknowledged', 'voided']],
                'gate' => 'PC_SETTLEMENT_PREPARE_MARKETS',
            ],
            [
                'title' => 'bill_review',
                'permission' => 'settlement.review',
                'method' => 'POST',
                'suffix' => '/review',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'notice' => 'manual_only',
                'when' => ['status' => ['prepared']],
                'copy' => ['bill_ref' => 'bill_ref'],
            ],
            [
                'title' => 'bill_void',
                'permission' => 'settlement.review',
                'method' => 'POST',
                'suffix' => '/void',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'notice' => 'manual_only',
                'when' => ['status' => ['prepared', 'awaiting_partner']],
                'copy' => ['bill_ref' => 'bill_ref'],
            ],
            [
                'title' => 'bill_ack',
                'permission' => 'settlement.ack',
                'method' => 'POST',
                'suffix' => '/ack',
                'fields' => [
                    ['name' => 'evidence_ref', 'required' => true],
                    ['name' => 'reason', 'required' => true, 'type' => 'area'],
                ],
                'confirm' => true,
                'notice' => 'manual_only',
                'when' => ['status' => ['awaiting_partner']],
                'copy' => ['bill_ref' => 'bill_ref'],
            ],
        ],
        'inline' => false,
    ];
@endphp
@include('admin::regional.marketdesk', ['panel' => $definition])
