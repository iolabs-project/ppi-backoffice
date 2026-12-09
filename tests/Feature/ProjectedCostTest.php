<?php

use App\Models\User;
use App\Services\ProjectedCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

// One product with 10 on hand at 1,000 in G1, and a second warehouse G2 with nothing on hand
function projectionBasics(array $permissions = []): array
{
    $companyID = DB::table('companies')->insertGetId(['code' => 'PPI', 'name' => 'PPI']);
    config(['context.selected_company_id' => $companyID]);
    $user = User::query()->create(['username' => 'tester', 'password' => 'password']);
    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }
    test()->actingAs($user);

    $supplierID = DB::table('contacts')->insertGetId(['company_id' => $companyID, 'name' => 'Supplier', 'is_supplier' => true]);
    $unitID = DB::table('units')->insertGetId(['name' => 'Pcs', 'symbol' => 'pcs']);
    $categoryID = DB::table('product_categories')->insertGetId(['company_id' => $companyID, 'name' => 'Umum']);
    $productID = DB::table('products')->insertGetId([
        'company_id' => $companyID, 'category_id' => $categoryID, 'unit_id' => $unitID,
        'name' => 'Pupuk', 'code' => 'P-001', 'batch_prefix' => 'P',
    ]);
    [$g1, $g2] = collect(['G1', 'G2'])->map(fn($code) => DB::table('warehouses')->insertGetId([
        'company_id' => $companyID, 'name' => "Gudang {$code}", 'code' => $code,
    ]))->all();
    DB::table('product_stocks')->insert([
        'company_id' => $companyID, 'product_id' => $productID, 'warehouse_id' => $g1,
        'quantity' => 10, 'reserved_quantity' => 0, 'average_unit_cost' => 1000,
    ]);
    $accountID = DB::table('chart_of_accounts')->insertGetId([
        'company_id' => $companyID, 'category_id' => DB::table('account_categories')->insertGetId(['name' => 'Akun']),
        'code' => '6-1001', 'name' => 'Ongkir',
    ]);

    return compact('companyID', 'user', 'supplierID', 'productID', 'g1', 'g2', 'accountID');
}

// A PO line: quantity × price with a line discount, part already received, plus PO header discount and costs
function projectionPO(array $f, array $po): int
{
    $quantity = $po['quantity'];
    $subtotal = $quantity * $po['price'];
    $lineDiscount = $subtotal * ($po['line_discount'] ?? 0) / 100;
    $purchaseOrderID = DB::table('purchase_orders')->insertGetId([
        'company_id' => $f['companyID'], 'supplier_id' => $f['supplierID'], 'warehouse_id' => $po['warehouse'],
        'number' => $po['number'], 'order_date' => now(), 'status' => $po['status'] ?? 'open', 'created_by' => $f['user']->id,
        'discount_percentage' => $po['header_discount'] ?? 0,
    ]);
    DB::table('purchase_order_items')->insert([
        'purchase_order_id' => $purchaseOrderID, 'product_id' => $f['productID'], 'quantity' => $quantity,
        'received_quantity' => $po['received'] ?? 0, 'unit_price' => $po['price'], 'subtotal' => $subtotal,
        'discount_percentage' => $po['line_discount'] ?? 0, 'discount_amount' => $lineDiscount, 'total_amount' => $subtotal - $lineDiscount,
    ]);
    foreach ($po['costs'] ?? [] as [$amount, $isInventoryCost]) {
        DB::table('purchase_order_costs')->insert([
            'purchase_order_id' => $purchaseOrderID, 'account_id' => $f['accountID'], 'amount' => $amount,
            'billed_by' => 'supplier', 'is_inventory_cost' => $isInventoryCost,
        ]);
    }

    return $purchaseOrderID;
}

