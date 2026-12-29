<?php

namespace Webkul\Shop\Services\Scenes;

use Illuminate\Support\Facades\Validator;
use Webkul\Shop\Models\Scene;

/** 只输出待确认输入；模型价格/承诺/未知 ID 均不进入正式事实。无需调用外部模型。 */
class SceneAiDraftService
{
    public function __construct(protected SceneSchemaRegistry $schemas, protected SceneCatalogService $catalog) {}

    public function build(string $text, array $suggestions, int $channel): array
    {
        Validator::make(['text' => $text], ['text' => 'required|string|max:20000'])->validate();
        $category = in_array($suggestions['category'] ?? '', array_keys(Scene::CATEGORIES), true) ? $suggestions['category'] : 'enterprise';
        $schema = $this->schemas->schema($category);
        $parsed = $this->extract($text);
        $fields = [];
        foreach ($schema['fields'] as $field) {
            $value = ($suggestions['facts'] ?? [])[$field['key']] ?? $parsed[$field['key']] ?? null;
            if ($field['key'] === 'task_goal' && $value === null) {
                $value = mb_substr($text, 0, 2000);
            }
            if ($value !== null) {
                try {
                    $value = $this->schemas->validate([$field['key'] => $value], $schema)[$field['key']];
                } catch (\Illuminate\Validation\ValidationException) {
                    $value = null;
                }
            }
            $fields[] = ['key' => $field['key'], 'label' => $field['label'], 'value' => $value, 'source' => 'unconfirmed_draft', 'state' => 'requires_customer_confirmation'];
        }
        $scene = null;
        $id = $suggestions['scene_id'] ?? null;
        if (is_int($id) && $id > 0 && $id <= 4294967295) {
            $candidate = Scene::enabled()->where('id', $id)->first();
            if ($candidate) {
                $scene = $this->catalog->summary($candidate);
            }
        }
        $ids = array_slice(array_values(array_filter($suggestions['product_ids'] ?? [], fn ($id) => is_int($id) && $id > 0 && $id <= 4294967295)), 0, 50);

        $missing = ['starts_at' => '具体哪天几点开始？', 'ends_at' => '哪天几点结束？',
            'sessions' => '计划安排几场？', 'own_device' => '是否自带设备？', 'acceptor' => '由谁验收？'];
        foreach ($fields as $field) {
            if ($field['value'] !== null) {
                unset($missing[$field['key']]);
            }
        }

        return ['questions' => $missing, 'version' => 'scene-ai-draft-v1', 'source' => 'ai', 'original_text' => $text, 'category' => $category, 'scene' => $scene,
            'suggested_fields' => $fields, 'facts' => [], 'catalog_product_ids' => $ids ? $this->catalog->rentalProductIds($channel, $ids) : [],
            'pending_confirmation' => array_column($fields, 'key'), 'notice' => '草稿字段须逐项确认。目录候选尚未证明现场能力、价格、库存或档期；正式评估与报价另行审核。'];
    }

    /** 只解释明确表达的值。分日例外不覆盖默认台数，缺少结束时间不推算。 */
    private function extract(string $text): array
    {
        $text = preg_replace('/[ \t]+/u', '', $text);
        $numbers = ['零' => 0, '一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5,
            '六' => 6, '七' => 7, '八' => 8, '九' => 9];
        $text = preg_replace_callback('/(?<![\d.])[一二两三四五六七八九零十百千万]{1,16}(?=元|人|台|场|天|点|[，。,！\n]|$)/u',
            static function ($m) use ($numbers) {
                $total = $section = $digit = 0;
                foreach (mb_str_split($m[0]) as $char) {
                    if (isset($numbers[$char])) {
                        $digit = $numbers[$char];
                    } elseif ($char === '万') {
                        $total += (($section + $digit) ?: 1) * 10000;
                        $section = $digit = 0;
                    } else {
                        $section += ($digit ?: 1) * ['十' => 10, '百' => 100, '千' => 1000][$char];
                        $digit = 0;
                    }
                }

                return (string) ($total + $section + $digit);
            }, $text);
        $out = $daily = [];
        foreach (preg_split('/[，,。；;\n]+/u', $text) as $part) {
            if (preg_match('/上海|北京|深圳|广州|杭州|南京|成都|重庆|武汉|苏州|西安|天津|长沙|青岛|厦门|宁波|合肥|郑州|东莞|佛山|无锡/u', $part, $m)) {
                $out['city'] = $m[0];
            }
            if (preg_match('/室内|室外|户外/u', $part, $m)) {
                $out['indoor'] = $m[0] === '室内';
            }
            if (preg_match('/(不自带|自带|租用|租赁)(?:设备|机器人)/u', $part, $m)) {
                $out['own_device'] = $m[1] === '自带';
            }
            if (preg_match('/验收人[：:是]?(.{1,30})$/u', $part, $m)) {
                $out['acceptor'] = $m[1];
            }
            if (preg_match('/第(\d+)天.*?(\d+)台/u', $part, $m)) {
                $daily[$m[1]] = '第'.$m[1].'天'.$m[2].'台';
                $part = str_replace($m[0], '', $part);
            }
            foreach (['duration_days' => '/(?<![第\d])(\d+)天/u', 'quantity' => '/(\d+)台/u',
                'audience' => '/(\d+)人/u', 'sessions' => '/(\d+)场/u', 'budget_yuan' => '/预算(?:改成|改为|约|为|上限)?[：:￥]?(\d+)(万)?(?![\d.])/u'] as $key => $pattern) {
                if (preg_match($pattern, $part, $m)) {
                    $out[$key] = (int) $m[1] * (isset($m[2]) ? 10000 : 1);
                }
            }
            if (preg_match_all('/(结束|至|到)?(\d{4})年(\d{1,2})月(\d{1,2})日(上午|下午|晚上)?(\d{1,2})(?:点|:|：)(\d{1,2})?/u', $part, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $hour = (int) $m[6];
                    if ($hour < 12 && in_array($m[5], ['下午', '晚上'], true)) {
                        $hour += 12;
                    }
                    if (checkdate((int) $m[3], (int) $m[4], (int) $m[2]) && $hour < 24 && ($m[7] ?? 0) < 60) {
                        $out[$m[1] ? 'ends_at' : 'starts_at'] = sprintf('%04d-%02d-%02dT%02d:%02d:00+08:00', $m[2], $m[3], $m[4], $hour, $m[7] ?? 0);
                        $out['timezone'] = 'Asia/Shanghai';
                    }
                }
            }
        }
        if ($daily) {
            $out['daily_quantities'] = implode('，', $daily);
        }

        return $out;
    }
}
