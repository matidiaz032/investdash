<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Services\Classification\ConceptStatsQuery;
use App\Services\Classification\KindResolver;
use App\Services\Classification\KindSuggester;
use Illuminate\Console\Command;

class ClassificationSuggest extends Command
{
    protected $signature = 'classification:suggest {--scope=concept : category | concept} {--limit=40}';

    protected $description = 'Lista los gastos sin clasificar con una sugerencia de nivel. No guarda nada.';

    public function handle(ConceptStatsQuery $stats, KindResolver $resolver, KindSuggester $suggester): int
    {
        $scope = (string) $this->option('scope');
        $rows = [];

        if ($scope === 'category') {
            $categories = Category::query()
                ->withCount(['transactions as expense_count' => fn ($q) => $q->where('kind', 'expense')])
                ->orderByDesc('expense_count')->get();
            foreach ($categories as $c) {
                if ($c->expense_count === 0 || $resolver->categoryDefault($c->id) !== null) {
                    continue;
                }
                $s = $suggester->forCategoryName($c->name);
                $rows[] = [$c->name, $c->expense_count . ' mov.', $s->kind?->value ?? '—', $s->reason];
            }
            $headers = ['Categoría', 'Movimientos', 'Sugerido', 'Motivo'];
        } else {
            $all = $stats->all();
            usort($all, fn ($a, $b) => $b->totalMinor <=> $a->totalMinor);
            foreach ($all as $st) {
                if ($resolver->resolve($st->categoryId, $st->conceptKey) !== null) {
                    continue;
                }
                $s = $suggester->forConcept($st);
                $rows[] = [
                    $st->categoryName . ' › ' . $st->sampleDescription,
                    "{$st->monthsPresent}/{$st->windowMonths} meses · cv " . round($st->variation() * 100) . '%',
                    $s->kind?->value ?? '—',
                    $s->reason,
                ];
            }
            $headers = ['Categoría › concepto', 'Evidencia', 'Sugerido', 'Motivo'];
        }

        $this->table($headers, array_slice($rows, 0, (int) $this->option('limit')));
        $this->comment(count($rows) . ' sin clasificar. Marcá con: php artisan classification:mark "<categoría>" committed|essential|occasional|discretionary|excluded [--concept="<concepto>"]');

        return self::SUCCESS;
    }
}
