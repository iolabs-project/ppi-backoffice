<?php

use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Sales\SalesOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

// Company, Super Admin user, one contact and a warehouse for the PO/SO link tests
function linkBasics(): array
{
    $companyID = DB::table('companies')->insertGetId(['code' => 'PPI', 'name' => 'PPI']);
    config(['context.selected_company_id' => $companyID]);
    $user = User::query()->create(['username' => 'tester', 'password' => 'password']);
    $user->assignRole(Role::create(['name' => 'Super Admin', 'guard_name' => 'web']));
    test()->actingAs($user);
    $contactID = DB::table('contacts')->insertGetId(['company_id' => $companyID, 'name' => 'Kontak', 'is_customer' => true]);
    $warehouseID = DB::table('warehouses')->insertGetId(['company_id' => $companyID, 'name' => 'Gudang', 'code' => 'WH-001']);

    return [$companyID, $user->id, $contactID, $warehouseID];
}

function linkSalesOrder(array $basics, string $number, string $status = 'open'): SalesOrder
{
    [$companyID, $userID, $contactID, $warehouseID] = $basics;

    return SalesOrder::find(DB::table('sales_orders')->insertGetId([
        'company_id' => $companyID, 'customer_id' => $contactID, 'warehouse_id' => $warehouseID, 'number' => $number,
        'order_date' => now(), 'status' => $status, 'created_by' => $userID,
    ]));
}

function linkPurchaseOrder(array $basics, string $number, string $status = 'open'): int
{
    [$companyID, $userID, $contactID, $warehouseID] = $basics;

    return DB::table('purchase_orders')->insertGetId([
        'company_id' => $companyID, 'supplier_id' => $contactID, 'warehouse_id' => $warehouseID, 'number' => $number,
        'order_date' => now(), 'status' => $status, 'created_by' => $userID,
    ]);
}

test('an SO can be linked to many POs and unlinking frees them', function () {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1');
    $first = linkPurchaseOrder($basics, 'PO-1');
    $second = linkPurchaseOrder($basics, 'PO-2', 'closed');

    $service = app(SalesOrderService::class);
    $service->syncPurchaseOrders($salesOrder, [$first, $second]);

    expect($salesOrder->purchaseOrders()->pluck('id')->sort()->values()->all())->toBe([$first, $second]);

    $service->syncPurchaseOrders($salesOrder, [$second]);

    expect(PurchaseOrder::find($first)->sales_order_id)->toBeNull()
        ->and(PurchaseOrder::find($second)->sales_order_id)->toBe($salesOrder->id);
});

test('a PO already on another SO cannot be linked again', function () {
    $basics = linkBasics();
    $firstSO = linkSalesOrder($basics, 'SO-1');
    $secondSO = linkSalesOrder($basics, 'SO-2');
    $purchaseOrderID = linkPurchaseOrder($basics, 'PO-1');

    $service = app(SalesOrderService::class);
    $service->syncPurchaseOrders($firstSO, [$purchaseOrderID]);

    expect(fn() => $service->syncPurchaseOrders($secondSO, [$purchaseOrderID]))->toThrow(ValidationException::class);
    expect(PurchaseOrder::find($purchaseOrderID)->sales_order_id)->toBe($firstSO->id);
});

test('only open and closed POs can be linked', function (string $status) {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1');
    $purchaseOrderID = linkPurchaseOrder($basics, 'PO-1', $status);

    expect(fn() => app(SalesOrderService::class)->syncPurchaseOrders($salesOrder, [$purchaseOrderID]))
        ->toThrow(ValidationException::class);
})->with(['draft', 'cancelled']);

test('the PO options list hides POs claimed by another SO but keeps this SO\'s own', function () {
    $basics = linkBasics();
    $firstSO = linkSalesOrder($basics, 'SO-1');
    $secondSO = linkSalesOrder($basics, 'SO-2');
    $mine = linkPurchaseOrder($basics, 'PO-1');
    $theirs = linkPurchaseOrder($basics, 'PO-2');
    $free = linkPurchaseOrder($basics, 'PO-3');
    linkPurchaseOrder($basics, 'PO-4', 'draft');

    $service = app(SalesOrderService::class);
    $service->syncPurchaseOrders($firstSO, [$mine]);
    $service->syncPurchaseOrders($secondSO, [$theirs]);

    $options = $service->fetchLinkablePurchaseOrders($basics[0], $firstSO->id)->pluck('id')->sort()->values()->all();

    expect($options)->toBe([$mine, $free]);
});

