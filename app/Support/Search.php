<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Búsquedas de texto sin distinguir mayúsculas ni tildes ("Jose" encuentra
 * "José", "PEÑA" encuentra "pena"), iguales en SQLite, MySQL y PostgreSQL:
 * la columna se normaliza en SQL con replace() + lower() y la palabra en PHP
 * con fold(). El frontend usa la misma regla (`matches` en `lib/format.js`).
 */
final class Search
{
    /** Letras con tilde (y ñ) → sin ella, en mayúscula y minúscula (lower() de SQLite solo cambia ASCII). */
    private const ACCENTS = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        'À' => 'a', 'È' => 'e', 'Ì' => 'i', 'Ò' => 'o', 'Ù' => 'u',
    ];

    /** "José PEÑA" → "jose pena". */
    public static function fold(string $value): string
    {
        return mb_strtolower(strtr($value, self::ACCENTS));
    }

    /** Palabras de la búsqueda ya normalizadas, sin vacías. */
    public static function words(string $search): array
    {
        return array_values(array_filter(preg_split('/\s+/', self::fold(trim($search)))));
    }

    /** Expresión SQL de la columna normalizada (`$column` es un nombre fijo, nunca entrada del usuario). */
    public static function foldedSql(string $column): string
    {
        $sql = "coalesce({$column}, '')";
        foreach (self::ACCENTS as $from => $to) {
            $sql = "replace({$sql}, '{$from}', '{$to}')";
        }

        return "lower({$sql})";
    }

    /** Agrega `(col1 contiene palabra o col2 contiene palabra …)`. */
    public static function whereAnyContains(Builder $query, array $columns, string $word): void
    {
        $like = '%'.self::fold($word).'%';
        $query->where(function ($q) use ($columns, $like) {
            foreach ($columns as $column) {
                $q->orWhereRaw(self::foldedSql($column).' like ?', [$like]);
            }
        });
    }
}
