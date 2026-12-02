<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PDF de una cotización (App\Services\InvoiceGenerator), guardado en el disco
 * privado. Se descarga con GET /orders/{id}/invoice; la ruta no se expone.
 */
class Invoice extends Model
{
    use HasFactory;

    public const DIR = 'invoices';

    protected $fillable = [
        'order_id',
        'file_path',
    ];

    protected $hidden = ['file_path'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Nombre con el que se descarga: el mismo con el que se guardó (COT_12_JUAN_PEREZ.pdf). */
    public function downloadName(): string
    {
        return basename($this->file_path);
    }
}
