<?php

/*
| Datos del negocio que aparecen en los PDF de las cotizaciones.
| Los datos bancarios se llenan en .env; los que queden vacíos no se muestran.
| El diseño del pie está en resources/views/pdf/partials/bank-details.blade.php.
*/

return [
    'name' => env('BUSINESS_NAME', 'Neón Gonz'),
    'phone' => env('BUSINESS_PHONE'),
    'email' => env('BUSINESS_EMAIL'),
    // Color de acento del PDF (hex; dompdf no entiende oklch)
    'brand_color' => env('BUSINESS_BRAND_COLOR', '#FF0000'),

    'bank' => [
        'bank_name' => env('BANK_NAME'),
        'account_holder' => env('BANK_ACCOUNT_HOLDER'),
        'clabe' => env('BANK_CLABE'),
        'account_number' => env('BANK_ACCOUNT_NUMBER'),
        'card_number' => env('BANK_CARD_NUMBER'),
    ],
];
