<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\User\Models\Admin;

/** F08 核验凭据仅经本区域受控导入。公开申请、浏览器和普通审核岗不能自造证明。 */
final class PartnerEvidence
{
    public static function apply(Deployment $pin, string $json): array
    {
        Guard::check(strlen($json) <= 16384 && hash_equals((string) getenv('PC_PARTNER_INPUT_SHA256', true), hash('sha256', $json)));
        $install = AdminInstallation::forPartnerRecords($pin);
        $input = json_decode($json, true, 10, JSON_THROW_ON_ERROR);
        $mode = $input['mode'] ?? null;
        $market = $install->markets[$install->region][0];
        Guard::check(in_array($mode, ['record', 'revoke', 'obligation'], true)
            && getenv('PC_PARTNER_'.strtoupper($mode), true) === 'true'
            && ($input['region'] ?? '') === $install->region && ($input['market'] ?? '') === $market
            && Shape::uuid($input['subject'] ?? null) && Shape::uuid($input['ref'] ?? null)
            && Shape::uuid($input['legal_ref'] ?? null));
        $keys = ['mode', 'region', 'market', 'subject', 'ref', 'legal_ref'];
        Shape::fields($input, $mode === 'record' ? [...$keys, 'kind', 'claims', 'valid_until'] : $keys);

        return DB::transaction(static function () use ($input, $install, $mode, $market) {
            $link = DB::table('admin_identity_links')->where('subject', $input['subject'])->lockForUpdate()->first();
            $user = $link ? Admin::query()->whereKey($link->admin_id)->lockForUpdate()->first() : null;
            if ($user) {
                $user->setRelation('role', $user->role()->lockForUpdate()->first());
            }
            $actor = $user ? AdminAccess::resolve($install, $user) : null;
            Guard::check($actor && $actor->subject === $input['subject']
                && $actor->allows($install->region, $market, 'partner.'.$mode));
            $id = DB::table('business_markets')->where('code', $market)->sharedLock()->value('id');
            Guard::check(is_int($id));
            $where = ['market_id' => $id, 'legal_ref' => $input['legal_ref']];
            $partner = DB::table(PartnerRules::table($install))->where($where)->lockForUpdate()->first();
            $ref = $input['ref'];
            $identity = $where + ['ref' => $ref];
            $stamp = PartnerRules::now();
            $entry = $identity + ['recorded_by' => $actor->subject, 'created_at' => $stamp];
            $event = (string) Str::uuid();
            if ($mode === 'obligation') {
                // 只投影已有待履约合同的外部编号。不读写合同状态、金额、客户或支付记录。
                Guard::check($partner && $partner->approved_at, 409, 'STATE_CONFLICT');
                $existing = DB::table('partner_obligations')->where('ref', $ref)->lockForUpdate()->first();
                if ($existing) {
                    Guard::check($existing->market_id === $id && $existing->legal_ref === $input['legal_ref'], 409, 'STATE_CONFLICT');

                    return ['ref' => $ref, 'replayed' => true];
                }
                // 既有合同可能在停供后才补登。核对当前签约与能力凭据，不能只看伙伴名册状态。
                $capabilities = DB::table('partner_capabilities')->where(['market_id' => $id,
                    'partner_kind' => $install->region === 'CN' ? 'merchant_shop' : 'regional',
                    'partner_id' => $install->region === 'CN' ? $partner->merchant_shop_id : $partner->id,
                    'agreement_ref' => $partner->agreement_ref])->pluck('evidence_ref');
                $relied = [$partner->application_ref, $partner->agreement_ref, ...$capabilities->all()];
                $live = DB::table('partner_evidence')->where($where)->whereIn('ref', $relied)
                    ->whereNull('revoked_at')->where('valid_until', '>', $stamp)->count();
                if ($partner->status !== 'approved' || $partner->expires_at <= $stamp || $live !== count($relied)) {
                    $entry += ['review_at' => $stamp, 'review_event' => $event];
                }
                DB::table('partner_obligations')->insert($entry);
            } elseif ($mode === 'revoke') {
                $proof = DB::table('partner_evidence')->where($identity)->lockForUpdate()->first();
                Guard::check($proof !== null, 404, 'NOT_FOUND');
                if ($proof->revoked_at) {
                    return ['ref' => $ref, 'replayed' => true];
                }
                DB::table('partner_evidence')->where('id', $proof->id)->update(['revoked_at' => $stamp]);
                if ($partner && (in_array($ref, [$partner->application_ref, $partner->agreement_ref], true)
                    || DB::table('partner_capabilities')->where(['market_id' => $id, 'evidence_ref' => $ref])->exists())) {
                    self::flag($id, $input['legal_ref'], $event, $stamp);
                }
            } else {
                $digest = Shape::digest($input);
                $old = DB::table('partner_evidence')->where('ref', $ref)->lockForUpdate()->first();
                if ($old) {
                    Guard::check(! $old->revoked_at && hash_equals($old->digest, $digest), 409, 'STATE_CONFLICT');

                    return ['ref' => $ref, 'replayed' => true];
                }
                $expiry = PartnerRules::date($input['valid_until']);
                Shape::valid($expiry > $stamp && is_array($input['claims']));
                self::validate($input['kind'], $input['claims'], $install, $expiry);
                DB::table('partner_evidence')->insert($entry + ['kind' => $input['kind'], 'valid_until' => $expiry,
                    'claims' => Crypt::encryptString(Shape::encode($input)), 'digest' => $digest]);
            }
            AdminAudit::append($actor->subject, $market, 'partner.'.$mode, 'partner_record', $ref,
                'success', null, (string) Str::uuid(), ['region' => $install->region], $event);

            return ['ref' => $ref, 'replayed' => false];
        }, 3);
    }

