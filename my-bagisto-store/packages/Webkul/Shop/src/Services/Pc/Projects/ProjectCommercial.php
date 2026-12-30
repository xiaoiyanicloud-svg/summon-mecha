<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\BusinessScope;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneCommercialService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

final class ProjectCommercial
{
    public static function view(object $link, object $quote, bool $private = false): array
    {
        $records = DB::table('pc_commercial_scopes as c')->join('scene_quote_commercial as s', 's.id', '=', 'c.commercial_id')
            ->where(['c.quote_scope_id' => $link->id, 's.quote_id' => $quote->id, 's.content_hash' => $quote->content_hash])
            ->get(['c.ref', 'c.evidence_ref', 's.state', 's.kind', 's.amount_minor']);
        $paid = (int) $records->where('state', 'approved')->where('kind', 'offline_receipt')->sum('amount_minor');
        $due = (int) $quote->total_minor + (int) $quote->deposit_minor;
        $confirmed = $records->where('state', 'approved')->where('kind', 'offline_contract')->isNotEmpty();
        $view = ['contract_status' => $confirmed ? 'approved' : 'unconfirmed',
            'payment_status' => $paid === 0 ? 'unpaid' : ($paid === $due ? 'offline_verified' : 'offline_partial'),
            'paid_minor' => (string) $paid, 'deposit_minor' => (string) $quote->deposit_minor,
            'due_minor' => (string) $due, 'hold' => ProjectHolds::current($link),
            'requires_hold' => ProjectHolds::required($quote), 'confirmation_deadline' => PartnerRules::iso($quote->confirmation_deadline)];
        if ($private) {
            $view['commercial_records'] = $records->map(static fn ($r) => [
                'commercial_ref' => $r->ref, 'evidence_ref' => $r->evidence_ref, 'status' => $r->state,
                'kind' => $r->kind, 'amount_minor' => (string) $r->amount_minor])->all();
        }

        return $view;
    }

