<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\User;

/** The Android app's API token: one live token per (device, user), bound to the device. */
class AppTokens
{
    public function issue(User $user, Device $device): string
    {
        $user->tokens()->where('device_id', $device->id)->delete();
        $token = $user->createToken('app:' . $device->id, ['app']);
        $token->accessToken->forceFill(['device_id' => $device->id])->save();

        Device::whereKey($device->id)->update(['user_id' => $user->id, 'last_login_at' => now()]);

        return $token->plainTextToken;
    }
}
