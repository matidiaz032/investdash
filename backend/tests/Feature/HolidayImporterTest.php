<?php

namespace Tests\Feature;

use App\Domain\Calendar\CalendarCoverage;
use App\Domain\Calendar\HolidayProvider;
use App\Domain\Calendar\WorkingDayCalendar;
use App\Models\Holiday;
use App\Models\HolidayCalendar;
use App\Services\Calendar\HolidayFormatException;
use App\Services\Calendar\HolidayImporter;
use App\Services\Income\IncomeCalculator;
use App\Services\Income\IncomeParams;
use Database\Seeders\HolidaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HolidayImporterTest extends TestCase
{
    use RefreshDatabase;

    private function importer(): HolidayImporter
    {
        return app(HolidayImporter::class);
    }

    private function file(string $name): string
    {
        return file_get_contents(database_path("data/holidays/{$name}"));
    }

    /** Archivo mínimo y válido, parametrizable para armar casos inválidos. */
    private function calendarJson(array $override = [], array $calendarOverride = []): string
    {
        $calendar = $calendarOverride + [
            'scope' => 'region', 'label' => 'Test', 'status' => 'official',
            'source' => ['title' => 'Decreto X', 'url' => 'https://example.org/x', 'published' => '2025-09-25'],
            'days' => [['date' => '2026-01-01', 'weekday' => 'jueves', 'name' => 'Año Nuevo']],
        ];

        return json_encode($override + ['year' => 2026, 'calendars' => [$calendar]]);
    }

    // --- carga de los archivos reales

    public function test_loads_the_versioned_official_files(): void
    {
        $this->seed(HolidaySeeder::class);

        $this->assertSame(4, HolidayCalendar::query()->count());   // 2026 y 2027 × región y ciudad
        $this->assertSame(12, HolidayCalendar::query()->where('year', 2026)->where('scope', 'region')->first()->holidays()->count());
        $this->assertSame(2, HolidayCalendar::query()->where('year', 2026)->where('scope', 'city')->first()->holidays()->count());
    }

    public function test_every_loaded_calendar_cites_a_source(): void
    {
        $this->seed(HolidaySeeder::class);

        foreach (HolidayCalendar::query()->get() as $c) {
            $this->assertStringStartsWith('https://', $c->source_url);
            $this->assertNotSame('', trim($c->source_title));
        }
    }

    public function test_the_boe_non_substitutable_holidays_for_2026_are_all_in_the_madrid_decree(): void
    {
        // Contraste entre dos fuentes oficiales: BOE-A-2025-21667 (fiestas "no sustituibles", marca *) y Decreto 75/2025.
        $boe = ['2026-01-01', '2026-04-03', '2026-05-01', '2026-08-15', '2026-10-12', '2026-12-08', '2026-12-25'];
        $madrid = array_column(json_decode($this->file('madrid-2026.json'), true)['calendars'][0]['days'], 'date');

        $this->assertSame([], array_values(array_diff($boe, $madrid)));
        $this->assertCount(12, $madrid);
    }

    public function test_the_2026_local_holidays_are_san_isidro_and_almudena(): void
    {
        $this->seed(HolidaySeeder::class);

        $city = HolidayCalendar::query()->where('year', 2026)->where('scope', 'city')->firstOrFail();

        $this->assertSame(['2026-05-15', '2026-11-09'], $city->holidays->map(fn ($h) => $h->date->toDateString())->all());
        $this->assertSame('official', $city->status);
    }

    public function test_2027_local_holidays_are_marked_provisional_until_the_bocm_publishes_them(): void
    {
        $this->seed(HolidaySeeder::class);

        $this->assertSame('provisional', HolidayCalendar::query()->where('year', 2027)->where('scope', 'city')->value('status'));
        $this->assertSame(CalendarCoverage::Provisional, app(HolidayProvider::class)->coverage(2027));
        $this->assertSame(CalendarCoverage::Official, app(HolidayProvider::class)->coverage(2026));
    }

    // --- idempotencia

    public function test_importing_the_same_file_twice_changes_nothing(): void
    {
        $first = $this->importer()->import($this->file('madrid-2026.json'));
        $second = $this->importer()->import($this->file('madrid-2026.json'));

        $this->assertSame(['created', 'created'], array_column($first, 'action'));
        $this->assertSame(['unchanged', 'unchanged'], array_column($second, 'action'));
        $this->assertSame(14, Holiday::query()->count());
    }

    public function test_a_changed_calendar_is_replaced_completely(): void
    {
        $this->importer()->import($this->calendarJson());
        $r = $this->importer()->import($this->calendarJson([], ['days' => [['date' => '2026-01-06', 'name' => 'Epifanía']]]));

        $this->assertSame('updated', $r[0]['action']);
        $this->assertSame(['2026-01-06'], Holiday::query()->get()->map(fn ($h) => $h->date->toDateString())->all()); // la fecha vieja no queda colgada
        $this->assertSame(1, HolidayCalendar::query()->count());
    }

    public function test_an_unofficial_calendar_can_later_be_replaced_by_the_official_one(): void
    {
        $this->importer()->import($this->file('madrid-2027.json'));
        $this->assertSame(CalendarCoverage::Provisional, app(HolidayProvider::class)->coverage(2027));

        $official = json_decode($this->file('madrid-2027.json'), true);
        $official['calendars'][1]['status'] = 'official';
        $official['calendars'][1]['source']['published'] = '2026-12-10';
        $this->importer()->import(json_encode($official));

        $this->assertSame(CalendarCoverage::Official, app(HolidayProvider::class)->coverage(2027));
    }

    // --- validaciones

    #[DataProvider('invalidFiles')]
    public function test_invalid_files_are_rejected_and_import_nothing(array $override, array $calendarOverride, string $fragment): void
    {
        try {
            $this->importer()->import($this->calendarJson($override, $calendarOverride));
            $this->fail('Tenía que rechazar el archivo.');
        } catch (HolidayFormatException $e) {
            $this->assertStringContainsString($fragment, $e->getMessage());
        }

        $this->assertSame(0, HolidayCalendar::query()->count());
    }

    public static function invalidFiles(): array
    {
        return [
            'sin fuente' => [[], ['source' => ['title' => '', 'url' => 'https://x.org']], 'source.title'],
            'fuente no https' => [[], ['source' => ['title' => 'T', 'url' => 'http://x.org', 'published' => '2025-01-01']], 'https'],
            'oficial sin fecha de publicación' => [[], ['source' => ['title' => 'T', 'url' => 'https://x.org']], 'source.published'],
            'capa desconocida' => [[], ['scope' => 'country'], 'scope'],
            'estado desconocido' => [[], ['status' => 'maybe'], 'status'],
            'sin días' => [[], ['days' => []], 'days'],
            'fecha imposible' => [[], ['days' => [['date' => '2026-02-30', 'name' => 'X']]], 'fecha inválida'],
            'año equivocado' => [[], ['days' => [['date' => '2027-01-01', 'name' => 'X']]], 'no pertenece al año'],
            'fecha repetida' => [[], ['days' => [['date' => '2026-01-01', 'name' => 'A'], ['date' => '2026-01-01', 'name' => 'B']]], 'repetida'],
            'día de la semana que no coincide' => [[], ['days' => [['date' => '2026-11-09', 'weekday' => 'martes', 'name' => 'Almudena']]], 'mal transcripta'],
            'día de la semana desconocido' => [[], ['days' => [['date' => '2026-11-09', 'weekday' => 'luns', 'name' => 'X']]], 'desconocido'],
            'sin nombre' => [[], ['days' => [['date' => '2026-01-01', 'name' => '']]], 'nombre'],
        ];
    }

    public function test_malformed_json_and_bad_year_are_rejected(): void
    {
        foreach (['no es json', '{"year": 2026}', '{"year": "2026", "calendars": [{}]}'] as $bad) {
            try {
                $this->importer()->import($bad);
                $this->fail("Tenía que rechazar: {$bad}");
            } catch (HolidayFormatException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_same_layer_twice_in_one_file_is_rejected(): void
    {
        $data = json_decode($this->calendarJson(), true);
        $data['calendars'][] = $data['calendars'][0];

        $this->expectException(HolidayFormatException::class);
        $this->importer()->import(json_encode($data));
    }

    public function test_a_bad_calendar_rolls_back_the_good_one_in_the_same_file(): void
    {
        $data = json_decode($this->calendarJson(), true);
        $data['calendars'][] = ['scope' => 'city', 'label' => 'x', 'status' => 'official', 'source' => ['title' => 'T', 'url' => 'https://x.org', 'published' => '2025-01-01'], 'days' => [['date' => '2026-13-45', 'name' => 'X']]];

        try {
            $this->importer()->import(json_encode($data));
        } catch (HolidayFormatException) {
        }

        $this->assertSame(0, HolidayCalendar::query()->count());
    }

    // --- cobertura

    public function test_coverage_requires_both_layers(): void
    {
        $this->importer()->import($this->calendarJson());   // solo la capa "region" de 2026

        $this->assertSame(CalendarCoverage::Missing, app(HolidayProvider::class)->coverage(2026));
        $this->assertSame(CalendarCoverage::Missing, app(HolidayProvider::class)->coverage(2031));
    }

    public function test_the_same_date_in_two_layers_counts_once(): void
    {
        $data = json_decode($this->calendarJson(), true);
        $data['calendars'][] = ['scope' => 'city', 'label' => 'c', 'status' => 'official', 'source' => ['title' => 'T', 'url' => 'https://x.org', 'published' => '2025-01-01'], 'days' => [['date' => '2026-01-01', 'name' => 'Año Nuevo (local)']]];
        $this->importer()->import(json_encode($data));

        $cal = app(WorkingDayCalendar::class);

        $this->assertSame(21, $cal->workingDaysInMonth('2026-01')); // enero 2026: 22 días de semana, menos el 1 (que figura en las dos capas pero resta una sola vez)
        $this->assertNotContains('2026-01-01', $cal->workingDays('2026-01'));
    }

    // --- regresión con los calendarios oficiales cargados

    public function test_real_calendars_reproduce_the_real_september_invoice(): void
    {
        $this->seed(HolidaySeeder::class);
        $calc = app(IncomeCalculator::class);

        $sep = $calc->forWorkMonth('2026-09', app(IncomeParams::class));

        $this->assertSame(22, $sep->workingDays);
        $this->assertSame('1080.00', $sep->gross->toDecimalString());   // factura real de septiembre de 2026: USD 1.080
    }

    public function test_real_calendars_give_the_expected_working_days_per_month(): void
    {
        $this->seed(HolidaySeeder::class);
        $cal = app(WorkingDayCalendar::class);

        $expected = [
            '2026-08' => 21, '2026-09' => 22, '2026-10' => 21, '2026-11' => 19, '2026-12' => 20,
            '2027-01' => 19, '2027-02' => 20, '2027-03' => 20, '2027-04' => 22, '2027-05' => 21,
            '2027-06' => 22, '2027-07' => 22, '2027-08' => 21, '2027-09' => 22, '2027-10' => 20,
        ];
        foreach ($expected as $month => $days) {
            $this->assertSame($days, $cal->workingDaysInMonth($month), "Días hábiles de {$month}");
        }
    }

    public function test_real_conservative_scenario_is_november_2026(): void
    {
        $this->seed(HolidaySeeder::class);

        $s = app(IncomeCalculator::class)->conservative('2026-10', 12, app(IncomeParams::class));

        $this->assertSame('2026-11', $s->minimum->workMonth);          // 19 días: lunes 2 (traslado) y lunes 9 (Almudena)
        $this->assertSame('960.00', $s->minimum->gross->toDecimalString());
        $this->assertTrue($s->hasProvisional);                          // el horizonte entra en 2027, con fiestas locales provisionales
        $this->assertSame([], $s->skippedMonths);
    }

    public function test_beyond_the_loaded_years_nothing_is_estimated(): void
    {
        $this->seed(HolidaySeeder::class);

        $s = app(IncomeCalculator::class)->conservative('2027-11', 4, app(IncomeParams::class));

        $this->assertSame(['2028-01', '2028-02'], $s->skippedMonths);
        $this->assertCount(2, $s->estimates);
    }
}
