<?php

namespace Webkul\Sales\Repositories;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Webkul\Core\Eloquent\Repository;
use Webkul\Sales\Models\Order;
use Webkul\Sales\Models\OrderAddress;

class ShipmentRepository extends Repository
{
    /**
     * Create a new repository instance.
     *
     * @return void
     */
    public function __construct(
        protected OrderRepository $orderRepository,
        protected OrderItemRepository $orderItemRepository,
        protected ShipmentItemRepository $shipmentItemRepository,
        Container $container
    ) {
        parent::__construct($container);
    }

    /**
     * Specify model class name.
     */
    public function model(): string
    {
        return 'Webkul\Sales\Contracts\Shipment';
    }

    /**
     * Create.
     *
     * @param  string  $orderState
     * @return \Webkul\Sales\Contracts\Shipment
     */
    public function create(array $data, $orderState = null)
    {
        DB::beginTransaction();

        try {
            $order = $this->orderRepository->getModel()->newQuery()->lockForUpdate()->findOrFail($data['order_id']);

            $items = $order->items()->lockForUpdate()->get()->keyBy('id');
            $order->setRelation('items', $items->values());
            if (! $order->canShip() || $order->status === Order::STATUS_CANCELED || empty($data['shipment']['items'])) {
                throw ValidationException::withMessages(['shipment' => trans('admin::app.sales.shipments.create.order-error')]);
            }

            // The form can be stale by the time the order lock is acquired.
            foreach ($data['shipment']['items'] as $itemId => $bySource) {
                $item = $items->get($itemId);
                $qty = $bySource[$data['shipment']['source']] ?? null;
                if (! $item || ! is_numeric($qty) || $qty <= 0 || $qty > $item->qty_to_ship) {
                    throw ValidationException::withMessages(['shipment.items' => trans('admin::app.sales.shipments.create.quantity-invalid')]);
                }
            }

            $address = $this->shippingAddress($order);

            Event::dispatch('sales.shipment.save.before', $data);

            $shipment = $this->model->create([
                'order_id'            => $order->id,
                'total_qty'           => 0,
                'total_weight'        => 0,
                'carrier_title'       => $data['shipment']['carrier_title'],
                'track_number'        => $data['shipment']['track_number'],
                'customer_id'         => $order->customer_id,
                'customer_type'       => $order->customer_type,
                'order_address_id'    => $address->id,
                'inventory_source_id' => $data['shipment']['source'],
            ]);

            $totalQty = $totalWeight = 0;

            foreach ($data['shipment']['items'] as $itemId => $inventorySource) {
                $qty = $inventorySource[$data['shipment']['source']];

                $orderItem = $items->get($itemId);

                $totalQty += $qty;

                $totalWeight += $orderItem->weight * $qty;

                $this->shipmentItemRepository->create([
                    'shipment_id'         => $shipment->id,
                    'order_item_id'       => $orderItem->id,
                    'name'                => $orderItem->name,
                    'sku'                 => $orderItem->getTypeInstance()->getOrderedItem($orderItem)->sku,
                    'qty'                 => $qty,
                    'weight'              => $orderItem->weight * $qty,
                    'price'               => $orderItem->price,
                    'price_incl_tax'      => $orderItem->price_incl_tax,
                    'base_price'          => $orderItem->base_price,
                    'base_price_incl_tax' => $orderItem->base_price_incl_tax,
                    'total'               => $orderItem->price * $qty,
                    'base_total'          => $orderItem->base_price * $qty,
                    'product_id'          => $orderItem->product_id,
                    'product_type'        => $orderItem->product_type,
                    'additional'          => $orderItem->additional,
                ]);

                if ($orderItem->getTypeInstance()->isComposite()) {
                    foreach ($orderItem->children as $child) {
                        if (! $child->qty_ordered) {
                            $finalQty = $qty;
                        } else {
                            $finalQty = ($child->qty_ordered / $orderItem->qty_ordered) * $qty;
                        }

                        $this->shipmentItemRepository->updateProductInventory([
                            'shipment'  => $shipment,
                            'product'   => $child->product,
                            'qty'       => $finalQty,
                            'vendor_id' => $data['vendor_id'] ?? 0,
                        ]);

                        $this->orderItemRepository->update(['qty_shipped' => $child->qty_shipped + $finalQty], $child->id);
                    }
                } else {
                    $this->shipmentItemRepository->updateProductInventory([
                        'shipment'  => $shipment,
                        'product'   => $orderItem->product,
                        'qty'       => $qty,
                        'vendor_id' => $data['vendor_id'] ?? 0,
                    ]);
                }

                $this->orderItemRepository->update(['qty_shipped' => $orderItem->qty_shipped + $qty], $orderItem->id);
            }

            $shipment->update([
                'total_qty'             => $totalQty,
                'total_weight'          => $totalWeight,
                'inventory_source_name' => $shipment->inventory_source->name,
            ]);

            if (isset($orderState)) {
                $this->orderRepository->updateOrderStatus($order, $orderState);
            } elseif ($order->hasOpenInvoice()) {
                $this->orderRepository->updateOrderStatus($order, Order::STATUS_PENDING_PAYMENT);
            } else {
                $this->orderRepository->updateOrderStatus($order);
            }

            Event::dispatch('sales.shipment.save.after', $shipment);
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        DB::commit();

        return $shipment;
    }

    private function shippingAddress(Order $order): OrderAddress
    {
        $addresses = $order->addresses()->orderBy('id')->lockForUpdate()->get();
        $shipping = $addresses->where('address_type', OrderAddress::ADDRESS_TYPE_SHIPPING);
        if ($shipping->count() === 1) {
            return $shipping->first();
        }

        // Older Tob orders saved shipping first, then an identical billing row.
        // Only this exact pair can be recovered without guessing the destination.
        $first = $addresses->first();
        $ignore = array_flip(['id', 'created_at', 'updated_at']);
        if ($shipping->isEmpty() && $addresses->count() === 2
            && in_array($order->order_type, ['buy', 'rent', 'plan'], true)
            && $order->shipping_method === '' && $order->payment?->method === 'cashondelivery'
            && $first->address_type === OrderAddress::ADDRESS_TYPE_BILLING
            && ($first->customer_id === null || $first->customer_id === $order->customer_id)
            && $first->email === $order->customer_email
            && filled($first->address ?? $first->address1) && filled($first->city) && filled($first->phone)
            && array_diff_key($first->getAttributes(), $ignore) === array_diff_key($addresses->last()->getAttributes(), $ignore)
        ) {
            $first->address_type = OrderAddress::ADDRESS_TYPE_SHIPPING;
            $first->saveOrFail();
            $order->setRelation('addresses', $addresses);

            return $first;
        }

        throw ValidationException::withMessages(['shipment' => trans('admin::app.sales.orders.create.check-shipping-address')]);
    }
}
