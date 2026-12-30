<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CulquiLog extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'action',
        'request',
        'response',
        'ip_address',
        'created_at',
    ];

    protected $hidden = [
        'updated_at',
        'deleted_at',
    ];
    
    // Acciones que registra AuditLogService, con el nombre que ve el administrador.
    const ACTIONS = [
        'checkout_error' => 'Ventana de Culqi',
        'culqi_create_charge' => 'Cobro',
        'api360_order_post' => 'Registro en 360',
        'api360_order_get_save' => 'Guardado del pedido',
        'exception_caught' => 'Error del sistema',
        'order_calculation_service_exception' => 'Error de cálculo',
    ];

    // Acciones que solo se registran cuando algo falló.
    const ERROR_ACTIONS = ['checkout_error', 'exception_caught', 'order_calculation_service_exception'];

    const filters = [
        'action'     => 'like',
        'request'    => 'like',
        'response'   => 'like',
        'ip_address' => 'like',
        'created_at' => 'between',
    ];

    /**
     * Campos de ordenación disponibles.
     */
    const sorts = [
        'id' => 'desc',
    ];

    public function scopeOnlyErrors(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query->whereIn('action', self::ERROR_ACTIONS)
                ->orWhere(function (Builder $query) {
                    // Compara como texto: MySQL y MariaDB tratan distinto los booleanos de JSON.
                    $query->where(function (Builder $query) {
                        $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(response, '$.success')) = 'false'")
                            ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(response, '$.status')) = 'false'");
                    })->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(response, '$.requires_3ds')), 'false') <> 'true'");
                });
        });
    }

    public function scopeSearch(Builder $query, string $text): void
    {
        $like = '%' . addcslashes(mb_strtolower($text), '%_\\') . '%';

        $query->where(function (Builder $query) use ($like) {
            $query->whereRaw('LOWER(CAST(request AS CHAR)) LIKE ?', [$like])
                ->orWhereRaw('LOWER(CAST(response AS CHAR)) LIKE ?', [$like]);
        });
    }
}
