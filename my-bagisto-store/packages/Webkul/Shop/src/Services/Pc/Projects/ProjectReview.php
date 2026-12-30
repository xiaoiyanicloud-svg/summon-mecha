<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\BusinessScope;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\MarketCalendar;
use Webkul\Shop\Services\Market\PartnerCoverage;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Market\StockSource;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Orders\RentalAllocations;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneAssetGuard;
use Webkul\Shop\Services\Scenes\SceneFinancialMetrics;
use Webkul\Shop\Services\Scenes\SceneProjectService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

final class ProjectReview
{
    public static function change(object $m, object $p, string $ref): object
    {
        return CustomerRecords::locate(DB::table('scene_project_changes')->where('project_id', $p->id),
            $m, 'scene_change', $ref, true);
    }

    public static function releaseTasks(object $m, object $p): void
    {
        DB::table('service_assignments')->where(['project_id' => $p->id, 'market_id' => $m->id, 'status' => 'assigned'])
            ->whereNotNull('task_id')->whereNotNull('active_key')->update([
                'active_key' => null, 'status' => 'superseded', 'updated_at' => PartnerRules::now()]);
    }

    /** 原引擎已在同一事务内锁住并重算占用。任何新排期不合格时连同原引擎全部撤销。 */
    public static function rescheduled(object $m, object $p, array $delta): void
    {
        $terms = DB::table('project_market_terms')->where(['market_id' => $m->id, 'project_id' => $p->id])->sole();
        $area = DB::table('service_areas')->where(['market_id' => $m->id, 'id' => $terms->area_id])->sharedLock()->sole();
        Guard::check($area->timezone === $delta['timezone'] && $delta['starts_at'] > PartnerRules::now()
            && (! $area->valid_to || $area->valid_to >= $delta['ends_at']), 409, 'SCHEDULE_OUTSIDE');
        PartnerRules::area($m->id, $area->ref, 'onsite');
        $rows = DB::table('scene_reservations')->where(['quote_id' => $p->quote_id, 'state' => 'confirmed'])
            ->orderBy('resource_id')->lockForUpdate()->get();
        Guard::check($rows->count() === count(SceneWorkflow::unpack($p->snapshot)['resources'] ?? []), 409, 'RESOURCE_UNASSIGNED');
        foreach ($rows as $slot) {
            $id = $slot->resource_id;
            $r = DB::table('scene_resources')->where('id', $id)->lockForUpdate()->sole();
            $link = DB::table('market_resource_links')->where(['market_id' => $m->id, 'resource_id' => $id])->sharedLock()->sole();
            $source = DB::table('market_supply_sources')->where(['market_id' => $m->id, 'id' => $link->source_id])->sharedLock()->sole();
            $cap = DB::table('partner_capabilities')->where(['market_id' => $m->id, 'id' => $source->capability_id])->sharedLock()->sole();
            $local = app(RegionRuntime::class);
            $partner = DB::table(PartnerRules::table($local))->where(['market_id' => $m->id,
                ($local->region === 'CN' ? 'merchant_shop_id' : 'id') => $cap->partner_id])->sharedLock()->sole();
            $auth = PartnerCoverage::requireFor($m->code, $partner->ref, $cap->ref, ['area_ref' => $area->ref,
                'flow' => $cap->flow, 'mode' => 'onsite', 'scope_key' => $cap->scope_key, 'units' => 1]);
            [$calendar, , $members] = MarketCalendar::members($m, $source);
            Guard::check(! $slot->returned_at && $r->state === 'ready' && $link->identity_hash === $r->identity_hash
                && $r->row_version === ($members[$link->ref]['revision'] ?? null)
                && $calendar['area_ref'] === $area->ref && $calendar['capability_ref'] === $cap->ref
                && $source->status === 'approved' && ! StockSource::policy($m, MarketCalendar::key($source, $link))['paused']
                && $slot->occupies_until <= min($source->valid_until, $r->verification_expires_at,
                    $calendar['valid_until'], PartnerRules::date($auth['valid_to']))
                && ! RentalAllocations::blocked($r, (array) $slot), 409, 'SLOT_TAKEN');
            if ($r->kind === 'robot') {
                app(SceneAssetGuard::class)->forScene((int) $r->binding_id);
            }
        }
        self::releaseTasks($m, $p);
    }

