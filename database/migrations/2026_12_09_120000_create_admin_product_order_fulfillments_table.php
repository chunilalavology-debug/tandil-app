<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_product_order_fulfillments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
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
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('order_id');
        });

        Schema::create('admin_product_order_status_logs', function (Blueprint $table) {
            $table->id();
            // MySQL identifier limit 64 chars — auto FK name on this column exceeds it.
            $table->unsignedBigInteger('admin_product_order_fulfillment_id');
            $table->foreign('admin_product_order_fulfillment_id', 'apo_status_logs_fulfillment_fk')
                ->references('id')
                ->on('admin_product_order_fulfillments')
                ->cascadeOnDelete();
            $table->string('status', 32);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_product_order_status_logs');
        Schema::dropIfExists('admin_product_order_fulfillments');
    }
};