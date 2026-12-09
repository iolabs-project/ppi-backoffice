<?php

use App\Enums\AccountSettingEnum;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Purchasing\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// One finished GR for the given lines and a draft PI on the same PO.
// Each line: received, onHand (left in stock), cost (GR unit cost).
function piCostFixture(array $lines): array
{
    $companyID = DB::table('companies')->insertGetId(['code' => 'PPI', 'name' => 'PPI']);
    config(['context.selected_company_id' => $companyID]);
    $user = User::query()->create(['username' => 'tester', 'password' => 'password']);
    test()->actingAs($user);

    $supplierID = DB::table('contacts')->insertGetId(['company_id' => $companyID, 'name' => 'Supplier', 'is_supplier' => true]);
    $warehouseID = DB::table('warehouses')->insertGetId(['company_id' => $companyID, 'name' => 'Gudang', 'code' => 'WH-001']);
    $unitID = DB::table('units')->insertGetId(['name' => 'Pcs', 'symbol' => 'pcs']);
    $productCategoryID = DB::table('product_categories')->insertGetId(['company_id' => $companyID, 'name' => 'Umum']);
    $purchaseOrderID = DB::table('purchase_orders')->insertGetId([
        'company_id' => $companyID, 'supplier_id' => $supplierID, 'warehouse_id' => $warehouseID, 'number' => 'PO-1',
        'order_date' => now(), 'status' => 'closed', 'created_by' => $user->id,
    ]);
    $goodsReceiptID = DB::table('goods_receipts')->insertGetId([
        'company_id' => $companyID, 'purchase_order_id' => $purchaseOrderID, 'supplier_id' => $supplierID, 'warehouse_id' => $warehouseID,
        'number' => 'GR-1', 'receipt_date' => now(), 'status' => 'finished', 'created_by' => $user->id,
    ]);
    $purchaseInvoiceID = DB::table('purchase_invoices')->insertGetId([
        'company_id' => $companyID, 'purchase_order_id' => $purchaseOrderID, 'supplier_id' => $supplierID, 'warehouse_id' => $warehouseID,
        'number' => 'PI-1', 'invoice_date' => now(), 'due_date' => now(), 'status' => 'draft', 'created_by' => $user->id,
    ]);

    $rows = [];
    foreach ($lines as $i => $line) {
        $productID = DB::table('products')->insertGetId([
            'company_id' => $companyID, 'category_id' => $productCategoryID, 'unit_id' => $unitID,
            'name' => "Produk $i", 'code' => "P-$i", 'batch_prefix' => "P$i",
        ]);
        $purchaseOrderItemID = DB::table('purchase_order_items')->insertGetId([
            'purchase_order_id' => $purchaseOrderID, 'product_id' => $productID,
            'quantity' => $line['received'], 'received_quantity' => $line['received'], 'unit_price' => $line['cost'],
        ]);
        $goodsReceiptItemID = DB::table('goods_receipt_items')->insertGetId([
            'goods_receipt_id' => $goodsReceiptID, 'purchase_order_item_id' => $purchaseOrderItemID, 'product_id' => $productID,
            'batch_number' => "B-$i", 'expected_quantity' => $line['received'], 'shrinkage_quantity' => 0,
            'received_quantity' => $line['received'], 'unit_price' => $line['cost'], 'unit_cost' => $line['cost'],
        ]);
        $batchID = DB::table('product_batches')->insertGetId([
            'company_id' => $companyID, 'product_id' => $productID, 'goods_receipt_item_id' => $goodsReceiptItemID,
            'batch_number' => "B-$i", 'initial_quantity' => $line['received'], 'unit_cost' => $line['cost'],
        ]);
        DB::table('product_batch_stocks')->insert([
            'product_batch_id' => $batchID, 'warehouse_id' => $warehouseID, 'quantity' => $line['onHand'], 'reserved_quantity' => 0,
        ]);
        $rows[] = compact('productID', 'purchaseOrderItemID', 'goodsReceiptItemID', 'batchID');
    }

    return compact('companyID', 'supplierID', 'warehouseID', 'purchaseOrderID', 'purchaseInvoiceID', 'rows');
}

// Adds a PI line (qty × price, line discount %) for fixture row $row
function piCostLine(array $f, int $row, float $quantity, float $unitPrice, float $discountPercentage = 0): void
{
    $subtotal = $quantity * $unitPrice;
    $discount = $subtotal * $discountPercentage / 100;
    PurchaseInvoiceItem::create([
        'purchase_invoice_id' => $f['purchaseInvoiceID'],
        'goods_receipt_item_id' => $f['rows'][$row]['goodsReceiptItemID'],
        'purchase_order_item_id' => $f['rows'][$row]['purchaseOrderItemID'],
        'product_id' => $f['rows'][$row]['productID'],
        'quantity' => $quantity, 'unit_price' => $unitPrice, 'subtotal' => $subtotal,
        'discount_percentage' => $discountPercentage, 'discount_amount' => $discount, 'total_amount' => $subtotal - $discount,
    ]);
}

function piCostBatchCost(array $f, int $row): float
{
    return (float) DB::table('product_batches')->where('id', $f['rows'][$row]['batchID'])->value('unit_cost');
}

function piCostApply(array $f): void
{
    app(InventoryService::class)->updateUnitCostFromPI(PurchaseInvoice::findOrFail($f['purchaseInvoiceID']));
}

test('an invoice at the receipt price leaves the batch cost alone', function () {
    $f = piCostFixture([['received' => 10, 'onHand' => 10, 'cost' => 500]]);
    piCostLine($f, 0, 10, 500);

    piCostApply($f);

    expect(piCostBatchCost($f, 0))->toBe(500.0)
        ->and(DB::table('inventory_transactions')->where('type', 'cost_adjustment')->count())->toBe(0);
});

