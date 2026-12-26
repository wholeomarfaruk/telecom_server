<?php

namespace Tests\Feature;

use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Device;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Agents\AgentMessenger;
use App\Services\Agents\PhoneConnections;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** One approved phone with a bKash account, and a request it has received ($tx). */
abstract class JobPhoneCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected AgentDevice $phone;
    protected Transaction $tx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('superadmin');
        $this->admin->panels()->attach(1);
        app(ActionPin::class)->set($this->admin, '1234');

        $device = Device::create(['fingerprint' => (string) Str::uuid(), 'source' => 'app', 'device_type' => 'smartphone', 'platform' => 'Android']);
        $this->phone = AgentDevice::create(['device_id' => $device->id, 'nickname' => 'Counter', 'status' => AgentDevice::APPROVED]);
        $sim = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 1, 'msisdn' => '+8801711000001', 'reported_msisdn' => '+8801711000001',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);
        $wallet = Service::where('code', 'bkash')->sole();
        AgentSimService::create(['agent_sim_id' => $sim->id, 'service_id' => $wallet->id, 'pin' => '12345', 'is_active' => true, 'balance' => 5000]);
        $action = ServiceAction::create(['service_id' => $wallet->id, 'product_id' => Product::where('code', 'cash_in')->value('id'), 'code' => 'cash_in', 'name' => 'Cash in',
            'ussd_code' => '*1#', 'steps' => [['action' => 'dial', 'value' => '*1*{{msisdn}}*{{amount}}*{{PIN}}#', 'final' => true]], 'rules' => [], 'requires_pin' => true]);
        $id = $this->phone->id;
        $this->app->instance(PhoneConnections::class, new class($id) extends PhoneConnections {
            public function __construct(private int $id) {}

            public function connectedIds(): ?array
            {
                return [$this->id];
            }
        });

        $service = app(TransactionService::class);
        $this->tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01811222333', 'amount' => 500], $this->admin), $this->admin, '1234', 'paid');
        $this->fromPhone('app-received');
    }

    protected function fromPhone(string $event, array $data = []): Transaction
    {
        app(AgentMessenger::class)->receive($this->phone, $event, ['msg_id' => $this->tx->job_msg_id] + $data);

        return $this->tx->refresh();
    }
}
