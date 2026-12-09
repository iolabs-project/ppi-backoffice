<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The PO-to-SO link was dropped in favour of the free-text reference_number.
     */
    public function up(): void
    {
        if (Schema::hasColumn('purchase_orders', 'sales_order_id')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->dropConstrainedForeignId('sales_order_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->foreignId('sales_order_id')->nullable()->after('warehouse_id')
                ->constrained('sales_orders')->nullOnDelete();
        });
    }
};
