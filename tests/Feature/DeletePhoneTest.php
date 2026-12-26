<?php

namespace Tests\Feature;

use App\Livewire\Admin\Agents\AgentList;
use App\Livewire\Admin\Agents\SimList;
use App\Livewire\Admin\Agents\SmsInbox;
use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Device;
use App\Models\PhonePairing;
use App\Models\Transaction;
use App\Services\Agents\AgentRegistrationService;
use App\Services\Devices\AppTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;

require_once __DIR__ . '/JobPhoneCase.php';

/** Admin → Phones → Delete: gone from the lists, history kept, can come back. */
class DeletePhoneTest extends JobPhoneCase
{
    private function finishJob(): void
    {
        $this->tx->update(['status' => Transaction::SUCCESSFUL]);
    }

    public function test_not_while_a_job_is_on_it(): void
    {
        Livewire::actingAs($this->admin)->test(AgentList::class)->call('delete', $this->phone->id)->assertDispatched('toast');

        $this->assertNotSoftDeleted($this->phone);
        $this->assertTrue($this->phone->fresh()->isApproved());
    }

    public function test_deleted_phone_leaves_the_lists_and_keeps_its_history(): void
    {
        $this->finishJob();
        app(AppTokens::class)->issue($this->admin, $this->phone->device);
        $account = AgentSimService::sole();

        Livewire::actingAs($this->admin)->test(AgentList::class)->assertSee('Counter')
            ->call('delete', $this->phone->id)
            ->assertDontSee('Counter')
            ->set('status', 'deleted')->assertSee('Counter')->assertSee('Restore');

        $this->assertSoftDeleted($this->phone);
        $this->assertSame(0, PersonalAccessToken::where('device_id', $this->phone->device_id)->count(), 'signed out');
        $this->assertSame(0, AgentSimService::count(), 'its wallet is not ours now');
        $this->assertNull(AgentSimService::withRemoved()->find($account->id)->pin);
        $this->assertSame('Counter', $this->tx->fresh()->phone->nickname);
        $this->assertSame('Counter', $this->tx->fresh()->account->sim->agentDevice->nickname);
        $this->assertFalse(AgentSim::sole()->isUsable());

        Livewire::actingAs($this->admin)->test(SimList::class)->assertDontSee('01711000001');
        Livewire::actingAs($this->admin)->test(SmsInbox::class)->assertOk();
        $this->actingAs($this->admin)->withSession(['auth_panel' => 'admin'])->get(route('admin.agents.show', $this->phone->id))->assertNotFound();
    }

    public function test_restored_phone_must_be_approved_again(): void
    {
        $this->finishJob();
        Livewire::actingAs($this->admin)->test(AgentList::class)
            ->call('delete', $this->phone->id)->set('status', 'deleted')
            ->call('restore', $this->phone->id)->set('status', '')->assertSee('Counter');

        $this->assertNotSoftDeleted($this->phone);
        $this->assertSame(AgentDevice::DISABLED, $this->phone->fresh()->status);
    }

    public function test_the_app_registering_again_asks_again_even_with_an_old_qr(): void
    {
        $this->finishJob();
        $agents = app(AgentRegistrationService::class);
        $device = Device::find($this->phone->device_id);
        $qr = PhonePairing::create(['code_hash' => str_repeat('a', 64), 'user_id' => $this->admin->id, 'created_by' => $this->admin->id, 'service_phone' => true,
            'status' => PhonePairing::USED, 'device_id' => $device->id, 'decided_by' => $this->admin->id, 'decided_at' => now()->subDay(), 'expires_at' => now()]);
        $agents->delete($this->phone, $this->admin);

        $again = $agents->register($device, $this->admin, ['nickname' => 'Counter 2']);
        $this->assertSame($this->phone->id, $again->id);
        $this->assertSame(AgentDevice::PENDING, $again->status);

        // Paired with a new QR after that: approved at once.
        $agents->delete($again, $this->admin);
        $qr->update(['decided_at' => now()->addMinute()]);
        $this->assertSame(AgentDevice::APPROVED, $agents->register($device, $this->admin, ['nickname' => 'Counter 2'])->status);
    }

    public function test_only_who_manages_phones(): void
    {
        $this->finishJob();
        $viewer = \App\Models\User::factory()->create();
        $viewer->givePermissionTo('agent.view');

        Livewire::actingAs($viewer)->test(AgentList::class)->call('delete', $this->phone->id)->assertForbidden();
        $this->assertNotSoftDeleted($this->phone);
    }
}
