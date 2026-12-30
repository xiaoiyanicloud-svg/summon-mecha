<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class MarketContract
{
    public static function policy(object $market, string $flow, bool $new = false): ?array
    {
        $config = json_decode((string) getenv('PC_INTL_CHECKOUT', true), true, 12);
        $p = $config[$market->code][$flow] ?? null;
        if (app(RegionRuntime::class)->region !== 'INTL' || ! is_array($p) || ($p['region'] ?? '') !== 'INTL'
            || ($p['currency'] ?? null) !== $market->currency || ($p['exponent'] ?? null) !== $market->exponent
            || ! in_array($flow, ['rent', 'buy', 'parts', 'skills'], true) || ($p['preview'] ?? false) !== true
            || ($new && ($p['create'] ?? false) !== true) || ! is_int($p['revision'] ?? null) || $p['revision'] < 1
            || ! RegionalModules::installed('intl.orders')) {
            return null;
        }
        foreach (['approval_ref', 'template_ref', 'payee_ref', 'seller_ref'] as $field) {
            if (! Shape::uuid($p[$field] ?? null)) {
                return null;
            }
        }
        foreach (['zh', 'en', 'ja'] as $lang) {
            if (! is_string($p['terms'][$lang] ?? null) || ! trim($p['terms'][$lang]) || mb_strlen($p['terms'][$lang]) > 8000) {
                return null;
            }
        }
        if (! is_string($p['seller'] ?? null) || ! trim($p['seller']) || mb_strlen($p['seller']) > 160
            || PartnerRules::date($p['valid_until'] ?? null) <= PartnerRules::now()) {
            return null;
        }
        unset($p['plans']);

        return $p;
    }

    public static function methods(object $market, array $policy, array $allowed): array
    {
        $methods = [];
        foreach ($allowed as $name => $choice) {
            if (! Shape::uuid($choice['account_ref'] ?? null)
                || ! in_array($choice['kind'] ?? null, ['review', 'provider'], true)
                || ($name === 'corporate') !== ($choice['kind'] === 'review')) {
                continue;
            }
            $row = DB::table('market_payment_accounts')->where(['market_id' => $market->id, 'state' => 'approved',
                'account_ref' => $choice['account_ref'], 'legal_ref' => $policy['payee_ref'], 'accept_new' => true,
                'approval_ref' => $choice['approval_ref']])->where('valid_until', '>', PartnerRules::now())->sharedLock()->first();
            if ($row && $row->reviewed_by && $row->recorded_by !== $row->reviewed_by
                && ($row->provider === 'bank') === ($choice['kind'] === 'review')
                && in_array($market->currency, json_decode($row->currencies, true, 4, JSON_THROW_ON_ERROR), true)
                && in_array($name, json_decode($row->methods, true, 4, JSON_THROW_ON_ERROR), true)
                && ($choice['kind'] === 'review' ? RegionalModules::installed('intl.funds')
                    : (bool) $row->accept_callbacks && RegionalModules::installed('intl.gateway'))) {
                try {
                    if (! PaymentAccount::open($market, $row)) {
                        continue;
                    }
                } catch (Guard) {
                    continue;
                }
                $methods[$name] = ['account_ref' => $row->account_ref, 'provider' => $row->provider,
                    'merchant_digest' => $row->merchant_digest, 'version' => $row->version, 'payee' => $row->beneficiary,
                    'approval_ref' => $row->approval_ref, 'kind' => $choice['kind']];
            }
        }

        return $methods;
    }

    public static function terms(array $p, array $methods): array
    {
        $names = array_unique(array_column($methods, 'payee'));
        Guard::check(count($names) === 1, 409, 'PAYMENT_UNAVAILABLE');

        return ['template_ref' => $p['template_ref'], 'revision' => $p['revision'], 'seller' => $p['seller'],
            'beneficiary' => reset($names), 'terms' => array_intersect_key($p['terms'], array_flip(['zh', 'en', 'ja']))];
    }

    public static function freeze(object $context, array $result): void
    {
        $p = $result['settings'];
        $preview = $result['public'];
        $terms = $preview['contract'] + ['deduction_policy' => $p['deduction_policy'] ?? [],
            'partner_terms' => $p['partner_terms'] ?? [],
            'items' => $preview['items'], 'totals' => $preview['totals'],
            'area_ref' => $preview['area_ref'], 'start_on' => $preview['start_on'], 'last_on' => $preview['last_on'],
            'timezone' => $preview['timezone'], 'approval_ref' => $p['approval_ref']];
        DB::table('pc_market_contracts')->insert(['ref' => (string) Str::uuid(), 'context_id' => $context->id,
            'market_id' => $context->market_id, 'template_ref' => $p['template_ref'], 'template_rev' => $p['revision'],
            'seller_ref' => $p['seller_ref'], 'payee_ref' => $p['payee_ref'], 'terms' => Shape::encode($terms),
            'price_versions' => Shape::encode($preview['price_versions']), 'methods' => Shape::encode($result['methods']),
            'digest' => Shape::digest([$context->terms_hash, $terms, $preview['price_versions'], $result['methods'],
                $p['seller_ref'], $p['payee_ref']]), 'accepted_at' => now('UTC')]);
    }

    public static function read(object $context): object
    {
        $row = DB::table('pc_market_contracts')->where(['context_id' => $context->id, 'market_id' => $context->market_id])
            ->sharedLock()->first();
        Guard::check($row !== null, 409, 'CONTRACT_REQUIRED');
        foreach (['terms', 'price_versions', 'methods'] as $key) {
            $row->$key = json_decode($row->$key, true, 16, JSON_THROW_ON_ERROR);
        }
        Guard::check(hash_equals($row->digest, Shape::digest([$context->terms_hash, $row->terms, $row->price_versions,
            $row->methods, $row->seller_ref, $row->payee_ref])) && $row->terms['revision'] === $row->template_rev
            && $row->terms['template_ref'] === $row->template_ref
            && Shape::digest($row->terms['totals']) === Shape::digest(json_decode($context->totals, true, 12, JSON_THROW_ON_ERROR)),
            409, 'CONTRACT_MISMATCH');

        return $row;
    }

    public static function decorate(object $market, object $order, object $context, array $view): array
    {
        $contract = self::read($context);
        $view['payment_state'] = 'unconfirmed';
        if (isset($view['lines'])) {
            $view['contract'] = array_intersect_key($contract->terms,
                array_flip(['revision', 'template_ref', 'seller', 'beneficiary', 'terms'])) + [
                    'ref' => $contract->ref, 'accepted_at' => PartnerRules::iso($contract->accepted_at),
                    'price_versions' => $contract->price_versions];
            $cancel = DB::table('pc_order_cancellations')->where('context_id', $context->id)->first();
            $view['cancel_request'] = $cancel?->status;
            if (! $cancel && $order->status === 'pending'
                && in_array($market->code, explode(',', (string) getenv('PC_CANCEL_MARKETS', true)), true)) {
                $view['allowed_actions'][] = 'cancel';
            }
        }

        return InternationalPayment::decorate($market, $order, $context, $contract, $view);
    }
}
