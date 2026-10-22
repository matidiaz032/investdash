<?php

namespace Tests\Unit;

use App\Domain\Ledger\NormalizedTransaction;
use App\Domain\Ledger\TransactionFingerprint;
use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use PHPUnit\Framework\TestCase;

class TransactionFingerprintTest extends TestCase
{
    private function tx(
        string $desc = 'Pan',
        string $account = 'Prex',
        string $date = '2026-10-02',
        int $minor = 150000,
        TransactionKind $kind = TransactionKind::Expense,
        Currency $cur = Currency::ARS,
        ?string $category = 'Comida',
        ?string $note = null,
    ): NormalizedTransaction {
        return new NormalizedTransaction($date, $kind, new Money($minor, $cur), $account, $category, $desc, $note);
    }

    public function test_same_transaction_gives_same_fingerprint(): void
    {
        $this->assertSame(
            TransactionFingerprint::compute($this->tx(), 1),
            TransactionFingerprint::compute($this->tx(), 1),
        );
    }

    public function test_accents_case_and_spacing_do_not_change_identity(): void
    {
        $a = $this->tx(desc: 'Verdulería  147 ');
        $b = $this->tx(desc: 'verduleria 147');

        $this->assertSame(TransactionFingerprint::compute($a, 1), TransactionFingerprint::compute($b, 1));
    }

    public function test_category_and_note_are_not_part_of_the_identity(): void
    {
        // El usuario puede recategorizar o anotar después sin que sea otra transacción.
        $a = $this->tx(category: 'Comida', note: null);
        $b = $this->tx(category: 'Extra food', note: 'editada en Notion');

        $this->assertSame(TransactionFingerprint::compute($a, 1), TransactionFingerprint::compute($b, 1));
    }

    public function test_each_identifying_field_changes_the_fingerprint(): void
    {
        $base = TransactionFingerprint::compute($this->tx(), 1);

        foreach ([
            'descripción' => $this->tx(desc: 'Pan lactal'),
            'cuenta' => $this->tx(account: 'Brubank'),
            'fecha' => $this->tx(date: '2026-10-03'),
            'monto' => $this->tx(minor: 150001),
            'tipo' => $this->tx(kind: TransactionKind::Income),
            'moneda' => $this->tx(cur: Currency::USD),
        ] as $campo => $variant) {
            $this->assertNotSame($base, TransactionFingerprint::compute($variant, 1), "Cambiar {$campo} debería cambiar el fingerprint");
        }
    }

    public function test_ordinal_separates_legitimate_twins(): void
    {
        $this->assertNotSame(
            TransactionFingerprint::compute($this->tx(), 1),
            TransactionFingerprint::compute($this->tx(), 2),
        );
    }
}
