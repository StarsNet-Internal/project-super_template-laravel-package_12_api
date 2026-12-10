<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\WebhookSignature;
use PHPUnit\Framework\TestCase;

class CardbaseWebhookSignatureTest extends TestCase
{
    public function test_accepts_an_exact_header_and_raw_body(): void
    {
        $body = '{"event_type":"webhook.ping","dedupe_key":"ping:1"}';
        $secret = 'whsec_test';
        $now = 1_700_000_000;
        $mac = hash_hmac('sha256', $now . '.' . $body, $secret);

        $this->assertTrue(WebhookSignature::verify("t={$now},v1={$mac}", $body, $secret, $now));
    }

    public function test_rejects_a_header_with_extra_text_around_a_valid_signature(): void
    {
        $body = '{}';
        $secret = 'whsec_test';
        $now = 1_700_000_000;
        $mac = hash_hmac('sha256', $now . '.' . $body, $secret);

        $this->assertFalse(WebhookSignature::verify("prefix t={$now},v1={$mac}", $body, $secret, $now));
    }

    public function test_rejects_an_expired_timestamp_a_bad_mac_and_an_empty_secret(): void
    {
        $body = '{}';
        $secret = 'whsec_test';
        $now = 1_700_000_000;
        $mac = hash_hmac('sha256', $now . '.' . $body, $secret);

        $this->assertFalse(WebhookSignature::verify("t={$now},v1={$mac}", $body, $secret, $now + 301));
        $this->assertFalse(WebhookSignature::verify("t={$now},v1=" . str_repeat('ab', 32), $body, $secret, $now));
        $this->assertFalse(WebhookSignature::verify("t={$now},v1={$mac}", $body, '', $now));
    }
}
