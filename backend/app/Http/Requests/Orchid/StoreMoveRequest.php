<?php

namespace App\Http\Requests\Orchid;

use Illuminate\Foundation\Http\FormRequest;

class StoreMoveRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'zone_id' => 'required|integer|min:1',
            'moved_at' => 'required|date_format:Y-m-d H:i:s',
        ];
    }
}
