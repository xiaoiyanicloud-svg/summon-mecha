<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\User\Models\Admin;

/** 本区专用数据库队列。只认本区任务表，不会读取或抢占旧 scene.* 和事件队列。 */
final class AdminExportWorker
{
    public static function drain(): array
    {
        Deployment::require(PHP_SAPI === 'cli' && getenv('PC_ADMIN_EXPORT_WORKER', true) === 'true'
            && app(RegionRuntime::class)->role === 'worker');
        $pin = json_decode((string) getenv('PC_ADMIN_DEPLOYMENT', true), true, 8, JSON_THROW_ON_ERROR);
        Deployment::require($pin['prefix'] === config('app.admin_url') && is_string($pin['origin']));
        $here = AdminInstallation::verify(Request::create($pin['origin'].'/'));
        Deployment::require($here->exports());
        $count = ['ready' => 0, 'revoked' => 0, 'skipped' => 0, 'failed' => 0, 'purged' => 0];
        $target = DB::table(AdminExports::TABLE)->where('region', $here->region);
        $expired = (clone $target)->whereNull('purged_at')->where('expires_at', '<=', now('UTC'))
            ->orderBy('expires_at')->orderBy('id')->limit(50)->pluck('id');
        foreach ($expired as $id) {
            $done = DB::transaction(static function () use ($target, $id) {
                $item = (clone $target)->where('id', $id)->whereNull('purged_at')->lockForUpdate()->first();
                if (! $item) {
                    return false;
                }
                $disk = Storage::disk('exports');
                $path = AdminExports::path($item);
                if ($disk->exists($path)) {
                    Deployment::require($disk->delete($path));
                }
                (clone $target)->where('id', $id)->update(['purged_at' => now('UTC'), 'status' => 'expired']);

                return true;
            });
            $count['purged'] += (int) $done;
        }

        $batch = $target->where('status', 'queued')->where('expires_at', '>', now('UTC'))
            ->orderBy('attempts')->orderBy('id')->limit(10)->get();
        foreach ($batch as $job) {
            try {
                $count[self::process($here, $job)]++;
            } catch (Throwable) {
                // 不回显异常或文件名。异常回滚不会产生 ready 状态，后续进程可重取同一任务。
                DB::transaction(static function () use ($job) {
                    $entry = DB::table(AdminExports::TABLE)->where('id', $job->id)->where('status', 'queued');
                    $row = (clone $entry)->lockForUpdate()->first();
                    if ($row && $row->attempts === $job->attempts) {
                        $values = ['attempts' => $row->attempts + 1];
                        if ($values['attempts'] >= 3) {
                            $values += ['status' => 'failed', 'finished_at' => now('UTC')];
                            self::audit($job, 'failed', 'REGION_UNAVAILABLE');
                        }
                        $entry->update($values);
                    }
                });
                $count['failed']++;
            }
        }

        return $count;
    }

    private static function process(AdminInstallation $here, object $job): string
    {
        // 远端仅确认来源会话。不得持着本地锁等待对端。
        $linked = null;
        if ($job->link_ref) {
            $userId = DB::table('admin_identity_links')->where('subject', $job->subject)->value('admin_id');
            $user = Admin::query()->find($userId);
            $initial = $user ? AdminAccess::resolve($here, $user) : null;
            if ($initial && AdminSessions::verifyLink($initial, $job->link_ref, $job->session_hash) === $job->market_key) {
                $linked = $initial->fingerprint();
            }
        }

        return DB::transaction(static function () use ($here, $job, $linked) {
            $link = DB::table('admin_identity_links')->where('subject', $job->subject)->lockForUpdate()->first();
            $user = $link ? Admin::query()->whereKey($link->admin_id)->lockForUpdate()->first() : null;
            if ($user) {
                $user->setRelation('role', $user->role()->lockForUpdate()->first());
            }
            $entry = DB::table(AdminExports::TABLE)->where(['id' => $job->id, 'ref' => $job->ref, 'region' => $here->region]);
            $current = (clone $entry)->lockForUpdate()->first();
            if (! $current || $current->status !== 'queued' || $current != $job) {
                return 'skipped';
            }
            try {
                $actor = $user ? AdminAccess::resolve($here, $user) : null;
                Guard::check($actor && $actor->subject === $job->subject && $actor->version === (int) $job->grant_version
                    && $actor->mayExport($job->market_key) && $job->expires_at > now('UTC')->format('Y-m-d H:i:s.u'));
                if ($job->link_ref) {
                    Guard::check($linked === $actor->fingerprint() && DB::table('admin_switch_sessions')->where([
                        'ref' => $job->link_ref, 'subject' => $job->subject, 'direction' => 'received',
                        'local_version' => $actor->version, 'market_key' => $job->market_key, 'session_hash' => $job->session_hash,
                    ])->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->lockForUpdate()->first() !== null);
                    $actor = $actor->forLink($job->market_key);
                } else {
                    Guard::check($here->region === 'INTL');
                }
                Guard::check(hash_equals($job->scope_digest, $actor->fingerprint()));
                $filters = json_decode($job->criteria, true, 8, JSON_THROW_ON_ERROR);
                Guard::check($filters['market'] === $job->market_key && $filters['target_region'] === $here->region);
                $rows = AdminAudit::query($actor, $filters)->where('id', '<=', $job->high_water)
                    ->orderBy('id')->limit(AdminExports::LIMIT + 1)->get();
                Guard::check($rows->count() <= AdminExports::LIMIT);
                $csv = self::csv($rows);
                $cipher = Crypt::encryptString(AdminExports::binding($job).$csv);
                Deployment::require(Storage::disk('exports')->put(AdminExports::path($job), $cipher));
                Guard::check($job->expires_at > now('UTC')->format('Y-m-d H:i:s.u'));
            } catch (Guard $error) {
                $entry->update(['status' => 'revoked', 'finished_at' => now('UTC'), 'expires_at' => now('UTC')]);
                self::audit($job, 'revoked', $error->reason);

                return 'revoked';
            }
            $entry->update(['status' => 'ready', 'row_count' => $rows->count(), 'file_hash' => hash('sha256', $cipher),
                'finished_at' => now('UTC')]);
            self::audit($job, 'ready', null, $rows->count());

            return 'ready';
        }, 3);
    }

    private static function audit(object $job, string $result, ?string $reason, int $count = 0): void
    {
        AdminAudit::append($job->subject, $job->market_key, AdminExports::ACTION, 'export', $job->ref, $result, $reason,
            (string) Str::uuid(), ['auth_version' => (int) $job->grant_version, 'count' => $count]);
    }

    private static function csv(iterable $rows): string
    {
        $columns = ['ref', 'region', 'market', 'action', 'target', 'result', 'reason', 'version', 'occurred_at', 'request_id'];
        $stream = fopen('php://memory', 'w+b');
        try {
            Deployment::require(fputcsv($stream, $columns, ',', '"', '') !== false);
            foreach ($rows as $row) {
                $view = AdminAudit::project($row);
                $line = [];
                foreach ($columns as $name) {
                    $text = (string) $view[$name];
                    // 导出协议只包含枚举、时间、编号和数值，不保留公式前缀或控制字符。
                    Guard::check($text === '' || (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9:._+-]{0,159}$/D', $text));
                    $line[] = $text;
                }
                Deployment::require(fputcsv($stream, $line, ',', '"', '') !== false);
            }
            rewind($stream);

            return stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }
}
