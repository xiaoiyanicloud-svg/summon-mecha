<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\User\Models\Admin;

final readonly class AdminExchange
{
    public function __construct(private AdminInstallation $here) {}

    public function exchange(array $command): array
    {
        $checking = isset($command['check']);
        $other = $this->here->other();
        $peer = $this->here->peer($other);
        Guard::check($this->here->signing() && ($command['audience'] ?? null) === $peer['audience']);
        if ($checking) {
            Guard::check(count($command) === 2 && Str::isUuid($command['check']));
        } else {
            Guard::check(count($command) === 4 && ($command['return_key'] ?? null) === 'dashboard');
            foreach (['ticket', 'state'] as $key) {
                Guard::check(is_string($command[$key] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $command[$key]));
            }
        }

        return DB::transaction(function () use ($command, $checking, $other) {
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $query = DB::table('admin_switch_sessions')->where('direction', 'issued')
                ->whereNull('revoked_at')->where('expires_at', '>', $now);
            if ($checking) {
                $query->where('ref', $command['check'])->whereNotNull('activated_at');
            } else {
                $query->where('ticket_digest', hash('sha256', $command['ticket']))->whereNull('activated_at');
            }
            $lease = $query->lockForUpdate()->first();
            Guard::check($lease !== null);
            $ticket = DB::table('admin_switch_tickets')->where('digest', $lease->ticket_digest)
                ->whereNull('revoked_at')->lockForUpdate()->first();
            Guard::check($ticket && $ticket->issuer === $this->here->issuer && $ticket->subject === $lease->subject
                && $ticket->target_region === $other && $ticket->target_market === $lease->market_key
                && $ticket->audience === $command['audience'] && $ticket->return_key === 'dashboard'
                && (int) $ticket->generation === $this->here->generation()
                && (int) $lease->source_version === (int) $ticket->grant_version
                && hash_equals($ticket->origin_session_hash, $lease->session_hash));
            if (! $checking) {
                Guard::check(! $ticket->used_at && $ticket->expires_at > $now
                    && hash_equals($ticket->state_digest, hash('sha256', $command['state'])));
            } else {
                Guard::check($ticket->used_at !== null);
            }
            $link = DB::table('admin_identity_links')->where('subject', $ticket->subject)->lockForUpdate()->first();
            $admin = $link ? Admin::query()->whereKey($link->admin_id)->sharedLock()->first() : null;
            if ($admin) {
                $admin->setRelation('role', $admin->role()->sharedLock()->first());
            }
            $access = $admin ? AdminAccess::resolve($this->here, $admin) : null;
            Guard::check($access !== null && $access->version === (int) $ticket->grant_version
                && hash_equals($ticket->scope_digest, $access->fingerprint())
                && $access->allows($this->here->region, $ticket->source_market, 'regional.switch')
                && $access->allows($other, $ticket->target_market, 'regional.switch'));
            if ($checking) {
                return ['valid' => true, 'market' => $lease->market_key, 'grant_version' => $access->version];
            }
            $usedAt = now('UTC')->format('Y-m-d H:i:s.u');
            Guard::check(DB::table('admin_switch_tickets')->where('id', $ticket->id)->whereNull('used_at')
                ->whereNull('revoked_at')->where('expires_at', '>', $usedAt)->update(['used_at' => $usedAt]) === 1);
            Guard::check(DB::table('admin_switch_sessions')->where('id', $lease->id)->whereNull('activated_at')
                ->whereNull('revoked_at')->update(['activated_at' => $usedAt]) === 1);
            AdminAudit::append($access->subject, $lease->market_key, 'regional.switch.exchange', 'session', $lease->ref,
                'consumed', null, (string) Str::uuid(), ['auth_version' => $access->version, 'target' => $other]);

            return ['issuer' => $this->here->issuer, 'subject' => $access->subject, 'grant_version' => $access->version,
                'market' => $lease->market_key, 'expiry' => strtotime($lease->expires_at.' UTC'), 'link' => $lease->ref];
        }, 3);
    }

    public function revoke(array $command): array
    {
        $subject = $command['subject'] ?? '';
        $event = $command['event_id'] ?? '';
        $version = $command['auth_version'] ?? null;
        $reason = $command['reason'] ?? '';
        $ref = $command['link'] ?? null;
        Guard::check(Str::isUuid($subject) && Str::isUuid($event) && is_int($version) && $version > 0
            && in_array($reason, ['logout', 'permission_changed', 'disabled'], true)
            && ($reason === 'logout' ? Str::isUuid($ref) : $ref === null)
            && count($command) === ($ref ? 5 : 4));

        return DB::transaction(function () use ($subject, $event, $version, $reason, $ref) {
            $link = DB::table('admin_identity_links')->where(['subject' => $subject, 'issuer' => $this->here->issuer])
                ->lockForUpdate()->first();
            Guard::check($link !== null);
            $old = DB::table('admin_region_audits')->where('event_ref', $event)->first();
            if ($old) {
                Guard::check($old->subject === $subject && $old->action === 'regional.revoke' && $old->reason === $reason
                    && $old->target_ref === $ref && json_decode($old->detail, true)['auth_version'] === $version);

                return ['replayed' => true];
            }
            $query = DB::table('admin_switch_sessions')->where(['subject' => $subject, 'direction' => 'received'])
                ->where('source_version', '<=', $version)->whereNull('revoked_at')
                ->when($ref, fn ($q) => $q->where('ref', $ref));
            $market = (clone $query)->value('market_key') ?? 'local';
            $count = $query->update(['revoked_at' => now('UTC')]);
            AdminAudit::append($subject, $market, 'regional.revoke', 'session', $ref, 'revoked', $reason, $event,
                ['auth_version' => $version, 'count' => $count, 'source' => $this->here->other()], $event);

            return ['replayed' => false];
        }, 3);
    }
}