test('a partial invoice at the receipt price does not lower the cost', function () {
    $f = piCostFixture([['received' => 10, 'onHand' => 10, 'cost' => 500]]);
    piCostLine($f, 0, 4, 500);

    piCostApply($f);

    expect(piCostBatchCost($f, 0))->toBe(500.0);
});

test('two partial invoices at a new price end at that price', function () {
    $f = piCostFixture([['received' => 10, 'onHand' => 10, 'cost' => 500]]);
    piCostLine($f, 0, 4, 600);
    piCostApply($f);
    expect(piCostBatchCost($f, 0))->toBe(540.0);

    DB::table('purchase_invoice_items')->delete();
    piCostLine($f, 0, 6, 600);
    piCostApply($f);

    expect(piCostBatchCost($f, 0))->toBe(600.0);
});

test('stock already sold does not push its share onto the units left', function () {
    $f = piCostFixture([['received' => 10, 'onHand' => 6, 'cost' => 500]]);
    piCostLine($f, 0, 10, 600);

    piCostApply($f);

    expect(piCostBatchCost($f, 0))->toBe(600.0)
        ->and((float) DB::table('product_stocks')->where('product_id', $f['rows'][0]['productID'])->value('average_unit_cost'))->toBe(600.0)
        ->and((float) DB::table('product_stocks')->where('product_id', $f['rows'][0]['productID'])->value('quantity'))->toBe(6.0);
});

test('a batch sold out before the invoice no longer fails', function () {
    $f = piCostFixture([['received' => 10, 'onHand' => 0, 'cost' => 500]]);
    piCostLine($f, 0, 10, 600);

    piCostApply($f);

    expect(piCostBatchCost($f, 0))->toBe(600.0)
        ->and(DB::table('inventory_transactions')->where('type', 'cost_adjustment')->count())->toBe(0);
});

test('a price change on one product does not move another product on the same invoice', function () {
    $f = piCostFixture([
        ['received' => 10, 'onHand' => 10, 'cost' => 500],
        ['received' => 10, 'onHand' => 10, 'cost' => 1000],
    ]);
    piCostLine($f, 0, 10, 500);
    piCostLine($f, 1, 10, 1100);

    piCostApply($f);

    expect(piCostBatchCost($f, 0))->toBe(500.0)
        ->and(piCostBatchCost($f, 1))->toBe(1100.0);
});

test('header discount is shared by value and inventory costs by quantity', function () {
    $f = piCostFixture([
        ['received' => 10, 'onHand' => 10, 'cost' => 500],
        ['received' => 10, 'onHand' => 10, 'cost' => 1500],
    ]);
    piCostLine($f, 0, 10, 500);
    piCostLine($f, 1, 10, 1500);
    // Subtotal 20,000: a 10% header discount (2,000) takes 500 off line 1 and 1,500 off line 2.
    // A 400 inventory cost adds 200 to each line (same quantity).
    DB::table('purchase_invoices')->where('id', $f['purchaseInvoiceID'])->update(['discount_amount' => 2000]);
    $accountID = DB::table('chart_of_accounts')->insertGetId([
        'company_id' => $f['companyID'], 'category_id' => DB::table('account_categories')->insertGetId(['name' => 'Akun']),
        'code' => '1-1401', 'name' => 'Persediaan',
    ]);
    DB::table('purchase_invoice_costs')->insert([
        ['purchase_invoice_id' => $f['purchaseInvoiceID'], 'account_id' => $accountID, 'amount' => 400, 'is_inventory_cost' => true],
        ['purchase_invoice_id' => $f['purchaseInvoiceID'], 'account_id' => $accountID, 'amount' => 999, 'is_inventory_cost' => false],
    ]);

    piCostApply($f);

    expect(piCostBatchCost($f, 0))->toBe(470.0)   // (5,000 − 500 + 200) / 10
        ->and(piCostBatchCost($f, 1))->toBe(1370.0); // (15,000 − 1,500 + 200) / 10
});

test('opening a purchase invoice corrects the batch cost', function () {
    $f = piCostFixture([['received' => 10, 'onHand' => 10, 'cost' => 500]]);
    $categoryID = DB::table('account_categories')->insertGetId(['name' => 'Akun']);
    foreach ([AccountSettingEnum::ACCOUNT_PAYABLE, AccountSettingEnum::GRNI, AccountSettingEnum::INPUT_TAX, AccountSettingEnum::INVENTORY, AccountSettingEnum::COGS] as $setting) {
        $accountID = DB::table('chart_of_accounts')->insertGetId([
            'company_id' => $f['companyID'], 'category_id' => $categoryID, 'code' => $setting->value, 'name' => $setting->value,
        ]);
        DB::table('account_settings')->insert(['company_id' => $f['companyID'], 'setting_key' => $setting->value, 'account_id' => $accountID]);
    }

    app(PurchaseInvoiceService::class)->updatePurchaseInvoice(Request::create('/', 'POST', [
        'supplier_id' => $f['supplierID'], 'warehouse_id' => $f['warehouseID'], 'number' => 'PI-1',
        'invoice_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'payment_terms' => 'cash',
        'discount_percentage' => 0, 'tax_percentage' => 0, 'down_payment_amount' => 0, 'status' => 'open',
        'details' => [[
            'goods_receipt_item_id' => $f['rows'][0]['goodsReceiptItemID'], 'purchase_order_item_id' => $f['rows'][0]['purchaseOrderItemID'],
            'product_id' => $f['rows'][0]['productID'], 'quantity' => 4, 'unit_price' => 750,
        ]],
    ]), $f['purchaseInvoiceID']);

    expect(piCostBatchCost($f, 0))->toBe(600.0); // 500 + 4 × 250 / 10
});
