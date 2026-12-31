<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Skills;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\CatalogAssetFiles;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\SkillDelivery\AppChannel;
use Webkul\Shop\Services\SkillDelivery\RiskDisclosureService;
use Webkul\Shop\Services\SkillDelivery\SkillDeliveryManager;
use Webkul\Shop\Services\SkillDelivery\SkillEligibility;

final class ManualDelivery
{
    public static function act(Request $request, string $ref, array $input, string $action): array
    {
        $market = CustomerRecords::market($request);
        $user = PcIdentity::current($request, true, true);

        $result = PcIdentity::once($request, $user, 'pc.skill.'.$action, [$ref, $input],
            static function () use ($request, $market, $user, $ref, $input, $action) {
                [$e, $version] = SkillRights::entitlement($market, $user->id, $ref);
                Guard::check($version === ($input['version'] ?? null), 409, 'VERSION_CONFLICT');
                Shape::valid(Shape::uuid($input['device_ref'] ?? null));
                if ($action === 'report') {
                    return self::report($request, $market, $user->id, $e, $ref, $input);
                }
                Guard::check(SkillAccess::enabled($market, 'PC_SKILL_DELIVERY_MARKETS'), 403, 'FEATURE_DISABLED');
                $match = SkillRights::inspect($market, $user->id, $e, $input['device_ref'], $action === 'delivery');
                $identity = ['market_id' => $market->id, 'customer_id' => $user->id, 'entitlement_id' => $e->id,
                    'claim_id' => $match['claim']->id, 'grant_id' => $match['grant']->id, 'digest' => $match['digest']];
                if ($action === 'acknowledge') {
                    Shape::fields($input, ['version', 'device_ref', 'digest', 'checked', 'confirmed']);
                    $checked = $input['checked'];
                    Shape::valid($input['confirmed'] === true && $input['digest'] === $match['digest']
                        && is_array($checked) && array_is_list($checked)
                        && $checked === array_column($match['risk']['items'], 'key'));
                    $receipt = app(RiskDisclosureService::class)->acknowledge($user->id, $e->product_id, $e->skill_version_id,
                        $e->id, 'app', $checked, null, null);
                    Guard::check($receipt['ok'] === true, 409, 'RISK_ACK_REQUIRED');
                    $ack = (string) Str::uuid();
                    DB::table('pc_skill_acknowledgments')->insert($identity + ['ref' => $ack, 'original_id' => $receipt['record']->id,
                        'expires_at' => now('UTC')->addMinutes(10), 'created_at' => now('UTC')]);

                    return ['risk_ack_ref' => $ack, 'version' => $version, 'status' => 'acknowledged'];
                }
                Shape::fields($input, ['version', 'device_ref', 'asset_ref', 'delivery_channel', 'risk_ack_ref']);
                Guard::check($input['delivery_channel'] === 'app' && $input['asset_ref'] === $match['asset']->asset_ref
                    && Shape::uuid($input['risk_ack_ref']), 409, 'DELIVERY_BLOCKED');
                $ack = DB::table('pc_skill_acknowledgments')->where($identity + ['ref' => $input['risk_ack_ref']])
                    ->where('expires_at', '>', PartnerRules::now())->lockForUpdate()->first();
                Guard::check($ack && ! DB::table('pc_skill_deliveries')->where('acknowledgment_id', $ack->id)
                    ->lockForUpdate()->first(), 409, 'RISK_ACK_REQUIRED');
                $channel = app(SkillDeliveryManager::class)->channel('app');
                Guard::check($channel instanceof AppChannel && $channel->canDeliver($e), 409, 'DELIVERY_BLOCKED');
                $device = $match['device'];
                $binding = $match['binding'];
                $e->device_id = $device->id;
                $meta = (array) $e->meta;
                unset($meta['payment_pending']);
                $e->meta = ['bound_did' => $binding->did, 'bound_at' => $binding->bound_at] + $meta;
                if (! $e->granted_at && $match['version']->valid_days && ! $e->expires_at) {
                    $e->expires_at = now()->addDays($match['version']->valid_days);
                }
                Guard::check($channel->deliver($e, ['device_id' => $device->id])->ok
                    && app(SkillEligibility::class)->device($e, $binding->did, true), 409, 'DELIVERY_BLOCKED');
                $delivery = (string) Str::uuid();
                $download = (string) Str::uuid();
                $expires = min(now('UTC')->addMinutes(5)->format('Y-m-d H:i:s'), $match['claim']->valid_to,
                    $match['grant']->valid_to, $match['body']['valid_until'] ? PartnerRules::date($match['body']['valid_until']) : '',
                    $e->expires_at?->copy()->utc()->format('Y-m-d H:i:s') ?? '9999-12-31 23:59:59');
                Guard::check($expires > PartnerRules::now(), 409, 'DELIVERY_EXPIRED');
                DB::table('pc_skill_deliveries')->insert(['ref' => $delivery, 'market_id' => $market->id,
                    'entitlement_id' => $e->id, 'acknowledgment_id' => $ack->id, 'asset_ref' => $input['asset_ref'],
                    'download_ref' => $download, 'digest' => $match['asset']->content_sha256, 'status' => 'issued',
                    'scope_hash' => PcIdentity::subject($request), 'created_at' => now('UTC'), 'expires_at' => $expires]);

                return ['delivery_ref' => $delivery, 'status' => 'issued', 'download_ref' => $download,
                    'expires_at' => PartnerRules::iso($expires), 'version' => CustomerRecords::version(DB::table('skill_entitlements')->where('id', $e->id)->sole())];
            });
        if ($action === 'delivery' && $result['replayed']) {
            [$e] = SkillRights::entitlement($market, $user->id, $ref);
            Guard::check(SkillAccess::enabled($market, 'PC_SKILL_DELIVERY_MARKETS') && DB::table('pc_skill_deliveries')
                ->where(['market_id' => $market->id, 'entitlement_id' => $e->id, 'ref' => $result['delivery_ref'],
                    'status' => 'issued', 'scope_hash' => PcIdentity::subject($request)])
                ->where('expires_at', '>', PartnerRules::now())->lockForUpdate()->first(['id']), 409, 'DELIVERY_EXPIRED');
            SkillRights::inspect($market, $user->id, $e, $input['device_ref']);
        }

        return $result;
    }

