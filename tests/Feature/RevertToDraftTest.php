<?php

use App\Models\User;
use App\Services\Finance\CashService;
use App\Services\JournalService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Sales\SalesOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

/**
 * Open order with a 300 down payment paid from a cash account holding 1000.
 * The signed-in user is a regular user (no Super Admin), as anyone may send an order back to draft.
 */
function revertFixture(string $table, string $itemTable, string $service, string $method, string $contactColumn, string $settingKey): array
{
    $companyID = DB::table('companies')->insertGetId(['code' => 'PPI', 'name' => 'PPI']);
    config(['context.selected_company_id' => $companyID]);
    $user = User::query()->create(['username' => 'tester', 'password' => 'password']);
    test()->actingAs($user);
    $contactID = DB::table('contacts')->insertGetId(['company_id' => $companyID, 'name' => 'Kontak', 'is_customer' => true]);
    $warehouseID = DB::table('warehouses')->insertGetId(['company_id' => $companyID, 'name' => 'Gudang', 'code' => 'WH-001']);

    $categoryID = DB::table('account_categories')->insertGetId(['name' => 'Akun']);
    [$cashID, $downPaymentID, $equityID] = collect(['1-1001', '1-1301', '3-1001'])
        ->map(fn($code) => DB::table('chart_of_accounts')->insertGetId([
            'company_id' => $companyID, 'category_id' => $categoryID, 'code' => $code, 'name' => $code,
        ]))
        ->all();
    DB::table('account_settings')->insert(['company_id' => $companyID, 'account_id' => $downPaymentID, 'setting_key' => $settingKey]);
    app(JournalService::class)->post(null, null, null, 'Modal awal', [
        ['account_id' => $cashID, 'debit' => 1000],
        ['account_id' => $equityID, 'credit' => 1000],
    ]);

    $unitID = DB::table('units')->insertGetId(['name' => 'Pcs', 'symbol' => 'pcs']);
    $productCategoryID = DB::table('product_categories')->insertGetId(['company_id' => $companyID, 'name' => 'Umum']);
    $productID = DB::table('products')->insertGetId([
        'company_id' => $companyID, 'category_id' => $productCategoryID, 'unit_id' => $unitID,
        'name' => 'Produk', 'code' => 'P-1', 'batch_prefix' => 'P',
    ]);
    $orderID = DB::table($table)->insertGetId([
        'company_id' => $companyID, $contactColumn => $contactID, 'warehouse_id' => $warehouseID, 'number' => 'X-1',
        'order_date' => now(), 'status' => 'draft', 'down_payment_amount' => 300, 'down_payment_remaining_amount' => 300,
        'down_payment_account_id' => $cashID, 'created_by' => $user->id,
    ]);
    $itemID = DB::table($itemTable)->insertGetId([
        Str::singular($table) . '_id' => $orderID, 'product_id' => $productID, 'quantity' => 1, 'unit_price' => 1000,
    ]);

    app($service)->{$method}($orderID, 'open');

    return compact('companyID', 'contactID', 'warehouseID', 'productID', 'orderID', 'itemID', 'cashID', 'downPaymentID') + ['userID' => $user->id];
}

$orders = [
    'sales order' => ['sales_orders', 'sales_order_items', SalesOrderService::class, 'changeSalesOrderStatus', 'customer_id', 'sales_down_payment', 'revertSalesOrderToDraft'],
    'purchase order' => ['purchase_orders', 'purchase_order_items', PurchaseOrderService::class, 'changePurchaseOrderStatus', 'supplier_id', 'purchase_down_payment', 'revertPurchaseOrderToDraft'],
];

test('an open order without receipts or deliveries goes back to draft and undoes its down payment', function (string $table, string $itemTable, string $service, string $method, string $contactColumn, string $settingKey, string $revert) {
    $f = revertFixture($table, $itemTable, $service, $method, $contactColumn, $settingKey);
    $openedBalance = app(CashService::class)->fetchAccountBalance($f['cashID']);

    app($service)->{$revert}($f['orderID']);

    expect($openedBalance)->not->toBe(1000.0)
        ->and(DB::table($table)->where('id', $f['orderID'])->value('status'))->toBe('draft')
        ->and(app(CashService::class)->fetchAccountBalance($f['cashID']))->toBe(1000.0)
        ->and(app(CashService::class)->fetchAccountBalance($f['downPaymentID']))->toBe(0.0)
        ->and(DB::table('cash_transactions')->where('reference_id', $f['orderID'])->value('status'))->toBe('cancelled');
})->with($orders);

