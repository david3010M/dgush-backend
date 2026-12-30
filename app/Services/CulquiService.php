<?php
namespace App\Services;

use Culqi\Culqi;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CulquiService
{

    protected $culqi;

    public function __construct()
    {
        $this->culqi = new Culqi([
            'api_key' => config('services.culqi.secret_key'),
        ]);
    }

    /**
     * Crea un cargo con Culqi.
     *
     * @throws \Exception
     */
    public function createCharge(Request $request): array
    {
        $payload = [
            "amount" => $request->amount,
            "capture" => true,
            "currency_code" => "PEN",
            "description" => $request->description !== '-' ? $request->description : 'Pago de pedido',
            "email" => $request->email_address,
            "installments" => 0,
            "source_id" => $request->token,
        ];

        // Debe ser el mismo device_finger_print_id en el primer intento y en el posterior al 3DS.
        if ($request->filled('device_finger_print_id')) {
            $payload['antifraud_details'] = [
                'first_name' => $request->customer_first_name,
                'last_name' => $request->customer_last_name,
                'phone_number' => $request->cellphone,
                'device_finger_print_id' => $request->device_finger_print_id,
            ];
        }

        if ($request->filled('authentication_3DS')) {
            $payload['authentication_3DS'] = array_filter(Arr::only(
                $request->input('authentication_3DS'),
                ['eci', 'xid', 'cavv', 'protocolVersion', 'directoryServerTransactionId']
            ));
        }

        $charge = $this->culqi->Charges->create($payload);

        // culqi-php devuelve los rechazos como el texto JSON de la respuesta, no como objeto.
        if (is_string($charge)) {
            $decoded = json_decode($charge);
            $charge = is_object($decoded) ? $decoded : $charge;
        }

        // No es un rechazo: el banco pide autenticar al titular (3DS) y aún no se cobró nada.
        if (($charge->action_code ?? null) === 'REVIEW') {
            return [
                'success' => false,
                'requires_3ds' => true,
                'message' => 'Tu banco solicita verificar esta compra (3D Secure). Aún no se ha realizado ningún cobro.',
                'object' => $charge,
                'status' => 200,
            ];
        }

        // Sin una respuesta legible de Culqi (por ejemplo, un corte de conexión) no se sabe si llegó a cobrar.
        if (!is_object($charge)) {
            return [
                'success' => false,
                'message' => 'No pudimos confirmar el pago. Antes de reintentar, revisa si tu banco registró el cobro.',
                'code' => 'payment_unconfirmed',
                'object' => $charge,
                'status' => 502,
            ];
        }

        if (!isset($charge->id)) {
            return [
                'success' => false,
                // merchant_message es para el comercio: queda en los logs, no se muestra a la clienta.
                'message' => $charge->user_message ?? 'No se pudo procesar el pago. Intenta con otro medio de pago.',
                'code' => $charge->code ?? $charge->type ?? 'payment_rejected',
                'object' => $charge,
                'status' => 400,
            ];
        }

        return [
            'success' => true,
            'message' => 'Pago procesado correctamente',
            'object' => $charge,
            'status' => 200,
        ];
    }

    public function orderPostRequest(
        string $endpoint,
        string $authorizationUiid,
        array $postBody = []
    ) {
        try {
            $url = "https://sistema.360sys.com.pe/api/online-store/" . $endpoint;
            $authorizationUiid = !empty($authorizationUiid) ? $authorizationUiid : env('APP_UUID_TIENDA');

            $response = HttP::withHeaders([
                'Authorization' => $authorizationUiid,
                'Accept' => 'application/json',
            ])->post($url, $postBody);

            if ($response->successful()) {
                return [
                    'status' => true,
                    'message' => 'Solicitud POST exitosa.',
                    'data' => $response->json(),
                ];
            }

            // Log de error si la respuesta no fue exitosa
            Log::error("POST Fallido a {$url}", [
                'status_code' => $response->status(),
                'body' => $response->body(),
            ]);

            return [
                'status' => false,
                'message' => 'La solicitud POST falló.',
                'data' => $response->json(),
            ];
        } catch (\Exception $e) {
            Log::error("Excepción en POST a {$url}", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'status' => false,
                'message' => 'Error interno, revisa el log.',
            ];
        }
    }
}