test('incoming lines value the remaining quantity the way the goods receipt will', function () {
    $f = projectionBasics();
    // 10 × 1,000, 10% line discount, 10% header discount, 500 inventory cost, 200 other cost, 4 already received
    projectionPO($f, [
        'number' => 'PO-1', 'warehouse' => $f['g1'], 'quantity' => 10, 'price' => 1000, 'received' => 4,
        'line_discount' => 10, 'header_discount' => 10, 'costs' => [[500, true], [200, false]],
    ]);

    $lines = app(ProjectedCostService::class)->fetchIncomingLines($f['companyID']);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['remaining_quantity'])->toBe(6.0)
        ->and(round($lines[0]['unit_cost'], 4))->toBe(860.0); // 900 × 0.9 + 500 / 10
});

test('only open POs with something left to receive count', function () {
    $f = projectionBasics();
    projectionPO($f, ['number' => 'PO-DRAFT', 'warehouse' => $f['g1'], 'quantity' => 5, 'price' => 1000, 'status' => 'draft']);
    projectionPO($f, ['number' => 'PO-CLOSED', 'warehouse' => $f['g1'], 'quantity' => 5, 'price' => 1000, 'status' => 'closed']);
    projectionPO($f, ['number' => 'PO-CANCEL', 'warehouse' => $f['g1'], 'quantity' => 5, 'price' => 1000, 'status' => 'cancelled']);
    projectionPO($f, ['number' => 'PO-DONE', 'warehouse' => $f['g1'], 'quantity' => 5, 'price' => 1000, 'received' => 5]);
    projectionPO($f, ['number' => 'PO-OPEN', 'warehouse' => $f['g1'], 'quantity' => 5, 'price' => 1000]);

    $lines = app(ProjectedCostService::class)->fetchIncomingLines($f['companyID']);

    expect($lines->pluck('purchase_order_number')->all())->toBe(['PO-OPEN']);
});

test('projection blends stock on hand with incoming POs per warehouse and per product', function () {
    $f = projectionBasics();
    projectionPO($f, ['number' => 'PO-1', 'warehouse' => $f['g1'], 'quantity' => 10, 'price' => 1200]);
    projectionPO($f, ['number' => 'PO-2', 'warehouse' => $f['g2'], 'quantity' => 5, 'price' => 1500]);
    $service = app(ProjectedCostService::class);

    $byWarehouse = $service->fetchProjectionByWarehouse($f['companyID'], [$f['productID']]);
    $g1 = $byWarehouse->get($f['productID'] . '-' . $f['g1']);
    $g2 = $byWarehouse->get($f['productID'] . '-' . $f['g2']);
    $total = $service->fetchProjectionByProduct($f['companyID'], [$f['productID']])->get($f['productID']);

    expect($g1['average_unit_cost'])->toEqual(1000)
        ->and($g1['incoming_quantity'])->toEqual(10)
        ->and($g1['projected_unit_cost'])->toEqual(1100)    // (10,000 + 12,000) / 20
        ->and($g2['on_hand_quantity'])->toEqual(0)
        ->and($g2['projected_unit_cost'])->toEqual(1500)    // nothing on hand, only the PO
        ->and($total['incoming_quantity'])->toEqual(15)
        ->and($total['projected_unit_cost'])->toEqual(1180); // (10,000 + 12,000 + 7,500) / 25
});

test('stock datatable shows incoming qty and projected HPP, including a warehouse with only a PO', function () {
    $f = projectionBasics(['finances.stocks.view']);
    projectionPO($f, ['number' => 'PO-1', 'warehouse' => $f['g1'], 'quantity' => 10, 'price' => 1200]);
    projectionPO($f, ['number' => 'PO-2', 'warehouse' => $f['g2'], 'quantity' => 5, 'price' => 1500]);

    $row = $this->getJson(route('finances.stocks.datatable'))->assertOk()->json('data.0');
    $warehouses = collect($row['warehouses'])->keyBy(fn($w) => $w['warehouse']['code']);

    expect($row['average_unit_cost'])->toEqual(1000)
        ->and($row['incoming_quantity'])->toEqual(15)
        ->and($row['projected_unit_cost'])->toEqual(1180)
        ->and($warehouses['G1']['projected_unit_cost'])->toEqual(1100)
        ->and($warehouses['G2']['quantity'])->toEqual(0)
        ->and($warehouses['G2']['incoming_quantity'])->toEqual(5)
        ->and($warehouses['G2']['projected_unit_cost'])->toEqual(1500);
});

