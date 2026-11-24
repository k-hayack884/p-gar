<?php

namespace App\Http\Requests\Orchid;

use Illuminate\Foundation\Http\FormRequest;

class StoreObservationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'observed_at' => 'required|date_format:Y-m-d H:i:s',
            'pot_dryness' => 'required_without_all:new_growth,flowering,medium_degradation|nullable|string|max:500',
            'new_growth' => 'nullable|string|max:500',
            'flowering' => 'nullable|string|max:500',
            'medium_degradation' => 'nullable|string|max:500',
        ];
    }
}
