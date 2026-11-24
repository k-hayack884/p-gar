<?php

namespace App\Http\Requests\Orchid;

use Illuminate\Foundation\Http\FormRequest;

class SearchPlantsRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['q' => 'required|string|max:255'];
    }
}
