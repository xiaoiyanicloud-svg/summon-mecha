<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Migration;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class WriterFence
{
    /** 已注册的移交分区必须在本区事务内持锁至受理、跟进或差量登记完成。 */
    public static function enter(object $market, string $kind, ?Request $gateway = null, bool $imported = false): ?object
    {
        $epoch = $gateway?->headers->get('X-PC-Writer-Epoch');
        $key = $gateway?->headers->get('X-PC-Writer-Grant');
        $partition = null;
        Guard::check(DB::transactionLevel() > 0, 503, 'WRITER_UNAVAILABLE');
        if (RegionalModules::installed('pc.migration')) {
            $partition = DB::table('legacy_source_partitions')->where(['source' => LegacyLead::SOURCE,
                'partition_key' => $market->code.'.'.$kind])->lockForUpdate()->first();
        }
        if (! $partition || ($partition->writer === 'website' && $partition->writer_epoch === 1)) {
            Guard::check(! $imported && $epoch === null && $key === null, 409, 'LEGACY_READ_ONLY');

            return null;
        }
        Guard::check($partition->market_id === $market->id && $partition->writer === 'regional'
            && RegionalModules::installed('pc.writer'), 409, 'WRITER_PAUSED');
        $current = DB::table('legacy_writer_transfers')->where(['partition_id' => $partition->id,
            'writer_epoch' => $partition->writer_epoch, 'writer' => 'regional'])->sharedLock()->first();
        Guard::check($current && $current->batch_ref === $partition->batch_ref && LegacyLead::hash($current->gateway_digest),
            409, 'LEGACY_READ_ONLY');
        if ($gateway) {
            Guard::check($epoch === (string) $partition->writer_epoch && LegacyLead::hash($key)
                && hash_equals($current->gateway_digest, hash('sha256', $key)), 403, 'STALE_WRITER');
        }

        return $partition;
    }

    public static function delta(int $partitionId): array
    {
        $last = DB::table('legacy_writer_changes')->where('partition_id', $partitionId)->orderByDesc('seq')->lockForUpdate()->first();

        return ['delta_count' => $last?->seq ?? 0, 'delta_digest' => $last?->digest ?? hash('sha256', '')];
    }

    public static function changed(?object $partition, string $ref, string $action): void
    {
        if (! $partition) {
            return;
        }
        $last = self::delta($partition->id);
        $row = DB::table('pc_inquiries')->where(['market_id' => $partition->market_id, 'ref' => $ref])->lockForUpdate()->first();
        Guard::check($row && ! $row->deleted_at && DB::transactionLevel() > 0, 409, 'TARGET_CHANGED');
        $entry = ['partition_id' => $partition->id, 'writer_epoch' => $partition->writer_epoch,
            'seq' => $last['delta_count'] + 1, 'inquiry_ref' => $ref, 'action' => $action, 'created_at' => PartnerRules::now()];
        $followup = $action === 'follow' ? (array) DB::table('inquiry_followups')->where('inquiry_id', $row->id)
            ->orderByDesc('seq')->first() : [];
        DB::table('legacy_writer_changes')->insert($entry + [
            'digest' => Shape::digest([$last['delta_digest'], $entry, (array) $row, $followup]),
        ]);
    }
}
