<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionalSchema;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 部署端单次执行本区审批清单。审批摘要由受控进程单独注入，禁止由请求或浏览器生成。 */
final class AdminProvisioning
{
    public static function apply(Deployment $pin, string $json): array
    {
        $region = $pin->value('region');
        Deployment::require(PHP_SAPI === 'cli' && app(RegionRuntime::class)->role === 'deploy'
            && getenv('PC_ADMIN_PROVISION_ENABLED', true) === 'true' && strlen($json) <= 16384
            && hash_equals((string) getenv('PC_ADMIN_APPROVAL_SHA256', true), hash('sha256', $json))
            && RegionalModules::installed('admin.transfers') && ! $pin->stagingRecovery()
            && DB::table('region_identity')->where(['region' => $region, 'id' => 1, 'instance_tag' => $pin->value('uuid'),
                'schema_rev' => RegionalSchema::REVISION, 'environment' => $pin->value('environment')])
                ->whereNotNull('verified_at')->count() === 1 && DB::table('region_identity')->count() === 1);
        $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        Deployment::require(is_array($data) && ($data['region'] ?? '') === $region
            && is_int($data['approved_by'] ?? null) && Str::isUuid($data['approval_ref'] ?? '')
            && is_string($data['issuer'] ?? null) && preg_match('/^[A-Za-z0-9.-]{1,80}$/D', $data['issuer']));

        return DB::transaction(function () use ($data, $region) {
            $id = $data['approval_ref'];
            $operator = DB::table('admins')->where('id', $data['approved_by'])->where('status', 1)->lockForUpdate()->first();
            Deployment::require($operator && ! DB::table('admin_region_audits')->where('request_id', $id)->lockForUpdate()->exists());
            if (($data['mode'] ?? null) === 'stop') {
                Deployment::require(count($data) === 5);
                $link = DB::table('admin_identity_links')->where(['issuer' => $data['issuer'], 'admin_id' => $operator->id])
                    ->lockForUpdate()->sole();
                $count = DB::table('admin_switch_tickets')->whereNull('revoked_at')->whereNull('used_at')
                    ->update(['revoked_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                $leases = RegionalModules::installed('admin.sessions')
                    ? DB::table('admin_switch_sessions')->whereNull('revoked_at')->update([
                        'revoked_at' => now('UTC'), 'revoke_reason' => 'logout',
                    ]) : 0;
                AdminAudit::append($link->subject, 'local', 'regional.switch.stop', 'batch', $id,
                    'revoked', 'suspension', $id, ['count' => $count, 'region' => $region, 'removed' => $leases]);

                return ['status' => 'stopped', 'count' => $count, 'sessions' => $leases];
            }
            Deployment::require(($data['mode'] ?? null) === 'enroll' && count($data) === 12
                && is_int($data['admin_id'] ?? null) && $data['admin_id'] !== $data['approved_by']
                && Str::isUuid($data['subject'] ?? '') && strtolower($data['subject']) === $data['subject']
                && in_array($data['target_region'] ?? '', ['CN', 'INTL'], true)
                && preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $data['market_key'] ?? '')
                && is_array($data['actions'] ?? null) && $data['actions']);
            $market = $data['market_key'];
            $target = $data['target_region'];
            $subject = $data['subject'];
            $start = $data['valid_from'] ?? '';
            $end = $data['expires_at'] ?? '';
            foreach ([$start, $end] as $time) {
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time, new DateTimeZone('UTC'));
                Deployment::require($parsed && $parsed->format('Y-m-d H:i:s') === $time);
            }
            Deployment::require($start < $end && $end > now('UTC')->format('Y-m-d H:i:s')
                && ($target !== $region || DB::table('business_markets')->whereRaw('BINARY code = ?', [$market])->exists()));
            $actions = AdminGrants::actions($data['actions']);
            $admin = DB::table('admins')->where('id', $data['admin_id'])->where('status', 1)->lockForUpdate()->first();
            Deployment::require($admin !== null);
            $link = DB::table('admin_identity_links')->where('subject', $subject)->lockForUpdate()->first();
            if ($link) {
                Deployment::require($link->issuer === $data['issuer'] && (int) $link->admin_id === $data['admin_id']
                    && $link->status === 'active' && ! $link->revoked_at);
                DB::table('admin_identity_links')->where('id', $link->id)->increment('auth_version');
                AdminTickets::invalidate($subject);
            } else {
                DB::table('admin_identity_links')->insert(['issuer' => $data['issuer'], 'subject' => $subject,
                    'admin_id' => $data['admin_id'], 'status' => 'active', 'auth_version' => 1]);
            }
            $ref = (string) Str::uuid();
            DB::table('admin_region_grants')->insert([
                'ref' => $ref, 'subject' => $subject, 'target_region' => $target, 'market_key' => $market,
                'permissions' => json_encode(['schema' => 1, 'actions' => $actions], JSON_THROW_ON_ERROR),
                'grant_version' => 1, 'valid_from' => $start, 'expires_at' => $end, 'approved_by' => $operator->id,
            ]);
            AdminAudit::append($subject, $market, 'regional.grants.enroll', 'grant', $ref, 'approved', 'review',
                $id, ['region' => $target, 'version' => 1, 'added' => count($actions)]);

            return ['ref' => $ref, 'status' => 'enrolled', 'version' => 1];
        });
    }
}
