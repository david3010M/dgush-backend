<?php

namespace App\Http\Requests\Order;

use App\Http\Requests\StoreRequest;

/**
 * @OA\Schema(
 *     schema="CheckoutErrorRequest",
 *     type="object",
 *     required={"source"},
 *     @OA\Property(property="source", type="string", enum={"culqi_message", "culqi_callback", "culqi_3ds"}, description="Dónde se detectó el error"),
 *     @OA\Property(property="order_id", type="integer", nullable=true, example=120),
 *     @OA\Property(property="amount", type="integer", nullable=true, description="Monto en céntimos", example=4500),
 *     @OA\Property(property="error", type="object", nullable=true, description="Error de Culqi. Solo se guardan estos campos",
 *         @OA\Property(property="type", type="string"),
 *         @OA\Property(property="code", type="string"),
 *         @OA\Property(property="decline_code", type="string"),
 *         @OA\Property(property="param", type="string"),
 *         @OA\Property(property="message", type="string"),
 *         @OA\Property(property="user_message", type="string"),
 *         @OA\Property(property="merchant_message", type="string")
 *     )
 * )
 */
class CheckoutErrorRequest extends StoreRequest
{
    // Lista cerrada: nada fuera de estos campos llega al log.
    public const ERROR_FIELDS = ['type', 'code', 'decline_code', 'param', 'message', 'user_message', 'merchant_message'];

    public function rules(): array
    {
        return [
            'source' => ['required', 'in:culqi_message,culqi_callback,culqi_3ds'],
            'order_id' => ['nullable', 'integer'],
            'amount' => ['nullable', 'integer', 'min:0'],
            'error' => ['nullable', 'array'],
        ] + array_fill_keys(
            array_map(fn ($field) => "error.$field", self::ERROR_FIELDS),
            ['nullable', 'string', 'max:1000']
        );
    }
}
