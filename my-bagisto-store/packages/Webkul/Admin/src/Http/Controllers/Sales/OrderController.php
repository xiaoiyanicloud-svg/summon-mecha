<?php

namespace Webkul\Admin\Http\Controllers\Sales;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Webkul\Admin\DataGrids\Sales\OrderDataGrid;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Http\Resources\AddressResource;
use Webkul\Admin\Http\Resources\CartResource;
use Webkul\Checkout\Facades\Cart;
use Webkul\Checkout\Repositories\CartRepository;
use Webkul\Customer\Repositories\CustomerGroupRepository;
use Webkul\Sales\Repositories\OrderCommentRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;
use Webkul\Shop\Services\Merchant\OrderFunds;

class OrderController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected OrderRepository $orderRepository,
        protected OrderCommentRepository $orderCommentRepository,
        protected CartRepository $cartRepository,
        protected CustomerGroupRepository $customerGroupRepository,
    ) {}

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\View\View
     */
    public function index()
    {
        if (request()->ajax()) {
            return datagrid(OrderDataGrid::class)->process();
        }

        $groups = $this->customerGroupRepository->findWhere([['code', '<>', 'guest']]);

        return view('admin::sales.orders.index', compact('groups'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\View\View
     */
    public function create(int $cartId)
    {
        $cart = $this->cartRepository->find($cartId);

        if (! $cart) {
            return redirect()->route('admin.sales.orders.index');
        }

        $addresses = AddressResource::collection($cart->customer->addresses);

        $cart = new CartResource($cart);

        return view('admin::sales.orders.create', compact('cart', 'addresses'));
    }

    /**
     * Store order
     */
    public function store(int $cartId)
    {
        $cart = $this->cartRepository->findOrFail($cartId);

        Cart::setCart($cart);

        if (Cart::hasError()) {
            return response()->json([
                'message' => trans('admin::app.sales.orders.create.error'),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        Cart::collectTotals();

        try {
            $this->validateOrder();
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);
        }

        $cart = Cart::getCart();

        if (! in_array($cart->payment->method, ['cashondelivery', 'moneytransfer'])) {
            return response()->json([
                'message' => trans('admin::app.sales.orders.create.payment-not-supported'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $data = (new OrderResource($cart))->jsonSerialize();

        $order = $this->orderRepository->create($data);

        Cart::removeCart($cart);

        session()->flash('order', trans('admin::app.sales.orders.create.order-placed-success'));

        return new JsonResource([
            'redirect'     => true,
            'redirect_url' => route('admin.sales.orders.view', $order->id),
        ]);
    }

    /**
     * Show the view for the specified resource.
     *
     * @return \Illuminate\View\View
     */
    public function view(int $id)
    {
        $order = $this->orderRepository->findOrFail($id);

        return view('admin::sales.orders.view', compact('order'));
    }

    /**
     * Reorder action for the specified resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function reorder(int $id)
    {
        $order = $this->orderRepository->findOrFail($id);

        $cart = Cart::createCart([
            'customer'  => $order->customer,
            'is_active' => false,
        ]);

        Cart::setCart($cart);

        foreach ($order->items as $item) {
            try {
                Cart::addProduct($item->product, $item->additional);
            } catch (\Exception $e) {
                // do nothing
            }
        }

        return redirect()->route('admin.sales.orders.create', $cart->id);
    }

    private function cashier(): int
    {
        $actor = (int) auth()->guard('admin')->id();
        abort_unless($actor && bouncer()->hasPermission('sales.transactions')
            && bouncer()->hasPermission('sales.refunds.create'), 403);

        return $actor;
    }

    public function funds()
    {
        $actor = $this->cashier();
        $records = DB::table('merchant_cash_records')->orderByRaw("state = 'pending' DESC")->latest('id')->paginate(30);

        return view('admin::sales.orders.funds', ['records' => $records, 'actor' => $actor, 'labels' => OrderFunds::LABELS]);
    }

    public function approvePrice()
    {
        $actor = $this->cashier();
        $data = request()->validate([
            'approval_ref' => 'required|string|max:80|unique:merchant_price_approvals',
            'customer_id' => 'required|integer|exists:customers,id',
            'sku_id' => 'required|integer|exists:merchant_product_skus,id',
            'mode' => 'required|in:buy,rent',
            'qty' => 'required|integer|between:1,999',
            'days' => 'required|integer|between:1,3650',
            'unit_cents' => 'required|integer|between:1,1000000000',
            'expires_at' => 'required|date|after:now',
        ]);
        $version = DB::transaction(function () use ($data, $actor) {
            $sku = DB::table('merchant_product_skus')->where('id', $data['sku_id'])->where('status', 'active')->lockForUpdate()->firstOrFail();
            $data['expires_at'] = \Illuminate\Support\Carbon::parse($data['expires_at'])->setTimezone(config('app.timezone'))->toDateTimeString();
            if ($data['mode'] === 'buy') {
                $data['days'] = 1;
            }

            return DB::table('merchant_price_approvals')->insertGetId($data + [
                'approved_by' => $actor, 'product_id' => $sku->product_id, 'created_at' => now(),
            ]);
        });

        return request()->expectsJson() ? response()->json(['version' => $version])
            : back()->with('success', "已登记议价审批版本 #{$version}，客户可用审批编号确认。");
    }

    public function registerContract()
    {
        $actor = $this->cashier();
        $data = request()->validate([
            'line_id' => 'required|integer|min:1', 'contract_no' => 'required|string|max:64',
            'signed_at' => 'required|date|before_or_equal:now',
        ]);
        DB::transaction(function () use ($data, $actor) {
            $line = \Webkul\Shop\Models\MerchantOrder::whereKey($data['line_id'])->lockForUpdate()->firstOrFail();
            if ($line->fulfillment_type !== 'rental' || $line->status === 'cancelled' || $line->contract_signed_at) {
                throw \Illuminate\Validation\ValidationException::withMessages(['contract_no' => '请核对租赁单或原签约记录。']);
            }
            $line->contract_status = 'signed';
            $line->contract_signed_at = \Illuminate\Support\Carbon::parse($data['signed_at'])->setTimezone(config('app.timezone'));
            $line->contract_no = $data['contract_no'];
            $line->save();
            app(\Webkul\Shop\Services\Ops\OperationLogger::class)->logOrFail('admin', $actor, 'contract.record', 'merchant_order', $line->id);
        });

        return request()->expectsJson() ? response()->json(['success' => true]) : back()->with('success', '已登记签约，收款另行核对。');
    }

    public function confirmOfflinePayment(?int $id = null)
    {
        $actor = $this->cashier();
        if ($id !== null) {
            request()->merge(['subject_id' => $id, 'kind' => 'order']);
        }
        $data = request()->validate([
            'kind' => ['required', \Illuminate\Validation\Rule::in(array_keys(OrderFunds::LABELS))],
            'subject_id' => 'required|integer|min:1',
            'payment_ref' => 'required|string|max:120',
            'amount_cents' => 'required|integer|min:1',
            'occurred_at' => 'required|date|before_or_equal:now',
        ]);
        $data['occurred_at'] = \Illuminate\Support\Carbon::parse($data['occurred_at'])->setTimezone(config('app.timezone'))->toDateTimeString();

        return $this->cashResult(fn () => app(OrderFunds::class)->record($data['kind'], $data['subject_id'], $data, $actor));
    }

    public function reviewFunds(int $id)
    {
        $actor = $this->cashier();
        request()->validate(['decision' => 'required|in:approve,reject']);

        return $this->cashResult(function () use ($actor, $id) {
            app(OrderFunds::class)->review($id, request('decision') === 'approve', $actor);

            return $id;
        });
    }

    private function cashResult(\Closure $action)
    {
        try {
            $id = $action();
        } catch (\RuntimeException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }
            throw \Illuminate\Validation\ValidationException::withMessages(['payment_ref' => $e->getMessage()]);
        }
        $record = DB::table('merchant_cash_records')->find($id);
        if (request()->expectsJson()) {
            return response()->json(['success' => true, 'data' => ['id' => $id, 'state' => $record->state]]);
        }

        return redirect()->route('admin.sales.orders.funds')->with('success', "凭证 #{$id} 已处理，请核对列表状态。");
    }

    /**
     * Cancel action for the specified resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function cancel(int $id)
    {
        $result = DB::transaction(function () use ($id) {
            DB::table('orders')->where('id', $id)->lockForUpdate()->firstOrFail();
            if (DB::table('merchant_orders')->where('bagisto_order_id', $id)->exists()
                || DB::table('merchant_cash_records')->where('active_key', 'order:'.$id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'order' => '该订单已关联商家履约或线下流水，请通过买家取消或履约售后流程处理。',
                ]);
            }

            return $this->orderRepository->cancel($id);
        }, 3);

        if ($result) {
            session()->flash('success', trans('admin::app.sales.orders.view.cancel-success'));
        } else {
            session()->flash('error', trans('admin::app.sales.orders.view.create-error'));
        }

        return redirect()->route('admin.sales.orders.view', $id);
    }

    /**
     * Add comment to the order
     *
     * @return \Illuminate\Http\Response
     */
    public function comment(int $id)
    {
        $validatedData = $this->validate(request(), [
            'comment'           => 'required',
            'customer_notified' => 'sometimes|sometimes',
        ]);

        $validatedData['order_id'] = $id;

        Event::dispatch('sales.order.comment.create.before');

        $comment = $this->orderCommentRepository->create($validatedData);

        Event::dispatch('sales.order.comment.create.after', $comment);

        session()->flash('success', trans('admin::app.sales.orders.view.comment-success'));

        return redirect()->route('admin.sales.orders.view', $id);
    }

    /**
     * Result of search product.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function search()
    {
        $orders = $this->orderRepository->scopeQuery(function ($query) {
            return $query->where('customer_email', 'like', '%'.urldecode(request()->input('query')).'%')
                ->orWhere('status', 'like', '%'.urldecode(request()->input('query')).'%')
                ->orWhere(DB::raw('CONCAT('.DB::getTablePrefix().'customer_first_name, " ", '.DB::getTablePrefix().'customer_last_name)'), 'like', '%'.urldecode(request()->input('query')).'%')
                ->orWhere('increment_id', request()->input('query'))
                ->orderBy('created_at', 'desc');
        })->paginate(10);

        foreach ($orders as $key => $order) {
            $orders[$key]['formatted_created_at'] = core()->formatDate($order->created_at, 'd M Y');

            $orders[$key]['status_label'] = $order->status_label;

            $orders[$key]['customer_full_name'] = $order->customer_full_name;
        }

        return response()->json($orders);
    }

    /**
     * Validate order before creation.
     *
     * @return void|\Exception
     */
    public function validateOrder()
    {
        $cart = Cart::getCart();

        if (! Cart::haveMinimumOrderAmount()) {
            throw new \Exception(trans('admin::app.sales.orders.create.minimum-order-error', [
                'amount' => core()->formatPrice(core()->getConfigData('sales.order_settings.minimum_order.minimum_order_amount') ?: 0),
            ]));
        }

        if (
            $cart->haveStockableItems()
            && ! $cart->shipping_address
        ) {
            throw new \Exception(trans('admin::app.sales.orders.create.check-shipping-address'));
        }

        if (! $cart->billing_address) {
            throw new \Exception(trans('admin::app.sales.orders.create.check-billing-address'));
        }

        if (
            $cart->haveStockableItems()
            && ! $cart->selected_shipping_rate
        ) {
            throw new \Exception(trans('admin::app.sales.orders.create.specify-shipping-method'));
        }

        if (! $cart->payment) {
            throw new \Exception(trans('admin::app.sales.orders.create.specify-payment-method'));
        }
    }
}
