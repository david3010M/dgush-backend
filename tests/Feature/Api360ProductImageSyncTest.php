<?php

namespace Tests\Feature;

use App\Http\Resources\OrderItemResource;
use App\Models\Image;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductDetails;
use App\Services\Api360Service;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class Api360ProductImageSyncTest extends TestCase
{
    // La BD importada se conserva: cada prueba termina con rollback.
    use DatabaseTransactions;

    private int $productId;

    private int $subcategoryId;

    private array $colors = [];

    private ResponseSequence $responses;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->responses = Http::fakeSequence('https://sistema.360sys.com.pe/api/online-store/products');

        $categoryId = DB::table('category')->insertGetId(['name' => 'ZZ IMAGE SYNC']);
        $this->subcategoryId = DB::table('subcategory')->insertGetId([
            'name' => 'ZZ IMAGE SYNC', 'category_id' => $categoryId, 'server_id' => 999901,
        ]);
        $this->productId = DB::table('product')->insertGetId([
            'name' => 'ZZ BLUSA GRETA', 'server_id' => 999902,
            'description' => '', 'detailweb' => '', 'price1' => 45, 'price2' => 42,
            'subcategory_id' => $this->subcategoryId, 'status_server' => '1',
        ]);
        DB::table('size')->insert(['name' => 'ZZ S', 'value' => 'zz-image-s', 'server_id' => 999903]);
        foreach (['AZUL', 'PERLA', 'VERDE MILITAR', 'ROJO'] as $index => $name) {
            $serverId = 999910 + $index;
            $this->colors[] = [
                'id' => DB::table('color')->insertGetId([
                    'name' => 'ZZ '.$name, 'hex' => '#ffffff', 'server_id' => $serverId, 'status' => '1',
                ]),
                'server_id' => $serverId,
                'url' => 'https://cdn.example.com/color-'.$index.'.jpg',
            ];
        }
    }

    private function image(string $url, ?int $colorId = null): Image
    {
        return Image::create([
            'product_id' => $this->productId, 'color_id' => $colorId, 'url' => $url, 'name' => basename($url),
        ]);
    }

    private function payload(array $photos = [], ?array $colors = null): array
    {
        $item = array_merge([
            'id' => 999902, 'name' => 'ZZ BLUSA GRETA', 'description' => '',
            'status' => true, 'currency' => 'PEN', 'category_id' => 999901, 'on_clearance' => false,
            'prices' => [['quantity' => 1, 'price' => 45]],
        ], $photos);
        if ($colors !== null) {
            $item['colors'] = $colors;
        }

        return $item;
    }

    private function sync(array $photos, ?array $colors = null): void
    {
        $item = $this->payload($photos, $colors);
        $this->responses->push(['data' => ['products' => [$item]]]);
        $result = app(Api360Service::class)->fetch_product('test-uuid');
        $this->assertTrue($result['status'], $result['message']);
    }

    public function test_product_with_stock_is_hidden_when_360_disables_it_and_visible_when_reactivated(): void
    {
        $this->sync(['status' => false, 'on_clearance' => true, 'clearance_price' => 30], [[
            'id' => $this->colors[0]['server_id'],
            'sizes' => [['id' => 999903, 'stock' => 5]],
        ]]);

        $this->assertSame('0', (string) Product::find($this->productId)->status_server);
        $this->postJson('/api/product/search', ['search' => 'ZZ BLUSA GRETA', 'liquidacion' => true])
            ->assertOk()->assertExactJson([]);
        $this->getJson('/api/product/'.$this->productId)->assertNotFound();

        $this->sync(['status' => true, 'on_clearance' => true, 'clearance_price' => 30]);
        $this->postJson('/api/product/search', ['search' => 'ZZ BLUSA GRETA', 'liquidacion' => true])
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $this->productId);
    }

    public function test_complete_sync_replaces_stale_photos_and_duplicates_and_keeps_four_color_images(): void
    {
        $photos = [
            'photo' => 'https://cdn.example.com/general-1.jpg',
            'photo2' => 'https://cdn.example.com/general-2.jpg',
            'photo3' => 'https://cdn.example.com/general-3.jpg',
        ];
        foreach (array_merge(array_values($photos), [
            'https://cdn.example.com/old-1.jpg', 'https://cdn.example.com/old-2.jpg',
            $photos['photo2'], $photos['photo3'],
        ]) as $url) {
            $this->image($url);
        }
        $colors = [];
        foreach ($this->colors as $color) {
            $this->image($color['url'], $color['id']);
            $colors[] = [
                'id' => $color['server_id'], 'images' => [$color['url']],
                'sizes' => [['id' => 999903, 'stock' => 1]],
            ];
        }
        $this->assertSame(11, Image::where('product_id', $this->productId)->count());

        $this->sync($photos, $colors);

        $images = Product::findOrFail($this->productId)->images($this->productId);
        $this->assertCount(7, $images);
        $this->assertEqualsCanonicalizing(array_values($photos), $images->whereNull('color_id')->pluck('url')->all());
        $this->assertEqualsCanonicalizing(array_column($this->colors, 'id'), $images->whereNotNull('color_id')->pluck('color_id')->all());
        $ids = $images->pluck('id')->all();

        $this->sync($photos, $colors);
        $this->assertSame($ids, Product::findOrFail($this->productId)->images($this->productId)->pluck('id')->all());
    }

    public function test_shared_url_keeps_separate_general_and_color_associations(): void
    {
        $color = $this->colors[0];
        $image = $this->image($color['url'], $color['id']);

        $this->sync(['photo' => $color['url'], 'photo2' => null, 'photo3' => null]);

        $this->assertDatabaseHas('image', ['id' => $image->id, 'color_id' => $color['id']]);
        $this->assertDatabaseHas('image', ['product_id' => $this->productId, 'url' => $color['url'], 'color_id' => null]);
        $this->assertSame(2, Image::where('product_id', $this->productId)->count());
    }

    public function test_explicitly_empty_photos_clear_only_general_images(): void
    {
        $this->image('https://cdn.example.com/old.jpg');
        $colorImage = $this->image($this->colors[0]['url'], $this->colors[0]['id']);

        $this->sync(['photo' => null, 'photo2' => '', 'photo3' => null]);

        $this->assertSame([$colorImage->id], Image::where('product_id', $this->productId)->pluck('id')->all());
    }

    public function test_missing_and_partial_photo_fields_preserve_existing_images(): void
    {
        $image = $this->image('https://cdn.example.com/existing.jpg');
        $this->sync([]);
        $this->assertDatabaseHas('image', ['id' => $image->id]);

        $this->sync(['photo' => 'https://cdn.example.com/new.jpg']);
        $this->assertDatabaseHas('image', ['id' => $image->id]);
        $this->assertSame(2, Image::where('product_id', $this->productId)->count());
    }

    public function test_color_sync_removes_old_and_duplicate_images_only_in_that_color(): void
    {
        $color = $this->colors[0];
        $this->image('https://cdn.example.com/old-color.jpg', $color['id']);
        $kept = $this->image($color['url'], $color['id']);
        $this->image($color['url'], $color['id']);
        $general = $this->image($color['url']);
        $otherColor = $this->image($color['url'], $this->colors[1]['id']);

        $this->sync([], [['id' => $color['server_id'], 'images' => [$color['url'], $color['url']]]]);

        $this->assertEqualsCanonicalizing(
            [$kept->id, $general->id, $otherColor->id],
            Image::where('product_id', $this->productId)->pluck('id')->all()
        );
    }

    public function test_empty_color_images_clear_that_color_but_missing_images_preserve_it(): void
    {
        $color = $this->colors[0];
        $image = $this->image($color['url'], $color['id']);
        $general = $this->image('https://cdn.example.com/general.jpg');
        $this->sync([], [['id' => $color['server_id']]]);
        $this->assertDatabaseHas('image', ['id' => $image->id]);

        $this->sync([], [['id' => $color['server_id'], 'images' => []]]);
        $this->assertSame([$general->id], Image::where('product_id', $this->productId)->pluck('id')->all());
    }

    public function test_sync_preserves_manual_images_even_when_360_returns_the_same_urls(): void
    {
        $color = $this->colors[0];
        $general = $this->image('https://cdn.example.com/manual.jpg');
        $general->update(['name' => $this->productId.'/manual.jpg']);
        $colorImage = $this->image($color['url'], $color['id']);
        $colorImage->update(['name' => $this->productId.'/manual-color.jpg']);

        $this->sync(
            ['photo' => $general->url, 'photo2' => null, 'photo3' => null],
            [['id' => $color['server_id'], 'images' => [$colorImage->url]]]
        );
        $this->assertDatabaseHas('image', ['id' => $general->id, 'name' => $general->name]);
        $this->assertDatabaseHas('image', ['id' => $colorImage->id, 'name' => $colorImage->name]);

        $this->sync(
            ['photo' => null, 'photo2' => null, 'photo3' => null],
            [['id' => $color['server_id'], 'images' => []]]
        );
        $this->assertEqualsCanonicalizing(
            [$general->id, $colorImage->id],
            Image::where('product_id', $this->productId)->pluck('id')->all()
        );
    }

    public function test_cleanup_preserves_images_for_other_products_subcategories_and_banners(): void
    {
        $otherProductId = DB::table('product')->insertGetId([
            'name' => 'ZZ OTHER PRODUCT', 'server_id' => 999904,
            'description' => '', 'detailweb' => '', 'price1' => 45, 'price2' => 42,
            'subcategory_id' => $this->subcategoryId,
        ]);
        $otherProduct = $this->image('https://cdn.example.com/other-product.jpg');
        $otherProduct->update(['product_id' => $otherProductId]);
        $subcategory = $this->image('https://cdn.example.com/subcategory.jpg');
        $subcategory->update(['subcategory_id' => $this->subcategoryId]);
        $banner = $this->image('https://cdn.example.com/banner.jpg');
        DB::table('banners')->insert([
            'type' => 'image', 'name' => 'ZZ BANNER', 'route' => $banner->url,
            'image_id' => $banner->id, 'deleted_at' => now(),
        ]);
        $stale = $this->image('https://cdn.example.com/old.jpg');

        $this->sync(['photo' => null, 'photo2' => null, 'photo3' => null]);

        foreach ([$otherProduct, $subcategory, $banner] as $image) {
            $this->assertDatabaseHas('image', ['id' => $image->id, 'url' => $image->url]);
        }
        $this->assertDatabaseMissing('image', ['id' => $stale->id]);
    }

    public function test_image_group_is_rolled_back_when_a_write_fails(): void
    {
        $original = $this->image('https://cdn.example.com/original.jpg');
        Image::creating(function (Image $image) {
            if ($image->url === 'https://cdn.example.com/fail.jpg') {
                throw new \RuntimeException('Simulated image write failure');
            }
        });
        $this->responses->push(['data' => ['products' => [[
            'id' => 999902, 'name' => 'ZZ BLUSA GRETA', 'description' => '',
            'status' => true, 'currency' => 'PEN', 'category_id' => 999901, 'on_clearance' => false,
            'photo' => 'https://cdn.example.com/new.jpg',
            'photo2' => 'https://cdn.example.com/fail.jpg', 'photo3' => null,
        ]]]]);

        $result = app(Api360Service::class)->fetch_product('test-uuid');

        $this->assertFalse($result['status']);
        $this->assertStringContainsString('Simulated image write failure', $result['message']);
        $this->assertSame([$original->id], Image::where('product_id', $this->productId)->pluck('id')->all());
    }

    public static function invalidImagePayloads(): array
    {
        return [
            'photo is an array' => [['photo' => ['invalid']]],
            'photo is an empty array' => [['photo' => []]],
            'photo is not a URL' => [['photo' => 'invalid']],
            'photo exceeds the database length' => [['photo' => 'https://cdn.example.com/'.str_repeat('a', 250).'.jpg']],
            'color images is a string' => [['colors' => [['id' => 999910, 'images' => 'invalid']]]],
            'color image is null' => [['colors' => [['id' => 999910, 'images' => [null]]]]],
            'color image is an array' => [['colors' => [['id' => 999910, 'images' => [['invalid']]]]]],
            'color image is empty' => [['colors' => [['id' => 999910, 'images' => ['']]]]],
            'color image is not a URL' => [['colors' => [['id' => 999910, 'images' => ['invalid']]]]],
        ];
    }

    #[DataProvider('invalidImagePayloads')]
    public function test_malformed_image_data_is_rejected_before_changing_the_product(array $overrides): void
    {
        $original = $this->image('https://cdn.example.com/original.jpg');
        $item = array_replace($this->payload([
            'photo' => 'https://cdn.example.com/new.jpg', 'photo2' => null, 'photo3' => null,
        ]), $overrides);
        $this->responses->push(['data' => ['products' => [$item]]]);

        $result = app(Api360Service::class)->fetch_product('test-uuid');

        $this->assertFalse($result['status']);
        $this->assertSame([$original->id], Image::where('product_id', $this->productId)->pluck('id')->all());
        $this->assertEquals(42, DB::table('product')->where('id', $this->productId)->value('price2'));
    }

    public function test_remote_failure_and_empty_catalog_preserve_existing_images(): void
    {
        $original = $this->image('https://cdn.example.com/original.jpg');
        $this->responses->pushStatus(503)->push(['data' => ['products' => []]]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $result = app(Api360Service::class)->fetch_product('test-uuid');
            $this->assertFalse($result['status']);
            $this->assertSame([$original->id], Image::where('product_id', $this->productId)->pluck('id')->all());
        }
    }

    public function test_invalid_images_in_a_later_product_reject_the_catalog_before_any_updates(): void
    {
        $original = $this->image('https://cdn.example.com/original.jpg');
        $first = $this->payload(['photo' => 'https://cdn.example.com/new.jpg', 'photo2' => null, 'photo3' => null]);
        $second = array_replace($this->payload(['photo' => ['invalid']]), ['id' => 999905, 'name' => 'ZZ INVALID PRODUCT']);
        $this->responses->push(['data' => ['products' => [$first, $second]]]);

        $result = app(Api360Service::class)->fetch_product('test-uuid');

        $this->assertFalse($result['status']);
        $this->assertSame([$original->id], Image::where('product_id', $this->productId)->pluck('id')->all());
        $this->assertEquals(42, DB::table('product')->where('id', $this->productId)->value('price2'));
        $this->assertDatabaseMissing('product', ['server_id' => 999905]);
    }

    public function test_product_and_order_item_render_when_sync_removes_the_last_photo(): void
    {
        $this->image('https://cdn.example.com/original.jpg');
        $detail = ProductDetails::create([
            'product_id' => $this->productId, 'color_id' => $this->colors[0]['id'],
            'size_id' => DB::table('size')->where('server_id', 999903)->value('id'),
            'stock' => 2, 'status' => true,
        ]);
        $orderItem = (new OrderItem(['quantity' => 1, 'price' => 45]))->setRelation('productDetail', $detail);

        $this->sync(['photo' => null, 'photo2' => null, 'photo3' => null]);

        $this->getJson('/api/product/'.$this->productId)->assertOk()->assertJsonCount(0, 'images');
        $this->getJson('/api/product')->assertOk()->assertJsonPath('data.0.image', url('images/placeholder.svg'));
        $data = (new OrderItemResource($orderItem))->resolve(request());
        $this->assertNull($data['image']);
        $this->assertSame($this->productId, $data['product_id']);

        $missingDetail = (new OrderItem)->setRelation('productDetail', null);
        $this->assertNull((new OrderItemResource($missingDetail))->resolve(request())['image']);
    }
}