    /** 此事务只发放一次经过校验的文件描述符。传输中断必须重新申请；不以此推断安装。 */
    public static function download(Request $request, string $ref, string $download): array
    {
        $user = PcIdentity::current($request, true, true);
        $market = CustomerRecords::market($request);
        Guard::check(SkillAccess::enabled($market, 'PC_SKILL_DELIVERY_MARKETS') && Shape::uuid($download)
            && ! array_diff(array_keys($request->query->all()), ['locale']), 403, 'DELIVERY_BLOCKED');
        [$e] = SkillRights::entitlement($market, $user->id, $ref);
        $row = DB::table('pc_skill_deliveries')->where(['download_ref' => $download, 'market_id' => $market->id,
            'entitlement_id' => $e->id, 'status' => 'issued'])->lockForUpdate()->first();
        Guard::check($row && $row->expires_at > PartnerRules::now() && $e->device_id
            && hash_equals($row->scope_hash, PcIdentity::subject($request)), 404, 'NOT_FOUND');
        $match = SkillRights::inspect($market, $user->id, $e, CustomerRecords::ref($market, 'devices', $e->device_id));
        Guard::check($row->digest === $match['asset']->content_sha256 && $row->asset_ref === $match['asset']->asset_ref
            && DB::table('pc_skill_acknowledgments')->where(['id' => $row->acknowledgment_id, 'market_id' => $market->id,
                'customer_id' => $user->id, 'entitlement_id' => $e->id, 'claim_id' => $match['claim']->id,
                'grant_id' => $match['grant']->id, 'digest' => $match['digest']])->sharedLock()->first(),
            409, 'DELIVERY_BLOCKED');
        $stream = CatalogAssetFiles::openPackage($match['body'], $market->code);
        Guard::check($row->expires_at > PartnerRules::now() && fstat($stream)['size'] === $match['asset']->bytes,
            409, 'DELIVERY_EXPIRED');
        DB::table('pc_skill_deliveries')->where('id', $row->id)->update(['status' => 'served', 'served_at' => now('UTC')]);

        return [$stream, $match['asset']->bytes, $row->digest, $market->code];
    }

    private static function report(Request $request, object $market, int $owner, object $e, string $ref, array $input): array
    {
        Shape::valid(! array_diff(array_keys($input), ['version', 'device_ref', 'delivery_ref', 'result', 'evidence_refs'])
            && Shape::uuid($input['delivery_ref'] ?? null) && in_array($input['result'] ?? '', ['installed', 'failed', 'not_installed'], true));
        $row = DB::table('pc_skill_deliveries')->where(['ref' => $input['delivery_ref'], 'market_id' => $market->id,
            'entitlement_id' => $e->id, 'status' => 'served'])->lockForUpdate()->first();
        Guard::check($row && $e->device_id && $input['device_ref'] === CustomerRecords::ref($market, 'devices', $e->device_id)
            && ! DB::table('pc_installation_reports')->where('delivery_id', $row->id)->lockForUpdate()->first(),
            409, 'STATE_CONFLICT');
        $device = DB::table('pc_skill_acknowledgments as a')->join('pc_device_claims as c', 'a.claim_id', '=', 'c.id')
            ->where(['a.id' => $row->acknowledgment_id, 'a.customer_id' => $owner, 'a.market_id' => $market->id,
                'c.customer_id' => $owner, 'c.market_id' => $market->id])->value('c.device_id');
        Guard::check($device === $e->device_id, 409, 'STATE_CONFLICT');
        $proof = $input['evidence_refs'] ?? [];
        Shape::valid(is_array($proof) && array_is_list($proof) && count($proof) <= 10);
        foreach ($proof as $file) {
            PrivateProof::checked($request, $file, 'installation', $ref);
        }
        $id = (string) Str::uuid();
        DB::table('pc_installation_reports')->insert(['ref' => $id, 'delivery_id' => $row->id, 'result' => $input['result'],
            'evidence' => Shape::encode($proof), 'created_at' => now('UTC')]);

        return ['ref' => $id, 'status' => 'customer_reported', 'verified_on_device' => false];
    }
}
