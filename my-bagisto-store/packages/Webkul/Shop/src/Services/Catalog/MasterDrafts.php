<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\User\Models\Admin;

/** 受控 CLI 只录入技术提案或冻结待审版，审批与对外投递分别授权。 */
final class MasterDrafts
{
    public const SOURCES = ['registry', 'proposal', 'archive'];

    public static function apply(Deployment $pin, string $json): array
    {
        Guard::check(strlen($json) <= 16384
            && hash_equals((string) getenv('PC_CATALOG_INPUT_SHA256', true), hash('sha256', $json)));
        $install = AdminInstallation::forIntake($pin);
        $input = json_decode($json, true, 10, JSON_THROW_ON_ERROR);
        $mode = $input['mode'] ?? null;
        $market = $install->markets[$install->region][0];
        Guard::check(in_array($mode, ['stage', 'freeze'], true)
            && getenv($mode === 'stage' ? 'PC_CATALOG_INTAKE' : 'PC_CATALOG_FREEZE', true) === 'true'
            && ($input['region'] ?? '') === $install->region && ($input['market'] ?? '') === $market
            && MasterPayload::uuid($input['subject'] ?? null) && MasterPayload::uuid($input['draft_ref'] ?? null));
        $common = ['mode', 'region', 'market', 'subject', 'draft_ref', 'version'];
        MasterPayload::fields($input, $mode === 'freeze' ? $common : [...$common, 'kind', 'source_key', 'data']);
        MasterPayload::valid(is_int($input['version']) && $input['version'] >= 0 && $input['version'] < PHP_INT_MAX);

        return DB::transaction(static function () use ($input, $install, $mode, $market) {
            $link = DB::table('admin_identity_links')->where('subject', $input['subject'])->lockForUpdate()->first();
            $user = $link ? Admin::query()->whereKey($link->admin_id)->lockForUpdate()->first() : null;
            if ($user) {
                $user->setRelation('role', $user->role()->lockForUpdate()->first());
            }
            $actor = $user ? AdminAccess::resolve($install, $user) : null;
            Guard::check($actor && $actor->subject === $input['subject']
                && $actor->allows($install->region, $market, 'catalog.master.'.$mode));

            return $mode === 'stage' ? self::stage($actor, $market, $input) : self::freeze($actor, $market, $input);
        }, 3);
    }

    private static function stage(AdminAccess $actor, string $market, array $input): array
    {
        $kind = $input['kind'];
        $key = $input['source_key'];
        MasterPayload::valid(is_string($key) && in_array($kind, MasterPayload::KINDS, true));
        $source = explode(':', $key, 2);
        MasterPayload::valid(in_array($source[0], self::SOURCES, true) && MasterPayload::uuid($source[1] ?? null));
        MasterPayload::fields($input['data'], ['technical', 'titles', 'scope', 'valid_until']);
        $lookup = DB::table('master_records')->where(['kind' => $kind, 'source_key' => $key]);
        $record = (clone $lookup)->lockForUpdate()->first();
        Guard::check(! $record || $record->market_key === $market);
        $uuid = $record->master_uuid ?? (string) Str::uuid();
        $ref = $input['draft_ref'];
        $old = DB::table('master_drafts')->where('ref', $ref)->lockForUpdate()->first();
        $payload = MasterPayload::normalize($input['data'] + [
            'master_uuid' => $uuid, 'kind' => $kind, 'version' => 1 + (int) ($old->base_version ?? $record->current_version ?? 0), 'schema' => 1,
        ]);
        $digest = MasterPayload::digest($payload);
        if ($old) {
            Guard::check($record && $old->record_id === $record->id && $old->author_ref === $actor->subject
                && $old->input_version === $input['version'] && hash_equals($old->digest, $digest), 409, 'IDEMPOTENCY_CONFLICT');

            return self::result($record, $old, true);
        }
        $now = now('UTC');
        $stamp = $now->format('Y-m-d H:i:s.u');
        MasterPayload::valid($payload['valid_until'] > $now->format('Y-m-d\TH:i:s\Z'));
        Guard::check($input['version'] === (int) ($record->row_version ?? 0), 409, 'VERSION_CONFLICT');
        // 业务版本只在获准发布和撤回时增长。冻结和替换提案只改变本地行版本。
        if (! $record) {
            DB::table('master_records')->insert([
                'master_uuid' => $uuid, 'kind' => $kind, 'source_key' => $key, 'market_key' => $market,
                'status' => 'pending', 'owner_id' => $actor->adminId, 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
        } else {
            Guard::check(! DB::table('master_drafts')->where(['record_id' => $record->id, 'status' => 'pending'])
                ->lockForUpdate()->first(), 409, 'STATE_CONFLICT');
            $lookup->update(['row_version' => $record->row_version + 1, 'updated_at' => $stamp,
                'status' => $record->current_version ? $record->status : 'pending']);
        }
        $saved = $lookup->sole();
        DB::table('master_drafts')->insert([
            'ref' => $ref, 'record_id' => $saved->id, 'author_ref' => $actor->subject,
            'base_version' => $saved->current_version, 'input_version' => $input['version'],
            'payload' => MasterPayload::encode($payload),
            'digest' => $digest, 'status' => 'pending', 'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        AdminAudit::append($actor->subject, $market, 'catalog.master.stage', 'master', $uuid, 'pending', null,
            $ref, ['version' => (int) $saved->row_version]);

        return self::result($saved, DB::table('master_drafts')->where('ref', $ref)->sole(), false);
    }

    private static function freeze(AdminAccess $actor, string $market, array $input): array
    {
        $ref = $input['draft_ref'];
        $drafts = DB::table('master_drafts')->where('ref', $ref);
        $records = DB::table('master_records')->where('market_key', $market)
            ->where('id', (clone $drafts)->value('record_id'));
        $record = (clone $records)->lockForUpdate()->first();
        Guard::check($record !== null, 404, 'NOT_FOUND');
        $draft = (clone $drafts)->lockForUpdate()->sole();
        if ($draft->status === 'frozen') {
            return self::result($record, $draft, true);
        }
        Guard::check($record->row_version === $input['version'] && $draft->status === 'pending', 409, 'VERSION_CONFLICT');
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $drafts->update(['status' => 'frozen', 'updated_at' => $now, 'row_version' => $draft->row_version + 1]);
        $records->update(['row_version' => $record->row_version + 1, 'updated_at' => $now,
            'status' => $record->current_version ? $record->status : 'frozen']);
        AdminAudit::append($actor->subject, $market, 'catalog.master.freeze', 'master', $record->master_uuid,
            'frozen', null, (string) Str::uuid(), ['version' => $record->row_version + 1]);

        return self::result($records->sole(), $drafts->sole(), false);
    }

    private static function result(object $record, object $draft, bool $replayed): array
    {
        return ['master_uuid' => $record->master_uuid, 'version' => $record->row_version,
            'draft_ref' => $draft->ref, 'digest' => $draft->digest, 'status' => $draft->status, 'replayed' => $replayed];
    }
}
