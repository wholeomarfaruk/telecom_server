<?php

namespace Tests\Feature\Concerns;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Device;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\User;
use App\Services\Agents\PhoneConnections;
use App\Services\Transactions\ActionPin;
use Illuminate\Support\Str;

/** A connected phone with a Nagad SIM, a cash-in action and an admin (action PIN 1234). Needs the service / product seeders. */
trait NagadPhone
{
    /** @return array{0: AgentDevice, 1: AgentSimService, 2: ServiceAction, 3: User} */
    protected function nagadSetup(): array
    {
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);
        app(ActionPin::class)->set($admin, '1234');

        $device = Device::create(['fingerprint' => (string) Str::uuid(), 'source' => 'app', 'device_type' => 'smartphone', 'platform' => 'Android']);
        $phone = AgentDevice::create(['device_id' => $device->id, 'nickname' => 'Counter', 'status' => AgentDevice::APPROVED]);
        $sim = AgentSim::create(['agent_device_id' => $phone->id, 'slot' => 1, 'msisdn' => '+8801711000001', 'reported_msisdn' => '+8801711000001',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);
        $wallet = Service::where('code', 'nagad')->sole();
        $account = AgentSimService::create(['agent_sim_id' => $sim->id, 'service_id' => $wallet->id, 'pin' => '1919', 'is_active' => true, 'balance' => 5000]);
        $action = ServiceAction::create([
            'service_id' => $wallet->id, 'product_id' => Product::where('code', 'cash_in')->value('id'),
            'code' => 'cash_in', 'name' => 'Cash in', 'ussd_code' => '*167#',
            'steps' => [['action' => 'dial', 'value' => '*167#'], ['action' => 'reply', 'value' => '{{msisdn}}'], ['action' => 'reply', 'value' => '{{amount}}'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]],
            'rules' => [], 'requires_pin' => true,
        ]);
        $this->app->instance(PhoneConnections::class, new class([$phone->id]) extends PhoneConnections {
            public function __construct(private array $ids) {}

            public function connectedIds(): ?array
            {
                return $this->ids;
            }
        });

        return [$phone, $account, $action, $admin];
    }
}
