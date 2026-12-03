<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Identity value boleh berulang karena satu batch dapat berasal dari
        // beberapa penerimaan. Pembeda stoknya adalah identity_item_id.
        $indexes = collect(DB::select('SHOW INDEX FROM als_purchase_receive_product_items'))
            ->groupBy('Key_name');
        $identityIndexes = $indexes->filter(function ($rows) {
            return (int) $rows->first()->Non_unique === 0
                && $rows->sortBy('Seq_in_index')->pluck('Column_name')->values()->all() === ['product_id', 'identity_value'];
        })->keys();
        $warehouseIdentityIndexes = $indexes->filter(function ($rows) {
            return (int) $rows->first()->Non_unique === 0
                && $rows->sortBy('Seq_in_index')->pluck('Column_name')->values()->all() === ['product_id', 'warehouse_id', 'identity_value'];
        })->keys();

        Schema::table('als_purchase_receive_product_items', function (Blueprint $table) use ($identityIndexes, $warehouseIdentityIndexes) {
            foreach ($identityIndexes as $indexName) {
                $table->dropUnique($indexName);
            }
            foreach ($warehouseIdentityIndexes as $indexName) {
                $table->dropUnique($indexName);
            }
        });

        Schema::create('als_warehouse_mutation_product_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('mutation_product_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('identity_item_id');
            $table->string('identity_value', 100);
            $table->double('qty');
            $table->foreign('mutation_product_id')->references('id')->on('als_warehouse_mutation_product')->cascadeOnDelete();
            $table->index(['product_id', 'identity_item_id'], 'wm_pi_prod_identity_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('als_warehouse_mutation_product_items');
        // Tidak mengubah kembali constraint identity agar rollback tidak merusak
        // data yang sudah dipindahkan antar-gudang.
    }
};
