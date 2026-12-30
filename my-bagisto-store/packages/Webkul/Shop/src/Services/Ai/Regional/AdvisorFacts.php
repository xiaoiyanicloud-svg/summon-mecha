<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;

final class AdvisorFacts
{
    private const COUNTS = ['quantity' => 1000, 'durationDays' => 365, 'studentsCount' => 100000, 'attendees' => 100000,
        'actMinutes' => 1440, 'tasksPerHour' => 100000];
    private const ENUMS = ['ownership' => ['owned', 'buy', 'rent', 'unknown'], 'sdkAccess' => ['yes', 'none', 'unknown'],
        'hardwareTest' => ['available', 'unavailable', 'unknown'], 'triggerMode' => ['operator_cue', 'voice_cue', 'timer'],
        'elevatorAccess' => ['yes', 'no', 'unknown'], 'serviceOnly' => ['training', 'rehearsal', 'narration']];
    private const TEXT = ['model' => 120, 'firmware' => 120, 'rawDate' => 160, 'taskGoal' => 2000, 'curriculumGoal' => 500,
        'rehearsalWindow' => 240, 'venueArea' => 240, 'shifts' => 120, 'payloadKg' => 240, 'aisleWidth' => 120, 'floorType' => 120];

    private static function budget(string $s): array
    {
        $s = InquiryDesk::plain($s, 240);
        $basis = match (true) {
            (bool) preg_match('/每天|每日|日均|per day|daily|日額|一日あたり/iu', $s) => 'daily',
            (bool) preg_match('/总额|总计|一共|total|総額|合計/iu', $s) => 'total',
            (bool) preg_match('/未定|不确定|undecided|unsure|tbd|検討中/iu', $s) => 'undecided',
            default => 'unspecified',
        };

        // 客户描述不参与计价。未声明的币种、单位和金额不做补推。
        return ['basis' => $basis, 'original' => $s];
    }

    public static function value(string $key, mixed $v): mixed
    {
        if (isset(self::COUNTS[$key])) {
            Shape::valid(is_int($v) && $v >= 1 && $v <= self::COUNTS[$key]);
        } elseif (isset(self::ENUMS[$key])) {
            Shape::valid(in_array($v, self::ENUMS[$key], true));
        } elseif ($key === 'hostCue') {
            Shape::valid(is_bool($v));
        } elseif ($key === 'budget') {
            Shape::valid(is_string($v));

            return self::budget($v);
        } else {
            Shape::valid(isset(self::TEXT[$key]));

            return InquiryDesk::plain($v, self::TEXT[$key]);
        }

        return $v;
    }

