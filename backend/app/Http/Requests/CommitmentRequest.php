<?php

namespace App\Http\Requests;

use App\Domain\Commitments\CommitmentKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validación "campo por campo" de altas (POST: todo obligatorio) y modificaciones (PUT: solo lo que se manda).
 * La coherencia ENTRE campos (cuota 13 de 12, etc.) la valida el dominio, no esto.
 */
class CommitmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';
        $ignore = $this->route('commitment')?->id;

        return [
            'name' => [$req, 'string', 'max:120'],
            'kind' => [$req, Rule::enum(CommitmentKind::class)],
            'currency' => [$req, Rule::in(['ARS', 'USD'])],
            'installment_amount' => [$req, 'regex:/^\d+(\.\d{1,2})?$/'],
            'total_installments' => [$req, 'integer', 'between:1,360'],
            'installment_number' => [$req, 'integer', 'min:1'],
            'anchor_month' => [$req, 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'account_id' => ['sometimes', 'nullable', 'integer', Rule::exists('accounts', 'id')],
            'cancelled_from' => ['sometimes', 'nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'external_ref' => ['sometimes', 'nullable', 'string', 'max:120', Rule::unique('commitments', 'external_ref')->ignore($ignore)],
        ];
    }
}
