<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminVendorTreePalmRouteRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_tree_palm_pricing_routes_are_registered(): void
    {
        $matches = collect(Route::getRoutes())->filter(function ($route) {
            $uri = (string) $route->uri();

            return str_contains($uri, 'vendor/settings/tree-palm-pricing')
                && in_array('POST', $route->methods(), true);
        });

        $this->assertGreaterThan(0, $matches->count(), 'POST vendor/settings/tree-palm-pricing must be registered.');
    }

    public function test_admin_vendor_tree_palm_pricing_routes_are_registered(): void
    {
        $post = collect(Route::getRoutes())->first(function ($route) {
            $uri = (string) $route->uri();

            return $uri === 'api/admin/vendors/{vendorId}/pricing/tree-palm'
                && in_array('POST', $route->methods(), true);
        });
        $get = collect(Route::getRoutes())->first(function ($route) {
            $uri = (string) $route->uri();

            return $uri === 'api/admin/vendors/{vendorId}/pricing/tree-palm'
                && in_array('GET', $route->methods(), true);
        });

        $this->assertNotNull($get, 'GET api/admin/vendors/{vendorId}/pricing/tree-palm must be registered.');
        $this->assertNotNull($post, 'POST api/admin/vendors/{vendorId}/pricing/tree-palm must be registered.');
    }

    public function test_health_lists_vendor_tree_palm_pricing_routes(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('success', true);

        $routes = $response->json('vendor_tree_palm_pricing_routes');
        $this->assertIsArray($routes);
        $this->assertNotEmpty($routes);
        $this->assertTrue(
            collect($routes)->contains(fn (string $line) => str_contains($line, 'tree-palm-pricing')),
            'Health should expose vendor tree-palm pricing routes for deploy verification.'
        );
    }
}
