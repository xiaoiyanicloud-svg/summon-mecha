<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class AdminTickets
{
    public static function sessionHash(Request $request): string
    {
        return hash_hmac('sha256', 'staff.session.'.$request->session()->getId(), config('app.key'));
    }

    public static function invalidate(string $subject, ?string $session = null): int
    {
        if (\Webkul\Shop\Services\Region\RegionalModules::installed('admin.sessions')) {
            DB::table('admin_switch_sessions')->where('subject', $subject)
                ->when($session, fn ($q) => $q->where('session_hash', $session))
                ->whereNull('revoked_at')->update(['revoked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                    'revoke_reason' => $session ? 'logout' : 'permission_changed']);
        }

        return DB::table('admin_switch_tickets')->where('subject', $subject)
            ->when($session, fn ($q) => $q->where('origin_session_hash', $session))
            ->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
    }

    public static function issue(AdminAccess $access, Request $request, array $input): array
    {
        $install = $access->installation;
        Guard::check($install->signing(), 503, 'FEATURE_DISABLED');
        $generation = $install->generation();
        Guard::check(count($input) === 4 && isset($input['target_market'], $input['target_region'], $input['version'])
            && is_int($input['version']) && ($input['return_key'] ?? '') === 'dashboard'
            && is_string($input['target_market']) && in_array($input['target_region'], ['CN', 'INTL'], true)
            && $input['target_region'] !== $install->region, 422, 'VALIDATION_FAILED');
        $local = array_keys($access->scopes[$install->region]);
        $source = $request->headers->get('X-Admin-Market', count($local) === 1 ? $local[0] : '');
        $target = $input['target_region'];
        $market = $input['target_market'];
        Guard::check($access->allows($install->region, $source, 'regional.switch')
            && $access->allows($target, $market, 'regional.switch'));
        if ($install->interactive() || $request->headers->has('X-Admin-Scope')) {
            Guard::check(hash_equals($access->fingerprint(), (string) $request->headers->get('X-Admin-Scope')),
                409, 'VERSION_CONFLICT');
        }
        Guard::check($access->version === $input['version'], 409, 'VERSION_CONFLICT');
        $peer = $install->peer($target);
        $session = self::sessionHash($request);
        $now = now('UTC');
        $expires = $now->copy()->addSeconds(45);
        $existing = DB::table('admin_switch_tickets')->where(['subject' => $access->subject, 'origin_session_hash' => $session,
            'target_region' => $target, 'target_market' => $market, 'generation' => $generation])
            ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', $now->format('Y-m-d H:i:s.u'))
            ->lockForUpdate()->first();
        Guard::check(! $existing, 409, 'STATE_CONFLICT');
        $ticket = bin2hex(random_bytes(32));
        $state = bin2hex(random_bytes(32));
        DB::table('admin_switch_tickets')->insert([
            'digest' => hash('sha256', $ticket), 'state_digest' => hash('sha256', $state),
            'issuer' => $install->issuer, 'subject' => $access->subject, 'audience' => $peer['audience'],
            'source_market' => $source, 'target_region' => $target, 'target_market' => $market,
            'origin_session_hash' => $session, 'scope_digest' => $access->fingerprint(), 'grant_version' => $access->version,
            'return_key' => 'dashboard', 'generation' => $generation, 'expires_at' => $expires->format('Y-m-d H:i:s.u'),
        ]);
        if ($install->exchange()) {
            AdminSessions::reserve($request, $access, $market, hash('sha256', $ticket));
        }
        AdminAudit::append($access->subject, $market, 'regional.switch', 'ticket', null, 'issued', null,
            $request->attributes->get('pc.request_id'), ['source' => $install->region, 'target' => $target,
                'generation' => $generation, 'auth_version' => $access->version]);

        return ['method' => 'POST', 'action' => $peer['audience'].'/regional/v1/switch/accept',
            'fields' => ['ticket' => $ticket, 'state' => $state, 'return_key' => 'dashboard'],
            'expires_at' => $expires->toISOString()];
    }
}
