<?php

namespace App\Http\Requests\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IdentifyPlantRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'category' => ['required', 'string', Rule::in(OrchidPlant::CATEGORIES)],
        ] + $this->nameRules();
    }

    /** @return array<string, string> */
    protected function nameRules(): array
    {
        return [
            'variety' => 'nullable|string|max:100',
            'scientific_name' => 'nullable|string|max:255',
            'hybrid_name' => 'nullable|string|max:255',
            'cultivation_group' => 'nullable|string|max:255',
            'aliases' => 'nullable|array|list|max:25',
            'aliases.*' => 'required|string|max:255',
        ];
    }
}
