<?php

namespace Database\Seeders;

use App\Models\FundInstrument;
use Illuminate\Database\Seeder;

/**
 * Catálogo de instrumentos (espejo de INSTRUMENTS en src/utils/constants.js).
 * Idempotente: se identifica por `key`, así que correrlo dos veces no duplica.
 * Los rendimientos y la distribución objetivo reales los pisa el importador
 * legacy con lo que haya en el JSON; acá van solo valores de arranque.
 */
class FundInstrumentSeeder extends Seeder
{
    public const CATALOG = [
        ['key' => 'money_market_pesos', 'name' => 'Money Market Pesos', 'short_name' => 'MM Pesos', 'platform' => 'Balanz',
            'currency' => 'ARS', 'liquidity' => 'T+0', 'annual_yield' => 0.3000, 'target_share' => 0.4000,
            'min_units_minor' => null, 'color' => '#185FA5'],
        ['key' => 'dolar_corto_plazo', 'name' => 'Dólar Corto Plazo', 'short_name' => 'Dólar CP', 'platform' => 'Balanz',
            'currency' => 'USD', 'liquidity' => '24hs', 'annual_yield' => 0.0650, 'target_share' => 0.4000,
            'min_units_minor' => 10000, 'color' => '#0F6E56'],
        ['key' => 'usdt_bingx', 'name' => 'USDT Simple Earn', 'short_name' => 'USDT', 'platform' => 'BingX',
            'currency' => 'USDT', 'liquidity' => 'inmediata', 'annual_yield' => 0.0800, 'target_share' => 0.2000,
            'min_units_minor' => null, 'color' => '#E24B4A'],
        ['key' => 'dolar_brubank', 'name' => 'SBS Renta Dólar Argentina', 'short_name' => 'Brubank USD', 'platform' => 'Brubank',
            'currency' => 'USD', 'liquidity' => 'T+2', 'annual_yield' => 0.0663, 'target_share' => 0.0000,
            'min_units_minor' => null, 'color' => '#B7791F'],
    ];

    public function run(): void
    {
        foreach (self::CATALOG as $i => $row) {
            FundInstrument::query()->updateOrCreate(
                ['key' => $row['key']],
                $row + ['sort_order' => $i],
            );
        }
    }
}
