<?php

namespace App\Http\Requests\Orchid;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreZoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string|list<string|Closure>> */
    public function rules(): array
    {
        return [
            'site_id' => 'required|integer|min:1',
            'name' => 'required|string|max:100',
            'exposure' => 'nullable|string|in:indoor,outdoor_shade,outdoor_part_sun',
            'rain_exposure' => 'nullable|string|in:exposed,sheltered',
            'shade_percentage' => [
                'bail',
                'nullable',
                'integer',
                'between:0,90',
                'multiple_of:5',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_float($value)) {
                        $fail('validation.integer')->translate();
                    }
                },
            ],
            'wind_exposure' => 'nullable|string|in:strong,weak,fan',
        ];
    }
}
