<?php

namespace App\Console\Commands;

use App\Services\Mobility\StationSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:sync-stations')]
#[Description('Descarga sistemas, líneas y estaciones de transporte desde la API de movilidad de CDMX')]
class SyncStations extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(StationSyncService $service)
    {
        $service->sync();

        $this->info('Stations synchronized.');

        return self::SUCCESS;
    }
}
