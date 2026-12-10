<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

/** A display name safe to send to Cardbase. Emails and phone numbers stay here. */
class PublicName
{
    public static function from(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $name = trim($value);
        if ($name === '' || str_contains($name, '@') || preg_match('/\A\+?\d{6,}\z/', $name)) {
            return null;
        }

        return mb_substr($name, 0, 40);
    }
}
