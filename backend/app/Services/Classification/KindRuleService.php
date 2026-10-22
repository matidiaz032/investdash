<?php

namespace App\Services\Classification;

use App\Domain\Classification\ConceptKey;
use App\Domain\Classification\ExpenseKind;
use App\Models\Category;
use App\Models\KindRule;
use InvalidArgumentException;

/**
 * Altas y bajas de reglas de clasificación. Idempotente: marcar dos veces lo mismo deja una sola regla.
 */
final class KindRuleService
{
    /** @param  string|null  $concept  null = default de toda la categoría */
    public function set(Category $category, ExpenseKind $kind, ?string $concept = null): KindRule
    {
        return KindRule::query()->updateOrCreate(
            ['category_id' => $category->id, 'concept_key' => $this->key($concept)],
            ['kind' => $kind],
        );
    }

    /**
     * Marca (o desmarca) una regla COMPROMETIDA como estacional: su monto depende de la época del año (luz, gas).
     * Tiene que existir la regla y ser comprometida: "estacional" ajusta cómo se estima un fijo, no clasifica por sí solo.
     */
    public function setSeasonal(Category $category, ?string $concept, bool $seasonal): KindRule
    {
        $rule = KindRule::query()->where('category_id', $category->id)->where('concept_key', $this->key($concept))->first();
        if ($rule === null) {
            throw new InvalidArgumentException('Primero marcá el concepto como comprometido; después podés marcarlo como estacional.');
        }
        if ($seasonal && $rule->kind !== ExpenseKind::Committed) {
            throw new InvalidArgumentException('Solo un gasto comprometido puede ser estacional.');
        }
        $rule->update(['seasonal' => $seasonal]);

        return $rule;
    }

    public function clear(Category $category, ?string $concept = null): bool
    {
        return KindRule::query()
            ->where('category_id', $category->id)
            ->where('concept_key', $this->key($concept))
            ->delete() > 0;
    }

    private function key(?string $concept): string
    {
        if ($concept === null) {
            return '';
        }
        $key = ConceptKey::from($concept);
        if ($key === '') {
            throw new InvalidArgumentException('El concepto no puede estar vacío (para marcar toda la categoría, omitilo).');
        }

        return $key;
    }
}
