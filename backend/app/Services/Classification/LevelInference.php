<?php

namespace App\Services\Classification;

use App\Domain\Classification\ConceptKey;
use App\Domain\Classification\ExpenseKind;
use App\Models\Category;
use App\Models\KindRule;

/**
 * Primera asignación de los 5 niveles a las categorías y conceptos que ya existen, inferida del uso real
 * (qué se compra, cada cuánto y si el monto es exacto). Es un PUNTO DE PARTIDA: el usuario la revisa y ajusta.
 *
 * Criterio:
 *  - Comprometido: llega con monto exacto (servicios, cuotas, monotributo, gimnasio, seguro).
 *  - Esencial: todos los meses y hace falta para vivir (supermercado, comida, salud, transporte, celular).
 *  - Ocasional: de a ratos (la casa, materiales, educación, imprevistos).
 *  - Gustos: capricho aunque sea mensual (Extra food, entretenimiento, ropa, regalos, viajes; helado o asado dentro de Comida).
 *  - La regla de un concepto le gana a la de su categoría, por eso "Asado" puede ser gusto dentro de una categoría esencial.
 */
final class LevelInference
{
    /** @var array<string, string> categoría => nivel por defecto */
    private const CATEGORIES = [
        'Services' => 'committed', 'Trabajo' => 'committed', 'Deporte' => 'committed', 'Cards' => 'committed',
        'Inversión' => 'excluded',
        'Comida' => 'essential', 'Supermercado' => 'essential', 'Salud' => 'essential', 'Transporte' => 'essential',
        'Comunicaciones' => 'essential', 'Iglesia' => 'essential', 'Barber' => 'essential', 'Pets' => 'essential',
        'Casa' => 'occasional', 'Moto' => 'occasional', 'Extra purchases' => 'occasional', 'Educación' => 'occasional',
        'Otro' => 'occasional', 'Other' => 'occasional', 'Préstamos' => 'occasional',
        'Entretenimiento' => 'discretionary', 'Extra food' => 'discretionary', 'Ropa' => 'discretionary',
        'Regalos' => 'discretionary', 'Gifts' => 'discretionary', 'Viaje' => 'discretionary',
    ];

    /** @var list<array{0: string, 1: string, 2: string}> [categoría, concepto, nivel] */
    private const CONCEPTS = [
        ['Comida', 'Helado', 'discretionary'], ['Comida', 'Asado', 'discretionary'], ['Comida', 'Chipitas', 'discretionary'],
        ['Moto', 'Nafta', 'essential'], ['Moto', 'Seguro', 'committed'],
        ['Casa', 'Garrafa', 'essential'], ['Casa', 'Gas', 'essential'],
        ['Préstamos', 'Mamá', 'essential'],
        ['Comunicaciones', 'Pack de Internet', 'committed'],
        ['Services', 'Luz', 'committed'], ['Services', 'Internet', 'committed'],
        ['Trabajo', 'Monotributo', 'committed'], ['Deporte', 'Gimnasio', 'committed'], ['Deporte', 'Gym', 'committed'],
    ];

    /**
     * @return list<array{category: string, concept: ?string, level: string, current: ?string}>  lo que cambiaría
     */
    public function plan(): array
    {
        $categories = Category::query()->get()->keyBy('name');
        $rules = KindRule::query()->get()->keyBy(fn ($r) => $r->category_id . '|' . $r->concept_key);
        $rows = [];

        foreach (self::CATEGORIES as $name => $level) {
            if ($c = $categories[$name] ?? null) {
                $rows[] = ['category' => $name, 'concept' => null, 'level' => $level, 'current' => $rules->get($c->id . '|')?->kind->value];
            }
        }
        foreach (self::CONCEPTS as [$name, $concept, $level]) {
            if ($c = $categories[$name] ?? null) {
                $rows[] = ['category' => $name, 'concept' => $concept, 'level' => $level, 'current' => $rules->get($c->id . '|' . ConceptKey::from($concept))?->kind->value];
            }
        }

        return $rows;
    }

    /** Aplica el plan con KindRuleService (idempotente). Conserva la marca "estacional" de la regla que ya la tenía. */
    public function apply(KindRuleService $rules): int
    {
        $n = 0;
        foreach ($this->plan() as $r) {
            if ($r['current'] === $r['level']) {
                continue;
            }
            $rules->set(Category::query()->where('name', $r['category'])->firstOrFail(), ExpenseKind::from($r['level']), $r['concept']);
            $n++;
        }

        return $n;
    }
}
