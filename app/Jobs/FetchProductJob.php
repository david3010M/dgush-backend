<?php

namespace App\Jobs;

use App\Services\Api360Service;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\Batchable; // 🔹 Importar Batchable
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class FetchProductJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, Batchable; // 🔹 Agregar Batchable

    protected $api360Service;
    protected $uuid;

    public function __construct($uuid)
    {
        $this->uuid = $uuid;
        $this->api360Service = app(Api360Service::class);
    }

    public function handle()
    {
        $result = $this->api360Service->fetch_product($this->uuid);
        if (!$result['status']) {
            throw new RuntimeException($result['message']);
        }
    }
}
