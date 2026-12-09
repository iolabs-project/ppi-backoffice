<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each goods receipt has one item; its transportation number becomes that item's batch number.
     * Max 40 so a "-N" suffix still fits product_batches.batch_number (50).
     */
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->string('transportation_number', 40)->nullable()->after('reference_number');
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropColumn('transportation_number');
        });
    }
};
