<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class AccountAccess
{
    private static function email(mixed $value): string
    {
        Shape::valid(is_string($value) && strlen($value) <= 254 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false);

        return strtolower($value);
    }

    private static function real(string $email): bool
    {
        return ! str_ends_with(strtolower($email), '.local') && ! str_ends_with(strtolower($email), '@localhost');
    }

    private static function password(mixed $value): string
    {
        Shape::valid(is_string($value) && mb_strlen($value) >= 12 && strlen($value) <= 72 && ! str_contains($value, "\0"));

        return Hash::make($value);
    }

    private static function throttle(Request $request, string $target): void
    {
        $prefix = 'pc.auth:'.$request->attributes->get('pc.market')->code.':';
        Guard::check(RateLimiter::increment($prefix.PcIdentity::subject($request), 300) <= 20
            && RateLimiter::increment($prefix.PcIdentity::fingerprint($target), 300) <= 10, 429, 'RATE_LIMITED');
    }

    public static function handle(Request $request, string $action, array $input): array
    {
        $market = $request->attributes->get('pc.market');
        if ($action === 'logout') {
            Shape::valid(! $input);
            PcIdentity::rotate($request);

            return ['session_state' => 'anonymous'];
        }
        $policy = PcIdentity::policy($market);
        $features = PcIdentity::capabilities($market);
        $key = $action === 'login' ? 'email_password' : $action;
        Guard::check(in_array($key, $features['methods'], true), 403, 'FEATURE_DISABLED');

        if ($action === 'login') {
            Shape::fields($input, isset($input['challenge_ref']) ? ['method', 'identifier', 'credential', 'challenge_ref']
                : ['method', 'identifier', 'credential']);
            Shape::valid($input['method'] === 'email_password' && is_string($input['credential']) && strlen($input['credential']) <= 256
                && ! str_contains($input['credential'], "\0") && ! isset($input['challenge_ref']));
            $email = self::email($input['identifier']);
            self::throttle($request, $email);
            $user = DB::table('customers')->where('email', $email)->lockForUpdate()->first();
            if (! $user || ! $user->password) {
                Hash::make(Str::random(32));
                throw new Guard(401, 'AUTH_FAILED');
            }
            Guard::check(password_verify($input['credential'], $user->password) && PcIdentity::allowed($user)
                && self::real($email) && strtolower($user->email) === $email, 401, 'AUTH_FAILED');
            $link = PcIdentity::link($market, $user->id);
            DB::afterCommit(fn () => PcIdentity::rotate($request, $user));

            return ['ref' => $link->ref, 'session_state' => 'authenticated', 'next' => 'account'];
        }

        $customer = PcIdentity::current($request, $action === 'link', true);
        Guard::check($action === 'link' || ! $customer, 409, 'STATE_CONFLICT');
        $target = $input['identifier'] ?? $input['email'] ?? $input['challenge_ref'] ?? 'proof';
        Shape::valid(is_string($target) && strlen($target) <= 254);
        self::throttle($request, strtolower($target));

        return PcIdentity::once($request, $customer, 'account.'.$action, $input,
            static function () use ($request, $action, $market, $customer, $policy, $input) {
                if ($action === 'reset' && ($input['step'] ?? null) === 'request') {
                    Shape::fields($input, ['step', 'identifier']);
                    $email = self::email($input['identifier']);
                    $user = DB::table('customers')->where('email', $email)->lockForUpdate()->first();
                    if (PcIdentity::allowed($user) && self::real($email) && strtolower($user->email) === $email) {
                        self::issue($request, $market, 'reset', $email, $user);
                    }

                    return ['next' => 'verify'];
                }
                if ($action === 'register') {
                    return self::register($request, $market, $policy, $input);
                }
                if ($action === 'link') {
                    return self::attach($request, $market, $policy, $customer, $input);
                }
                Shape::fields($input, ['step', 'challenge_ref', 'proof', 'new_credential']);
                Shape::valid($input['step'] === 'confirm');
                $row = self::consume($request, $market, 'reset', $input['proof'], $input['challenge_ref']);
                $user = DB::table('customers')->where('id', $row->customer_id)->lockForUpdate()->first();
                Guard::check(PcIdentity::allowed($user) && self::real((string) $user->email)
                    && hash_equals($row->binding_hash, PcIdentity::binding($user))
                    && hash_equals($row->target_hash, PcIdentity::fingerprint(strtolower($user->email))), 409, 'STATE_CONFLICT');
                DB::table('customers')->where('id', $user->id)->update(['password' => self::password($input['new_credential']),
                    'remember_token' => null, 'updated_at' => now('UTC')]);
                DB::afterCommit(fn () => PcIdentity::rotate($request));

                return ['next' => 'login'];
            });
    }

    private static function issue(Request $request, object $market, string $purpose, string $email,
        ?object $customer, string $binding = ''): void
    {
        $ref = (string) Str::uuid();
        $proof = bin2hex(random_bytes(32));
        $where = ['market_id' => $market->id, 'purpose' => $purpose, 'target_hash' => PcIdentity::fingerprint($email),
            'scope_hash' => PcIdentity::subject($request)];
        $now = now('UTC');
        DB::table('pc_identity_challenges')->where($where)->whereNull('consumed_at')
            ->update(['consumed_at' => $now, 'delivery' => null]);
        DB::table('pc_identity_challenges')->insert($where + ['ref' => $ref, 'customer_id' => $customer?->id,
            'binding_hash' => $customer ? PcIdentity::binding($customer) : $binding,
            'proof_hash' => PcIdentity::fingerprint($proof), 'expires_at' => $now->copy()->addMinutes(10), 'created_at' => $now,
            'delivery' => Crypt::encryptString(Shape::encode(compact('email', 'proof', 'ref', 'purpose')))]);
    }

    private static function consume(Request $request, object $market, string $purpose, mixed $proof, mixed $ref = null): object
    {
        Shape::valid(is_string($proof) && preg_match('/^[a-f0-9]{64}$/D', $proof) && ($purpose === 'register' || Shape::uuid($ref)));
        $row = DB::table('pc_identity_challenges')->where(['market_id' => $market->id, 'purpose' => $purpose,
            'proof_hash' => PcIdentity::fingerprint($proof), 'scope_hash' => PcIdentity::subject($request)])
            ->whereNull('consumed_at')->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
        Guard::check($row && (! $ref || $ref === $row->ref), 409, 'STATE_CONFLICT');
        DB::table('pc_identity_challenges')->where('id', $row->id)->update(['consumed_at' => now('UTC'), 'delivery' => null]);

        return $row;
    }

    private static function register(Request $request, object $market, array $policy, array $input): array
    {
        Shape::fields($input, array_merge(['name', 'email', 'credential', 'consent_rev', 'verification_ref'],
            isset($input['phone']) ? ['phone'] : []));
        $email = self::email($input['email']);
        Shape::valid(self::real($email) && $policy['consent_rev'] === $input['consent_rev'] && is_string($input['name'])
            && preg_match('/^[^<>\p{C}]{1,100}$/uD', $input['name']) && trim($input['name']) !== ''
            && (! isset($input['phone']) || (is_string($input['phone']) && preg_match('/^\+?[0-9]{6,18}$/D', $input['phone']))));
        // 邮箱核验不授予手机号归属。只有独立手机号核验接通后才可写入手机号。
        Guard::check(! isset($input['phone']), 403, 'PHONE_VERIFICATION_REQUIRED');
        $binding = PcIdentity::fingerprint(Shape::encode([$input['name'], $email, $input['phone'] ?? null, $input['consent_rev']]));
        $exists = DB::table('customers')->where('email', $email)->when(isset($input['phone']),
            fn ($q) => $q->orWhere('phone', $input['phone']))->lockForUpdate()->first();
        if ($input['verification_ref'] === null) {
            if (! $exists) {
                self::issue($request, $market, 'register', $email, null, $binding);
            }

            return ['next' => 'verify'];
        }
        $proof = self::consume($request, $market, 'register', $input['verification_ref']);
        Guard::check(! $exists && hash_equals($proof->binding_hash, $binding) && ! isset($input['phone']), 409, 'STATE_CONFLICT');
        $group = DB::table('customer_groups')->where('code', $policy['customer_group'] ?? '')->value('id');
        Guard::check($group !== null, 403, 'FEATURE_DISABLED');
        $now = now('UTC');
        $id = DB::table('customers')->insertGetId(['first_name' => trim($input['name']), 'last_name' => '',
            'email' => $email, 'status' => 1, 'is_verified' => 1, 'customer_group_id' => $group,
            'channel_id' => $market->channel_id, 'password' => self::password($input['credential']),
            'created_at' => $now, 'updated_at' => $now]);
        PcIdentity::link($market, $id, $input['consent_rev']);

        return ['next' => 'login'];
    }

    private static function attach(Request $request, object $market, array $policy, object $customer, array $input): array
    {
        Shape::valid(($input['method'] ?? null) === 'email' && $policy['consent_rev'] === ($input['consent_rev'] ?? null));
        if (isset($input['identifier'])) {
            Shape::fields($input, ['method', 'identifier', 'credential', 'consent_rev']);
            $email = self::email($input['identifier']);
            Guard::check(self::real($email) && is_string($input['credential'])
                && password_verify($input['credential'], (string) $customer->password), 401, 'AUTH_FAILED');
            if (! DB::table('customers')->where('email', $email)->exists()) {
                self::issue($request, $market, 'link', $email, $customer);
            }

            return ['next' => 'verify'];
        }
        Shape::fields($input, ['method', 'challenge_ref', 'proof', 'consent_rev']);
        Shape::valid(Shape::uuid($input['challenge_ref']));
        $pending = DB::table('pc_identity_challenges')->where(['ref' => $input['challenge_ref'], 'customer_id' => $customer->id,
            'purpose' => 'link', 'market_id' => $market->id])->lockForUpdate()->first();
        $row = self::consume($request, $market, 'link', $input['proof'], $input['challenge_ref']);
        Guard::check($pending && $row->id === $pending->id && hash_equals($row->binding_hash, PcIdentity::binding($customer)), 409, 'STATE_CONFLICT');
        $email = json_decode(Crypt::decryptString($pending->delivery), true, 5, JSON_THROW_ON_ERROR)['email'];
        Guard::check(self::real($email) && hash_equals($row->target_hash, PcIdentity::fingerprint($email))
            && ! DB::table('customers')->where('email', $email)->lockForUpdate()->first(), 409, 'STATE_CONFLICT');
        DB::table('customers')->where('id', $customer->id)->update(['email' => $email, 'updated_at' => now('UTC')]);
        $customer->email = $email;
        DB::afterCommit(fn () => PcIdentity::rotate($request, $customer));

        return ['linked' => true];
    }
}
