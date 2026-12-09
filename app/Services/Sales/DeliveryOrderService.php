<?php

namespace App\Services\Sales;
use App\Services\NumberingService;
use App\Services\DocumentTotals;
use App\Services\InventoryService;
use App\Services\JournalService;
use App\Enums\AccountSettingEnum;
use App\Enums\DeliveryOrderStatus;
use App\Enums\RoleEnum;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Models\AccountSetting;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderCost;
use App\Models\DeliveryOrderItem;
use App\Models\DeliveryOrderItemBatch;
use App\Models\JournalEntry;
use App\Models\SalesInvoiceItem;
use App\Models\SalesOrderItem;
use App\Models\Warehouse;
use App\Services\ExpenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;

class DeliveryOrderService
{
    private SalesOrderService $salesOrderService;
    private ExpenseService $expenseService;
    private JournalService $journalService;
    private InventoryService $inventoryService;
    public function __construct(SalesOrderService $salesOrderService, ExpenseService $expenseService, JournalService $journalService, InventoryService $inventoryService)
    {
        $this->salesOrderService = $salesOrderService;
        $this->expenseService = $expenseService;
        $this->journalService = $journalService;
        $this->inventoryService = $inventoryService;
    }
    public function generateDONumber(): string
    {
        return app(NumberingService::class)->document('delivery_order', DeliveryOrder::class);
    }

