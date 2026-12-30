<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexCulquiLogRequest;
use App\Http\Requests\Order\CheckoutErrorRequest;
use App\Http\Resources\CulquiLogResource;
use App\Models\CulquiLog;
use App\Services\AuditLogService;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class CulquiLogController extends Controller
{
    /**
     * @OA\Get(
     *     path="/dgush-backend/public/api/culqi-logs",
     *     tags={"Culqi Logs"},
     *     summary="Logs de pagos con Culqi. Solo administradores",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="from", in="query", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="to", in="query", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="action", in="query", @OA\Schema(type="string", enum={"checkout_error", "culqi_create_charge", "api360_order_post", "api360_order_get_save", "exception_caught", "order_calculation_service_exception"})),
     *     @OA\Parameter(name="only_errors", in="query", @OA\Schema(type="string", enum={"true", "false"})),
     *     @OA\Parameter(name="search", in="query", description="Correo, DNI, pedido o mensaje", @OA\Schema(type="string")),
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer", maximum=100)),
     *     @OA\Response(response=200, description="Logs", @OA\JsonContent(@OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/CulquiLogResource")))),
     *     @OA\Response(response=401, description="Unauthenticated"),
     *     @OA\Response(response=403, description="Access Denied")
     * )
     */
    public function index(IndexCulquiLogRequest $request)
    {
        $logs = CulquiLog::query()
            ->when($request->query('from'), fn ($query, $from) => $query->where('created_at', '>=', "$from 00:00:00"))
            ->when($request->query('to'), fn ($query, $to) => $query->where('created_at', '<=', "$to 23:59:59"))
            ->when($request->query('action'), fn ($query, $action) => $query->where('action', $action))
            ->when($request->query('only_errors') === 'true', fn ($query) => $query->onlyErrors())
            ->when($request->query('search'), fn ($query, $text) => $query->search($text))
            ->orderByDesc('id')
            ->paginate((int) $request->query('per_page', 25));

        return CulquiLogResource::collection($logs);
    }

    /**
     * @OA\Post(
     *     path="/dgush-backend/public/api/checkout/error",
     *     tags={"Culqi Logs"},
     *     summary="Registra un error ocurrido en la ventana de Culqi, antes de llegar a /pay",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/CheckoutErrorRequest")),
     *     @OA\Response(response=204, description="Registrado"),
     *     @OA\Response(response=401, description="Unauthenticated"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function store(CheckoutErrorRequest $request)
    {
        $user = $request->user();
        // Por si un mensaje trajera un número de tarjeta: nunca se guarda.
        $error = array_map(
            fn ($text) => is_string($text) ? preg_replace('/\d(?:[ -]?\d){12,18}/', '[oculto]', $text) : $text,
            Arr::only($request->input('error') ?? [], CheckoutErrorRequest::ERROR_FIELDS)
        );

        AuditLogService::log('checkout_error', $request->safe()->only(['source', 'order_id', 'amount']) + [
            'user_id' => $user->id,
            'email' => $user->email,
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
        ], ['success' => false] + $error);

        return response()->noContent();
    }
}
