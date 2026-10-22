<?php

namespace Tests\Unit;

use App\Domain\Classification\ConceptKey;
use App\Domain\Classification\ExpenseKind;
use App\Services\Classification\ConceptStat;
use App\Services\Classification\KindResolver;
use App\Services\Classification\KindSuggester;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ClassificationUnitTest extends TestCase
{
    private function suggester(): KindSuggester
    {
        return new KindSuggester([
            'committed' => ['luz', 'internet', 'monotributo'],
            'essential' => ['supermercado', 'comida'],
            'occasional' => ['material'],
            'discretionary' => ['extra food', 'asado', 'helado'],
            'excluded' => ['inversion'],
        ]);
    }

    private function stat(string $category = 'Casa', string $concept = 'garrafa', array $monthly = [23000, 23000, 24000], int $window = 3): ConceptStat
    {
        return new ConceptStat(1, $category, $concept, $concept, 'ARS', count($monthly), count($monthly), $window, $monthly, (int) array_sum($monthly));
    }

    // --- ConceptKey

    public function test_concept_key_ignores_case_accents_and_spacing(): void
    {
        $this->assertSame('verduleria 147', ConceptKey::from('  Verdulería   147 '));
        $this->assertSame(ConceptKey::from('Luz'), ConceptKey::from('luz '));
    }

    public function test_concept_key_is_capped_to_the_column_size(): void
    {
        $this->assertSame(ConceptKey::MAX_LENGTH, mb_strlen(ConceptKey::from(str_repeat('a', 500))));
    }

    // --- KindResolver

    public function test_concept_rule_beats_category_rule_which_beats_nothing(): void
    {
        $r = new KindResolver([10 => ['' => ExpenseKind::Essential, 'internet' => ExpenseKind::Committed]]);

        $this->assertSame(ExpenseKind::Committed, $r->resolve(10, 'internet'));      // concepto
        $this->assertSame(ExpenseKind::Essential, $r->resolve(10, 'otra cosa'));  // default de la categoría
        $this->assertNull($r->resolve(99, 'internet'));                          // categoría sin reglas
        $this->assertNull($r->resolve(null, 'internet'));                        // sin categoría
    }

    public function test_a_concept_rule_alone_does_not_classify_the_rest_of_the_category(): void
    {
        $r = new KindResolver([10 => ['internet' => ExpenseKind::Committed]]);

        $this->assertNull($r->resolve(10, 'luz'));
        $this->assertNull($r->categoryDefault(10));
    }

    // --- ConceptStat

    public function test_variation_is_zero_when_every_month_is_equal_and_grows_with_dispersion(): void
    {
        $this->assertSame(0.0, $this->stat(monthly: [100, 100, 100])->variation());
        $this->assertGreaterThan(0.5, $this->stat(monthly: [28254, 118920, 31645, 60000])->variation());
        $this->assertSame(0.0, $this->stat(monthly: [500])->variation()); // un solo mes: no hay dispersión que medir
    }

    // --- KindSuggester

    #[DataProvider('byName')]
    public function test_name_hints(string $category, string $concept, ?ExpenseKind $expected): void
    {
        $s = $this->suggester()->forConcept($this->stat($category, $concept, [1, 100000, 5], 7));

        $this->assertSame($expected, $s->kind);
    }

    public static function byName(): array
    {
        return [
            'luz es comprometido por nombre aunque el monto varíe' => ['Services', 'luz', ExpenseKind::Committed],
            'supermercado es esencial aunque el concepto se repita' => ['Supermercado', 'nelson', ExpenseKind::Essential],
            'inversión se excluye' => ['Inversión', 'fci money market', ExpenseKind::Excluded],
            'materiales son ocasionales' => ['Casa', 'materiales', ExpenseKind::Occasional],
            'extra food es un gusto' => ['Extra food', 'hamburguesa', ExpenseKind::Discretionary],
            'sin pista y sin regularidad' => ['Otro', 'varios', null],
        ];
    }

    public function test_essential_name_loses_against_a_committed_name(): void
    {
        // "Comida" (esencial) + "internet" en el concepto: manda el comprometido (más específico que la categoría).
        $this->assertSame(ExpenseKind::Committed, $this->suggester()->forConcept($this->stat('Comida', 'internet'))->kind);
    }

    public function test_a_treat_inside_an_essential_category_is_suggested_as_discretionary(): void
    {
        // El asado dentro de Comida es un gusto aunque la categoría sea esencial.
        $this->assertSame(ExpenseKind::Discretionary, $this->suggester()->forConcept($this->stat('Comida', 'asado'))->kind);
        $this->assertSame(ExpenseKind::Essential, $this->suggester()->forConcept($this->stat('Comida', 'pan'))->kind);
    }

    public function test_stable_and_recurrent_concept_is_suggested_committed_by_statistics(): void
    {
        $s = $this->suggester()->forConcept($this->stat(monthly: [23000, 23500, 23000, 24000, 23000, 23800, 23200], window: 7));

        $this->assertSame(ExpenseKind::Committed, $s->kind);
        $this->assertStringContainsString('7 de 7 meses', $s->reason);
    }

    public function test_recurrent_but_erratic_concept_gets_no_suggestion(): void
    {
        $s = $this->suggester()->forConcept($this->stat(monthly: [1000, 90000, 3000, 70000, 500, 60000, 2000], window: 7));

        $this->assertNull($s->kind);
    }

    public function test_rare_concept_gets_no_suggestion(): void
    {
        $s = $this->suggester()->forConcept($this->stat(monthly: [23000, 23000], window: 7));

        $this->assertNull($s->kind);
        $this->assertStringContainsString('2 de 7', $s->reason);
    }

    public function test_with_too_little_history_statistics_are_not_used(): void
    {
        $this->assertNull($this->suggester()->forConcept($this->stat(monthly: [100, 100], window: 2))->kind);
    }

    public function test_category_suggestion_only_uses_the_name(): void
    {
        $this->assertSame(ExpenseKind::Essential, $this->suggester()->forCategoryName('Supermercado')->kind);
        $this->assertNull($this->suggester()->forCategoryName('Casa')->kind);
    }
}
