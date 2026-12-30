<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class MasterPublication
{
    public const STREAM = 'catalog.v1';
    public const REASONS = ['license', 'safety', 'correction', 'compliance'];

    public static function issue(AdminAccess $actor, Request $request, string $uuid, string $action, array $input): array
    {
        $market = MasterDirectory::authorize($actor, $request, $action);
        $here = $actor->installation;
        Guard::check($here->catalogAction($action), 503, 'FEATURE_DISABLED');
        Guard::check(AdminAccess::registered('masters.index', 'catalog.master.read')
            && AdminAccess::registered('masters.show', 'catalog.master.read'));
        $publish = $action === 'publish';
        MasterPayload::fields($input, $publish ? ['version', 'draft_ref', 'digest', 'approved_scope', 'release_note']
            : ['version', 'reason', 'scope']);
        MasterPayload::valid(is_int($input['version']) && $input['version'] > 0);
        $scope = MasterPayload::scope($input[$publish ? 'approved_scope' : 'scope']);
        if ($publish) {
            MasterPayload::valid(MasterPayload::uuid($input['draft_ref']) && is_string($input['digest'])
                && preg_match('/^[a-f0-9]{64}$/D', $input['digest']) && is_string($input['release_note'])
                && trim($input['release_note']) !== '' && mb_strlen($input['release_note']) <= 400
                && ! preg_match('/[\p{C}<>]/u', $input['release_note']));
        } else {
            MasterPayload::valid(in_array($input['reason'], self::REASONS, true));
        }
        $op = 'catalog.master.'.$action;

        return RegionalCommand::once($request, [$here->region, $market, $actor->subject], $op, [$uuid, $input],
            static function () use ($actor, $request, $market, $uuid, $action, $publish, $input, $scope, $op) {
                $lookup = DB::table('master_records')->where(['market_key' => $market, 'master_uuid' => $uuid]);
                $record = (clone $lookup)->lockForUpdate()->first();
                Guard::check($record && $record->master_uuid === $uuid, 404, 'NOT_FOUND');
                Guard::check($record->row_version === $input['version'], 409, 'VERSION_CONFLICT');
                $version = $record->current_version + 1;
                Guard::check($version <= 4294967295, 409, 'STATE_CONFLICT');
                $now = now('UTC');
                $stamp = $now->format('Y-m-d H:i:s.u');
                $pending = DB::table('master_drafts')->where(['record_id' => $record->id, 'status' => 'pending']);
                $draft = (clone $pending)->lockForUpdate()->first();
                $current = $record->status === 'published' ? self::active($record) : null;

                if ($publish) {
                    Guard::check($draft && $draft->ref === $input['draft_ref'] && $record->current_version === $draft->base_version
                        && hash_equals($draft->digest, $input['digest']), 409, 'VERSION_CONFLICT');
                    Guard::check($draft->author_ref !== $actor->subject);
                    $payload = MasterDirectory::checked($draft, $record);
                    MasterPayload::valid(! MasterPayload::missing($payload)
                        && $payload['valid_until'] > $now->format('Y-m-d\TH:i:s\Z'));
                    foreach ($scope as $region => $uses) {
                        Guard::check(! array_diff($uses, $payload['scope'][$region] ?? [])
                            && ! array_diff($uses, $actor->installation->catalogCap($region)));
                    }
                    // 不允许新版悄悄移除前版目标。减权要先撤回，防止未接到新版的区域继续使用旧版。
                    foreach ($current['scope'] ?? [] as $region => $uses) {
                        Guard::check(! array_diff($uses, $scope[$region] ?? []), 409, 'STATE_CONFLICT');
                    }
                    $payload['scope'] = $scope;
                } else {
                    Guard::check($current && $current['scope'] === $scope, 409, 'STATE_CONFLICT');
                    $payload = ['schema' => 1, 'action' => 'withdraw', 'master_uuid' => $uuid, 'version' => $version,
                        'scope' => $scope, 'reason' => $input['reason']];
                }
                $event = (string) Str::uuid();
                $seq = self::next($event, $stamp);
                $digest = MasterPayload::digest($payload);
                $state = $publish ? 'published' : 'withdrawn';
                DB::table('master_releases')->insert([
                    'master_uuid' => $uuid, 'version' => $version, 'event_id' => $event, 'stream_seq' => $seq,
                    'schema_version' => 1, 'action' => $action, 'payload' => MasterPayload::encode($payload),
                    'digest' => $digest, 'approved_actor_ref' => (string) Str::uuid(), 'published_at' => $stamp,
                    'valid_until' => $publish ? str_replace('T', ' ', substr($payload['valid_until'], 0, -1)) : null,
                    'reason' => $input['reason'] ?? null, 'created_at' => $stamp,
                ]);
                // 真正复核主体与变更说明仅留本区。外发版本只有此次审批的匿名引用。
                DB::table('catalog_release_decisions')->insert([
                    'event_id' => $event, 'draft_ref' => $input['draft_ref'] ?? null, 'reviewer_ref' => $actor->subject,
                    'release_note' => $input['release_note'] ?? $input['reason'], 'created_at' => $stamp,
                ]);
                if ($draft) {
                    $pending->where('id', $draft->id)->update(['status' => $publish ? 'approved' : 'frozen',
                        'row_version' => $draft->row_version + 1, 'updated_at' => $stamp]);
                }
                $revision = $record->row_version + 1;
                $lookup->update(['status' => $state, 'current_version' => $version, 'row_version' => $revision, 'updated_at' => $stamp]);
                $type = ($record->kind === 'skill' ? 'skill.release.' : 'catalog.').$action;
                $meta = [
                    'event_id' => $event, 'origin_region' => $actor->installation->region, 'target' => array_keys($scope),
                    'aggregate_type' => 'catalog_master', 'aggregate_id' => (int) $record->id, 'aggregate_seq' => $version,
                    'master_uuid' => $uuid, 'stream_seq' => $seq, 'schema_version' => 1, 'event_type' => $type,
                    'occurred_at' => $now->format('Y-m-d\TH:i:s.u\Z'), 'digest' => $digest,
                ];
                DB::table('business_outbox')->insert([
                    'event_id' => $event, 'event_type' => $type, 'schema_version' => 1, 'aggregate_type' => 'catalog_master',
                    'aggregate_id' => $record->id, 'aggregate_seq' => $version, 'payload' => MasterPayload::encode($meta),
                    'available_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                AdminAudit::append($actor->subject, $market, $op, 'master', $uuid, $state, $input['reason'] ?? null,
                    $request->attributes->get('pc.request_id'), ['version' => $version], $event);

                return ['ref' => $uuid, 'master_uuid' => $uuid, 'status' => $state, 'version' => $revision,
                    'event_id' => $event, ($publish ? 'release_version' : 'withdrawn_version') => $version];
            });
    }

    private static function active(object $record): array
    {
        $row = DB::table('master_releases')->where(['master_uuid' => $record->master_uuid,
            'version' => $record->current_version, 'action' => 'publish'])->first();
        Guard::check($row !== null, 409, 'STATE_CONFLICT');
        $data = MasterPayload::normalize(json_decode($row->payload, true, 12, JSON_THROW_ON_ERROR));
        Guard::check($data['master_uuid'] === $record->master_uuid && $data['version'] === $record->current_version
            && $data['kind'] === $record->kind && hash_equals(MasterPayload::digest($data), $row->digest), 409, 'VERSION_CONFLICT');

        return $data;
    }

    private static function next(string $event, string $now): int
    {
        $key = ['stream' => self::STREAM, 'consumer' => 'publisher'];
        $rows = DB::table('catalog_sync_cursors');
        (clone $rows)->insertOrIgnore($key + ['created_at' => $now, 'updated_at' => $now]);
        $lock = $rows->where($key)->lockForUpdate()->sole();
        $seq = $lock->contiguous_seq + 1;
        $rows->where('id', $lock->id)->update(['contiguous_seq' => $seq, 'last_event_id' => $event,
            'last_ok_at' => $now, 'updated_at' => $now, 'row_version' => $lock->row_version + 1]);

        return $seq;
    }
}
