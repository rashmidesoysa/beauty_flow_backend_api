<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            // Cached on-hand quantity (sum of batch qty_available). Source of truth is stock_batches.
            $table->integer('stock_qty')->default(0);
            $table->integer('reorder_level')->default(10);
            $table->boolean('track_expiry')->default(true);
            $table->index(['status', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['status', 'category_id']);
            $table->dropColumn(['stock_qty', 'reorder_level', 'track_expiry']);
        });
    }
};