    public static function read(Request $request, AdminAccess $actor, object $market, array $input, ?string $ref): array
    {
        Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['limit', 'cursor']));
        if ($ref) {
            [$scope, , $quote, $link] = ProjectScope::quote($market, $ref, null);
            $private = BusinessScope::visible($actor, $market->code, 'scene.commercial.review', 'PC_PROJECT_REVIEW_MARKETS')
                || BusinessScope::visible($actor, $market->code, 'scene.commercial.record', 'PC_PROJECT_RECORD_MARKETS');

            return ProjectQuotes::brief($link, $quote, $market) + self::view($link, $quote, $private)
                + ['request_ref' => $scope->ref, 'quote_no' => $quote->quote_no, 'schedule' => SceneWorkflow::unpack($quote->schedule)];
        }
        $q = DB::table('pc_quote_scopes')->where('market_id', $market->id)->whereNotNull('acceptance_ref');

        return CustomerRecords::page($request, $q, 'pc.scoped.quotes.'.$actor->fingerprint(), $input,
            static function ($link) use ($market) {
                [, , $quote] = ProjectScope::quote($market, $link->ref, null);

                return ProjectQuotes::brief($link, $quote, $market) + ['quote_no' => $quote->quote_no];
            }, $market->runtime_region);
    }

    private static function proof(object $market, array $data, string $ref): array
    {
        [$scope, $row, $quote, $link] = $data;
        $p = json_decode((string) getenv('PC_PROJECT_EVIDENCE', true), true, 12)[$market->code][$ref] ?? null;
        Guard::check(is_array($p) && ($p['region'] ?? '') === $market->runtime_region && ($p['quote_ref'] ?? '') === $link->ref
            && ($p['request_ref'] ?? '') === $scope->ref && ($p['content_hash'] ?? '') === $quote->content_hash
            && ($p['currency'] ?? '') === $market->currency && ($p['exponent'] ?? null) === $market->exponent
            && Shape::uuid($p['approval_ref'] ?? null) && ($p['approved'] ?? false) === true
            && PartnerRules::date($p['expires_at'] ?? null) > PartnerRules::now()
            && is_int($p['attachment_id'] ?? null) && is_string($p['reference'] ?? null)
            && is_string($p['amount_minor'] ?? null) && preg_match('/^(0|[1-9][0-9]{0,12})$/D', $p['amount_minor'])
            && in_array($p['kind'] ?? '', ['offline_receipt', 'offline_contract'], true)
            && PartnerRules::date($p['occurred_at'] ?? null) <= PartnerRules::now(), 409, 'EVIDENCE_INVALID');
        $proof = app(SceneCommercialService::class)->evidence($row->id, [$p['attachment_id']]);
        Guard::check(($p['sha256'] ?? '') === $proof[0]['sha256'], 409, 'EVIDENCE_INVALID');

        return $p;
    }

    public static function action(AdminAccess $actor, object $market, string $ref, array $input, bool $review, string $key): array
    {
        Shape::fields($input, $review ? ['version', 'commercial_ref', 'decision', 'evidence_ref'] : ['version', 'evidence_ref']);
        Shape::valid(Shape::uuid($input['evidence_ref']));
        $data = ProjectScope::quote($market, $ref, null, true);
        [, , $quote, $link] = $data;
        ProjectScope::verify($market, $data, 'commercial', true, $actor);
        Guard::check($quote->row_version === $input['version'] && $quote->confirmation_deadline > PartnerRules::now(),
            409, 'VERSION_CONFLICT');
        $engine = app(SceneCommercialService::class);
        if (! $review) {
            $p = self::proof($market, $data, $input['evidence_ref']);
            $record = $engine->record($quote->id, ['kind' => $p['kind'], 'reference' => $p['reference'],
                'amount_minor' => (int) $p['amount_minor'], 'occurred_at' => $p['occurred_at'],
                'evidence_ids' => [$p['attachment_id']]], $key, $actor->adminId);
            $commercial = (string) Str::uuid();
            DB::table('pc_commercial_scopes')->insert(['ref' => $commercial, 'quote_scope_id' => $link->id,
                'commercial_id' => $record['id'], 'evidence_ref' => $input['evidence_ref'], 'proof_hash' => Shape::digest($p),
                'created_by' => $actor->subject, 'created_at' => now('UTC')]);
        } else {
            Shape::valid(Shape::uuid($input['commercial_ref']) && in_array($input['decision'], ['approve', 'reject'], true));
            $commercial = $input['commercial_ref'];
            $entry = DB::table('pc_commercial_scopes')->where(['ref' => $commercial, 'quote_scope_id' => $link->id,
                'evidence_ref' => $input['evidence_ref']])->lockForUpdate()->first();
            Guard::check($entry && $entry->created_by !== $actor->subject && ! $entry->reviewed_by, 403, 'REVIEW_DENIED');
            if ($input['decision'] === 'approve') {
                Guard::check($entry->proof_hash === Shape::digest(self::proof($market, $data, $entry->evidence_ref)),
                    409, 'EVIDENCE_INVALID');
            }
            $record = $engine->review($quote->id, $entry->commercial_id, ['decision' => $input['decision'],
                'reason' => $input['decision'].' / '.$entry->evidence_ref], $actor->adminId);
            DB::table('pc_commercial_scopes')->where('id', $entry->id)->update(['reviewed_by' => $actor->subject]);
        }

        return ['ref' => $ref, 'version' => $quote->row_version, 'commercial_ref' => $commercial, 'status' => $record['state']]
            + self::view($link, $quote);
    }

    public static function confirm(object $market, array $data): array
    {
        [, $request, $quote, $link] = $data;
        $facts = app(SceneCommercialService::class)->assertConfirmed($quote, $request);
        foreach ($facts['record_ids'] as $id) {
            $entry = DB::table('pc_commercial_scopes')->where(['commercial_id' => $id, 'quote_scope_id' => $link->id])
                ->lockForUpdate()->first();
            Guard::check($entry && $entry->reviewed_by && $entry->reviewed_by !== $entry->created_by
                && $entry->proof_hash === Shape::digest(self::proof($market, $data, $entry->evidence_ref)), 409, 'EVIDENCE_INVALID');
        }

        return $facts;
    }
}
