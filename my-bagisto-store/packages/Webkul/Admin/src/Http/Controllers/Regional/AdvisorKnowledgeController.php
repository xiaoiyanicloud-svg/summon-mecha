<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Ai\Regional\AdvisorKnowledge as Knowledge;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class AdvisorKnowledgeController
{
    use RunsMarketDesk;

    private const MODULE = 'advisor.knowledge';
    private const READ_MARKETS = 'PC_KNOWLEDGE_ADMIN_MARKETS';
    private const WRITE_MARKETS = 'PC_KNOWLEDGE_WRITE_MARKETS';
    private const READ_ACTION = 'advisor.read';
    private const RESOURCE = 'advisor_knowledge';

    private static function releases(object $market)
    {
        return DB::table('advisor_knowledge_releases')->where('market_id', $market->id);
    }

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static function ($actor, $market, $query) use ($ref, $request) {
            $rows = self::releases($market);
            $card = static fn ($r) => ['ref' => $r->ref, 'version' => $r->version, 'domain' => $r->domain, 'status' => $r->status,
                'valid_from' => str_replace(' ', 'T', substr($r->valid_from, 0, 19)).'Z',
                'valid_to' => str_replace(' ', 'T', substr($r->valid_to, 0, 19)).'Z', 'digest' => $r->digest,
                'published_at' => $r->published_at, 'withdrawn_at' => $r->withdrawn_at];
            if (! $ref) {
                Shape::valid(! array_diff(array_keys($query), ['cursor', 'limit', 'domain', 'status']));
                foreach (['domain', 'status'] as $field) {
                    if (isset($query[$field])) {
                        $rows->where($field, InquiryDesk::plain($query[$field], 32));
                    }
                }

                return CustomerRecords::page($request, $rows, 'advisor.releases.'.$actor->fingerprint(), $query, $card, $actor->installation->region);
            }
            Shape::valid(! $query);
            $r = $rows->where('ref', $ref)->first();
            Guard::check($r !== null, 404, 'NOT_FOUND');
            $doc = Knowledge::open($market, $r);

            return $card($r) + ['items' => $doc['items'], 'evidence_refs' => $doc['evidence_refs'],
                'author' => DB::table('admin_identity_links')->where('admin_id', $r->author_id)->value('subject'),
                'approver' => $r->approved_by ? DB::table('admin_identity_links')->where('admin_id', $r->approved_by)->value('subject') : null,
                'reason' => $r->withdrawal_reason];
        }, $ref);
    }

    public function draft(Request $request): JsonResponse
    {
        return $this->modify($request, 'advisor.draft', null, static function ($actor, $market, $input) {
            Guard::check($market->status === 'published', 409, 'MARKET_INACTIVE');
            DB::table('business_markets')->where('id', $market->id)->lockForUpdate()->first();
            $doc = Knowledge::document($market, $input);
            $latest = (int) self::releases($market)->where('domain', $doc['domain'])->max('version');
            Guard::check($doc['version'] === $latest + 1, 409, 'VERSION_CONFLICT');
            $ref = (string) Str::uuid();
            $now = now('UTC');
            self::releases($market)->insert(['market_id' => $market->id, 'domain' => $doc['domain'], 'ref' => $ref,
                'version' => $doc['version'], 'author_id' => $actor->adminId, 'status' => 'draft', 'digest' => Shape::digest($doc),
                'content' => Crypt::encryptString(Shape::encode($doc)), 'index_ref' => Knowledge::indexId($doc),
                'valid_from' => PartnerRules::date($doc['valid_from']), 'valid_to' => PartnerRules::date($doc['valid_to']),
                'evidence' => Shape::encode($doc['evidence_refs']), 'created_at' => $now, 'updated_at' => $now]);

            return ['ref' => $ref, 'status' => 'draft', 'version' => $doc['version'], 'digest' => Shape::digest($doc)];
        }, 'POST', 201);
    }

    public function publish(Request $request): JsonResponse
    {
        return $this->modify($request, 'advisor.publish', null, static function ($actor, $market, $input) {
            Shape::fields($input, ['domain', 'version', 'draft_ref', 'approved_digest', 'valid_from', 'valid_to', 'evidence_refs']);
            Shape::valid(Shape::uuid($input['draft_ref']) && is_string($input['approved_digest']));
            DB::table('business_markets')->where('id', $market->id)->lockForUpdate()->first();
            $row = self::releases($market)->where('ref', $input['draft_ref'])->lockForUpdate()->first();
            Guard::check($row && $row->status === 'draft' && $market->status === 'published', 409, 'STATE_CONFLICT');
            Guard::check($actor->adminId !== $row->author_id, 403, 'INDEPENDENT_REVIEW_REQUIRED');
            $doc = Knowledge::open($market, $row);
            Guard::check(hash_equals($row->digest, $input['approved_digest']), 409, 'VERSION_CONFLICT');
            foreach (['domain', 'version', 'valid_from', 'valid_to', 'evidence_refs'] as $key) {
                Guard::check($doc[$key] === $input[$key], 409, 'VERSION_CONFLICT');
            }
            $now = PartnerRules::now();
            Guard::check($row->valid_from <= $now && $row->valid_to > $now
                && ! self::releases($market)->where('domain', $row->domain)->where('version', '>', $row->version)->exists(),
                409, 'EVIDENCE_INACTIVE');
            Knowledge::document($market, array_diff_key($doc, array_flip(['market', 'region', 'schema'])));
            $ids = self::releases($market)->where(['domain' => $row->domain, 'status' => 'published'])->lockForUpdate()->pluck('id');
            self::releases($market)->whereIn('id', $ids)->update(['status' => 'superseded', 'updated_at' => $now]);
            DB::table('advisor_knowledge_terms')->whereIn('release_id', $ids)->update(['active' => false]);
            $count = Knowledge::rebuild($row, $doc);
            self::releases($market)->where('id', $row->id)->update(['approved_by' => $actor->adminId, 'status' => 'published',
                'published_at' => $now, 'updated_at' => $now]);

            return ['ref' => $row->ref, 'knowledge_version' => $row->version, 'status' => 'published', 'indexed' => $count];
        });
    }

    public function withdraw(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'advisor.withdraw', $ref, static function ($actor, $market, $input) use ($ref) {
            Shape::fields($input, ['version', 'reason']);
            $reason = InquiryDesk::plain($input['reason'], 160);
            DB::table('business_markets')->where('id', $market->id)->lockForUpdate()->first();
            $row = self::releases($market)->where('ref', $ref)->lockForUpdate()->first();
            Guard::check($row && $row->version === $input['version'] && ! $row->withdrawn_at, 409, 'VERSION_CONFLICT');
            $now = now('UTC');
            self::releases($market)->where('id', $row->id)->update(['status' => 'withdrawn', 'withdrawn_at' => $now,
                'withdrawal_reason' => $reason, 'updated_at' => $now]);
            DB::table('advisor_knowledge_terms')->where('release_id', $row->id)->update(['active' => false]);

            return ['ref' => $ref, 'status' => 'withdrawn', 'version' => $row->version];
        }, 'POST', 200, self::READ_MARKETS);
    }

    public function reindex(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'advisor.reindex', $ref, static function ($actor, $market, $input) use ($ref) {
            Shape::fields($input, ['version']);
            $row = self::releases($market)->where('ref', $ref)->lockForUpdate()->first();
            $now = PartnerRules::now();
            Guard::check($row && $row->status === 'published' && $input['version'] === $row->version
                && $row->valid_from <= $now && $row->valid_to > $now && ! $row->withdrawn_at, 409, 'EVIDENCE_INACTIVE');
            $doc = Knowledge::open($market, $row);
            Knowledge::document($market, array_diff_key($doc, array_flip(['market', 'region', 'schema'])));

            return ['ref' => $ref, 'version' => $row->version, 'indexed' => Knowledge::rebuild($row, $doc)];
        });
    }
}
