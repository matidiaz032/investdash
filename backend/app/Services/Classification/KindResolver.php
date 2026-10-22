<?php

namespace App\Services\Classification;

use App\Domain\Classification\ExpenseKind;
use App\Models\KindRule;

/**
 * Dado un gasto (su categoría y su concepto), devuelve cómo cuenta: ExpenseKind o null
 * ("sin clasificar").
 *
 * Precedencia: regla del CONCEPTO > regla de la CATEGORÍA > null. Por eso se puede marcar
 * "Services" como variable y aun así dejar "Internet" como fijo.
 *
 * Recibe las reglas ya cargadas (array) en vez de consultar por cada gasto: un reporte
 * resuelve cientos de filas y no queremos una consulta por fila. Es, además, trivial de testear.
 */
final class KindResolver
{
    /** @param  array<int, array<string, ExpenseKind>>  $rules  category_id => [concept_key => kind] ('' = default) */
    public function __construct(private readonly array $rules)
    {
    }

    public static function fromDatabase(): self
    {
        $rules = [];
        foreach (KindRule::query()->get() as $r) {
            $rules[$r->category_id][$r->concept_key] = $r->kind;
        }

        return new self($rules);
    }

    /** Regla de toda la categoría, si existe (ignora las de concepto). */
    public function categoryDefault(int $categoryId): ?ExpenseKind
    {
        return $this->rules[$categoryId][''] ?? null;
    }

    public function resolve(?int $categoryId, string $conceptKey): ?ExpenseKind
    {
        if ($categoryId === null) {
            return null;
        }

        return $this->rules[$categoryId][$conceptKey] ?? $this->rules[$categoryId][''] ?? null;
    }
}
