<?php

namespace App\Http\Requests;

use App\Domain\Classification\WalletRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // un solo usuario; el acceso lo limita RestrictToLocalhost
    }

    public function rules(): array
    {
        return [
            // `present` + nullable: hay que mandar la clave explícitamente (null = quitar el rol).
            'role' => ['present', 'nullable', Rule::enum(WalletRole::class)],
        ];
    }
}
