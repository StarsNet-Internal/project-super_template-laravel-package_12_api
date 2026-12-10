<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\CustomerSync;
use StarsNet\Project\TcgBid\App\Cardbase\PublicName;
use PHPUnit\Framework\TestCase;

class CardbaseCustomerSyncTest extends TestCase
{
    public function test_the_payload_is_standing_and_a_public_name_only(): void
    {
        $approved = CustomerSync::body(true, 'KevinHK');
        $rejected = CustomerSync::body(false, 'alice@example.test');
        $phone = CustomerSync::body(true, '+85212345678');

        $this->assertSame(['reply_status' => 'APPROVED', 'username' => 'KevinHK'], $approved);
        $this->assertSame(['reply_status' => 'REJECTED'], $rejected);
        $this->assertArrayNotHasKey('username', $phone);
        $this->assertArrayNotHasKey('paddle_id', $approved);
        $this->assertArrayNotHasKey('exposure_cap', $approved);
        $this->assertNull(PublicName::from('user@example.test'));
        $this->assertSame('KevinHK', PublicName::from('  KevinHK  '));
    }
}
