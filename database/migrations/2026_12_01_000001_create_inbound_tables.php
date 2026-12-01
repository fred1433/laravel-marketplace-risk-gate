<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replenishment_needs', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 40);
            $table->unsignedInteger('quantity');
            $table->date('business_date');
            $table->timestamps();
        });

        Schema::create('inbound_operations', function (Blueprint $table) {
            $table->id();
            $table->string('operation_key', 80)->unique();
            $table->unsignedBigInteger('need_id');
            $table->string('sku', 40);
            $table->unsignedInteger('quantity');
            $table->string('status', 24)->index();
            $table->string('claimed_by', 80)->nullable();
            $table->string('remote_plan_id', 40)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamps();
        });

        // Stands in for the marketplace side in tests and dry runs.
        Schema::create('simulated_marketplace_plans', function (Blueprint $table) {
            $table->id();
            $table->string('client_token', 80)->index();
            $table->string('sku', 40);
            $table->unsignedInteger('quantity');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simulated_marketplace_plans');
        Schema::dropIfExists('inbound_operations');
        Schema::dropIfExists('replenishment_needs');
    }
};
