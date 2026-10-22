<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Forma del estado del fondo. Los instrumentos desconocidos los rechaza el servicio (necesita la base). */
class FundStateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'rev' => ['required', 'integer', 'min:0'],
            'state' => ['required', 'array'],
            'state.contributions' => ['present', 'array'],
            'state.contributions.*.id' => ['required', 'integer', 'min:1'],
            'state.contributions.*.date' => ['required', 'date_format:Y-m-d'],
            'state.contributions.*.income' => ['nullable', 'numeric', 'min:0'],
            'state.contributions.*.amount' => ['required', 'numeric', 'min:0'],
            'state.contributions.*.rate' => ['required', 'numeric', 'gt:0'],
            'state.contributions.*.alloc' => ['nullable', 'array'],
            'state.contributions.*.alloc.*.ars' => ['nullable', 'numeric'],
            'state.contributions.*.alloc.*.units' => ['nullable', 'numeric'],
            'state.balances' => ['present', 'array'],
            'state.balances.*' => ['numeric'],
            'state.settings' => ['required', 'array'],
            'state.settings.monthly_expenses' => ['nullable', 'numeric', 'min:0'],
            'state.settings.target_ars' => ['nullable', 'numeric', 'min:0'],
            'state.settings.months_of_coverage' => ['nullable', 'numeric', 'min:0'],
            'state.settings.start_date' => ['nullable', 'date_format:Y-m-d'],
            'state.settings.default_invest_pct' => ['nullable', 'numeric', 'between:0,1'],
            'state.settings.distribution' => ['nullable', 'array'],
            'state.settings.distribution.*' => ['numeric', 'between:0,1'],
            'state.settings.yields' => ['nullable', 'array'],
            'state.settings.yields.*' => ['numeric', 'min:0'],
            'state.settings.parking_usd' => ['nullable', 'numeric', 'min:0'],
            'state.settings.parking_days' => ['nullable', 'numeric', 'min:0'],
            'state.settings.parking' => ['nullable', 'array'],
        ];
    }
}
