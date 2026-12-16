<?php

use App\Support\PriceInclusionCatalog;
use App\Support\ServiceAreaPricing;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_inclusion_options', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('label', 120);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $sort = 0;
        foreach (ServiceAreaPricing::LEGACY_INCLUDE_KEYS as $key) {
            \DB::table('price_inclusion_options')->insert([
                'key' => $key,
                'label' => ServiceAreaPricing::LEGACY_INCLUDE_LABELS[$key],
                'sort_order' => $sort++,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        PriceInclusionCatalog::flushCache();
    }

    public function down(): void
    {
        Schema::dropIfExists('price_inclusion_options');
        PriceInclusionCatalog::flushCache();
    }
};