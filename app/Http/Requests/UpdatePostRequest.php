<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesTargetAccounts;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePostRequest extends FormRequest
{
    use ValidatesTargetAccounts;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        // Platforms are whitelisted from the capability registry so a new platform
        // only needs a config/platforms.php entry, not a change here.
        $platforms = implode(',', array_keys(config('platforms', [])));

        return [
            // Targets (optional): social_account_ids (current clients) or platform (legacy).
            'platform' => 'sometimes|string|in:'.$platforms,
            'publish_at' => 'sometimes|date',
            'caption' => 'nullable|string',
            'title' => 'nullable|string|max:255',
        ] + $this->targetAccountRules(required: false);
    }
}
