<?php

namespace App\Console\Commands;

use App\Models\OrderItem;
use App\Support\PrivateFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Mueve los archivos de arte que quedaron en el disco público (antes de usar
 * el disco privado) al disco privado configurado (local o R2). Es seguro
 * correrlo varias veces: lo que ya está en el privado se omite.
 */
class MoveArtworksToPrivate extends Command
{
    protected $signature = 'artworks:move-to-private
        {--from=public : Disco de origen}
        {--dry-run : Solo muestra lo que haría}';

    protected $description = 'Mueve los archivos de arte de las cotizaciones al disco privado';

    public function handle(): int
    {
        $from = Storage::disk($this->option('from'));
        $to = PrivateFiles::disk();
        $dryRun = (bool) $this->option('dry-run');
        $counts = ['movidos' => 0, 'ya en privado' => 0, 'no encontrados' => 0];

        OrderItem::whereNotNull('artwork_file_path')->each(function (OrderItem $item) use ($from, $to, $dryRun, &$counts) {
            $path = $item->artwork_file_path;

            if ($to->exists($path)) {
                $counts['ya en privado']++;

                return;
            }

            if (! $from->exists($path)) {
                $counts['no encontrados']++;
                $this->warn("No existe en el origen: {$path} (partida #{$item->id})");

                return;
            }

            if (! $dryRun) {
                $stream = $from->readStream($path);
                $to->writeStream($path, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                $from->delete($path);
            }

            $counts['movidos']++;
            $this->line(($dryRun ? '[simulación] ' : '')."Movido: {$path}");
        });

        $this->table(['Resultado', 'Archivos'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values());

        return self::SUCCESS;
    }
}
