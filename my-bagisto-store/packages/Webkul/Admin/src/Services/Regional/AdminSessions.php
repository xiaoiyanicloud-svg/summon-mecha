<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\StaffChannel;
use Webkul\User\Models\Admin;

final class AdminSessions
{
    public static function reserve(Request $request, AdminAccess $actor, string $market, string $digest): void
    {
        $request->session()->put('regional.issued', $actor->subject);
        DB::table('admin_switch_sessions')->insert([
            'ref' => (string) Str::uuid(), 'subject' => $actor->subject, 'direction' => 'issued',
            'revoke_event' => (string) Str::uuid(),
            'ticket_digest' => $digest, 'session_hash' => AdminTickets::sessionHash($request), 'market_key' => $market,
            'source_version' => $actor->version, 'local_version' => $actor->version,
            'expires_at' => now('UTC')->addMinutes(min(30, (int) config('session.lifetime'))),
        ]);
    }

    public static function accept(Request $request, AdminInstallation $here): string
    {
        $form = $request->request->all();
        Guard::check($here->exchange() && $request->getRealMethod() === 'POST'
            && $request->headers->get('Origin') === $here->peer($here->other())['source']
            && strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0])) === 'application/x-www-form-urlencoded'
            && ! $request->query->count() && ! $request->files->count()
            && strlen($request->getContent()) <= 512 && count($form) === 3 && ($form['return_key'] ?? '') === 'dashboard');
        foreach (['ticket', 'state'] as $field) {
            Guard::check(is_string($form[$field] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $form[$field]));
        }
        // 不允许把已有目标账号静默换成另一个账号。拒绝不覆盖原 Cookie。
        Guard::check(! auth('admin')->check(), 409, 'STATE_CONFLICT');
        $proof = StaffChannel::load(app(Deployment::class))->call(StaffChannel::EXCHANGE, $form + [
            'audience' => $here->origin.'/'.config('app.admin_url'),
        ]);
        $subject = $proof['subject'] ?? '';
        $market = $proof['market'] ?? '';
        $ref = $proof['link'] ?? '';
        $version = $proof['grant_version'] ?? 0;
        Guard::check(Str::isUuid($subject) && Str::isUuid($ref) && $proof['issuer'] === $here->issuer
            && is_int($version) && $version > 0 && $proof['expiry'] > time()
            && in_array($market, $here->markets[$here->region], true));
        $guard = auth('admin');
        try {
            DB::transaction(static function () use ($request, $here, $guard, $subject, $ref, $market, $version, $proof) {
                $link = DB::table('admin_identity_links')->where(['subject' => $subject, 'issuer' => $here->issuer,
                    'status' => 'active'])->whereNull('revoked_at')->lockForUpdate()->first();
                Guard::check($link !== null);
                $admin = Admin::query()->whereKey($link->admin_id)->sharedLock()->first();
                if ($admin) {
                    $admin->setRelation('role', $admin->role()->sharedLock()->first());
                }
                $actor = $admin ? AdminAccess::resolve($here, $admin) : null;
                Guard::check($actor !== null && $actor->subject === $subject
                    && $actor->allows($here->region, $market, 'regional.switch')
                    && ! self::withdrawn($subject, $version, $ref));
                $request->session()->invalidate();
                $guard->login($admin, false);
                $request->session()->regenerate(true);
                $request->session()->put('regional.version', $actor->version);
                $request->session()->put('regional.link', $ref);
                $request->session()->put('regional.scope', $actor->fingerprint());
                DB::table('admin_switch_sessions')->insert([
                    'ref' => $ref, 'subject' => $subject, 'direction' => 'received',
                    'market_key' => $market, 'session_hash' => AdminTickets::sessionHash($request),
                    'source_version' => $version, 'local_version' => $actor->version,
                    'expires_at' => gmdate('Y-m-d H:i:s', min($proof['expiry'], time() + 1800)), 'activated_at' => now('UTC'),
                ]);
                AdminAudit::append($subject, $market, 'regional.switch.accept', 'session', $ref, 'accepted', null,
                    (string) Str::uuid(), ['auth_version' => $actor->version, 'source' => $here->other()]);
            });
        } catch (Throwable $e) {
            $guard->forgetUser();
            $request->session()->invalidate();
            throw $e;
        }

        return $market;
    }

    private static function withdrawn(string $subject, int $version, string $ref): bool
    {
        return DB::table('admin_region_audits')->where(['subject' => $subject, 'action' => 'regional.revoke'])
            ->where(fn ($q) => $q->where('target_ref', $ref)->orWhereNull('target_ref'))
            ->where('detail->auth_version', '>=', $version)->exists();
    }

    /** 每次区域请求复查本地主体、市场和来源授权。原国内会话不调用此路径。 */
    public static function verify(AdminAccess $access, Request $request): ?string
    {
        $ref = $request->session()->get('regional.link');
        if (! $access->installation->exchange() || ! Str::isUuid($ref)
            || ! hash_equals($access->fingerprint(), (string) $request->session()->get('regional.scope'))) {
            return null;
        }
        return self::verifyLink($access, $ref, AdminTickets::sessionHash($request));
    }

    public static function verifyLink(AdminAccess $access, string $ref, string $sessionHash): ?string
    {
        if (! $access->installation->exchange() || ! Str::isUuid($ref)) {
            return null;
        }
        $row = DB::table('admin_switch_sessions')->where(['ref' => $ref, 'subject' => $access->subject,
            'direction' => 'received', 'local_version' => $access->version, 'session_hash' => $sessionHash])
            ->whereNotNull('activated_at')->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->first();
        if (! $row || ! $access->allows($access->installation->region, $row->market_key, 'regional.switch')) {
            return null;
        }
        try {
            $status = StaffChannel::load(app(Deployment::class))->call(StaffChannel::EXCHANGE, [
                'check' => $row->ref, 'audience' => $access->installation->origin.'/'.config('app.admin_url'),
            ]);
            if (($status['valid'] ?? false) === true && $status['market'] === $row->market_key
                && $status['grant_version'] === (int) $row->source_version
                && DB::table('admin_switch_sessions')->where('id', $row->id)->whereNull('revoked_at')->exists()) {
                return $row->market_key;
            }
        } catch (Throwable) {
            // 来源故障时只拒绝关联的新权限，不回查旧系统。
        }

        return null;
    }

    public function logout(object $event): void
    {
        if ($event->guard !== 'admin' || ! request()->hasSession()) {
            return;
        }
        $session = request()->session();
        $subject = $session->pull('regional.issued');
        $ref = $session->pull('regional.link');
        if (app()->bound(AdminHttp::class)
            && \Webkul\Shop\Services\Region\RegionalModules::installed('admin.exports')) {
            AdminExports::endSession(AdminTickets::sessionHash(request()));
        }
        if (! $subject && ! $ref) {
            return;
        }
        $hash = AdminTickets::sessionHash(request());
        DB::transaction(static function () use ($subject, $ref, $hash) {
            if ($subject) {
                AdminTickets::invalidate($subject, $hash);
            }
            if ($ref) {
                DB::table('admin_switch_sessions')->where(['ref' => $ref, 'session_hash' => $hash, 'direction' => 'received'])
                    ->whereNull('revoked_at')->update(['revoked_at' => now('UTC')]);
            }
        }, 3);
    }
}
