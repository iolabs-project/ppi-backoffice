<?php

namespace App\Services;

use App\Enums\DeliveryOrderStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryTransactionTypeEnum;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\GoodsReceipt;
use App\Models\ProductBatch;
use App\Models\ProductBatchStock;
use App\Models\ProductStock;
use App\Models\InventoryTransaction;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\SalesInvoiceItem;
use App\Models\StockAdjustment;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    private JournalService $journalService;
    public function __construct(JournalService $journalService)
    {
        $this->journalService = $journalService;
    }
    public function fetchInventoryStock(int $companyID, int | null $warehouseID = null, array $productIDs = []): Collection
    {
        $data = ProductStock::with([
            'product:id,code,name,unit_id',
            'product.unit:id,name,symbol',
            'warehouse:id,name',
        ])
            ->select(
                'id',
                'company_id',
                'product_id',
                'warehouse_id',
                'quantity',
                'reserved_quantity',
                'average_unit_cost'
            )
            ->where('company_id', $companyID)
            ->when($warehouseID, function ($query) use ($warehouseID) {
                $query->where('warehouse_id', $warehouseID);
            })
            ->whereRaw('quantity - reserved_quantity > 0')
            ->whereHas('product', function ($query) {
                $query->whereNull('deleted_at');
            })
            ->when(!empty($productIDs), function ($query) use ($productIDs) {
                $query->whereIn('product_id', $productIDs);
            })
            ->get();

        return $data;
    }

    public function fetchInventoryStockTableData(int $companyID, int $perPage, int | null $warehouseID = null, array $productIDs = [], string | null $search = null): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $data = ProductStock::with([
            'product:id,code,name,unit_id',
            'product.unit:id,name,symbol',
            'warehouse:id,name',
        ])
            ->select(
                'id',
                'company_id',
                'product_id',
                'warehouse_id',
                'quantity',
                'reserved_quantity',
                'average_unit_cost'
            )
            ->where('company_id', $companyID)
            ->when($warehouseID, function ($query) use ($warehouseID) {
                $query->where('warehouse_id', $warehouseID);
            })
            ->whereRaw('quantity - reserved_quantity > 0')
            ->whereHas('product', function ($query) {
                $query->whereNull('deleted_at');
            })
            ->when(!empty($productIDs), function ($query) use ($productIDs) {
                $query->whereIn('product_id', $productIDs);
            })
            ->when($search !== null, function ($query) use ($search) {
                $query->whereHas('product', function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->paginate($perPage);

        return $data;
    }

    // Stock per product across every warehouse, unit cost weighted by quantity
    public function fetchStockSummaryTableData(int $companyID, int $perPage, string | null $search = null): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $data = $this->buildStockSummaryQuery($companyID)
            ->selectRaw('product_stocks.product_id')
            ->selectRaw('COUNT(product_stocks.warehouse_id) as warehouse_count')
            ->selectRaw('SUM(product_stocks.quantity) as quantity')
            ->selectRaw('SUM(product_stocks.reserved_quantity) as reserved_quantity')
            ->selectRaw('SUM(product_stocks.quantity * product_stocks.average_unit_cost) as total_value')
            ->when($search !== null && $search !== '', function ($query) use ($search) {
                $query->whereHas('product', function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->with([
                'product:id,code,name,unit_id',
                'product.unit:id,name,symbol',
            ])
            ->groupBy('product_stocks.product_id')
            ->orderBy('product_stocks.product_id')
            ->paginate($perPage);

        $warehouses = $this->buildStockSummaryQuery($companyID)
            ->with('warehouse:id,name,code')
            ->select('id', 'product_id', 'warehouse_id', 'quantity', 'reserved_quantity', 'average_unit_cost')
            ->whereIn('product_id', $data->getCollection()->pluck('product_id'))
            ->orderBy('warehouse_id')
            ->get()
            ->groupBy('product_id');

        // Open POs still to arrive, so each row can show its projected HPP next to the current one
        $projection = app(ProjectedCostService::class)
            ->fetchProjectionByWarehouse($companyID, $data->getCollection()->pluck('product_id')->all());
        $incomingWarehouses = Warehouse::select('id', 'name', 'code')
            ->whereIn('id', $projection->pluck('warehouse_id')->unique())
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('id');

        $data->getCollection()->transform(function ($row) use ($warehouses, $projection, $incomingWarehouses) {
            $quantity = (float) $row->quantity;
            $totalValue = (float) $row->total_value;

            $warehouseRows = $warehouses->get($row->product_id, collect())->map(function ($stock) use ($projection) {
                $projected = $projection->get($stock->product_id . '-' . $stock->warehouse_id);

                return [
                    'id' => $stock->id,
                    'warehouse' => $stock->warehouse,
                    'quantity' => $stock->quantity,
                    'reserved_quantity' => $stock->reserved_quantity,
                    'available_quantity' => $stock->available_quantity,
                    'average_unit_cost' => $stock->average_unit_cost,
                    'total_value' => $stock->quantity * $stock->average_unit_cost,
                    'incoming_quantity' => $projected['incoming_quantity'] ?? 0,
                    'projected_unit_cost' => $projected['projected_unit_cost'] ?? $stock->average_unit_cost,
                ];
            });

            // Warehouses with nothing on hand yet but an open PO on the way
            $stockedWarehouseIDs = $warehouses->get($row->product_id, collect())->pluck('warehouse_id')->all();
            $projection->where('product_id', $row->product_id)
                ->filter(fn($projected) => !in_array($projected['warehouse_id'], $stockedWarehouseIDs) && $incomingWarehouses->has($projected['warehouse_id']))
                ->each(function ($projected) use ($warehouseRows, $incomingWarehouses) {
                    $warehouseRows->push([
                        'id' => 'incoming-' . $projected['warehouse_id'],
                        'warehouse' => $incomingWarehouses->get($projected['warehouse_id']),
                        'quantity' => 0,
                        'reserved_quantity' => 0,
                        'available_quantity' => 0,
                        'average_unit_cost' => 0,
                        'total_value' => 0,
                        'incoming_quantity' => $projected['incoming_quantity'],
                        'projected_unit_cost' => $projected['projected_unit_cost'],
                    ]);
                });

            $incomingQuantity = (float) $warehouseRows->sum('incoming_quantity');
            $incomingValue = (float) $projection->where('product_id', $row->product_id)
                ->filter(fn($projected) => $warehouseRows->contains(fn($w) => ($w['warehouse']->id ?? null) === $projected['warehouse_id']))
                ->sum('incoming_value');

            return [
                'id' => $row->product_id,
                'product' => $row->product,
                'warehouse_count' => (int) $row->warehouse_count,
                'quantity' => $quantity,
                'reserved_quantity' => (float) $row->reserved_quantity,
                'available_quantity' => $quantity - (float) $row->reserved_quantity,
                'average_unit_cost' => $quantity > 0 ? $totalValue / $quantity : 0,
                'total_value' => $totalValue,
                'incoming_quantity' => $incomingQuantity,
                'projected_unit_cost' => $quantity + $incomingQuantity > 0
                    ? ($totalValue + $incomingValue) / ($quantity + $incomingQuantity)
                    : 0,
                'warehouses' => $warehouseRows->values(),
            ];
        });

        return $data;
    }

    public function fetchStockSummary(int $companyID): array
    {
        $row = $this->buildStockSummaryQuery($companyID)
            ->selectRaw('COUNT(DISTINCT product_stocks.product_id) as product_count')
            ->selectRaw('COUNT(DISTINCT product_stocks.warehouse_id) as warehouse_count')
            ->selectRaw('COALESCE(SUM(product_stocks.quantity * product_stocks.average_unit_cost), 0) as total_value')
            ->first();

        return [
            'product_count' => (int) $row->product_count,
            'warehouse_count' => (int) $row->warehouse_count,
            'total_value' => (float) $row->total_value,
        ];
    }

    // On-hand stock rows of active products in active warehouses
    private function buildStockSummaryQuery(int $companyID)
    {
        return ProductStock::query()
            ->where('product_stocks.company_id', $companyID)
            ->where('product_stocks.quantity', '>', 0)
            ->whereHas('product', function ($query) {
                $query->whereNull('deleted_at');
            })
            ->whereHas('warehouse', function ($query) {
                $query->whereNull('deleted_at');
            });
    }

    public function fetchInventoryBatches(int $companyID, int | null $warehouseID = null, array $productIDs = [], bool | null $onlyAvailable = null): Collection
    {
        return $this->buildInventoryBatchStockQuery($companyID, $warehouseID, $productIDs, $onlyAvailable)
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn($stock) => $this->transformBatchStock($stock));
    }

    public function fetchInventoryBatchTableData(int $companyID, int $perPage, int | null $warehouseID = null, array $productIDs = [], bool | null $onlyAvailable = null, string | null $search = null): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return $this->buildInventoryBatchStockQuery($companyID, $warehouseID, $productIDs, $onlyAvailable)
            ->when($search !== null, function ($query) use ($search) {
                $query->whereHas('productBatch.product', function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->orderBy('id', 'asc')
            ->paginate($perPage)
            ->through(fn($stock) => $this->transformBatchStock($stock));
    }

    private function buildInventoryBatchStockQuery(int $companyID, int | null $warehouseID, array $productIDs, bool | null $onlyAvailable)
    {
        return ProductBatchStock::with([
            'productBatch:id,company_id,product_id,batch_number,initial_quantity,unit_cost',
            'productBatch.product:id,code,name,unit_id',
            'productBatch.product.unit:id,name,symbol',
            'warehouse:id,name',
        ])
            ->whereHas('productBatch', function ($query) use ($companyID, $productIDs) {
                $query->where('company_id', $companyID)
                    ->whereHas('product', function ($query) {
                        $query->whereNull('deleted_at');
                    })
                    ->when(!empty($productIDs), function ($query) use ($productIDs) {
                        $query->whereIn('product_id', $productIDs);
                    });
            })
            ->when($warehouseID !== null, function ($query) use ($warehouseID) {
                $query->where('warehouse_id', $warehouseID);
            })
            ->when($onlyAvailable !== null, function ($query) use ($onlyAvailable) {
                if ($onlyAvailable) {
                    $query->whereColumn('quantity', '>', 'reserved_quantity');
                } else {
                    $query->whereColumn('quantity', '<=', 'reserved_quantity');
                }
            });
    }

    private function transformBatchStock(ProductBatchStock $stock): array
    {
        return [
            'id' => $stock->product_batch_id,
            'company_id' => $stock->productBatch->company_id,
            'warehouse_id' => $stock->warehouse_id,
            'product_id' => $stock->productBatch->product_id,
            'batch_number' => $stock->productBatch->batch_number,
            'initial_quantity' => $stock->productBatch->initial_quantity,
            'quantity' => $stock->quantity,
            'reserved_quantity' => $stock->reserved_quantity,
            'available_quantity' => $stock->available_quantity,
            'unit_cost' => $stock->productBatch->unit_cost,
            'product' => $stock->productBatch->product,
            'warehouse' => $stock->warehouse,
        ];
    }

    public function receiveInventoryFromGR(GoodsReceipt $goodsReceipt, GoodsReceiptItem $goodsReceiptItem): ProductBatch
    {
        $productBatch = ProductBatch::create([
            'company_id' => $goodsReceipt->company_id,
            'product_id' => $goodsReceiptItem->product_id,
            'goods_receipt_item_id' => $goodsReceiptItem->id,
            'batch_number' => $goodsReceiptItem->batch_number,
            'initial_quantity' => $goodsReceiptItem->received_quantity,
            'unit_cost' => $goodsReceiptItem->unit_cost,
        ]);

        ProductBatchStock::create([
            'product_batch_id' => $productBatch->id,
            'warehouse_id' => $goodsReceipt->warehouse_id,
            'quantity' => $goodsReceiptItem->received_quantity,
            'reserved_quantity' => 0,
        ]);

        // $this->insertInventoryTransactionFromGR(goodsReceipt: $goodsReceipt, goodsReceiptItem: $goodsReceiptItem, batch: $productBatch);
        $this->insertInventoryTransaction(
            companyID: $goodsReceipt->company_id,
            warehouseID: $goodsReceipt->warehouse_id,
            productID: $goodsReceiptItem->product_id,
            productBatchID: $productBatch->id,
            type: InventoryTransactionTypeEnum::PURCHASE->value,
            direction: 1,
            quantity: $goodsReceiptItem->received_quantity,
            unitCost: $goodsReceiptItem->unit_cost,
            referenceType: GoodsReceipt::class,
            referenceID: $goodsReceipt->id,
            transactionDate: now(),
            note: 'Penerimaan Barang dari GR #' . $goodsReceipt->number,
        );
        $this->recalculateMovingAverageCost(companyID: $goodsReceipt->company_id, productID: $goodsReceiptItem->product_id, warehouseID: $goodsReceipt->warehouse_id);

        return $productBatch;
    }
    public function issueInventoryFromDO(DeliveryOrder $deliveryOrder, int $productID, int $productBatchID, float $quantity, ?string $batchNumberHint = null): ProductBatch
    {
        $productBatch = ProductBatch::where('id', $productBatchID)
            ->where('product_id', $productID)
            ->first();

        if (!$productBatch) {
            throw ValidationException::withMessages([
                'details' => "Batch '{$batchNumberHint}' tidak ditemukan atau bukan milik produk ini.",
            ]);
        }

        $productBatchStock = ProductBatchStock::where('product_batch_id', $productBatch->id)
            ->where('warehouse_id', $deliveryOrder->warehouse_id)
            ->lockForUpdate()
            ->first();

        $productStock = ProductStock::where('company_id', $deliveryOrder->company_id)
            ->where('warehouse_id', $deliveryOrder->warehouse_id)
            ->where('product_id', $productID)
            ->lockForUpdate()
            ->first();

        if (!$productBatchStock || $productBatchStock->available_quantity < $quantity) {
            throw ValidationException::withMessages([
                'details' => "Stok batch '{$productBatch->batch_number}' tidak mencukupi untuk mengirim {$quantity} unit.",
            ]);
        }

        $productBatchStock->decrement('quantity', $quantity);
        $productStock->decrement('quantity', $quantity);

        $this->insertInventoryTransaction(
            companyID: $deliveryOrder->company_id,
            warehouseID: $deliveryOrder->warehouse_id,
            productID: $productID,
            productBatchID: $productBatch->id,
            type: InventoryTransactionTypeEnum::SALE->value,
            direction: -1,
            quantity: $quantity,
            unitCost: $productStock->average_unit_cost,
            referenceType: DeliveryOrder::class,
            referenceID: $deliveryOrder->id,
            transactionDate: now(),
            note: 'Pengiriman Barang dari DO #' . $deliveryOrder->number,
        );

        return $productBatch;
    }

    // Puts back every batch the DO issued, at the cost it left the warehouse with
    public function returnInventoryFromDO(DeliveryOrder $deliveryOrder): void
    {
        $issues = InventoryTransaction::where('reference_type', DeliveryOrder::class)
            ->where('reference_id', $deliveryOrder->id)
            ->where('direction', -1)
            ->get();

        foreach ($issues as $issue) {
            ProductBatchStock::where('product_batch_id', $issue->product_batch_id)
                ->where('warehouse_id', $issue->warehouse_id)
                ->lockForUpdate()
                ->first()
                ->increment('quantity', $issue->quantity);

            ProductStock::where('company_id', $issue->company_id)
                ->where('warehouse_id', $issue->warehouse_id)
                ->where('product_id', $issue->product_id)
                ->lockForUpdate()
                ->first()
                ->increment('quantity', $issue->quantity);

            $this->insertInventoryTransaction(
                companyID: $issue->company_id,
                warehouseID: $issue->warehouse_id,
                productID: $issue->product_id,
                productBatchID: $issue->product_batch_id,
                type: InventoryTransactionTypeEnum::SALE->value,
                direction: 1,
                quantity: $issue->quantity,
                unitCost: $issue->unit_cost,
                referenceType: DeliveryOrder::class,
                referenceID: $deliveryOrder->id,
                transactionDate: now(),
                note: 'Pembatalan Pengiriman Barang DO #' . $deliveryOrder->number,
            );
        }
    }

    // Takes the GR batches back out; refused once any of their stock was sold, moved, adjusted or reserved
    public function removeInventoryFromGR(GoodsReceipt $goodsReceipt): void
    {
        $batches = ProductBatch::whereIn('goods_receipt_item_id', $goodsReceipt->items()->select('id'))->get();

        foreach ($batches as $batch) {
            $stocks = ProductBatchStock::where('product_batch_id', $batch->id)->lockForUpdate()->get();
            $receivedStock = $stocks->firstWhere('warehouse_id', $goodsReceipt->warehouse_id);
            $isUntouched = $receivedStock
                && (float) $receivedStock->quantity === (float) $batch->initial_quantity
                && (float) $receivedStock->reserved_quantity === 0.0
                && (float) $stocks->where('warehouse_id', '<>', $goodsReceipt->warehouse_id)->sum('quantity') === 0.0;

            if (!$isUntouched) {
                throw ValidationException::withMessages([
                    'status' => "Stok batch '{$batch->batch_number}' sudah terpakai, penerimaan barang tidak dapat dibatalkan.",
                ]);
            }
        }

        foreach ($batches as $batch) {
            if ((float) $batch->initial_quantity <= 0) {
                continue;
            }

            ProductBatchStock::where('product_batch_id', $batch->id)
                ->where('warehouse_id', $goodsReceipt->warehouse_id)
                ->update(['quantity' => 0]);

            $this->insertInventoryTransaction(
                companyID: $goodsReceipt->company_id,
                warehouseID: $goodsReceipt->warehouse_id,
                productID: $batch->product_id,
                productBatchID: $batch->id,
                type: InventoryTransactionTypeEnum::PURCHASE->value,
                direction: -1,
                quantity: $batch->initial_quantity,
                unitCost: $batch->unit_cost,
                referenceType: GoodsReceipt::class,
                referenceID: $goodsReceipt->id,
                transactionDate: now(),
                note: 'Pembatalan Penerimaan Barang GR #' . $goodsReceipt->number,
            );
            $this->recalculateMovingAverageCost(companyID: $goodsReceipt->company_id, productID: $batch->product_id, warehouseID: $goodsReceipt->warehouse_id);
        }
    }

    public function transferInventoryBetweenWarehouses(WarehouseTransfer $warehouseTransfer, int $productID, int $fromProductBatchID, int $toWarehouseID, float $quantity): array
    {
        $fromWarehouseID = $warehouseTransfer->from_warehouse_id;

        $batch = ProductBatch::where('id', $fromProductBatchID)
            ->where('product_id', $productID)
            ->first();

        if (!$batch) {
            throw ValidationException::withMessages([
                'details' => "Batch tidak ditemukan atau bukan milik produk ini.",
            ]);
        }

        $fromStock = ProductBatchStock::where('product_batch_id', $batch->id)
            ->where('warehouse_id', $fromWarehouseID)
            ->lockForUpdate()
            ->first();

        if (!$fromStock || $fromStock->available_quantity < $quantity) {
            throw ValidationException::withMessages([
                'details' => "Stok batch '{$batch->batch_number}' tidak mencukupi untuk transfer {$quantity} unit.",
            ]);
        }

        $fromStock->decrement('quantity', $quantity);

        $this->insertInventoryTransaction(
            companyID: $warehouseTransfer->company_id,
            warehouseID: $fromWarehouseID,
            productID: $productID,
            productBatchID: $batch->id,
            type: InventoryTransactionTypeEnum::TRANSFER_OUT->value,
            direction: -1,
            quantity: $quantity,
            unitCost: $batch->unit_cost,
            referenceType: WarehouseTransfer::class,
            referenceID: $warehouseTransfer->id,
            // transactionDate: $warehouseTransfer->transfer_date,
            transactionDate: now()->format('Y-m-d H:i:s'),
            note: 'Transfer keluar ke gudang lain #' . $warehouseTransfer->number,
        );

        // the same batch may already hold stock in the destination warehouse
        $toStock = ProductBatchStock::where('product_batch_id', $batch->id)
            ->where('warehouse_id', $toWarehouseID)
            ->lockForUpdate()
            ->first();

        if ($toStock) {
            $toStock->increment('quantity', $quantity);
        } else {
            ProductBatchStock::create([
                'product_batch_id' => $batch->id,
                'warehouse_id' => $toWarehouseID,
                'quantity' => $quantity,
                'reserved_quantity' => 0,
            ]);
        }

        $this->insertInventoryTransaction(
            companyID: $warehouseTransfer->company_id,
            warehouseID: $toWarehouseID,
            productID: $productID,
            productBatchID: $batch->id,
            type: InventoryTransactionTypeEnum::TRANSFER_IN->value,
            direction: 1,
            quantity: $quantity,
            unitCost: $batch->unit_cost,
            referenceType: WarehouseTransfer::class,
            referenceID: $warehouseTransfer->id,
            // transactionDate: $warehouseTransfer->transfer_date,
            transactionDate: now()->format('Y-m-d H:i:s'),
            note: 'Transfer masuk dari gudang lain #' . $warehouseTransfer->number,
        );

        $this->recalculateMovingAverageCost(companyID: $warehouseTransfer->company_id, productID: $productID, warehouseID: $fromWarehouseID);
        $this->recalculateMovingAverageCost(companyID: $warehouseTransfer->company_id, productID: $productID, warehouseID: $toWarehouseID);

        return [
            'batch' => $batch,
            'unit_cost' => $batch->unit_cost,
        ];
    }

    public function adjustInventoryFromStockAdjustment(StockAdjustment $stockAdjustment, int $productID, int $productBatchID, float $systemQuantity, float $countedQuantity): ProductBatch
    {
        $productBatch = ProductBatch::where('id', $productBatchID)
            ->where('product_id', $productID)
            ->first();

        if (!$productBatch) {
            throw ValidationException::withMessages([
                'details' => "Batch tidak ditemukan atau bukan milik produk ini.",
            ]);
        }

        $productBatchStock = ProductBatchStock::where('product_batch_id', $productBatch->id)
            ->where('warehouse_id', $stockAdjustment->warehouse_id)
            ->lockForUpdate()
            ->first();

        if (!$productBatchStock) {
            throw ValidationException::withMessages([
                'details' => "Batch tidak ditemukan atau bukan milik gudang ini.",
            ]);
        }

        $differenceQuantity = $countedQuantity - $systemQuantity;

        if ($differenceQuantity == 0) {
            return $productBatch;
        }

        $productBatchStock->update(['quantity' => $countedQuantity]);

        $this->insertInventoryTransaction(
            companyID: $stockAdjustment->company_id,
            warehouseID: $stockAdjustment->warehouse_id,
            productID: $productID,
            productBatchID: $productBatch->id,
            type: $differenceQuantity > 0
                ? InventoryTransactionTypeEnum::ADJUSTMENT_PLUS->value
                : InventoryTransactionTypeEnum::ADJUSTMENT_MINUS->value,
            direction: $differenceQuantity > 0 ? 1 : -1,
            quantity: abs($differenceQuantity),
            unitCost: $productBatch->unit_cost,
            referenceType: StockAdjustment::class,
            referenceID: $stockAdjustment->id,
            transactionDate: $stockAdjustment->adjustment_date,
            note: 'Penyesuaian Stok #' . $stockAdjustment->number,
        );

        $this->recalculateMovingAverageCost(companyID: $stockAdjustment->company_id, productID: $productID, warehouseID: $stockAdjustment->warehouse_id);

        return $productBatch;
    }

    public function insertInventoryTransaction(
        int $companyID,
        int $warehouseID,
        int $productID,
        int $productBatchID,
        string $type,
        int $direction,
        float $quantity,
        ?float $unitCost,
        string $referenceType,
        int $referenceID,
        string $transactionDate,
        ?string $note = null,
    ): InventoryTransaction {
        $latestTransaction = InventoryTransaction::where('company_id', $companyID)
            ->where('product_id', $productID)
            ->where('product_batch_id', $productBatchID)
            ->where('warehouse_id', $warehouseID)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->first();

        $stockBefore = $latestTransaction?->stock_after ?? 0;
        $stockAfter = $stockBefore + ($quantity * $direction);

        return InventoryTransaction::create([
            'company_id' => $companyID,
            'warehouse_id' => $warehouseID,
            'product_id' => $productID,
            'product_batch_id' => $productBatchID,
            'type' => $type,
            'direction' => $direction,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'total_cost' => $unitCost !== null
                ? $unitCost * $quantity
                : null,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'reference_type' => $referenceType,
            'reference_id' => $referenceID,
            'transaction_date' => $transactionDate,
            'note' => $note,
        ]);
    }

    // Corrects each received batch to the price the supplier actually invoiced.
    // Each PI line is compared with its own GR line, so a partial invoice, stock already sold,
    // or another product on the same invoice can't skew the result.
    // Returns what the PI journal needs: the GRNI the GR booked for these units, and the price
    // difference split into the part still in stock (inventory) and the part already sold (cogs).
    public function updateUnitCostFromPI(PurchaseInvoice $pi): array
    {
        ['grni' => $grni, 'valueChanges' => $valueChanges] = $this->purchaseInvoiceValueChanges($pi);
        $inventory = $this->applyBatchCostChange($pi, $valueChanges, 1, 'Penyesuaian HPP dari PI #' . $pi->number);

        return [
            'grni' => $grni,
            'inventory' => $inventory,
            // Whatever didn't land on stock still held belongs to units already sold
            'cogs' => array_sum($valueChanges) - $inventory,
        ];
    }

    // Takes a cancelled PI's correction back out of its batches, so they return to the cost they had without it.
    // Returns how much that changes the stock still held (inventory) and the units already sold (cogs).
    public function reverseUnitCostFromPI(PurchaseInvoice $pi): array
    {
        ['valueChanges' => $valueChanges] = $this->purchaseInvoiceValueChanges($pi);
        $inventory = $this->applyBatchCostChange($pi, $valueChanges, -1, 'Pembatalan penyesuaian HPP dari PI #' . $pi->number);

        return [
            'inventory' => $inventory,
            'cogs' => -array_sum($valueChanges) - $inventory,
        ];
    }

    // Per GR line: invoiced quantity × (invoiced cost per unit − cost booked at receipt).
    // Header discount is shared by line value and inventory costs by quantity, the same way the GR shares its costs.
    private function purchaseInvoiceValueChanges(PurchaseInvoice $pi): array
    {
        $pi->load(['items.goodsReceiptItem:id,unit_cost', 'costs']);
        $items = $pi->items->filter(fn($item) => (float) $item->quantity > 0 && $item->goodsReceiptItem);

        $subtotal = (float) $items->sum('total_amount');
        $totalQty = (float) $items->sum('quantity');
        $headerDiscount = (float) $pi->discount_amount;
        $inventoryCost = (float) $pi->costs->where('is_inventory_cost', true)->sum('amount');

        $grni = 0.0;
        $valueChanges = [];
        foreach ($items as $item) {
            $qty = (float) $item->quantity;
            $lineTotal = (float) $item->total_amount;
            $lineNet = $lineTotal
                - ($subtotal > 0 ? $headerDiscount * $lineTotal / $subtotal : 0)
                + ($totalQty > 0 ? $inventoryCost * $qty / $totalQty : 0);
            $grUnitCost = (float) $item->goodsReceiptItem->unit_cost;
            $grni += $qty * $grUnitCost;
            $grItemID = $item->goods_receipt_item_id;
            $valueChanges[$grItemID] = ($valueChanges[$grItemID] ?? 0) + $qty * ($lineNet / $qty - $grUnitCost);
        }

        return ['grni' => $grni, 'valueChanges' => $valueChanges];
    }

    // Moves each batch cost by direction × value change / units received, so units already sold keep their share
    // instead of pushing it onto the stock left. Returns the value change of the stock still held.
    private function applyBatchCostChange(PurchaseInvoice $pi, array $valueChanges, int $direction, string $note): float
    {
        if (empty($valueChanges)) {
            return 0.0;
        }

        $batches = ProductBatch::with('productBatchStocks')
            ->where('company_id', $pi->company_id)
            ->whereIn('goods_receipt_item_id', array_keys($valueChanges))
            ->get();

        $inventory = 0.0;
        foreach ($batches as $batch) {
            $valueChange = $direction * $valueChanges[$batch->goods_receipt_item_id];
            $receivedQty = (float) $batch->initial_quantity;
            if (abs($valueChange) < 0.000001 || $receivedQty <= 0) {
                continue;
            }

            $unitCost = $batch->unit_cost + $valueChange / $receivedQty;
            $batch->update(['unit_cost' => $unitCost]);
            $inventory += $batch->productBatchStocks->sum('quantity') * $valueChange / $receivedQty;

            foreach ($batch->productBatchStocks as $stock) {
                if ($stock->quantity <= 0) {
                    continue;
                }

                $latestTransaction = InventoryTransaction::where('company_id', $batch->company_id)
                    ->where('product_id', $batch->product_id)
                    ->where('product_batch_id', $batch->id)
                    ->where('warehouse_id', $stock->warehouse_id)
                    ->orderByDesc('transaction_date')
                    ->orderByDesc('id')
                    ->first();
                InventoryTransaction::create([
                    'company_id' => $batch->company_id,
                    'warehouse_id' => $stock->warehouse_id,
                    'product_id' => $batch->product_id,
                    'product_batch_id' => $batch->id,
                    'type' => InventoryTransactionTypeEnum::COST_ADJUSTMENT,
                    'direction' => 0,
                    'quantity' => 0,
                    'unit_cost' => $unitCost,
                    'total_cost' => 0,
                    'stock_before' => $latestTransaction ? $latestTransaction->stock_after : 0,
                    'stock_after' => $latestTransaction ? $latestTransaction->stock_after : 0,
                    'reference_type' => PurchaseInvoice::class,
                    'reference_id' => $pi->id,
                    'transaction_date' => now(),
                    'note' => $note,
                ]);

                $this->recalculateMovingAverageCost(companyID: $batch->company_id, productID: $batch->product_id, warehouseID: $stock->warehouse_id);
            }
        }

        return $inventory;
    }

    private function recalculateMovingAverageCost(int $companyID, int $productID, int $warehouseID): float | int
    {
        $stocks = ProductBatchStock::with('productBatch:id,unit_cost')
            ->whereHas('productBatch', function ($query) use ($companyID, $productID) {
                $query->where('company_id', $companyID)
                    ->where('product_id', $productID);
            })
            ->where('warehouse_id', $warehouseID)
            ->where('quantity', '>', 0)
            ->orderByDesc('id')
            ->get();

        $totalQty = 0;
        $totalUnitCost = 0;
        foreach ($stocks as $stock) {
            $totalQty += $stock->quantity;
            $totalUnitCost += $stock->productBatch->unit_cost * $stock->quantity;
        }

        $avgUnitCost = $totalQty > 0 ? $totalUnitCost / $totalQty : 0;

        ProductStock::updateOrCreate(
            [
                'company_id' => $companyID,
                'product_id' => $productID,
                'warehouse_id' => $warehouseID,
            ],
            [
                'quantity' => $totalQty,
                'average_unit_cost' => $avgUnitCost,
            ]
        );

        return $avgUnitCost;
    }

    public function fetchQuantitySoldByProductThisMonth(int $companyID, int $productID): float
    {
        return DeliveryOrderItem::whereHas('deliveryOrder', function ($query) use ($companyID) {
            $query->where('company_id', $companyID)
                ->whereMonth('delivery_date', now()->month)
                ->whereYear('delivery_date', now()->year)
                ->where('status', DeliveryOrderStatus::FINISHED);
        })
            ->where('product_id', $productID)
            ->sum('quantity');
    }

    public function fetchQuantityReceivedByProductThisMonth(int $companyID, int $productID): float
    {
        return GoodsReceiptItem::whereHas('goodsReceipt', function ($query) use ($companyID) {
            $query->where('company_id', $companyID)
                ->whereMonth('receipt_date', now()->month)
                ->whereYear('receipt_date', now()->year)
                ->where('status', GoodsReceiptStatus::FINISHED);
        })
            ->where('product_id', $productID)
            ->sum('received_quantity');
    }
}
