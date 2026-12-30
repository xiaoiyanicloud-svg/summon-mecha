<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\SceneFinancialMetrics;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

final class MetricFacts
{
    private array $totals;
    private array $incomplete = [];
    private array $seen = [];
    private string $from;
    private string $to;
    private string $oldStart;
    private string $oldEnd;
    private string $source;

    public function __construct(private object $market, private array $spec, string $day, string $asOf)
    {
        $this->totals = array_fill_keys([...MetricPolicy::COUNT, ...MetricPolicy::MONEY], 0);
        $start = new DateTimeImmutable($day, new DateTimeZone($spec['timezone']));
        $utc = new DateTimeZone('UTC');
        $legacy = new DateTimeZone($spec['legacy_timezone']);
        $this->from = $start->setTimezone($utc)->format('Y-m-d H:i:s');
        $this->to = min($start->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'), $asOf);
        Guard::check($this->from < $this->to, 422, 'FUTURE_REPORT');
        $this->oldStart = $start->setTimezone($legacy)->format('Y-m-d H:i:s');
        $this->oldEnd = (new DateTimeImmutable($this->to, $utc))->setTimezone($legacy)->format('Y-m-d H:i:s.u');
        $this->source = $market->runtime_region === 'CN' ? 'pc.cn' : 'pc.intl';
    }

    private function window($q, string $field, bool $legacy = false)
    {
        return $q->where($field, '>=', $legacy ? $this->oldStart : $this->from)
            ->where($field, '<', $legacy ? $this->oldEnd : $this->to);
    }

    private function orders()
    {
        return DB::table('pc_order_contexts as c')->where(['c.market_id' => $this->market->id, 'c.source' => $this->source,
            'c.currency' => $this->market->currency, 'c.exponent' => $this->market->exponent]);
    }

    private function add(string $metric, string $key, int $amount, string $fingerprint): void
    {
        $key = $metric.':'.$key;
        if (isset($this->seen[$key])) {
            if ($this->seen[$key] !== [$amount, $fingerprint]) {
                $this->incomplete[$metric] = true;
            }
            return;
        }
        if ($amount < 0 || $this->totals[$metric] > PHP_INT_MAX - $amount) {
            $this->incomplete[$metric] = true;
            return;
        }
        $this->seen[$key] = [$amount, $fingerprint];
        $this->totals[$metric] += $amount;
    }

    private function international(): void
    {
        if (! RegionalModules::installed('intl.funds')) {
            $this->incomplete += array_fill_keys(MetricPolicy::MONEY, true);
        } else {
            $query = $this->orders()->join('regional_money_entries as e', 'e.order_id', '=', 'c.order_id');
            $keys = ['payment' => 'receipts', 'refund' => 'refunds', 'deposit' => 'deposits', 'deposit_return' => 'deposit_returns'];
            foreach ($this->window($query, 'e.occurred_at')->select('e.*')->orderBy('e.id')->cursor() as $e) {
                if (! isset($keys[$e->kind])) {
                    $this->incomplete['deposits'] = $this->incomplete['deposit_returns'] = true;
                    continue;
                }
                $name = $keys[$e->kind];
                $credit = in_array($e->kind, ['payment', 'deposit'], true);
                if ((! $e->source_receipt_id && ! $e->reviewer_id) || ! $e->external_fact_key || $e->currency !== $this->market->currency
                    || $e->exponent !== $this->market->exponent || ($credit ? $e->signed_minor <= 0 : $e->signed_minor >= 0)) {
                    $this->incomplete[$name] = true;
                    continue;
                }
                $this->add($name, $e->account_id.':'.$e->external_fact_key, abs($e->signed_minor), (string) $e->order_id);
            }
        }
        if (! RegionalModules::installed('intl.delivery')) {
            $this->incomplete['delivered'] = true;
            return;
        }
        $q = $this->orders()->join('market_fulfillments as f', 'f.context_id', '=', 'c.id')
            ->join('market_delivery_actions as d', 'd.fulfillment_id', '=', 'f.id')
            ->where(['f.market_id' => $this->market->id, 'd.action' => 'complete']);
        $this->totals['delivered'] = $this->window($q, 'd.created_at')->distinct()->count('c.order_id');
    }

    private function domestic(): void
    {
        Guard::check($this->market->currency === 'CNY' && $this->market->exponent === 2, 409, 'CURRENCY_MISMATCH');
        $merchants = $this->orders()->join('merchant_orders as m', 'm.bagisto_order_id', '=', 'c.order_id');
        $finished = (clone $merchants)->groupBy('c.order_id')->havingRaw('COUNT(*) = COUNT(m.completed_at)')
            ->havingRaw('MAX(m.completed_at) >= ? AND MAX(m.completed_at) < ?', [$this->oldStart, $this->oldEnd])
            ->select('c.order_id');
        $this->totals['delivered'] = DB::query()->fromSub($finished, 'completed')->count();
        $paid = $this->orders()->join('payment_transaction as p', 'p.order_id', '=', 'c.order_id')
            ->where('p.status', 'paid')->where('p.gateway', '!=', 'mock')->whereNotNull('p.paid_at')
            ->whereNotNull('p.transaction_id')->where('p.transaction_id', '!=', '');
        $tickets = $this->orders()->join('after_sale as s', 's.order_id', '=', 'c.order_id');
        $refunds = (clone $tickets)->join('refund_request as r', 'r.after_sale_id', '=', 's.id')->where('r.status', 'success');
        $cash = $this->orders()->join('merchant_cash_records as b', 'b.subject_id', '=', 'c.order_id')->where('b.kind', 'order');
        $cashRefund = (clone $tickets)->join('merchant_after_sales_tickets as t', 't.after_sale_id', '=', 's.id')
            ->join('merchant_cash_records as b', 'b.subject_id', '=', 't.id')->where('b.kind', 'refund');
        $confirmed = static fn ($q) => $q->where('b.state', 'approved')->whereNotNull('b.active_key')
            ->whereColumn('b.recorded_by', '!=', 'b.reviewed_by')->whereNotNull('b.reviewed_at');
        $cash = $confirmed($cash);
        $cashRefund = $confirmed($cashRefund);
        // 同一母单或售后同时出现两套确认事实时，拒绝在不同业务日各算一次。
        foreach ([[$paid, $cash, 'c.order_id', 'receipts'], [$refunds, $cashRefund, 's.id', 'refunds']] as [$q, $manual, $id, $metric]) {
            $payment = $metric === 'receipts';
            $when = $payment ? 'p.paid_at' : 'r.callback_at';
            $amt = $payment ? 'p.amount' : 'r.amount';
            $fact = $payment ? 'p.transaction_id' : 'r.wechat_refund_no';
            $dupes = (clone $q)->select($id)->groupBy($id)->havingRaw('COUNT(*) > 1');
            if ((clone $q)->whereNull($when)->exists() || (clone $q)->whereIn($id, (clone $manual)->select($id))->exists()
                || DB::query()->fromSub($dupes, 'duplicates')->exists()) {
                $this->incomplete[$metric] = true;
                continue;
            }
            foreach ($this->window($q, $when, true)->select([$id.' as object_id', $amt.' as amount', $fact.' as fact', 'c.totals'])->cursor() as $row) {
                $amount = CustomerOrders::amount($row->amount, 'CNY', 2)['amount_minor'] ?? null;
                if (! $row->fact || ! $amount || ($payment && $amount !== SceneWorkflow::unpack($row->totals)['order_due_minor'])) {
                    $this->incomplete[$metric] = true;
                } else {
                    $this->add($metric, (string) $row->object_id, (int) $amount, (string) $row->fact);
                }
            }
            foreach ($this->window($manual, 'b.occurred_at', true)->select([$id.' as object_id', 'b.*', 'c.totals'])->cursor() as $row) {
                if (! $row->reference || $row->amount_cents < 1 || ($payment && (string) $row->amount_cents !== SceneWorkflow::unpack($row->totals)['order_due_minor'])) {
                    $this->incomplete[$metric] = true;
                } else {
                    $this->add($metric, (string) $row->object_id, $row->amount_cents, $row->reference);
                }
            }
        }
        $deposits = $confirmed((clone $merchants)->join('merchant_cash_records as b', 'b.subject_id', '=', 'm.id')
            ->whereIn('b.kind', ['deposit', 'deposit_return']));
        foreach ($this->window($deposits, 'b.occurred_at', true)->select(['b.*', 'm.deposit_cents'])->cursor() as $row) {
            $metric = $row->kind === 'deposit' ? 'deposits' : 'deposit_returns';
            if (! $row->reference || $row->amount_cents < 1 || $row->amount_cents > $row->deposit_cents) {
                $this->incomplete[$metric] = true;
            } else {
                $this->add($metric, (string) $row->subject_id, $row->amount_cents, $row->reference);
            }
        }
    }

    private function projects(): void
    {
        if (! RegionalModules::installed('pc.projects')) {
            $this->incomplete += array_fill_keys(['projects', 'project_receipts', 'project_refunds'], true);
            return;
        }
        $base = DB::table('project_market_terms as t')->where(['t.market_id' => $this->market->id,
            't.currency' => $this->market->currency, 't.exponent' => $this->market->exponent]);
        $this->totals['projects'] = $this->window(clone $base, 't.created_at')->count();
        $pre = (clone $base)->join('scene_quote_commercial as b', 'b.quote_id', '=', 't.quote_id')
            ->where(['b.kind' => 'offline_receipt', 'b.state' => 'approved'])->whereColumn('b.reviewed_by', '!=', 'b.recorded_by');
        $after = (clone $base)->join('scene_commercial_records as b', 'b.project_id', '=', 't.project_id')
            ->whereIn('b.kind', ['payment_receipt', 'refund_receipt'])->whereColumn('b.reviewed_by', '!=', 'b.recorded_by');
        $affected = [];
        foreach ([[$pre, true], [$after, false]] as [$query, $before]) {
            foreach ($this->window($query, 'b.reviewed_at')->select(['t.project_id as pid', 't.quote_id as qid', 'b.*'])->cursor() as $r) {
                $name = $r->kind === 'refund_receipt' ? 'project_refunds' : 'project_receipts';
                $key = $before ? $r->reference_hash : hash('sha256', mb_strtolower(trim($r->reference)));
                $this->add($name, $r->qid.':'.$key, $r->amount_minor, (string) $r->pid);
                $affected[$r->pid] = $r->qid;
            }
        }
        foreach (array_chunk($affected, 200, true) as $batch) {
            $projects = DB::table('scene_projects')->whereIn('id', array_keys($batch))->get()->all();
            $check = app(SceneFinancialMetrics::class)->summarize(array_values($batch), $projects);
            if (count($projects) !== count($batch) || $check['requires_reconciliation'] || $check['duplicate_receipt_records']) {
                $this->incomplete['project_receipts'] = $this->incomplete['project_refunds'] = true;
            }
        }
    }

    public function collect(): array
    {
        $requested = $this->spec['metrics'];
        if (in_array('inquiries', $requested, true)) {
            $q = DB::table('pc_inquiries')->where(['market_id' => $this->market->id, 'spam' => false])->whereNull('deleted_at');
            $this->totals['inquiries'] = $this->window($q, 'received_at')->count();
        }
        if (in_array('orders', $requested, true)) {
            $this->totals['orders'] = $this->window($this->orders(), 'c.created_at')->distinct()->count('c.order_id');
        }
        if (array_intersect($requested, ['delivered', 'receipts', 'refunds', 'net_goods', 'deposits', 'deposit_returns'])) {
            if ($this->source === 'pc.cn') {
                $this->domestic();
            } else {
                $this->international();
            }
        }
        if (array_intersect($requested, ['projects', 'project_receipts', 'project_refunds'])) {
            $this->projects();
        }
        $this->totals['net_goods'] = $this->totals['receipts'] - $this->totals['refunds'];
        if (! empty($this->incomplete['receipts']) || ! empty($this->incomplete['refunds'])) {
            $this->incomplete['net_goods'] = true;
        }
        $rows = [];
        foreach ($requested as $metric) {
            $rows[$metric] = ! empty($this->incomplete[$metric]) ? null : $this->totals[$metric];
        }
        return $rows;
    }
}
