<?php

namespace App\Services\Classification;

/** Qué tanto se repite un concepto de gasto y cuánto varía. Insumo del sugeridor. */
final readonly class ConceptStat
{
    /**
     * @param  list<int>  $monthlyTotals  total (unidad menor) de cada mes en que apareció
     */
    public function __construct(
        public int $categoryId,
        public string $categoryName,
        public string $conceptKey,
        public string $sampleDescription,
        public string $currency,
        public int $occurrences,
        public int $monthsPresent,
        public int $windowMonths,        // meses de calendario que abarcan los datos
        public array $monthlyTotals,
        public int $totalMinor,
    ) {
    }

    public function averageMonthlyMinor(): int
    {
        return $this->monthlyTotals === [] ? 0 : (int) round(array_sum($this->monthlyTotals) / count($this->monthlyTotals));
    }

    /** Coeficiente de variación de los totales mensuales (desvío / media). 0 = idéntico todos los meses. */
    public function variation(): float
    {
        $n = count($this->monthlyTotals);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($this->monthlyTotals) / $n;
        if ($mean == 0) {
            return 0.0;
        }
        $variance = array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $this->monthlyTotals)) / $n;

        return sqrt($variance) / $mean;
    }
}