    public static function read(Request $r, AdminAccess $a, object $m, array $i, ?string $ref): array
    {
        $view = FieldDispatch::projects($r, $a, $m, $i, $ref);
        if (! $ref) {
            return $view;
        }
        [, $p] = ProjectDetails::resolve($m, null, $ref);
        $view['currency'] = $m->currency;
        $view['exponent'] = $m->exponent;
        $view['pending_items'] = ProjectActions::pendingItems($p);
        $view['changes'] = $view['tickets'] = [];
        $detail = BusinessScope::visible($a, $m->code, 'service.detail', 'PC_SERVICE_PRIVATE_MARKETS');
        foreach (DB::table('scene_project_changes')->where('project_id', $p->id)->orderByDesc('id')->get() as $row) {
            $eval = $row->evaluation ? SceneWorkflow::unpack($row->evaluation) : [];
            $view['changes'][] = ['change_ref' => CustomerRecords::ref($m, 'scene_change', $row->id),
                'status' => $row->state, 'kind' => $row->kind, 'price_delta_minor' => (string) ($row->price_delta_minor ?? 0),
                'schedule' => $eval['schedule_delta'] ?? null] + ($detail ? ['reason' => $row->reason, 'summary' => $eval['summary'] ?? null] : []);
        }
        foreach (DB::table('scene_service_tickets')->where(['project_id' => $p->id, 'state' => 'open'])->get() as $row) {
            $view['tickets'][] = ['ticket_ref' => CustomerRecords::ref($m, 'scene_ticket', $row->id), 'scope' => $row->scope]
                + ($detail ? ['description' => $row->description] : []);
        }
        if (BusinessScope::visible($a, $m->code, 'service.settle', 'PC_PROJECT_SETTLE_MARKETS')
            || BusinessScope::visible($a, $m->code, 'service.verify', 'PC_PROJECT_VERIFY_MARKETS')) {
            $view['cash'] = app(SceneFinancialMetrics::class)->summarize([$p->quote_id], [$p]);
            $view['pending_receipts'] = DB::table('scene_commercial_records')->where('project_id', $p->id)
                ->whereNull('reviewed_at')->get()->map(static fn ($row) => ['record_ref' => CustomerRecords::ref($m, 'scene_receipt', $row->id),
                    'kind' => $row->kind, 'amount_minor' => (string) $row->amount_minor, 'deposit_minor' => $row->deposit_minor])->all();
        }
        return $view;
    }

