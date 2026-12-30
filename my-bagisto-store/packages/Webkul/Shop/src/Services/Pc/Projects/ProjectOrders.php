<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Orders\OrderLedger;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\SceneOrderConversionService;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneWorkflow;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

final class ProjectOrders
{
    public static function shown(object $market, array $data): array
    {
        if (! RegionalModules::installed('pc.projects')) {
            return [];
        }
        [, , $quote, $link] = $data;
        $existing = DB::table('project_market_terms')->where(['market_id' => $market->id, 'quote_id' => $quote->id])->first();
        if ($existing) {
            return ['project_ref' => $existing->ref];
        }
        if ($quote->state !== 'accepted') {
            return [];
        }
        $facts = ProjectCommercial::view($link, $quote);
        $facts['can_convert'] = false;
        try {
            self::enabled($market, $data);
            ProjectCommercial::confirm($market, $data);
            $facts['can_convert'] = ! $facts['requires_hold'] || ($facts['hold']['status'] ?? '') === 'held';
        } catch (Guard|SceneWorkflowException) {
            // 仍可读已接受版本及其独立的合同、收款与占用状态。
        }

        return ['commercial' => $facts];
    }

    private static function enabled(object $market, array $data): array
    {
        Guard::check(in_array($market->code, explode(',', (string) getenv('PC_SCENE_CONVERSION_MARKETS', true)), true)
            && config('scenes.workflow_enabled') && config('scenes.order_conversion_enabled') && config('scenes.reservations_enabled')
            && ! core()->getConfigData('emails.general.notifications.emails.general.notifications.new_order')
            && ($market->runtime_region === 'CN' || RegionalModules::installed('intl.orders')), 409, 'FEATURE_DISABLED');

        return ProjectScope::verify($market, $data, 'convert', true);
    }

    public static function convert(Request $request, object $market, object $user, string $ref, array $input): array
    {
        Guard::check(RegionalModules::installed('pc.projects'), 404, 'NOT_FOUND');
        Shape::valid(! array_diff(array_keys($input), ['terms_hash', 'content_hash', 'version', 'hold_group'])
            && (! isset($input['hold_group']) || Shape::uuid($input['hold_group'])));
        $data = ProjectScope::quote($market, $ref, $user->id, true);
        [$scope, $row, $quote] = $data;
        ProjectScope::hashes($quote, $input);
        $ack = PcIdentity::once($request, $user, 'pc.scene.convert', [$ref, $input],
            static function () use ($request, $market, $user, $ref, $data, $input, $scope, $row, $quote) {
                $existing = DB::table('project_market_terms')->where('quote_id', $quote->id)->lockForUpdate()->first();
                if ($existing) {
                    $frozen = SceneWorkflow::unpack($existing->snapshot);
                    Guard::check($existing->market_id === $market->id && $existing->terms_hash === $quote->terms_hash
                        && $frozen['content_hash'] === $quote->content_hash && $frozen['hold_group'] === ($input['hold_group'] ?? null),
                        409, 'VERSION_CONFLICT');

                    return ['project_ref' => $existing->ref, 'order_refs' => $frozen['order_refs'], 'existing' => true];
                }
                Guard::check(! DB::table('scene_order_links')->where('quote_id', $quote->id)->lockForUpdate()->first(),
                    409, 'STATE_CONFLICT');
                $policy = self::enabled($market, $data);
                $approval = ProjectCommercial::confirm($market, $data);
                $area = DB::table('service_areas')->where(['id' => $scope->area_id, 'market_id' => $market->id])->sharedLock()->sole();
                $facts = SceneWorkflow::unpack(DB::table('scene_request_revisions')->where(['request_id' => $row->id,
                    'revision_no' => $row->revision_no])->sharedLock()->value('facts'));
                Guard::check(($facts['city'] ?? '') === $area->city_code && ($facts['timezone'] ?? '') === $area->timezone
                    && is_string($facts['site'] ?? null) && trim($facts['site']) !== '', 409, 'DELIVERY_LOCATION_REQUIRED');
                ProjectHolds::ensure($market, $data, $input['hold_group'] ?? null);
                $engine = app()->makeWith(SceneOrderConversionService::class, ['writer' => MarketOrderWriter::forMarket($market)]);
                $result = $engine->convert(new ScenePrincipal($user->id, null), $quote->id, $input,
                    ProjectScope::key($request, $ref), $market->channel_id);
                $refs = [];
                $due = 0;
                foreach (array_filter([$result['order_id'], $result['skill_order_id']]) as $id) {
                    [$orderRef, $sum] = self::capture($market, $scope, $quote, $area, $id, $result['project_id']);
                    $refs[] = $orderRef;
                    $due += $sum;
                }
                Guard::check($due === $quote->total_minor + $quote->deposit_minor, 409, 'ORDER_TOTAL_MISMATCH');
                $project = (string) Str::uuid();
                DB::table('project_market_terms')->insert(['ref' => $project, 'project_id' => $result['project_id'],
                    'market_id' => $market->id, 'area_id' => $area->id, 'locale' => $request->attributes->get('pc.locale'),
                    'quote_id' => $quote->id, 'terms_hash' => $quote->terms_hash, 'policy_rev' => $market->policy_rev,
                    'currency' => $market->currency, 'exponent' => $market->exponent, 'created_at' => now('UTC'),
                    'snapshot' => Shape::encode(['request_ref' => $scope->ref, 'quote_ref' => $ref,
                        'content_hash' => $quote->content_hash, 'order_refs' => $refs, 'hold_group' => $input['hold_group'] ?? null,
                        'approval_ref' => $policy['approval_ref'], 'settlement' => $policy['settlement'] ?? null,
                        'commercial' => $approval, 'due_minor' => (string) $due, 'deposit_minor' => (string) $quote->deposit_minor])]);

                return ['project_ref' => $project, 'order_refs' => $refs];
            });
        $ack['replayed'] = $ack['replayed'] || ($ack['existing'] ?? false);
        unset($ack['existing']);

        return $ack;
    }

