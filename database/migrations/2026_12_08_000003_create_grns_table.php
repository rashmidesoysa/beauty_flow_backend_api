<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grns', function (Blueprint $table) {
            $table->id();
            $table->string('grn_number', 30)->unique();
            $table->foreignId('supplier_id')->constrained('supplier');
            $table->string('supplier_invoice_no', 100)->nullable();
            $table->date('expected_date')->nullable();
            $table->date('received_date');
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->unsignedInteger('total_received')->default(0);
            $table->unsignedInteger('total_rejected')->default(0);
            $table->string('remarks', 500)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->index(['supplier_id', 'received_date']);
        });

        Schema::create('grn_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grn_id')->constrained('grns')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items');
            $table->string('batch_number', 100);
            $table->date('manufacture_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->unsignedInteger('qty_received');
            $table->unsignedInteger('qty_rejected')->default(0);
            $table->decimal('unit_cost', 12, 2);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grn_items');
        Schema::dropIfExists('grns');
    }
};
