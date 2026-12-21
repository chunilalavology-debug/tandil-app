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
}
