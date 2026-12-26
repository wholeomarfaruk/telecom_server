<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceApproval;
use App\Services\Devices\DeviceApprovalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Ask for approval" on the page an unapproved browser sees (auth.device-waiting). */
class DeviceAccessController extends Controller
{
    public function __invoke(Request $request, DeviceApprovalService $approvals): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:60'], ['name.required' => 'আপনার নাম লিখুন।']);
        $device = $request->attributes->get('device');

        // Rejected / revoked stays so: asking again files nothing.
        if ($approvals->enabled() && $device instanceof Device) {
            $status = $approvals->browserApproval($device)?->status;
            if ($status === null || $status === DeviceApproval::PENDING) {
                $approvals->requestAccess($device, null, $request, Device::SOURCE_WEB, ['name' => trim($data['name'])]);
            }
        }

        return redirect('/');
    }
}
