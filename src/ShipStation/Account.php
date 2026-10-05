<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

/**
 * Identifies a ShipStation account without storing anything secret in the
 * clear: the connection's account column holds a short fingerprint of the
 * API key, so one organization cannot connect the same account twice, and
 * the key itself only ever lives in the encrypted credentials.
 */
final class Account
{
    public static function fingerprint(string $apiKey): string
    {
        return 'ss-'.substr(hash('sha256', trim($apiKey)), 0, 12);
    }
}
