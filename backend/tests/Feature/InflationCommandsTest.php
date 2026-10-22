<?php

namespace Tests\Feature;

use App\Models\InflationOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedger;
use Tests\TestCase;

class InflationCommandsTest extends TestCase
{
    use BuildsLedger;
    use RefreshDatabase;

    private function seedFood(): void
    {
        $rows = [];
        foreach ([100000, 100000, 100000, 110000, 110000, 110000] as $i => $minor) {
            $rows[] = [sprintf('2026-%02d-10', 4 + $i), 'x', $minor, 'Prex', 'Comida'];
        }
        $this->ledger($rows);
    }

    public function test_set_show_and_clear(): void
    {
        $this->seedFood();

        $this->artisan('inflation:set', ['category' => 'Comida', 'annual' => '30', '--note' => 'prueba'])->expectsOutputToContain('30% anual')->assertSuccessful();
        $this->assertSame('prueba', InflationOverride::query()->value('note'));

        $this->artisan('inflation:show', ['--as-of' => '2026-10'])->expectsOutputToContain('override')->assertSuccessful();

        $this->artisan('inflation:set', ['category' => 'Comida', 'annual' => 'clear'])->expectsOutputToContain('vuelve la tendencia')->assertSuccessful();
        $this->assertSame(0, InflationOverride::query()->count());
    }

    public function test_set_rejects_bad_input(): void
    {
        $this->seedFood();

        $this->artisan('inflation:set', ['category' => 'Nada', 'annual' => '30'])->assertFailed();
        $this->artisan('inflation:set', ['category' => 'Comida', 'annual' => 'mucho'])->assertFailed();
        $this->artisan('inflation:set', ['category' => 'Comida', 'annual' => '5000'])->expectsOutputToContain('entre')->assertFailed();
        $this->artisan('inflation:set', ['category' => 'Comida', 'annual' => '10', '--currency' => 'EUR'])->assertFailed();
        $this->assertSame(0, InflationOverride::query()->count());
    }

    public function test_project_prints_horizons_and_rejects_a_bad_one(): void
    {
        $this->seedFood();

        $this->artisan('inflation:project', ['--as-of' => '2026-10', '--months' => 12])->expectsOutputToContain('A 6 meses')->expectsOutputToContain('A 12 meses')->assertSuccessful();
        $this->artisan('inflation:project', ['--months' => 99])->assertFailed();
    }
}