test('an order reopened after going back to draft posts its down payment once and can still be cancelled', function (string $table, string $itemTable, string $service, string $method, string $contactColumn, string $settingKey, string $revert) {
    $f = revertFixture($table, $itemTable, $service, $method, $contactColumn, $settingKey);
    $openedBalance = app(CashService::class)->fetchAccountBalance($f['cashID']);

    app($service)->{$revert}($f['orderID']);
    app($service)->{$method}($f['orderID'], 'open');

    expect(app(CashService::class)->fetchAccountBalance($f['cashID']))->toBe($openedBalance);

    User::find($f['userID'])->assignRole(Role::create(['name' => 'Super Admin', 'guard_name' => 'web']));
    app($service)->{$method}($f['orderID'], 'cancelled');

    expect(app(CashService::class)->fetchAccountBalance($f['cashID']))->toBe(1000.0)
        ->and(app(CashService::class)->fetchAccountBalance($f['downPaymentID']))->toBe(0.0);
})->with($orders);

test('only open orders can go back to draft', function (string $table, string $itemTable, string $service, string $method, string $contactColumn, string $settingKey, string $revert) {
    $f = revertFixture($table, $itemTable, $service, $method, $contactColumn, $settingKey);
    DB::table($table)->where('id', $f['orderID'])->update(['status' => 'closed']);

    expect(fn() => app($service)->{$revert}($f['orderID']))->toThrow(HttpException::class);
})->with($orders);

test('an SO with a finished delivery cannot go back to draft until the delivery is cancelled', function () {
    $f = revertFixture('sales_orders', 'sales_order_items', SalesOrderService::class, 'changeSalesOrderStatus', 'customer_id', 'sales_down_payment');
    $deliveryOrderID = DB::table('delivery_orders')->insertGetId([
        'company_id' => $f['companyID'], 'sales_order_id' => $f['orderID'], 'customer_id' => $f['contactID'],
        'warehouse_id' => $f['warehouseID'], 'number' => 'DO-1', 'delivery_date' => now(), 'status' => 'finished',
        'created_by' => $f['userID'],
    ]);

    expect(fn() => app(SalesOrderService::class)->revertSalesOrderToDraft($f['orderID']))->toThrow(ValidationException::class);

    DB::table('delivery_orders')->where('id', $deliveryOrderID)->update(['status' => 'cancelled']);
    app(SalesOrderService::class)->revertSalesOrderToDraft($f['orderID']);

    expect(DB::table('sales_orders')->where('id', $f['orderID'])->value('status'))->toBe('draft');
});

test('a PO with a finished goods receipt cannot go back to draft', function () {
    $f = revertFixture('purchase_orders', 'purchase_order_items', PurchaseOrderService::class, 'changePurchaseOrderStatus', 'supplier_id', 'purchase_down_payment');
    DB::table('goods_receipts')->insert([
        'company_id' => $f['companyID'], 'purchase_order_id' => $f['orderID'], 'supplier_id' => $f['contactID'],
        'warehouse_id' => $f['warehouseID'], 'number' => 'GR-1', 'receipt_date' => now(), 'status' => 'finished',
        'created_by' => $f['userID'],
    ]);

    expect(fn() => app(PurchaseOrderService::class)->revertPurchaseOrderToDraft($f['orderID']))->toThrow(ValidationException::class);
    expect(DB::table('purchase_orders')->where('id', $f['orderID'])->value('status'))->toBe('open');
});

test('a draft delivery or receipt does not block going back to draft and is cancelled with it', function (string $table, string $itemTable, string $service, string $method, string $contactColumn, string $settingKey, string $revert) {
    $f = revertFixture($table, $itemTable, $service, $method, $contactColumn, $settingKey);
    [$childTable, $dateColumn, $model] = $table === 'sales_orders'
        ? ['delivery_orders', 'delivery_date', \App\Models\SalesOrder::class]
        : ['goods_receipts', 'receipt_date', \App\Models\PurchaseOrder::class];
    $childID = DB::table($childTable)->insertGetId([
        'company_id' => $f['companyID'], \Illuminate\Support\Str::singular($table) . '_id' => $f['orderID'], $contactColumn => $f['contactID'],
        'warehouse_id' => $f['warehouseID'], 'number' => 'DOC-1', $dateColumn => now(), 'status' => 'draft', 'created_by' => $f['userID'],
    ]);

    expect($model::find($f['orderID'])->is_revertable)->toBeTrue();

    app($service)->{$revert}($f['orderID']);

    expect(DB::table($table)->where('id', $f['orderID'])->value('status'))->toBe('draft')
        ->and(DB::table($childTable)->where('id', $childID)->value('status'))->toBe('cancelled');
})->with($orders);
