<?php

namespace App\Http\Requests\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use Illuminate\Validation\Rule;

class StorePlantRequest extends IdentifyPlantRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->isJson()) {
            $input = json_decode($this->getContent(), true);
        } else {
            parse_str($this->getContent(), $input);
        }

        if (is_array($input) && array_key_exists('purchase_label', $input)) {
            $this->merge(['purchase_label' => $input['purchase_label']]);
        }
    }

    public function rules(): array
    {
        return [
            'zone_id' => 'required|integer|min:1',
            'name' => 'required|string|max:100',
            'purchase_label' => 'nullable|string|max:255',
            'category' => ['nullable', 'string', Rule::in(OrchidPlant::CATEGORIES)],
            'pot_type' => ['nullable', 'string', Rule::in(OrchidPlant::POTS)],
            'pot_size' => 'nullable|string|max:100',
            'growing_medium' => ['nullable', 'string', Rule::in(OrchidPlant::MEDIA)],
            'mixed_media' => 'nullable|array|list|max:4',
            'mixed_media.*' => ['required', 'string', 'distinct', Rule::in(array_diff(OrchidPlant::MEDIA, ['none']))],
        ] + $this->nameRules();
    }
}
