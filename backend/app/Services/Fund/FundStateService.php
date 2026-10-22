<?php

namespace App\Services\Fund;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\FundBalance;
use App\Models\FundContribution;
use App\Models\FundContributionAllocation;
use App\Models\FundInstrument;
use App\Models\LegacySnapshot;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * El "estado del fondo" que consume el frontend (ajustes, aportes y saldos), guardado en tablas.
 *
 * Contrato de compatibilidad: devuelve y recibe la MISMA forma que usaba el JSON viejo, con importes como
 * números (el frontend hace su matemática en float). Por dentro todo se persiste en enteros de unidad menor,
 * y el redondeo ocurre solo en este borde (Money::fromFloat / división por el factor de la moneda).
 *
 * Control optimista: cada escritura exige la revisión que el cliente leyó. Si otra pestaña guardó antes,
 * se rechaza (FundRevisionConflict) en vez de pisar datos más nuevos. Antes de cada escritura se guarda
 * una foto del estado anterior en legacy_snapshots, que reemplaza a los backups en archivo.
 *
 * Identidad: el id que ve el frontend es legacy_id (el que ya traían los aportes, o el que genera el cliente).
 */
final class FundStateService
{
    private const REV_KEY = 'fund.rev';

    public function exists(): bool
    {
        return Setting::query()->whereKey('fund.monthly_expenses_minor')->exists();
    }

