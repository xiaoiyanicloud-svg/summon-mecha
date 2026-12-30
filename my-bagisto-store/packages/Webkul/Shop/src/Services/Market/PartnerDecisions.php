<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class PartnerDecisions
{
    public static function apply(AdminAccess $actor, object $market, string $operation, ?string $ref, array $input, string $requestId): array
    {
        $table = DB::table(PartnerRules::table($actor->installation))->where('market_id', $market->id);
        $event = (string) Str::uuid();
        $stamp = PartnerRules::now();
        $version = 1;
        $reason = null;
        $decision = $operation;
        $extra = [];
        if ($operation === 'create') {
            [$ref, $evidence, $values] = self::create($actor, $market, $input);
            $values += ['ref' => $ref, 'market_id' => $market->id, 'row_version' => 1, 'status' => 'pending',
                'created_at' => $stamp, 'updated_at' => $stamp];
            $table->insert($values);
        } else {
            $table->where('ref', $ref);
            $row = (clone $table)->lockForUpdate()->first();
            Guard::check($row && $row->ref === $ref, 404, 'NOT_FOUND');
            Shape::valid(is_int($input['version'] ?? null) && Shape::uuid($input['evidence_ref'] ?? null));
            Guard::check($input['version'] === $row->row_version, 409, 'VERSION_CONFLICT');
            $evidence = $input['evidence_ref'];
            $version = $row->row_version + 1;
            if ($operation === 'review') {
                Shape::fields($input, ['version', 'evidence_ref', 'decision', 'reason']);
                $decision = $input['decision'];
                Shape::valid(in_array($decision, ['approve', 'pause', 'reject'], true));
                PartnerRules::label($input['reason']);
                $reason = Crypt::encryptString($input['reason']);
                if ($decision === 'approve') {
                    Guard::check($market->status === 'published' && in_array($row->status, ['pending', 'paused'], true),
                        409, 'STATE_CONFLICT');
                    $application = PartnerCoverage::application($market, $row);
                    $proof = PartnerEvidence::proof($market, $row->legal_ref, 'agreement', $evidence);
                    Guard::check($proof['claims']['application_ref'] === $row->application_ref, 409, 'EVIDENCE_INACTIVE');
                    Guard::check(! in_array($actor->subject, [$row->applicant_ref, $application['subject'], $proof['subject']], true));
                    $expires = min($application['valid_until'], $proof['valid_until']);
                    $values = ['status' => 'approved', 'approved_at' => $stamp, 'expires_at' => PartnerRules::date($expires),
                        'agreement_ref' => $evidence];
                } elseif ($decision === 'reject') {
                    Guard::check($row->status === 'pending', 409, 'STATE_CONFLICT');
                    Guard::check($row->applicant_ref !== $actor->subject);
                    $values = ['status' => 'rejected'];
                } else {
                    Guard::check($row->status === 'approved', 409, 'STATE_CONFLICT');
                    $values = ['status' => 'paused'];
                    $extra['affected'] = DB::table('partner_capabilities')->where(PartnerCoverage::key($market, $row))
                        ->where('status', 'approved')->update(['status' => 'suspended', 'updated_at' => $stamp]);
                    $extra['flagged'] = PartnerEvidence::flag($market->id, $row->legal_ref, $event, $stamp);
                }
            } else {
                $extra['capability_ref'] = self::capability($actor, $market, $row, $input, $stamp);
                $values = ['status' => $row->status];
            }
            $table->update($values + ['row_version' => $version, 'updated_at' => $stamp]);
        }

        Guard::check(! DB::table('partner_decisions')->where(['market_id' => $market->id,
            'action' => $decision, 'evidence_ref' => $evidence])->exists(), 409, 'EVIDENCE_USED');
        DB::table('partner_decisions')->insert(['ref' => $event, 'market_id' => $market->id,
            'partner_ref' => $ref, 'actor_ref' => $actor->subject, 'action' => $decision,
            'evidence_ref' => $evidence, 'version' => $version, 'reason' => $reason, 'created_at' => $stamp]);
        AdminAudit::append($actor->subject, $market->code, 'partner.'.$operation, 'partner', $ref, 'success', $decision,
            $requestId, ['version' => $version, 'count' => $extra['flagged'] ?? 0], $event);

        return ['ref' => $ref, 'status' => $values['status'], 'version' => $version] + $extra;
    }

    private static function create(AdminAccess $actor, object $market, array $input): array
    {
        Shape::fields($input, ['legal_ref', 'contact_ref', 'display_name', 'market', 'type']);
        PartnerRules::label($input['display_name']);
        Shape::valid(Shape::uuid($input['legal_ref']) && Shape::uuid($input['contact_ref'])
            && $input['type'] === ($market->runtime_region === 'CN' ? 'merchant' : 'provider'));
        Guard::check($market->code === $input['market']);
        Guard::check($market->status === 'published', 409, 'MARKET_INACTIVE');
        $local = $actor->installation;
        $where = ['market_id' => $market->id, 'legal_ref' => $input['legal_ref']];
        Guard::check(! DB::table(PartnerRules::table($local))->where($where)->lockForUpdate()->first(), 409, 'STATE_CONFLICT');
        $refs = DB::table('partner_evidence')->where($where + ['kind' => 'application'])
            ->whereNull('revoked_at')->where('valid_until', '>', PartnerRules::now())->limit(2)->sharedLock()->pluck('ref');
        Guard::check($refs->count() === 1, 409, 'EVIDENCE_INACTIVE');
        $application = PartnerEvidence::proof($market, $input['legal_ref'], 'application', $refs[0]);
        $app = $application['claims'];
        if ($market->runtime_region === 'INTL' && \Webkul\Shop\Services\Region\RegionalModules::installed('pc.cooperation')) {
            $case = DB::table('pc_cooperation_intakes')->where('market_id', $market->id)
                ->where(fn ($q) => $q->where('ref', $refs[0])->orWhere('contact_ref', $app['contact_ref']))->sharedLock()->first();
            if ($case) {
                Guard::check($case->ref === $refs[0] && $case->status === 'verified' && $case->evidence_ref === $refs[0]
                    && $case->legal_ref === $input['legal_ref'] && $case->contact_ref === $app['contact_ref'], 409, 'APPLICATION_UNVERIFIED');
            }
        }
        foreach (['type', 'display_name', 'contact_ref'] as $field) {
            Guard::check($input[$field] === $app[$field], 409, 'EVIDENCE_INACTIVE');
        }
        $profile = ['type' => $app['type'], 'contact_ref' => $app['contact_ref']];
        $shop = null;
        if ($market->runtime_region === 'CN') {
            $shop = PartnerRules::shop($app['shop_code']);
            Guard::check(! DB::table(PartnerRules::table($local))->where(['market_id' => $market->id,
                'merchant_shop_id' => $shop->id])->lockForUpdate()->first(), 409, 'STATE_CONFLICT');
            $profile += ['seller_id' => $shop->seller_id, 'merchant_profile_id' => $shop->merchant_profile_id];
        }
        $ref = (string) Str::uuid();

        return [$ref, $refs[0], ['partner_code' => $ref, 'legal_ref' => $input['legal_ref'], 'display_name' => $app['display_name'],
            'profile' => Crypt::encryptString(Shape::encode($profile)), 'merchant_shop_id' => $shop?->id,
            'application_ref' => $refs[0], 'applicant_ref' => $actor->subject]];
    }

    private static function capability(AdminAccess $actor, object $market, object $row, array $input, string $stamp): string
    {
        Shape::fields($input, ['version', 'evidence_ref', ...PartnerRules::COVERAGE]);
        $evidence = $input['evidence_ref'];
        unset($input['version'], $input['evidence_ref']);
        PartnerRules::coverage($input);
        PartnerCoverage::approved($market, $row, $input['flow']);
        $area = PartnerRules::area($market->id, $input['area_ref'], $input['mode']);
        $proof = PartnerEvidence::proof($market, $row->legal_ref, 'capacity', $evidence);
        Guard::check($actor->subject !== $proof['subject'] && $actor->subject !== $row->applicant_ref);
        Guard::check(Shape::digest($proof['claims']) === Shape::digest($input + ['agreement_ref' => $row->agreement_ref]),
            409, 'EVIDENCE_INACTIVE');
        $end = PartnerRules::date($input['valid_to']);
        Guard::check($end > $stamp && $end <= $row->expires_at && (! $area->valid_to || $end <= $area->valid_to),
            409, 'CAPABILITY_INACTIVE');
        $keys = PartnerCoverage::key($market, $row) + ['area_id' => $area->id, 'flow' => $input['flow'],
            'scope_key' => $input['scope_key'], 'mode' => $input['mode']];
        $table = DB::table('partner_capabilities')->where($keys);
        $old = (clone $table)->lockForUpdate()->first();
        $ref = $old?->ref ?? (string) Str::uuid();
        $values = ['limits' => Shape::encode($input['limits']), 'evidence_ref' => $evidence, 'agreement_ref' => $row->agreement_ref,
            'status' => 'approved', 'valid_from' => PartnerRules::date($input['valid_from']), 'valid_to' => $end,
            'reviewer_id' => $actor->adminId, 'updated_at' => $stamp];
        if ($old) {
            $table->update($values);
        } else {
            $table->insert($keys + $values + ['ref' => $ref, 'created_at' => $stamp]);
        }

        return $ref;
    }
}
