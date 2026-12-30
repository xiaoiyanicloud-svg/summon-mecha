<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class AdvisorHandoff
{
    public static function offer(object $market, object $session, array $view, array $state): ?array
    {
        $policy = RegionalAdvisor::policy($market);
        $enabled = $policy['handoff'] ?? false;
        $flow = in_array($session->flow, MarketDirectory::FLOWS, true)
            ? $session->flow : ($policy['handoff_flows'][$session->flow] ?? null);
        if ($enabled !== true || ! in_array($flow, MarketDirectory::FLOWS, true) || $state['location_required']
            || $state['conflicts'] || ! $view['area_ref'] || ! RegionalModules::installed('advisor.receipts')
            || ! in_array('project', InquiryDesk::options($market)['kinds'] ?? [], true)) {
            return null;
        }
        $card = $view['verification']['cards'][0] ?? null;
        $ids = $card ? [$card['public_id']] : [];
        $version = PcIdentity::fingerprint(Shape::encode([$session->ref, $session->version, $market->code, $view['area_ref'],
            $flow, $state['confirmed'], array_column($view['knowledge'], 'release_ref'), $card['evidence_rev'] ?? null,
            $view['catalog_version'], $market->policy_rev, $ids]));

        return ['session_ref' => $session->ref, 'version' => $session->version, 'flow' => $flow, 'selected_ids' => $ids,
            'review_digest' => $version, 'submitted' => DB::table('advisor_receipts')->where(['session_id' => $session->id,
                'session_version' => $session->version])->exists()];
    }

    public static function check(Request $request, object $market, ?object $customer, array $input): array
    {
        Guard::check(RegionalModules::installed('advisor.receipts'), 403, 'FEATURE_DISABLED');
        $claim = $input['advisor'];
        Shape::fields($claim, ['session_ref', 'version', 'review_digest']);
        Shape::valid(Shape::uuid($claim['session_ref']) && is_int($claim['version']) && is_string($claim['review_digest'])
            && preg_match('/^[a-f0-9]{64}$/D', $claim['review_digest']));
        $row = RegionalAdvisor::session($market, $customer, RegionalAdvisor::subject($request, $market, $customer), $claim['session_ref']);
        $view = RegionalAdvisor::read($request, $market, $row->ref, ['area_ref' => $input['area_ref']]);
        $offer = $view['handoff'];
        Guard::check($offer && $offer['version'] === $claim['version'] && $offer['flow'] === $input['flow']
            && $input['project']['selected_ids'] === $offer['selected_ids'] && $input['project']['revision'] === $row->version
            && hash_equals($offer['review_digest'], $claim['review_digest']), 409, 'PROJECT_REVIEW_REQUIRED');
        Guard::check(! $offer['submitted'], 409, 'SUBMISSION_CONFLICT');

        return ['session_id' => $row->id, 'session_version' => $row->version, 'review_digest' => $claim['review_digest'],
            'catalog_rev' => $view['catalog_version'], 'knowledge_rev' => $view['knowledge_version']];
    }

    public static function received(array $proof, int $inquiry): void
    {
        DB::table('advisor_receipts')->insert($proof + ['inquiry_id' => $inquiry, 'received_at' => now('UTC')]);
    }
}
