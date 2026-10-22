<?php

namespace App\Http\Requests;

use App\Domain\Classification\ConceptKey;
use App\Domain\Classification\ExpenseKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertKindRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')],
            'kind' => ['required', Rule::enum(ExpenseKind::class)],
            // Opcional: sin concepto la regla vale para toda la categoría.
            'concept' => ['nullable', 'string', 'max:' . ConceptKey::MAX_LENGTH],
            // Opcional: solo para gastos fijos cuyo monto depende de la estación (luz, gas).
            'seasonal' => ['nullable', 'boolean'],
        ];
    }
}
