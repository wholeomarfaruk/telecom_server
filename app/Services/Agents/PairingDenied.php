<?php

namespace App\Services\Agents;

use RuntimeException;

/**
 * A QR pairing the app can't use. $reason is machine-readable for the app:
 * pair_invalid | pair_expired | pair_taken | pair_used | pair_rejected.
 */
class PairingDenied extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $status = 403,
    ) {
        parent::__construct($message);
    }
}
