<?php

use App\Enums\AccountSettingEnum;
use App\Models\DeliveryOrder;
use App\Models\User;
use App\Services\JournalService;
use App\Services\Finance\CashService;
use App\Services\Purchasing\GoodsReceiptService;
use App\Services\Purchasing\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// A PO for 10 × 1,000 with the given header discount, received in full through the real GR service
function purchaseLedgerReceive(float $poDiscountPercentage, array $grCosts = []): array
{
    $companyID = DB::table('companies')->insertGetId(['code' => 'PPI', 'name' => 'PPI']);
    config(['context.selected_company_id' => $companyID]);
    $user = User::query()->create(['username' => 'tester', 'password' => 'password']);
    test()->actingAs($user);

    $categoryID = DB::table('account_categories')->insertGetId(['name' => 'Akun']);
    $accounts = [];
    foreach ([
        AccountSettingEnum::INVENTORY, AccountSettingEnum::GRNI, AccountSettingEnum::ACCOUNT_PAYABLE,
        AccountSettingEnum::INPUT_TAX, AccountSettingEnum::PURCHASE_DISCOUNT, AccountSettingEnum::COGS,
    ] as $setting) {
        $accounts[$setting->value] = DB::table('chart_of_accounts')->insertGetId([
            'company_id' => $companyID, 'category_id' => $categoryID, 'code' => $setting->value, 'name' => $setting->value,
        ]);
        DB::table('account_settings')->insert(['company_id' => $companyID, 'setting_key' => $setting->value, 'account_id' => $accounts[$setting->value]]);
    }
    $accounts['freight'] = DB::table('chart_of_accounts')->insertGetId([
        'company_id' => $companyID, 'category_id' => $categoryID, 'code' => 'freight', 'name' => 'Ongkir',
    ]);

    $supplierID = DB::table('contacts')->insertGetId(['company_id' => $companyID, 'name' => 'Supplier', 'is_supplier' => true]);
    $warehouseID = DB::table('warehouses')->insertGetId(['company_id' => $companyID, 'name' => 'Gudang', 'code' => 'WH-001']);
    $unitID = DB::table('units')->insertGetId(['name' => 'Pcs', 'symbol' => 'pcs']);
    $productCategoryID = DB::table('product_categories')->insertGetId(['company_id' => $companyID, 'name' => 'Umum']);
    $productID = DB::table('products')->insertGetId([
        'company_id' => $companyID, 'category_id' => $productCategoryID, 'unit_id' => $unitID,
        'name' => 'Produk', 'code' => 'P-1', 'batch_prefix' => 'P',
    ]);
    $purchaseOrderID = DB::table('purchase_orders')->insertGetId([
        'company_id' => $companyID, 'supplier_id' => $supplierID, 'warehouse_id' => $warehouseID, 'number' => 'PO-1',
        'order_date' => now(), 'status' => 'open', 'created_by' => $user->id, 'subtotal' => 10000,
        'discount_percentage' => $poDiscountPercentage, 'discount_amount' => 10000 * $poDiscountPercentage / 100,
    ]);
    $purchaseOrderItemID = DB::table('purchase_order_items')->insertGetId([
        'purchase_order_id' => $purchaseOrderID, 'product_id' => $productID, 'quantity' => 10, 'unit_price' => 1000,
    ]);
    $goodsReceiptID = DB::table('goods_receipts')->insertGetId([
        'company_id' => $companyID, 'purchase_order_id' => $purchaseOrderID, 'supplier_id' => $supplierID, 'warehouse_id' => $warehouseID,
        'number' => 'GR-1', 'receipt_date' => now(), 'status' => 'draft', 'created_by' => $user->id,
    ]);

    app(GoodsReceiptService::class)->updateGoodsReceipt(Request::create('/', 'POST', [
        'receipt_date' => now()->toDateString(), 'status' => 'finished', 'transportation_number' => 'TRK-1',
        'details' => [[
            'purchase_order_item_id' => $purchaseOrderItemID, 'product_id' => $productID,
            'expected_quantity' => 10, 'received_quantity' => 10, 'unit_price' => 1000, 'discount_percentage' => 0,
        ]],
        'costs' => array_map(fn($amount) => ['account_id' => $accounts['freight'], 'amount' => $amount, 'is_inventory_cost' => true], $grCosts),
    ]), $goodsReceiptID);

    $goodsReceiptItemID = DB::table('goods_receipt_items')->where('goods_receipt_id', $goodsReceiptID)->value('id');
    $purchaseInvoiceID = DB::table('purchase_invoices')->insertGetId([
        'company_id' => $companyID, 'purchase_order_id' => $purchaseOrderID, 'supplier_id' => $supplierID, 'warehouse_id' => $warehouseID,
        'number' => 'PI-1', 'invoice_date' => now(), 'due_date' => now(), 'status' => 'draft', 'created_by' => $user->id,
    ]);

    return compact('companyID', 'supplierID', 'warehouseID', 'productID', 'purchaseOrderItemID', 'goodsReceiptItemID', 'purchaseInvoiceID', 'accounts', 'purchaseOrderID');
}