    private static function close(AdminAccess $a, object $m, object $p, array $report): array
    {
        $quote = DB::table('scene_quotes')->where('id', $p->quote_id)->sharedLock()->sole();
        $expected = $quote->total_minor + $quote->deposit_minor;
        $rows = DB::table('pc_order_contexts')->where(['source' => 'pc.scene', 'source_quote_id' => $quote->id,
            'market_id' => $m->id, 'currency' => $m->currency, 'exponent' => $m->exponent])->lockForUpdate()->get();
        $actual = 0;
        foreach ($rows as $ctx) {
            $order = DB::table('orders')->where(['id' => $ctx->order_id, 'customer_id' => $ctx->customer_id,
                'channel_id' => $m->channel_id, 'order_currency_code' => $m->currency])->lockForUpdate()->sole();
            $amount = CustomerOrders::amount($order->grand_total, $m->currency, $m->exponent);
            Guard::check($amount !== null && $amount['amount_minor'] === SceneWorkflow::unpack($ctx->totals)['order_due_minor'],
                409, 'ORDER_TOTAL_MISMATCH');
            $actual += (int) $amount['amount_minor'];
        }
        $cash = app(SceneFinancialMetrics::class)->summarize([$quote->id], [$p]);
        $snapshot = SceneWorkflow::unpack($p->snapshot);
        $cancelled = $p->state === 'cancelled';
        $records = DB::table('scene_commercial_records')->where('project_id', $p->id)->lockForUpdate()->get();
        $changes = DB::table('scene_project_changes')->where('project_id', $p->id)->lockForUpdate()->get();
        $delta = $changes->where('kind', 'change')->where('state', 'applied')->sum('price_delta_minor');
        $due = $cancelled ? ($snapshot['cancellation_settlement']['penalty_minor'] ?? -1) : $quote->total_minor + $delta;
        $deposit = $records->where('kind', 'refund_receipt')->sum('deposit_minor');
        $depositPaid = $report['deposit_received_minor'] ?? null;
        Guard::check(is_string($depositPaid) && preg_match('/^(0|[1-9][0-9]{0,14})$/D', $depositPaid)
            && (int) $depositPaid <= min($quote->deposit_minor, $cash['total_payment_receipt_minor'])
            && ($cancelled || (int) $depositPaid === $quote->deposit_minor), 409, 'SETTLEMENT_REVIEW');
        Guard::check($rows->isNotEmpty() && $actual === $expected && $expected === (int) DB::table('scene_quote_items')
            ->where('quote_id', $p->quote_id)->sum('line_minor') && ($cancelled || $p->state === 'accepted')
            && ! $p->open_dispute && ! $cash['requires_reconciliation'] && ! $cash['duplicate_receipt_records']
            && ! $records->contains(fn ($x) => ! $x->reviewed_at || ! $x->reviewed_by || $x->reviewed_by === $x->recorded_by)
            && $records->where('kind', 'refund_due')->sum('deposit_minor') === $deposit && $deposit === (int) $depositPaid
            && $due >= 0 && $cash['net_cash_received_minor'] === $due
            && $cash['total_refund_due_minor'] === $cash['total_refund_receipt_minor']
            && ($report['net_minor'] ?? null) === (string) $due && ($report['deposit_returned_minor'] ?? null) === (string) $deposit
            && $changes->whereIn('state', ['requested', 'evaluated', 'pending_customer_acceptance'])->isEmpty()
            && ! DB::table('scene_service_tickets')->where('project_id', $p->id)->where('state', '!=', 'resolved')->exists()
            && ! DB::table('service_assignments')->where('project_id', $p->id)->whereNotNull('active_key')->exists()
            && ! DB::table('scene_reservations')->where(['quote_id' => $quote->id, 'state' => 'confirmed'])
                ->whereNull('returned_at')->whereIn('resource_id', DB::table('scene_resources')->select('id')
                    ->whereIn('kind', ['robot', 'accessory']))->exists(), 409, 'SETTLEMENT_REVIEW');
        $next = $p->row_version + 1;
        DB::table('scene_projects')->where('id', $p->id)->update(['state' => 'closed', 'row_version' => $next, 'updated_at' => now('UTC')]);
        app(SceneWorkflow::class)->record('admin', $a->adminId, 'scene_project', $p->id, $next, 'scene.project.closed',
            ['net_minor' => $due, 'deposit_returned_minor' => $deposit, 'cancelled' => $cancelled]);
        return ['state' => 'closed'];
    }

