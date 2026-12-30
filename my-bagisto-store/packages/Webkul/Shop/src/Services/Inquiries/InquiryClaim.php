<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Inquiries;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class InquiryClaim
{
    public static function pending(Request $request): ?string
    {
        $intent = $request->session()->get('pc_single_claim');

        return is_array($intent) && ($intent['until'] ?? 0) > time()
            && ($intent['market'] ?? '') === $request->attributes->get('pc.market')->code
            && Shape::uuid($intent['ref'] ?? null) ? $intent['ref'] : null;
    }

    public static function begin(Request $request, object $market, string $ref, array $input): array
    {
        Shape::fields($input, ['version', 'confirmation']);
        Guard::check(! PcIdentity::current($request, false) && $input['confirmation'] === true
            && (InquiryDesk::options($market)['claim'] ?? false), 403, 'ACTION_DENIED');
        $row = InquiryDesk::find($request, $market, null, $ref, true);
        Guard::check($input['version'] === $row->version, 409, 'VERSION_CONFLICT');
        $intent = ['ref' => $ref, 'market' => $market->code, 'until' => time() + 600];
        DB::afterCommit(fn () => $request->session()->put('pc_single_claim', $intent));

        return ['ref' => $ref, 'expires_in' => 600];
    }

    public static function detail(Request $request, object $market, ?object $user, object $row): array
    {
        $data = InquiryDesk::summary($row);
        if (! RegionalModules::installed('pc.conversions')) {
            return $data;
        }
        $data['area_ref'] = DB::table('service_areas')->where(['id' => $row->area_id, 'market_id' => $market->id])->value('ref');
        if ($user && ! $row->customer_id && self::pending($request) === $row->ref) {
            $data['ownership_proof'] = self::proof($request, $row, $user);
        }
        if ($user && $row->customer_id === $user->id) {
            $data['links'] = DB::table('inquiry_links')->where('inquiry_id', $row->id)->get(['target_kind', 'target_ref', 'linked_at'])->all();
            if ($row->kind === 'partner') {
                $data['cooperation'] = CooperationIntake::options($market);
                if (RegionalModules::installed('pc.cooperation')) {
                    foreach ($data['links'] as $link) {
                        if ($link->target_kind === 'cooperation') {
                            $link->status = CooperationIntake::status($market, $user, $link->target_ref);
                        }
                    }
                }
            } else {
                $data['requests'] = RegionalRequests::choices($market, $row->flow);
            }
        }

        return $data;
    }

    private static function proof(Request $request, object $row, object $user): string
    {
        return PcIdentity::fingerprint(Shape::encode(['claim-v1', PcIdentity::subject($request), $user->pc_ref,
            $row->ref, $row->version, $row->guest_proof_hash, $request->session()->get('pc_single_claim.until')]));
    }

    public static function contact(object $row, mixed $input, object $user, bool $claim = false): array
    {
        $old = json_decode(Crypt::decryptString($row->contact), true, 8, JSON_THROW_ON_ERROR);
        $contact = InquiryDesk::contact($input, true);
        Guard::check(hash_equals($old['email'], $contact['email']) && (! $claim || hash_equals(strtolower($user->email), $contact['email']))
            && (empty($old['phone']) || preg_replace('/\D/', '', $old['phone']) === preg_replace('/\D/', '', $contact['phone'])),
            403, 'OWNERSHIP_REQUIRED');

        return $contact;
    }

    public static function claim(Request $request, object $market, object $user, string $ref, array $input): array
    {
        Shape::fields($input, ['version', 'ownership_proof', 'contact', 'area_ref', 'facts', 'consent_rev', 'confirmation']);
        $row = InquiryDesk::find($request, $market, $user, $ref, true);

        return PcIdentity::once($request, $user, 'inquiry.claim', [$ref, $input],
            static function () use ($request, $market, $user, $ref, $input, $row) {
                $policy = InquiryDesk::options($market);
                Guard::check(($policy['claim'] ?? false) && $input['confirmation'] === true
                    && $input['consent_rev'] === $policy['consent_rev'], 422, 'CONSENT_REQUIRED');
                Guard::check($row->customer_id === null && $input['version'] === $row->version, 409, 'VERSION_CONFLICT');
                Guard::check(self::pending($request) === $ref && is_string($input['ownership_proof'])
                    && hash_equals(self::proof($request, $row, $user), $input['ownership_proof']), 403, 'OWNERSHIP_REQUIRED');
                $contact = self::contact($row, $input['contact'], $user, true);
                $area = InquiryDesk::area($market, $input['area_ref'], $row->flow);
                Shape::valid(! $row->area_id || $area->id === $row->area_id);
                $facts = InquiryDesk::validateFacts($input['facts']);
                if ($row->kind === 'project') {
                    InquiryDesk::plain($facts['task_goal'] ?? null, 2000);
                }
                $now = now('UTC');
                DB::table('inquiry_claims')->insert(['ref' => (string) Str::uuid(), 'inquiry_id' => $row->id,
                    'customer_id' => $user->id, 'area_id' => $area->id, 'prior_version' => $row->version,
                    'proof_hash' => PcIdentity::fingerprint($input['ownership_proof']), 'consent_rev' => $policy['consent_rev'],
                    'snapshot' => Crypt::encryptString(Shape::encode(['original_contact' => $row->contact, 'facts' => $facts,
                        'confirmed_contact' => $contact])), 'recorded_at' => $now]);
                Guard::check(DB::table('pc_inquiries')->where(['id' => $row->id, 'version' => $row->version])->whereNull('customer_id')
                    ->update(['customer_id' => $user->id, 'area_id' => $area->id, 'contact' => Crypt::encryptString(Shape::encode($contact)),
                        'version' => $row->version + 1, 'guest_proof_hash' => null, 'guest_expires_at' => null, 'updated_at' => $now]) === 1,
                    409, 'VERSION_CONFLICT');
                DB::afterCommit(fn () => $request->session()->forget(['pc_single_claim', 'pc_inquiries']));

                return ['ref' => $ref, 'version' => $row->version + 1, 'claimed' => true];
            });
    }
}
