<?php

namespace App\Services\Fund\Legacy;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\FundBalance;
use App\Models\FundContribution;
use App\Models\FundContributionAllocation;
use App\Models\FundInstrument;
use App\Models\LegacySnapshot;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Migra el estado del frontend viejo (saldos, aportes, configuración) a la base.
 *
 * Garantías:
 *  - Atómico: todo en una transacción; si cualquier verificación falla, no queda nada a medias.
 *  - Idempotente: el mismo archivo (mismo sha256) no se vuelve a importar; un archivo distinto
 *    actualiza por `legacy_id` en vez de duplicar.
 *  - Fiel: copia saldos y aportes tal cual. NO corrige la conciliación entre saldos y ledger,
 *    solo la informa (esa decisión es del usuario).
 *  - Auditable: guarda el JSON crudo en legacy_snapshots.
 */
final class LegacyFundImporter
{
    public function __construct(
        /** Meta del fondo en meses de gastos. Viene de config para no hardcodearla en el servicio. */
        private readonly int $targetMonths,
    ) {
    }

    public function import(LegacyStore $store): LegacyImportReport
    {
        if (LegacySnapshot::query()->where('sha256', $store->sha256)->exists()) {
            return $this->report($store, skipped: true, orphans: []);
        }

        return DB::transaction(function () use ($store) {
            /** @var Collection<string, FundInstrument> $instruments */
            $instruments = FundInstrument::query()->get()->keyBy('key');
            $state = $store->state;

            $this->assertKnownInstruments($state, $instruments);

            $legacyIds = $this->importContributions($state['contributions'], $instruments);
            $this->importBalances($state['balances'], $instruments);
            $this->importInstrumentSettings($state['settings'], $instruments);
            $this->importSettings($state['settings']);
            $this->verify($state, $instruments);

            LegacySnapshot::query()->create([
                'source' => 'investdash.json',
                'rev' => $store->rev,
                'sha256' => $store->sha256,
                'payload' => $store->raw,
                'imported_at' => now(),
            ]);

            $orphans = FundContribution::query()
                ->whereNotNull('legacy_id')
                ->whereNotIn('legacy_id', $legacyIds)
                ->pluck('legacy_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            return $this->report($store, skipped: false, orphans: $orphans);
        });
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  Collection<string, FundInstrument>  $instruments
     */
    private function assertKnownInstruments(array $state, Collection $instruments): void
    {
        $referenced = array_merge(
            array_keys($state['balances']),
            array_keys($state['settings']['distribution'] ?? []),
            array_keys($state['settings']['yields'] ?? []),
            ...array_map(fn ($c) => array_keys($c['alloc'] ?? []), $state['contributions']),
        );
        $unknown = array_diff(array_unique($referenced), $instruments->keys()->all());
        if ($unknown !== []) {
            throw new LegacyImportException(
                'Instrumentos desconocidos en el JSON: ' . implode(', ', $unknown) . '. ¿Corriste FundInstrumentSeeder?'
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $contributions
     * @param  Collection<string, FundInstrument>  $instruments
     * @return list<int> legacy_id importados
     */
    private function importContributions(array $contributions, Collection $instruments): array
    {
        $ids = [];
        foreach ($contributions as $c) {
            if (! isset($c['id'])) {
                throw new LegacyImportException('Aporte sin id en el JSON (' . ($c['date'] ?? '?') . ').');
            }
            $ids[] = $legacyId = (int) $c['id'];

            $contribution = FundContribution::query()->updateOrCreate(
                ['legacy_id' => $legacyId],
                [
                    'contributed_on' => $c['date'],
                    'income_minor' => Money::fromFloat($c['income'] ?? 0, Currency::ARS)->minor,
                    'amount_minor' => Money::fromFloat($c['amount'], Currency::ARS)->minor,
                    'fx_rate' => number_format((float) $c['rate'], 4, '.', ''),
                ],
            );

            // Se reemplazan las allocations: el reparto es parte del aporte, no una entidad con vida propia.
            $contribution->allocations()->delete();
            foreach ($c['alloc'] ?? [] as $key => $a) {
                $instrument = $instruments[$key];
                FundContributionAllocation::query()->create([
                    'fund_contribution_id' => $contribution->id,
                    'fund_instrument_id' => $instrument->id,
                    'ars_minor' => Money::fromFloat($a['ars'] ?? 0, Currency::ARS)->minor,
                    'units_minor' => Money::fromFloat($a['units'] ?? 0, $instrument->currency)->minor,
                ]);
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, int|float>  $balances
     * @param  Collection<string, FundInstrument>  $instruments
     */
    private function importBalances(array $balances, Collection $instruments): void
    {
        foreach ($instruments as $key => $instrument) {
            if (array_key_exists($key, $balances)) {
                FundBalance::query()->updateOrCreate(
                    ['fund_instrument_id' => $instrument->id],
                    ['units_minor' => Money::fromFloat($balances[$key], $instrument->currency)->minor],
                );
            } else {
                // Instrumento nuevo que el JSON viejo no conocía: arranca en cero, sin pisar nada existente.
                FundBalance::query()->firstOrCreate(['fund_instrument_id' => $instrument->id], ['units_minor' => 0]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  Collection<string, FundInstrument>  $instruments
     */
    private function importInstrumentSettings(array $settings, Collection $instruments): void
    {
        foreach ($settings['distribution'] ?? [] as $key => $share) {
            $instruments[$key]->update(['target_share' => number_format((float) $share, 4, '.', '')]);
        }
        foreach ($settings['yields'] ?? [] as $key => $yield) {
            $instruments[$key]->update(['annual_yield' => number_format((float) $yield, 4, '.', '')]);
        }
    }

    /** @param  array<string, mixed>  $s */
    private function importSettings(array $s): void
    {
        $monthly = Money::fromFloat($s['monthly_expenses'] ?? 0, Currency::ARS);
        // La meta se recalcula con la política vigente (config), no se copia el target_ars viejo
        // (que era 3 meses). El valor original queda en legacy_snapshots.
        $target = new Money($monthly->minor * $this->targetMonths, Currency::ARS);

        Setting::put('fund.monthly_expenses_minor', $monthly->minor);
        Setting::put('fund.target_months', $this->targetMonths);
        Setting::put('fund.target_minor', $target->minor);
        Setting::put('fund.start_date', $s['start_date'] ?? null);
        Setting::put('fund.default_invest_pct', number_format((float) ($s['default_invest_pct'] ?? 0.1), 4, '.', ''));
        Setting::put('fund.parking', [
            'usd' => $s['parking_usd'] ?? 0,
            'days' => $s['parking_days'] ?? 30,
            'options' => $s['parking'] ?? [],
        ]);
    }

    /**
     * Compara lo guardado contra lo que decía el JSON. Si algo no cierra, aborta y revierte.
     *
     * @param  array<string, mixed>  $state
     * @param  Collection<string, FundInstrument>  $instruments
     */
    private function verify(array $state, Collection $instruments): void
    {
        foreach ($state['balances'] as $key => $value) {
            $expected = Money::fromFloat($value, $instruments[$key]->currency)->minor;
            $actual = (int) FundBalance::query()->where('fund_instrument_id', $instruments[$key]->id)->value('units_minor');
            if ($actual !== $expected) {
                throw new LegacyImportException("Saldo de {$key} no coincide: JSON {$expected} vs base {$actual}.");
            }
        }

        $expectedCount = count($state['contributions']);
        $actualCount = FundContribution::query()->whereIn('legacy_id', array_column($state['contributions'], 'id'))->count();
        if ($expectedCount !== $actualCount) {
            throw new LegacyImportException("Cantidad de aportes no coincide: JSON {$expectedCount} vs base {$actualCount}.");
        }

        $expectedTotal = array_sum(array_map(
            fn ($c) => Money::fromFloat($c['amount'], Currency::ARS)->minor,
            $state['contributions'],
        ));
        $actualTotal = (int) FundContribution::query()
            ->whereIn('legacy_id', array_column($state['contributions'], 'id'))
            ->sum('amount_minor');
        if ($expectedTotal !== $actualTotal) {
            throw new LegacyImportException("Total aportado no coincide: JSON {$expectedTotal} vs base {$actualTotal}.");
        }

        foreach ($instruments as $key => $instrument) {
            $expected = 0;
            foreach ($state['contributions'] as $c) {
                $expected += Money::fromFloat($c['alloc'][$key]['units'] ?? 0, $instrument->currency)->minor;
            }
            $actual = (int) FundContributionAllocation::query()
                ->where('fund_instrument_id', $instrument->id)
                ->whereIn('fund_contribution_id', FundContribution::query()
                    ->whereIn('legacy_id', array_column($state['contributions'], 'id'))->select('id'))
                ->sum('units_minor');
            if ($actual !== $expected) {
                throw new LegacyImportException("Ledger de {$key} no coincide: JSON {$expected} vs base {$actual}.");
            }
        }
    }

    /** @param  list<int>  $orphans */
    private function report(LegacyStore $store, bool $skipped, array $orphans): LegacyImportReport
    {
        $ledger = FundContributionAllocation::query()
            ->selectRaw('fund_instrument_id, SUM(units_minor) as total')
            ->groupBy('fund_instrument_id')
            ->pluck('total', 'fund_instrument_id');
        $balances = FundBalance::query()->pluck('units_minor', 'fund_instrument_id');

        $reconciliation = [];
        foreach (FundInstrument::query()->orderBy('sort_order')->get() as $instrument) {
            $l = $instrument->money((int) ($ledger[$instrument->id] ?? 0));
            $b = $instrument->money((int) ($balances[$instrument->id] ?? 0));
            $reconciliation[$instrument->key] = ['ledger' => $l, 'balance' => $b, 'delta' => $b->minus($l)];
        }

        return new LegacyImportReport(
            skipped: $skipped,
            rev: $store->rev,
            contributions: FundContribution::query()->count(),
            reconciliation: $reconciliation,
            orphanLegacyIds: $orphans,
        );
    }
}