test('stock datatable keeps the current HPP as projection when nothing is incoming', function () {
    $f = projectionBasics(['finances.stocks.view']);

    $row = $this->getJson(route('finances.stocks.datatable'))->assertOk()->json('data.0');

    expect($row['incoming_quantity'])->toEqual(0)
        ->and($row['projected_unit_cost'])->toEqual(1000)
        ->and($row['warehouses'])->toHaveCount(1);
});

test('the PO form endpoint returns the warehouse projection without the PO being edited', function () {
    $f = projectionBasics(['purchasing.purchase-orders.edit']);
    $editedID = projectionPO($f, ['number' => 'PO-EDIT', 'warehouse' => $f['g1'], 'quantity' => 10, 'price' => 2000]);
    projectionPO($f, ['number' => 'PO-OTHER', 'warehouse' => $f['g1'], 'quantity' => 10, 'price' => 1200]);
    projectionPO($f, ['number' => 'PO-G2', 'warehouse' => $f['g2'], 'quantity' => 10, 'price' => 9000]);

    $row = $this->getJson(route('purchasings.purchase_orders.projected_costs', [
        'warehouse_id' => $f['g1'], 'product_ids' => [$f['productID']], 'exclude_id' => $editedID,
    ]))->assertOk()->json((string) $f['productID']);

    expect($row['on_hand_quantity'])->toEqual(10)
        ->and($row['incoming_quantity'])->toEqual(10)
        ->and($row['incoming_value'])->toEqual(12000);
});

test('the PO form endpoint needs PO create or edit access', function () {
    $f = projectionBasics(['purchasing.purchase-orders.view']);

    $this->getJson(route('purchasings.purchase_orders.projected_costs', [
        'warehouse_id' => $f['g1'], 'product_ids' => [$f['productID']],
    ]))->assertForbidden();
});

test('product page shows current and projected HPP with the open POs behind it', function () {
    $f = projectionBasics(['master.products.view']);
    projectionPO($f, ['number' => 'PO-1', 'warehouse' => $f['g1'], 'quantity' => 10, 'price' => 1200]);

    $this->get(route('master.products.show', $f['productID']))
        ->assertOk()
        ->assertSee('HPP &amp; Proyeksi', false)
        ->assertSee('1,100.00')
        ->assertSee('PO-1');
});

test('the SO product list carries projected HPP, so a warehouse with only an Open PO still has a cost', function () {
    $f = projectionBasics();
    projectionPO($f, ['number' => 'PO-1', 'warehouse' => $f['g1'], 'quantity' => 10, 'price' => 2000]);
    projectionPO($f, ['number' => 'PO-2', 'warehouse' => $f['g2'], 'quantity' => 5, 'price' => 1500]);

    $rows = app(\App\Services\Master\ProductService::class)->fetchProductDataWithUnitCost($f['companyID'])->keyBy('warehouse_id');

    // G1: 10 on hand at 1,000 plus 10 incoming at 2,000; G2: nothing on hand, 5 incoming at 1,500
    expect((float) $rows[$f['g1']]->average_unit_cost)->toBe(1000.0)
        ->and($rows[$f['g1']]->projected_unit_cost)->toBe(1500.0)
        ->and((float) $rows[$f['g2']]->average_unit_cost)->toBe(0.0)
        ->and($rows[$f['g2']]->projected_unit_cost)->toBe(1500.0);
});
