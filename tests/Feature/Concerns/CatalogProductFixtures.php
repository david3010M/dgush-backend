<?php

namespace Tests\Feature\Concerns;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

trait CatalogProductFixtures
{
    private ?int $catalogSubcategoryId = null;

    private function catalogProduct(int $serverId, array $attributes = []): Product
    {
        if ($this->catalogSubcategoryId === null) {
            $category = DB::table('category')->insertGetId(['name' => 'TEST_CART_PRICING']);
            $this->catalogSubcategoryId = DB::table('subcategory')->insertGetId([
                'name' => 'TEST_CART_PRICING', 'category_id' => $category,
            ]);
        }

        return Product::create($attributes + [
            'server_id' => $serverId,
            'name' => "TEST_CART_PRICING_$serverId",
            'description' => '',
            'detailweb' => '',
            'price1' => 100,
            'price2' => 80,
            'price12' => 70,
            'status_server' => 1,
            'subcategory_id' => $this->catalogSubcategoryId,
        ]);
    }
}
