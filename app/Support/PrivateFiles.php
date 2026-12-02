<?php

namespace App\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Archivos subidos por usuarios (fotos de productos, archivos de arte).
 *
 * Viven en un disco privado: "local" en desarrollo (storage/app/private) y
 * "r2" en producción (bucket privado de Cloudflare). Nunca se exponen sus
 * rutas; el frontend recibe URLs firmadas que caducan.
 */
class PrivateFiles
{
    public static function diskName(): string
    {
        return config('filesystems.private_disk');
    }

    public static function disk(): FilesystemAdapter
    {
        return Storage::disk(self::diskName());
    }

    /** URL firmada que caduca a los `private_url_ttl` minutos, o null si no hay archivo. */
    public static function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return self::disk()->temporaryUrl(
            $path,
            now()->addMinutes(config('filesystems.private_url_ttl'))
        );
    }
}
