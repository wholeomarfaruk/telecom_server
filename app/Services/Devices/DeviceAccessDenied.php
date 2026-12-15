<?php

namespace App\Services\Devices;

use App\Models\DeviceApproval;
use RuntimeException;

/**
 * A sign-in from a device that isn't approved for the user.
 * $code is machine-readable for the Android app:
 * device_unknown | device_pending | device_rejected | device_revoked.
 */
class DeviceAccessDenied extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?DeviceApproval $approval = null,
    ) {
        parent::__construct($message);
    }
}
