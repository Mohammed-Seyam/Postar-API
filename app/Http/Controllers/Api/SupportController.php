<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\SupportMessage;
use App\Mail\FeedbackMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class SupportController extends Controller
{
    public function contact(Request $request)
    {
        $request->validate([
            'message' => 'required|string|min:10',
        ]);

        $user = $request->user();
        $planName = $user->plan?->name ?? 'free';

        // Priority support is a Pro-plan feature: flagged and answered first.
        $priority = $planName === 'pro';

        Mail::to('support@postar.blog')->send(new SupportMessage($user, $request->message, $priority, $planName));

        return response()->json([
            'message' => 'Support request sent successfully.',
            'priority' => $priority,
        ]);
    }

    public function feedback(Request $request)
    {
        $request->validate([
            'type' => 'required|in:Complaint,Suggestion',
            'message' => 'required|string|min:10',
        ]);

        $user = $request->user();

        Mail::to('team@postar.blog')->send(new FeedbackMessage($user, $request->type, $request->message));

        return response()->json(['message' => 'Feedback sent successfully.']);
    }
}
