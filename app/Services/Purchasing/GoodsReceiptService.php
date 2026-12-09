<?php

namespace App\Services\Purchasing;

use App\Enums\AccountSettingEnum;
use App\Services\NumberingService;
use App\Services\DocumentTotals;
use App\Services\ExpenseService;
use App\Services\JournalService;
use App\Services\InventoryService;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\RoleEnum;
use App\Models\AccountSetting;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptCost;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GoodsReceiptService
{

    private PurchaseOrderService $purchaseOrderService;
    private ExpenseService $expenseService;
    private InventoryService $inventoryService;
    private JournalService $journalService;
    public function __construct(PurchaseOrderService $purchaseOrderService, ExpenseService $expenseService, InventoryService $inventoryService, JournalService $journalService)
    {
        $this->purchaseOrderService = $purchaseOrderService;
        $this->expenseService = $expenseService;
        $this->inventoryService = $inventoryService;
        $this->journalService = $journalService;
    }
    public function generateGoodsReceiptNumber(): string
    {
        return app(NumberingService::class)->document('goods_receipt', GoodsReceipt::class);
    }
    public function fetchGoodsReceiptTableData(Request $request)
    {
        $query = GoodsReceipt::with([
            'purchaseOrder:id,number',
            'warehouse:id,name,code',
            'supplier:id,name,code',
            'items:id,goods_receipt_id,product_id,received_quantity,shrinkage_quantity',
        ])

            ->select(
                'id',
                'number',
                'reference_number',
                'transportation_number',
                'receipt_date',
                'supplier_id',
                'warehouse_id',
                'purchase_order_id',
                'status'
            )->withSum('items as total_received_quantity', 'received_quantity')
            ->withSum('items as total_shrinkage_quantity', 'shrinkage_quantity');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('transportation_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('warehouse', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('purchaseOrder', function ($q) use ($search) {
                        $q->where('number', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('start_date')) {
            $query->where('receipt_date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->where('receipt_date', '<=', $request->input('end_date'));
        }

        $query = $query->orderBy('receipt_date', 'desc')->orderBy('id', 'desc')->paginate($request->input('per_page', 10));
        return $query;
    }

    public function storeGoodsReceipt(Request $request): GoodsReceipt
    {
        $purchaseOrder =  $this->purchaseOrderService->fetchPurchaseOrderByID($request->purchase_order_id);
        if ($purchaseOrder->status !== PurchaseOrderStatus::OPEN->value) {
            throw ValidationException::withMessages([
                'purchase_order_id' => 'Penerimaan barang hanya dapat dibuat dari pemesanan pembelian yang berstatus Open.',
            ]);
        }

        // One product per receipt: start the draft with the first PO item that still has quantity left, fully received
        $detailsCollection = $this->purchaseOrderService->fetchPOItemsForGoodsReceipt($purchaseOrder->id)
            ->filter(fn($item) => $item['remaining_quantity'] > 0)
            ->take(1)
            ->map(fn($item) => [
                'purchase_order_item_id' => $item['id'],
                'product_id' => $item['product_id'],
                'expected_quantity' => $item['remaining_quantity'],
                'received_quantity' => $item['remaining_quantity'],
                'unit_price' => $item['unit_price'],
                'discount_percentage' => $item['discount_percentage'],
            ])
            ->values();

        return DB::transaction(function () use ($purchaseOrder, $detailsCollection) {
            $goodsReceipt = GoodsReceipt::create([
                'company_id' => $purchaseOrder->company_id,
                'purchase_order_id' => $purchaseOrder->id,
                'supplier_id' => $purchaseOrder->supplier_id,
                'warehouse_id' => $purchaseOrder->warehouse_id,
                'number' => $this->generateGoodsReceiptNumber(),
                'receipt_date' => now(),
                'status' => GoodsReceiptStatus::DRAFT->value,
                'subtotal' => $detailsCollection->sum(fn($item) => DocumentTotals::lineTotal($item['received_quantity'], $item['unit_price'], $item['discount_percentage'] ?? 0)),
                'total_amount' => 0,
                'created_by' => Auth::id(),
            ]);

            $this->saveDraftGoodsReceipt($goodsReceipt, $detailsCollection, collect());

            return $goodsReceipt;
        });
    }

    public function fetchGoodsReceiptByID(int $id): ?GoodsReceipt
    {
        return GoodsReceipt::with([
            'items',
            'items.product:id,code,name,unit_id',
            'items.product.unit:id,name,symbol',
            'items.purchaseOrderItem:id,quantity,received_quantity,discount_percentage,discount_amount,unit_price,total_amount',
            'costs:id,goods_receipt_id,account_id,description,amount,is_inventory_cost',
            'costs.account:id,code,name,category_id',
            'purchaseOrder:id,number,discount_percentage',
            'supplier:id,name,code',
            'warehouse:id,name,code',
            'creator:id,username'
        ])
            ->select(
                'id',
                'company_id',
                'purchase_order_id',
                'supplier_id',
                'warehouse_id',
                'number',
                'reference_number',
                'transportation_number',
                'receipt_date',
                'status',
                'subtotal',
                'note',
                'created_by',
                'created_at',
                'updated_at'
            )
            ->find($id);
    }

    public function updateGoodsReceipt(Request $request, int $id): void
    {
        $header = GoodsReceipt::findOrFail($id);
        abort_unless_draft($header->status, 'Penerimaan barang');
        $requestCollection = collect($request->except(['details', 'costs']));
        $detailsCollection = collect($request->input('details', []));
        $costsCollection = collect($request->input('costs', []));

        DB::transaction(function () use ($request, $requestCollection, $detailsCollection, $costsCollection, $header) {
            $subtotal = $detailsCollection->sum(function ($item) {
                return DocumentTotals::lineTotal($item['received_quantity'] ?? 0, $item['unit_price'] ?? 0, $item['discount_percentage'] ?? 0);
            });
            $header->update([
                'reference_number' => $requestCollection->get('reference_number', null),
                'transportation_number' => $requestCollection->get('transportation_number', null),
                'receipt_date' => $requestCollection->get('receipt_date'),
                'status' => $requestCollection->get('status'),
                'subtotal' => $subtotal,
                'note' => $requestCollection->get('note', null),
            ]);

            GoodsReceiptCost::where('goods_receipt_id', $header->id)->delete();
            GoodsReceiptItem::where('goods_receipt_id', $header->id)->delete();
            if ($requestCollection->get('status') === GoodsReceiptStatus::DRAFT->value) {
                $this->saveDraftGoodsReceipt($header, $detailsCollection, $costsCollection);
            } elseif ($requestCollection->get('status') === GoodsReceiptStatus::FINISHED->value) {
                $this->finalizeGoodsReceipt($header, $detailsCollection, $costsCollection);
            }
        });
    }

    private function saveDraftGoodsReceipt(GoodsReceipt $goodsReceipt, Collection $detailsCollection, Collection $costsCollection): void
    {

        foreach ($detailsCollection as $item) {
            // Rows the user added but never picked a product for are left out instead of failing the insert
            if (empty($item['purchase_order_item_id'])) {
                continue;
            }
            $receivedQty = (float) ($item['received_quantity'] ?? 0);
            $expectedQty = (float) ($item['expected_quantity'] ?? 0);
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            $discountPercentage = (float) ($item['discount_percentage'] ?? 0);
            $discountAmount = DocumentTotals::lineDiscount($receivedQty, $unitPrice, $discountPercentage);
            GoodsReceiptItem::create([
                'goods_receipt_id' => $goodsReceipt->id,
                'purchase_order_item_id' => $item['purchase_order_item_id'],
                'product_id' => $item['product_id'],
                'expected_quantity' => $expectedQty,
                'shrinkage_quantity' => $expectedQty - $receivedQty,
                'received_quantity' => $receivedQty,
                'unit_price' => $unitPrice,
                'subtotal' => $receivedQty * $unitPrice,
                'discount_percentage' => $discountPercentage,
                'discount_amount' => $discountAmount,
                'unit_cost' => 0,
                'total_amount' => $receivedQty * $unitPrice - $discountAmount,
            ]);
        }

        foreach ($costsCollection as $cost) {
            GoodsReceiptCost::create([
                'goods_receipt_id' => $goodsReceipt->id,
                'account_id' => $cost['account_id'],
                'description' => $cost['description'] ?? null,
                'is_inventory_cost' => $cost['is_inventory_cost'] ?? false,
                'amount' => $cost['amount'],
            ]);
        }
    }

    private function finalizeGoodsReceipt(GoodsReceipt $goodsReceipt, Collection $detailsCollection, Collection $costsCollection): void
    {
        $additionalCost = $costsCollection->sum(function ($cost) {
            return ($cost['is_inventory_cost'] ?? false) ? ($cost['amount'] ?? 0) : 0;
        });
        $totalQty = $detailsCollection->sum(function ($item) {
            return $item['received_quantity'];
        });
        // The PO header discount lowers every line by the same percentage, so it is shared by line value
        $headerDiscountPercentage = (float) PurchaseOrder::where('id', $goodsReceipt->purchase_order_id)->value('discount_percentage');

        foreach ($costsCollection as $cost) {
            GoodsReceiptCost::create([
                'goods_receipt_id' => $goodsReceipt->id,
                'account_id' => $cost['account_id'],
                'description' => $cost['description'] ?? null,
                'is_inventory_cost' => $cost['is_inventory_cost'] ?? false,
                'amount' => $cost['amount'],
            ]);
        }

        $journalAmount = 0;
        foreach ($detailsCollection as $item) {
            // Rows the user added but never picked a product for are left out instead of failing the insert
            if (empty($item['purchase_order_item_id'])) {
                continue;
            }
            $expectedQty = (float) ($item['expected_quantity'] ?? 0);
            $qty = (float) ($item['received_quantity'] ?? 0);
            $unitDiscountPercentage = (float) ($item['discount_percentage'] ?? 0);
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            $subtotal = $qty * $unitPrice;
            $unitDiscountAmount = DocumentTotals::percentOf($subtotal, $unitDiscountPercentage);

            if ($qty <= 0) {
                $unitCost = 0;
            } else {

                $qtyRatio = $totalQty > 0 ? ($qty / $totalQty) : 0;

                $addtionalCostPerUnit = $qty > 0 ? ($additionalCost * $qtyRatio) / $qty : 0;

                $lineNet = $subtotal - $unitDiscountAmount;
                $headerDiscountShare = $lineNet * $headerDiscountPercentage / 100;

                $unitCost = ($lineNet - $headerDiscountShare) / $qty + $addtionalCostPerUnit;
            }

            $goodsReceiptItem = GoodsReceiptItem::create([
                'goods_receipt_id' => $goodsReceipt->id,
                'purchase_order_item_id' => $item['purchase_order_item_id'],
                'product_id' => $item['product_id'],
                'batch_number' => $this->transportationBatchNumber($goodsReceipt->transportation_number, $item['product_id'], $goodsReceipt->company_id),
                'expected_quantity' => $expectedQty,
                'shrinkage_quantity' => $expectedQty - $qty,
                'received_quantity' => $qty,
                'unit_price' => $unitPrice,
                'discount_percentage' => $unitDiscountPercentage,
                'discount_amount' => $unitDiscountAmount,
                'unit_cost' => $unitCost,
            ]);

            $journalAmount += $goodsReceiptItem->received_quantity * $goodsReceiptItem->unit_cost;
            $this->inventoryService->receiveInventoryFromGR(goodsReceipt: $goodsReceipt, goodsReceiptItem: $goodsReceiptItem);

            $this->purchaseOrderService->updateReceivedQuantity(
                purchaseOrderItemID: $goodsReceiptItem->purchase_order_item_id,
                receivedQuantity: $goodsReceiptItem->expected_quantity
            );
        }
        $this->expenseService->storeExpenseFromGoodsReceipt($goodsReceipt->id);
        $this->postGRJournal($goodsReceipt, $journalAmount);
    }

    // The transportation number is the batch number; a number seen before for this product gets "-2", "-3", ...
    private function transportationBatchNumber(string $transportationNumber, int $productID, int $companyID): string
    {
        $batchNumber = $transportationNumber;
        for ($suffix = 2; $this->validateBatchNumber($batchNumber, $productID, $companyID); $suffix++) {
            $batchNumber = "{$transportationNumber}-{$suffix}";
        }

        return $batchNumber;
    }

    private function validateBatchNumber(string $batchNumber, int $productID, int $companyID): bool
    {
        $goodReceiptCheck = GoodsReceiptItem::where('batch_number', $batchNumber)
            ->where('product_id', $productID)
            ->whereHas('goodsReceipt', function ($query) use ($companyID) {
                $query->where('company_id', $companyID);
            })
            ->exists();

        $productBatchCheck = ProductBatch::where('batch_number', $batchNumber)
            ->where('product_id', $productID)
            ->where('company_id', $companyID)
            ->exists();

        return $goodReceiptCheck || $productBatchCheck;
    }

    public function changeGoodsReceiptStatus(int $id, string $status): void
    {
        $goodsReceipt = GoodsReceipt::findOrFail($id);
        $cancelsFinished = $status === GoodsReceiptStatus::CANCELLED->value && $goodsReceipt->status === GoodsReceiptStatus::FINISHED->value;

        // A finished GR is final for everyone else; Super Admin may undo it while nothing invoices it
        if ($cancelsFinished) {
            abort_unless(Auth::user()?->hasRole(RoleEnum::SUPER_ADMIN->value), 403, 'Hanya Super Admin yang dapat membatalkan penerimaan barang yang sudah selesai.');

            $hasInvoices = PurchaseInvoiceItem::whereIn('goods_receipt_item_id', $goodsReceipt->items()->select('id'))
                ->whereHas('purchaseInvoice', function ($query) {
                    $query->where('status', '<>', PurchaseInvoiceStatus::CANCELLED->value);
                })
                ->exists();
            if ($hasInvoices) {
                throw ValidationException::withMessages([
                    'status' => 'Penerimaan barang tidak dapat dibatalkan karena sudah memiliki tagihan.',
                ]);
            }
        } else {
            abort_unless_can_become($goodsReceipt->status, $status, 'Penerimaan barang');
        }

        DB::transaction(function () use ($goodsReceipt, $status, $cancelsFinished) {
            if ($cancelsFinished) {
                $this->inventoryService->removeInventoryFromGR($goodsReceipt);
                foreach ($goodsReceipt->items as $item) {
                    // Receiving counted the expected quantity, shrinkage included
                    $this->purchaseOrderService->revertReceivedQuantity($item->purchase_order_item_id, $item->expected_quantity);
                }
                $this->expenseService->cancelExpensesFromReference($goodsReceipt->number);
                $this->reverseGRJournal($goodsReceipt, 0);
            }

            $goodsReceipt->update(['status' => $status]);
        });
    }

    public function fetchGRItemsForPurchaseInvoice(int $id): Collection
    {
        $query = GoodsReceiptItem::with([
            'product:id,code,name,unit_id',
            'product.unit:id,name,symbol'
        ])
            ->whereHas('goodsReceipt', function ($query) use ($id) {
                $query->where('purchase_order_id', $id)
                    ->where('status', GoodsReceiptStatus::FINISHED->value);
            })
            ->whereDoesntHave('purchaseInvoiceItems', function ($query) {
                $query->whereHas('purchaseInvoice', function ($query) {
                    $query->whereIn('status', [
                        PurchaseInvoiceStatus::OPEN->value,
                        PurchaseInvoiceStatus::PARTIAL->value,
                        PurchaseInvoiceStatus::PAID->value,
                    ]);
                });
            })
            ->orderBy('id', 'asc');

        return $query->get()->map(function ($item) {
            return [
                'id' => $item->id,
                'purchase_order_item_id' => $item->purchase_order_item_id,
                'product_id' => $item->product_id,
                'product_code' => $item->product->code,
                'product_name' => $item->product->name,
                'batch_number' => $item->batch_number,
                'quantity' => $item->received_quantity,
                'unit_price' => $item->unit_price,
                'unit' => $item->product->unit->symbol,
                'discount_percentage' => $item->discount_percentage,
                'discount_amount' => $item->discount_amount,
            ];
        });
    }

    private function postGRJournal(GoodsReceipt $goodsReceipt, float $journalAmount): void
    {
        $debitAccountID = AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', AccountSettingEnum::INVENTORY->value)
            ->value('account_id');
        $creditAccountID = AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', AccountSettingEnum::GRNI->value)
            ->value('account_id');

        $journalItems = [
            [
                'account_id' => $debitAccountID,
                'debit' => $journalAmount,
            ],
            [
                'account_id' => $creditAccountID,
                'credit' => $journalAmount,
            ],
        ];

        $this->journalService->post(
            date: null,
            referenceType: GoodsReceipt::class,
            referenceID: $goodsReceipt->id,
            description: 'Penerimaan Barang #' . $goodsReceipt->number,
            items: $journalItems
        );
    }

    private function reverseGRJournal(GoodsReceipt $goodsReceipt, float $journalAmount): void
    {
        $journalEntry = JournalEntry::where('reference_type', GoodsReceipt::class)
            ->where('reference_id', $goodsReceipt->id)
            ->get();

        if ($journalEntry->count() > 0) {
            foreach ($journalEntry as $entry) {
                $this->journalService->reverse(
                    journalEntryID: $entry->id,
                    date: null,
                    description: "Pembalikan Jurnal Untuk Penerimaan Barang #{$goodsReceipt->number}"
                );
            }
        }
    }
}