    public static function handle(AdminAccess $a, object $m, string $ref, array $i, string $kind): array
    {
        Shape::fields($i, ['version', 'evidence_ref']);
        Shape::valid(is_int($i['version']) && Shape::uuid($i['evidence_ref']));
        [, $p, $terms] = ProjectDetails::resolve($m, null, $ref, true);
        Guard::check($p->row_version === $i['version'] && ($p->state !== 'closed' || $kind === 'resolve'), 409, 'VERSION_CONFLICT');
        $report = ProjectEvidence::approved($m, $p, $terms, $kind, $i['evidence_ref']);
        Guard::check(($report['version'] ?? null) === $i['version'] && ! DB::table('pc_project_reviews')
            ->where(['market_id' => $m->id, 'evidence_ref' => $i['evidence_ref']])->lockForUpdate()->first(), 409, 'EVIDENCE_USED');
        $data = $report['data'];
        $service = app(SceneProjectService::class);
        $id = $a->adminId;
        $v = $p->row_version;
        $record = null;
        if (in_array($kind, ['evaluate', 'review', 'cancel'], true)) {
            Shape::valid(Shape::uuid($data['change_ref'] ?? null));
            $change = self::change($m, $p, $data['change_ref']);
            Guard::check($change->kind === ($kind === 'cancel' ? 'cancel' : 'change'), 409, 'STATE_CONFLICT');
            if ($kind === 'evaluate') {
                $result = $service->evaluateChange($p->id, $change->id, $v, $data, $id);
            } elseif ($kind === 'review') {
                $result = $service->reviewChange($p->id, $change->id, $v, $data, $id);
            } else {
                $result = $service->processCancellation($p->id, $change->id, $v, $data, $id);
                if ($result['state'] === 'approved') {
                    self::releaseTasks($m, $p);
                }
            }
            $record = $change->id;
        } elseif ($kind === 'rectify') {
            Shape::valid(is_string($data['key'] ?? null) && is_int($data['attempt'] ?? null));
            $last = DB::table('scene_acceptance_records')->where(['project_id' => $p->id, 'item_key' => $data['key']])
                ->orderByDesc('attempt')->lockForUpdate()->first();
            Guard::check($p->state === 'rectification' && $last && $last->result === 'fail' && $last->item_key === $data['key']
                && $last->attempt === $data['attempt'] && ! DB::table('pc_project_reviews')->where(['project_id' => $p->id,
                    'kind' => 'rectify', 'record_id' => $last->id])->exists(), 409, 'STATE_CONFLICT');
            $record = $last->id;
            $result = ['state' => 'awaiting_retest'];
        } elseif ($kind === 'returned') {
            Shape::valid(! isset($data['resource_ids']));
            if (isset($data['resource_refs'])) {
                $links = DB::table('market_resource_links')->where('market_id', $m->id)
                    ->whereIn('ref', $data['resource_refs'])->sharedLock()->get();
                Shape::valid(count($data['resource_refs']) === $links->count());
                $data['resource_ids'] = $links->pluck('resource_id')->all();
            }
            $data['evidence_ids'] = [$report['attachment_id']];
            $result = $service->returnResources($p->id, $v, $data, $id);
        } elseif ($kind === 'resolve') {
            Shape::valid(Shape::uuid($data['ticket_ref'] ?? null) && is_string($data['resolution'] ?? null));
            $ticket = CustomerRecords::locate(DB::table('scene_service_tickets')->where('project_id', $p->id),
                $m, 'scene_ticket', $data['ticket_ref'], true);
            Guard::check($ticket->scope === 'platform_service' && ! DB::table('pc_service_tickets')
                ->where('scene_ticket_id', $ticket->id)->exists(), 409, 'USE_SERVICE_TICKET');
            $result = $service->resolveTicket($ticket->id, $ticket->row_version, $data['resolution'], $id);
            $record = $ticket->id;
        } elseif ($kind === 'record') {
            $data['evidence_ids'] = [$report['attachment_id']];
            $result = $service->recordCommercial($p->id, $v, $data, $id);
            $record = $result['id'];
        } elseif ($kind === 'verify') {
            Shape::valid(Shape::uuid($data['record_ref'] ?? null));
            $receipt = CustomerRecords::locate(DB::table('scene_commercial_records')->where('project_id', $p->id),
                $m, 'scene_receipt', $data['record_ref'], true);
            Guard::check(($data['kind'] ?? '') === $receipt->kind && ($data['amount_minor'] ?? '') === (string) $receipt->amount_minor
                && ($data['deposit_minor'] ?? null) === $receipt->deposit_minor, 409, 'AMOUNT_MISMATCH');
            $origin = DB::table('pc_project_reviews')->where(['project_id' => $p->id, 'kind' => 'record',
                'record_id' => $receipt->id])->lockForUpdate()->first();
            if ($origin) {
                Guard::check($origin->subject !== $a->subject && $origin->evidence_hash === Shape::digest(
                    ProjectEvidence::approved($m, $p, $terms, 'record', $origin->evidence_ref)), 403, 'REVIEW_DENIED');
            } else {
                Guard::check($receipt->kind === 'refund_due', 409, 'EVIDENCE_INVALID');
            }
            $record = $receipt->id;
            $result = $service->reviewCommercial($p->id, $record, $v, $id);
        } else {
            Guard::check($kind === 'settle', 403, 'ACTION_DENIED');
            $result = self::close($a, $m, $p, $data);
        }
        if (in_array($kind, ['rectify', 'resolve'], true)) {
            DB::table('scene_projects')->where(['id' => $p->id, 'row_version' => $v])->update(['row_version' => $v + 1, 'updated_at' => now('UTC')]);
        }
        $current = DB::table('scene_projects')->where('id', $p->id)->lockForUpdate()->sole();
        Guard::check($current->row_version === $v + 1, 409, 'VERSION_CONFLICT');
        $ack = ['ref' => $ref, 'version' => $current->row_version, 'status' => $result['state'] ?? $current->state,
            'project_status' => $current->state, 'review_ref' => (string) Str::uuid()]
            + array_intersect_key($result, array_flip(['refund_due_minor', 'penalty_minor', 'returned']));
        DB::table('pc_project_reviews')->insert(['ref' => $ack['review_ref'], 'market_id' => $m->id, 'project_id' => $p->id,
            'version' => $v, 'kind' => $kind, 'subject' => $a->subject, 'record_id' => $record, 'evidence_ref' => $i['evidence_ref'],
            'evidence_hash' => Shape::digest($report), 'decision' => Shape::encode($ack), 'created_at' => PartnerRules::now()]);
        return $ack;
    }
}