    private static function number(string $token): ?int
    {
        if (ctype_digit($token)) {
            return (int) $token;
        }
        $numbers = ['一' => 1, '二' => 2, '两' => 2, '兩' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7,
            '八' => 8, '九' => 9, '十' => 10, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
            'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];
        if (preg_match('/^([一二三四五六七八九]?)十([一二三四五六七八九]?)$/u', $token, $m)) {
            return 10 * ($numbers[$m[1]] ?? 1) + ($numbers[$m[2]] ?? 0);
        }

        return $numbers[strtolower($token)] ?? null;
    }

    private static function extract(string $s): array
    {
        $values = $uncertain = $excluded = [];
        $revised = (bool) preg_match('/更正|改为|改成|改到|訂正|変更|correct(?:ion)?|instead|change(?:d)? to|rather than/iu', $s);
        $n = '(?<![0-9A-Za-z.])(\d{1,6}|[一二三四五六七八九十两兩]{1,3}|one|two|three|four|five|six|seven|eight|nine|ten)\s*';
        foreach (['quantity' => '台|部|robots?\b|units?\b', 'durationDays' => '天|日間|days?\b',
            'attendees' => '人|guests?\b|attendees?\b', 'actMinutes' => '分钟|分間|minutes?\b'] as $key => $unit) {
            preg_match_all('/'.$n.'(?:'.$unit.')/iu', $s, $matches, PREG_OFFSET_CAPTURE);
            $found = [];
            foreach ($matches[1] as [$token, $index]) {
                if (preg_match('/不是\s*$|不要\s*$|not\s*$|no\s*$/iu', substr($s, 0, $index))) {
                    $uncertain[] = $key;

                    continue;
                }
                $cnt = self::number($token);
                if ($cnt && $cnt <= self::COUNTS[$key]) {
                    $found[] = $cnt;
                }
            }
            if (count(array_unique($found)) > 1 && ! $revised) {
                $uncertain[] = $key;
            } elseif ($found) {
                $values[$key] = end($found);
            }
        }
        if (preg_match('/不租|租赁取消|レンタル不要|do not rent|no rental/iu', $s)) {
            $uncertain[] = 'ownership';
            $excluded[] = 'rent';
        } elseif (preg_match('/自有|已有设备|own (?:a |the )?robots?|already own|所有済み|持ち込み/iu', $s)) {
            $values['ownership'] = 'owned';
        } elseif (preg_match('/租赁|租用|レンタル|\brent(?:al)?\b/iu', $s)) {
            $values['ownership'] = 'rent';
        } elseif (preg_match('/购买|采购|購入|\bbuy\b|purchase/iu', $s) && ! preg_match('/不买|不购买|not buy|購入しない/iu', $s)) {
            $values['ownership'] = 'buy';
        }
        foreach (['dancing' => '/不跳舞|不要跳舞|no dancing|without dancing|ダンスなし/iu',
            'travel' => '/不含差旅|另计差旅|travel extra|旅費別/iu'] as $item => $pattern) {
            if (preg_match($pattern, $s)) {
                $excluded[] = $item;
            }
        }
        foreach (['model' => '/(?:型号|机型|機種|型番|model)\s*(?:is|是|为|は|:|：)?\s*([A-Za-z0-9][A-Za-z0-9_.-]{0,79})/iu',
            'firmware' => '/(?:固件|ファームウェア|firmware)\s*(?:is|是|为|は|:|：)?\s*([vV]?[0-9][A-Za-z0-9_.-]{0,79})/iu',
            'rawDate' => '/(?<!\d)(\d{4}-\d{2}-\d{2})(?!\d)/u', 'taskGoal' => '/(?:目标|目標|goal)\s*[：:]\s*([^\n]{1,800})/iu'] as $key => $regex) {
            if (preg_match($regex, $s, $m)) {
                $values[$key] = $m[1];
            }
        }
        if (preg_match('/无SDK|没有\s*SDK|no sdk|SDKなし/iu', $s)) {
            $values['sdkAccess'] = 'none';
        }
        if (preg_match('/无法提供真机|没有真机|no hardware|実機なし/iu', $s)) {
            $values['hardwareTest'] = 'unavailable';
        }
        if (preg_match('/只要培训|training only|研修のみ/iu', $s)) {
            $values['serviceOnly'] = 'training';
        }
        if (preg_match('/设备不变|equipment unchanged|機材は変更なし/iu', $s)) {
            unset($values['model'], $values['quantity'], $values['ownership']);
        }

        return [$values, $uncertain, $excluded, $revised];
    }

    public static function reduce(array $previous, array $input, ?object $area, bool $moved, array $suggestions = []): array
    {
        $s = InquiryDesk::plain($input['utterance'] ?? '', 2000, true);
        [$values, $uncertain, $excluded, $revised] = self::extract($s);
        $confirmed = $before = $previous['confirmed'] ?? [];
        $skipped = [...($previous['skipped'] ?? []), ...($input['skipped'] ?? [])];
        $invalid = $conflicts = $proposed = [];
        foreach ($skipped as $key) {
            AdvisorQuestions::validateKey($key);
        }
        foreach ($uncertain as $key) {
            unset($confirmed[$key]);
            $invalid[] = $key;
            $skipped = array_diff($skipped, [$key]);
        }
        if ($excluded) {
            $confirmed['exclusions'] = array_values(array_unique([...($confirmed['exclusions'] ?? []), ...$excluded]));
        }
        $location = ! $area || (! $moved && ($previous['location_required'] ?? false));
        if ($moved) {
            $invalid = [...$invalid, 'coverage', 'rateEstimate', 'schedule', 'candidateOptions'];
        }
        if (preg_match('/(?:城市改|换城市|改到|更换地点|change (?:the )?(?:location|city)|勤務地変更|場所を変更|都市を変更)/iu', $s)
            || preg_match('/(?:城市|city|都市)\s*[:：]\s*([^,，。;；\n]{1,100})/iu', $s, $m)
                && (! $area || ! in_array(mb_strtolower(trim($m[1])), array_map('mb_strtolower',
                    [$area->city_code, ...array_values(json_decode($area->label_i18n, true) ?: [])]), true))) {
            $location = true;
        }
        if ($location) {
            unset($confirmed['city']);
            $invalid = [...$invalid, 'coverage', 'rateEstimate', 'schedule'];
        } else {
            $confirmed['city'] = $area->city_code;
        }
        $answer = $input['answer'] ?? null;
        if ($answer !== null) {
            Shape::fields($answer, ['field', 'value']);
            $field = $answer['field'];
            AdvisorQuestions::validateKey($field);
            if ($answer['value'] === '__skip__') {
                $skipped[] = $field;
                unset($values[$field]);
            } elseif ($answer['value'] === '__reject__') {
                unset($values[$field], $confirmed[$field]);
                $invalid[] = $field;
                $skipped = array_diff($skipped, [$field]);
            } else {
                $values[$field] = self::value($field, $answer['value']);
            }
        }
        foreach ($values as $key => $candidate) {
            $skipped = array_diff($skipped, [$key]);
            if (isset($confirmed[$key]) && $confirmed[$key] !== $candidate && ! $revised && ($answer['field'] ?? null) !== $key) {
                $conflicts[] = ['field' => $key, 'confirmed' => $confirmed[$key], 'proposed' => $candidate];
            } else {
                $confirmed[$key] = $candidate;
            }
        }
        foreach ($suggestions as $candidate) {
            $key = $candidate['field'];
            if ($key === ($answer['field'] ?? '') || in_array($key, $skipped, true)) {
                continue;
            }
            if (! isset($confirmed[$key])) {
                $proposed[] = $candidate;
            } elseif ($confirmed[$key] !== $candidate['value']) {
                $conflicts[] = $candidate + ['confirmed' => $confirmed[$key]];
            }
        }
        if (isset($before['model']) && ($confirmed['model'] ?? '') !== $before['model']) {
            unset($confirmed['firmware']);
            $invalid = [...$invalid, 'skillVerification', 'candidateOptions'];
        }
        foreach (['firmware', 'taskGoal', 'serviceOnly', 'sdkAccess', 'hardwareTest'] as $key) {
            if (isset($before[$key]) && ($confirmed[$key] ?? null) !== $before[$key]) {
                $invalid = [...$invalid, 'skillVerification', 'candidateOptions', 'schedule'];
            }
        }
        foreach (['quantity', 'durationDays', 'rawDate'] as $key) {
            if (isset($before[$key]) && $before[$key] !== ($confirmed[$key] ?? null)) {
                $invalid = [...$invalid, 'costEstimate', 'rateEstimate', 'schedule'];
            }
        }
        if (($confirmed['ownership'] ?? '') === 'owned' || isset($confirmed['serviceOnly']) || in_array('rent', $excluded, true)) {
            $invalid[] = 'rentalOptions';
        }
        $handoff = (bool) preg_match('/转人工|人工客服|联系顾问|human agent|speak to (?:a )?person|担当者|有人対応/iu', $s);

        return ['confirmed' => $confirmed, 'skipped' => array_values(array_unique($skipped)),
            'invalidated' => array_values(array_unique($invalid)), 'conflicts' => $conflicts, 'proposed' => $proposed,
            'handoff' => $handoff, 'location_required' => $location, 'turns' => ($previous['turns'] ?? 0) + 1];
    }
}
