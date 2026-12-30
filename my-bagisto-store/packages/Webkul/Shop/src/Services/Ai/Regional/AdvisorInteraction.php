<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class AdvisorInteraction
{
    public static function record(Request $request, object $market, array $input): array
    {
        Guard::check(RegionalAdvisor::capabilities($market)['metrics'], 403, 'FEATURE_DISABLED');
        Shape::valid(! array_diff(array_keys($input), ['event_ref', 'session_ref', 'event', 'entry', 'flow', 'card_ref', 'occurred_at'])
            && Shape::uuid($input['event_ref'] ?? null) && Shape::uuid($input['session_ref'] ?? null)
            && in_array($input['event'] ?? null, ['start', 'review', 'handoff', 'view_card', 'edit_draft'], true)
            && in_array($input['entry'] ?? null, ['home', 'product', 'service', 'other'], true)
            && is_string($input['occurred_at'] ?? null));
        $at = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $input['occurred_at'], new \DateTimeZone('UTC'));
        Shape::valid($at && $at->format('Y-m-d\TH:i:s.v\Z') === $input['occurred_at'] && abs(time() - $at->getTimestamp()) <= 3600);
        $user = PcIdentity::current($request, false, true);
        $session = RegionalAdvisor::session($market, $user, RegionalAdvisor::subject($request, $market, $user), $input['session_ref']);
        Shape::valid(($input['flow'] ?? null) === $session->flow);
        $card = $input['card_ref'] ?? null;
        if ($input['event'] === 'view_card') {
            Shape::valid(Shape::uuid($card));
            $evidence = DB::table('advisor_decisions')->where(['session_id' => $session->id, 'session_version' => $session->version])
                ->value('evidence_refs');
            Guard::check(in_array($card, json_decode($evidence ?: '[]', true, 8, JSON_THROW_ON_ERROR), true));
        } else {
            Shape::valid($card === null);
        }
        $digest = Shape::digest($input);
        DB::table('advisor_interactions')->insertOrIgnore(['event_ref' => $input['event_ref'], 'session_id' => $session->id,
            'event' => $input['event'], 'entry' => $input['entry'], 'flow' => $session->flow, 'intent_hash' => $digest,
            'card_ref' => $card, 'occurred_at' => $at->format('Y-m-d H:i:s.v'), 'received_at' => now('UTC')]);
        $old = DB::table('advisor_interactions')->where(['session_id' => $session->id, 'event_ref' => $input['event_ref']])->lockForUpdate()->first();
        Guard::check($old && hash_equals($old->intent_hash, $digest), 409, 'IDEMPOTENCY_CONFLICT');

        return ['accepted' => true, 'event_ref' => $input['event_ref']];
    }
}
