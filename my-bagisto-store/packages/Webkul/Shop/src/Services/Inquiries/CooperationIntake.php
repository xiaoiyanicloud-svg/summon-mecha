<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Inquiries;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Models\CooperationApplication as Legacy;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Developer\DeveloperInviteService;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

final class CooperationIntake
{
    public static function options(object $market): array
    {
        $p = json_decode((string) getenv('PC_COOPERATION_POLICY', true), true, 8)[$market->code] ?? null;
        $region = app(RegionRuntime::class)->region;
        if (! is_array($p) || ($p['region'] ?? '') !== $region || ! Shape::uuid($p['approval_ref'] ?? null)
            || ! is_string($p['consent_rev'] ?? null) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $p['consent_rev'])
            || ! is_array($p['types'] ?? null) || ! RegionalModules::installed('pc.cooperation')) {
            return [];
        }
        $types = $region === 'CN' ? Legacy::ALLOWED_TYPES : ['provider', 'integrator', 'distributor', 'manufacturer'];
        $enabled = array_values(array_filter($types, static fn ($name) => ($p['types'][$name] ?? null) === true));

        return ['types' => $enabled, 'consent_rev' => $p['consent_rev']];
    }

    private static function domestic(object $user, object $area, array $contact, array $data): int
    {
        $type = $data['type'];
        $phone = $contact['phone'];
        Shape::valid(in_array($type, Legacy::ALLOWED_TYPES, true) && preg_match('/^1\d{10}$/D', $phone)
            && mb_strlen($contact['name']) >= 2 && mb_strlen($contact['name']) <= 60 && mb_strlen($area->city_code) <= 80);
        $fields = match ($type) {
            Legacy::TYPE_MANUFACTURER => ['robot_models' => 200],
            Legacy::TYPE_RAAS => ['entity_type' => 24, 'robot_models' => 200],
            Legacy::TYPE_INFLUENCER => ['platform' => 60, 'followers_tier' => 60],
            Legacy::TYPE_SUPPLIER_INVITE => ['supply_items' => 200, 'capacity_scale' => 120, 'warranty_commitment' => 120],
            Legacy::TYPE_PARTNER_REFERRAL => [],
        };
        $meta = [];
        foreach ($fields as $name => $max) {
            $meta[$name] = InquiryDesk::plain($data[$name] ?? null, $max);
        }
        Shape::valid(! array_diff(array_keys($data), ['type', 'direction', 'summary', 'invite_code', ...array_keys($fields)]));
        if ($type === Legacy::TYPE_RAAS) {
            Shape::valid(in_array($meta['entity_type'], ['individual', 'company'], true));
        }
        if (! empty($data['invite_code'])) {
            Shape::valid(in_array($type, [Legacy::TYPE_SUPPLIER_INVITE, Legacy::TYPE_PARTNER_REFERRAL, Legacy::TYPE_RAAS], true));
            $code = strtoupper(InquiryDesk::plain($data['invite_code'], 40));
            Guard::check((bool) app(DeveloperInviteService::class)->findRedeemable($code), 422, 'INVALID_INVITATION');
            $meta += ['invite_code' => $code, 'invite_verified' => true];
        }
        if ($type === Legacy::TYPE_SUPPLIER_INVITE) {
            $meta += ['entry_mode' => isset($meta['invite_code']) ? 'with_code' : 'apply_code', 'invite_verified' => false];
        }
        $where = ['contact_phone' => $phone, 'org_name' => $contact['company'], 'coop_type' => $type];
        Guard::check(! Legacy::query()->where($where)->whereIn('status', [Legacy::STATUS_PENDING, Legacy::STATUS_CONTACTING])
            ->lockForUpdate()->first(), 409, 'APPLICATION_EXISTS');
        $old = Legacy::create($where + ['application_no' => 'CA'.now()->format('ymdHis').strtoupper(Str::random(4)),
            'customer_id' => $user->id, 'contact_name' => $contact['name'], 'region' => $area->city_code,
            'coop_direction' => $data['direction'], 'summary' => $data['summary'], 'meta' => $meta, 'status' => Legacy::STATUS_PENDING]);

        return (int) $old->id;
    }

    public static function submit(Request $request, object $market, object $user, object $row, array $input): array
    {
        Shape::fields($input, ['target_kind', 'version', 'consent_rev', 'area_ref', 'facts', 'contact', 'confirmation']);
        Guard::check($row->kind === 'partner' && $row->customer_id === $user->id && $input['confirmation'] === true
            && RegionalModules::installed('pc.cooperation'), 403, 'ACTION_DENIED');
        $area = InquiryDesk::area($market, $input['area_ref'], $row->flow);
        Shape::valid($row->area_id === $area->id);
        $contact = InquiryClaim::contact($row, $input['contact'], $user);
        $data = InquiryDesk::validateFacts($input['facts']);
        $type = InquiryDesk::plain($data['type'] ?? null, 40);
        $data['direction'] = InquiryDesk::plain($data['direction'] ?? null, 120);
        $data['summary'] = InquiryDesk::plain($data['summary'] ?? '', 1000, true);
        Shape::valid(mb_strlen($contact['company']) >= 2 && mb_strlen($contact['company']) <= 120);
        $hash = PcIdentity::fingerprint(Shape::encode([$row->ref, $area->ref, $contact, $data, $input['consent_rev']]));
        $output = PcIdentity::once($request, $user, 'pc.cooperation.submit', [$hash, $input['version']],
            static function () use ($market, $user, $row, $input, $area, $contact, $data, $type, $hash) {
                if ($old = RegionalRequests::existing($row, $user, 'cooperation', $hash)) {
                    return ['target_ref' => $old->target_ref, 'matched' => true];
                }
                $policy = self::options($market);
                Guard::check((InquiryDesk::options($market)['convert'] ?? false) && in_array($type, $policy['types'] ?? [], true)
                    && $policy['consent_rev'] === $input['consent_rev'], 403, 'FEATURE_DISABLED');
                Guard::check($row->version === $input['version'] && ! in_array($row->status, ['closed', 'won'], true), 409, 'VERSION_CONFLICT');
                $domestic = app(RegionRuntime::class)->region === 'CN';
                $fingerprint = PcIdentity::fingerprint(Shape::encode(['cooperation', $domestic ? 'CN' : $market->code, $type,
                    mb_strtolower($contact['company']), preg_replace('/\D/', '', $contact['phone'])]));
                InquiryDesk::guardKey($fingerprint);
                $legacy = null;
                if ($domestic) {
                    $legacy = self::domestic($user, $area, $contact, $data);
                } else {
                    Shape::valid(! array_diff(array_keys($data), ['type', 'direction', 'summary']));
                    Guard::check(! DB::table('pc_cooperation_intakes')->where(['market_id' => $market->id,
                        'fingerprint' => $fingerprint])->whereIn('status', ['pending', 'verified'])->lockForUpdate()->first(),
                        409, 'APPLICATION_EXISTS');
                }
                $ref = (string) Str::uuid();
                $now = now('UTC');
                $id = DB::table('pc_cooperation_intakes')->insertGetId(['market_id' => $market->id, 'area_id' => $area->id,
                    'ref' => $ref, 'legacy_id' => $legacy, 'customer_id' => $user->id, 'kind' => $type,
                    'status' => $domestic ? 'domestic_review' : 'pending', 'fingerprint' => $fingerprint,
                    'contact_ref' => (string) Str::uuid(), 'snapshot' => Crypt::encryptString(Shape::encode(['data' => $data,
                        'contact' => $contact])), 'created_at' => $now, 'updated_at' => $now]);
                RegionalRequests::link($row, $user, 'cooperation', $id, $ref, $policy['consent_rev'], $hash);

                return ['target_ref' => $ref, 'matched' => false];
            });

        return ['target_kind' => 'cooperation', 'target_ref' => $output['target_ref'], 'replayed' => $output['replayed'] || $output['matched']];
    }

    public static function status(object $market, object $user, string $ref): ?string
    {
        $row = DB::table('pc_cooperation_intakes')->where(['market_id' => $market->id, 'customer_id' => $user->id, 'ref' => $ref])->first();
        if (! $row) {
            return null;
        }
        if (app(RegionRuntime::class)->region === 'CN') {
            return Legacy::query()->where(['id' => $row->legacy_id, 'customer_id' => $user->id])->value('status');
        }

        return $row->status;
    }
}
