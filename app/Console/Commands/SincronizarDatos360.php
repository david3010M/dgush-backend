<?php

namespace App\Console\Commands;

use App\Services\Api360Service;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SincronizarDatos360 extends Command
{
    protected $signature = 'sincronizar:datos360 {uuid?}';
    protected $description = 'Sincroniza los datos 360 de la plataforma.';

    public function handle(Api360Service $api360Service): int
    {
        $uuid = $this->argument('uuid') ?? env('APP_UUID');
        if (!is_string($uuid) || trim($uuid) === '') {
            $this->error('Falta configurar APP_UUID para sincronizar con 360Sys.');

            return self::FAILURE;
        }

        $this->info('Sincronización 360 iniciada.');

        try {
            $api360Service->sincronizarDatos360($uuid);
        } catch (Throwable $e) {
            Log::error('Error en la sincronización 360', ['exception' => $e]);
            $this->error('Error en la sincronización 360. Revisa el registro de Laravel.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
