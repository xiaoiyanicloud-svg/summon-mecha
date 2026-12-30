<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Webkul\Shop\Services\Catalog\MasterPayload as Shape;

/** 与官网 questions.js 保持同一三语问题顺序，地点以 G04 选择为准。 */
final class AdvisorQuestions
{
    public const ORDER = [
        'events' => ['city', 'rawDate', 'ownership', 'quantity', 'budget'],
        'enterprise' => ['city', 'rawDate', 'hostCue', 'triggerMode', 'rehearsalWindow', 'ownership'],
        'skills' => ['model', 'firmware', 'sdkAccess', 'hardwareTest', 'taskGoal'],
        'education' => ['curriculumGoal', 'ownership', 'studentsCount', 'model', 'rawDate', 'budget'],
        'cleaning' => ['city', 'venueArea', 'ownership', 'shifts', 'budget'],
        'retail' => ['city', 'rawDate', 'ownership', 'taskGoal'],
        'warehouse' => ['city', 'payloadKg', 'ownership', 'budget'],
        'hospitality' => ['city', 'elevatorAccess', 'ownership', 'quantity'],
        'restaurant' => ['city', 'elevatorAccess', 'quantity', 'budget'],
        'automation' => ['city', 'taskGoal', 'payloadKg', 'budget'],
        'healthcare' => ['city', 'elevatorAccess', 'payloadKg', 'rawDate'],
        'rent' => ['city', 'rawDate', 'durationDays', 'ownership', 'quantity', 'budget'],
        'buy' => ['city', 'taskGoal', 'quantity', 'budget'],
        'develop' => ['model', 'sdkAccess', 'hardwareTest', 'taskGoal'],
        'parts' => ['model', 'taskGoal', 'quantity'],
        'support' => ['city', 'model', 'rawDate'],
        'other' => ['taskGoal', 'city', 'rawDate', 'ownership'],
    ];

