<?php

namespace App\Services\Savings;

use App\Domain\Savings\SavingsCalculator;
use App\Domain\Savings\SavingsEntryType;
use App\Domain\Savings\SavingsSummary;
use App\Models\SavingsEntry;
use App\Services\Fund\FundProgressService;
use App\Services\Fx\FxRateService;
use App\Services\Fx\FxUnavailableException;
use InvalidArgumentException;

/**
 * Balde de ahorro de mayor riesgo. NO sabe de instrumentos ni recomienda nada: registra lo que aportás,
 * lo que retirás y cuánto vale hoy (tasación que cargás vos).
 *
 * Regla blanda: aportar mientras el fondo de emergencia no llegó a la meta NO se bloquea (es tu plata),
 * pero se devuelve una advertencia. Lo que sí se rechaza es lo incoherente: retirar más de lo que hay.
 */
final class SavingsService
{
    public function __construct(
        private readonly SavingsCalculator $calculator,
        private readonly FundProgressService $fund,
        private readonly FxRateService $fx,
    ) {
    }

    public function summary(): SavingsSummary
    {
        return $this->calculator->summarize($this->ordered());
    }

    /** @return list<SavingsEntry> del más nuevo al más viejo */
    public function entries(): array
    {
        return SavingsEntry::query()->orderByDesc('occurred_on')->orderByDesc('id')->get()->all();
    }

    /**
     * @return array{entry: SavingsEntry, warnings: list<string>}
     *
     * @throws InvalidArgumentException
     */
    public function add(SavingsEntryType $type, string $date, int $amountMinor, ?string $note = null, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            throw new InvalidArgumentException("Fecha inválida '{$date}' (se espera AAAA-MM-DD).");
        }
        if ($date > $today) {
            throw new InvalidArgumentException('La fecha no puede ser futura.');
        }
        if ($type === SavingsEntryType::Valuation ? $amountMinor < 0 : $amountMinor <= 0) {
            throw new InvalidArgumentException($type === SavingsEntryType::Valuation ? 'La tasación no puede ser negativa.' : 'El monto debe ser mayor a cero.');
        }

        $warnings = [];
        if ($type === SavingsEntryType::Withdrawal) {
            $s = $this->summary();
            $available = $s->currentValue ?? $s->netContributed();
            if ($amountMinor > $available) {
                throw new InvalidArgumentException('No se puede retirar más de lo que hay en el balde.');
            }
        }
        if ($type === SavingsEntryType::Contribution) {
            $warnings = $this->fundWarnings();
        }

        $entry = SavingsEntry::query()->create([
            'entry_type' => $type, 'occurred_on' => $date, 'amount_minor' => $amountMinor, 'note' => $note,
        ]);

        return ['entry' => $entry, 'warnings' => $warnings];
    }

    public function remove(SavingsEntry $entry): void
    {
        $entry->delete();
    }

    /** @return list<array{type: SavingsEntryType, date: string, amount: int}> */
    private function ordered(): array
    {
        return SavingsEntry::query()->orderBy('occurred_on')->orderBy('id')->get()
            ->map(fn (SavingsEntry $e) => ['type' => $e->entry_type, 'date' => $e->occurred_on->format('Y-m-d'), 'amount' => (int) $e->amount_minor])
            ->all();
    }

    /** @return list<string> */
    private function fundWarnings(): array
    {
        try {
            if (! $this->fund->isComplete($this->fx->current())) {
                return ['El fondo de emergencia todavía no llegó a la meta: este ahorro es plata que podrías necesitar antes.'];
            }
        } catch (FxUnavailableException) {
            return ['No se pudo verificar si el fondo de emergencia llegó a la meta (falta la cotización).'];
        }

        return [];
    }
}