test('a linked PO sent back to draft stays on its SO when the SO is saved again', function () {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1');
    $purchaseOrderID = linkPurchaseOrder($basics, 'PO-1');

    $service = app(SalesOrderService::class);
    $service->syncPurchaseOrders($salesOrder, [$purchaseOrderID]);
    DB::table('purchase_orders')->where('id', $purchaseOrderID)->update(['status' => 'draft']);
    $service->syncPurchaseOrders($salesOrder, [$purchaseOrderID]);

    expect(PurchaseOrder::find($purchaseOrderID)->sales_order_id)->toBe($salesOrder->id);
});

test('cancelling an SO releases its POs', function () {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1', 'draft');
    $purchaseOrderID = linkPurchaseOrder($basics, 'PO-1');

    app(SalesOrderService::class)->syncPurchaseOrders($salesOrder, [$purchaseOrderID]);
    app(SalesOrderService::class)->changeSalesOrderStatus($salesOrder->id, 'cancelled');

    expect(PurchaseOrder::find($purchaseOrderID)->sales_order_id)->toBeNull();
});

test('cancelling a PO takes it off its SO', function () {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1');
    $purchaseOrderID = linkPurchaseOrder($basics, 'PO-1');

    app(SalesOrderService::class)->syncPurchaseOrders($salesOrder, [$purchaseOrderID]);
    app(PurchaseOrderService::class)->changePurchaseOrderStatus($purchaseOrderID, 'cancelled');

    expect(PurchaseOrder::find($purchaseOrderID)->sales_order_id)->toBeNull();
});

test('POs cannot be linked to a cancelled SO', function () {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1', 'cancelled');
    $purchaseOrderID = linkPurchaseOrder($basics, 'PO-1');

    expect(fn() => app(SalesOrderService::class)->updateLinkedPurchaseOrders($salesOrder->id, [$purchaseOrderID]))
        ->toThrow(HttpException::class);
});

test('the link route updates the POs of an open SO', function () {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1');
    $purchaseOrderID = linkPurchaseOrder($basics, 'PO-1');

    User::find($basics[1])->givePermissionTo(Permission::create(['name' => 'sales.sales-orders.edit', 'guard_name' => 'web']));

    test()->putJson(route('sales.sales_orders.purchase_orders', $salesOrder->id), ['purchase_order_ids' => [$purchaseOrderID]])
        ->assertOk();

    expect(PurchaseOrder::find($purchaseOrderID)->sales_order_id)->toBe($salesOrder->id);
});

test('the PO list counts linked and unlinked POs and filters by them', function () {
    $basics = linkBasics();
    $salesOrder = linkSalesOrder($basics, 'SO-1');
    $linked = linkPurchaseOrder($basics, 'PO-1');
    $unlinkedOpen = linkPurchaseOrder($basics, 'PO-2');
    $unlinkedClosed = linkPurchaseOrder($basics, 'PO-3', 'closed');
    linkPurchaseOrder($basics, 'PO-4', 'draft');
    linkPurchaseOrder($basics, 'PO-5', 'cancelled');
    app(SalesOrderService::class)->syncPurchaseOrders($salesOrder, [$linked]);

    User::find($basics[1])->givePermissionTo(Permission::create(['name' => 'purchasing.purchase-orders.view', 'guard_name' => 'web']));
    $url = route('purchasings.purchase_orders.datatable');

    $response = test()->getJson($url . '?with_link_stats=1')->assertOk();
    expect($response->json('link_stats'))->toBe(['linked' => 1, 'unlinked' => 2, 'total' => 3])
        ->and($response->json('total'))->toBe(5);

    expect(collect(test()->getJson($url . '?link=linked')->json('data'))->pluck('id')->all())->toBe([$linked])
        ->and(collect(test()->getJson($url . '?link=unlinked')->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe([$unlinkedOpen, $unlinkedClosed])
        ->and(test()->getJson($url)->json('link_stats'))->toBeNull();
});

test('the SO list returns each SO\'s linked POs and can be searched by PO number', function () {
    $basics = linkBasics();
    $withPOs = linkSalesOrder($basics, 'SO-1');
    linkSalesOrder($basics, 'SO-2');
    $first = linkPurchaseOrder($basics, 'PO-A1');
    $second = linkPurchaseOrder($basics, 'PO-B2');
    app(SalesOrderService::class)->syncPurchaseOrders($withPOs, [$first, $second]);

    User::find($basics[1])->givePermissionTo(Permission::create(['name' => 'sales.sales-orders.view', 'guard_name' => 'web']));
    $url = route('sales.sales_orders.datatable');

    $rows = collect(test()->getJson($url)->assertOk()->json('data'))->keyBy('number');
    expect(collect($rows['SO-1']['purchase_orders'])->pluck('number')->all())->toBe(['PO-A1', 'PO-B2'])
        ->and($rows['SO-2']['purchase_orders'])->toBe([]);

    expect(collect(test()->getJson($url . '?search=PO-B2')->json('data'))->pluck('number')->all())->toBe(['SO-1']);
});