    private const BANK = [
        'city' => [
            'type' => 'text',
            'label' => ['zh' => '项目在哪个城市或场馆落地？', 'en' => 'Which city or venue is this project in?', 'ja' => 'どの都市・会場で実施しますか？'],
        ],
        'rawDate' => [
            'type' => 'text',
            'label' => ['zh' => '预期日期或活动周期是什么时候？', 'en' => 'What is the target date or schedule?', 'ja' => 'ご希望の日程・期間はいつですか？'],
        ],
        'ownership' => [
            'type' => 'select',
            'label' => [
                'zh' => '目前是已有设备，还是需要租赁/采购？',
                'en' => 'Do you already own the robot, or need rental/purchase?',
                'ja' => '機材は所有済みですか？それともレンタル・購入が必要ですか？',
            ],
            'options' => [
                ['value' => 'owned', 'label' => ['zh' => '已有设备', 'en' => 'Already own', 'ja' => '所有済み']],
                ['value' => 'rent', 'label' => ['zh' => '需要租赁', 'en' => 'Need rental', 'ja' => 'レンタル希望']],
                ['value' => 'buy', 'label' => ['zh' => '计划采购', 'en' => 'Plan to purchase', 'ja' => '購入検討']],
            ],
        ],
        'model' => [
            'type' => 'text',
            'label' => ['zh' => '需要核对的品牌和型号是什么？', 'en' => 'Which brand and model should we check?', 'ja' => '確認したいブランドと機種は何ですか？'],
        ],
        'firmware' => [
            'type' => 'text',
            'label' => [
                'zh' => '设备当前的固件或 SDK 版本是什么？',
                'en' => 'What firmware or SDK version is running?',
                'ja' => '現在のファームウェア／SDKバージョンは何ですか？',
            ],
        ],
        'sdkAccess' => [
            'type' => 'select',
            'label' => [
                'zh' => '是否具备官方 SDK / API 开发权限？',
                'en' => 'Do you have official SDK / API access?',
                'ja' => '公式SDK／APIの開発権限はお持ちですか？',
            ],
            'options' => [
                ['value' => 'yes', 'label' => ['zh' => '有权限', 'en' => 'Yes, available', 'ja' => 'あり']],
                ['value' => 'none', 'label' => ['zh' => '暂无权限', 'en' => 'No access', 'ja' => 'なし']],
                ['value' => 'unknown', 'label' => ['zh' => '不确定', 'en' => 'Not sure', 'ja' => '不明']],
            ],
        ],
        'hardwareTest' => [
            'type' => 'select',
            'label' => ['zh' => '是否能提供真机用于联调测试？', 'en' => 'Is real hardware available for testing?', 'ja' => '実機でのテスト環境はご用意できますか？'],
            'options' => [
                ['value' => 'available', 'label' => ['zh' => '可以提供', 'en' => 'Available', 'ja' => '可能']],
                ['value' => 'unavailable', 'label' => ['zh' => '暂无真机', 'en' => 'Not available', 'ja' => '不可']],
            ],
        ],
        'quantity' => [
            'type' => 'number',
            'label' => ['zh' => '预计需要几台设备？', 'en' => 'How many robot units do you need?', 'ja' => '何台のロボットが必要ですか？'],
        ],
        'durationDays' => [
            'type' => 'number',
            'label' => ['zh' => '活动或使用持续几天？', 'en' => 'How many days will it run?', 'ja' => '実施日数は何日間ですか？'],
        ],
        'hostCue' => [
            'type' => 'select',
            'label' => ['zh' => '机器人需要配合主持人吗？', 'en' => 'Should the robot follow the host’s cues?', 'ja' => '司会者の合図に合わせる必要はありますか。'],
            'options' => [
                ['value' => true, 'label' => ['zh' => '需要', 'en' => 'Yes', 'ja' => '必要']],
                ['value' => false, 'label' => ['zh' => '不需要', 'en' => 'No', 'ja' => '不要']],
            ],
        ],
        'studentsCount' => [
            'type' => 'number',
            'label' => ['zh' => '预计有多少名学员？', 'en' => 'How many learners will participate?', 'ja' => '受講者は何人ですか。'],
        ],
        'triggerMode' => [
            'type' => 'select',
            'label' => [
                'zh' => '现场需要怎么配合主持人触发动作/讲解？',
                'en' => 'How should the robot sync with your host?',
                'ja' => '司会者との連携トリガー方式はどうしますか？',
            ],
            'options' => [
                [
                    'value' => 'operator_cue',
                    'label' => ['zh' => '操作员按口令触发', 'en' => 'Operator manual cue', 'ja' => 'オペレーター手動操作'],
                ],
                ['value' => 'voice_cue', 'label' => ['zh' => '语音关键词触发', 'en' => 'Voice keyword cue', 'ja' => '音声キーワード']],
                ['value' => 'timer', 'label' => ['zh' => '固定时间轴脚本', 'en' => 'Timed script', 'ja' => 'タイムライン実行']],
            ],
        ],
        'rehearsalWindow' => [
            'type' => 'text',
            'label' => ['zh' => '彩排窗口大概在什么时间？', 'en' => 'When is your rehearsal window?', 'ja' => 'リハーサル時間はいつ頃ですか？'],
        ],
        'budget' => [
            'type' => 'text',
            'label' => [
                'zh' => '是否有大致预算范围（可选，注明币种和总额/日均）？',
                'en' => 'Do you have a rough budget (optional, include currency & basis)?',
                'ja' => 'ご予算の目安はありますか（任意・通貨と総額／日額）？',
            ],
        ],
        'curriculumGoal' => [
            'type' => 'text',
            'label' => [
                'zh' => '这次项目偏科研、课程教学还是师资培训？',
                'en' => 'Is the focus research, coursework, or teacher training?',
                'ja' => '研究・授業・教員研修のどちらが主目的ですか？',
            ],
        ],
        'venueArea' => [
            'type' => 'text',
            'label' => [
                'zh' => '可清洁面积和地材类型大概是什么（如 ft² / m²）？',
                'en' => 'What is the cleanable area and floor type?',
                'ja' => '清掃面積と床材の種類を教えてください。',
            ],
        ],
        'shifts' => [
            'type' => 'text',
            'label' => ['zh' => '期望每天运行几个班次？', 'en' => 'How many shifts per day do you expect?', 'ja' => '1日あたりの稼働シフト数はどのくらいですか？'],
        ],
        'payloadKg' => [
            'type' => 'text',
            'label' => [
                'zh' => '搬运载荷和起终点路线大概是什么？',
                'en' => 'What is the payload and route requirement?',
                'ja' => '搬送重量と動線を教えてください。',
            ],
        ],
        'elevatorAccess' => [
            'type' => 'select',
            'label' => [
                'zh' => '是否需要跨楼层对接电梯/门禁？',
                'en' => 'Does it require elevator or access-control integration?',
                'ja' => 'エレベーターや入退室ゲート連携は必要ですか？',
            ],
            'options' => [
                ['value' => 'yes', 'label' => ['zh' => '需要', 'en' => 'Yes', 'ja' => '必要']],
                ['value' => 'no', 'label' => ['zh' => '仅单层', 'en' => 'Single floor only', 'ja' => 'ワンフロアのみ']],
                ['value' => 'unknown', 'label' => ['zh' => '待确认', 'en' => 'TBD', 'ja' => '未確認']],
            ],
        ],
        'taskGoal' => [
            'type' => 'text',
            'label' => [
                'zh' => '最核心想让机器人解决什么任务？',
                'en' => 'What is the primary task for the robot?',
                'ja' => 'ロボットに任せたい主なタスクは何ですか？',
            ],
        ],
    ];

