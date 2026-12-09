<?php

namespace App\Services\Purchasing;

use App\Services\NumberingService;
use App\Services\JournalService;
use App\Services\InventoryService;

use App\Enums\AccountSettingEnum;
use App\Enums\PaymentTerm;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\AccountSetting;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceCost;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\Purchasing\GoodsReceiptService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use App\Services\DocumentTotals;

class PurchaseInvoiceService
{
    private PurchaseOrderService $purchaseOrderService;
    private GoodsReceiptService $goodsReceiptService;
    private JournalService $journalService;
    private InventoryService $inventoryService;
    public function __construct(PurchaseOrderService $purchaseOrderService, GoodsReceiptService $goodsReceiptService, JournalService $journalService, InventoryService $inventoryService)
    {
        $this->purchaseOrderService = $purchaseOrderService;
        $this->goodsReceiptService = $goodsReceiptService;
        $this->journalService = $journalService;
        $this->inventoryService = $inventoryService;
    }
    public function generatePurchaseInvoiceNumber(): string
    {
        return app(NumberingService::class)->document('purchase_invoice', PurchaseInvoice::class);
    }

    public function fetchPurchaseInvoiceTableData(Request $request)
    {
        $query = PurchaseInvoice::with([
            'purchaseOrder:id,number',
            'supplier:id,name,code',
            'warehouse:id,name,code',
        ])
            ->select(
                'id',
                'number',
                'reference_number',
                'invoice_date',
                'due_date',
                'supplier_id',
                'warehouse_id',
                'purchase_order_id',
                'total_amount',
                'status'
            );

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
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
            $query->where('invoice_date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->where('invoice_date', '<=', $request->input('end_date'));
        }

        $query = $query->orderBy('invoice_date', 'desc')->orderBy('id', 'desc')->paginate($request->input('per_page', 10));
        return $query;
    }

    public function storePurchaseInvoice(Request $request): PurchaseInvoice
    {
        $purchaseOrder = $this->purchaseOrderService->fetchPurchaseOrderByID($request->purchase_order_id);
        if (!in_array($purchaseOrder->status, [PurchaseOrderStatus::OPEN->value, PurchaseOrderStatus::CLOSED->value], true)) {
            throw ValidationException::withMessages([
                'purchase_order_id' => 'Tagihan hanya dapat dibuat dari pemesanan pembelian yang berstatus Open atau Closed.',
            ]);
        }

        $invoice = PurchaseInvoice::create([
            'company_id' => $purchaseOrder->company_id,
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $purchaseOrder->supplier_id,
            'warehouse_id' => $purchaseOrder->warehouse_id,
            'number' => $this->generatePurchaseInvoiceNumber(),
            'invoice_date' => now(),
            'payment_terms' => $purchaseOrder->payment_terms,
            'due_date' => PaymentTerm::dueDate($purchaseOrder->payment_terms, now(), $purchaseOrder->due_date),
            'status' => PurchaseInvoiceStatus::DRAFT->value,
            'subtotal' => 0,
            'discount_percentage' => $purchaseOrder->discount_percentage,
            'discount_amount' => 0,
            'tax_percentage' => $purchaseOrder->tax_percentage,
            'tax_amount' => 0,
            'total_amount' => 0,
            'created_by' => Auth::id(),
        ]);

        return $invoice;
    }

