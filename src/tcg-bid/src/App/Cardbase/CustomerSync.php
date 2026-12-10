<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use App\Enums\ReplyStatus;
use App\Enums\Status;
use App\Models\Customer;
use Illuminate\Support\Facades\Log;
use Starsnet\Project\TcgBid\App\Models\AuctionRegistrationRequest;

/**
 * Global Cardbase standing. Paddle numbers and exposure caps stay on TCG BID.
 * APPROVED is sent only when the customer still has an active approved registration.
 */
class CustomerSync
{
    public function __construct(private PartnerClient $client)
    {
    }

    /**
     * @return array{reply_status: string, username?: string}
     */
    public static function body(bool $approved, ?string $username): array
    {
        $body = ['reply_status' => $approved ? 'APPROVED' : 'REJECTED'];
        $name = PublicName::from($username);
        if ($name !== null) {
            $body['username'] = $name;
        }

        return $body;
    }

    public function push(object $form): void
    {
        try {
            $this->send($form);
        } catch (\Throwable $error) {
            Log::warning('Cardbase customer sync failed', [
                'customer_id' => (string) ($form->requested_by_customer_id ?? ''),
                'error' => $error->getMessage(),
            ]);
        }
    }

    private function send(object $form): void
    {
        if (!$this->client->configured()) {
            return;
        }

        $customerId = strtolower((string) ($form->requested_by_customer_id ?? ''));
        if (!preg_match('/\A[a-f0-9]{24}\z/', $customerId)) {
            return;
        }

        $approved = AuctionRegistrationRequest::where('requested_by_customer_id', $form->requested_by_customer_id)
            ->where('reply_status', ReplyStatus::APPROVED->value)
            ->where('status', Status::ACTIVE->value)
            ->exists();

        $customer = Customer::find($form->requested_by_customer_id);
        $accountName = $customer?->account?->username;
        $customerName = is_string($customer->username ?? null) ? $customer->username : null;
        $username = PublicName::from(is_string($accountName) ? $accountName : null)
            ?? PublicName::from($customerName);

        $this->client->put('/customers/' . $customerId, self::body($approved, $username));
    }
}
