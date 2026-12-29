<?php

namespace Webkul\Shop\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Webkul\Shop\Services\Ai\AiAnalyticsIngestService;

/**
 * 小召埋点接入。
 *
 * 三处口径必须分清，否则会退回「一条脏事件卡死整条队列」的老毛病：
 *  1. 信封（`events` 是 1..max_batch 的数组）不合法 → 422，这是请求本身非法；
 *  2. 单条事件不合法（未登记事件名 / event_id 形状不对）→ 只丢弃这一条，其余照常入库，
 *     返回 200 + `rejected` 计数。埋点是观测设施，不该因为客户端版本漂移就整批失败；
 *  3. 事件名与属性裁剪的白名单仍由 config/ai_analytics.php 统一裁决，
 *     未登记事件永远不会入库，安全边界不变。
 *
 * 「未登记事件名」以前走 422，结果是前端队列重试同一批直到永久阻塞：
 * 校验错误重发多少次都一样，只会把后面所有合法事件一起堵死。
 */
class AiAnalyticsController extends APIController
{
    public function __construct(private readonly AiAnalyticsIngestService $analytics) {}

    public function store(Request $request): JsonResponse
    {
        $maxBatch = (int) config('ai_analytics.max_batch', 20);

        $envelope = Validator::make($request->all(), [
            'events' => ['required', 'array', 'min:1', 'max:'.$maxBatch],
        ]);

        if ($envelope->fails()) {
            return $this->reject(
                ApiErrorCode::VALIDATION_ERROR,
                '埋点参数不合法。',
                ['errors' => $envelope->errors()->toArray()],
            );
        }

        $allowed = array_flip((array) config('ai_analytics.allowed_events', []));

        $valid = [];
        $rejected = [];

        foreach ((array) $request->input('events', []) as $event) {
            $reason = $this->rejectionReason($event, $allowed);

            if ($reason !== null) {
                $rejected[] = $reason;

                continue;
            }

            $valid[] = $event;
        }

        $customerId = auth()->guard('customer')->id();
        $guestKey = trim((string) $request->header('X-Guest-Key', ''));

        $accepted = $valid === [] ? 0 : $this->analytics->ingest(
            $customerId ? (int) $customerId : null,
            $guestKey !== '' ? mb_substr($guestKey, 0, 128) : null,
            $valid,
        );

        if ($rejected !== []) {
            $this->logRejected($rejected);
        }

        return response()->json([
            'success'  => true,
            'accepted' => $accepted,
            'rejected' => count($rejected),
        ])->header('Cache-Control', 'no-store, max-age=0');
    }

    /**
     * 单条事件的丢弃原因；返回 null 表示可入库。
     *
     * @param  mixed  $event
     * @param  array<string, int>  $allowed
     */
    private function rejectionReason($event, array $allowed): ?string
    {
        if (! is_array($event)) {
            return 'not_array';
        }

        $name = (string) ($event['event_name'] ?? '');

        if (! isset($allowed[$name])) {
            return 'unknown_event:'.mb_substr($name !== '' ? $name : '(empty)', 0, 64);
        }

        $eventId = (string) ($event['event_id'] ?? '');

        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $eventId) !== 1) {
            return 'bad_event_id:'.$name;
        }

        if (! is_string($event['occurred_at'] ?? null)) {
            return 'bad_occurred_at:'.$name;
        }

        return null;
    }

    /**
     * 被丢弃的事件要留痕，否则「前端改了个事件名」这种漂移在线上是静默的。
     * 同一种原因 5 分钟内只记一次，避免刷日志。
     *
     * @param  array<int, string>  $reasons
     */
    private function logRejected(array $reasons): void
    {
        $total = count($reasons);
        $reasons = array_values(array_unique($reasons));
        $key = 'ai_analytics:rejected:'.md5(implode('|', $reasons));

        if (! Cache::add($key, 1, now()->addMinutes(5))) {
            return;
        }

        Log::warning('ai_analytics.rejected_events', [
            'rejected' => $total,
            'reasons'  => $reasons,
        ]);
    }
}
