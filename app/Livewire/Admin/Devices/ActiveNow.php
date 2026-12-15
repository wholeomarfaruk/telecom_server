<?php

namespace App\Livewire\Admin\Devices;

use App\Models\Device;
use App\Models\DeviceIpAddress;
use App\Models\User;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Role;

/** Admin → Devices → Active now: users, devices and IPs seen in the last few minutes. */
class ActiveNow extends Component
{
    use WithPagination;

    /** users | devices | ips */
    #[Url]
    public string $tab = 'users';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $role = '';

    public bool $live = true;

    public function updating($property): void
    {
        if ($property !== 'live') {
            $this->resetPage();
        }
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('device.view'), 403);

        $since = now()->subMinutes((int) config('devices.active_minutes', 5));
        $search = trim($this->search);

        $data = [
            'minutes' => (int) config('devices.active_minutes', 5),
            'userCount' => User::whereHas('devices', fn ($q) => $q->where('last_active_at', '>=', $since))->count(),
            'deviceCount' => Device::where('last_active_at', '>=', $since)->count(),
            'guestCount' => Device::whereNull('user_id')->where('last_active_at', '>=', $since)->count(),
            'ipCount' => DeviceIpAddress::where('last_seen_at', '>=', $since)->distinct()->count('ip_address'),
            'roles' => Role::orderBy('name')->pluck('name'),
            'users' => null, 'devices' => null, 'ips' => null,
        ];

        match ($this->tab) {
            'devices' => $data['devices'] = Device::with('user:id,name,email')
                ->where('last_active_at', '>=', $since)
                ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                    ->where('browser', 'like', "%{$search}%")
                    ->orWhere('operating_system', 'like', "%{$search}%")
                    ->orWhere('device_brand', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%")))
                ->orderByDesc('last_active_at')
                ->paginate(20),
            'ips' => $data['ips'] = DeviceIpAddress::with('device.user:id,name')
                ->where('last_seen_at', '>=', $since)
                ->when($search !== '', fn ($q) => $q->where('ip_address', 'like', "%{$search}%"))
                ->orderByDesc('last_seen_at')
                ->paginate(20),
            default => $data['users'] = User::with('roles:id,name')
                ->withMax('devices', 'last_active_at')
                ->withCount(['devices' => fn ($q) => $q->where('last_active_at', '>=', $since)])
                ->whereHas('devices', fn ($q) => $q->where('last_active_at', '>=', $since))
                ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
                ->when($this->role !== '', fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', $this->role)))
                ->orderByDesc('devices_max_last_active_at')
                ->paginate(20),
        };

        return view('livewire.admin.devices.active-now', $data)->layout('layouts.admin.admin');
    }
}
