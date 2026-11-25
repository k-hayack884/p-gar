<?php

namespace App\Http\Requests\Orchid;

use Illuminate\Foundation\Http\FormRequest;

final class CorrectPhotoAnalysisRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'label_candidates' => 'present|array|list|max:20',
            'label_candidates.*' => 'required|string|max:500',
            'new_roots' => 'present|nullable|string|max:500',
            'leaves' => 'present|nullable|string|max:500',
            'potting_medium' => 'present|nullable|string|max:500',
        ];
    }
}
