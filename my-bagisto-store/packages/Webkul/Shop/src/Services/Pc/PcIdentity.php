<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

final class PcIdentity
{
    public static function policy(object $market): array
    {
        $policy = json_decode((string) getenv('PC_ACCOUNT_POLICY', true), true, 10);
        $p = $policy[$market->code] ?? null;
        $at = is_array($p) ? ($p['valid_until'] ?? '') : '';
        if (! is_array($p) || ($p['enabled'] ?? null) !== true || ($p['region'] ?? null) !== app(RegionRuntime::class)->region
            || ! Shape::uuid($p['approval_ref'] ?? null) || ! is_string($at)
            || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $at) || $at <= gmdate('Y-m-d\TH:i:s\Z')
            || ! is_string($p['consent_rev'] ?? null) || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $p['consent_rev'])
            || ! RegionalModules::installed('pc.identity')) {
            return [];
        }

        return $p;
    }

    public static function capabilities(object $market): array
    {
        $p = self::policy($market);
        $actions = [];
        foreach (['email_password', 'register', 'reset', 'link'] as $name) {
            if (($p[$name] ?? false) === true && ($name === 'email_password' || ($p['verified_delivery'] ?? false) === true)) {
                $actions[] = $name;
            }
        }

        return ['methods' => $actions, 'consent_rev' => $p['consent_rev'] ?? null];
    }

    public static function fingerprint(string $value): string
    {
        return hash_hmac('sha256', $value, config('app.key'));
    }

    public static function subject(Request $request): string
    {
        return self::fingerprint($request->session()->get('scope').'|'.$request->session()->getId());
    }

    public static function binding(object $customer): string
    {
        return self::fingerprint(Shape::encode([$customer->id, $customer->email, $customer->password,
            $customer->wechat_openid ?? null, $customer->status, $customer->is_verified, $customer->is_suspended]));
    }

    public static function allowed(?object $customer): bool
    {
        return $customer && (int) $customer->status === 1 && (int) $customer->is_verified === 1 && ! $customer->is_suspended;
    }

    public static function rotate(Request $request, ?object $customer = null): void
    {
        $session = $request->session();
        $scope = $session->get('scope');
        // 只允许本市场匿名凭证随一次登录进入认领步骤。登出、换主体不继承。
        $intent = $session->get('pc_single_claim');
        $ref = $customer && ! $session->has('customer_id') ? \Webkul\Shop\Services\Inquiries\InquiryClaim::pending($request) : null;
        $receipts = $ref ? array_intersect_key($session->get('pc_inquiries', []), [$ref => true]) : [];
        $session->invalidate();
        $session->regenerateToken();
        $session->put('scope', $scope);
        if ($customer) {
            if ($receipts) {
                $session->put('pc_single_claim', $intent);
                $session->put('pc_inquiries', $receipts);
            }
            $session->put(['customer_id' => $customer->id, 'pc_binding' => self::binding($customer)]);
        }
    }

    public static function current(Request $request, bool $required = true, bool $lock = false): ?object
    {
        $session = $request->session();
        $market = $request->attributes->get('pc.market');
        $id = $session->get('customer_id');
        if (! $id) {
            Guard::check(! $required, 401, 'AUTH_REQUIRED');

            return null;
        }
        $customer = null;
        if (self::policy($market)) {
            $customer = DB::table('customers')->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if (self::allowed($customer) && hash_equals(self::binding($customer), (string) $session->get('pc_binding'))) {
                $link = DB::table('pc_customer_links')->where(['market_id' => $market->id, 'customer_id' => $id])
                    ->when($lock, fn ($q) => $q->lockForUpdate())->first();
                if ($link) {
                    $customer->pc_ref = $link->ref;

                    return $customer;
                }
            }
        }
        self::rotate($request);
        if (! $required && $request->route()->getName() === 'region.pc.context') {
            return null;
        }

        throw new Guard(401, 'SESSION_EXPIRED');
    }

    public static function link(object $market, int $customerId, ?string $consent = null): object
    {
        $key = ['market_id' => $market->id, 'customer_id' => $customerId];
        $now = now('UTC');
        DB::table('pc_customer_links')->insertOrIgnore($key + ['ref' => (string) Str::uuid(), 'consent_rev' => $consent,
            'created_at' => $now, 'updated_at' => $now]);
        $row = DB::table('pc_customer_links')->where($key)->lockForUpdate()->first();
        Guard::check($row !== null, 409, 'STATE_CONFLICT');

        return $row;
    }

    public static function once(Request $request, ?object $customer, string $operation, array $data, callable $fn): array
    {
        $market = $request->attributes->get('pc.market');
        $scope = [app(RegionRuntime::class)->region, $market->code, $customer ? 'customer:'.$customer->id : self::subject($request)];

        return RegionalCommand::once($request, $scope, $operation, [self::fingerprint(Shape::encode($data))], $fn);
    }
}