    public function updatePurchaseInvoice(Request $request, int $id): void
    {
        DB::transaction(function () use ($request, $id) {
            $purchaseInvoice = PurchaseInvoice::findOrFail($id);
            abort_unless_draft($purchaseInvoice->status, 'Tagihan pembelian');
            $detailsCollection = collect($request->input('details', []));
            $costCollection = collect($request->input('costs', []));
            $subtotal = $detailsCollection->sum(function ($detail) {
                return DocumentTotals::lineTotal($detail['quantity'] ?? 0, $detail['unit_price'] ?? 0, $detail['discount_percentage'] ?? 0);
            });
            $costAmount = $costCollection->sum(function ($cost) {
                return $cost['amount'] ?? 0;
            });
            $discountAmount = DocumentTotals::percentOf($subtotal, $request->discount_percentage);
            $taxAmount = DocumentTotals::percentOf($subtotal - $discountAmount, $request->tax_percentage);
            $downpaymentAmount = $request->input('down_payment_amount', 0);

            if ($request->status === PurchaseInvoiceStatus::OPEN->value) {
                $this->validateOpenInvoice($purchaseInvoice, $detailsCollection, (float) $downpaymentAmount);
            }

            $purchaseInvoice->update([
                'supplier_id' => $request->supplier_id,
                'warehouse_id' => $request->warehouse_id,
                'number' => $request->number,
                'reference_number' => $request->reference_number,
                'invoice_date' => $request->invoice_date,
                'due_date' => $request->due_date,
                'discount_percentage' => $request->discount_percentage,
                'discount_amount' => $discountAmount,
                'tax_percentage' => $request->tax_percentage,
                'tax_amount' => $taxAmount,
                'subtotal' => $subtotal,
                'down_payment_amount' => $downpaymentAmount,
                'total_amount' => $subtotal - $downpaymentAmount - $discountAmount + $taxAmount + $costAmount,
                'remaining_amount' => $subtotal - $downpaymentAmount - $discountAmount + $taxAmount + $costAmount,
                'note' => $request->note,
                'payment_terms' => $request->payment_terms,
                'status' => $request->status,
            ]);

            // Delete existing items
            PurchaseInvoiceCost::where('purchase_invoice_id', $purchaseInvoice->id)->delete();
            PurchaseInvoiceItem::where('purchase_invoice_id', $purchaseInvoice->id)->delete();

            foreach ($request->input('costs', []) as $cost) {
                PurchaseInvoiceCost::create([
                    'purchase_invoice_id' => $purchaseInvoice->id,
                    'account_id' => $cost['account_id'],
                    'description' => $cost['description'] ?? null,
                    'is_inventory_cost' => $cost['is_inventory_cost'] ?? false,
                    'amount' => $cost['amount'],
                ]);
            }

            // Create new items
            foreach ($request->details as $detail) {
                // Rows the user added but never picked a product for are left out instead of failing the insert
                if (empty($detail['goods_receipt_item_id'])) {
                    continue;
                }
                PurchaseInvoiceItem::create([
                    'purchase_invoice_id' => $purchaseInvoice->id,
                    'goods_receipt_item_id' => $detail['goods_receipt_item_id'],
                    'purchase_order_item_id' => $detail['purchase_order_item_id'],
                    'product_id' => $detail['product_id'],
                    'quantity' => $detail['quantity'],
                    'unit_price' => $detail['unit_price'],
                    'subtotal' => $detail['quantity'] * $detail['unit_price'],
                    'discount_percentage' => $detail['discount_percentage'] ?? 0,
                    'discount_amount' => DocumentTotals::lineDiscount($detail['quantity'], $detail['unit_price'], $detail['discount_percentage'] ?? 0),
                    'total_amount' => DocumentTotals::lineTotal($detail['quantity'], $detail['unit_price'], $detail['discount_percentage'] ?? 0),
                ]);

                if ($request->status === PurchaseInvoiceStatus::OPEN->value) {
                    $this->purchaseOrderService->updateInvoicedQuantity(
                        purchaseOrderItemID: $detail['purchase_order_item_id'],
                        invoicedQuantity: $detail['quantity']
                    );
                }
            }

            if ($request->status === PurchaseInvoiceStatus::OPEN->value) {
                $costCorrection = $this->inventoryService->updateUnitCostFromPI($purchaseInvoice);

                $this->purchaseOrderService->decrementDownPaymentRemainingAmount(
                    purchaseOrderID: $purchaseInvoice->purchase_order_id,
                    amount: $downpaymentAmount
                );

                $this->postPIJournal($purchaseInvoice, $costCorrection);
            }
        });
    }

