<?php

namespace Tests\Feature;

use App\Models\CulquiLog;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CulquiLogTest extends TestCase
{
    use DatabaseTransactions;

    private function actingAsType(int $typeId): User
    {
        DB::table('typeuser')->insertOrIgnore(['id' => $typeId, 'name' => "TEST_$typeId"]);
        $personId = DB::table('people')->insertGetId(['dni' => '12345678', 'email' => "log$typeId@example.com"]);
        $user = User::factory()->create(['lastnames' => 'Test', 'typeuser_id' => $typeId, 'person_id' => $personId]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_checkout_error_is_stored_without_card_data(): void
    {
        $user = $this->actingAsType(2);

        $this->withHeader('User-Agent', 'FBAN/FBIOS')->postJson('/api/checkout/error', [
            'source' => 'culqi_message',
            'order_id' => 77,
            'amount' => 4500,
            'card_number' => '4111111111111111',
            'error' => ['message' => 'Falló 4111 1111 1111 1111', 'code' => 'CNP0389', 'cvv' => '123'],
        ])->assertNoContent();

        $log = CulquiLog::latest('id')->first();
        $this->assertSame('checkout_error', $log->action);
        $this->assertEquals([
            'source' => 'culqi_message', 'order_id' => 77, 'amount' => 4500,
            'user_id' => $user->id, 'email' => $user->email, 'user_agent' => 'FBAN/FBIOS',
        ], json_decode($log->request, true));
        $this->assertEquals(
            ['success' => false, 'message' => 'Falló [oculto]', 'code' => 'CNP0389'],
            json_decode($log->response, true)
        );
    }

    public function test_checkout_error_needs_a_session_and_a_valid_source(): void
    {
        $this->postJson('/api/checkout/error', ['source' => 'culqi_message'])->assertUnauthorized();

        $this->actingAsType(2);
        $this->postJson('/api/checkout/error', ['source' => 'otro'])->assertUnprocessable();
        // Un timeout de Culqi puede llegar sin ningún detalle.
        $this->postJson('/api/checkout/error', ['source' => 'culqi_message'])->assertNoContent();
    }

    public function test_only_administrators_can_read_the_logs(): void
    {
        $this->getJson('/api/culqi-logs')->assertUnauthorized();
        $this->actingAsType(2);
        $this->getJson('/api/culqi-logs')->assertForbidden();
    }

    public function test_logs_show_the_reason_and_can_be_filtered(): void
    {
        $this->travelTo('2031-01-15 08:03:00');
        AuditLogService::log('culqi_create_charge', ['order_id' => 5, 'token' => 'tkn_secreto', 'email_address' => 'Ana@example.com', 'amount' => 4500], [
            'success' => false, 'message' => 'Tarjeta sin fondos',
            'object' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'],
        ]);
        AuditLogService::log('culqi_create_charge', ['amount' => 100], ['success' => false, 'requires_3ds' => true, 'message' => '3DS']);
        AuditLogService::log('culqi_create_charge', ['amount' => 100], ['success' => true, 'message' => 'Pago procesado']);
        AuditLogService::log('api360_order_post', ['uuid' => 'x'], ['status' => false, 'message' => 'Sin stock']);
        AuditLogService::log('exception_caught', ['order_id' => 5], ['error' => 'Falló']);

        $this->actingAsType(1);
        $day = '/api/culqi-logs?from=2031-01-15&to=2031-01-15';

        $this->assertSame(
            ['error', 'error', 'ok', 'requires_3ds', 'error'],
            array_column($this->getJson($day)->assertOk()->json('data'), 'status')
        );
        $this->getJson("$day&only_errors=true")->assertJsonPath('meta.total', 3);
        $this->getJson("$day&action=culqi_create_charge")->assertJsonPath('meta.total', 3);
        $this->getJson("$day&search=%25")->assertJsonPath('meta.total', 0);
        $this->getJson('/api/culqi-logs?from=2031-01-16')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/culqi-logs?per_page=500')->assertUnprocessable();

        $response = $this->getJson("$day&search=ana@EXAMPLE.com")->assertJsonPath('meta.total', 1);
        $response->assertJson(['data' => [[
            'order_id' => 5, 'amount' => 45, 'email' => 'Ana@example.com', 'message' => 'Tarjeta sin fondos',
            'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'created_at' => '2031-01-15 08:03:00',
        ]]]);
        $this->assertStringNotContainsString('tkn_secreto', $response->getContent());
    }

    // Registros anteriores a la corrección de CulquiService: el motivo quedó como texto en object.
    public function test_old_logs_show_the_reason_saved_as_text(): void
    {
        $this->travelTo('2031-01-15 08:03:00');
        foreach (['{"code":"card_declined","decline_code":"insufficient_funds","user_message":"Tarjeta sin fondos"}', 'Imposible conectar a Culqi API'] as $object) {
            AuditLogService::log('culqi_create_charge', ['amount' => 600], [
                'success' => false, 'message' => 'Error al procesar el pago', 'object' => $object,
            ]);
        }

        $this->actingAsType(1);
        $this->getJson('/api/culqi-logs?from=2031-01-15&to=2031-01-15')->assertOk()->assertJson(['data' => [
            ['status' => 'error', 'message' => 'Imposible conectar a Culqi API', 'code' => null],
            ['status' => 'error', 'message' => 'Tarjeta sin fondos', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds'],
        ]]);
    }
}
