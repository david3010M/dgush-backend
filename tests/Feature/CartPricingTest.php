<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\User;
use App\Models\Zone;
use App\Services\Api360Service;
use App\Services\CulquiService;
use App\Services\StockReservationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CatalogProductFixtures;
use Tests\TestCase;

class CartPricingTest extends TestCase
{
    use DatabaseTransactions;
    use CatalogProductFixtures;

    private const REGULAR = 999701;
    private const OTHER = 999702;
    private const CLEARANCE = 999703;
    private const OFFER = 999704;

    public static function carts(): array
    {
        return [
            'tres normales de distintos productos' => [[self::REGULAR => 2, self::OTHER => 1], 3, [80, 80], 240],
            'dos normales y una en liquidación' => [[self::REGULAR => 2, self::CLEARANCE => 1], 2, [100, 40], 240],
            'tres normales y una en liquidación' => [[self::REGULAR => 3, self::CLEARANCE => 1], 3, [80, 40], 280],
            'once normales y una en liquidación' => [[self::REGULAR => 11, self::CLEARANCE => 1], 11, [80, 40], 920],
            'doce normales y una en liquidación' => [[self::REGULAR => 12, self::CLEARANCE => 1], 12, [70, 40], 880],
            'solo liquidación' => [[self::CLEARANCE => 12], 0, [40], 480],
            'oferta activa' => [[self::REGULAR => 2, self::OFFER => 1], 2, [100, 60], 260],
            'sin precio por docena' => [[self::OTHER => 12], 12, [80], 960],
            'carrito vacío' => [[], 0, [], 0],
        ];
    }

    #[DataProvider('carts')]
    public function test_cart_quotes_catalog_prices(array $quantities, int $eligible, array $prices, int $subtotal): void
    {
        $this->catalogProduct(self::REGULAR);
        $this->catalogProduct(self::OTHER, ['price12' => 0]);
        $this->catalogProduct(self::CLEARANCE, ['liquidacion' => true, 'priceLiquidacion' => 40]);
        $this->catalogProduct(self::OFFER, ['status' => 'onsale', 'priceOferta' => 60]);

        $products = [];
        foreach ($quantities as $id => $quantity) {
            $products[] = ['id' => $id, 'quantity' => $quantity, 'price' => 1];
        }

        $response = $this->postJson('/api/cart/quote', ['products' => $products])
            ->assertOk()
            ->assertJsonPath('quantity', array_sum($quantities))
            ->assertJsonPath('wholesale_quantity', $eligible)
            ->assertJsonPath('subtotal', $subtotal);

        $this->assertSame($prices, array_column($response->json('products'), 'price'));
    }

