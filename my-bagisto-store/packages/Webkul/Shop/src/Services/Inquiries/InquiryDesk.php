<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Inquiries;

use Illuminate\Http\Request;
use Webkul\Shop\Services\Ai\Regional\AdvisorHandoff;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\MarketCeiling;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\Migration\WriterFence;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalEvents;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class InquiryDesk
{
    public const ORIGIN = 'pc-web.v1';

    public static function options(object $market): array
    {
        $settings = json_decode((string) getenv('PC_INQUIRY_POLICY', true), true, 8);
        $p = $settings[$market->code] ?? null;
        if (! is_array($p) || ($p['region'] ?? null) !== app(\Webkul\Shop\Services\Region\RegionRuntime::class)->region
            || ! Shape::uuid($p['approval_ref'] ?? null) || ! is_string($p['consent_rev'] ?? null)
            || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $p['consent_rev']) || ! RegionalModules::installed('pc.inquiries')) {
            return [];
        }
        $writer = ($p['writer'] ?? null) === self::ORIGIN && $market->status === 'published';
        $intake = $writer && ($p['intake'] ?? null) === true && config('pc.events_enabled') === true && config('pc.events_accept') === true;
        $enabled = [];
        foreach (['client', 'project', 'partner'] as $kind) {
            if ($intake && ($p[$kind] ?? null) === true) {
                $enabled[] = $kind;
            }
        }

        return ['kinds' => $enabled, 'consent_rev' => $p['consent_rev'], 'writer' => $writer ? self::ORIGIN : null,
            'claim' => $writer && RegionalModules::installed('pc.conversions') && ($p['claim'] ?? null) === true, 'convert' => $writer && RegionalModules::installed('pc.conversions') && ($p['convert'] ?? null) === true];
    }

    public static function plain(mixed $value, int $limit, bool $optional = false): string
    {
        Shape::valid(is_string($value) && mb_strlen($value) <= $limit && ($optional || trim($value) !== '')
            && ! preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value));

        return trim($value);
    }

    public static function contact(mixed $data, bool $phone = false): array
    {
        Shape::valid(is_array($data) && ! array_diff(array_keys($data), ['name', 'email', 'phone', 'company']));
        $email = strtolower(self::plain($data['email'] ?? null, 254));
        $tel = self::plain($data['phone'] ?? '', 40, ! $phone);
        Shape::valid(filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with($email, '.local')
            && ($tel === '' || (preg_match('/^\+?[0-9(). -]{6,40}$/D', $tel) && strlen(preg_replace('/\D/', '', $tel)) >= 6)));

        return ['name' => self::plain($data['name'] ?? null, 100), 'email' => $email, 'phone' => $tel,
            'company' => self::plain($data['company'] ?? '', 160, true)];
    }

    public static function area(object $market, mixed $ref, ?string $flow): object
    {
        Guard::check(Shape::uuid($ref), 422, 'AREA_REQUIRED');
        $directory = app(MarketDirectory::class);
        $area = $directory->areas($market)->where('ref', $ref)->sharedLock()->first();
        Guard::check($area && $directory->validArea($market, $area), 403, 'MARKET_DENIED');
        if ($flow) {
            $scope = MarketCeiling::read($market, $area, $flow);
            Guard::check(in_array($scope['ceiling'], ['inquiry', 'quote', 'trade', 'full'], true), 403, 'MARKET_DENIED');
        }

        return $area;
    }

    public static function validateFacts(mixed $data): array
    {
        Shape::valid(is_array($data) && count($data) <= 40 && strlen(Shape::encode($data)) <= 12000);
        foreach ($data as $key => $value) {
            Shape::valid(is_string($key) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,47}$/D', $key)
                && ! in_array(strtolower($key), ['token', 'secret', 'password', 'cookie', 'authorization', 'credential'], true));
            if (is_string($value)) {
                self::plain($value, 2000, true);
            } else {
                Shape::valid(is_bool($value) || is_int($value));
            }
        }

        return $data;
    }

    private static function project(object $market, array $input): array
    {
        $data = $input['project'] ?? null;
        Shape::fields($data, ['v', 'revision', 'original', 'facts', 'selected_ids', 'customer_confirmed']);
        Shape::valid($data['v'] === 1 && $data['customer_confirmed'] === true && is_int($data['revision']) && $data['revision'] > 0
            && is_array($data['selected_ids']) && array_is_list($data['selected_ids']) && count($data['selected_ids']) <= 12);
        $data['original'] = self::plain($data['original'], 2000);
        $data['facts'] = self::validateFacts($data['facts']);
        $flow = $input['flow'] ?? null;
        Shape::valid(in_array($flow, MarketDirectory::FLOWS, true));
        foreach ($data['selected_ids'] as $id) {
            Shape::valid(Shape::uuid($id));
            $supply = app(\Webkul\Shop\Services\Market\PublicSupply::class);
            $supply->listing($supply->market($market->code, 'PC_CATALOG_MARKETS'), $id, $flow);
        }

        return $data;
    }

    public static function guardKey(string $digest): void
    {
        DB::table('pc_inquiry_locks')->insertOrIgnore(['fingerprint' => $digest, 'created_at' => now('UTC')]);
        Guard::check(DB::table('pc_inquiry_locks')->where('fingerprint', $digest)->lockForUpdate()->first() !== null, 409, 'STATE_CONFLICT');
    }

    public static function accept(Request $request, object $market, ?object $customer, array $input): array
    {
        Shape::valid(! array_diff(array_keys($input), ['kind', 'contact', 'message', 'source', 'locale', 'area_ref', 'flow',
            'consent_rev', 'project', 'submission_id', 'website', 'partner_role', 'advisor']));
        $options = self::options($market);
        $kind = $input['kind'] ?? '';
        $flow = $input['flow'] ?? null;
        $lang = $input['locale'] ?? '';
        $source = self::plain($input['source'] ?? null, 120);
        $contact = self::contact($input['contact'] ?? null);
        $message = self::plain($input['message'] ?? '', 4000, true);
        $project = $kind === 'project';
        $submission = $input['submission_id'] ?? null;
        Shape::valid(($source === 'pc.advisor') === isset($input['advisor'])
            && (! isset($input['advisor']) || ($project && is_array($input['advisor']))));
        Shape::valid(in_array($kind, ['client', 'partner', 'project'], true) && in_array($lang, Shape::LOCALES, true)
            && ($flow === null || in_array($flow, MarketDirectory::FLOWS, true))
            && preg_match('/^[a-zA-Z0-9_.:-]{1,120}$/D', $source) && is_string($input['website'] ?? ''));
        Shape::valid($project ? (is_string($submission) && str_starts_with($submission, $market->code.'.')
            && Shape::uuid(substr($submission, strlen($market->code) + 1))) : (! isset($input['project']) && $submission === null));
        $receipt = PcIdentity::once($request, $customer, 'inquiries.accept', $input,
            static function () use ($request, $input, $options, $customer, $market, $kind, $flow, $contact, $source, $message, $lang, $project, $submission) {
                Guard::check(in_array($kind, $options['kinds'] ?? [], true), 403, 'FEATURE_DISABLED');
                Guard::check(($input['consent_rev'] ?? '') === $options['consent_rev'], 409, 'RECONFIRM_REQUIRED');
                $partition = WriterFence::enter($market, $kind, $request);
                $area = self::area($market, $input['area_ref'] ?? null, $flow);
                $facts = ['message' => $message];
                if (isset($input['partner_role'])) {
                    Shape::valid($kind === 'partner');
                    $facts['partner_role'] = self::plain($input['partner_role'], 80);
                }
                if ($project) {
                    $facts['project'] = self::project($market, $input);
                }
                $rate = RateLimiter::increment('pc.lead:'.PcIdentity::subject($request), 600);
                $spam = trim($input['website'] ?? '') !== '' || $rate > 30 || preg_match_all('~https?://~i', $message) > 8;
                $intent = $project ? [$market->code, $area->ref, $flow, $contact, $lang, $facts]
                    : [$market->code, $contact['email'], $source, $kind, $lang, $message, $spam];
                if (isset($facts['partner_role'])) {
                    $intent[] = $facts['partner_role'];
                }
                if (isset($input['advisor'])) {
                    $intent[] = $input['advisor'];
                }
                $digest = PcIdentity::fingerprint(Shape::encode($intent));
                self::guardKey($project ? PcIdentity::fingerprint(self::ORIGIN.'|'.$submission) : $digest);
                if ($project && RegionalModules::installed('pc.migration')) {
                    $held = DB::table('legacy_import_map')->where(['source' => 'website.contact', 'kind' => 'submission',
                        'source_ref_hash' => hash('sha256', "website.contact\0submission\0".$submission)])->lockForUpdate()->first();
                    Guard::check(! $held, 409, $held?->tombstone ? 'SUBMISSION_DELETED' : 'SUBMISSION_CONFLICT');
                }
                $now = now('UTC');
                $q = DB::table('pc_inquiries')->where('origin_key', self::ORIGIN);
                if ($project) {
                    $q->where('submission_id', $submission);
                } else {
                    $q->where(['market_id' => $market->id, 'fingerprint' => $digest, 'spam' => $spam])
                        ->whereNull('submission_id')->whereNull('deleted_at')->where('received_at', '>', $now->copy()->subDay()->format('Y-m-d H:i:s.u'));
                }
                $old = $q->orderByDesc('id')->lockForUpdate()->first();
                if ($old) {
                    Guard::check(! $old->deleted_at, 409, 'SUBMISSION_DELETED');
                    Guard::check($old->market_id === $market->id && hash_equals($old->fingerprint, $digest), 409, 'SUBMISSION_CONFLICT');
                    if ($project) {
                        Guard::check(self::owns($request, $old, $customer), 409, 'SUBMISSION_CONFLICT');
                    } else {
                        DB::table('pc_inquiries')->where('id', $old->id)->increment('dup_count', 1, ['last_merged_at' => $now]);
                        WriterFence::changed($partition, $old->ref, 'merge');
                    }

                    return ['ref' => $old->ref, 'merged' => ! $project, 'matched' => $project];
                }
                $proof = isset($input['advisor']) ? AdvisorHandoff::check($request, $market, $customer, $input) : null;
                $ref = (string) Str::uuid();
                $secret = $customer ? null : bin2hex(random_bytes(32));
                $id = DB::table('pc_inquiries')->insertGetId(['ref' => $ref, 'origin_key' => self::ORIGIN,
                    'market_id' => $market->id, 'area_id' => $area->id, 'customer_id' => $customer?->id, 'kind' => $kind,
                    'flow' => $flow, 'locale' => $lang, 'source' => $source, 'spam' => $spam, 'submission_id' => $submission,
                    'received_at' => $now->format('Y-m-d H:i:s.u'), 'fingerprint' => $digest, 'status' => 'new',
                    'stage' => $project ? 'needs_info' : null, 'contact' => Crypt::encryptString(Shape::encode($contact)),
                    'facts' => Crypt::encryptString(Shape::encode($facts)), 'consent_rev' => $options['consent_rev'],
                    'catalog_rev' => $proof['catalog_rev'] ?? null, 'knowledge_rev' => $proof['knowledge_rev'] ?? null,
                    'guest_proof_hash' => $secret ? PcIdentity::fingerprint($secret) : null,
                    'guest_expires_at' => $secret ? $now->copy()->addDay() : null, 'created_at' => $now, 'updated_at' => $now]);
                WriterFence::changed($partition, $ref, 'accepted');
                if ($secret) {
                    DB::afterCommit(static function () use ($request, $ref, $secret) {
                        $known = $request->session()->get('pc_inquiries', []);
                        $known[$ref] = $secret;
                        $request->session()->put('pc_inquiries', array_slice($known, -48, null, true));
                    });
                }
                if (! $spam) {
                    if ($proof) {
                        AdvisorHandoff::received($proof, $id);
                    }
                    app(RegionalEvents::class)->recordInquiry($market->code, DB::table('pc_inquiries')->find($id));
                }

                return ['ref' => $ref, 'merged' => false, 'matched' => false];
            });
        $row = DB::table('pc_inquiries')->where(['ref' => $receipt['ref'], 'market_id' => $market->id])->lockForUpdate()->first();
        Guard::check($row && ! $row->deleted_at, 409, 'SUBMISSION_DELETED');
        if ($receipt['replayed'] && ! $receipt['merged']) {
            Guard::check(self::owns($request, $row, $customer), 409, 'SUBMISSION_CONFLICT');
        }

        return ['ref' => $row->ref, 'status' => 'received', 'merged' => $receipt['merged'],
            'replayed' => $receipt['replayed'] || $receipt['matched'], 'project_version' => $project ? 1 : null];
    }

    public static function owns(Request $request, object $row, ?object $customer): bool
    {
        if ($row->customer_id !== null) {
            return $customer && $row->customer_id === $customer->id;
        }
        if ($customer && InquiryClaim::pending($request) !== $row->ref) {
            return false;
        }
        $proof = $request->session()->get('pc_inquiries', [])[$row->ref] ?? null;

        return is_string($proof) && $row->guest_expires_at > PartnerRules::now()
            && hash_equals((string) $row->guest_proof_hash, PcIdentity::fingerprint($proof));
    }

    public static function find(Request $request, object $market, ?object $customer, string $ref, bool $lock = false): object
    {
        $row = DB::table('pc_inquiries')->where(['market_id' => $market->id, 'ref' => $ref, 'spam' => false])
            ->whereNull('deleted_at')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        Guard::check($row && self::owns($request, $row, $customer), 404, 'NOT_FOUND');

        return $row;
    }

    public static function summary(object $row): array
    {
        $contact = json_decode(Crypt::decryptString($row->contact), true, 6, JSON_THROW_ON_ERROR);
        $missing = [];
        if (empty($contact['phone'])) {
            $missing[] = 'phone';
        }
        if (! $row->area_id) {
            $missing[] = 'area_ref';
        }

        $reply = RegionalModules::installed('pc.followups')
            ? DB::table('inquiry_followups')->where('inquiry_id', $row->id)->whereNotNull('reply')->orderByDesc('seq')->value('reply')
            : null;

        return ['reply' => $reply ? Crypt::decryptString($reply) : null, 'ref' => $row->ref, 'kind' => $row->kind, 'flow' => $row->flow, 'status' => $row->status,
            'source' => $row->source, 'stage' => $row->stage, 'received_at' => $row->received_at,
            'claimed' => $row->customer_id !== null, 'version' => (int) $row->version, 'missing' => $missing];
    }

    public static function index(Request $request, object $market, object $customer, array $input): array
    {
        Shape::valid(! array_diff(array_keys($input), ['cursor', 'limit', 'status']) && is_string($input['status'] ?? ''));
        $query = DB::table('pc_inquiries')->where(['customer_id' => $customer->id, 'market_id' => $market->id, 'spam' => false])
            ->whereNull('deleted_at')->when(isset($input['status']), fn ($q) => $q->where('status', $input['status']));

        return CustomerRecords::page($request, $query, 'inquiries.'.$customer->pc_ref, $input, self::summary(...))
            + ['pending_ref' => InquiryClaim::pending($request)];
    }
}
