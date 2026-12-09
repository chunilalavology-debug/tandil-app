<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe to re-run after a partial failure: skips tables that already exist.
 * Explicit short constraint names where MySQL auto names can exceed 64 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_product_order_fulfillments')) {
            Schema::create('admin_product_order_fulfillments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->string('status', 32)->default('pending');
                $table->string('product_title')->nullable();
                $table->string('tracking_number', 64)->nullable();
                $table->string('delivery_otp', 16)->nullable();
                $table->timestamp('delivery_otp_expires_at')->nullable();
                $table->timestamp('delivery_otp_confirmed_at')->nullable();
                $table->timestamp('delivery_otp_sent_at')->nullable();
                $table->string('delivery_otp_sent_to', 32)->nullable();
                $table->unsignedSmallInteger('delivery_otp_attempts')->default(0);
                $table->timestamp('delivery_otp_locked_until')->nullable();
                $table->text('admin_notes')->nullable();
                $table->text('cancellation_reason')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->timestamps();

                $table->unique('order_id', 'apo_fulfill_order_id_uniq');
                $table->foreign('order_id', 'apo_fulfill_orders_fk')
                    ->references('id')->on('orders')->cascadeOnDelete();
                $table->foreign('cancelled_by', 'apo_fulfill_cancel_user_fk')
                    ->references('id')->on('users')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('admin_product_order_status_logs')) {
            Schema::create('admin_product_order_status_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('admin_product_order_fulfillment_id');
                $table->string('status', 32);
                $table->unsignedBigInteger('changed_by')->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamps();

                $table->foreign('admin_product_order_fulfillment_id', 'apo_status_logs_fulfillment_fk')
                    ->references('id')->on('admin_product_order_fulfillments')->cascadeOnDelete();
                $table->foreign('changed_by', 'apo_status_logs_changed_by_fk')
                    ->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_product_order_status_logs');
        Schema::dropIfExists('admin_product_order_fulfillments');
    }
};