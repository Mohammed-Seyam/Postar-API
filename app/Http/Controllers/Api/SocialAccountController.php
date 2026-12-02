<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSocialAccountRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SocialAccountController extends Controller
{
    public function index(Request $request)
    {
        $accounts = $request->user()->socialAccounts()->withTrashed()->get();

        return response()->json(['data' => $accounts]);
    }

    /**
     * Rename an account (label) and/or make it the default for its platform.
     * Only one account per platform can be the default.
     */
    public function update(UpdateSocialAccountRequest $request, $id)
    {
        $account = $request->user()->socialAccounts()->findOrFail($id);
        $validated = $request->validated();

        DB::transaction(function () use ($request, $account, $validated) {
            if (array_key_exists('label', $validated)) {
                $label = trim((string) $validated['label']);
                $account->label = $label === '' ? null : $label;
            }

            if (array_key_exists('is_default', $validated)) {
                if ($validated['is_default']) {
                    $request->user()->socialAccounts()
                        ->forPlatform($account->platform)
                        ->whereKeyNot($account->id)
                        ->update(['is_default' => false]);
                }
                $account->is_default = (bool) $validated['is_default'];
            }

            $account->save();
        });

        return response()->json(['data' => $account->fresh()]);
    }

    public function destroy(Request $request, $id)
    {
        $type = $request->query('type', 'soft');
        $account = $request->user()->socialAccounts()->withTrashed()->findOrFail($id);

        if ($type === 'hard') {
            $account->forceDelete();

            return response()->json(['message' => 'Account deleted permanently.']);
        }

        $account->delete();

        return response()->json(['message' => 'Account disconnected successfully.']);
    }
}
