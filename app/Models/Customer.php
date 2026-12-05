<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasFactory;

    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'phone',
    ];

    /** El teléfono sin espacios, guiones, puntos, paréntesis ni "+" (MySQL y SQLite). */
    private const PHONE_DIGITS_SQL = "replace(replace(replace(replace(replace(replace(coalesce(phone, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''), '+', '')";

    /**
     * Búsqueda por nombre, correo o teléfono (igual que matchesCustomer en el
     * frontend):
     * - Si parece teléfono (solo dígitos, espacios, `-`, `.`, `(`, `)` o `+`),
     *   compara solo los dígitos, porque el teléfono se guarda tal como se
     *   escribió: "55 1234-56" encuentra "5512345678" y al revés.
     * - Si no, cada palabra debe estar en nombre, apellido, correo o teléfono,
     *   en cualquier orden: "lopez ana", "ana 5512".
     */
    public function scopeMatching(Builder $query, string $search): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        if (preg_match('/^[\d\s().+-]+$/', $search) && ($digits = preg_replace('/\D/', '', $search)) !== '') {
            $query->whereRaw(self::PHONE_DIGITS_SQL.' like ?', ["%{$digits}%"]);

            return;
        }

        foreach (preg_split('/\s+/', $search) as $word) {
            $like = "%{$word}%";
            $query->where(fn ($q) => $q
                ->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhereRaw(self::PHONE_DIGITS_SQL.' like ?', [$like]));
        }
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
