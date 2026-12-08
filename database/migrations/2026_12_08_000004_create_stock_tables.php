<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per received batch: lets us track expiry and sell First-Expiry-First-Out.
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('grn_item_id')->nullable()->constrained('grn_items');
            $table->string('batch_number', 100);
            $table->date('manufacture_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->unsignedInteger('qty_received');
            $table->integer('qty_available');
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->index(['item_id', 'expiry_date']);
            $table->index(['expiry_date', 'qty_available']);
        });

        // Immutable ledger of every stock change (the "Inventory transaction" entity in the design).
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches');
            $table->string('type', 20);
            $table->integer('quantity'); // signed: + in, - out
            $table->integer('balance_after');
            $table->nullableMorphs('reference');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['item_id', 'created_at']);
            $table->index('type');
        });

        // De-duplicated automated alerts (low stock, near expiry, expired).
        Schema::create('stock_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches');
            $table->string('message', 500);
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['type', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_alerts');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_batches');
    }
};
