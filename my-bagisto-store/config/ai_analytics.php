<?php

return [
    'max_batch'      => 20,
    'retention_days' => 180,

    // 单条事件最多带多少个属性(含客户端自动附加的 app_version / platform)。
    // 前端按这个数截断，服务端也按这个数裁剪，两端口径必须一致。
    'max_properties' => 20,

    'allowed_events' => [
        'ai_page_view',
        'ai_prompt_submit',
        'ai_first_token',
        'ai_reply_done',
        'ai_reply_error',
        'ai_stop',
        'ai_retry',
        'ai_recommendation_click',
        'ai_custom_plan_click',
        'ai_copy_answer',
        'ai_history_open',
        'ai_history_search',
        'ai_voice_result',
        // AI 解决不了的问题出口：点「需要人工客服？」转客服中心。
        // 这是 AI → 人工的核心转化事件，漏登记会让它被整批拒绝。
        'ai_human_service_click',
    ],
];
