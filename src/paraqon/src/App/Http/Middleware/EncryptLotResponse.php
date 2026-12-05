<?php

namespace Starsnet\Project\Paraqon\App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;

class EncryptLotResponse
{
    /**
     * Seal a successful JSON body with AES-256-GCM.
     * Wire format: { encrypted: true, payload: base64(iv || tag || ciphertext) }
     * iv is 12 bytes, tag is 16 bytes. The key is SHA-256 of PARAQON_LOT_RESPONSE_KEY.
     * List this middleware before pagination so the paginator is sealed on the way out.
     */
    public function handle($request, Closure $next)
    {
        $response = $next($request);

        if (
            !$response instanceof JsonResponse
            || $response->getStatusCode() < 200
            || $response->getStatusCode() >= 300
        ) {
            return $response;
        }

        $secret = env('PARAQON_LOT_RESPONSE_KEY');
        if (!is_string($secret) || $secret === '') {
            abort(500, 'Lot response key is not configured');
        }

        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            (string) $response->getContent(),
            'aes-256-gcm',
            hash('sha256', $secret, true),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16
        );

        if (!is_string($cipher) || !is_string($tag) || strlen($tag) !== 16) {
            abort(500, 'Lot response could not be encrypted');
        }

        $response->setData([
            'encrypted' => true,
            'payload' => base64_encode($iv . $tag . $cipher),
        ]);

        return $response;
    }
}
