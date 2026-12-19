<?php

namespace Tests\Feature;

use App\Models\Color;
use App\Models\Product;
use App\Models\ProductDetails;
use App\Models\Size;
use App\Models\User;
use App\Models\WishItem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CatalogProductFixtures;
use Tests\TestCase;

class StorefrontProductVisibilityTest extends TestCase
{
    use DatabaseTransactions;
    use CatalogProductFixtures;

    private Color $blue;
    private Size $medium;

    protected function setUp(): void
    {
        parent::setUp();

        $this->blue = Color::create(['name' => 'ZZWEB Azul', 'value' => 'zzweb-azul', 'hex' => '#0000FF', 'server_id' => 999821]);
        $this->medium = Size::create(['name' => 'ZZWEB M', 'value' => 'zzweb-m', 'server_id' => 999822]);
        Http::preventStrayRequests();
    }

    private function variant(Product $product, float $stock, array $attributes = []): ProductDetails
    {
        return $product->productDetails()->create($attributes + [
            'color_id' => $this->blue->id, 'size_id' => $this->medium->id, 'stock' => $stock, 'status' => true,
        ]);
    }

    public function test_storefront_hides_disabled_products_and_products_without_available_stock(): void
    {
        $source = $this->catalogProduct(999811, ['name' => 'ZZ Ficha visible']);
        $available = $this->catalogProduct(999812, ['name' => 'ZZWEB Disponible']);
        $inactive = $this->catalogProduct(999813, ['name' => 'ZZWEB Inactivo', 'status_server' => 0, 'score' => 9]);
        $soldOut = $this->catalogProduct(999814, ['name' => 'ZZWEB Agotado', 'score' => 8]);
        $reserved = $this->catalogProduct(999815, ['name' => 'ZZWEB Reservado', 'score' => 7]);
        $disabledVariant = $this->catalogProduct(999816, ['name' => 'ZZWEB Variante inactiva', 'score' => 6]);
        $deletedVariant = $this->catalogProduct(999817, ['name' => 'ZZWEB Variante eliminada', 'score' => 5]);
        $clearance = $this->catalogProduct(999818, ['name' => 'ZZWEB Liquidación', 'liquidacion' => true, 'priceLiquidacion' => 60]);
        $clearanceSoldOut = $this->catalogProduct(999819, ['name' => 'ZZWEB Liquidación agotada', 'liquidacion' => true, 'priceLiquidacion' => 60]);
        $this->variant($source, 2);
        $this->variant($available, 2);
        $this->variant($inactive, 2);
        $this->variant($soldOut, 0);
        $this->variant($reserved, 2);
        $this->variant($disabledVariant, 2, ['status' => false]);
        $this->variant($deletedVariant, 2)->delete();
        $this->variant($clearance, 2);
        $this->variant($clearanceSoldOut, 0);

        $reservation = ['color_id' => $this->blue->id, 'size_id' => $this->medium->id, 'quantity' => 2, 'status' => 'activa'];
        DB::table('stock_reservations')->insert([
            $reservation + ['product_id' => $reserved->id, 'reference' => 'ZZWEB ACTIVA', 'expires_at_utc' => now('UTC')->addHour()],
            $reservation + ['product_id' => $available->id, 'reference' => 'ZZWEB VENCIDA', 'expires_at_utc' => now('UTC')->subHour()],
        ]);

        $storefront = collect($this->getJson('/api/product')->assertOk()->json('data'))
            ->filter(fn ($product) => str_starts_with($product['name'], 'ZZWEB'));
        $this->assertEqualsCanonicalizing([$available->id, $clearance->id], $storefront->pluck('id')->all());

        $search = $this->postJson('/api/product/search', ['search' => 'ZZWEB'])->assertOk()->json();
        $this->assertEqualsCanonicalizing([$available->id, $clearance->id], array_column($search, 'id'));
        $this->postJson('/api/product/searchPaginate', ['search' => 'ZZWEB', 'per_page' => 1])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $available->id);
        $this->postJson('/api/product/searchPaginate', ['search' => 'ZZWEB', 'liquidacion' => false])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $available->id);
        $this->postJson('/api/product/searchPaginate', ['search' => 'ZZWEB', 'liquidacion' => true])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $clearance->id);

        $clearanceList = $this->getJson('/api/product/liquidacion')->assertOk();
        $clearanceList->assertJsonFragment(['id' => $clearance->id])->assertJsonMissing(['id' => $clearanceSoldOut->id]);

        $subcategory = $this->getJson("/api/subcategory/{$source->subcategory_id}")->assertOk()->json('products');
        $this->assertEqualsCanonicalizing([$source->id, $available->id, $clearance->id], array_column($subcategory, 'id'));

        Http::fake(['https://sistema.360sys.com.pe/api/online-store/products/*/stock*' => Http::response(['stock' => 2])]);
        foreach (['product', 'productShow'] as $path) {
            $related = $this->getJson("/api/$path/{$source->id}")->assertOk()->json('productRelated');
            $this->assertEqualsCanonicalizing([$available->id, $clearance->id], array_column($related, 'id'));
            foreach ([$inactive, $soldOut, $reserved, $disabledVariant, $deletedVariant, $clearanceSoldOut] as $hidden) {
                $this->getJson("/api/$path/{$hidden->id}")->assertNotFound();
            }
        }
        $related = $this->getJson("/api/product/subcategoryRelated/{$source->id}")->assertOk()->json();
        $this->assertEqualsCanonicalizing([$available->id, $clearance->id], array_column($related, 'id'));
    }

    public function test_product_page_hides_a_product_when_the_stock_refresh_depletes_it(): void
    {
        $product = $this->catalogProduct(999811);
        $this->variant($product, 2);
        Http::fake(['https://sistema.360sys.com.pe/api/online-store/products/*/stock*' => Http::response(['stock' => 0])]);

        $this->getJson("/api/productShow/{$product->id}")->assertNotFound();
        $this->getJson("/api/product/{$product->id}")->assertNotFound();
    }

    public function test_color_and_size_filters_match_the_same_available_variant(): void
    {
        $red = Color::create(['name' => 'ZZWEB Rojo', 'value' => 'zzweb-rojo', 'hex' => '#FF0000']);
        $large = Size::create(['name' => 'ZZWEB L', 'value' => 'zzweb-l']);
        $soldOutMatch = $this->catalogProduct(999811, ['name' => 'ZZWEB Agotado en M azul']);
        $differentVariants = $this->catalogProduct(999812, ['name' => 'ZZWEB Dos combinaciones']);
        $matching = $this->catalogProduct(999813, ['name' => 'ZZWEB Disponible en M azul']);
        $this->variant($soldOutMatch, 0);
        $this->variant($soldOutMatch, 2, ['color_id' => $red->id, 'size_id' => $large->id]);
        $this->variant($differentVariants, 2, ['size_id' => $large->id]);
        $this->variant($differentVariants, 2, ['color_id' => $red->id]);
        $this->variant($matching, 2);

        $this->postJson('/api/product/search', ['search' => 'ZZWEB', 'color' => [$this->blue->value], 'size' => [$this->medium->value]])
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $matching->id);
        $this->postJson('/api/product/searchPaginate', ['search' => 'ZZWEB', 'color' => [(string) $this->blue->id], 'size' => [(string) $this->medium->id]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_suggestions_work_when_the_subcategory_has_no_category(): void
    {
        $source = $this->catalogProduct(999811);
        $related = $this->catalogProduct(999812, ['score' => 100]);
        $this->variant($related, 2);
        $source->subcategory()->update(['category_id' => null]);

        $this->getJson("/api/product/subcategoryRelated/{$source->id}")
            ->assertOk()->assertJsonFragment(['id' => $related->id]);
    }

    public function test_favorites_hide_sold_out_and_disabled_products(): void
    {
        $soldOut = $this->catalogProduct(999811, ['name' => 'ZZWEB Agotado']);
        $inactive = $this->catalogProduct(999812, ['name' => 'ZZWEB Inactivo', 'status_server' => 0]);
        $available = $this->catalogProduct(999813, ['name' => 'ZZWEB Disponible']);
        $soldOutVariant = $this->variant($soldOut, 0);
        $inactiveVariant = $this->variant($inactive, 2);
        $availableVariant = $this->variant($available, 2);
        $typeId = DB::table('typeuser')->insertGetId(['name' => 'ZZWEB']);
        $personId = DB::table('people')->insertGetId(['dni' => '87654321', 'email' => 'stock@example.com']);
        $user = User::factory()->create(['lastnames' => 'Test', 'typeuser_id' => $typeId, 'person_id' => $personId]);
        $soldOutFavorite = WishItem::create(['user_id' => $user->id, 'product_details_id' => $soldOutVariant->id]);
        $inactiveFavorite = WishItem::create(['user_id' => $user->id, 'product_details_id' => $inactiveVariant->id]);
        $availableFavorite = WishItem::create(['user_id' => $user->id, 'product_details_id' => $availableVariant->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/wishitem')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $availableFavorite->id);
        $this->getJson("/api/wishitem/{$availableFavorite->id}")->assertOk();
        $this->getJson("/api/wishitem/{$soldOutFavorite->id}")->assertNotFound();
        $this->getJson("/api/wishitem/{$inactiveFavorite->id}")->assertNotFound();
        $this->postJson('/api/wishitem', [
            'product_id' => $soldOut->id, 'color_id' => $this->blue->id, 'size_id' => $this->medium->id,
        ])->assertNotFound();
    }
}