function purchaseLedgerInvoice(array $f, float $quantity, float $unitPrice, float $discountPercentage = 0, array $costs = [], float $taxPercentage = 0): void
{
    app(PurchaseInvoiceService::class)->updatePurchaseInvoice(Request::create('/', 'POST', [
        'supplier_id' => $f['supplierID'], 'warehouse_id' => $f['warehouseID'],
        'number' => DB::table('purchase_invoices')->where('id', $f['purchaseInvoiceID'])->value('number'),
        'invoice_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'payment_terms' => 'cash',
        'discount_percentage' => $discountPercentage, 'tax_percentage' => $taxPercentage, 'down_payment_amount' => 0, 'status' => 'open',
        'details' => [[
            'goods_receipt_item_id' => $f['goodsReceiptItemID'], 'purchase_order_item_id' => $f['purchaseOrderItemID'],
            'product_id' => $f['productID'], 'quantity' => $quantity, 'unit_price' => $unitPrice,
        ]],
        'costs' => $costs,
    ]), $f['purchaseInvoiceID']);
}

// Takes units out of the batch as if a delivery had shipped them
function purchaseLedgerSell(float $quantity): void
{
    DB::table('product_batch_stocks')->decrement('quantity', $quantity);
}

function purchaseLedgerBalance(array $f, string $account): float
{
    return round(app(CashService::class)->fetchAccountBalance($f['accounts'][$account]), 2);
}

function purchaseLedgerStockValue(): float
{
    return round((float) DB::table('product_batch_stocks as s')
        ->join('product_batches as b', 'b.id', '=', 's.product_batch_id')
        ->sum(DB::raw('s.quantity * b.unit_cost')), 2);
}

