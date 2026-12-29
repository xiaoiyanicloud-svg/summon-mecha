<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 专用池的本区审计导出。编号不是下载凭据，任何阶段都不接受文件路径。 */
final class AdminExports
{
    public const LIMIT = 5000;

    public const TABLE = 'admin_audit_exports';

    public const ACTION = 'regional.audit.export';

    private static function authorize(AdminAccess $actor, Request $request): string
    {
        $market = $request->headers->get('X-Admin-Market', '');
        Guard::check(app()->bound(AdminHttp::class) && $actor->mayExport($market)
            && hash_equals($actor->fingerprint(), (string) $request->headers->get('X-Admin-Scope')));

        return $market;
    }

    public static function enqueue(AdminAccess $actor, Request $request, array $input): array
    {
        $market = self::authorize($actor, $request);
        Guard::check(! array_diff(array_keys($input), ['from', 'to', 'request_id', 'q', 'action']), 422, 'VALIDATION_FAILED');
        $region = $actor->installation->region;
        $filters = $input + ['market' => $market, 'target_region' => $region];
        ksort($filters);
        $query = AdminAudit::query($actor, $filters);
        $hash = AdminTickets::sessionHash($request);
        $receipt = RegionalCommand::once($request, [$actor->subject, $hash, $region], self::ACTION,
            [$filters, $actor->fingerprint()], static function () use ($actor, $request, $region, $market, $hash, $filters, $query) {
                $now = now('UTC');
                Guard::check(DB::table(self::TABLE)->where('subject', $actor->subject)->where('status', 'queued')
                    ->where('expires_at', '>', $now)->count() < 5, 429, 'RATE_LIMITED');
                $rows = $query->orderBy('id')->limit(self::LIMIT + 1)->pluck('id');
                Guard::check($rows->count() <= self::LIMIT, 422, 'VALIDATION_FAILED');
                $ref = (string) Str::uuid();
                DB::table(self::TABLE)->insert([
                    'ref' => $ref, 'subject' => $actor->subject, 'region' => $region, 'market_key' => $market,
                    'session_hash' => $hash, 'link_ref' => $request->session()->get('regional.link'),
                    'scope_digest' => $actor->fingerprint(), 'grant_version' => $actor->version,
                    'criteria' => json_encode($filters, JSON_THROW_ON_ERROR), 'high_water' => (int) $rows->last(),
                    'status' => 'queued', 'created_at' => $now->format('Y-m-d H:i:s.u'),
                    'expires_at' => $now->copy()->addMinutes(min(10, (int) config('session.lifetime'))),
                ]);
                AdminAudit::append($actor->subject, $market, self::ACTION, 'export', $ref, 'queued', null,
                    $request->attributes->get('pc.request_id'), ['auth_version' => $actor->version]);

                return ['ref' => $ref];
            });
        $job = self::find($actor, $request, $market, $receipt['ref']);

        return $receipt + ['status' => $job->status, 'expires_at' => str_replace(' ', 'T', $job->expires_at).'Z'];
    }

    private static function find(AdminAccess $actor, Request $request, string $market, string $ref): object
    {
        $job = DB::table(self::TABLE)->where([
            'ref' => $ref, 'region' => $actor->installation->region, 'market_key' => $market,
            'subject' => $actor->subject, 'session_hash' => AdminTickets::sessionHash($request),
            'scope_digest' => $actor->fingerprint(), 'grant_version' => $actor->version,
            'link_ref' => $request->session()->get('regional.link'),
        ])->whereNull('purged_at')->where('expires_at', '>', now('UTC')->format('Y-m-d H:i:s.u'))
            ->whereIn('status', ['queued', 'ready'])->lockForUpdate()->first();
        Guard::check($job !== null);

        return $job;
    }

    public static function read(AdminAccess $actor, Request $request, string $ref, bool $file): array
    {
        Guard::check(! $request->query->count(), 400, 'INVALID_REQUEST');

        return DB::transaction(static function () use ($actor, $request, $ref, $file) {
            $actor = $actor->locked();
            $market = self::authorize($actor, $request);
            $job = self::find($actor, $request, $market, $ref);
            if (! $file) {
                return ['ref' => $ref, 'status' => $job->status, 'rows' => $job->row_count,
                    'expires_at' => str_replace(' ', 'T', $job->expires_at).'Z'];
            }
            Guard::check($job->status === 'ready', 409, 'STATE_CONFLICT');
            $cipher = Storage::disk('exports')->get(self::path($job));
            Guard::check(is_string($cipher) && hash_equals($job->file_hash, hash('sha256', $cipher)));
            $plain = Crypt::decryptString($cipher);
            $binding = self::binding($job);
            Guard::check(str_starts_with($plain, $binding));
            AdminAudit::append($actor->subject, $market, self::ACTION, 'export', $ref, 'downloaded', null,
                $request->attributes->get('pc.request_id'), ['count' => (int) $job->row_count, 'auth_version' => $actor->version]);

            return ['csv' => substr($plain, strlen($binding))];
        }, 3);
    }

    public static function binding(object $job): string
    {
        return hash('sha256', json_encode([$job->region, $job->market_key, $job->subject, $job->ref,
            $job->session_hash, $job->scope_digest, $job->criteria, $job->high_water], JSON_THROW_ON_ERROR))."\n";
    }

    public static function path(object $job): string
    {
        Guard::check(Str::isUuid($job->ref));

        return 'audit/'.$job->ref.'.enc';
    }

    public static function endSession(string $hash): void
    {
        DB::table(self::TABLE)->where('session_hash', $hash)->whereIn('status', ['queued', 'ready'])
            ->update(['status' => 'revoked', 'finished_at' => now('UTC'), 'expires_at' => now('UTC')]);
    }
}