    public function test_cart_rejects_unavailable_products(): void
    {
        $this->catalogProduct(self::REGULAR, ['status_server' => 0]);

        $this->postJson('/api/cart/quote', ['products' => [['id' => self::REGULAR, 'quantity' => 1]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('products.0.id');
    }

    public function test_checkout_persists_catalog_prices_and_checks_the_charge_amount(): void
    {
        $regular = $this->catalogProduct(self::REGULAR);
        $this->catalogProduct(self::CLEARANCE, ['liquidacion' => true, 'priceLiquidacion' => 40]);
        $zone = Zone::create(['name' => 'TEST_CART', 'server_id' => 999706, 'sendCost' => 12, 'status' => true]);
        $coupon = Coupon::create([
            'name' => 'TEST_CART', 'description' => 'Test', 'code' => 'TEST_CART_999',
            'type' => 'discount', 'indicator' => 'subtotal', 'value' => 10, 'expires_at' => now()->addDay(),
        ]);
        DB::table('color')->insert(['name' => 'TEST CART', 'hex' => '#FFFFFF', 'server_id' => 999707]);
        DB::table('size')->insert(['name' => 'TEST CART', 'value' => 'TEST_CART', 'server_id' => 999708]);
        $typeId = DB::table('typeuser')->insertGetId(['name' => 'TEST_CART']);
        $personId = DB::table('people')->insertGetId(['dni' => '12345678', 'email' => 'cart@example.com']);
        Sanctum::actingAs(User::factory()->create([
            'lastnames' => 'Test', 'typeuser_id' => $typeId, 'person_id' => $personId,
        ]));

        $this->partialMock(Api360Service::class)->shouldReceive('update_stock_consultando_360')->andReturn((object) []);
        $this->mock(StockReservationService::class)->shouldReceive('availableFor')->andReturn(20.0);
        Http::fake(['sistema.360sys.com.pe/*' => Http::response([], 404)]);

        $payment = $this->mock(CulquiService::class);
        $payment->shouldReceive('createCharge')->once()->andThrow(new \Exception('SQLSTATE detalle-interno'));
        $payment->shouldReceive('createCharge')->times(4)
            ->withArgs(fn (Request $request) => $request->amount === 24200)
            ->andReturn(
                ['success' => false, 'requires_3ds' => true, 'message' => 'Verifica tu compra', 'object' => []],
                [
                    'success' => false, 'message' => 'Tarjeta sin fondos', 'code' => 'card_declined', 'status' => 400,
                    'object' => ['decline_code' => 'insufficient_funds', 'merchant_message' => 'Detalle interno'],
                ],
                ['success' => false, 'message' => 'No pudimos confirmar', 'code' => 'payment_unconfirmed', 'status' => 502, 'object' => 'x'],
                ['success' => true, 'object' => ['id' => 'test-charge']],
            );
        $payment->shouldReceive('orderPostRequest')->once()
            ->withArgs(fn ($path, $uuid, $payload) => $path === 'orders'
                && $payload['total'] == 242 && array_column($payload['products'], 'price') === [100.0, 40.0])
            ->andReturn(['status' => true, 'data' => ['data' => ['id' => 999709]]]);

        $payload = [
            'mode' => 'DELIVERY', 'zone_id' => $zone->server_id, 'coupon' => $coupon->code,
            'cellphone' => '999999999', 'email_address' => 'cart@example.com', 'address' => 'Test 123',
            'customer_dni' => '12345678', 'customer_first_name' => 'Test', 'customer_last_name' => 'Cart',
            'products' => [
                ['id' => self::REGULAR, 'color_id' => 999707, 'size_id' => 999708, 'quantity' => 2, 'price' => 80],
                ['id' => self::CLEARANCE, 'color_id' => 999707, 'size_id' => 999708, 'quantity' => 1],
            ],
        ];

        $orderId = $this->postJson('/api/order', $payload)
            ->assertCreated()
            ->assertJsonPath('order.products.0.price', 100)
            ->assertJsonPath('order.products.1.price', 40)
            ->json('order.id');
        $this->assertDatabaseHas('order_details', ['order_id' => $orderId, 'product_id' => $regular->id, 'price' => 100]);
        $this->assertDatabaseHas('order', ['id' => $orderId, 'subtotal' => 240, 'total' => 242]);

        unset($payload['coupon']);
        $payload['zone_id'] = $zone->id;
        $payload += [
            'coupon_id' => $coupon->id, 'description' => 'Pedido test', 'token' => 'test-token',
            'payment_method' => 'TARJETA', 'payment_card_name' => 'VISA', 'payment_card_type' => 'CREDITO',
        ];

        $this->postJson("/api/order/$orderId/pay", $payload + ['amount' => 20200])->assertUnprocessable();
        // Error inesperado: el detalle técnico queda en los logs y no llega a la clienta.
        $this->postJson("/api/order/$orderId/pay", $payload + ['amount' => 24200])
            ->assertStatus(500)
            ->assertExactJson([
                'success' => false,
                'message' => 'No pudimos confirmar el pago. Antes de reintentar, revisa si tu banco registró el cobro.',
            ]);
        $this->assertDatabaseHas('culqui_logs', [['action', '=', 'exception_caught'], ['response', 'like', '%detalle-interno%']]);
        // Primer intento: el banco pide 3DS y no se registra nada en 360Sys (orderPostRequest solo ocurre una vez).
        $this->postJson("/api/order/$orderId/pay", $payload + ['amount' => 24200])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('requires_3ds', true);
        // Rechazo: motivo y código para la clienta; el detalle interno queda solo en los logs.
        $this->postJson("/api/order/$orderId/pay", $payload + ['amount' => 24200])
            ->assertStatus(400)
            ->assertExactJson(['success' => false, 'message' => 'El pago falló.', 'error' => 'Tarjeta sin fondos', 'code' => 'card_declined']);
        // Sin respuesta de Culqi no se sabe si cobró: con 5xx el frontend no ofrece reintentar.
        $this->postJson("/api/order/$orderId/pay", $payload + ['amount' => 24200])
            ->assertStatus(502)
            ->assertJsonPath('code', 'payment_unconfirmed');
        $this->assertDatabaseHas('order', ['id' => $orderId, 'server_id' => null]);

        $this->postJson("/api/order/$orderId/pay", $payload + [
            'amount' => 24200, 'authentication_3DS' => ['eci' => '05', 'xid' => 'x', 'cavv' => 'secreto-cavv'],
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseMissing('culqui_logs', [['request', 'like', '%secreto-cavv%']]);
    }
}
