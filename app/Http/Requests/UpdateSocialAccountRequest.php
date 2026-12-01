<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSocialAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    public function rules(): array
    {
        return [
            // Empty string or null clears the label (display_name falls back to the platform name).
            'label' => 'sometimes|nullable|string|max:60',
            'is_default' => 'sometimes|boolean',
        ];
    }
}
