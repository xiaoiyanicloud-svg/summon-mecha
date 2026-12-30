<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\CatalogAuthority;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 检索结果只含技术展示字段或本地核准的流程说明。经营条件另经 SU02 判定。 */
final class AdvisorKnowledge
{
    public const DOMAINS = ['technical', 'business'];
    public const TOPICS = ['intake', 'visit', 'installation', 'compatibility', 'manual_quote', 'returns', 'maintenance'];

    public static function document(object $market, array $data): array
    {
        Shape::fields($data, ['domain', 'version', 'valid_from', 'valid_to', 'evidence_refs', 'items']);
        Shape::valid(in_array($data['domain'], self::DOMAINS, true) && is_int($data['version']) && $data['version'] > 0
            && is_array($data['items']) && array_is_list($data['items']) && count($data['items']) >= 1 && count($data['items']) <= 32
            && is_array($data['evidence_refs']) && array_is_list($data['evidence_refs']) && count($data['evidence_refs']) <= 32);
        $from = PartnerRules::date($data['valid_from']);
        $to = PartnerRules::date($data['valid_to']);
        Shape::valid($from < $to && $to > PartnerRules::now());
        $ids = $proofs = [];
        foreach ($data['items'] as $item) {
            $technical = $data['domain'] === 'technical';
            $fields = $technical ? ['master_uuid', 'version', 'digest'] : ['topic', 'guide'];
            Shape::fields($item, ['ref', 'flow', 'keywords', 'evidence_ref', ...$fields]);
            Shape::valid(Shape::uuid($item['ref']) && ! isset($ids[$item['ref']]) && Shape::uuid($item['evidence_ref'])
                && is_string($item['flow']) && isset(AdvisorQuestions::ORDER[$item['flow']])
                && is_array($item['keywords']) && array_is_list($item['keywords']) && count($item['keywords']) > 0 && count($item['keywords']) <= 16);
            $ids[$item['ref']] = true;
            $proofs[] = $item['evidence_ref'];
            foreach ($item['keywords'] as $keyword) {
                Shape::valid(is_string($keyword) && (bool) preg_match('/^[\pL\pN_.-]{2,48}$/uD', $keyword));
            }
            if ($technical) {
                Shape::valid(Shape::uuid($item['master_uuid']) && is_int($item['version']) && $item['version'] > 0
                    && is_string($item['digest']) && (bool) preg_match('/^[a-f0-9]{64}$/D', $item['digest']));
                self::technology($item, 'zh');
            } else {
                Shape::valid(in_array($item['topic'], self::TOPICS, true));
                Shape::fields($item['guide'], Shape::LOCALES);
                foreach ($item['guide'] as $text) {
                    $line = InquiryDesk::plain($text, 600);
                    Shape::valid(! preg_match('/[\pN@$€£￥¥<>]|https?:|价格|库存|到货|保[证證]|承诺|价格|报价为|必定|档期|有货|元起|円|在庫|確約|必ず|保証|納期|\b(stock|guaranteed?|price|costs?|rates?|available|dollars?|usd|cny|eur|jpy)\b/iu', $line));
                }
            }
        }
        Shape::valid(array_values(array_unique($proofs)) === $data['evidence_refs']);

        return ['market' => $market->code, 'region' => $market->runtime_region, 'schema' => 1] + $data;
    }

    public static function open(object $market, object $record): array
    {
        $doc = json_decode(Crypt::decryptString($record->content), true, 20, JSON_THROW_ON_ERROR);
        Guard::check($doc['market'] === $market->code && $doc['region'] === $market->runtime_region
            && $record->market_id === $market->id && $doc['domain'] === $record->domain && $doc['version'] === $record->version
            && PartnerRules::date($doc['valid_from']) === substr($record->valid_from, 0, 19)
            && PartnerRules::date($doc['valid_to']) === substr($record->valid_to, 0, 19)
            && hash_equals(Shape::digest($doc), $record->digest)
            && hash_equals(self::indexId($doc), $record->index_ref), 409, 'EVIDENCE_INACTIVE');

        return $doc;
    }

    public static function indexId(array $doc): string
    {
        return 'advisor.v1.'.PcIdentity::fingerprint(Shape::encode([$doc['region'], $doc['market'], $doc['domain'], Shape::digest($doc)]));
    }

