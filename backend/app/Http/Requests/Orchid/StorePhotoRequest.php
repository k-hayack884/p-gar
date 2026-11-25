<?php

namespace App\Http\Requests\Orchid;

use App\Support\JapanTime;
use Illuminate\Foundation\Http\FormRequest;

class StorePhotoRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'imageable_type' => 'required|string',
            'subject' => 'required|in:whole_plant,roots_and_pot,new_shoot,label',
            'taken_at' => 'required|date_format:Y-m-d|before_or_equal:'.now(JapanTime::TIMEZONE)->toDateString(),
            'image' => 'required|image|mimes:jpg,jpeg,png,webp|extensions:jpg,jpeg,png,webp|max:10240',
        ];
    }
}
