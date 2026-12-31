<?php

namespace Webkul\Sales\Repositories;

use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Webkul\Core\Eloquent\Repository;

class ShipmentItemRepository extends Repository
{
    /**
     * Specify Model class name
     */
    public function model(): string
    {
        return 'Webkul\Sales\Contracts\ShipmentItem';
    }

    /**
     * @param  array  $data
     * @return void
     */
    public function updateProductInventory($data)
    {
        if (! $data['product']) {
            return;
        }

        if (! $data['product']->manage_stock) {
            return;
        }

        $orderedInventory = $data['product']->ordered_inventories()
            ->where('channel_id', $data['shipment']->order->channel->id)
            ->lockForUpdate()
            ->first();

        if ($orderedInventory) {
            if (($orderedQty = $orderedInventory->qty - $data['qty']) < 0) {
                $orderedQty = 0;
            }

            $orderedInventory->update(['qty' => $orderedQty]);
        }

        $inventory = $data['product']->inventories()
            ->where('vendor_id', $data['vendor_id'])
            ->where('inventory_source_id', $data['shipment']->inventory_source_id)
            ->lockForUpdate()
            ->first();

        if (! $inventory || $inventory->qty < $data['qty']) {
            throw ValidationException::withMessages(['shipment.items' => trans('admin::app.sales.shipments.create.quantity-invalid')]);
        }

        $inventory->update(['qty' => $inventory->qty - $data['qty']]);

        Event::dispatch('catalog.product.update.after', $data['product']);
    }
}
