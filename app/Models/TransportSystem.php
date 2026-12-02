<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransportSystem extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'icon',
    ];

    public $timestamps = false;

    public function stations(): HasMany
    {
        return $this->hasMany(Station::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(TransportLine::class);
    }
}