    /** @return array{rev: int, updated_at: ?string, state: array<string, mixed>} */
    public function read(): array
    {
        $instruments = FundInstrument::query()->orderBy('sort_order')->get();
        $byId = $instruments->keyBy('id');

        $contributions = FundContribution::query()->with('allocations')->orderBy('contributed_on')->orderBy('id')->get()
            ->map(function (FundContribution $c) use ($byId) {
                $alloc = [];
                foreach ($c->allocations as $a) {
                    $i = $byId[$a->fund_instrument_id];
                    $alloc[$i->key] = ['ars' => $this->num($a->ars_minor, Currency::ARS), 'units' => $this->num($a->units_minor, $i->currency)];
                }

                return [
                    'id' => (int) ($c->legacy_id ?? $c->id),
                    'date' => $c->contributed_on->format('Y-m-d'),
                    'income' => $this->num($c->income_minor, Currency::ARS),
                    'amount' => $this->num($c->amount_minor, Currency::ARS),
                    'rate' => (float) $c->fx_rate,
                    'alloc' => $alloc,
                ];
            })->values()->all();

        $balances = [];
        foreach (FundBalance::query()->get() as $b) {
            $i = $byId[$b->fund_instrument_id];
            $balances[$i->key] = $this->num($b->units_minor, $i->currency);
        }

        $parking = Setting::read('fund.parking', []);
        $settings = [
            'target_ars' => $this->num((int) Setting::read('fund.target_minor', 0), Currency::ARS),
            'monthly_expenses' => $this->num((int) Setting::read('fund.monthly_expenses_minor', 0), Currency::ARS),
            'months_of_coverage' => Setting::read('fund.target_months'),
            'start_date' => Setting::read('fund.start_date'),
            'default_invest_pct' => (float) Setting::read('fund.default_invest_pct', 0.1),
            'distribution' => $instruments->mapWithKeys(fn ($i) => [$i->key => (float) $i->target_share])->all(),
            'yields' => $instruments->mapWithKeys(fn ($i) => [$i->key => (float) $i->annual_yield])->all(),
            'parking_usd' => $parking['usd'] ?? 0,
            'parking_days' => $parking['days'] ?? 30,
            'parking' => $parking['options'] ?? [],
        ];

        $revRow = Setting::query()->find(self::REV_KEY);

        return [
            'rev' => (int) ($revRow?->value ?? 0),
            'updated_at' => $revRow?->updated_at?->toIso8601String(),
            'state' => ['version' => 1, 'settings' => $settings, 'contributions' => $contributions, 'balances' => $balances],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{rev: int, updated_at: string}
     *
     * @throws FundRevisionConflict
     * @throws InvalidArgumentException
     */
    public function write(array $state, int $rev): array
    {
        return DB::transaction(function () use ($state, $rev) {
            // Fila de revisión bloqueada: dos guardados simultáneos se serializan y el segundo ve la revisión nueva.
            $row = Setting::query()->lockForUpdate()->find(self::REV_KEY);
            $current = (int) ($row?->value ?? 0);
            if ($rev !== $current) {
                throw new FundRevisionConflict("Revisión {$rev} desactualizada (actual: {$current}).");
            }

            $instruments = FundInstrument::query()->get()->keyBy('key');
            $this->assertKnownInstruments($state, $instruments);

            if ($this->exists()) {
                $this->snapshotCurrent();
            }

            $this->writeContributions($state['contributions'], $instruments);
            $this->writeBalances($state['balances'] ?? [], $instruments);
            $this->writeSettings($state['settings'] ?? [], $instruments);

            Setting::put(self::REV_KEY, $current + 1);

            return ['rev' => $current + 1, 'updated_at' => now()->toIso8601String()];
        });
    }

    /** @param  Collection<string, FundInstrument>  $instruments */
    private function assertKnownInstruments(array $state, Collection $instruments): void
    {
        $referenced = array_merge(
            array_keys($state['balances'] ?? []),
            array_keys($state['settings']['distribution'] ?? []),
            array_keys($state['settings']['yields'] ?? []),
            ...array_map(fn ($c) => array_keys($c['alloc'] ?? []), $state['contributions']),
        );
        $unknown = array_diff(array_unique($referenced), $instruments->keys()->all());
        if ($unknown !== []) {
            throw new InvalidArgumentException('Instrumentos desconocidos: ' . implode(', ', $unknown) . '.');
        }

        $ids = array_column($state['contributions'], 'id');
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException('Hay aportes con el mismo id.');
        }
    }

    private function snapshotCurrent(): void
    {
        $r = $this->read();
        $json = json_encode($r['state'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // Mismo estado => mismo hash => una sola foto (volver a un estado anterior no duplica).
        LegacySnapshot::query()->firstOrCreate(
            ['sha256' => hash('sha256', $json)],
            ['source' => 'app', 'rev' => $r['rev'], 'payload' => $json, 'imported_at' => now()],
        );
    }

    /** @param  Collection<string, FundInstrument>  $instruments */
    private function writeContributions(array $contributions, Collection $instruments): void
    {
        $keep = [];
        foreach ($contributions as $data) {
            $model = FundContribution::query()->updateOrCreate(
                ['legacy_id' => (int) $data['id']],
                [
                    'contributed_on' => $data['date'],
                    'income_minor' => Money::fromFloat($data['income'] ?? 0, Currency::ARS)->minor,
                    'amount_minor' => Money::fromFloat($data['amount'], Currency::ARS)->minor,
                    'fx_rate' => number_format((float) $data['rate'], 4, '.', ''),
                ],
            );
            $keep[] = $model->id;

            $model->allocations()->delete();
            foreach ($data['alloc'] ?? [] as $key => $a) {
                FundContributionAllocation::query()->create([
                    'fund_contribution_id' => $model->id,
                    'fund_instrument_id' => $instruments[$key]->id,
                    'ars_minor' => Money::fromFloat($a['ars'] ?? 0, Currency::ARS)->minor,
                    'units_minor' => Money::fromFloat($a['units'] ?? 0, $instruments[$key]->currency)->minor,
                ]);
            }
        }

        // Lo que ya no está en el estado del cliente se borra (el cliente es dueño de su lista de aportes).
        FundContribution::query()->whereNotIn('id', $keep)->delete();
    }

    /** @param  Collection<string, FundInstrument>  $instruments */
    private function writeBalances(array $balances, Collection $instruments): void
    {
        foreach ($balances as $key => $value) {
            FundBalance::query()->updateOrCreate(
                ['fund_instrument_id' => $instruments[$key]->id],
                ['units_minor' => Money::fromFloat($value, $instruments[$key]->currency)->minor],
            );
        }
    }

    /** @param  Collection<string, FundInstrument>  $instruments */
    private function writeSettings(array $s, Collection $instruments): void
    {
        foreach ($s['distribution'] ?? [] as $key => $share) {
            $instruments[$key]->update(['target_share' => number_format((float) $share, 4, '.', '')]);
        }
        foreach ($s['yields'] ?? [] as $key => $yield) {
            $instruments[$key]->update(['annual_yield' => number_format((float) $yield, 4, '.', '')]);
        }

        Setting::put('fund.monthly_expenses_minor', Money::fromFloat($s['monthly_expenses'] ?? 0, Currency::ARS)->minor);
        Setting::put('fund.target_minor', Money::fromFloat($s['target_ars'] ?? 0, Currency::ARS)->minor);
        Setting::put('fund.target_months', $s['months_of_coverage'] ?? 2);
        Setting::put('fund.start_date', $s['start_date'] ?? null);
        Setting::put('fund.default_invest_pct', number_format((float) ($s['default_invest_pct'] ?? 0.1), 4, '.', ''));
        Setting::put('fund.parking', [
            'usd' => $s['parking_usd'] ?? 0,
            'days' => $s['parking_days'] ?? 30,
            'options' => $s['parking'] ?? [],
        ]);
    }

    private function num(int $minor, Currency $currency): float
    {
        return round($minor / $currency->factor(), $currency->scale());
    }
}
