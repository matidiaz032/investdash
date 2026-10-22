<?php

namespace App\Services\Classification;

use App\Domain\Classification\ExpenseKind;
use App\Domain\Ledger\TransactionFingerprint;

/**
 * Sugiere el nivel de un gasto (comprometido, esencial, ocasional, gustos o excluido). SOLO sugiere: nunca escribe una regla.
 *
 * Orden de las señales (la primera que aplica gana):
 *  1. Nombre que sugiere "excluido" (inversión...).
 *  2. Nombre que sugiere "gustos" y luego "ocasional": se evalúan ANTES que el resto porque, por ejemplo, "Asado"
 *     dentro de Comida es un gusto aunque la categoría sea esencial.
 *  3. Nombre que sugiere "comprometido" (luz, internet, monotributo...) y luego "esencial" (supermercado, farmacia...).
 *  4. Estadística: se repite casi todos los meses y casi con el mismo monto => comprometido (el monto es previsible).
 *  5. Sin evidencia => null.
 *
 * Los nombres se buscan en la categoría Y en el concepto, normalizados (sin tildes ni mayúsculas).
 */
final class KindSuggester
{
    /**
     * @param  array<string, list<string>>  $hints  nivel (valor del enum) => palabras que lo sugieren
     */
    public function __construct(
        private readonly array $hints,
        private readonly float $minPresence = 0.8,       // fracción de meses en que debe aparecer
        private readonly float $maxVariation = 0.35,     // coeficiente de variación máximo
        private readonly int $minWindowMonths = 3,       // con menos historia no se opina por estadística
    ) {
    }

    /** Sugerencia a nivel categoría: solo se puede opinar por el nombre. */
    public function forCategoryName(string $categoryName): Suggestion
    {
        return $this->byName($categoryName) ?? new Suggestion(null, 'sin evidencia: el nombre no es concluyente');
    }

    public function forConcept(ConceptStat $s): Suggestion
    {
        if (($byName = $this->byName($s->categoryName . ' ' . $s->conceptKey)) !== null) {
            return $byName;
        }

        if ($s->windowMonths >= $this->minWindowMonths) {
            $presence = $s->monthsPresent / $s->windowMonths;
            $cv = $s->variation();
            if ($presence >= $this->minPresence && $cv <= $this->maxVariation) {
                return new Suggestion(
                    ExpenseKind::Committed,
                    sprintf('se repite en %d de %d meses con poca variación (%d%%)', $s->monthsPresent, $s->windowMonths, round($cv * 100)),
                );
            }
        }

        return new Suggestion(null, sprintf('sin evidencia: aparece en %d de %d meses', $s->monthsPresent, $s->windowMonths));
    }

    private function byName(string $text): ?Suggestion
    {
        $haystack = TransactionFingerprint::normalize($text);

        foreach ([ExpenseKind::Excluded, ExpenseKind::Discretionary, ExpenseKind::Occasional, ExpenseKind::Committed, ExpenseKind::Essential] as $kind) {
            foreach ($this->hints[$kind->value] ?? [] as $hint) {
                $needle = TransactionFingerprint::normalize($hint);
                if ($needle !== '' && str_contains($haystack, $needle)) {
                    return new Suggestion($kind, "el nombre ('{$hint}') sugiere: " . mb_strtolower($kind->label()));
                }
            }
        }

        return null;
    }
}
