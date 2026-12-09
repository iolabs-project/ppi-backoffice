<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

// PO and SO lists return reference_number and match it in search
test('PO and SO datatables show and search by reference number', function () {
    $companyID = DB::table('companies')->insertGetId(['code' => 'PPI', 'name' => 'PPI']);
    config(['context.selected_company_id' => $companyID]);
    $user = User::query()->create(['username' => 'tester', 'password' => 'password']);
    foreach (['purchasing.purchase-orders.view', 'sales.sales-orders.view'] as $permission) {
        $user->givePermissionTo(Permission::create(['name' => $permission, 'guard_name' => 'web']));
    }
    test()->actingAs($user);
    $contactID = DB::table('contacts')->insertGetId(['company_id' => $companyID, 'name' => 'Kontak', 'is_customer' => true]);
    $warehouseID = DB::table('warehouses')->insertGetId(['company_id' => $companyID, 'name' => 'Gudang', 'code' => 'WH-001']);

    foreach ([['purchase_orders', 'supplier_id', 'purchasings.purchase_orders.datatable'], ['sales_orders', 'customer_id', 'sales.sales_orders.datatable']] as [$table, $contactColumn, $route]) {
        foreach (['A' => 'REF-ABC-1', 'B' => null] as $suffix => $reference) {
            DB::table($table)->insert([
                'company_id' => $companyID, $contactColumn => $contactID, 'warehouse_id' => $warehouseID, 'number' => "DOC-{$suffix}",
                'reference_number' => $reference, 'order_date' => now(), 'status' => 'open', 'created_by' => $user->id,
            ]);
        }

        $rows = test()->getJson(route($route, ['search' => 'ABC-1']))->assertOk()->json('data');
        expect($rows)->toHaveCount(1)
            ->and($rows[0]['number'])->toBe('DOC-A')
            ->and($rows[0]['reference_number'])->toBe('REF-ABC-1');
    }
});