test('a goods receipt takes the PO header discount into the batch cost and journal', function () {
    $f = purchaseLedgerReceive(10);

    expect((float) DB::table('product_batches')->value('unit_cost'))->toBe(900.0)
        ->and((float) DB::table('goods_receipt_items')->value('unit_cost'))->toBe(900.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(9000.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(-9000.0);
});

test('an invoice with the same header discount leaves inventory equal to stock and clears GRNI', function () {
    $f = purchaseLedgerReceive(10);
    purchaseLedgerInvoice($f, 10, 1000, 10);

    expect(purchaseLedgerStockValue())->toBe(9000.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(9000.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(0.0)
        ->and(purchaseLedgerBalance($f, 'purchase_discount'))->toBe(0.0)
        ->and(purchaseLedgerBalance($f, 'account_payable'))->toBe(-9000.0);
});

test('a higher invoice price moves inventory up with the stock and clears GRNI', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerInvoice($f, 10, 1100);

    expect(purchaseLedgerStockValue())->toBe(11000.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(11000.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(0.0)
        ->and(purchaseLedgerBalance($f, 'cogs'))->toBe(0.0);
});

test('a lower invoice price is credited to inventory', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerInvoice($f, 10, 950);

    expect(purchaseLedgerStockValue())->toBe(9500.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(9500.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(0.0);
});

test('the share of units already sold goes to COGS', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerSell(4);
    // The delivery took 4 × 1,000 out of inventory at the old cost
    app(JournalService::class)->post(null, DeliveryOrder::class, 1, 'DO-1', [
        ['account_id' => $f['accounts']['cogs'], 'debit' => 4000],
        ['account_id' => $f['accounts']['inventory'], 'credit' => 4000],
    ]);

    purchaseLedgerInvoice($f, 10, 1100);

    expect(purchaseLedgerStockValue())->toBe(6600.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(6600.0)
        ->and(purchaseLedgerBalance($f, 'cogs'))->toBe(4400.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(0.0);
});

test('partial invoices clear GRNI step by step', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerInvoice($f, 4, 1000);

    expect(purchaseLedgerBalance($f, 'grni'))->toBe(-6000.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(10000.0)
        ->and(purchaseLedgerStockValue())->toBe(10000.0);
});

test('inventory costs repeated on the invoice clear GRNI, other costs and tax keep their accounts', function () {
    $f = purchaseLedgerReceive(0, [500]);
    expect((float) DB::table('product_batches')->value('unit_cost'))->toBe(1050.0);

    purchaseLedgerInvoice($f, 10, 1000, 0, [
        ['account_id' => $f['accounts']['freight'], 'amount' => 500, 'is_inventory_cost' => true],
        ['account_id' => $f['accounts']['freight'], 'amount' => 200, 'is_inventory_cost' => false],
    ], 11);

    expect(purchaseLedgerStockValue())->toBe(10500.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(10500.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(0.0)
        ->and(purchaseLedgerBalance($f, 'freight'))->toBe(200.0)
        ->and(purchaseLedgerBalance($f, 'input_tax'))->toBe(1100.0)
        ->and(purchaseLedgerBalance($f, 'account_payable'))->toBe(-11800.0);
});

function purchaseLedgerCancel(array $f): void
{
    app(PurchaseInvoiceService::class)->cancelPurchaseInvoice($f['purchaseInvoiceID']);
}

function purchaseLedgerBatchCost(): float
{
    return round((float) DB::table('product_batches')->value('unit_cost'), 4);
}

test('cancelling an invoice puts the batch cost and ledger back to the goods receipt', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerInvoice($f, 10, 1100);
    purchaseLedgerCancel($f);

    expect(purchaseLedgerBatchCost())->toBe(1000.0)
        ->and((float) DB::table('product_stocks')->value('average_unit_cost'))->toBe(1000.0)
        ->and(purchaseLedgerStockValue())->toBe(10000.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(10000.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(-10000.0)
        ->and(purchaseLedgerBalance($f, 'cogs'))->toBe(0.0)
        ->and(purchaseLedgerBalance($f, 'account_payable'))->toBe(0.0);
});

test('cancelling after some units sold at the invoiced cost moves their difference out of COGS', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerInvoice($f, 10, 1100);
    // A delivery ships 4 units at the corrected cost of 1,100
    purchaseLedgerSell(4);
    app(JournalService::class)->post(null, DeliveryOrder::class, 1, 'DO-1', [
        ['account_id' => $f['accounts']['cogs'], 'debit' => 4400],
        ['account_id' => $f['accounts']['inventory'], 'credit' => 4400],
    ]);

    purchaseLedgerCancel($f);

    expect(purchaseLedgerBatchCost())->toBe(1000.0)
        ->and(purchaseLedgerStockValue())->toBe(6000.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(6000.0)
        ->and(purchaseLedgerBalance($f, 'cogs'))->toBe(4000.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(-10000.0);
});

test('cancelling a cheaper invoice after a sale moves the difference back the other way', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerInvoice($f, 10, 900);
    purchaseLedgerSell(5);
    app(JournalService::class)->post(null, DeliveryOrder::class, 1, 'DO-1', [
        ['account_id' => $f['accounts']['cogs'], 'debit' => 4500],
        ['account_id' => $f['accounts']['inventory'], 'credit' => 4500],
    ]);

    purchaseLedgerCancel($f);

    expect(purchaseLedgerBatchCost())->toBe(1000.0)
        ->and(purchaseLedgerStockValue())->toBe(5000.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(5000.0)
        ->and(purchaseLedgerBalance($f, 'cogs'))->toBe(5000.0);
});

test('cancelling one of two partial invoices keeps the other one\'s correction', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerInvoice($f, 4, 1100);
    $firstInvoiceID = $f['purchaseInvoiceID'];

    $f['purchaseInvoiceID'] = DB::table('purchase_invoices')->insertGetId([
        'company_id' => $f['companyID'], 'purchase_order_id' => DB::table('purchase_orders')->value('id'), 'supplier_id' => $f['supplierID'],
        'warehouse_id' => $f['warehouseID'], 'number' => 'PI-2', 'invoice_date' => now(), 'due_date' => now(), 'status' => 'draft',
        'created_by' => auth()->id(),
    ]);
    purchaseLedgerInvoice($f, 6, 1200);
    expect(purchaseLedgerBatchCost())->toBe(1160.0); // 1,000 + (4 × 100 + 6 × 200) / 10

    app(PurchaseInvoiceService::class)->cancelPurchaseInvoice($firstInvoiceID);

    expect(purchaseLedgerBatchCost())->toBe(1120.0) // only the second invoice's 6 × 200 / 10 is left
        ->and(purchaseLedgerStockValue())->toBe(11200.0)
        ->and(purchaseLedgerBalance($f, 'inventory'))->toBe(11200.0)
        ->and(purchaseLedgerBalance($f, 'grni'))->toBe(-4000.0);
});

test('cancelling a draft invoice leaves the batch cost alone', function () {
    $f = purchaseLedgerReceive(0);
    purchaseLedgerCancel($f);

    expect(purchaseLedgerBatchCost())->toBe(1000.0)
        ->and(DB::table('inventory_transactions')->where('type', 'cost_adjustment')->count())->toBe(0);
});

test('the transportation number becomes the batch number, with a suffix when it comes back', function () {
    $f = purchaseLedgerReceive(0);
    expect(DB::table('product_batches')->pluck('batch_number')->all())->toBe(['TRK-1']);

    foreach (['GR-2', 'GR-3'] as $number) {
        $goodsReceiptID = DB::table('goods_receipts')->insertGetId([
            'company_id' => $f['companyID'], 'purchase_order_id' => $f['purchaseOrderID'], 'supplier_id' => $f['supplierID'],
            'warehouse_id' => $f['warehouseID'], 'number' => $number, 'receipt_date' => now(), 'status' => 'draft', 'created_by' => auth()->id(),
        ]);
        app(GoodsReceiptService::class)->updateGoodsReceipt(Request::create('/', 'POST', [
            'receipt_date' => now()->toDateString(), 'status' => 'finished', 'transportation_number' => 'TRK-1',
            'details' => [[
                'purchase_order_item_id' => $f['purchaseOrderItemID'], 'product_id' => $f['productID'],
                'expected_quantity' => 1, 'received_quantity' => 1, 'unit_price' => 1000, 'discount_percentage' => 0,
            ]],
        ]), $goodsReceiptID);
    }

    expect(DB::table('product_batches')->orderBy('id')->pluck('batch_number')->all())->toBe(['TRK-1', 'TRK-1-2', 'TRK-1-3'])
        ->and(DB::table('goods_receipt_items')->orderBy('id')->pluck('batch_number')->all())->toBe(['TRK-1', 'TRK-1-2', 'TRK-1-3']);
});