    private static function capture(object $market, object $scope, object $quote, object $area, int $id, int $projectId): array
    {
        $order = DB::table('orders')->where(['id' => $id, 'customer_id' => $scope->customer_id,
            'channel_id' => $market->channel_id])->lockForUpdate()->sole();
        $minor = static function ($value) use ($market): string {
            $amount = CustomerOrders::amount($value, $market->currency, $market->exponent);
            Guard::check($amount !== null, 409, 'ORDER_TOTAL_MISMATCH');

            return $amount['amount_minor'];
        };
        $sum = $minor($order->grand_total);
        $intent = ['project', $projectId, $quote->id, $id];
        $context = OrderLedger::context($market, $order, $area, $scope->flow, 'pc.scene',
            Shape::digest($intent), Shape::digest([...$intent, $quote->content_hash]), $quote->terms_hash,
            ['currency' => $market->currency, 'exponent' => $market->exponent, 'order_due_minor' => $sum,
                'payment_basis' => 'project_commercial'], $quote->id);
        $actual = 0;
        $lines = DB::table('order_items')->where('order_id', $id)->whereNull('parent_id')->orderBy('id')->lockForUpdate()->get();
        Guard::check($lines->isNotEmpty(), 409, 'STATE_CONFLICT');
        foreach ($lines as $line) {
            $additional = SceneWorkflow::unpack($line->additional);
            $meta = $additional['scene'] ?? [];
            Guard::check(($meta['quote_id'] ?? null) === $quote->id && $meta['quote_hash'] === $quote->content_hash
                && $meta['terms_hash'] === $quote->terms_hash, 409, 'STATE_CONFLICT');
            $gross = $minor($line->total);
            $discount = $minor($line->discount_amount);
            $tax = $minor($line->tax_amount);
            $actual += (int) $gross - (int) $discount + (int) $tax;
            if ($order->order_type === 'skill') {
                $e = DB::table('skill_entitlements')->where(['order_id' => $id, 'order_item_id' => $line->id,
                    'customer_id' => $scope->customer_id, 'skill_version_id' => $additional['skill']['version_id'] ?? null,
                    'delivery_channel' => 'app'])->lockForUpdate()->first();
                Guard::check($e && $e->skill_version_id, 409, 'ENTITLEMENT_REQUIRED');
                CustomerRecords::attach($market, $scope->customer_id, 'entitlements', $e->id, $area->id);
            }
            $s = $meta['line_snapshot'];
            OrderLedger::line($context, $line, null, 'scene.'.$meta['quote_line_id'].'.'.$line->id,
                ['sku' => $line->sku, 'product_id' => $line->product_id, 'sku_mapping_id' => $meta['sku_mapping_id'],
                    'skill_version_id' => $additional['skill']['version_id'] ?? null], $s['unit'], (string) $s['version'],
                ['goods_minor' => $gross, 'discount_minor' => $discount, 'tax_extra_minor' => $tax,
                    'charge_type' => $s['charge_type']], $meta['schedule'], ['terms_hash' => $quote->terms_hash]);
        }
        Guard::check($actual === (int) $sum, 409, 'ORDER_TOTAL_MISMATCH');

        return [CustomerRecords::ref($market, 'orders', $id), $actual];
    }
}
