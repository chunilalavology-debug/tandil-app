<?php

namespace Tests\Unit;

use App\Models\ProductImage;
use App\Support\PublicMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_build_full_url_prefers_app_url_and_normalizes_storage_prefix(): void
    {
        config(['app.url' => 'https://app.tandil.ae']);

        $this->assertSame(
            'https://app.tandil.ae/media/products/legacy-list.jpg',
            ProductImage::buildFullUrl('storage/products/legacy-list.jpg')
        );
        $this->assertSame(
            'https://app.tandil.ae/media/products/legacy-list.jpg',
            ProductImage::buildFullUrl('media/products/legacy-list.jpg')
        );
        $this->assertSame(
            'https://app.tandil.ae/media/products/legacy-list.jpg',
            ProductImage::buildFullUrl('legacy-list.jpg')
        );
        $this->assertSame(
            'https://app.tandil.ae/media/products/legacy-list.jpg',
            PublicMedia::absoluteUrl('https://app.tandil.ae/storage/products/legacy-list.jpg')
        );
        $this->assertSame(
            'https://cdn.example.com/photo.jpg',
            ProductImage::buildFullUrl('https://cdn.example.com/photo.jpg')
        );
    }

    public function test_stored_path_for_product_matches_save_update_primary_image_path(): void
    {
        config(['app.url' => 'https://app.tandil.ae']);

        $category = \App\Models\Category::create([
            'name' => 'Stored Path Cat',
            'slug' => 'stored-path-cat',
            'is_active' => true,
            'shipping_cost' => 0,
            'tax_percentage' => 0,
        ]);

        $product = \App\Models\Product::create([
            'category_id' => $category->id,
            'name' => 'Stored Path Product',
            'price' => 10,
            'stock' => 1,
            'status' => 'active',
            'image' => 'products/stale-legacy.jpg',
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/gallery-old.jpg',
            'sort_order' => 1,
            'is_primary' => false,
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/saved-on-update.jpg',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->assertSame('products/saved-on-update.jpg', ProductImage::storedPathForProduct($product));
        $this->assertSame(
            'https://app.tandil.ae/media/products/saved-on-update.jpg',
            ProductImage::storedUrlForProduct($product)
        );
    }
}