    public static function pick(array $state, string $flow, string $locale): array
    {
        $facts = $state['confirmed'];
        $skipped = $state['skipped'];
        $order = self::ORDER[$flow];
        if (empty($state['selection']) && in_array($flow, ['rent', 'buy'], true)) {
            $order[] = 'model';
        }
        if (($facts['ownership'] ?? null) === 'owned') {
            $order = array_merge(['model', 'firmware', 'sdkAccess', 'hardwareTest'], array_diff($order, ['ownership', 'quantity', 'budget']));
        }
        if (in_array($facts['serviceOnly'] ?? '', ['training', 'rehearsal'], true)) {
            $order = array_diff($order, ['ownership', 'quantity']);
        }
        if ($facts['hostCue'] ?? false) {
            $order = ['triggerMode', 'rehearsalWindow', ...$order];
        } else {
            $order = array_diff($order, ['triggerMode']);
        }
        if ($flow === 'skills') {
            $order = ['model', 'firmware', 'sdkAccess', 'hardwareTest', ...$order];
        }
        $missing = $state['location_required'] ? ['city'] : [];
        foreach (array_unique($order) as $key) {
            if ($key === 'city' || in_array($key, $skipped, true)) {
                continue;
            }
            if (! isset($facts[$key]) || ($key === 'budget' && ($facts[$key]['basis'] ?? null) === 'unspecified')) {
                $missing[] = $key;
            }
        }
        $questions = [];
        if (! $state['handoff']) {
            foreach (array_slice($missing, 0, 2) as $key) {
                $def = self::BANK[$key];
                $questions[] = ['id' => $key, 'type' => $key === 'city' ? 'location' : $def['type'],
                    'label' => $def['label'][$locale], 'skippable' => $key !== 'city',
                    'options' => array_map(static fn ($o) => ['value' => $o['value'], 'label' => $o['label'][$locale]], $def['options'] ?? [])];
            }
        }

        return ['stage' => $state['handoff'] ? 'handoff' : ($state['turns'] >= 3 || ! $missing ? 'review' : 'clarify'),
            'missing' => $missing, 'next_questions' => $questions];
    }

    public static function validateKey(mixed $name): void
    {
        Shape::valid(is_string($name) && isset(self::BANK[$name]) && $name !== 'city');
    }
}
