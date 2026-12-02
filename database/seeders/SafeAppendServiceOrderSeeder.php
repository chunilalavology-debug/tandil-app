<?php

namespace Database\Seeders;

use App\Models\Area;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\Visit;
use App\Support\OrderFulfillmentType;
use App\Support\OrderToVisitDispatcher;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds one new paid service order + visit. Never deletes users, vendors, products, or other orders.
 *
 *   php artisan db:seed --class=SafeAppendServiceOrderSeeder
 */
class SafeAppendServiceOrderSeeder extends Seeder
{
    public function run(): void
    {
        $client = User::query()
            ->where('role', 'client')
            ->orderBy('id')
            ->first();

        if ($client === null) {
            $this->command->error('No client user in database. Create a client account first.');

            return;
        }

        $product = Product::query()
            ->where('status', 'active')
            ->whereRaw('LOWER(TRIM(type)) = ?', ['service'])
            ->orderBy('id')
            ->first()
            ?? Product::query()
                ->where('status', 'active')
                ->orderBy('id')
                ->get()
                ->first(fn (Product $p) => OrderFulfillmentType::forProduct($p) === OrderFulfillmentType::SERVICE);

        if ($product === null) {
            $this->command->error('No active service product found. Add a service-type product in admin first.');

            return;
        }

        $marker = '[SEED-SAFE-ORDER-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4)).']';

        $this->ensureSupervisedAreaForOrders();

        $shippingAddress = UserAddress::query()
            ->where('user_id', $client->id)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        $qty = 1;
        $unitPrice = (float) ($product->price ?: 100);
        $subtotal = round($qty * $unitPrice, 2);
        $shipping = 0.0;
        $taxPercent = 5;
        $tax = round($subtotal * ($taxPercent / 100), 2);
        $total = round($subtotal + $shipping + $tax, 2);

        $city = $shippingAddress?->city ?? $client->city ?? 'Abu Dhabi';

        $order = Order::withoutEvents(function () use (
            $client,
            $product,
            $shippingAddress,
            $subtotal,
            $tax,
            $taxPercent,
            $shipping,
            $total,
            $marker,
            $city
        ) {
            return Order::create([
                'user_id' => $client->id,
                'guest_full_name' => $client->name ?: 'Client',
                'guest_email' => $client->email,
                'guest_phone' => $client->phone,
                'guest_street_address' => $shippingAddress?->street_address ?? 'Seeded address',
                'guest_city' => $city,
                'guest_state' => $shippingAddress?->state ?? 'Abu Dhabi',
                'guest_zip_code' => $shippingAddress?->zip_code ?? '00000',
                'guest_country' => $shippingAddress?->country ?? 'UAE',
                'shipping_address_id' => $shippingAddress?->id,
                'subtotal_amount' => $subtotal,
                'tax_amount' => $tax,
                'tax_percent' => $taxPercent,
                'shipping_amount' => $shipping,
                'total_amount' => $total,
                'payment_status' => 'paid',
                'payment_method' => 'stripe',
                'payment_reference' => 'seed_safe_'.Str::lower(Str::random(10)),
                'order_status' => 'processing',
                'special_instructions' => $marker.' Safe append order for '.$product->name,
                'estimated_arrival' => now()->addDays(2),
                'job_duration' => $product->job_duration,
                'paid_at' => now(),
            ]);
        });

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => $qty,
            'price' => $unitPrice,
            'subtotal' => $subtotal,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_slot' => '09:00 - 10:00',
        ]);

        Transaction::create([
            'transactionable_type' => Order::class,
            'transactionable_id' => $order->id,
            'transaction_id' => 'TXN-SAFE-'.strtoupper(Str::random(10)),
            'type' => 'payment',
            'gateway' => 'stripe',
            'payment_method' => 'stripe',
            'amount' => $total,
            'currency' => 'AED',
            'status' => 'completed',
            'gateway_transaction_id' => 'GW-SAFE-'.strtoupper(Str::random(12)),
            'gateway_response' => ['status' => 'success', 'order_id' => $order->id],
            'notes' => 'SafeAppendServiceOrderSeeder #'.$order->id,
            'processed_at' => $order->paid_at,
        ]);

        $visit = Visit::withoutEvents(fn () => OrderToVisitDispatcher::createVisitForPaidOrder(
            $order->fresh(['items.product', 'shippingAddress'])
        ));

        $this->command->info('Created order #'.$order->id.' ('.$order->publicOrderNumber().') — AED '.number_format($total, 2));
        $this->command->info('Client: '.$client->email.' | Product: '.$product->name);
        $this->command->info('Visit: '.($visit ? '#'.$visit->id : 'none (check product type / area)'));
        $this->command->info('Marker: '.$marker);
    }

  private function ensureSupervisedAreaForOrders(): void
    {
        $supervisor = User::query()->where('role', 'supervisor')->orderBy('id')->first();
        if ($supervisor === null) {
            return;
        }

        $area = Area::query()->firstOrCreate(
            ['name' => 'Abu Dhabi'],
            [
                'description' => 'Default service zone for seeded orders',
                'location' => 'Abu Dhabi',
                'country' => 'UAE',
                'is_active' => true,
            ]
        );

        DB::table('area_supervisor')->updateOrInsert(
            ['area_id' => $area->id, 'user_id' => $supervisor->id],
            ['created_at' => now(), 'updated_at' => now()]
        );
    }
}