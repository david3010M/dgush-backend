<?php

namespace App\Http\Resources;

use App\Models\CulquiLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * @OA\Schema(
 *     schema="CulquiLogResource",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="created_at", type="string", example="2026-12-30 08:03:10"),
 *     @OA\Property(property="action", type="string", example="culqi_create_charge"),
 *     @OA\Property(property="action_label", type="string", example="Cobro"),
 *     @OA\Property(property="status", type="string", enum={"ok", "error", "requires_3ds"}),
 *     @OA\Property(property="message", type="string", nullable=true),
 *     @OA\Property(property="code", type="string", nullable=true),
 *     @OA\Property(property="decline_code", type="string", nullable=true),
 *     @OA\Property(property="order_id", type="integer", nullable=true),
 *     @OA\Property(property="email", type="string", nullable=true),
 *     @OA\Property(property="amount", type="number", nullable=true, description="Monto en soles"),
 *     @OA\Property(property="request", type="object"),
 *     @OA\Property(property="response", type="object")
 * )
 */
class CulquiLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sent = $this->decode($this->resource->request);
        $received = $this->decode($this->resource->response);
        $object = $received['object'] ?? null;
        $detail = $this->detail($object);
        $amount = $sent['amount'] ?? null;

        return [
            'id' => $this->id,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'action' => $this->action,
            'action_label' => CulquiLog::ACTIONS[$this->action] ?? $this->action,
            'status' => $this->status($received),
            // Con el objeto en texto, el mensaje guardado es genérico y el motivo real está en el detalle.
            'message' => (is_string($object) ? $this->text($detail, ['user_message', 'merchant_message', 'message']) : null)
                ?? $this->text($received, ['message', 'user_message', 'merchant_message', 'error']),
            'code' => $this->text($detail + $received, ['code']),
            'decline_code' => $this->text($detail + $received, ['decline_code']),
            // En api360_order_get_save, order_id es el id del pedido en 360, no el de la tienda.
            'order_id' => $this->action === 'api360_order_get_save' ? null : ($sent['order_id'] ?? null),
            'email' => $sent['email_address'] ?? $sent['email'] ?? null,
            'amount' => is_numeric($amount) ? $amount / 100 : null,
            'request' => Arr::except($sent, ['token', 'authentication_3DS']),
            'response' => $received,
        ];
    }

    private function detail($object): array
    {
        if (!is_string($object)) {
            return is_array($object) ? $object : [];
        }

        $value = json_decode($object, true);

        return is_array($value) ? $value : ['message' => $object];
    }

    private function decode($json): array
    {
        $value = is_string($json) ? json_decode($json, true) : $json;

        return is_array($value) ? $value : array_filter(['message' => $value], fn ($text) => $text !== null);
    }

    private function status(array $received): string
    {
        if ($received['requires_3ds'] ?? false) {
            return 'requires_3ds';
        }

        $failed = in_array($this->action, CulquiLog::ERROR_ACTIONS, true)
            || ($received['success'] ?? null) === false
            || ($received['status'] ?? null) === false;

        return $failed ? 'error' : 'ok';
    }

    private function text(array $source, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (is_scalar($source[$key] ?? null) && $source[$key] !== '') {
                return (string) $source[$key];
            }
        }

        return null;
    }
}
