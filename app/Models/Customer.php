<?php

namespace App\Models;

use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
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

    /** Dígitos que se guardan del teléfono. */
    public const PHONE_DIGITS = 10;

    /**
     * Teléfono como se guarda: solo dígitos y solo los últimos 10, así que la
     * lada internacional se descarta ("+52 55 1234-5678" → "5512345678"). Si
     * tiene menos de 10 dígitos los deja todos (la validación lo rechaza).
     */
    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        return substr(preg_replace('/\D/', '', $phone), -self::PHONE_DIGITS);
    }

    /** Se normaliza al asignarlo, venga de donde venga (API, seeders, tinker). */
    protected function phone(): Attribute
    {
        return Attribute::set(fn (?string $value) => self::normalizePhone($value));
    }

    /** El teléfono sin espacios, guiones, puntos, paréntesis ni "+" (MySQL y SQLite). */
    private const PHONE_DIGITS_SQL = "replace(replace(replace(replace(replace(replace(coalesce(phone, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''), '+', '')";

    /**
     * Búsqueda por nombre, correo o teléfono (igual que matchesCustomer en el
     * frontend):
     * - Si parece teléfono (solo dígitos, espacios, `-`, `.`, `(`, `)` o `+`),
     *   compara solo los dígitos (los teléfonos viejos pudieron guardarse con
     *   espacios o guiones, antes de normalizarlos): "55 1234-56" encuentra "5512345678" y al revés.
     * - Si no, cada palabra debe estar en nombre, apellido, correo o teléfono,
     *   en cualquier orden: "lopez ana", "ana 5512". Sin distinguir mayúsculas ni
     *   tildes (App\Support\Search): "jose" encuentra "José".
     */
    public function scopeMatching(Builder $query, string $search): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        if (self::looksLikePhone($search)) {
            $digits = preg_replace('/\D/', '', $search);
            $query->whereRaw(self::PHONE_DIGITS_SQL.' like ?', ["%{$digits}%"]);

            return;
        }

        foreach (Search::words($search) as $word) {
            $query->matchingWord($word);
        }
    }

    /** Solo dígitos, espacios, `-`, `.`, `(`, `)` o `+`, con al menos un dígito. */
    public static function looksLikePhone(string $search): bool
    {
        return (bool) preg_match('/^[\d\s().+-]+$/', $search) && preg_match('/\d/', $search);
    }

    /** Una palabra en nombre, apellido, correo o teléfono (con o sin separadores). */
    public function scopeMatchingWord(Builder $query, string $word): void
    {
        Search::whereAnyContains($query, ['first_name', 'last_name', 'email', 'phone', self::PHONE_DIGITS_SQL], $word);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
