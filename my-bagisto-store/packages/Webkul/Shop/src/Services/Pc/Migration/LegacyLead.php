<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Migration;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class LegacyLead
{
    public const SOURCE = 'website.contact';

    private static function instant(mixed $value, bool $optional = true): ?string
    {
        if ($value === null && $optional) {
            return null;
        }
        $at = is_string($value) && strlen($value) === 24 ?
            DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $value, new DateTimeZone('UTC')) : false;
        Shape::valid($at && $at->format('Y-m-d\TH:i:s.v\Z') === $value && $at->format('Y') >= 1970);
        return $at->format('Y-m-d H:i:s.u');
    }

    private static function values(object $market, string $kind, array $d, ?string $submission, string $key): array
    {
        $project = $kind === 'project';
        Shape::fields($d, ['contact', 'message', 'status', 'stage', 'note', 'reason', 'history', 'locale', 'source',
            'received_at', 'first_followed_at', 'first_quoted_at', 'last_merged_at', 'dup_count', 'consent_rev',
            'area_ref', 'flow', 'spam', 'project', 'project_fingerprint', 'partner_role']);
        Shape::valid(in_array($d['locale'], Shape::LOCALES, true) && is_bool($d['spam'])
            && in_array($d['status'], ['new', 'contacted', 'won', 'closed'], true)
            && is_int($d['dup_count']) && $d['dup_count'] >= 0 && $d['dup_count'] < 4294967296
            && ($d['flow'] === null || in_array($d['flow'], MarketDirectory::FLOWS, true))
            && is_array($d['history']) && array_is_list($d['history']) && count($d['history']) <= 2000
            && ($project ? ($submission !== null && is_array($d['project']) && self::hash($d['project_fingerprint'])
                && in_array($d['stage'], ['needs_info', 'pending_vendor', 'quotable', 'quoted', 'won', 'lost'], true))
                : $submission === null && $d['stage'] === null && $d['project'] === null && $d['project_fingerprint'] === null));
        $contact = InquiryDesk::contact($d['contact']);
        $area = null;
        if ($d['area_ref'] !== null) {
            Shape::valid(Shape::uuid($d['area_ref']));
            $area = DB::table('service_areas')->where(['market_id' => $market->id, 'ref' => $d['area_ref']])->value('id');
            Guard::check($area !== null, 409, 'SOURCE_AREA_UNKNOWN');
        }
        $facts = ['message' => InquiryDesk::plain($d['message'], 4000, true), 'legacy_project' => $d['project'],
            'legacy_note' => InquiryDesk::plain($d['note'], 10000, true), 'legacy_close_reason' => $d['reason'],
            'partner_role' => $d['partner_role']];
        $dates = ['received_at' => self::instant($d['received_at'], false)];
        foreach (['first_followed_at', 'first_quoted_at', 'last_merged_at'] as $name) {
            $dates[$name] = self::instant($d[$name]);
            Shape::valid(! $dates[$name] || $dates[$name] >= $dates['received_at']);
        }
        // 旧资料不推断客户账号，不签发访客凭证，不从历史项目自动生成新需求。
        $fingerprint = $d['project_fingerprint'] ?? PcIdentity::fingerprint(Shape::encode([
            self::SOURCE, $key, $contact['email'], $kind, $d['source'], $d['locale'], $d['message'], $d['spam']]));
        return $dates + ['market_id' => $market->id, 'area_id' => $area, 'kind' => $kind, 'flow' => $d['flow'],
            'origin_key' => self::SOURCE, 'source' => InquiryDesk::plain($d['source'], 120), 'locale' => $d['locale'],
            'spam' => $d['spam'], 'dup_count' => $d['dup_count'], 'submission_id' => $submission, 'fingerprint' => $fingerprint,
            'contact' => Crypt::encryptString(Shape::encode($contact)), 'facts' => Crypt::encryptString(Shape::encode($facts)),
            'consent_rev' => InquiryDesk::plain($d['consent_rev'], 80), 'stage' => $d['stage'], 'status' => $d['status']];
    }

    private static function history(?object $row, array $entries, string $received): array
    {
        $existing = $row ? DB::table('legacy_followup_entries')->where('inquiry_id', $row->id)
            ->orderBy('seq')->lockForUpdate()->get()->all() : [];
        Guard::check(count($existing) <= count($entries), 409, 'SOURCE_HISTORY_CONFLICT');
        $result = [];
        $last = $received;
        $chain = [];
        foreach ($entries as $index => $e) {
            Shape::fields($e, ['type', 'at', 'from', 'to', 'reason']);
            $at = self::instant($e['at'], false);
            $allowed = $e['type'] === 'status' ? ['new', 'contacted', 'won', 'closed']
                : ['', 'needs_info', 'pending_vendor', 'quotable', 'quoted', 'won', 'lost'];
            Shape::valid(in_array($e['type'], ['stage', 'status'], true) && $at >= $last && in_array($e['from'], $allowed, true)
                && in_array($e['to'], $allowed, true) && ($chain[$e['type']] ?? $e['from']) === $e['from']
                && in_array($e['reason'], [null, 'budget', 'timing', 'coverage', 'scope', 'no_response', 'alternative', 'other'], true));
            $chain[$e['type']] = $e['to'];
            $last = $at;
            $digest = Shape::digest($e);
            if (isset($existing[$index])) {
                Guard::check($existing[$index]->seq === $index + 1 && $existing[$index]->digest === $digest, 409, 'SOURCE_HISTORY_CONFLICT');
            } else {
                $result[] = ['seq' => $index + 1, 'kind' => $e['type'], 'prior' => $e['from'], 'status' => $e['to'],
                    'reason' => $e['reason'], 'occurred_at' => $at, 'digest' => $digest];
            }
        }
        return $result;
    }

    public static function hash(mixed $s): bool
    {
        return is_string($s) && preg_match('/^[0-9a-f]{64}$/D', $s) === 1;
    }

    public static function apply(object $market, array $batch, string $partition, array $record, bool $preview): string
    {
        Shape::fields($record, ['ref_hash', 'submission_hash', 'source_rev', 'ownership_ref', 'deleted', 'digest', 'content']);
        $key = $record['ref_hash'];
        $submission = $record['submission_hash'];
        $deleted = $record['deleted'];
        Shape::valid(self::hash($key) && ($submission === null || self::hash($submission)) && is_bool($deleted)
            && is_string($record['source_rev']) && preg_match('/^[1-9][0-9]{0,17}$/D', $record['source_rev'])
            && Shape::uuid($record['ownership_ref']) && is_string($record['content']) && self::hash($record['digest'])
            && hash_equals($record['digest'], hash('sha256', $record['content']))
            && ($batch['kind'] === 'project') === ($submission !== null));
        $data = json_decode($record['content'], true, 18, JSON_THROW_ON_ERROR);
        Shape::valid($deleted ? $data === null : is_array($data));
        $ids = array_filter(['lead' => $key, 'submission' => $submission]);
        $prior = [];
        foreach ($ids as $type => $digest) {
            $lookup = ['source' => self::SOURCE, 'kind' => $type, 'source_ref_hash' => $digest];
            $old = DB::table('legacy_import_map')->where($lookup)->lockForUpdate()->first();
            Guard::check(! $old || ($old->market_id === $market->id && $old->partition_key === $partition
                && $old->writer === 'website' && (! $old->tombstone || $deleted)), 409, 'SOURCE_OWNERSHIP_CONFLICT');
            $prior[$type] = $old;
        }
        $old = $prior['lead'];
        if ($submission) {
            $alias = $prior['submission'];
            Guard::check((! $old && ! $alias) || ($old && $alias && $alias->target_ref === $old->target_ref
                && $old->source_digest === $alias->source_digest && $alias->tombstone === $old->tombstone),
                409, 'SUBMISSION_CONFLICT');
        }
        $sourceDigest = Shape::digest([$key, $submission, $record['ownership_ref'], $record['digest'], $deleted]);
        $ref = $old?->target_ref;
        $row = $ref ? DB::table('pc_inquiries')->where(['market_id' => $market->id, 'origin_key' => self::SOURCE,
            'ref' => $ref, 'kind' => $batch['kind'], 'submission_id' => $submission])->lockForUpdate()->first() : null;
        Guard::check(! $ref || ($row && ! $row->customer_id && ! $row->guest_proof_hash
            && ! DB::table('inquiry_followups')->where('inquiry_id', $row->id)->exists()
            && (bool) $row->deleted_at === (bool) $old->tombstone), 409, 'TARGET_CHANGED');
        $now = PartnerRules::now();
        if ($deleted) {
            if (! $preview && $row && ! $row->deleted_at) {
                DB::table('pc_inquiries')->where('id', $row->id)->update(['deleted_at' => $now, 'updated_at' => $now,
                    'version' => $row->version + 1, 'contact' => Crypt::encryptString('{}'), 'facts' => Crypt::encryptString('{}')]);
            }
        } else {
            $fields = self::values($market, $batch['kind'], $data, $submission, $key);
            $history = self::history($row, $data['history'], $fields['received_at']);
            if ($row) {
                foreach (['received_at', 'first_followed_at', 'first_quoted_at'] as $field) {
                    Guard::check($row->{$field} === null || $row->{$field} === $fields[$field], 409, 'SOURCE_TIME_CONFLICT');
                }
                Guard::check($row->fingerprint === $fields['fingerprint'] && $row->dup_count <= $fields['dup_count'],
                    409, 'SOURCE_FINGERPRINT_CONFLICT');
            }
            if (! $preview && $sourceDigest !== $old?->source_digest) {
                $ref ??= (string) Str::uuid();
                if ($row) {
                    $id = $row->id;
                    DB::table('pc_inquiries')->where('id', $id)->update($fields + ['updated_at' => $now, 'version' => $row->version + 1]);
                } else {
                    $id = DB::table('pc_inquiries')->insertGetId($fields + ['ref' => $ref, 'created_at' => $fields['received_at'], 'updated_at' => $now]);
                }
                foreach ($history as $event) {
                    DB::table('legacy_followup_entries')->insert($event + ['inquiry_id' => $id]);
                }
            }
        }
        if (! $preview) {
            foreach ($ids as $type => $digest) {
                DB::table('legacy_import_map')->updateOrInsert(['source' => self::SOURCE, 'kind' => $type, 'source_ref_hash' => $digest],
                    ['market_id' => $market->id, 'partition_key' => $partition, 'source_rev' => $record['source_rev'],
                        'target_ref' => $ref, 'batch_ref' => $batch['batch_ref'], 'source_digest' => $sourceDigest,
                        'tombstone' => $deleted, 'writer' => 'website', 'applied_at' => $now]);
            }
        }
        return $deleted ? 'deleted' : ($old?->source_digest === $sourceDigest ? 'unchanged' : ($row ? 'updated' : 'created'));
    }
}
