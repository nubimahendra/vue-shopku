<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE orders MODIFY COLUMN status VARCHAR(45) NOT NULL DEFAULT 'pending'");
        
        Schema::table('orders', function (Blueprint $table) {
            $table->integer('total_weight')->nullable();
            $table->decimal('shipping_cost', 20, 2)->nullable();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('product_title')->nullable();
            $table->integer('product_weight')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->integer('weight')->default(0);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('midtrans_transaction_id')->nullable();
            $table->string('midtrans_payment_type')->nullable();
            $table->dateTime('paid_at')->nullable();
        });
        
        DB::table('orders')->where('status', 'Unpaid')->update(['status' => 'pending']);
        DB::table('orders')->where('status', 'Paid')->update(['status' => 'paid']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['midtrans_transaction_id', 'midtrans_payment_type', 'paid_at']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('weight');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['product_title', 'product_weight']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['total_weight', 'shipping_cost']);
        });
        
        DB::table('orders')->where('status', 'pending')->update(['status' => 'Unpaid']);
        DB::table('orders')->where('status', 'paid')->update(['status' => 'Paid']);
        DB::statement("ALTER TABLE orders MODIFY COLUMN status ENUM('Unpaid', 'Paid') NOT NULL DEFAULT 'Unpaid'");
    }
};
