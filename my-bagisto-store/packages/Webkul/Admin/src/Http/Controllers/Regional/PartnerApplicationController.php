<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Market\PartnerEvidence;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class PartnerApplicationController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.cooperation';
    private const READ_MARKETS = 'PC_COOPERATION_ADMIN_MARKETS';
    private const WRITE_MARKETS = 'PC_COOPERATION_REVIEW_MARKETS';
    private const READ_ACTION = 'partner.read';
    private const RESOURCE = 'partner_application';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static function ($actor, $market, $params) use ($ref, $request) {
            Guard::check($market->runtime_region === 'INTL');
            $rows = DB::table('pc_cooperation_intakes')->where('market_id', $market->id)->whereNull('legacy_id');
            $card = static fn ($item) => ['ref' => $item->ref, 'status' => $item->status, 'version' => $item->version,
                'kind' => $item->kind, 'created_at' => $item->created_at, 'reviewed_at' => $item->reviewed_at];
            if (! $ref) {
                Shape::valid(! array_diff(array_keys($params), ['status', 'cursor', 'limit']));
                if (isset($params['status'])) {
                    $rows->where('status', InquiryDesk::plain($params['status'], 32));
                }

                return CustomerRecords::page($request, $rows, 'partner.applications.'.$actor->fingerprint(), $params, $card, 'INTL');
            }
            Shape::valid(! $params);
            $row = $rows->where('ref', $ref)->first();
            Guard::check($row !== null, 404, 'NOT_FOUND');
            $payload = json_decode(Crypt::decryptString($row->snapshot), true, 8, JSON_THROW_ON_ERROR);
            $extra = $actor->allows('INTL', $market->code, 'partner.contact') ? ['contact' => $payload['contact'], 'facts' => $payload['data']] : [];

            return $card($row) + $extra + ['organization' => $payload['contact']['company'], 'contact_ref' => $row->contact_ref,
                'legal_ref' => $row->legal_ref, 'reason' => $row->reason, 'evidence_ref' => $row->evidence_ref];
        }, $ref);
    }

    public function review(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'partner.review', $ref, static function ($actor, $market, $input) use ($ref) {
            Guard::check($market->runtime_region === 'INTL');
            Shape::valid(! array_diff(array_keys($input), ['decision', 'reason', 'legal_ref', 'evidence_ref', 'version']));
            $row = DB::table('pc_cooperation_intakes')->where(['market_id' => $market->id, 'ref' => $ref])->whereNull('legacy_id')->lockForUpdate()->first();
            Guard::check($row && $row->status === 'pending' && ($input['version'] ?? null) === $row->version, 409, 'VERSION_CONFLICT');
            $action = $input['decision'] ?? '';
            $reason = InquiryDesk::plain($input['reason'] ?? null, 120);
            Shape::valid(in_array($action, ['verify', 'reject'], true));
            $legal = $proofRef = null;
            if ($action === 'verify') {
                $legal = $input['legal_ref'] ?? null;
                $proofRef = $input['evidence_ref'] ?? null;
                Shape::valid(Shape::uuid($legal) && Shape::uuid($proofRef) && $proofRef === $ref);
                $proof = PartnerEvidence::proof($market, $legal, 'application', $proofRef);
                $data = json_decode(Crypt::decryptString($row->snapshot), true, 8, JSON_THROW_ON_ERROR);
                Guard::check($actor->subject !== $proof['subject'] && $proof['claims']['type'] === 'provider'
                    && $proof['claims']['contact_ref'] === $row->contact_ref
                    && $proof['claims']['display_name'] === $data['contact']['company'], 409, 'EVIDENCE_INACTIVE');
            }
            $status = $action === 'verify' ? 'verified' : 'rejected';
            $time = now('UTC');
            DB::table('pc_cooperation_intakes')->where('id', $row->id)->update(['status' => $status, 'legal_ref' => $legal,
                'reviewed_at' => $time, 'reviewer_ref' => $actor->subject, 'evidence_ref' => $proofRef,
                'version' => $row->version + 1, 'reason' => $reason, 'updated_at' => $time]);

            return ['ref' => $ref, 'version' => $row->version + 1, 'status' => $status];
        });
    }
}
