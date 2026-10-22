<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateIncomeCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Aceptan número o texto ("1080" o "1080.00"), con hasta 2 decimales; null borra el dato. */
    public function rules(): array
    {
        $money = ['sometimes', 'nullable', 'regex:/^\d+(\.\d{1,2})?$/'];

        return ['invoiced_gross' => $money, 'paypal_fee' => $money];
    }
}