    public function fetchDeliveryOrderTableData(Request $request)
    {
        $query = DeliveryOrder::with([
            'salesOrder:id,number',
            'warehouse:id,name,code',
            'customer:id,name,code',
            'items:id,delivery_order_id,sales_order_item_id,product_id,quantity',
            'items.product:id,name,code',
            'items.batches:id,delivery_order_item_id,product_batch_id,quantity,unit_cost',
            'items.batches.productBatch:id,batch_number',
        ])

            ->select(
                'id',
                'number',
                'reference_number',
                'delivery_date',
                'customer_id',
                'warehouse_id',
                'sales_order_id',
                'status'
            )->withSum('items as total_shipped_quantity', 'quantity');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('warehouse', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('salesOrder', function ($q) use ($search) {
                        $q->where('number', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('start_date')) {
            $query->where('delivery_date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->where('delivery_date', '<=', $request->input('end_date'));
        }

        $query = $query->orderBy('delivery_date', 'desc')->orderBy('id', 'desc')->paginate($request->input('per_page', 10));
        return $query;
    }

    public function storeDeliveryOrder(Request $request): DeliveryOrder
    {
        $salesOrder =  $this->salesOrderService->fetchSalesOrderByID($request->sales_order_id);
        if ($salesOrder->status !== SalesOrderStatus::OPEN->value) {
            throw ValidationException::withMessages([
                'sales_order_id' => 'Pengiriman hanya dapat dibuat dari pemesanan penjualan yang berstatus Open.',
            ]);
        }

        $deliveryOrder = DeliveryOrder::create([
            'company_id' => $salesOrder->company_id,
            'sales_order_id' => $salesOrder->id,
            'customer_id' => $salesOrder->customer_id,
            // The SO may leave the warehouse open; the DO form lets the user pick the actual source
            'warehouse_id' => $salesOrder->warehouse_id ?? Warehouse::where('company_id', $salesOrder->company_id)->whereNull('deleted_at')->value('id'),
            'number' => $this->generateDONumber(),
            'delivery_date' => now(),
            'subtotal' => 0,
            'total_amount' => 0,
            'status' => DeliveryOrderStatus::DRAFT->value,
            'created_by' => Auth::id(),
        ]);

        return $deliveryOrder;
    }

    public function fetchDeliveryOrderByID(int $id): ?DeliveryOrder
    {
        return DeliveryOrder::with([
            'salesOrder:id,number',
            'warehouse:id,name,code',
            'customer:id,name,code',
            'items:id,delivery_order_id,sales_order_item_id,product_id,quantity',
            'items.product:id,name,code,unit_id',
            'items.product.unit:id,symbol',
            'items.batches:id,delivery_order_item_id,product_batch_id,quantity,unit_cost',
            'items.batches.productBatch:id,batch_number',
            'costs:id,delivery_order_id,account_id,description,amount',
            'costs.account:id,code,name,category_id',
        ])
            ->select(
                'id',
                'company_id',
                'number',
                'reference_number',
                'delivery_date',
                'note',
                'customer_id',
                'warehouse_id',
                'sales_order_id',
                'status',
                'subtotal',
                'total_amount',
                'created_by',
                'created_at',
            )
            ->find($id);
    }

    public function updateDeliveryOrder(Request $request, int $id): void
    {
        $header = DeliveryOrder::findOrFail($id);
        abort_unless_draft($header->status, 'Pengiriman barang');
        $requestCollection = collect($request->except('details'));
        $detailsCollection = collect($request->input('details', []));
        $costsCollection = collect($request->input('costs', []));

        DB::transaction(function () use ($requestCollection, $detailsCollection, $costsCollection, $header) {
            // The delivery form sends no prices, so value the goods at the SO item price and discount
            $salesOrderItems = SalesOrderItem::whereIn('id', $detailsCollection->pluck('sales_order_item_id')->filter())
                ->get(['id', 'unit_price', 'discount_percentage'])
                ->keyBy('id');
            $subtotal = $detailsCollection->sum(function ($item) use ($salesOrderItems) {
                $salesOrderItem = $salesOrderItems->get($item['sales_order_item_id'] ?? null);

                return $salesOrderItem
                    ? DocumentTotals::lineTotal($item['quantity'] ?? 0, $salesOrderItem->unit_price, $salesOrderItem->discount_percentage)
                    : 0;
            });
            $totalAmount = $subtotal + $costsCollection->sum(fn($cost) => (float) ($cost['amount'] ?? 0));

            $header->update([
                'warehouse_id' => $requestCollection->get('warehouse_id', $header->warehouse_id),
                'reference_number' => $requestCollection->get('reference_number'),
                'delivery_date' => $requestCollection->get('delivery_date'),
                'status' => $requestCollection->get('status'),
                'note' => $requestCollection->get('note'),
                'subtotal' => $subtotal,
                'total_amount' => $totalAmount,
            ]);

            DeliveryOrderItemBatch::whereHas('deliveryOrderItem', function ($query) use ($header) {
                $query->where('delivery_order_id', $header->id);
            })->delete();
            DeliveryOrderItem::where('delivery_order_id', $header->id)->delete();
            DeliveryOrderCost::where('delivery_order_id', $header->id)->delete();
            if ($requestCollection->get('status') === DeliveryOrderStatus::DRAFT->value) {
                $this->draftDeliveryOrder($header, $detailsCollection, $costsCollection);
            } elseif ($requestCollection->get('status') === DeliveryOrderStatus::FINISHED->value) {
                $this->finalizeDeliveryOrder($header, $detailsCollection, $costsCollection);
            }
        });
    }

    private function draftDeliveryOrder(DeliveryOrder $deliveryOrder, Collection $detailsCollection, Collection $costsCollection): void
    {
        foreach ($detailsCollection as $detail) {
            // Rows the user added but never picked a product for are left out instead of failing the insert
            if (empty($detail['sales_order_item_id'])) {
                continue;
            }
            $item = DeliveryOrderItem::create([
                'delivery_order_id' => $deliveryOrder->id,
                'sales_order_item_id' => $detail['sales_order_item_id'],
                'product_id' => $detail['product_id'],
                'quantity' => (float) ($detail['quantity'] ?? 0),
            ]);

            foreach (($detail['batches'] ?? []) as $batch) {
                $batchQty = (float) ($batch['quantity'] ?? 0);
                if ($batchQty <= 0) {
                    continue;
                }

                DeliveryOrderItemBatch::create([
                    'delivery_order_item_id' => $item->id,
                    'product_batch_id' => $batch['product_batch_id'],
                    'quantity' => $batchQty,
                    'unit_cost' => $batch['unit_cost'] ?? 0,
                ]);
            }
        }

        foreach ($costsCollection as $cost) {
            DeliveryOrderCost::create([
                'delivery_order_id' => $deliveryOrder->id,
                'account_id' => $cost['account_id'],
                'description' => $cost['description'] ?? null,
                'amount' => (float) ($cost['amount'] ?? 0),
            ]);
        }
    }

    private function finalizeDeliveryOrder(DeliveryOrder $deliveryOrder, Collection $detailsCollection, Collection $costsCollection): void
    {
        foreach ($detailsCollection as $detail) {
            // Rows the user added but never picked a product for are left out instead of failing the insert
            if (empty($detail['sales_order_item_id'])) {
                continue;
            }
            $quantity = (float) ($detail['quantity'] ?? 0);
            $batches = collect($detail['batches'] ?? []);
            $batchTotal = $batches->sum(fn($b) => (float) ($b['quantity'] ?? 0));

            if (abs($batchTotal - $quantity) > 0.0001) {
                throw ValidationException::withMessages([
                    'details' => "Total quantity batch untuk produk pada baris ini ({$batchTotal}) harus sama dengan Quantity Perlu Dikirim ({$quantity}).",
                ]);
            }

            $salesOrderItem = SalesOrderItem::where('id', $detail['sales_order_item_id'])
                ->lockForUpdate()
                ->first();

            if (!$salesOrderItem) {
                throw ValidationException::withMessages([
                    'details' => 'Item Sales Order tidak ditemukan.',
                ]);
            }

            $item = DeliveryOrderItem::create([
                'delivery_order_id' => $deliveryOrder->id,
                'sales_order_item_id' => $detail['sales_order_item_id'],
                'product_id' => $detail['product_id'],
                'quantity' => $quantity,
            ]);

            foreach ($batches as $batchDetail) {
                $batchQty = (float) ($batchDetail['quantity'] ?? 0);
                if ($batchQty <= 0) {
                    continue;
                }

                $productBatch = $this->inventoryService->issueInventoryFromDO(
                    deliveryOrder: $deliveryOrder,
                    productID: $detail['product_id'],
                    productBatchID: $batchDetail['product_batch_id'],
                    quantity: $batchQty,
                    batchNumberHint: $batchDetail['batch_number'] ?? null,
                );

                DeliveryOrderItemBatch::create([
                    'delivery_order_item_id' => $item->id,
                    'product_batch_id' => $productBatch->id,
                    'quantity' => $batchQty,
                    'unit_cost' => $productBatch->unit_cost,
                ]);
            }
            
            $this->salesOrderService->updateShippedQuantity(
                salesOrderItemID: $detail['sales_order_item_id'],
                shippedQuantity: $quantity
            );
        }


        foreach ($costsCollection as $cost) {
            DeliveryOrderCost::create([
                'delivery_order_id' => $deliveryOrder->id,
                'account_id' => $cost['account_id'],
                'description' => $cost['description'] ?? null,
                'amount' => (float) ($cost['amount'] ?? 0),
            ]);
        }
        $this->expenseService->storeExpenseFromDeliveryOrder($deliveryOrder->id);
        $this->postDOJournal($deliveryOrder);
    }

    public function changeDeliveryOrderStatus(int $id, string $status): void
    {
        $deliveryOrder = DeliveryOrder::findOrFail($id);
        $cancelsFinished = $status === DeliveryOrderStatus::CANCELLED->value && $deliveryOrder->status === DeliveryOrderStatus::FINISHED->value;

        // A finished DO is final for everyone else; Super Admin may undo it while nothing invoices it
        if ($cancelsFinished) {
            abort_unless(Auth::user()?->hasRole(RoleEnum::SUPER_ADMIN->value), 403, 'Hanya Super Admin yang dapat membatalkan pengiriman yang sudah selesai.');

            $hasInvoices = SalesInvoiceItem::whereIn('delivery_order_item_id', $deliveryOrder->items()->select('id'))
                ->whereHas('salesInvoice', function ($query) {
                    $query->where('status', '<>', SalesInvoiceStatus::CANCELLED->value);
                })
                ->exists();
            if ($hasInvoices) {
                throw ValidationException::withMessages([
                    'status' => 'Pengiriman tidak dapat dibatalkan karena sudah memiliki tagihan.',
                ]);
            }
        } else {
            abort_unless_can_become($deliveryOrder->status, $status, 'Pengiriman barang');
        }

        DB::transaction(function () use ($deliveryOrder, $status, $cancelsFinished) {
            if ($cancelsFinished) {
                $this->inventoryService->returnInventoryFromDO($deliveryOrder);
                foreach ($deliveryOrder->items as $item) {
                    $this->salesOrderService->revertShippedQuantity($item->sales_order_item_id, $item->quantity);
                }
                $this->expenseService->cancelExpensesFromReference($deliveryOrder->number);
                $this->reverseDOJournal($deliveryOrder);
            }
            $deliveryOrder->update(['status' => $status]);
        });
    }

    public function fetchDOItemsForSalesInvoice(int $id): Collection
    {
        $items = DeliveryOrderItem::with(['product:id,code,name,unit_id', 'product.unit:id,name,symbol', 'salesOrderItem:id,unit_price,discount_percentage,discount_amount,total_amount,invoiced_quantity'])
            ->whereHas('deliveryOrder', function ($query) use ($id) {
                $query->where('sales_order_id', $id)
                    ->where('status', DeliveryOrderStatus::FINISHED->value);
            })
            ->orderBy('id', 'asc')
            ->get();

        $invoicedQuantities = $this->fetchInvoicedQuantities($items->pluck('id')->all());

        // Only what was delivered and not yet billed on another non-draft invoice can be invoiced
        return $items->map(function ($item) use ($invoicedQuantities) {
            return [
                'id' => $item->id,
                'sales_order_item_id' => $item->sales_order_item_id,
                'product_id' => $item->product_id,
                'product_code' => $item->product->code,
                'product_name' => $item->product->name,
                'unit_id' => $item->product->unit_id,
                'unit_symbol' => $item->product->unit->symbol,
                'delivered_quantity' => $item->quantity,
                'quantity' => $item->quantity - ($invoicedQuantities[$item->id] ?? 0),
                'unit_price' => $item->salesOrderItem->unit_price,
                'discount_percentage' => $item->salesOrderItem->discount_percentage,
                'discount_amount' => $item->salesOrderItem->discount_amount,
            ];
        })->filter(fn($item) => $item['quantity'] > 0)->values();
    }

    // Quantity already billed per delivery order item on open, partial or paid invoices
    public function fetchInvoicedQuantities(array $deliveryOrderItemIDs, ?int $excludeSalesInvoiceID = null): array
    {
        return SalesInvoiceItem::whereIn('delivery_order_item_id', $deliveryOrderItemIDs)
            ->whereHas('salesInvoice', function ($query) use ($excludeSalesInvoiceID) {
                $query->whereNotIn('status', [SalesInvoiceStatus::DRAFT->value, SalesInvoiceStatus::CANCELLED->value])
                    ->when($excludeSalesInvoiceID, fn($q) => $q->where('id', '!=', $excludeSalesInvoiceID));
            })
            ->groupBy('delivery_order_item_id')
            ->selectRaw('delivery_order_item_id, SUM(quantity) as quantity')
            ->pluck('quantity', 'delivery_order_item_id')
            ->map(fn($quantity) => (float) $quantity)
            ->all();
    }

    private function postDOJournal(DeliveryOrder $deliveryOrder): void
    {
        $deliveryOrder->loadMissing(['items.batches']);

        $totalCost = 0;
        foreach ($deliveryOrder->items as $item) {
            foreach ($item->batches as $batch) {
                $totalCost += $batch->quantity * $batch->unit_cost;
            }
        }
        if ($totalCost <= 0) {
            return;
        }

        $cogsAccountID = AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', AccountSettingEnum::COGS->value)
            ->value('account_id');

        $inventoryAccountID = AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', AccountSettingEnum::INVENTORY->value)
            ->value('account_id');

        $this->journalService->post(
            date: null,
            referenceType: DeliveryOrder::class,
            referenceID: $deliveryOrder->id,
            description: 'Pengiriman Barang - DO #' . $deliveryOrder->number,
            items: [
                ['account_id' => $cogsAccountID,      'debit' => $totalCost,],
                ['account_id' => $inventoryAccountID, 'credit' => $totalCost],
            ]
        );
    }

    private function reverseDOJournal(DeliveryOrder $deliveryOrder): void
    {
        $journalEntries = JournalEntry::where('reference_type', DeliveryOrder::class)
            ->where('reference_id', $deliveryOrder->id)
            ->get();

        foreach ($journalEntries as $entry) {
            $this->journalService->reverse(
                journalEntryID: $entry->id,
                date: null,
                description: 'Pembalikan Jurnal Untuk Pengiriman Barang #' . $deliveryOrder->number
            );
        }
    }
}
