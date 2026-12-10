<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

/** HMAC-SHA256 over "{timestamp}.{rawBody}". The header must be exactly t=<unix>,v1=<64 hex>. */
class WebhookSignature
{
    public static function verify(string $header, string $rawBody, string $secret, int $now): bool
    {
        if ($secret === '') {
            return false;
        }

        if (!preg_match('/\At=(\d+),v1=([a-f0-9]{64})\z/', trim($header), $matches)) {
            return false;
        }

        $timestamp = (int) $matches[1];
        if (abs($now - $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $matches[1] . '.' . $rawBody, $secret);

        return hash_equals($expected, $matches[2]);
    }
}
