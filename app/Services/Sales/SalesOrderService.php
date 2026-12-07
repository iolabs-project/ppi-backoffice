<?php

namespace App\Services\Sales;

use App\Services\NumberingService;
use App\Services\Finance\CashService;
use App\Enums\AccountSettingEnum;
use App\Enums\CashTransactionStatusEnum;
use App\Enums\CashTransactionTypeEnum;
use App\Enums\DeliveryOrderStatus;
use App\Enums\RoleEnum;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Models\AccountSetting;
use App\Models\CashTransaction;
use App\Models\DeliveryOrder;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderCharge;
use App\Models\SalesOrderCost;
use App\Models\SalesOrderItem;
use App\Services\JournalService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use App\Services\DocumentTotals;

class SalesOrderService
{
    private JournalService $journalService;
    protected CashService $cashService;
    public function __construct(JournalService $journalService, CashService $cashService)
    {
        $this->journalService = $journalService;
        $this->cashService = $cashService;
    }
    public function generateSONumber(): string
    {
        return app(NumberingService::class)->document('sales_order', SalesOrder::class);
    }

    public function fetchSalesOrderTableData(Request $request)
    {
        $query = SalesOrder::with([
            'items:id,sales_order_id,product_id,quantity,shipped_quantity,invoiced_quantity',
            'warehouse:id,name,code',
            'customer:id,name,code',
            'salesPerson:id,name,code',
            'deliveryOrders' => function ($query) {
                $query->select('id', 'sales_order_id', 'status')
                    ->where('status', '<>', DeliveryOrderStatus::CANCELLED->value);
            },
            'purchaseOrders' => function ($query) {
                $query->select('id', 'sales_order_id', 'number')->orderBy('number');
            },
        ])
            ->select(
                'id',
                'number',
                'order_date',
                'customer_id',
                'warehouse_id',
                'sales_person_id',
                'due_date',
                'total_amount',
                'status'
            )
            ->withSum('items as total_quantity', 'quantity')
            ->withSum('items as total_shipped_quantity', 'shipped_quantity')
            ->withSum('items as total_invoiced_quantity', 'invoiced_quantity');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('warehouse', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('salesPerson', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('purchaseOrders', function ($q) use ($search) {
                        $q->where('number', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('start_date')) {
            $query->where('order_date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->where('order_date', '<=', $request->input('end_date'));
        }
        
        if ($request->filled('is_deliverable') && $request->input('is_deliverable')) {
            $query->deliverable();
        }

        if ($request->filled('is_invoicable') && $request->input('is_invoicable')) {
            $query->invoicable();
        }

        $query = $query->orderBy('order_date', 'desc')->orderBy('id', 'desc')->paginate($request->input('per_page', 10));
        return $query;
    }

    public function fetchSalesOrderByID(int $id): ?SalesOrder
    {
        return SalesOrder::with([
            'items:id,sales_order_id,product_id,quantity,shipped_quantity,invoiced_quantity,unit_price,discount_percentage,discount_amount,total_amount',
            'items.product:id,code,name,unit_id',
            'items.product.unit:id,name,symbol',
            'costs:id,sales_order_id,account_id,description,amount',
            'costs.account:id,code,name,category_id',
            'charges:id,sales_order_id,account_id,description,amount',
            'charges.account:id,code,name,category_id',
            'customer:id,name,code',
            'warehouse:id,name,code',
            'salesPerson:id,name,code',
            'creator:id,username',
            'purchaseOrders' => function ($query) {
                $query->select('id', 'sales_order_id', 'supplier_id', 'number', 'order_date', 'total_amount', 'status')
                    ->with('supplier:id,name,code')
                    ->orderBy('order_date')
                    ->orderBy('id');
            },
            'deliveryOrders' => function ($query) {
                $query->select('id', 'sales_order_id', 'status')
                    ->where('status', '<>', DeliveryOrderStatus::CANCELLED->value);
            },
        ])
            ->select(
                'id',
                'company_id',
                'customer_id',
                'warehouse_id',
                'sales_person_id',
                'number',
                'reference_number',
                'order_date',
                'due_date',
                'payment_terms',
                'discount_percentage',
                'discount_amount',
                'tax_percentage',
                'tax_amount',
                'subtotal',
                'down_payment_amount',
                'down_payment_account_id',
                'total_amount',
                'note',
                'status',
                'created_by',
                'created_at',
                'updated_at',
            )
            ->withSum('items as total_quantity', 'quantity')
            ->withSum('items as total_shipped_quantity', 'shipped_quantity')
            ->withSum('items as total_invoiced_quantity', 'invoiced_quantity')
            ->find($id);
    }

    public function storeSalesOrder(Request $request): void
    {
        DB::transaction(function () use ($request) {
            $detailsCollection = collect($request->input('details', []));
            $costsCollection = collect($request->input('costs', []));
            $chargesCollection = collect($request->input('charges', []));
            $totalChargeAmount = $chargesCollection->sum('amount');
            $subtotal = $detailsCollection->sum(function ($item) {
                return DocumentTotals::lineTotal($item['quantity'] ?? 0, $item['unit_price'] ?? 0, $item['discount_percentage'] ?? 0);
            });
            $discountAmount = DocumentTotals::percentOf($subtotal, $request->discount_percentage);
            $taxAmount = DocumentTotals::percentOf($subtotal - $discountAmount, $request->tax_percentage);

            $form =  SalesOrder::create(
                [
                    'company_id' => config('context.selected_company_id'),
                    'customer_id' => $request->customer_id,
                    'warehouse_id' => $request->warehouse_id,
                    'sales_person_id' => $request->sales_person_id,
                    'number' => $request->number,
                    'reference_number' => $request->reference_number,
                    'order_date' => $request->order_date,
                    'due_date' => $request->due_date,
                    'discount_percentage' => $request->discount_percentage,
                    'tax_percentage' => $request->tax_percentage,
                    'discount_amount' => $discountAmount,
                    'tax_amount' => $taxAmount,
                    'down_payment_amount' => $request->down_payment_amount,
                    'down_payment_remaining_amount' => $request->down_payment_amount,
                    'down_payment_account_id' => $request->down_payment_account_id,
                    'subtotal' => $subtotal,
                    'total_amount' => $subtotal - $request->down_payment_amount - $discountAmount + $taxAmount + $totalChargeAmount,
                    'note' => $request->note,
                    'payment_terms' => $request->payment_terms,
                    'status' => $request->status,
                    'created_by' => Auth::id(),
                ]
            );

            foreach ($request->details as $detail) {
                // Rows the user added but never picked a product for are left out instead of failing the insert
                if (empty($detail['product_id'])) {
                    continue;
                }
                SalesOrderItem::create([
                    'sales_order_id' => $form->id,
                    'product_id' => $detail['product_id'],
                    'quantity' => $detail['quantity'],
                    'unit_price' => $detail['unit_price'],
                    'subtotal' => $detail['quantity'] * $detail['unit_price'],
                    'discount_percentage' => $detail['discount_percentage'],
                    'discount_amount' => DocumentTotals::lineDiscount($detail['quantity'], $detail['unit_price'], $detail['discount_percentage'] ?? 0),
                    'total_amount' => DocumentTotals::lineTotal($detail['quantity'], $detail['unit_price'], $detail['discount_percentage'] ?? 0),
                ]);
            }

            foreach ($request->input('costs', []) as $cost) {
                SalesOrderCost::create([
                    'sales_order_id' => $form->id,
                    'account_id' => $cost['account_id'],
                    'description' => $cost['description'] ?? null,
                    'amount' => $cost['amount'],
                ]);
            }

            foreach ($request->input('charges', []) as $charge) {
                SalesOrderCharge::create([
                    'sales_order_id' => $form->id,
                    'account_id' => $charge['account_id'],
                    'description' => $charge['description'] ?? null,
                    'amount' => $charge['amount'],
                ]);
            }

            $this->syncPurchaseOrders($form, $request->input('purchase_order_ids', []));

            if ($form->status === SalesOrderStatus::OPEN->value) {
                if ($form->down_payment_account_id && $form->down_payment_amount > 0) {
                    $this->postCashTransaction($form);
                    $this->postSOJournal($form);
                }
            }
        });
    }

    public function updateSalesOrder(Request $request, int $id): void
    {
        DB::transaction(function () use ($request, $id) {
            $salesOrder = SalesOrder::findOrFail($id);
            abort_unless_draft($salesOrder->status, 'Pemesanan penjualan');
            $detailsCollection = collect($request->input('details', []));
            $costsCollection = collect($request->input('costs', []));
            $chargesCollection = collect($request->input('charges', []));
            $totalChargeAmount = $chargesCollection->sum('amount');
            $subtotal = $detailsCollection->sum(function ($detail) {
                return DocumentTotals::lineTotal($detail['quantity'] ?? 0, $detail['unit_price'] ?? 0, $detail['discount_percentage'] ?? 0);
            });

            $discountAmount = DocumentTotals::percentOf($subtotal, $request->discount_percentage);
            $taxAmount = DocumentTotals::percentOf($subtotal - $discountAmount, $request->tax_percentage);

            $salesOrder->update([
                'customer_id' => $request->customer_id,
                'warehouse_id' => $request->warehouse_id,
                'sales_person_id' => $request->sales_person_id,
                'number' => $request->number,
                'reference_number' => $request->reference_number,
                'order_date' => $request->order_date,
                'due_date' => $request->due_date,
                'discount_percentage' => $request->discount_percentage,
                'discount_amount' => $discountAmount,
                'tax_percentage' => $request->tax_percentage,
                'tax_amount' => $taxAmount,
                'subtotal' => $subtotal,
                'down_payment_amount' => $request->down_payment_amount,
                // Still a draft, so nothing has been used yet
                'down_payment_remaining_amount' => $request->down_payment_amount,
                'down_payment_account_id' => $request->down_payment_account_id,
                'total_amount' => $subtotal - $request->down_payment_amount - $discountAmount + $taxAmount + $totalChargeAmount,
                'note' => $request->note,
                'payment_terms' => $request->payment_terms,
                'status' => $request->status,
            ]);

            // Delete existing items
            SalesOrderCost::where('sales_order_id', $salesOrder->id)->delete();
            SalesOrderCharge::where('sales_order_id', $salesOrder->id)->delete();
            SalesOrderItem::where('sales_order_id', $salesOrder->id)->delete();

            // Create new items
            foreach ($request->details as $detail) {
                // Rows the user added but never picked a product for are left out instead of failing the insert
                if (empty($detail['product_id'])) {
                    continue;
                }
                SalesOrderItem::create([
                    'sales_order_id' => $salesOrder->id,
                    'product_id' => $detail['product_id'],
                    'quantity' => $detail['quantity'],
                    'unit_price' => $detail['unit_price'],
                    'subtotal' => $detail['quantity'] * $detail['unit_price'],
                    'discount_percentage' => $detail['discount_percentage'] ?? 0,
                    'discount_amount' => DocumentTotals::lineDiscount($detail['quantity'], $detail['unit_price'], $detail['discount_percentage'] ?? 0),
                    'total_amount' => DocumentTotals::lineTotal($detail['quantity'], $detail['unit_price'], $detail['discount_percentage'] ?? 0),
                ]);
            }

            foreach ($request->input('costs', []) as $cost) {
                SalesOrderCost::create([
                    'sales_order_id' => $salesOrder->id,
                    'account_id' => $cost['account_id'],
                    'description' => $cost['description'] ?? null,
                    'amount' => $cost['amount'],
                ]);
            }

            foreach ($request->input('charges', []) as $charge) {
                SalesOrderCharge::create([
                    'sales_order_id' => $salesOrder->id,
                    'account_id' => $charge['account_id'],
                    'description' => $charge['description'] ?? null,
                    'amount' => $charge['amount'],
                ]);
            }

            $this->syncPurchaseOrders($salesOrder, $request->input('purchase_order_ids', []));

            if ($salesOrder->status === SalesOrderStatus::OPEN->value) {
                if ($salesOrder->down_payment_account_id && $salesOrder->down_payment_amount > 0) {
                    $this->postCashTransaction($salesOrder);
                    $this->postSOJournal($salesOrder);
                }
            }
        });
    }

    public function changeSalesOrderStatus(int $id, string $status): void
    {
        $salesOrder = SalesOrder::findOrFail($id);
        abort_unless_can_become($salesOrder->status, $status, 'Pemesanan penjualan');

        // Drafts may keep a charge without an account, but the invoice copies charges into a NOT NULL account column
        if ($status === SalesOrderStatus::OPEN->value && $salesOrder->charges()->whereNull('account_id')->exists()) {
            throw ValidationException::withMessages([
                'charges' => 'Akun biaya (customer) belum dipilih. Lengkapi draft SO terlebih dahulu.',
            ]);
        }

        $wasOpen = $salesOrder->status === SalesOrderStatus::OPEN->value;
        $hasDownPayment = $salesOrder->down_payment_amount > 0 && $salesOrder->down_payment_account_id;

        // Opening from the list skips the form, so check the draft is complete here
        if ($status === SalesOrderStatus::OPEN->value) {
            $errors = [];
            if (!$salesOrder->customer_id) {
                $errors['customer_id'] = 'Customer belum dipilih. Lengkapi draft SO terlebih dahulu.';
            }
            if (!$salesOrder->items()->exists()) {
                $errors['details'] = 'SO belum memiliki produk. Lengkapi draft SO terlebih dahulu.';
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        }

        if ($status === SalesOrderStatus::CANCELLED->value && $wasOpen) {
            abort_unless(Auth::user()?->hasRole(RoleEnum::SUPER_ADMIN->value), 403, 'Hanya Super Admin yang dapat membatalkan SO berstatus Open.');

            // Payments are voided by hand first, so cancelling never moves received cash silently
            $hasPaidInvoices = SalesInvoice::where('sales_order_id', $salesOrder->id)
                ->whereNotIn('status', [SalesInvoiceStatus::DRAFT->value, SalesInvoiceStatus::CANCELLED->value])
                ->whereColumn('remaining_amount', '<', 'total_amount')
                ->exists();

            if ($hasPaidInvoices) {
                throw ValidationException::withMessages([
                    'status' => 'SO tidak dapat dibatalkan karena tagihannya sudah memiliki pembayaran. Void pembayaran terlebih dahulu.',
                ]);
            }
        }

        DB::transaction(function () use ($salesOrder, $status, $wasOpen, $hasDownPayment) {
            if ($status === SalesOrderStatus::OPEN->value && $hasDownPayment) {
                $this->postCashTransaction($salesOrder);
                $this->postSOJournal($salesOrder);
            }

            if ($status === SalesOrderStatus::CANCELLED->value && $wasOpen) {
                // Invoices go first because they point at delivery items; both services depend on this one, so resolve them here
                $salesInvoiceService = app(SalesInvoiceService::class);
                SalesInvoice::where('sales_order_id', $salesOrder->id)
                    ->where('status', '<>', SalesInvoiceStatus::CANCELLED->value)
                    ->pluck('id')
                    ->each(fn($salesInvoiceID) => $salesInvoiceService->cancelSalesInvoice($salesInvoiceID));

                $deliveryOrderService = app(DeliveryOrderService::class);
                DeliveryOrder::where('sales_order_id', $salesOrder->id)
                    ->where('status', '<>', DeliveryOrderStatus::CANCELLED->value)
                    ->pluck('id')
                    ->each(fn($deliveryOrderID) => $deliveryOrderService->changeDeliveryOrderStatus($deliveryOrderID, DeliveryOrderStatus::CANCELLED->value));

                $this->reverseSOJournal($salesOrder);
                // The down payment cash row never posted its own journal (the SO journal covers it), so just mark it cancelled
                CashTransaction::where('reference_type', SalesOrder::class)
                    ->where('reference_id', $salesOrder->id)
                    ->update(['status' => CashTransactionStatusEnum::CANCELLED->value]);
            }

            // A cancelled SO lets go of its POs so another SO can pick them up
            if ($status === SalesOrderStatus::CANCELLED->value) {
                PurchaseOrder::where('sales_order_id', $salesOrder->id)->update(['sales_order_id' => null]);
            }

            $salesOrder->update(['status' => $status]);
        });
    }

    /**
     * Open SO back to draft so it can be edited again. Only allowed while no delivery
     * (and so no invoice) exists; the down payment posted on opening is undone and
     * posted again when the SO is reopened.
     */
    public function revertSalesOrderToDraft(int $id): void
    {
        DB::transaction(function () use ($id) {
            $salesOrder = SalesOrder::lockForUpdate()->findOrFail($id);

            if ($salesOrder->status !== SalesOrderStatus::OPEN->value) {
                abort(403, "Pemesanan penjualan berstatus {$salesOrder->status}, tidak dapat dikembalikan ke draft.");
            }

            $hasDeliveries = DeliveryOrder::where('sales_order_id', $salesOrder->id)
                ->where('status', '<>', DeliveryOrderStatus::CANCELLED->value)
                ->exists();
            $hasInvoices = SalesInvoice::where('sales_order_id', $salesOrder->id)
                ->where('status', '<>', SalesInvoiceStatus::CANCELLED->value)
                ->exists();

            if ($hasDeliveries || $hasInvoices) {
                throw ValidationException::withMessages([
                    'status' => 'SO tidak dapat dikembalikan ke draft karena sudah memiliki pengiriman barang. Batalkan pengiriman terlebih dahulu.',
                ]);
            }

            $this->reverseSOJournal($salesOrder);
            CashTransaction::where('reference_type', SalesOrder::class)
                ->where('reference_id', $salesOrder->id)
                ->where('status', CashTransactionStatusEnum::POSTED->value)
                ->update(['status' => CashTransactionStatusEnum::CANCELLED->value]);

            $salesOrder->update([
                'status' => SalesOrderStatus::DRAFT->value,
                'down_payment_remaining_amount' => $salesOrder->down_payment_amount,
            ]);
        });
    }

    /**
     * Point the given POs at this SO and release the ones no longer picked. A PO can sit on
     * one SO only, so any PO already claimed by another SO, or not open/closed, is refused.
     */
    public function syncPurchaseOrders(SalesOrder $salesOrder, array $purchaseOrderIDs): void
    {
        $purchaseOrderIDs = collect($purchaseOrderIDs)->filter()->map(fn($id) => (int) $id)->unique()->values();

        DB::transaction(function () use ($salesOrder, $purchaseOrderIDs) {
            if ($purchaseOrderIDs->isNotEmpty()) {
                $linkable = PurchaseOrder::linkableToSalesOrder($salesOrder->company_id, $salesOrder->id)
                    ->whereIn('id', $purchaseOrderIDs)
                    ->lockForUpdate()
                    ->pluck('id');

                $refused = $purchaseOrderIDs->diff($linkable);
                if ($refused->isNotEmpty()) {
                    $numbers = PurchaseOrder::whereIn('id', $refused)->pluck('number')->implode(', ');
                    throw ValidationException::withMessages([
                        'purchase_order_ids' => "PO {$numbers} tidak dapat dipilih: sudah terhubung ke SO lain atau belum berstatus Open/Closed.",
                    ]);
                }
            }

            PurchaseOrder::where('sales_order_id', $salesOrder->id)
                ->whereNotIn('id', $purchaseOrderIDs)
                ->update(['sales_order_id' => null]);

            if ($purchaseOrderIDs->isNotEmpty()) {
                PurchaseOrder::whereIn('id', $purchaseOrderIDs)->update(['sales_order_id' => $salesOrder->id]);
            }
        });
    }

    // Link POs from the SO detail page, which also works once the SO is open
    public function updateLinkedPurchaseOrders(int $id, array $purchaseOrderIDs): void
    {
        $salesOrder = SalesOrder::findOrFail($id);
        if ($salesOrder->status === SalesOrderStatus::CANCELLED->value) {
            abort(403, 'PO tidak dapat dihubungkan ke SO yang sudah dibatalkan.');
        }

        $this->syncPurchaseOrders($salesOrder, $purchaseOrderIDs);
    }

    // POs the SO form can offer: open/closed, not claimed by another SO
    public function fetchLinkablePurchaseOrders(int $companyID, ?int $salesOrderID = null): Collection
    {
        return PurchaseOrder::linkableToSalesOrder($companyID, $salesOrderID)
            ->with('supplier:id,name,code')
            ->select('id', 'supplier_id', 'sales_order_id', 'number', 'order_date', 'total_amount', 'status')
            ->orderBy('order_date', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn(PurchaseOrder $po) => [
                'id' => $po->id,
                'number' => $po->number,
                'supplier' => $po->supplier?->name,
                'order_date' => $po->order_date?->format('d/m/Y'),
                'total_amount' => $po->total_amount,
                'status' => $po->status,
            ]);
    }

    public function fetchSOItemsForDeliveryOrder(int $id): Collection
    {
        $query = SalesOrderItem::with(['product:id,code,name,unit_id', 'product.unit:id,name,symbol'])
            ->where('sales_order_id', $id)
            ->orderBy('id', 'asc');

        return $query->get()->map(function ($item) {
            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_code' => $item->product->code,
                'product_name' => $item->product->name,
                'quantity' => $item->quantity,
                'shipped_quantity' => $item->shipped_quantity,
                'remaining_quantity' => $item->quantity - $item->shipped_quantity,
                'unit_price' => $item->unit_price,
                'unit' => $item->product->unit->symbol,
                'discount_percentage' => $item->discount_percentage,
                'discount_amount' => $item->discount_amount,
            ];
        });
    }

    private function postSOJournal(SalesOrder $salesOrder): void
    {
        if ($salesOrder->down_payment_amount > 0 && $salesOrder->down_payment_account_id) {
            $debitAccountID = $salesOrder->down_payment_account_id;
            $creditAccountID = AccountSetting::where('company_id', config('context.selected_company_id'))
                ->where('setting_key', AccountSettingEnum::SALES_DOWN_PAYMENT->value)
                ->value('account_id');
            $amount = $salesOrder->down_payment_amount;

            $journalItems = [
                [
                    'account_id' => $debitAccountID,
                    'debit' => $amount,
                ],
                [
                    'account_id' => $creditAccountID,
                    'credit' => $amount,
                ],
            ];

            $this->journalService->post(
                date: null,
                referenceType: SalesOrder::class,
                referenceID: $salesOrder->id,
                description: 'Uang Muka Penjualan #' . $salesOrder->number,
                items: $journalItems
            );
        }
    }

    private function reverseSOJournal(SalesOrder $salesOrder): void
    {
        $journalEntries = JournalEntry::where('reference_type', SalesOrder::class)
            ->where('reference_id', $salesOrder->id)
            ->get();

        foreach ($journalEntries as $entry) {
            // An SO sent back to draft already reversed its earlier down payment entry
            $alreadyReversed = JournalEntry::where('reference_type', JournalEntry::class)
                ->where('reference_id', $entry->id)
                ->exists();

            if ($entry->status === 'posted' && !$alreadyReversed) {
                $this->journalService->reverse(
                    journalEntryID: $entry->id,
                    date: null,
                    description: "Pembalikan Jurnal Untuk Sales Order #{$salesOrder->number}"
                );
            }
        }
    }

    public function updateShippedQuantity(int $salesOrderItemID, float $shippedQuantity): void
    {
        $salesOrderItem = SalesOrderItem::findOrFail($salesOrderItemID);
        $salesOrderItem->shipped_quantity += $shippedQuantity;
        $salesOrderItem->save();

        SalesOrder::where('id', $salesOrderItem->sales_order_id)
            ->whereDoesntHave('items', function ($query) {
                $query->whereColumn('shipped_quantity', '<', 'quantity');
            })
            ->update(['status' => SalesOrderStatus::CLOSED->value]);
    }

    // A cancelled DO gives its quantity back, which reopens an SO that shipping had closed
    public function revertShippedQuantity(int $salesOrderItemID, float $shippedQuantity): void
    {
        $salesOrderItem = SalesOrderItem::findOrFail($salesOrderItemID);
        $salesOrderItem->shipped_quantity -= $shippedQuantity;
        $salesOrderItem->save();

        SalesOrder::where('id', $salesOrderItem->sales_order_id)
            ->where('status', SalesOrderStatus::CLOSED->value)
            ->update(['status' => SalesOrderStatus::OPEN->value]);
    }

    public function updateInvoicedQuantity(int $salesOrderItemID, float $invoicedQuantity): void
    {
        $salesOrderItem = SalesOrderItem::findOrFail($salesOrderItemID);
        $salesOrderItem->invoiced_quantity += $invoicedQuantity;
        $salesOrderItem->save();
    }

    public function decrementDownPaymentRemainingAmount(int $salesOrderID, float $amount): void
    {
        $salesOrder = SalesOrder::findOrFail($salesOrderID);
        $salesOrder->down_payment_remaining_amount -= $amount;
        if ($salesOrder->down_payment_remaining_amount < 0) {
            $salesOrder->down_payment_remaining_amount = 0;
        }
        $salesOrder->save();
    }

    private function postCashTransaction(SalesOrder $so)
    {
        $request = new Request([
            'to_account_id' => $so->down_payment_account_id,
            'contact_id' => $so->customer_id,
            'transaction_date' => $so->order_date,
            'description' => 'Pembayaran Uang Muka Penjualan #' . $so->number,
            'type' => CashTransactionTypeEnum::RECEIVE->value,
            'status' => CashTransactionStatusEnum::POSTED->value,
            'subtotal' => $so->down_payment_amount,
            'reference_type' => SalesOrder::class,
            'reference_id' => $so->id,
        ]);

        $this->cashService->storeTransaction($request, $so->company_id);
    }
}