    // Billed quantity can't exceed what was received minus other invoices, and the down payment can't exceed what the PO has left
    private function validateOpenInvoice(PurchaseInvoice $purchaseInvoice, Collection $detailsCollection, float $downPaymentAmount): void
    {
        $errors = [];
        $goodsReceiptItemIDs = $detailsCollection->pluck('goods_receipt_item_id')->filter()->all();
        $receivedQuantities = GoodsReceiptItem::whereIn('id', $goodsReceiptItemIDs)->pluck('received_quantity', 'id');
        $invoicedQuantities = PurchaseInvoiceItem::whereIn('goods_receipt_item_id', $goodsReceiptItemIDs)
            ->whereHas('purchaseInvoice', function ($query) use ($purchaseInvoice) {
                $query->whereNotIn('status', [PurchaseInvoiceStatus::DRAFT->value, PurchaseInvoiceStatus::CANCELLED->value])
                    ->where('id', '!=', $purchaseInvoice->id);
            })
            ->groupBy('goods_receipt_item_id')
            ->selectRaw('goods_receipt_item_id, SUM(quantity) as quantity')
            ->pluck('quantity', 'goods_receipt_item_id');

        foreach ($detailsCollection->filter(fn($detail) => !empty($detail['goods_receipt_item_id']))->groupBy('goods_receipt_item_id') as $goodsReceiptItemID => $details) {
            $remaining = (float) ($receivedQuantities[$goodsReceiptItemID] ?? 0) - (float) ($invoicedQuantities[$goodsReceiptItemID] ?? 0);
            if ($details->sum('quantity') > $remaining + 0.00001) {
                $errors['details'][] = 'Kuantitas ' . ($details->first()['name'] ?? 'produk') . ' melebihi sisa yang belum ditagih (' . (float) $remaining . ').';
            }
        }

        $downPaymentRemaining = (float) PurchaseOrder::where('id', $purchaseInvoice->purchase_order_id)->value('down_payment_remaining_amount');
        if ($downPaymentAmount > $downPaymentRemaining + 0.00001) {
            $errors['down_payment_amount'] = 'Uang muka yang dipakai melebihi sisa uang muka PO (' . $downPaymentRemaining . ').';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function fetchPurchaseInvoiceByID(int $id): ?PurchaseInvoice
    {
        return PurchaseInvoice::with([
            'purchaseOrder:id,number,down_payment_amount,down_payment_remaining_amount',
            'items:id,purchase_invoice_id,purchase_order_item_id,goods_receipt_item_id,product_id,quantity,unit_price,discount_percentage,subtotal,discount_amount,total_amount',
            'items.product:id,code,name,unit_id',
            'items.product.unit:id,name,symbol',
            'items.goodsReceiptItem:id,batch_number',
            'costs:id,purchase_invoice_id,account_id,description,amount,is_inventory_cost',
            'costs.account:id,name,code,category_id',
            'supplier:id,name,code',
            'warehouse:id,name,code',
            'creator:id,username',
            'payments' => fn($q) => $q->orderBy('payment_date', 'desc'),
            'payments.account:id,name,code',
            'payments.creator:id,username',
        ])
            ->select(
                'id',
                'purchase_order_id',
                'company_id',
                'supplier_id',
                'warehouse_id',
                'number',
                'reference_number',
                'invoice_date',
                'due_date',
                'payment_terms',
                'discount_percentage',
                'discount_amount',
                'tax_percentage',
                'tax_amount',
                'down_payment_amount',
                'subtotal',
                'total_amount',
                'remaining_amount',
                'note',
                'status',
                'created_by',
                'created_at',
                'updated_at',
            )
            ->find($id);
    }

    public function cancelPurchaseInvoice(int $id): void
    {
        $purchaseInvoice = PurchaseInvoice::findOrFail($id);

        if ($purchaseInvoice->status === PurchaseInvoiceStatus::CANCELLED->value) {
            throw ValidationException::withMessages([
                'status' => "Tagihan ini sudah dibatalkan.",
            ]);
        }

        $isDraft = $purchaseInvoice->status === PurchaseInvoiceStatus::DRAFT->value;
        $isOpenWithNoPayment = $purchaseInvoice->status === PurchaseInvoiceStatus::OPEN->value
            && (float) $purchaseInvoice->total_amount === (float) $purchaseInvoice->remaining_amount;

        if (!$isDraft && !$isOpenWithNoPayment) {
            throw ValidationException::withMessages([
                'status' => "Tagihan ini tidak dapat dibatalkan.",
            ]);
        }
        DB::transaction(function () use ($purchaseInvoice, $isDraft) {
            // Only an open invoice added to the PO counters and posted a journal, so only it gets reversed
            if (!$isDraft) {
                foreach ($purchaseInvoice->items as $item) {
                    PurchaseOrderItem::where('id', $item->purchase_order_item_id)
                        ->decrement('invoiced_quantity', $item->quantity);
                }
                PurchaseOrder::where('id', $purchaseInvoice->purchase_order_id)
                    ->increment('down_payment_remaining_amount', $purchaseInvoice->down_payment_amount);

                $postedInventory = $this->postedInventoryAmount($purchaseInvoice);
                $this->reversePIJournal($purchaseInvoice);
                $costReversal = $this->inventoryService->reverseUnitCostFromPI($purchaseInvoice);
                $this->postCancelCostJournal($purchaseInvoice, $costReversal['inventory'] + $postedInventory);
            }

            $purchaseInvoice->update([
                'status' => PurchaseInvoiceStatus::CANCELLED->value,
                'remaining_amount' => 0,
            ]);
        });
    }

    // Clears GRNI at exactly what the GR booked for the invoiced units. The difference between the
    // invoice and the GR (price change, header discount, inventory costs) goes to Inventory for units
    // still in stock and to COGS for units already sold, so the ledger follows the batch costs.
    private function postPIJournal(PurchaseInvoice $purchaseInvoice, array $costCorrection): void
    {
        $purchaseInvoice->load(['items', 'costs']);
        $accountID = fn(AccountSettingEnum $setting) => AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', $setting->value)
            ->value('account_id');

        $payableAccountID = $accountID(AccountSettingEnum::ACCOUNT_PAYABLE);
        $payableAmount = $purchaseInvoice->items->sum('total_amount') + $purchaseInvoice->costs->sum('amount')
            + $purchaseInvoice->tax_amount - $purchaseInvoice->discount_amount;
        $taxAmount = (float) $purchaseInvoice->tax_amount;
        $otherCosts = $purchaseInvoice->costs->where('is_inventory_cost', false);

        $grniAmount = round($costCorrection['grni'], 2);
        $inventoryAmount = round($costCorrection['inventory'], 2);
        // COGS takes the rest so the entry always balances; it differs from the sold share only by rounding
        $cogsAmount = round($payableAmount - $taxAmount - $otherCosts->sum('amount') - $grniAmount - $inventoryAmount, 2);

        $journalItems = [];
        // A negative amount (invoice cheaper than the GR) is posted on the credit side
        $addLine = function (?int $accountID, float $amount) use (&$journalItems) {
            if (abs($amount) < 0.005) {
                return;
            }
            $journalItems[] = $amount > 0
                ? ['account_id' => $accountID, 'debit' => $amount]
                : ['account_id' => $accountID, 'credit' => -$amount];
        };

        $addLine($accountID(AccountSettingEnum::GRNI), $grniAmount);
        $addLine($accountID(AccountSettingEnum::INVENTORY), $inventoryAmount);
        $addLine($accountID(AccountSettingEnum::COGS), $cogsAmount);
        foreach ($otherCosts as $cost) {
            $addLine($cost->account_id, (float) $cost->amount);
        }
        $addLine($accountID(AccountSettingEnum::INPUT_TAX), $taxAmount);

        $journalItems[] = [
            'account_id' => $payableAccountID,
            'credit' => $payableAmount,
        ];

        $this->journalService->post(
            date: null,
            referenceType: PurchaseInvoice::class,
            referenceID: $purchaseInvoice->id,
            description: "Invoice Pembelian #{$purchaseInvoice->number}",
            items: $journalItems
        );

        if ($purchaseInvoice->down_payment_amount <= 0) {
            return;
        }

        $dpAccountID = AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', AccountSettingEnum::PURCHASE_DOWN_PAYMENT->value)
            ->value('account_id');

        $dpJournalItems = [
            [
                'account_id' => $payableAccountID,
                'debit' => $purchaseInvoice->down_payment_amount,
            ],
            [
                'account_id' => $dpAccountID,
                'credit' => $purchaseInvoice->down_payment_amount,
            ],
        ];

        $this->journalService->post(
            date: null,
            referenceType: PurchaseInvoice::class,
            referenceID: $purchaseInvoice->id,
            description: "Alokasi Uang Muka Untuk Invoice Pembelian #{$purchaseInvoice->number}",
            items: $dpJournalItems
        );
    }

    // What the PI's own journal moved into the Inventory account (debit − credit)
    private function postedInventoryAmount(PurchaseInvoice $purchaseInvoice): float
    {
        $inventoryAccountID = AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', AccountSettingEnum::INVENTORY->value)
            ->value('account_id');
        if (!$inventoryAccountID) {
            return 0.0;
        }

        return (float) DB::table('journal_entry_items as jei')
            ->join('journal_entries as je', 'je.id', '=', 'jei.journal_entry_id')
            ->where('je.reference_type', PurchaseInvoice::class)
            ->where('je.reference_id', $purchaseInvoice->id)
            ->where('je.status', 'posted')
            ->where('jei.account_id', $inventoryAccountID)
            ->sum(DB::raw('jei.debit - jei.credit'));
    }

    // Reversing the PI journal takes back the inventory share as it stood when the PI was opened. Units sold
    // since then carried the corrected cost into COGS, so that part moves from COGS back to Inventory
    // (or the other way for a cheaper invoice) to keep the ledger equal to the stock value.
    private function postCancelCostJournal(PurchaseInvoice $purchaseInvoice, float $inventoryAmount): void
    {
        $inventoryAmount = round($inventoryAmount, 2);
        if (abs($inventoryAmount) < 0.005) {
            return;
        }

        $accountID = fn(AccountSettingEnum $setting) => AccountSetting::where('company_id', config('context.selected_company_id'))
            ->where('setting_key', $setting->value)
            ->value('account_id');
        $inventoryAccountID = $accountID(AccountSettingEnum::INVENTORY);
        $cogsAccountID = $accountID(AccountSettingEnum::COGS);

        $this->journalService->post(
            date: null,
            referenceType: PurchaseInvoice::class,
            referenceID: $purchaseInvoice->id,
            description: "Koreksi HPP Pembatalan Invoice Pembelian #{$purchaseInvoice->number}",
            items: $inventoryAmount > 0
                ? [['account_id' => $inventoryAccountID, 'debit' => $inventoryAmount], ['account_id' => $cogsAccountID, 'credit' => $inventoryAmount]]
                : [['account_id' => $cogsAccountID, 'debit' => -$inventoryAmount], ['account_id' => $inventoryAccountID, 'credit' => -$inventoryAmount]],
        );
    }

    private function reversePIJournal(PurchaseInvoice $purchaseInvoice): void
    {
        $journalEntry = JournalEntry::where('reference_type', PurchaseInvoice::class)
            ->where('reference_id', $purchaseInvoice->id)
            ->get();

        if ($journalEntry->count() > 0) {
            foreach ($journalEntry as $entry) {
                $this->journalService->reverse(
                    journalEntryID: $entry->id,
                    date: null,
                    description: "Pembalikan Jurnal Untuk Invoice Pembelian #{$purchaseInvoice->number}"
                );
            }
        }
    }
}