    private static function term(string $word): string
    {
        return PcIdentity::fingerprint('advisor.term.'.mb_strtolower($word));
    }

    public static function rebuild(object $record, array $doc): int
    {
        $rows = [];
        foreach ($doc['items'] as $item) {
            foreach ($item['keywords'] as $keyword) {
                $hash = self::term($keyword);
                $rows[$item['ref'].$hash] = ['item_ref' => $item['ref'], 'term_hash' => $hash, 'release_id' => $record->id,
                    'market_id' => $record->market_id, 'active' => true, 'indexed_at' => now('UTC')];
            }
        }
        DB::table('advisor_knowledge_terms')->where('release_id', $record->id)->update(['active' => false]);
        DB::table('advisor_knowledge_terms')->upsert(array_values($rows), ['release_id', 'item_ref', 'term_hash'], ['active', 'indexed_at']);

        return count($rows);
    }

    private static function technology(array $item, string $locale): array
    {
        $body = CatalogAuthority::authorize($item['master_uuid'], $item['version'], $item['digest'], 'display');
        Guard::check(in_array($body['kind'], ['brand', 'model', 'spec', 'skill'], true) && ! Shape::missing($body), 409, 'RELEASE_INACTIVE');

        return ['title' => $body['titles'][$locale], 'technical' => array_intersect_key($body['technical'],
            array_flip(['model_code', 'brand_code', 'measurements', 'skill_version'])), 'version' => $body['version']];
    }

    public static function search(object $market, string $flow, string $locale, array $state, array $domains): array
    {
        if (! $domains || ! RegionalModules::installed('advisor.knowledge')) {
            return [];
        }
        $market = clone $market;
        $market->runtime_region = app(RegionRuntime::class)->region;
        $search = implode(' ', [$state['original'], $state['last_text'] ?? '', $state['confirmed']['model'] ?? '',
            $state['confirmed']['taskGoal'] ?? '']);
        $words = preg_split('/[^\pL\pN_.-]+/u', mb_strtolower($search), -1, PREG_SPLIT_NO_EMPTY);
        $terms = [];
        foreach (array_slice($words, 0, 80) as $word) {
            $terms[] = self::term($word);
            if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $word)) {
                for ($i = 0; $i < min(mb_strlen($word) - 1, 48); $i++) {
                    foreach ([2, 3, 4] as $n) {
                        $terms[] = self::term(mb_substr($word, $i, $n));
                    }
                }
            }
            if (count($terms) > 360) {
                break;
            }
        }
        $items = [];
        $now = PartnerRules::now();
        foreach (array_intersect(self::DOMAINS, $domains) as $domain) {
            $record = DB::table('advisor_knowledge_releases')->where(['market_id' => $market->id, 'domain' => $domain,
                'status' => 'published'])->whereNull('withdrawn_at')->where('valid_from', '<=', $now)->where('valid_to', '>', $now)
                ->orderByDesc('version')->sharedLock()->first();
            if (! $record || ! $record->approved_by || $record->approved_by === $record->author_id) {
                continue;
            }
            $ids = DB::table('advisor_knowledge_terms')->where(['market_id' => $market->id, 'release_id' => $record->id, 'active' => true])
                ->whereIn('term_hash', array_values(array_unique($terms)))->pluck('item_ref')->all();
            if (! $ids) {
                continue;
            }
            try {
                $doc = self::open($market, $record);
                foreach ($doc['items'] as $item) {
                    if (! in_array($item['ref'], $ids, true) || $item['flow'] !== $flow) {
                        continue;
                    }
                    $safe = $domain === 'technical' ? self::technology($item, $locale)
                        : ['topic' => $item['topic'], 'guide' => $item['guide'][$locale]];
                    $items[] = ['ref' => $item['ref'], 'domain' => $domain, 'release_ref' => $record->ref,
                        'knowledge_version' => $record->version, 'valid_until' => $doc['valid_to']] + $safe;
                    if (count($items) >= 4) {
                        break 2;
                    }
                }
            } catch (Guard|\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
                continue;
            }
        }

        return $items;
    }
}
