<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesTargetAccounts;
use Illuminate\Foundation\Http\FormRequest;

class StorePostRequest extends FormRequest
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
            'video_id' => 'required|string|exists:posts,id',
            // Targets: social_account_ids (current clients) or platforms (legacy).
            'platforms' => 'required_without:social_account_ids|array|min:1',
            'platforms.*' => 'required|string|in:'.$platforms,
            // Optional ordered list of post_media ids to persist before publishing.
            'media_order' => 'nullable|array',
            'media_order.*' => 'string',
            'publish_at' => 'nullable|date',
            'caption' => 'nullable|string',
            'title' => 'nullable|string|max:255',
        ] + $this->targetAccountRules(required: true);
    }
}
