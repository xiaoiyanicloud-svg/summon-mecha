<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Webkul\Customer\Models\Customer;
use Webkul\Shop\Http\Controllers\API\TobOrderController;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 只由已验证的本区 PC 服务调用。旧控制器、登录会话和提交签名均保持原样。 */
final class DomesticEngine extends TobOrderController
{
    private function asCustomer(?object $customer, callable $work): array
    {
        $guard = auth()->guard('customer');
        $prior = $guard->user();
        Guard::check(! $prior || $prior->id === $customer?->id, 403, 'MARKET_DENIED');
        try {
            if ($customer && ! $prior) {
                $record = Customer::query()->find($customer->id);
                Guard::check($record !== null, 401, 'AUTH_REQUIRED');
                $guard->setUser($record);
            }

            return $work();
        } catch (ValidationException) {
            throw new Guard(422, 'VALIDATION_FAILED');
        } finally {
            if (! $prior && $customer) {
                $guard->forgetUser();
            }
        }
    }

    public function calculate(?object $customer, object $market, array $input): array
    {
        return $this->asCustomer($customer, function () use ($customer, $market, $input) {
            $calculated = $this->resolveOrderCalculation(Request::create('/', 'POST', $input), false);
            Guard::check(is_array($calculated), 409, 'RECONFIRM_REQUIRED');
            Guard::check($calculated['channel']->id === $market->channel_id && $calculated['base_currency'] === 'CNY'
                && $calculated['customer']?->id === $customer?->id && ! $calculated['scene_context']
                && ! $calculated['is_custom'] && (bool) $calculated['is_skill'] === ($input['type'] === 'skill'), 409, 'QUOTE_REQUIRED');

            return $calculated;
        });
    }

    public function place(object $customer, array $data): int
    {
        Guard::check(! core()->getConfigData('emails.general.notifications.emails.general.notifications.new_order'),
            409, 'NOTIFICATION_REVIEW_REQUIRED');
        $saved = $this->asCustomer($customer, function () use ($data) {
            $response = $this->storeWithinTransaction(Request::create('/', 'POST', $data));
            Guard::check($response->isSuccessful(), 409, 'RECONFIRM_REQUIRED');

            return $response->getData(true);
        });
        Guard::check(($saved['success'] ?? false) && is_int($saved['order_id'] ?? null), 409, 'STATE_CONFLICT');

        return $saved['order_id'];
    }

    public function cancelOwned(object $customer, int $id): void
    {
        $this->asCustomer($customer, function () use ($id) {
            $response = app(\Webkul\Shop\Http\Controllers\API\OrderController::class)->cancel(Request::create('/', 'POST'), $id);
            Guard::check(($response->getData(true)['success'] ?? null) === true, 409, 'STATE_CONFLICT');

            return [];
        });
    }
}
