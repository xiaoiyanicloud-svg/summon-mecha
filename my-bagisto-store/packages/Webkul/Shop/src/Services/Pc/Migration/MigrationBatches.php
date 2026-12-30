<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Migration;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class MigrationBatches
{
    public static function environment(): RegionRuntime
    {
        $runtime = app(RegionRuntime::class);
        $pin = app(Deployment::class);
        Guard::check(PHP_SAPI === 'cli' && $runtime->role === 'worker' && $pin->value('environment') === 'testing'
            && $pin->value('database') === 'summon_mecha_step10_test'
            && DB::selectOne('SELECT DATABASE() AS dbname')->dbname === 'summon_mecha_step10_test'
            && RegionalModules::installed('pc.migration'), 403, 'MIGRATION_UNAVAILABLE');

        return $runtime;
    }

    private static function validate(array $b, array $pin, string $digest, RegionRuntime $runtime): void
    {
        Shape::fields($b, ['schema', 'synthetic', 'source', 'region', 'market', 'kind', 'batch_ref', 'approval_ref',
            'start_mark', 'end_mark', 'writer_epoch', 'source_manifest', 'source_count', 'quarantined_count',
            'tombstones', 'unclassified_deletes', 'malformed', 'folded', 'elsewhere', 'reasons', 'records']);
        Shape::fields($pin, ['region', 'market', 'kind', 'approval_ref', 'batch_ref', 'writer_epoch', 'mode', 'expires_at', 'manifest_digest']);
        foreach (['region', 'market', 'kind', 'approval_ref', 'batch_ref', 'writer_epoch'] as $key) {
            Guard::check($pin[$key] === $b[$key], 403, 'APPROVAL_MISMATCH');
        }
        Guard::check(is_string($pin['manifest_digest']) && hash_equals($digest, $pin['manifest_digest'])
            && in_array($pin['mode'], ['preview', 'apply'], true) && PartnerRules::date($pin['expires_at']) > PartnerRules::now()
            && $runtime->region === $b['region'] && is_string($b['market']) && isset(app(Deployment::class)->markets()[$b['market']]),
            403, 'APPROVAL_MISMATCH');
        Shape::valid($b['synthetic'] === true && $b['schema'] === 1 && $b['source'] === LegacyLead::SOURCE
            && LegacyLead::hash($b['source_manifest']) && Shape::uuid($b['approval_ref']) && Shape::uuid($b['batch_ref'])
            && in_array($b['kind'], ['client', 'partner', 'project'], true)
            && is_int($b['writer_epoch']) && $b['writer_epoch'] > 0 && is_array($b['reasons'])
            && is_array($b['records']) && array_is_list($b['records']) && count($b['records']) <= 5000);
        foreach (['start_mark', 'end_mark'] as $key) {
            Shape::valid(is_string($b[$key]) && preg_match('/^(?:0|[1-9][0-9]{0,15})$/D', $b[$key]));
        }
        Shape::valid((int) $b['end_mark'] > (int) $b['start_mark']);
        foreach (['source_count', 'quarantined_count', 'tombstones', 'unclassified_deletes', 'malformed', 'folded', 'elsewhere'] as $key) {
            Shape::valid(is_int($b[$key]) && $b[$key] >= 0 && $b[$key] <= 33554432);
        }
        foreach ($b['reasons'] as $reason => $n) {
            Shape::valid(in_array($reason, ['UNCONFIRMED', 'AMBIGUOUS', 'IDENTITY_MISMATCH', 'INVALID_CONTENT'], true)
                && is_int($n) && $n > 0 && $n <= 33554432);
        }
        Shape::valid(array_sum($b['reasons']) === $b['quarantined_count'] + $b['unclassified_deletes']);
    }

    public static function summary(object $row): array
    {
        return ['ref' => $row->ref, 'partition' => $row->partition_key, 'source_watermark' => $row->end_mark,
            'writer_epoch' => $row->writer_epoch, 'state' => $row->state, 'checked_at' => $row->checked_at]
            + json_decode($row->totals, true, 8, JSON_THROW_ON_ERROR);
    }

    public static function read(Request $request, AdminAccess $actor, object $market, array $input, ?string $ref): array
    {
        $q = DB::table('migration_batches')->where('market_id', $market->id);
        if ($ref !== null) {
            Shape::valid(! $input);
            $row = $q->where('ref', $ref)->sharedLock()->first();
            Guard::check($row !== null, 404, 'NOT_FOUND');

            $extra = [];
            if (RegionalModules::installed('pc.writer')) {
                $partition = DB::table('legacy_source_partitions')->where(['source' => $row->source, 'market_id' => $market->id,
                    'partition_key' => $row->partition_key])->sharedLock()->first();
                Guard::check($partition !== null, 409, 'SOURCE_MISSING');
                $extra = ['active_writer' => $partition->writer, 'current_epoch' => $partition->writer_epoch,
                    'current_batch' => $partition->batch_ref] + WriterFence::delta($partition->id);
            }

            return self::summary($row) + $extra + ['manifest_digest' => $row->manifest_digest, 'start_mark' => $row->start_mark];
        }
        Shape::valid(! array_diff(array_keys($input), ['cursor', 'limit']));

        return CustomerRecords::page($request, $q, 'migration.'.$actor->fingerprint(), $input,
            self::summary(...), $actor->installation->region);
    }

    public static function run(): array
    {
        $runtime = self::environment();
        $raw = stream_get_contents(STDIN, 16777217);
        Shape::valid(is_string($raw) && strlen($raw) <= 16777216 && feof(STDIN));
        $digest = hash('sha256', $raw);
        $pin = json_decode((string) getenv('PC_MIGRATION_APPROVAL', true), true, 6, JSON_THROW_ON_ERROR);
        $b = json_decode($raw, true, 10, JSON_THROW_ON_ERROR);
        self::validate($b, $pin, $digest, $runtime);
        $preview = $pin['mode'] === 'preview';

        return DB::transaction(static function () use ($runtime, $b, $digest, $pin, $preview) {
            $market = PartnerRules::market($runtime, $b['market']);
            $partition = $b['market'].'.'.$b['kind'];
            $key = ['source' => LegacyLead::SOURCE, 'partition_key' => $partition];
            $initial = $key + ['market_id' => $market->id, 'writer_epoch' => 1, 'writer' => 'website',
                'watermark' => '0', 'updated_at' => PartnerRules::now()];
            if (! $preview) {
                DB::table('legacy_source_partitions')->insertOrIgnore($initial);
            }
            $fence = DB::table('legacy_source_partitions')->where($key)->lockForUpdate()->first() ?? (object) $initial;
            Guard::check($fence->market_id === $market->id && ($preview || isset($fence->id)), 409, 'INVALID_PARTITION');
            $window = $key + ['start_mark' => $b['start_mark'], 'end_mark' => $b['end_mark']];
            $old = DB::table('migration_batches')->where($window)->orWhere('ref', $b['batch_ref'])->lockForUpdate()->first();
            if ($old) {
                Guard::check($old->market_id === $market->id && $old->ref === $b['batch_ref']
                    && hash_equals($old->manifest_digest, $digest), 409, 'BATCH_CONFLICT');

                return self::summary($old) + ['replayed' => true, 'preview' => $preview];
            }
            Guard::check(in_array($fence->writer, ['website', 'paused'], true)
                && $fence->writer_epoch === $b['writer_epoch'] && $fence->watermark === $b['start_mark'], 409, 'STALE_WRITER');

            $rows = $b['records'];
            $seen = [];
            foreach ($rows as $record) {
                Shape::valid(LegacyLead::hash($record['ref_hash'] ?? null));
                foreach ([$record['ref_hash'], $record['submission_hash'] ?? null] as $hash) {
                    if ($hash !== null) {
                        Guard::check(LegacyLead::hash($hash) && ! isset($seen[$hash]), 409, 'SOURCE_DUPLICATE');
                        $seen[$hash] = true;
                    }
                }
            }
            // 增量使用完整折叠结果，源端消失不能代替删除凭据。
            $existing = DB::table('legacy_import_map')->where($key + ['market_id' => $market->id, 'tombstone' => false])
                ->orderBy('id')->lockForUpdate()->pluck('source_ref_hash');
            foreach ($existing as $hash) {
                Guard::check(isset($seen[$hash]), 409, 'SOURCE_MISSING');
            }
            usort($rows, static fn ($a, $b) => strcmp($a['ref_hash'], $b['ref_hash']));
            $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0];
            $mismatches = $b['unclassified_deletes'] + $b['malformed'];
            foreach ($rows as $record) {
                $result = LegacyLead::apply($market, $b, $partition, $record, $preview || $mismatches > 0);
                $counts[$result]++;
            }
            $mapped = count($rows) - $counts['deleted'];
            Guard::check($counts['deleted'] === $b['tombstones'] && $b['source_count'] === $mapped + $b['quarantined_count'],
                409, 'TOTALS_CONFLICT');
            $totals = ['source_count' => $b['source_count'], 'mapped_count' => $mapped, 'quarantined_count' => $b['quarantined_count'],
                'tombstones' => $counts['deleted'], 'unclassified_deletes' => $b['unclassified_deletes'], 'malformed' => $b['malformed'],
                'mismatches' => $mismatches, 'changes' => $counts, 'reasons' => $b['reasons'], 'folded' => $b['folded'],
                'source_manifest' => $b['source_manifest'], 'approval_ref' => $b['approval_ref']];
            $now = PartnerRules::now();
            $batch = $window + ['market_id' => $market->id, 'ref' => $b['batch_ref'], 'totals' => Shape::encode($totals),
                'manifest_digest' => $digest, 'state' => $mismatches ? 'blocked' : ($preview ? 'preview' : 'reconciled'),
                'writer_epoch' => $fence->writer_epoch, 'checked_at' => null, 'created_at' => $now];
            if (! $preview) {
                Guard::check(! $mismatches && PartnerRules::date($pin['expires_at']) > $now, 409, 'RECONCILIATION_REQUIRED');
                DB::table('migration_batches')->insert($batch);
                Guard::check(DB::table('legacy_source_partitions')->where('id', $fence->id)->where('watermark', $b['start_mark'])
                    ->update(['watermark' => $b['end_mark'], 'batch_ref' => $b['batch_ref'], 'updated_at' => $now]) === 1,
                    409, 'STALE_WRITER');
            }

            return self::summary((object) $batch) + ['preview' => $preview, 'replayed' => false];
        }, 3);
    }
}
