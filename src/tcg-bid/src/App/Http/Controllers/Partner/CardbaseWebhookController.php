<?php

namespace StarsNet\Project\TcgBid\App\Http\Controllers\Partner;

use StarsNet\Project\TcgBid\App\Cardbase\WebhookApplier;
use StarsNet\Project\TcgBid\App\Cardbase\WebhookSignature;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CardbaseWebhookController extends Controller
{
    public function handle(Request $request, WebhookApplier $applier): JsonResponse
    {
        $secret = (string) config('cardbase.webhook_secret');
        if ($secret === '') {
            return response()->json(['error' => 'cardbase_not_configured'], 503);
        }

        $raw = $request->getContent();
        $header = (string) $request->header('X-Cardbase-Signature', '');
        if (!WebhookSignature::verify($header, $raw, $secret, time())) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $event = json_decode($raw, true);
        if (!is_array($event)) {
            return response()->json(['error' => 'invalid_request'], 400);
        }

        $result = $applier->apply($event);
        if (!$result['ok']) {
            return response()->json(['error' => $result['reason'] ?? 'invalid_request'], 400);
        }

        return response()->json(['ok' => true]);
    }
}
