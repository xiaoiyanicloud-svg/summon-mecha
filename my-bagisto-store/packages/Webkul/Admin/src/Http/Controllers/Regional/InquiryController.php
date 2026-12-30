<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Migration\WriterFence;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\User\Models\Admin;

final class InquiryController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.followups';
    private const READ_MARKETS = 'PC_INQUIRY_ADMIN_MARKETS';
    private const WRITE_MARKETS = 'PC_INQUIRY_FOLLOW_MARKETS';
    private const READ_ACTION = 'inquiry.read';
    private const RESOURCE = 'inquiry';
    private const STAGES = ['needs_info', 'pending_vendor', 'quotable', 'quoted', 'won', 'lost'];
    private const REASONS = ['budget', 'timing', 'coverage', 'scope', 'no_response', 'alternative', 'other'];

    private static function rows(object $market)
    {
        return DB::table('pc_inquiries')->where(['market_id' => $market->id, 'spam' => false])->whereNull('deleted_at');
    }

    private static function owner(AdminAccess $actor, object $market, mixed $subject): int
    {
        Shape::valid(Shape::uuid($subject));
        if ($subject === $actor->subject) {
            return $actor->adminId;
        }
        Guard::check($actor->allows($actor->installation->region, $market->code, 'inquiry.assign'));
        $id = DB::table('admin_identity_links')->where(['subject' => $subject, 'issuer' => $actor->installation->issuer,
            'status' => 'active'])->whereNull('revoked_at')->lockForUpdate()->value('admin_id');
        $admin = $id ? Admin::query()->whereKey($id)->lockForUpdate()->first() : null;
        if ($admin) {
            $admin->setRelation('role', $admin->role()->lockForUpdate()->first());
        }
        $access = $admin ? AdminAccess::resolve($actor->installation, $admin) : null;
        Guard::check($access && $access->subject === $subject
            && $access->allows($actor->installation->region, $market->code, 'inquiry.read')
            && $access->allows($actor->installation->region, $market->code, 'inquiry.follow'));

        return $access->adminId;
    }

    private static function card(object $row): array
    {
        return InquiryDesk::summary($row) + ['first_contact_at' => $row->first_followed_at,
            'first_quote_at' => $row->first_quoted_at, 'owner_ref' => $row->assignee_id
                ? DB::table('admin_identity_links')->where('admin_id', $row->assignee_id)->value('subject') : null];
    }

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static function ($actor, $market, $params) use ($ref, $request) {
            $query = self::rows($market);
            if (! $ref) {
                Shape::valid(! array_diff(array_keys($params), ['cursor', 'limit', 'stage', 'kind', 'owner', 'flow', 'status', 'source']));
                foreach (['stage', 'kind', 'flow', 'source', 'status'] as $field) {
                    if (isset($params[$field])) {
                        $query->where($field, InquiryDesk::plain($params[$field], 120));
                    }
                }
                $owner = $params['owner'] ?? null;
                if ($owner === 'unassigned') {
                    $query->whereNull('assignee_id');
                } elseif ($owner) {
                    $query->where('assignee_id', $owner === 'me' ? $actor->adminId : self::owner($actor, $market, $owner));
                }

                return CustomerRecords::page($request, $query, 'desk.'.$actor->fingerprint(), $params, self::card(...), $actor->installation->region);
            }
            Shape::valid(! $params);
            $row = $query->where('ref', $ref)->sharedLock()->first();
            Guard::check($row !== null, 404, 'NOT_FOUND');
            $info = self::card($row);
            $info['history'] = DB::table('inquiry_followups')->where('inquiry_id', $row->id)->orderBy('seq')->get()
                ->map(static fn ($f) => ['seq' => $f->seq, 'actor' => $f->actor_ref, 'owner' => $f->owner_ref,
                    'at' => $f->occurred_at, 'from' => $f->from_status, 'to' => $f->to_status,
                    'previous_stage' => $f->from_stage, 'stage' => $f->to_stage, 'reason' => $f->reason,
                    'note' => $f->note ? Crypt::decryptString($f->note) : null,
                    'reply' => $f->reply ? Crypt::decryptString($f->reply) : null])->all();
            if ($row->origin_key === 'website.contact' && RegionalModules::installed('pc.migration')) {
                $info['legacy_history'] = DB::table('legacy_followup_entries')->where('inquiry_id', $row->id)
                    ->orderBy('seq')->get(['seq', 'kind', 'prior', 'status', 'reason', 'occurred_at'])->all();
            }
            if ($actor->allows($actor->installation->region, $market->code, 'inquiry.contact')) {
                foreach (['contact', 'facts'] as $field) {
                    $info[$field] = json_decode(Crypt::decryptString($row->{$field}), true, 20, JSON_THROW_ON_ERROR);
                }
            }
            if ($actor->allows($actor->installation->region, $market->code, 'inquiry.attachments')
                && RegionalModules::installed('pc.proofs')) {
                $info['proofs'] = DB::table('pc_private_attachments')->where(['market_id' => $market->id, 'owner_ref' => $ref,
                    'purpose' => 'inquiry', 'scan_state' => 'clean'])->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))
                    ->get(['ref', 'media_type', 'bytes', 'created_at'])->all();
            }

            return $info;
        }, $ref);
    }

    public function follow(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'inquiry.follow', $ref, static function ($actor, $market, $input) use ($ref) {
            Shape::valid(! array_diff(array_keys($input), ['status', 'stage', 'reason', 'note', 'reply', 'owner_ref', 'version']));
            $row = self::rows($market)->where('ref', $ref)->lockForUpdate()->first();
            Guard::check($row !== null, 404, 'NOT_FOUND');
            $partition = WriterFence::enter($market, $row->kind, null, $row->origin_key === 'website.contact');
            Guard::check(($input['version'] ?? null) === $row->version, 409, 'VERSION_CONFLICT');
            $status = $input['status'] ?? '';
            $project = $row->kind === 'project';
            $stage = $input['stage'] ?? $row->stage;
            $reason = $input['reason'] ?? null;
            $note = InquiryDesk::plain($input['note'] ?? '', 1600, true);
            $reply = InquiryDesk::plain($input['reply'] ?? '', 2000, true);
            $owner = $row->assignee_id;
            if (isset($input['owner_ref'])) {
                $owner = self::owner($actor, $market, $input['owner_ref'] === 'me' ? $actor->subject : $input['owner_ref']);
            }
            if (($row->assignee_id && $row->assignee_id !== $actor->adminId && $owner !== $row->assignee_id)) {
                Guard::check($actor->allows($actor->installation->region, $market->code, 'inquiry.assign'));
            }
            Shape::valid(in_array($status, ['new', 'contacted', 'won', 'closed'], true)
                && ($project ? in_array($stage, self::STAGES, true) : $stage === null)
                && (! $project || (($stage === 'won') === ($status === 'won') && ($stage !== 'lost' || $status === 'closed')))
                && ($status === 'closed' ? in_array($reason, self::REASONS, true) : $reason === null)
                && ($note !== '' || $reply !== '' || $owner !== $row->assignee_id || $stage !== $row->stage || $status !== $row->status));
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $first = $row->first_followed_at ?? (($reply !== '' || in_array($status, ['contacted', 'won'], true)
                || $stage === 'quoted') ? $now : null);
            $quote = $row->first_quoted_at ?? ($stage === 'quoted' ? $now : null);
            $seq = 1 + (int) DB::table('inquiry_followups')->where('inquiry_id', $row->id)->max('seq');
            DB::table('inquiry_followups')->insert(['inquiry_id' => $row->id, 'seq' => $seq, 'actor_id' => $actor->adminId,
                'actor_ref' => $actor->subject, 'from_status' => $row->status, 'to_status' => $status,
                'owner_ref' => $owner ? DB::table('admin_identity_links')->where('admin_id', $owner)->value('subject') : null,
                'from_stage' => $row->stage, 'to_stage' => $stage, 'reason' => $reason, 'occurred_at' => $now,
                'note' => $note === '' ? null : Crypt::encryptString($note),
                'reply' => $reply === '' ? null : Crypt::encryptString($reply), 'event_id' => (string) Str::uuid()]);
            Guard::check(DB::table('pc_inquiries')->where(['id' => $row->id, 'market_id' => $market->id, 'version' => $row->version])
                ->update(['first_followed_at' => $first, 'first_quoted_at' => $quote, 'status' => $status, 'stage' => $stage,
                    'assignee_id' => $owner, 'updated_at' => $now, 'version' => $row->version + 1]) === 1, 409, 'VERSION_CONFLICT');

            WriterFence::changed($partition, $ref, 'follow');

            return ['ref' => $ref, 'status' => $status, 'version' => $row->version + 1, 'seq' => $seq,
                'first_contact_at' => $first, 'first_quote_at' => $quote];
        });
    }
}
