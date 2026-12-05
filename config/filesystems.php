<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Archivos privados (fotos de productos y archivos de arte)
    |--------------------------------------------------------------------------
    |
    | Disco donde se guardan los archivos que suben los usuarios. En desarrollo,
    | "local" (storage/app/private, servido con URLs firmadas); en producción,
    | "r2" (bucket privado de Cloudflare). Las URLs que se entregan al frontend
    | caducan a los `private_url_ttl` minutos. Ver App\Support\PrivateFiles.
    |
    */

    'private_disk' => env('PRIVATE_FILES_DISK', 'local'),

    'private_url_ttl' => (int) env('PRIVATE_FILES_URL_TTL', 60),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Cloudflare R2 (compatible con S3). Bucket privado: los archivos se
        // sirven con URLs prefirmadas temporales (Storage::temporaryUrl()).
        'r2' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_BUCKET'),
            // https://<ACCOUNT_ID>.r2.cloudflarestorage.com
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => true,
            // Guzzle manda "Expect: 100-Continue" en cuerpos de 1 MB o más y espera
            // la respuesta antes de enviar el archivo; con R2 la subida se quedaba
            // colgada. Los timeouts hacen que un fallo termine en error, no en espera.
            'http' => [
                'expect' => false,
                'connect_timeout' => 10,
                'timeout' => 60,
            ],
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
