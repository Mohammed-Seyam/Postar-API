<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Platforms\TikTokApiException;
use App\Services\Platforms\TikTokService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TikTokController extends Controller
{
    protected TikTokService $tikTokService;

    public function __construct(TikTokService $tikTokService)
    {
        $this->tikTokService = $tikTokService;
    }

    public function getCreatorInfo(Request $request)
    {
        $user = $request->user();

        // Creator info is per account (nickname, allowed privacy levels, max
        // duration). ?account_id picks one; without it (older clients) the
        // first active TikTok account is used.
        $accounts = $user->socialAccounts()->forPlatform('tiktok')->active();

        $account = $request->filled('account_id')
            ? $accounts->whereKey((int) $request->query('account_id'))->first()
            : $accounts->first();

        if (!$account) {
            return response()->json(['error' => 'No active TikTok account found.'], 404);
        }

        try {
            $creatorInfo = $this->tikTokService->getCreatorInfo($account);
            
            // Inject the account_name (nickname) into the response so frontend can display it easily
            if (!isset($creatorInfo['nickname']) && $account->account_name) {
                $creatorInfo['nickname'] = $account->account_name;
            } elseif (!isset($creatorInfo['nickname']) && $account->username) {
                $creatorInfo['nickname'] = $account->username;
            }

            return response()->json(['data' => $creatorInfo]);
        } catch (\Exception $e) {
            Log::error('Failed to get TikTok creator info', [
                'user_id' => $user->id,
                'account_id' => $account->id,
                'error' => $e->getMessage()
            ]);

            // TikTok answered: this creator can't post right now. Unlike a failed
            // request, the client must stop the post and ask to try again later.
            if ($e instanceof TikTokApiException && $e->creatorCannotPost()) {
                return response()->json([
                    'error' => TikTokApiException::CANNOT_POST_MESSAGE,
                    'code' => 'tiktok_cannot_post_now',
                    'tiktok_code' => $e->errorCode,
                ], 409);
            }

            return response()->json([
                'error' => 'تعذر جلب معلومات حساب TikTok. يرجى المحاولة مرة أخرى. (Could not load the TikTok account information. Please try again.)',
                'code' => 'tiktok_creator_info_failed',
            ], 500);
        }
    }
}
