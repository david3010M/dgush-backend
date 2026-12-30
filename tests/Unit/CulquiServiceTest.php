<?php

namespace Tests\Unit;

use App\Services\CulquiService;
use Illuminate\Http\Request;
use ReflectionProperty;
use Tests\TestCase;

class CulquiServiceTest extends TestCase
{
    private const THREE_DS = [
        'eci' => '05', 'xid' => 'xid', 'cavv' => 'cavv',
        'protocolVersion' => '2.1.0', 'directoryServerTransactionId' => 'ds-id',
    ];

    /** @return array{0: array, 1: array} resultado del servicio y payload enviado a Culqi */
    private function charge(object|string $culqiResponse, array $extra = []): array
    {
        config(['services.culqi.secret_key' => 'sk_test_fake']);

        $charges = new class($culqiResponse) {
            public array $payload = [];

            public function __construct(private object|string $response)
            {
            }

            public function create(array $payload): object|string
            {
                $this->payload = $payload;

                return $this->response;
            }
        };

        $service = new CulquiService();
        (new ReflectionProperty($service, 'culqi'))->setValue($service, (object) ['Charges' => $charges]);

        $result = $service->createCharge(new Request($extra + [
            'amount' => 34000, 'description' => 'Pedido', 'email_address' => 'cliente@example.com', 'token' => 'tkn_test_1',
            'customer_first_name' => 'Ana', 'customer_last_name' => 'Test', 'cellphone' => '999999999',
        ]));

        return [$result, $charges->payload];
    }

    public function test_review_asks_for_3ds_instead_of_reporting_a_failed_payment(): void
    {
        [$result, $payload] = $this->charge(
            (object) ['action_code' => 'REVIEW', 'user_message' => 'El usuario necesita autenticarse'],
            ['device_finger_print_id' => 'device-1'],
        );

        $this->assertFalse($result['success']);
        $this->assertTrue($result['requires_3ds']);
        $this->assertStringNotContainsString('necesita autenticarse', $result['message']);
        $this->assertSame('device-1', $payload['antifraud_details']['device_finger_print_id']);
        $this->assertArrayNotHasKey('authentication_3DS', $payload);
    }

    public function test_second_attempt_sends_the_3ds_parameters(): void
    {
        [$result, $payload] = $this->charge((object) ['id' => 'chr_test_1'], [
            'device_finger_print_id' => 'device-1', 'authentication_3DS' => self::THREE_DS + ['campo_extra' => 'x'],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(self::THREE_DS, $payload['authentication_3DS']);
        $this->assertSame('tkn_test_1', $payload['source_id']);
    }

    public function test_declined_card_keeps_the_culqi_message(): void
    {
        [$result, $payload] = $this->charge((object) ['object' => 'error', 'user_message' => 'Tarjeta sin fondos']);

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('requires_3ds', $result);
        $this->assertSame('Tarjeta sin fondos', $result['message']);
        $this->assertArrayNotHasKey('antifraud_details', $payload);
    }

    // culqi-php devuelve los errores HTTP como el texto JSON de la respuesta, no como objeto.
    public function test_declined_card_as_json_text_keeps_the_culqi_message_and_code(): void
    {
        [$result] = $this->charge('{"object":"error","code":"card_declined","decline_code":"insufficient_funds","user_message":"Tarjeta sin fondos"}');

        $this->assertFalse($result['success']);
        $this->assertSame('Tarjeta sin fondos', $result['message']);
        $this->assertSame(400, $result['status']);
        $this->assertSame('card_declined', $result['code']);
        $this->assertSame('card_declined', $result['object']->code);
        $this->assertSame('insufficient_funds', $result['object']->decline_code);
    }

    public function test_review_as_json_text_asks_for_3ds(): void
    {
        [$result] = $this->charge('{"action_code":"REVIEW","user_message":"El usuario necesita autenticarse"}');

        $this->assertTrue($result['requires_3ds']);
    }

    public function test_plain_text_error_is_logged_but_not_shown_to_the_customer(): void
    {
        [$result] = $this->charge('Imposible conectar a Culqi API');

        $this->assertFalse($result['success']);
        $this->assertSame('Imposible conectar a Culqi API', $result['object']);
        $this->assertStringContainsString('No pudimos confirmar el pago', $result['message']);
        $this->assertSame(502, $result['status']);
        $this->assertSame('payment_unconfirmed', $result['code']);
    }

    public function test_technical_reason_for_the_merchant_is_not_shown_to_the_customer(): void
    {
        [$result] = $this->charge('{"object":"error","type":"authentication_error","merchant_message":"Llave secreta inválida"}');

        $this->assertSame(400, $result['status']);
        $this->assertStringNotContainsString('Llave', $result['message']);
        $this->assertSame('authentication_error', $result['code']);
        $this->assertSame('Llave secreta inválida', $result['object']->merchant_message);
    }
}
