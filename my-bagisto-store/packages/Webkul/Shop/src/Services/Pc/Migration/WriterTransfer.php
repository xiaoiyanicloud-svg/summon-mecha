<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Migration;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class WriterTransfer
{
    private const EDGES = [
        'website' => ['paused'],
        'paused' => ['website', 'regional'],
        'regional' => ['held'],
        'held' => ['regional', 'website'],
    ];

    private static function validate(RegionRuntime $runtime, array $plan, string $digest): void
    {
        Shape::fields($plan, ['synthetic', 'ref', 'region', 'market', 'kind', 'writer', 'previous_epoch',
            'batch_ref', 'manifest_digest', 'watermark', 'source_digest', 'gateway_digest', 'delta_count', 'delta_digest',
            'approval_ref', 'operator_ref', 'reviewer_ref', 'evidence_ref', 'expires_at', 'mismatches',
            'all_processes_fenced', 'requests_drained', 'reverse_receipt']);
        $approved = getenv('PC_TRANSFER_APPROVAL_DIGEST', true);
        Guard::check(LegacyLead::hash($approved) && hash_equals($digest, $approved) && $plan['synthetic'] === true
            && $runtime->region === $plan['region'] && is_string($plan['market'])
            && isset(app(Deployment::class)->markets()[$plan['market']])
            && $plan['all_processes_fenced'] === true && $plan['requests_drained'] === true && $plan['mismatches'] === 0
            && $plan['operator_ref'] !== $plan['reviewer_ref'] && PartnerRules::date($plan['expires_at']) > PartnerRules::now(),
            403, 'APPROVAL_MISMATCH');
        foreach (['ref', 'approval_ref', 'operator_ref', 'reviewer_ref', 'evidence_ref', 'batch_ref'] as $field) {
            Shape::valid(Shape::uuid($plan[$field]));
        }
        Shape::valid(in_array($plan['kind'], ['client', 'partner', 'project'], true)
            && is_string($plan['writer']) && isset(self::EDGES[$plan['writer']]) && is_int($plan['previous_epoch'])
            && $plan['previous_epoch'] > 0 && is_int($plan['delta_count']) && $plan['delta_count'] >= 0
            && LegacyLead::hash($plan['delta_digest']) && LegacyLead::hash($plan['manifest_digest'])
            && LegacyLead::hash($plan['source_digest']) && is_string($plan['watermark'])
            && ($plan['writer'] === 'regional' ? LegacyLead::hash($plan['gateway_digest']) : $plan['gateway_digest'] === null)
            && ($plan['reverse_receipt'] === null || LegacyLead::hash($plan['reverse_receipt'])));
    }

    private static function receipt(object $row): array
    {
        return ['ref' => $row->ref, 'writer' => $row->writer, 'writer_epoch' => $row->writer_epoch, 'batch_ref' => $row->batch_ref,
            'approval_digest' => $row->approval_digest, 'source_digest' => $row->source_digest,
            'gateway_digest' => $row->gateway_digest,
            'delta_count' => $row->delta_count, 'delta_digest' => $row->delta_digest, 'applied_at' => $row->applied_at];
    }

    public static function run(): array
    {
        $runtime = MigrationBatches::environment();
        Guard::check(RegionalModules::installed('pc.writer'), 403, 'FEATURE_DISABLED');
        $raw = stream_get_contents(STDIN, 16385);
        Shape::valid(is_string($raw) && strlen($raw) <= 16384 && feof(STDIN));
        $plan = json_decode($raw, true, 6, JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $raw);
        self::validate($runtime, $plan, $digest);

        return DB::transaction(static function () use ($runtime, $plan, $digest) {
            $market = PartnerRules::market($runtime, $plan['market']);
            $key = ['source' => LegacyLead::SOURCE, 'market_id' => $market->id,
                'partition_key' => $market->code.'.'.$plan['kind']];
            $p = DB::table('legacy_source_partitions')->where($key)->lockForUpdate()->first();
            Guard::check($p !== null, 409, 'SOURCE_MISSING');
            $old = DB::table('legacy_writer_transfers')->where('ref', $plan['ref'])->orWhere('approval_ref', $plan['approval_ref'])
                ->lockForUpdate()->first();
            if ($old) {
                Guard::check($old->partition_id === $p->id && hash_equals($old->approval_digest, $digest), 409, 'APPROVAL_CONFLICT');

                return self::receipt($old) + ['replayed' => true];
            }
            $to = $plan['writer'];
            Guard::check($p->writer_epoch === $plan['previous_epoch'] && in_array($to, self::EDGES[$p->writer] ?? [], true)
                && $p->watermark === $plan['watermark'] && $p->batch_ref === $plan['batch_ref'], 409, 'STALE_WRITER');
            $batch = DB::table('migration_batches')->where($key + ['ref' => $p->batch_ref])->lockForUpdate()->first();
            Guard::check($batch && $batch->state === 'reconciled' && $batch->end_mark === $p->watermark
                && $batch->manifest_digest === $plan['manifest_digest'], 409, 'RECONCILIATION_REQUIRED');
            $report = MigrationBatches::summary($batch);
            Guard::check($report['mismatches'] === 0 && $report['source_count'] === $report['mapped_count'] + $report['quarantined_count'],
                409, 'RECONCILIATION_REQUIRED');
            $delta = WriterFence::delta($p->id);
            Guard::check($delta['delta_count'] === $plan['delta_count'] && $delta['delta_digest'] === $plan['delta_digest'],
                409, 'DELTA_CONFLICT');
            if ($p->writer === 'paused' && $to === 'regional') {
                // 暂停前的批次不能用来证明排空后的最后增量已追平。
                $pause = DB::table('legacy_writer_transfers')->where(['partition_id' => $p->id, 'writer_epoch' => $p->writer_epoch])->first();
                Guard::check($pause && $pause->writer === 'paused' && $pause->source_digest === $plan['source_digest']
                    && $batch->writer_epoch === $p->writer_epoch && $pause->batch_ref !== $batch->ref,
                    409, 'FINAL_SNAPSHOT_REQUIRED');
            }
            if ($p->writer === 'held' && $to === 'website') {
                Guard::check(LegacyLead::hash($plan['reverse_receipt'])
                    && $plan['reverse_receipt'] === Shape::digest([$p->partition_key, $p->writer_epoch, $p->watermark,
                        $delta['delta_count'], $delta['delta_digest'], $plan['evidence_ref']]), 409, 'REVERSE_RECEIPT_REQUIRED');
            } else {
                Shape::valid($plan['reverse_receipt'] === null);
            }
            $now = PartnerRules::now();
            Guard::check($now < PartnerRules::date($plan['expires_at']), 403, 'APPROVAL_EXPIRED');
            $version = $p->writer_epoch + 1;
            $row = $delta + ['partition_id' => $p->id, 'ref' => $plan['ref'], 'from_writer' => $p->writer,
                'writer' => $to, 'writer_epoch' => $version, 'batch_ref' => $p->batch_ref,
                'approval_ref' => $plan['approval_ref'], 'operator_ref' => $plan['operator_ref'],
                'reviewer_ref' => $plan['reviewer_ref'], 'evidence_ref' => $plan['evidence_ref'],
                'source_digest' => $plan['source_digest'], 'approval_digest' => $digest,
                'gateway_digest' => $plan['gateway_digest'], 'applied_at' => $now];
            DB::table('legacy_writer_transfers')->insert($row);
            Guard::check(DB::table('legacy_source_partitions')->where(['id' => $p->id, 'writer_epoch' => $p->writer_epoch])
                ->update(['writer' => $to, 'writer_epoch' => $version, 'updated_at' => $now]) === 1, 409, 'STALE_WRITER');
            DB::table('legacy_import_map')->where($key)->update(['writer' => $to === 'paused' ? 'website' : $to]);
            if ($to === 'regional') {
                DB::table('migration_batches')->where('id', $batch->id)->update(['checked_at' => $now]);
            }

            return self::receipt((object) $row) + ['replayed' => false];
        }, 3);
    }
}
