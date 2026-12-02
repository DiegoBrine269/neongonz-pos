<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransportLine extends Model
{
    use HasFactory;

    protected $fillable = [
        'line_number',
        'color',
        'transport_system_id',
    ];

    public $timestamps = false;

    public function transportSystem(): BelongsTo
    {
        return $this->belongsTo(TransportSystem::class);
    }
}
