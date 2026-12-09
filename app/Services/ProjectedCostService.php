<?php

namespace App\Services;

use App\Enums\PurchaseOrderStatus;
use App\Models\ProductStock;
use App\Models\PurchaseOrder;
use Illuminate\Support\Collection;

// Projected HPP: the stock on hand at its moving average cost, plus what open POs still have to deliver,
// valued the way the goods receipt will value it. Read-only: nothing here touches stock, batches or journals.
class ProjectedCostService
{
    // What open POs still have to deliver, one row per PO line with a remaining quantity.
    // unit_cost follows finalizeGoodsReceipt: price after line discount, minus the PO header discount,
    // plus the PO's inventory costs shared by quantity over the whole PO.
    public function fetchIncomingLines(int $companyID, array $productIDs = [], ?int $warehouseID = null, ?int $excludePurchaseOrderID = null): Collection
    {
        $purchaseOrders = PurchaseOrder::with([
            'items:id,purchase_order_id,product_id,quantity,received_quantity,total_amount',
            'costs:id,purchase_order_id,amount,is_inventory_cost',
        ])
            ->select('id', 'company_id', 'warehouse_id', 'number', 'order_date', 'discount_percentage')
            ->where('company_id', $companyID)
            ->where('status', PurchaseOrderStatus::OPEN->value)
            ->when($warehouseID, fn($query) => $query->where('warehouse_id', $warehouseID))
            ->when($excludePurchaseOrderID, fn($query) => $query->where('id', '!=', $excludePurchaseOrderID))
            ->when(!empty($productIDs), fn($query) => $query->whereHas('items', fn($query) => $query->whereIn('product_id', $productIDs)))
            ->orderBy('order_date')
            ->get();

        $lines = collect();
        foreach ($purchaseOrders as $purchaseOrder) {
            $totalQty = (float) $purchaseOrder->items->sum('quantity');
            $inventoryCostPerUnit = $totalQty > 0
                ? (float) $purchaseOrder->costs->where('is_inventory_cost', true)->sum('amount') / $totalQty
                : 0;
            $headerFactor = 1 - (float) $purchaseOrder->discount_percentage / 100;

            foreach ($purchaseOrder->items as $item) {
                $quantity = (float) $item->quantity;
                $remaining = $quantity - (float) $item->received_quantity;
                if ($remaining <= 0 || (!empty($productIDs) && !in_array($item->product_id, $productIDs))) {
                    continue;
                }

                $lines->push([
                    'purchase_order_id' => $purchaseOrder->id,
                    'purchase_order_number' => $purchaseOrder->number,
                    'order_date' => $purchaseOrder->order_date,
                    'warehouse_id' => $purchaseOrder->warehouse_id,
                    'product_id' => $item->product_id,
                    'remaining_quantity' => $remaining,
                    'unit_cost' => ((float) $item->total_amount / $quantity) * $headerFactor + $inventoryCostPerUnit,
                ]);
            }
        }

        return $lines;
    }

    // Per product and warehouse: on hand qty/value and incoming qty/value, with the projected unit cost.
    // Keyed "productID-warehouseID". A warehouse with only incoming stock still gets a row.
    public function fetchProjectionByWarehouse(int $companyID, array $productIDs = [], ?int $warehouseID = null, ?int $excludePurchaseOrderID = null): Collection
    {
        $rows = collect();

        ProductStock::select('product_id', 'warehouse_id', 'quantity', 'average_unit_cost')
            ->where('company_id', $companyID)
            ->where('quantity', '>', 0)
            ->when(!empty($productIDs), fn($query) => $query->whereIn('product_id', $productIDs))
            ->when($warehouseID, fn($query) => $query->where('warehouse_id', $warehouseID))
            ->get()
            ->each(function ($stock) use ($rows) {
                $row = $this->emptyRow($stock->product_id, $stock->warehouse_id);
                $row['on_hand_quantity'] = (float) $stock->quantity;
                $row['on_hand_value'] = (float) $stock->quantity * (float) $stock->average_unit_cost;
                $rows->put($stock->product_id . '-' . $stock->warehouse_id, $row);
            });

        foreach ($this->fetchIncomingLines($companyID, $productIDs, $warehouseID, $excludePurchaseOrderID) as $line) {
            $key = $line['product_id'] . '-' . $line['warehouse_id'];
            $row = $rows->get($key, $this->emptyRow($line['product_id'], $line['warehouse_id']));
            $row['incoming_quantity'] += $line['remaining_quantity'];
            $row['incoming_value'] += $line['remaining_quantity'] * $line['unit_cost'];
            $rows->put($key, $row);
        }

        return $rows->map(fn($row) => $this->withUnitCosts($row));
    }

    // The same figures added up over every warehouse, keyed by product ID
    public function fetchProjectionByProduct(int $companyID, array $productIDs = []): Collection
    {
        return $this->fetchProjectionByWarehouse($companyID, $productIDs)
            ->groupBy('product_id')
            ->map(function (Collection $rows, $productID) {
                $total = $this->emptyRow((int) $productID, null);
                foreach (['on_hand_quantity', 'on_hand_value', 'incoming_quantity', 'incoming_value'] as $field) {
                    $total[$field] = $rows->sum($field);
                }

                return $this->withUnitCosts($total);
            });
    }

    private function emptyRow(int $productID, ?int $warehouseID): array
    {
        return [
            'product_id' => $productID,
            'warehouse_id' => $warehouseID,
            'on_hand_quantity' => 0.0,
            'on_hand_value' => 0.0,
            'incoming_quantity' => 0.0,
            'incoming_value' => 0.0,
        ];
    }

    private function withUnitCosts(array $row): array
    {
        $projectedQuantity = $row['on_hand_quantity'] + $row['incoming_quantity'];
        $row['average_unit_cost'] = $row['on_hand_quantity'] > 0 ? $row['on_hand_value'] / $row['on_hand_quantity'] : 0;
        $row['incoming_unit_cost'] = $row['incoming_quantity'] > 0 ? $row['incoming_value'] / $row['incoming_quantity'] : 0;
        $row['projected_unit_cost'] = $projectedQuantity > 0
            ? ($row['on_hand_value'] + $row['incoming_value']) / $projectedQuantity
            : 0;

        return $row;
    }
}