    public static function flag(int $marketId, string $legalRef, string $event, string $stamp): int
    {
        return DB::table('partner_obligations')->where(['market_id' => $marketId, 'legal_ref' => $legalRef])
            ->whereNull('review_at')->update(['review_at' => $stamp, 'review_event' => $event]);
    }

    private static function validate(mixed $kind, array $claims, AdminInstallation $local, string $expiry): void
    {
        if ($kind === 'application') {
            Shape::fields($claims, ['type', 'display_name', 'contact_ref', 'shop_code']);
            PartnerRules::label($claims['display_name']);
            Shape::valid(Shape::uuid($claims['contact_ref']) && ($local->region === 'CN'
                ? $claims['type'] === 'merchant' && is_string($claims['shop_code'])
                    && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $claims['shop_code'])
                : $claims['type'] === 'provider' && $claims['shop_code'] === null));
        } elseif ($kind === 'agreement') {
            Shape::fields($claims, ['application_ref', 'contract_ref', 'verification_ref']);
            Shape::valid(count(array_filter($claims, [Shape::class, 'uuid'])) === 3 && count(array_unique($claims)) === 3);
        } else {
            Shape::valid($kind === 'capacity' && Shape::uuid($claims['agreement_ref'] ?? null));
            unset($claims['agreement_ref']);
            PartnerRules::coverage($claims);
            Shape::valid(PartnerRules::date($claims['valid_to']) <= $expiry);
        }
    }

    public static function proof(object $market, string $legal, string $kind, string $ref): array
    {
        $row = DB::table('partner_evidence')->where(['ref' => $ref, 'market_id' => $market->id,
            'legal_ref' => $legal, 'kind' => $kind])->sharedLock()->first();
        Guard::check($row && ! $row->revoked_at && $row->valid_until > PartnerRules::now(), 409, 'EVIDENCE_INACTIVE');
        $record = json_decode(Crypt::decryptString($row->claims), true, 10, JSON_THROW_ON_ERROR);
        Guard::check(hash_equals($row->digest, Shape::digest($record)) && $record['ref'] === $ref
            && $record['region'] === $market->runtime_region && $record['market'] === $market->code && $record['legal_ref'] === $legal && $record['kind'] === $kind
            && $record['subject'] === $row->recorded_by && PartnerRules::date($record['valid_until']) === $row->valid_until,
            409, 'EVIDENCE_INACTIVE');

        return $record;
    }
}
