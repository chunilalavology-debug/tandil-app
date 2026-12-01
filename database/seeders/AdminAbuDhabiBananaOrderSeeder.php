<?php

namespace Database\Seeders;

use App\Models\Area;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Report;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds one paid service order (banana grove care) in Abu Dhabi for admin mobile QA:
 * order-statistics buckets, overview, track, and reports APIs.
 *
 * Run after fixed users + catalog:
 *   php artisan db:seed --class=FixedUsersOnlySeeder
 *   php artisan db:seed --class=ServicesCategoriesAndProductsSeeder
 *   php artisan db:seed --class=AdminAbuDhabiBananaOrderSeeder
 */
class AdminAbuDhabiBananaOrderSeeder extends Seeder
{
    public const DEMO_MARKER = '[SEED-ADMIN-BANANA-ABU-DHABI]';

    public const PRODUCT_SKU = 'BANANA-AD-001';

    public function run(): void
    {
        $existing = Order::query()
            ->where('special_instructions', 'like', '%'.self::DEMO_MARKER.'%')
            ->first();

        if ($existing !== null) {
            $this->command->warn('Abu Dhabi banana demo order already exists.');
            $this->printQaHints($existing);

            return;
        }

        $client = User::query()->where('email', 'client1@test.com')->where('role', 'client')->first();
        $supervisor = User::query()->where('email', 'supervisor1@test.com')->where('role', 'supervisor')->first();
        $technician = User::query()->where('email', 'technician1@test.com')->where('role', 'technician')->first();

        if ($client === null || $supervisor === null || $technician === null) {
            $this->command->error('Missing fixed users. Run: php artisan db:seed --class=FixedUsersOnlySeeder');

            return;
        }

        $supervisor->update(['name' => 'Faisal Al-Nuaimi']);
        $technician->update(['name' => 'Rami Khoury']);

        $area = $this->ensureAbuDhabiArea($supervisor);
        $product = $this->ensureBananaServiceProduct();

        $qty = 1;
        $unitPrice = 185.50;
        $subtotal = round($qty * $unitPrice, 2);
        $shipping = 0.0;
        $taxPercent = 5;
        $tax = round($subtotal * ($taxPercent / 100), 2);
        $total = round($subtotal + $shipping + $tax, 2);

        $order = Order::create([
            'user_id' => $client->id,
            'guest_full_name' => 'Mohammed Saeed',
            'guest_email' => $client->email,
            'guest_phone' => '+971501112233',
            'guest_street_address' => 'Banana Plantation, Mussafah Industrial Area, Plot 14',
            'guest_city' => 'Abu Dhabi',
            'guest_state' => 'Abu Dhabi',
            'guest_zip_code' => '00000',
            'guest_country' => 'UAE',
            'subtotal_amount' => $subtotal,
            'tax_amount' => $tax,
            'tax_percent' => $taxPercent,
            'shipping_amount' => $shipping,
            'total_amount' => $total,
            'payment_status' => 'paid',
            'payment_method' => 'stripe',
            'payment_reference' => 'seed_banana_'.Str::lower(Str::random(8)),
            'order_status' => 'in_progress',
            'special_instructions' => self::DEMO_MARKER.' Banana grove irrigation and fertilization — Abu Dhabi Mussafah.',
            'estimated_arrival' => now()->addDay(),
            'paid_at' => now()->subHours(6),
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => $qty,
            'price' => $unitPrice,
            'subtotal' => $subtotal,
        ]);

        Transaction::firstOrCreate(
            [
                'transactionable_type' => Order::class,
                'transactionable_id' => $order->id,
            ],
            [
                'transaction_id' => 'TXN-BANANA-'.strtoupper(Str::random(10)),
                'type' => 'payment',
                'gateway' => 'stripe',
                'payment_method' => 'stripe',
                'amount' => $total,
                'currency' => 'AED',
                'status' => 'completed',
                'gateway_transaction_id' => 'GW-BANANA-'.strtoupper(Str::random(12)),
                'gateway_response' => ['status' => 'success', 'order_id' => $order->id],
                'notes' => 'Seeded Abu Dhabi banana demo order #'.$order->id,
                'processed_at' => $order->paid_at,
            ]
        );

        $visit = Visit::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'supervisor_id' => $supervisor->id,
            'technician_id' => $technician->id,
            'area_id' => $area->id,
            'scheduled_date' => now()->toDateString(),
            'scheduled_time' => '09:00 - 11:00',
            'duration_minutes' => 120,
            'status' => 'in_progress',
            'accepted_at' => now()->subHours(4),
            'started_at' => now()->subHours(2),
            'notes' => 'Banana trees — field visit Abu Dhabi (Mussafah).',
        ]);

        Report::create([
            'visit_id' => $visit->id,
            'supervisor_id' => $supervisor->id,
            'technician_notes' => 'Applied organic fertilizer; drip irrigation checked. Banana bunches healthy — no pest signs.',
            'recommendations' => ['Schedule next visit in 14 days', 'Increase watering during peak heat'],
            'status' => 'pending',
        ]);

        $this->command->info('Created Abu Dhabi banana demo order #'.$order->id.' ('.$order->publicOrderNumber().').');
        $this->printQaHints($order->fresh());
    }

    private function ensureBananaServiceProduct(): Product
    {
        $existing = Product::query()->where('sku', self::PRODUCT_SKU)->first();
        if ($existing !== null) {
            return $existing;
        }

        $category = Category::query()->firstOrCreate(
            ['slug' => 'fruits-abu-dhabi'],
            [
                'name' => 'Fruits & Groves',
                'description' => 'Fruit tree and grove care in the UAE.',
                'icon' => 'leaf',
                'is_active' => true,
            ]
        );

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Banana Grove Care — Abu Dhabi',
            'description' => 'Irrigation, fertilization, and pest check for banana plantations (Abu Dhabi).',
            'type' => 'service',
            'price' => 185.50,
            'stock' => 0,
            'status' => 'active',
            'handle' => 'banana-grove-care-abu-dhabi',
            'sku' => self::PRODUCT_SKU,
        ]);
    }

    private function ensureAbuDhabiArea(User $supervisor): Area
    {
        $area = Area::query()->firstOrCreate(
            ['name' => 'Abu Dhabi Mussafah'],
            [
                'description' => 'Industrial and agricultural plots — Mussafah, Abu Dhabi.',
                'location' => 'Abu Dhabi',
                'country' => 'UAE',
                'is_active' => true,
            ]
        );

        $area->update([
            'location' => 'Abu Dhabi',
            'country' => 'UAE',
            'is_active' => true,
        ]);

        DB::table('area_supervisor')->updateOrInsert(
            ['area_id' => $area->id, 'user_id' => $supervisor->id],
            ['created_at' => now(), 'updated_at' => now()]
        );

        return $area;
    }

    private function printQaHints(Order $order): void
    {
        $id = $order->id;
        $this->command->newLine();
        $this->command->info('=== Admin APIs to test (Bearer admin token) ===');
        $this->command->info('Login: admin@tandil.com / password123');
        $this->command->info('Order id: '.$id.' | number: '.$order->publicOrderNumber());
        $this->command->info('Buckets:  GET /api/admin/dashboard/order-statistics/orders?limit=20');
        $this->command->info('Overview: GET /api/admin/orders/'.$id);
        $this->command->info('Track:    GET /api/admin/orders/'.$id.'/track');
        $this->command->info('Reports:  GET /api/admin/orders/'.$id.'/reports');
        $this->command->newLine();
    }
}