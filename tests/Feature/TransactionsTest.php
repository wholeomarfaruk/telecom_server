<?php

namespace Tests\Feature;

use App\Events\Agents\AgentMessageEvent;
use App\Livewire\Admin\Transactions\History;
use App\Livewire\Admin\Transactions\Pos;
use App\Livewire\Customer\Panel;
use App\Models\AgentDevice;
use App\Models\AgentMessage;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\Device;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Agents\AgentMessenger;
use App\Services\Agents\IncomingSms;
use App\Services\Agents\PhoneConnections;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use App\Services\Transactions\WalletSmsParser;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class TransactionsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected AgentDevice $phone;
    protected AgentSimService $bkash;
    protected ServiceAction $cashIn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);

        $this->admin = User::factory()->create(['password' => bcrypt('secret-pass')]);
        $this->admin->assignRole('superadmin');
        $this->admin->panels()->attach(1);
        app(ActionPin::class)->set($this->admin, '1234');

        // One approved phone, SIM 1 matched, holding a bKash account (PIN 12345, ৳5000).
        $device = Device::create(['fingerprint' => (string) Str::uuid(), 'source' => 'app', 'device_type' => 'smartphone', 'platform' => 'Android']);
        $this->phone = AgentDevice::create(['device_id' => $device->id, 'nickname' => 'Counter', 'status' => AgentDevice::APPROVED]);
        $sim = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 1, 'msisdn' => '+8801711000001', 'reported_msisdn' => '+8801711000001',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);
        $wallet = Service::where('code', 'bkash')->sole();
        $this->bkash = AgentSimService::create(['agent_sim_id' => $sim->id, 'service_id' => $wallet->id, 'pin' => '12345', 'is_active' => true, 'balance' => 5000]);
        $this->cashIn = ServiceAction::create([
            'service_id' => $wallet->id, 'product_id' => Product::where('code', 'cash_in')->value('id'),
            'code' => 'cash_in', 'name' => 'Cash in', 'ussd_code' => '*247#',
            'steps' => [['action' => 'dial', 'value' => '*247#'], ['action' => 'reply', 'value' => '{{msisdn}}'], ['action' => 'reply', 'value' => '{{amount}}'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]],
            'rules' => [], 'requires_pin' => true,
        ]);

        $this->live([$this->phone->id]);
    }

    protected function live(array $ids): void
    {
        $this->app->instance(PhoneConnections::class, new class($ids) extends PhoneConnections {
            public function __construct(private array $ids) {}

            public function connectedIds(): ?array
            {
                return $this->ids;
            }
        });
    }

    protected function service(): TransactionService
    {
        return app(TransactionService::class);
    }

    protected function request(float $amount = 500, string $number = '01811222333'): Transaction
    {
        return $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => $number, 'amount' => $amount], $this->admin);
    }

    protected function jobMessage(Transaction $tx): AgentMessage
    {
        return AgentMessage::where('msg_id', $tx->fresh()->job_msg_id)->sole();
    }

    // ── Create ──────────────────────────────────────────────────────────

    public function test_request_is_validated(): void
    {
        $tx = $this->request(500, '+880 1811-222333');
        $this->assertSame('01811222333', $tx->customer_number);
        $this->assertSame(Transaction::REQUESTED, $tx->status);
        $this->assertSame('-', $tx->direction);
        $this->assertStringStartsWith('TX', $tx->reference);

        foreach ([[500, '12345'], [99999, '01811222333']] as [$amount, $number]) {
            try {
                $this->request($amount, $number);
                $this->fail("Accepted {$number} / {$amount}");
            } catch (TransactionException) {
                $this->assertTrue(true);
            }
        }

        // Below the minimum: refused on the customer panel only; staff may send less.
        $this->assertSame('10.00', $this->request(10)->amount);
    }

    // ── Send → phone → result ───────────────────────────────────────────

    public function test_send_needs_the_action_pin(): void
    {
        $tx = $this->request();

        $this->expectException(TransactionException::class);
        $this->service()->send($tx, $this->admin, '9999', 'paid');
    }

    public function test_send_dispatches_a_job_with_the_pin_only_in_the_broadcast(): void
    {
        Event::fake([AgentMessageEvent::class]);
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');

        $this->assertSame(Transaction::PENDING, $tx->status);
        $this->assertSame('paid', $tx->payment_status);
        $this->assertSame($this->bkash->id, $tx->agent_sim_service_id);
        $this->assertSame(1, $tx->slot);

        $job = $this->jobMessage($tx);
        $this->assertSame('job.assign', $job->type);
        $this->assertSame(['*247#', '01811222333', '500', '{{PIN}}'], array_column($job->payload['steps'], 'value'));
        $this->assertArrayNotHasKey('pin', $job->payload, 'PIN never stored in the message log');
        $this->assertStringNotContainsString('12345', json_encode($job->payload));

        Event::assertDispatched(AgentMessageEvent::class, fn (AgentMessageEvent $e) => $e->broadcastWith()['data']['pin'] === '12345');
    }

    public function test_phone_receives_then_reports_success(): void
    {
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $messenger = app(AgentMessenger::class);

        $messenger->receive($this->phone, 'app-received', ['msg_id' => $tx->job_msg_id]);
        $this->assertSame(Transaction::PROCESSING, $tx->fresh()->status);

        $messenger->receive($this->phone, 'app-job-result', ['msg_id' => $tx->job_msg_id, 'status' => 'successful', 'response' => 'Cash In successful', 'trx_id' => 'BK1', 'balance' => 4500]);
        $tx->refresh();
        $this->assertSame(Transaction::SUCCESSFUL, $tx->status);
        $this->assertSame('BK1', $tx->trx_id);
        $this->assertSame('4500.00', $this->bkash->fresh()->balance);
        $this->assertSame(['requested', 'pending', 'pending', 'processing', 'successful'], $tx->events->pluck('to_status')->all());
    }

    public function test_waiting_request_is_confirmed_by_the_wallet_sms(): void
    {
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $this->withToken('x');   // not used; HTTP path covered elsewhere
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'waiting', 'response' => 'Your request is processing']);
        $this->assertSame(Transaction::WAITING, $tx->fresh()->status);

        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash In Tk 500.00 to 01811222333 successful. Fee Tk 0.00. Balance Tk 4,500.00. TrxID BKX12345 at 03/12/2026 10:00']);

        $tx->refresh();
        $this->assertSame(Transaction::SUCCESSFUL, $tx->status);
        $this->assertSame('BKX12345', $tx->trx_id);
        $this->assertSame('4500.00', $tx->balance_after);
        $this->assertSame('4500.00', $this->bkash->fresh()->balance);
    }

    public function test_fee_comes_from_the_ussd_screen_and_the_late_sms_joins_the_done_request(): void
    {
        $tx = $this->service()->send($this->request(100), $this->admin, '1234', 'paid');
        $messenger = app(AgentMessenger::class);
        $messenger->receive($this->phone, 'app-received', ['msg_id' => $tx->job_msg_id]);
        $messenger->receive($this->phone, 'app-job-result', ['msg_id' => $tx->job_msg_id, 'status' => 'successful', 'trx_id' => 'DLC4PHLPEM', 'balance' => 4895,
            'response' => "Airtel Message\nCash In Tk 100.00 to 01811222333 successful. Ref 1. Fee Tk 5.00. Balance Tk 4,895.00. TrxID DLC4PHLPEM"]);
        $tx->refresh();
        $this->assertSame(Transaction::SUCCESSFUL, $tx->status);
        $this->assertSame('5.00', $tx->fee);

        // The wallet's SMS comes after: it joins the finished request instead of "No waiting request".
        $sms = app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash In Tk 100.00 to 01811222333 successful. Ref 1. Fee Tk 5.00. Balance Tk 4,895.00. TrxID DLC4PHLPEM at 12/12/2026 06:17'])['sms'];
        $this->assertSame('confirmed', $sms->fresh()->outcome);
        $this->assertSame($sms->id, $tx->fresh()->phone_sms_id);
        $this->assertSame(Transaction::SUCCESSFUL, $tx->fresh()->status);
    }

    public function test_late_sms_fills_the_fee_the_ussd_screen_did_not_show(): void
    {
        $tx = $this->service()->send($this->request(100), $this->admin, '1234', 'paid');
        $this->service()->applyResult($this->phone, ['msg_id' => $tx->job_msg_id, 'status' => 'successful', 'response' => 'Cash In successful']);
        $this->assertSame(Transaction::SUCCESSFUL, $tx->fresh()->status);

        // Another TrxID on another payment of the same amount must not join it.
        $other = app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash In Tk 100.00 to 01999888777 successful. Fee Tk 5.00. Balance Tk 4,895.00. TrxID OTHER123 at 12/12/2026 06:17'])['sms'];
        $this->assertSame('no_match', $other->fresh()->outcome);

        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp + 5,
            'body' => 'Cash In Tk 100.00 to 01811222333 successful. Fee Tk 5.00. Balance Tk 4,895.00. TrxID BKFEE5 at 12/12/2026 06:17']);
        $tx->refresh();
        $this->assertSame('5.00', $tx->fee);
        $this->assertSame('BKFEE5', $tx->trx_id);
    }

    public function test_job_result_over_http(): void
    {
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $user = User::factory()->create();
        $token = $user->createToken('app:x', ['app']);
        $token->accessToken->forceFill(['device_id' => $this->phone->device_id])->save();
        config(['devices.approval.enabled' => false]);

        $this->withToken($token->plainTextToken)->postJson('/api/phone/job-result', ['msg_id' => $tx->job_msg_id, 'status' => 'failed', 'reason' => 'Invalid bKash account'])
            ->assertOk()->assertJson(['status' => 'failed']);
        $this->assertSame('Invalid bKash account', $tx->fresh()->status_reason);
    }

    public function test_nobody_ready_keeps_it_pending_until_a_phone_connects(): void
    {
        $this->live([]);
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'due');
        $this->assertSame(Transaction::PENDING, $tx->status);
        $this->assertNull($tx->job_msg_id);
        $this->assertStringContainsString('Waiting for a ready phone', $tx->status_reason);

        $this->live([$this->phone->id]);
        $this->assertSame([1, 0], $this->service()->tick());
        $this->assertNotNull($tx->fresh()->job_msg_id);
    }

    public function test_pin_goes_only_with_actions_that_type_it(): void
    {
        // A step types {{PIN}} even though "Uses PIN" is off: still needs it.
        $this->cashIn->update(['requires_pin' => false]);
        $this->assertTrue($this->cashIn->fresh()->usesPin());

        // An account without a PIN can't run it.
        $this->bkash->forceFill(['pin' => null])->save();
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $this->assertNull($tx->job_msg_id);
        $this->assertStringContainsString('PIN missing', $tx->status_reason);

        // An action that never types the PIN runs without one, and none is sent.
        Event::fake([AgentMessageEvent::class]);
        $this->cashIn->update(['steps' => [['action' => 'dial', 'value' => '*247*{{msisdn}}*{{amount}}#', 'final' => true]]]);
        $tx = $this->service()->send($this->request(300), $this->admin, '1234', 'paid');
        $this->assertNotNull($tx->job_msg_id);
        $this->assertFalse($this->jobMessage($tx)->payload['requires_pin']);
        Event::assertDispatched(AgentMessageEvent::class, fn (AgentMessageEvent $e) => ! array_key_exists('pin', $e->broadcastWith()['data']));
    }

    public function test_customer_type_runs_its_own_library_script(): void
    {
        // e.g. GP recharge: prepaid → usual steps, postpaid → its own menu (a library script).
        Product::whereKey($this->cashIn->product_id)->update(['account_types' => ['prepaid', 'postpaid']]);
        $postpaid = \App\Models\UssdScript::create(['name' => 'Postpaid', 'steps' => [
            ['action' => 'dial', 'value' => '*247#'], ['action' => 'reply', 'value' => '2'], ['action' => 'reply', 'value' => '{{msisdn}}'], ['action' => 'reply', 'value' => '{{amount}}*{{type}}', 'final' => true],
        ]]);
        // PIN: only where a script types {{PIN}} ("Uses PIN" on would mean every script).
        $this->cashIn->update(['requires_pin' => false, 'type_scripts' => ['postpaid' => $postpaid->id]]);

        $send = fn (string $type, string $number = '01811222333') => $this->service()->send(
            $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => $number, 'amount' => 500, 'account_type' => $type], $this->admin),
            $this->admin, '1234', 'paid');

        Event::fake([AgentMessageEvent::class]);
        $post = $this->jobMessage($send('postpaid'))->payload;
        $this->assertSame(['*247#', '2', '01811222333', '500*postpaid'], array_column($post['steps'], 'value'));
        $this->assertSame('postpaid', $post['account_type']);
        $this->assertFalse($post['requires_pin']);
        Event::assertDispatched(AgentMessageEvent::class, fn (AgentMessageEvent $e) => ! array_key_exists('pin', $e->broadcastWith()['data']));

        $pre = $this->jobMessage($send('prepaid', '01811222444'))->payload;
        $this->assertSame(['*247#', '01811222444', '500', '{{PIN}}'], array_column($pre['steps'], 'value'));
        $this->assertTrue($pre['requires_pin']);
    }

    public function test_library_script_and_issue_rules_are_linked_not_copied(): void
    {
        $script = \App\Models\UssdScript::create(['name' => 'bKash cash in', 'steps' => [['action' => 'dial', 'value' => '*247#'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]]]);
        $errors = \App\Models\UssdRuleSet::create(['name' => 'bKash errors', 'rules' => [['match' => '(?i)wrong pin', 'action' => 'abort']]]);
        $this->cashIn->update(['script_id' => $script->id, 'rules' => [['match' => '(?i)try again', 'action' => 'retry']], 'rule_set_ids' => [$errors->id]]);

        $job = $this->jobMessage($this->service()->send($this->request(500), $this->admin, '1234', 'paid'))->payload;
        $this->assertSame(['*247#', '{{PIN}}'], array_column($job['steps'], 'value'));
        // Own rules first, then the library's.
        $this->assertSame(['(?i)try again', '(?i)wrong pin'], array_column($job['rules'], 'match'));

        // Fixed once in the library → the next job has it.
        $script->update(['steps' => [['action' => 'dial', 'value' => '*247*1#'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]]]);
        $job = $this->jobMessage($this->service()->send($this->request(600), $this->admin, '1234', 'paid'))->payload;
        $this->assertSame('*247*1#', $job['steps'][0]['value']);

        // Used → can't be deleted from the library.
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\Library::class)
            ->call('delete', $script->id);
        $this->assertNotNull($script->fresh());
    }

    public function test_admin_links_library_scripts_on_an_action(): void
    {
        Product::whereKey($this->cashIn->product_id)->update(['account_types' => ['prepaid', 'postpaid']]);
        $page = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->set('actionsServiceId', $this->cashIn->service_id)
            ->call('editAction', $this->cashIn->id);

        // The steps written here go to the library and the action links them.
        $page->call('saveStepsToLibrary')->assertHasNoErrors();
        $script = \App\Models\UssdScript::sole();
        $page->assertSet('actionScriptId', (string) $script->id);

        // A type this service doesn't ask for is refused.
        $page->set('actionTypeScripts', ['agent' => (string) $script->id])->call('saveAction')->assertHasErrors('actionTypeScripts');

        $page->set('actionTypeScripts', ['postpaid' => (string) $script->id, 'prepaid' => ''])->call('saveAction')->assertHasNoErrors();
        $fresh = $this->cashIn->fresh();
        $this->assertSame($script->id, $fresh->script_id);
        $this->assertSame(['postpaid' => $script->id], $fresh->type_scripts);

        // Duplicate: a copy that starts off and hidden.
        $page->call('duplicateAction', $this->cashIn->id);
        $copy = ServiceAction::where('code', 'cash_in_2')->sole();
        $this->assertFalse($copy->is_active);
        $this->assertFalse($copy->show_in_pos);
        $this->assertSame($script->id, $copy->script_id);
    }

    public function test_one_sms_rule_is_shared_by_wallets_and_duplicated_for_one(): void
    {
        $bkash = Service::where('code', 'bkash')->sole();
        $nagad = Service::where('code', 'nagad')->sole();
        $rule = \App\Models\SmsRule::where('code', 'bkacr')->sole();
        $rule->update(['needs_account' => false]);

        // Nagad uses bKash's "cash out received" (linked).
        $page = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openActions', $nagad->id, 'sms')
            ->call('deleteRule', \App\Models\SmsRule::where('code', 'ngacr')->value('id'))
            ->set('linkRuleId', (string) $rule->id)->call('linkRule')->assertHasNoErrors();
        $this->assertEqualsCanonicalizing([$bkash->id, $nagad->id], $rule->wallets()->pluck('services.id')->all());

        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Received. Amount: Tk 700 Customer: 01911000777 TxnID: NG7000001 Balance: Tk 9,000']);
        $tx = Transaction::cashOuts()->sole();
        $this->assertSame('bkacr', $tx->smsRule->code);
        $this->assertSame($nagad->id, $tx->service_id, 'counts for the wallet whose SMS it was');

        // Own copy for Nagad: bKash keeps the original.
        $page->call('duplicateRule', $rule->id);
        $copy = \App\Models\SmsRule::where('code', 'bkacr_2')->sole();
        $this->assertSame([$nagad->id], $copy->wallets()->pluck('services.id')->all());
        $this->assertSame([$bkash->id], $rule->wallets()->pluck('services.id')->all());
        $page->assertSet('ruleId', $copy->id);
    }

    public function test_sms_rule_is_edited_in_the_library_with_its_wallets(): void
    {
        $bkash = Service::where('code', 'bkash')->sole();
        $nagad = Service::where('code', 'nagad')->sole();
        $rule = \App\Models\SmsRule::where('code', 'bkacr')->sole();

        $page = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\Library::class)
            ->set('tab', 'sms')
            ->call('editSmsRule', $rule->id)
            ->assertSet('smsCode', 'bkacr')->assertSet('smsWallets', [(string) $bkash->id])
            ->assertSee('Edit SMS rule');

        // Renamed, and Nagad uses it too (at the end of Nagad's list, before its catch-all).
        $page->set('name', 'Cash out received')->set('smsWallets', [(string) $bkash->id, (string) $nagad->id])
            ->call('saveSmsRule')->assertHasNoErrors();
        $this->assertSame('Cash out received', $rule->fresh()->name);
        $this->assertSame(41, (int) $rule->wallets()->where('services.id', $nagad->id)->first()->pivot->sort_order);
        $this->assertSame(10, (int) $rule->wallets()->where('services.id', $bkash->id)->first()->pivot->sort_order, 'bKash order kept');

        // Unticked → bKash no longer uses it.
        $page->call('editSmsRule', $rule->id)->set('smsWallets', [(string) $nagad->id])->call('saveSmsRule')->assertHasNoErrors();
        $this->assertSame([$nagad->id], $rule->wallets()->pluck('services.id')->all());

        // A broken pattern is refused.
        $page->call('editSmsRule', $rule->id)->set('smsPattern', '(?i)broken(')->call('saveSmsRule')->assertHasErrors('smsPattern');
    }

    public function test_sms_rule_builder_tries_an_unsaved_rule_on_real_sms(): void
    {
        $bkash = Service::where('code', 'bkash')->sole();
        $body = 'Cash Out Tk 500.00 from 01711000000 successful. Fee Tk 0.00. Balance Tk 10,500.00. TrxID 9BG3QL7YNM at 07/12/2026 10:00';
        // What the builder writes for: "cash out" and "from, received", but not "failed" (resources/js/rule-words.js).
        $edge = '(?<![\p{L}\p{M}])';
        $pattern = "(?i)^(?=.*{$edge}(?:cash[\\s-]*out))(?=.*{$edge}(?:from|received))(?!.*{$edge}(?:failed))";
        $this->assertTrue(\App\Models\SmsRule::regexMatches($pattern, $body));
        $this->assertTrue(\App\Models\SmsRule::regexMatches($pattern, 'CashOut received'));
        $this->assertFalse(\App\Models\SmsRule::regexMatches($pattern, 'Cash Out from 017 failed'));
        $this->assertTrue(\App\Models\SmsRule::regexMatches("(?i){$edge}(?:টাকা)", '৫০০ টাকা পেয়েছেন'));

        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp, 'body' => $body]);
        $lib = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\Library::class)->instance();

        // New rule: the wallet's own cash out rule stands before it.
        $try = $lib->trySmsRule($body, $pattern, [(string) $bkash->id]);
        $this->assertTrue($try['fits']);
        $this->assertSame(500.0, $try['read']['amount']);
        $this->assertSame(['bKash: ' . \App\Models\SmsRule::where('code', 'bkacr')->value('name')], $try['earlier']);
        $this->assertSame([1, 1], [$try['recent']['total'], $try['recent']['fits']]);

        // That rule itself is first; a word it doesn't have doesn't fit; a broken pattern is not tried.
        $this->assertSame([], $lib->trySmsRule($body, $pattern, [(string) $bkash->id], \App\Models\SmsRule::where('code', 'bkacr')->value('id'))['earlier']);
        $this->assertFalse($lib->trySmsRule($body, '(?i)refund', [(string) $bkash->id])['fits']);
        $this->assertNull($lib->trySmsRule($body, '(?i)broken(')['fits']);
        $this->assertSame([$body], $lib->recentSmsForRule([(string) $bkash->id]));
    }

    public function test_sms_rule_code_is_made_from_its_name_and_every_sms_stays_last(): void
    {
        $bkash = Service::where('code', 'bkash')->sole();
        $page = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\Library::class)->set('tab', 'sms');

        foreach (['payment_received', 'payment_received_2'] as $code) {
            $page->set('name', 'Payment received')->set('smsPattern', '(?i)payment')->set('smsWallets', [(string) $bkash->id])
                ->call('saveSmsRule')->assertHasNoErrors();
            $this->assertTrue(\App\Models\SmsRule::where('code', $code)->exists());
        }

        $rule = \App\Models\SmsRule::where('code', 'payment_received')->sole();
        $order = fn () => (int) $rule->wallets()->sole()->pivot->sort_order;
        $this->assertLessThan(90, $order());
        $page->call('editSmsRule', $rule->id)->set('smsPattern', '.*')->call('saveSmsRule')->assertHasNoErrors();
        $this->assertSame(100, $order());
        $page->call('editSmsRule', $rule->id)->set('smsPattern', '(?i)payment')->call('saveSmsRule')->assertHasNoErrors();
        $this->assertLessThan(90, $order());
    }

    public function test_new_items_are_added_and_kept_in_the_library(): void
    {
        $page = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\Library::class);

        // USSD script and issue rules: kept even before any action uses them.
        $page->call('resetForm')->assertSee('New USSD script')
            ->set('name', 'GP postpaid')->set('json', '[{"action": "dial", "value": "*121#"}]')->call('save')->assertHasNoErrors();
        $page->set('tab', 'rules')->call('resetForm')
            ->set('name', 'bKash errors')->set('json', '[{"match": "(?i)wrong pin", "action": "abort"}]')->call('save')->assertHasNoErrors();
        $this->assertSame('GP postpaid', \App\Models\UssdScript::sole()->name);
        $this->assertSame('bKash errors', \App\Models\UssdRuleSet::sole()->name);

        // SMS rule with no wallet yet: kept in the library, tick wallets later.
        $page->set('tab', 'sms')->call('resetForm')->assertSee('New SMS rule')
            ->set('name', 'Payment received')->set('smsCode', 'payment_in')->set('smsPattern', '(?i)payment received')
            ->set('smsDoes', 'money_in')->call('saveSmsRule')->assertHasNoErrors();
        $rule = \App\Models\SmsRule::where('code', 'payment_in')->sole();
        $this->assertSame(0, $rule->wallets()->count());
        $page->assertSee('No wallet uses it');
    }

    public function test_reference_is_staffs_value_else_the_default(): void
    {
        // bKash Send Money: "Enter Reference" is caught by a rule; it types staff's reference or "1".
        $set = \App\Models\UssdRuleSet::create(['name' => 'bKash errors', 'rules' => [
            ['match' => '(?i)reference', 'action' => 'reply', 'value' => '{{reference|1}}'],
            ['match' => '(?i)wrong pin', 'action' => 'abort'],
        ]]);
        $this->cashIn->update(['rule_set_ids' => [$set->id]]);
        $this->assertTrue($this->cashIn->fresh()->usesVar('reference'));

        $job = $this->jobMessage($this->service()->send($this->request(500), $this->admin, '1234', 'paid', null, null, null, '  Rent {June}  '))->payload;
        $this->assertSame('Rent June', $job['rules'][0]['value']);

        $tx = $this->service()->send($this->request(600), $this->admin, '1234', 'paid');
        $this->assertNull($tx->send_reference);
        $this->assertSame('1', $this->jobMessage($tx)->payload['rules'][0]['value']);

        // POS: the Reference box shows only for actions that use it, and goes with the send.
        $tx = $this->request(700);
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Transactions\Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSee('blank = 1')
            ->set('actReference', 'School fee')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame('School fee', $tx->fresh()->send_reference);
        $this->assertSame('School fee', $this->jobMessage($tx)->payload['rules'][0]['value']);
    }

    public function test_placeholder_defaults(): void
    {
        $vars = ['msisdn' => '01811222333', 'reference' => '', 'type' => 'postpaid'];
        $this->assertSame('01811222333*1*postpaid', TransactionService::render('{{msisdn}}*{{reference|1}}*{{type|prepaid}}', $vars));
        $this->assertSame('{{PIN}}', TransactionService::render('{{PIN}}', $vars));
        $this->assertSame('{{unknown}}', TransactionService::render('{{unknown}}', $vars));
        $this->assertSame('x', TransactionService::render('{{unknown|x}}', $vars));
    }

    public function test_low_balance_account_is_not_used(): void
    {
        $this->bkash->setBalance(100, 'manual');
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $this->assertNull($tx->job_msg_id);
    }

    public function test_stuck_or_undelivered_jobs_go_to_review_and_staff_resolve(): void
    {
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        config(['agents.messaging.ack_timeout_seconds' => 10, 'agents.messaging.max_attempts' => 1]);
        $this->travel(11)->seconds();
        app(AgentMessenger::class)->retryUnacked();
        $this->assertSame(Transaction::REVIEW, $tx->fresh()->status, 'never re-sent automatically');

        $this->service()->resolve($tx->fresh(), $this->admin, '1234', Transaction::FAILED, 'Checked phone, not sent');
        $this->assertSame(Transaction::FAILED, $tx->fresh()->status);

        $tx2 = $this->service()->send($this->request(600), $this->admin, '1234', 'paid');
        app(AgentMessenger::class)->receive($this->phone, 'app-received', ['msg_id' => $tx2->job_msg_id]);
        $this->travel(10)->minutes();
        $this->service()->tick();
        $this->assertSame(Transaction::PROCESSING, $tx2->fresh()->status, 'the phone is asked first');
        $this->travel(31)->seconds();
        $this->service()->tick();
        $this->assertSame(Transaction::REVIEW, $tx2->fresh()->status, 'no answer → Check');
    }

    public function test_lost_connection_moves_a_running_job_to_check_and_staff_send_it_again(): void
    {
        // Running on the phone, then the socket drops.
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        app(AgentMessenger::class)->receive($this->phone, 'app-received', ['msg_id' => $tx->job_msg_id]);
        $this->assertSame(Transaction::PROCESSING, $tx->fresh()->status);

        $this->assertSame(1, $this->service()->phoneLost($this->phone));
        $this->assertSame(Transaction::REVIEW, $tx->fresh()->status, 'to Check at once, not after the timeout');
        $this->assertStringContainsString('lost connection', $tx->fresh()->status_reason);
        $this->assertSame(0, $this->service()->phoneLost($this->phone), 'nothing left to move');

        // The phone comes back and reports: it completes by itself from Check.
        app(AgentMessenger::class)->receive($this->phone, 'app-job-result', ['msg_id' => $tx->job_msg_id, 'status' => 'successful', 'trx_id' => 'BKX1']);
        $this->assertSame(Transaction::SUCCESSFUL, $tx->fresh()->status);

        // Another one: lost, never reported. Staff checked the wallet → Send again, a new job.
        $tx2 = $this->service()->send($this->request(600), $this->admin, '1234', 'paid');
        app(AgentMessenger::class)->receive($this->phone, 'app-received', ['msg_id' => $tx2->job_msg_id]);
        $this->service()->phoneLost($this->phone);
        $oldJob = $tx2->fresh()->job_msg_id;

        $again = $this->service()->retry($tx2->fresh(), $this->admin, '1234');
        $this->assertSame(Transaction::PENDING, $again->status);
        $this->assertNotNull($again->job_msg_id);
        $this->assertNotSame($oldJob, $again->job_msg_id, 'a new msg_id: the phone never runs the same one twice');

        // "waiting" ones (only the wallet SMS to come) stay as they are.
        app(AgentMessenger::class)->receive($this->phone, 'app-job-result', ['msg_id' => $again->job_msg_id, 'status' => 'waiting']);
        $this->service()->phoneLost($this->phone);
        $this->assertSame(Transaction::WAITING, $again->fresh()->status);
    }

    public function test_a_long_job_is_asked_about_before_it_goes_to_check(): void
    {
        $messenger = app(AgentMessenger::class);
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        $messenger->receive($this->phone, 'app-received', ['msg_id' => $tx->job_msg_id]);
        $this->assertSame('The phone got it', $tx->fresh()->status_reason);

        // The phone runs jobs one by one: this one waits in its line, then runs.
        $messenger->receive($this->phone, 'app-job-status', ['msg_id' => $tx->job_msg_id, 'state' => 'queued', 'position' => 2]);
        $this->assertSame("Waiting in the phone's line (#2)", $tx->fresh()->status_reason);
        $messenger->receive($this->phone, 'app-job-status', ['msg_id' => $tx->job_msg_id, 'state' => 'running']);
        $this->assertSame('USSD action running on the phone', $tx->fresh()->status_reason);

        // A minute later with no result: ask, don't send to Check.
        $this->travel(61)->seconds();
        $this->service()->tick();
        $this->assertSame(Transaction::PROCESSING, $tx->fresh()->status);
        $this->assertNotNull($tx->fresh()->job_asked_at);
        $asked = AgentMessage::where('type', 'job.status')->sole();
        $this->assertSame($tx->reference, $asked->payload['transaction']);
        $this->assertSame($tx->job_msg_id, $asked->payload['job_msg_id']);

        // Still running → alive again; asked again a minute later; no answer → Check.
        $messenger->receive($this->phone, 'app-job-status', ['msg_id' => $tx->job_msg_id, 'state' => 'running']);
        $this->assertNull($tx->fresh()->job_asked_at);
        $this->travel(61)->seconds();
        $this->service()->tick();
        $this->travel(31)->seconds();
        $this->service()->tick();
        $this->assertSame(Transaction::REVIEW, $tx->fresh()->status);
        $this->assertStringContainsString('did not answer', $tx->fresh()->status_reason);

        // It answers late, still running → back to processing; then "no such job" → Check.
        $messenger->receive($this->phone, 'app-job-status', ['msg_id' => $tx->job_msg_id, 'state' => 'running']);
        $this->assertSame(Transaction::PROCESSING, $tx->fresh()->status);
        $messenger->receive($this->phone, 'app-job-status', ['msg_id' => $tx->job_msg_id, 'state' => 'unknown']);
        $this->assertSame(Transaction::REVIEW, $tx->fresh()->status);
        $this->assertStringContainsString('no record', $tx->fresh()->status_reason);
    }

    public function test_a_long_job_goes_to_check_when_the_phone_is_gone_or_it_runs_too_long(): void
    {
        $messenger = app(AgentMessenger::class);
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        $messenger->receive($this->phone, 'app-received', ['msg_id' => $tx->job_msg_id]);

        // Past its time and the phone isn't connected: nobody to ask.
        $this->live([]);
        $this->travel(241)->seconds();
        $this->service()->tick();
        $this->assertSame(Transaction::REVIEW, $tx->fresh()->status);
        $this->assertStringContainsString('not connected', $tx->fresh()->status_reason);
        $this->assertSame(0, AgentMessage::where('type', 'job.status')->count());

        // Kept alive forever ("running") still stops at max_running_seconds.
        $this->live([$this->phone->id]);
        $tx2 = $this->service()->send($this->request(600), $this->admin, '1234', 'paid');
        $messenger->receive($this->phone, 'app-received', ['msg_id' => $tx2->job_msg_id]);
        foreach (range(1, 16) as $minute) {
            $messenger->receive($this->phone, 'app-job-status', ['msg_id' => $tx2->job_msg_id, 'state' => 'running']);
            $this->travel(60)->seconds();
            $this->service()->tick();
        }
        $this->assertSame(Transaction::REVIEW, $tx2->fresh()->status);
        $this->assertStringContainsString('too long', $tx2->fresh()->status_reason);
    }

    /** A second approved phone with its own bKash SIM. */
    protected function secondPhone(float $balance = 5000): array
    {
        $device = Device::create(['fingerprint' => (string) Str::uuid(), 'source' => 'app', 'device_type' => 'smartphone', 'platform' => 'Android']);
        $phone = AgentDevice::create(['device_id' => $device->id, 'nickname' => 'Counter 2', 'status' => AgentDevice::APPROVED]);
        $sim = AgentSim::create(['agent_device_id' => $phone->id, 'slot' => 1, 'msisdn' => '+8801711000099', 'reported_msisdn' => '+8801711000099',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);
        $account = AgentSimService::create(['agent_sim_id' => $sim->id, 'service_id' => $this->bkash->service_id, 'pin' => '12345', 'is_active' => true, 'balance' => $balance]);
        $this->live([$this->phone->id, $phone->id]);

        return [$phone, $account];
    }

    public function test_auto_sends_to_a_free_phone_and_a_chosen_sim_waits_in_its_line(): void
    {
        [$phone2, $account2] = $this->secondPhone(4000);   // less room: the first phone wins when both are free

        $first = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        $this->assertSame($this->phone->id, $first->agent_device_id);
        app(AgentMessenger::class)->receive($this->phone, 'app-received', ['msg_id' => $first->job_msg_id]);

        // The first phone is busy (one USSD at a time): auto picks the free one.
        $second = $this->service()->send($this->request(600), $this->admin, '1234', 'paid');
        $this->assertSame($phone2->id, $second->agent_device_id);

        // Both busy (one job each) → still sent: the shortest line, then the most room.
        $third = $this->service()->send($this->request(700), $this->admin, '1234', 'paid');
        $this->assertSame($this->phone->id, $third->agent_device_id);
        $this->assertNotNull($third->job_msg_id);

        // The first phone has 2 now, the second 1. Staff chose the first phone's SIM: it
        // never moves to another phone, it waits in that phone's line.
        $chosen = $this->service()->updateRequest($this->request(100), ['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 100,
            'preferred_account_id' => $this->bkash->id], $this->admin);
        $chosen = $this->service()->send($chosen, $this->admin, '1234', 'paid');
        $this->assertSame($this->phone->id, $chosen->agent_device_id);
        $this->assertSame($this->bkash->id, $chosen->agent_sim_service_id);

        // Auto (first 3, second 1) goes to the second.
        $fourth = $this->service()->send($this->request(100, '01811222444'), $this->admin, '1234', 'paid');
        $this->assertSame($phone2->id, $fourth->agent_device_id);

        // The router tells staff how busy each phone is.
        $rows = app(\App\Services\Routing\ServiceRouter::class)->candidates($this->cashIn->product, 100, null, $this->cashIn->id)['ready'];
        $this->assertSame([$phone2->id => 2, $this->phone->id => 3], $rows->mapWithKeys(fn ($r) => [$r['phone']->id => $r['busy']])->all());
    }

    public function test_a_paused_phone_gets_no_new_jobs(): void
    {
        [$phone2] = $this->secondPhone();
        $agents = app(\App\Services\Agents\AgentRegistrationService::class);

        // The admin pauses the first phone (e.g. their own): it is told so, and jobs go to the other.
        $this->assertTrue($agents->setJobsPaused($this->phone, true, $this->admin));
        $this->assertFalse($agents->setJobsPaused($this->phone, true, $this->admin), 'already paused');
        $told = AgentMessage::where('agent_device_id', $this->phone->id)->where('type', 'phone.pause')->sole();
        $this->assertTrue($told->payload['paused']);
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        $this->assertSame($phone2->id, $tx->agent_device_id);

        // Both paused: it waits and says why.
        $agents->setJobsPaused($phone2, true);   // from the phone itself: nobody is messaged
        $this->assertSame(0, AgentMessage::where('agent_device_id', $phone2->id)->where('type', 'phone.pause')->count());
        $waiting = $this->service()->send($this->request(600), $this->admin, '1234', 'paid');
        $this->assertNull($waiting->job_msg_id);
        $this->assertStringContainsString('Phone paused', $waiting->status_reason);

        // A chosen SIM on a paused phone waits for it too.
        $chosen = $this->service()->updateRequest($this->request(100), ['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 100,
            'preferred_account_id' => $this->bkash->id], $this->admin);
        $chosen = $this->service()->send($chosen, $this->admin, '1234', 'paid');
        $this->assertStringContainsString('Waiting for the chosen SIM: Phone paused', $chosen->status_reason);

        // Resumed: the next tick sends what waited.
        $agents->setJobsPaused($this->phone, false, $this->admin);
        $this->service()->tick();
        $this->assertSame($this->phone->id, $waiting->fresh()->agent_device_id);
        $this->assertSame($this->phone->id, $chosen->fresh()->agent_device_id);
    }

    public function test_admin_pauses_and_resumes_a_phone_from_the_panel(): void
    {
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Agents\AgentList::class)
            ->call('toggleJobsPaused', $this->phone->id)
            ->assertSee('Jobs paused');
        $this->assertTrue($this->phone->fresh()->jobsPaused());
        $this->assertSame($this->admin->id, $this->phone->fresh()->jobs_paused_by);

        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Agents\AgentDetail::class, ['agent' => $this->phone->fresh()])
            ->assertSee('Resume jobs')
            ->call('toggleJobsPaused')
            ->assertSee('Pause jobs');
        $this->assertFalse($this->phone->fresh()->jobsPaused());
    }

    public function test_pos_rows_offer_resolve_and_send_again(): void
    {
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        app(AgentMessenger::class)->receive($this->phone, 'app-received', ['msg_id' => $tx->job_msg_id]);

        \Livewire\Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Transactions\Pos::class)
            ->set('tab', 'active')
            ->assertSeeHtml("openAction({$tx->id}, 'resolve')")
            ->assertDontSeeHtml("openAction({$tx->id}, 'retry')");

        $this->service()->phoneLost($this->phone);
        \Livewire\Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Transactions\Pos::class)
            ->set('tab', 'review')
            ->assertSeeHtml("openAction({$tx->id}, 'resolve')")
            ->assertSeeHtml("openAction({$tx->id}, 'retry')")
            ->call('openAction', $tx->id, 'retry')
            ->assertSee('only if the money did NOT go', false)
            ->set('actPin', '1234')
            ->call('confirmAction')
            ->assertHasNoErrors();

        $this->assertSame(Transaction::PENDING, $tx->fresh()->status);
    }

    public function test_cancel_only_before_a_phone_has_it(): void
    {
        $this->live([]);
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        $this->service()->cancel($tx, $this->admin, '1234', 'Customer left');
        $this->assertSame(Transaction::CANCELLED, $tx->fresh()->status);
        $this->assertSame('refunded', $tx->fresh()->payment_status);

        $this->live([$this->phone->id]);
        $sent = $this->service()->send($this->request(), $this->admin, '1234', 'paid');
        $this->expectException(TransactionException::class);
        $this->service()->cancel($sent, $this->admin, '1234');
    }

    public function test_due_is_marked_paid(): void
    {
        $tx = $this->service()->send($this->request(), $this->admin, '1234', 'due');
        $this->service()->markPaid($tx, $this->admin, '1234');
        $this->assertSame('paid', $tx->fresh()->payment_status);
    }

    // ── Cash out received ───────────────────────────────────────────────

    public function test_cash_out_sms_creates_an_unsettled_entry_once_and_staff_settle_it(): void
    {
        $sms = app(IncomingSms::class);
        $body = 'Cash Out Tk 1,000.00 from 01911000222 successful. Fee Tk 0.00. Balance Tk 6,000.00. TrxID COX778899 at 03/12/2026 10:05';
        $sms->record($this->phone, ['id' => 'a', 'slot' => 1, 'from' => 'bKash', 'body' => $body, 'received_at' => now()->timestamp]);
        $sms->record($this->phone, ['id' => 'b', 'slot' => 1, 'from' => 'bKash', 'body' => $body, 'received_at' => now()->timestamp + 5]);

        $tx = Transaction::cashOuts()->sole();
        $this->assertSame(Transaction::UNSETTLED, $tx->status);
        $this->assertSame('+', $tx->direction);
        $this->assertSame('1000.00', $tx->amount);
        $this->assertSame('01911000222', $tx->customer_number);
        $this->assertSame('COX778899', $tx->trx_id);
        $this->assertSame('6000.00', $this->bkash->fresh()->balance);

        $this->service()->settle($tx, $this->admin, '1234');
        $this->assertSame(Transaction::SETTLED, $tx->fresh()->status);
        $this->assertSame($this->admin->id, $tx->fresh()->settled_by);
    }

    // ── SMS rules ───────────────────────────────────────────────────────

    protected function cashOutSms(string $trx = 'COX1', int $slot = 1, ?AgentDevice $phone = null): array
    {
        return app(IncomingSms::class)->record($phone ?? $this->phone, ['slot' => $slot, 'from' => 'bKash', 'received_at' => now()->timestamp + random_int(1, 9999),
            'body' => "Cash Out Tk 700.00 from 01911000222 successful. Fee Tk 0.00. Balance Tk 5,700.00. TrxID {$trx} at 07/12/2026 10:05"]);
    }

    public function test_cash_out_sms_is_tagged_with_its_rule_and_filtered_by_it(): void
    {
        $rule = \App\Models\SmsRule::where('code', 'bkacr')->sole();
        $sms = $this->cashOutSms()['sms'];

        $tx = Transaction::cashOuts()->sole();
        $this->assertSame($rule->id, $tx->sms_rule_id);
        $this->assertSame($this->bkash->id, $tx->agent_sim_service_id);
        $this->assertStringContainsString('Agent cash out received', $tx->title());
        $this->assertSame(['sms_rule_id' => $rule->id, 'outcome' => 'money_in'], $sms->fresh()->only(['sms_rule_id', 'outcome']));
        $this->assertSame('cash_out_received', $tx->product->code, 'a cash out received is a service too');

        // Our own cash in is confirmed by the wallet's last rule and tagged too.
        $req = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash In Tk 500.00 to 01811222333 successful. Fee Tk 0.00. Balance Tk 5,200.00. TrxID CIN1 at 07/12/2026 10:06']);
        $this->assertSame(Transaction::SUCCESSFUL, $req->fresh()->status);
        $this->assertSame('bkash_confirm', $req->fresh()->smsRule->code);

        Livewire::actingAs($this->admin)->test(History::class)
            ->set('type', "r:{$rule->id}")->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$tx->id])
            ->set('type', "a:{$this->cashIn->id}")->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$req->id]);
    }

    public function test_cash_out_on_a_sim_without_the_wallet_is_not_caught(): void
    {
        $other = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 2, 'msisdn' => '+8801711000002', 'is_active' => true]);
        $sms = $this->cashOutSms('COX2', 2)['sms'];

        $this->assertSame(0, Transaction::cashOuts()->count());
        $this->assertSame('no_account', $sms->fresh()->outcome);

        // Unless the rule allows any SIM.
        \App\Models\SmsRule::where('code', 'bkacr')->update(['needs_account' => false]);
        $this->cashOutSms('COX3', 2);
        $this->assertNull(Transaction::cashOuts()->sole()->agent_sim_service_id);
        $this->assertNotNull($other);
    }

    public function test_rule_turned_off_catches_nothing(): void
    {
        \App\Models\SmsRule::where('code', 'bkacr')->update(['is_active' => false]);
        $sms = $this->cashOutSms()['sms'];

        // Falls to the next rule ("Our payment done") which finds no request to confirm.
        $this->assertSame(0, Transaction::cashOuts()->count());
        $this->assertSame('no_match', $sms->fresh()->outcome);
        $this->assertSame('5700.00', $this->bkash->fresh()->balance, 'balance is still read');
    }

    public function test_admin_adds_a_rule_tests_an_sms_and_it_is_caught(): void
    {
        $wallet = Service::where('code', 'bkash')->sole();

        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openActions', $wallet->id, 'sms')->assertSet('modalTab', 'sms')
            ->set('ruleName', 'Send money received')->set('ruleCode', 'bksmr')->set('rulePattern', '(?i)you have received')
            ->set('ruleDoes', 'money_in')->set('ruleOrder', 20)
            ->call('saveRule')->assertHasNoErrors()
            ->set('rulePattern', '(?i)broken(')->set('ruleCode', 'bad')->set('ruleName', 'Bad')->call('saveRule')->assertHasErrors('rulePattern')
            ->set('testSms', 'You have received Tk 300.00 from 01722000333. Fee Tk 0.00. Balance Tk 5,300.00. TrxID SMR1 at 07/12/2026 11:00')
            ->call('testRule')
            ->assertSet('testResult.rule.code', 'bksmr')
            ->assertSet('testResult.parsed.amount', 300.0);

        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'You have received Tk 300.00 from 01722000333. Fee Tk 0.00. Balance Tk 5,300.00. TrxID SMR1 at 07/12/2026 11:00']);

        $tx = Transaction::cashOuts()->sole();
        $this->assertSame('bksmr', $tx->smsRule->code);
        $this->assertSame('300.00', $tx->amount);
    }

    // ── Commission (no SMS of its own — it is inside the balance) ──────

    public function test_cash_out_commission_comes_from_the_balance_change(): void
    {
        // ৳5000 before, ৳1000 cash out received, balance ৳6,003.75 → ৳3.75 commission.
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 1,000.00 from 01911000222 successful. Fee Tk 0.00. Balance Tk 6,003.75. TrxID COM00001 at 07/12/2026 10:05']);

        $tx = Transaction::cashOuts()->sole();
        $this->assertSame('5000.00', $tx->balance_before);
        $this->assertSame('6003.75', $tx->balance_after);
        $this->assertSame('3.75', $tx->commission);

        // Next one chains from the SMS balance: 6003.75 + 500 + 1.88 = 6505.63
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp + 60,
            'body' => 'Cash Out Tk 500.00 from 01911000333 successful. Fee Tk 0.00. Balance Tk 6,505.63. TrxID COM00002 at 07/12/2026 10:06']);
        $this->assertSame('1.88', Transaction::where('trx_id', 'COM00002')->sole()->commission);

        Livewire::actingAs($this->admin)->test(History::class)->assertViewHas('totals', fn ($t) => abs($t['commission'] - 5.63) < 0.001);
    }

    public function test_cash_in_commission_from_sms_and_from_the_phone_result(): void
    {
        // Confirmed by SMS: 5000 − 500 + 2.05 = 4502.05
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $this->assertSame('5000.00', $tx->balance_before);
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash In Tk 500.00 to 01811222333 successful. Fee Tk 0.00. Balance Tk 4,502.05. TrxID CIC1 at 07/12/2026 10:00']);
        $this->assertSame('2.05', $tx->fresh()->commission);

        // Phone reports the balance first (4002.05 → 4002.05 − (4502.05 − 500) = 0.00) …
        $tx2 = $this->service()->send($this->request(500, '01811222444'), $this->admin, '1234', 'paid');
        $this->assertSame('4502.05', $tx2->balance_before);
        $this->service()->applyResult($this->phone, ['transaction' => $tx2->reference, 'status' => 'waiting', 'balance' => 4004.10]);
        $this->assertSame('2.05', $tx2->fresh()->commission);
        // … then the same balance by SMS: still counted from the balance when it was sent, not 0.
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp + 30,
            'body' => 'Cash In Tk 500.00 to 01811222444 successful. Fee Tk 0.00. Balance Tk 4,004.10. TrxID CIC2 at 07/12/2026 10:01']);
        $this->assertSame(Transaction::SUCCESSFUL, $tx2->fresh()->status);
        $this->assertSame('2.05', $tx2->fresh()->commission);
    }

    public function test_commission_is_left_empty_when_the_balance_jumped(): void
    {
        // A missed SMS: balance 5000 → 9000 after a ৳1000 cash out. Not a commission.
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 1,000.00 from 01911000222 successful. Fee Tk 0.00. Balance Tk 9,000.00. TrxID JMP1 at 07/12/2026 10:05']);
        $this->assertNull(Transaction::cashOuts()->sole()->commission);

        $this->assertSame(-5.0, Transaction::commissionFrom(1000, 1495, 500, '+'), 'a fee is negative');
        $this->assertNull(Transaction::commissionFrom(null, 1495, 500, '+'));
    }

    public function test_service_offers_only_its_account_types_and_preselects_the_default(): void
    {
        $product = $this->cashIn->product;
        $product->update(['account_types' => ['personal', 'agent'], 'default_account_type' => 'agent']);

        $this->assertSame(['personal' => 'Personal', 'agent' => 'Agent'], $product->fresh()->accountTypeOptions());
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAdd')->call('addPick', $this->cashIn->id)->assertSet('addAccountType', 'agent');

        // A type the service doesn't offer is not kept.
        $tx = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 500, 'account_type' => 'prepaid'], $this->admin);
        $this->assertNull($tx->account_type);

        // Admin: the default must be one of the ticked types.
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ProductList::class)
            ->call('open', $product->id)->assertSet('accountTypes', ['personal', 'agent'])
            ->set('defaultAccountType', 'prepaid')->call('save')->assertHasErrors('defaultAccountType')
            ->set('accountTypes', ['personal'])->set('defaultAccountType', 'personal')->call('save')->assertHasNoErrors();
        $this->assertSame(['personal'], $product->fresh()->account_types);
    }

    public function test_admin_chooses_which_tiles_show_on_pos_and_customer_panel(): void
    {
        $component = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ServiceDisplay::class)
            ->assertSee($this->cashIn->product->name)
            ->call('toggle', $this->cashIn->id, 'customer');

        $this->assertFalse($this->cashIn->fresh()->show_in_customer);
        $this->assertTrue(ServiceAction::tiles('pos')->contains('id', $this->cashIn->id));
        $this->assertFalse(ServiceAction::tiles('customer')->contains('id', $this->cashIn->id));

        // Hidden from the customer panel = can't be requested from there; POS still can.
        try {
            $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 500], $this->admin, 'customer');
            $this->fail('Customer could request a hidden service');
        } catch (TransactionException) {
            $this->assertTrue(true);
        }
        $this->assertNotNull($this->request());

        // Order: a second tile moved above the first.
        $second = ServiceAction::create(['service_id' => $this->cashIn->service_id, 'product_id' => Product::where('code', 'send_money')->value('id'),
            'code' => 'send', 'name' => 'Send money', 'steps' => [], 'rules' => []]);
        $component->call('move', $second->id, -1);
        $this->assertSame([$second->id, $this->cashIn->id], ServiceAction::tiles()->pluck('id')->all());

        $component->call('setAll', 'pos', false);
        $this->assertCount(0, ServiceAction::tiles('pos'));
    }

    public function test_action_runs_only_on_the_right_kind_of_account(): void
    {
        // Agent cashout: customer gives an agent number, our PERSONAL account cashes out to it.
        $this->cashIn->update(['account_kind' => 'personal']);
        $product = $this->cashIn->product;
        $router = app(\App\Services\Routing\ServiceRouter::class);

        $this->assertNull($router->pick($product, 500, null, $this->cashIn->id), 'account kind not set yet');

        $this->bkash->update(['account_kind' => 'agent']);
        $this->assertNull($router->pick($product, 500, null, $this->cashIn->id), 'agent account can not do it');

        $this->bkash->update(['account_kind' => 'personal']);
        $this->assertSame($this->bkash->id, $router->pick($product, 500, null, $this->cashIn->id)['account']->id);

        // Admin sets it on the phone page.
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Agents\AgentDetail::class, ['agent' => $this->phone])
            ->call('openServices', $this->bkash->agent_sim_id)->call('editAssignment', $this->bkash->id)
            ->assertSet('assignKind', 'personal')->set('assignKind', 'agent')->call('saveAssignment')->assertHasNoErrors();
        $this->assertSame('agent', $this->bkash->fresh()->account_kind);
    }

    public function test_parser_reads_bkash_nagad_and_rocket(): void
    {
        $p = new WalletSmsParser();

        $this->assertSame(['direction' => '-', 'amount' => 500.0, 'number' => '01811222333', 'number_hint' => null, 'trx_id' => 'ABC123XYZ', 'balance' => 1234.0, 'commission' => null, 'fee' => 0.0],
            $p->parse('Cash In Tk 500.00 to 01811222333 successful. Fee Tk 0.00. Balance Tk 1,234.00. TrxID ABC123XYZ at 01/03/2024 10:00'));
        $this->assertSame(['direction' => '+', 'amount' => 500.0, 'number' => '01711000000', 'number_hint' => null, 'trx_id' => '7ABC1234', 'balance' => 9000.0, 'commission' => 2.0, 'fee' => null],
            $p->parse('Cash Out Received. Amount: Tk 500 Customer: 01711000000 TxnID: 7ABC1234 Comm: Tk 2 Balance: Tk 9,000 03/12/2026 10:00'));
        $rocket = $p->parse('B2C: Cash-Out from 017110000005 successful. Amount Tk500.00 Fee Tk0 TxnId:1234567890 Balance Tk5,500.00');
        $this->assertSame('+', $rocket['direction']);
        $this->assertSame('01711000000', $rocket['number']);
        $this->assertSame(500.0, $rocket['amount']);
        $this->assertNull($p->parse('Your OTP is 4455'));
    }

    // ── Screens ─────────────────────────────────────────────────────────

    public function test_pos_add_request_goes_step_by_step_and_confirms(): void
    {
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAdd')->assertSet('addStep', 1)
            ->call('submitAdd')->assertHasErrors('addActionId')->assertSet('addStep', 1)
            ->call('addPick', $this->cashIn->id)->assertSet('addStep', 2)
            ->call('submitAdd')->assertHasErrors('addNumber')->assertSet('addStep', 2)
            ->set('addNumber', '01811222333')->call('submitAdd')->assertSet('addStep', 3)
            ->set('addAmount', '700')->call('submitAdd')->assertSet('addStep', 4)
            ->assertSee('01811222333')->assertSee('৳700.00')
            ->call('addBack')->assertSet('addStep', 3)->call('submitAdd')
            ->set('addPin', '1234')->call('submitAdd')->assertHasNoErrors()
            ->assertSet('addModal', false);
        $this->assertSame(Transaction::PENDING, Transaction::sole()->status);
    }

    public function test_pos_adds_and_sends_a_request_and_settles_a_cash_out(): void
    {
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAdd', $this->cashIn->id)
            ->set('addNumber', '01811222333')->set('addAmount', '700')->set('addPin', '1234')
            ->call('saveAdd')->assertHasNoErrors()
            ->assertSet('tab', 'active');
        $this->assertSame(Transaction::PENDING, Transaction::sole()->status);

        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 300.00 from 01911000222 successful. Balance Tk 5,301.23. TrxID COY1 at …']);
        $cashOut = Transaction::cashOuts()->sole();

        Livewire::actingAs($this->admin)->test(Pos::class, ['tab' => 'cashout'])
            ->assertSee('01911000222')
            ->call('openAction', $cashOut->id, 'settle')->set('actPin', '0000')->call('confirmAction')->assertHasErrors('actPin')
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame(Transaction::SETTLED, $cashOut->fresh()->status);

        Livewire::actingAs($this->admin)->test(Pos::class, ['tab' => 'done'])->assertSee('Settled')
            ->call('openDetail', $cashOut->id)->assertSee('COY1');
    }

    public function test_pos_shows_cash_outs_and_wallet_balances_on_every_tab(): void
    {
        $pos = Livewire::actingAs($this->admin)->test(Pos::class, ['tab' => 'new'])
            ->assertSee('No cash out waiting.')
            ->assertSee('Wallet balance')->assertSee('৳5,000.00');

        $this->cashOut('01911555666');

        // Still on "new": the cash out shows in the side panel, and a sound plays.
        $pos->call('$refresh')
            ->assertSet('tab', 'new')
            ->assertSee('01911555666')->assertSee('+৳1,500.00')
            ->assertDispatched('pos-new-cashout')
            ->assertSee('৳6,506.15')
            ->assertSee('Wallet SMS today')->assertSee('bkacr');

        // An SMS nothing picked up is flagged for staff.
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'You have received Tk 50.00 from 01700000000. Fee Tk 0.00. Balance Tk 8,300.00. TrxID ODD123 at ...']);
        $pos->call('$refresh')->assertDispatched('pos-new-sms')->assertSee('1 check');
    }

    public function test_quick_view_drawer_shows_cash_outs_sms_and_balances(): void
    {
        $this->cashOut('01911555777');
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'BKASH', 'received_at' => now()->timestamp,
            'body' => 'Cash Out Tk 9,000.00 from 01700000001 successful. Balance Tk 99,000.00. TrxID FAKEDRW at ...']);

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openDrawer', 'cashout')->assertSet('drawer', 'cashout')
            ->assertSee('Waiting (1)')->assertSee('01911555777')
            ->call('openDrawer', 'sms')->assertSee('looks like bKash')
            ->set('smsFilter', 'money')->assertViewHas('drawerData', fn ($d) => $d['sms']->count() === 1 && $d['sms']->first()->outcome === 'money_in')
            ->set('smsFilter', 'fake')->assertViewHas('drawerData', fn ($d) => $d['sms']->count() === 1 && $d['sms']->first()->outcome === 'spoof')
            ->call('openDrawer', 'balance')->assertSee('All wallets')->assertSee('৳6,506.15')
            ->call('openDrawer', 'nope')->assertSet('drawer', '');
    }

    public function test_shop_tablet_keeps_customers_apart_and_only_staff_log_out(): void
    {
        $kiosk = User::factory()->create(['name' => 'Shop tablet', 'password' => bcrypt('tablet-pass')]);
        $kiosk->assignRole('customer');
        $kiosk->panels()->attach(4);

        // No default set: the first offered type is picked anyway.
        $this->cashIn->product->update(['account_types' => ['personal', 'agent'], 'default_account_type' => null]);
        Livewire::actingAs($kiosk)->test(Panel::class)->call('choose', $this->cashIn->id)->assertSet('accountType', 'personal');
        $this->cashIn->product->update(['account_types' => null]);

        Livewire::actingAs($kiosk)->test(Panel::class)
            ->call('choose', $this->cashIn->id)->set('number', '01811222333')->set('amount', '500')
            ->call('submit')->assertHasNoErrors()
            ->assertSee('018••••2333')->assertDontSee('01811222333')
            // A customer can't log the tablet out.
            ->set('logoutPassword', 'guess')->call('logout')->assertHasErrors('logoutPassword');
        $this->assertAuthenticatedAs($kiosk);

        $this->assertNull(Transaction::sole()->customer_name, 'not the tablet account name');

        Livewire::actingAs($kiosk)->test(Panel::class)->set('logoutPassword', 'tablet-pass')->call('logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_service_number_length_and_contact_number(): void
    {
        // DPDC-like: 10-digit meter number + the number the token SMS goes to.
        $product = $this->cashIn->product;
        $product->update(['category' => 'bill_payment', 'number_length' => 10, 'number_label' => 'Meter number', 'contact_mode' => 'required', 'contact_label' => 'Token SMS number']);
        $this->assertSame('XXXXXXXXXX', $product->fresh()->numberPlaceholder());
        $this->assertSame(['prepaid' => 'Prepaid', 'postpaid' => 'Postpaid'], (new Product(['category' => 'mobile_recharge']))->customerTypeOptions());

        $customer = User::factory()->create();
        $customer->assignRole('customer');
        $customer->panels()->attach(4);

        Livewire::actingAs($customer)->test(Panel::class)
            ->call('choose', $this->cashIn->id)
            ->set('number', '123456789')->call('toAmount')->assertHasErrors('number')->assertSet('step', 2)
            ->set('number', '1234567890')->call('toAmount')->assertSet('step', 3)
            ->set('amount', '500')->call('toConfirm')->assertSet('step', 4)
            ->call('afterContact')->assertHasErrors('contactNumber')
            ->set('contactNumber', '01911000222')->call('afterContact')->assertSet('step', 5)->assertSee('Token SMS number')
            ->call('back')->assertSet('step', 4)->call('back')->assertSet('step', 3)
            ->call('toConfirm')->call('afterContact')->assertSet('step', 5)
            ->call('submit')->assertHasNoErrors();

        $tx = Transaction::sole();
        $this->assertSame(['1234567890', '01911000222'], [$tx->customer_number, $tx->contact_number]);

        // POS checks the same rules; the job gets {{contact}}.
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAdd', $this->cashIn->id)->set('addNumber', '12345')->call('addNext')->assertHasErrors('addNumber')
            ->set('addNumber', '1234567890')->call('addNext')->assertHasErrors('addContact')->assertSet('addStep', 2);

        // Optional contact with its own length: blank is fine, a wrong length is not.
        $product->update(['contact_mode' => 'optional', 'contact_length' => 10]);
        Livewire::actingAs($customer)->test(Panel::class)
            ->call('choose', $this->cashIn->id)->set('number', '1234567890')->call('toAmount')
            ->set('amount', '500')->call('toConfirm')->assertSet('step', 4)
            ->set('contactNumber', '01911000222')->call('afterContact')->assertHasErrors('contactNumber')->assertSet('step', 4)
            ->set('contactNumber', '')->call('afterContact')->assertHasNoErrors()->assertSet('step', 5)
            ->call('back')->set('contactNumber', '1234 567 890')->call('afterContact')->assertSet('contactNumber', '1234567890');
        $this->assertNull(TransactionService::contactFor($product->fresh(), '123'));

        // Rocket-like 12 digits on a mobile-money service.
        $product->update(['category' => 'money_transfer', 'number_length' => 12, 'contact_mode' => null]);
        $this->assertSame('017110000005', TransactionService::numberFor($product->fresh(), '0171-1000-0005'));
        $this->assertNull(TransactionService::numberFor($product->fresh(), '01711000000'));
    }

    public function test_admin_sets_suggested_amounts_and_offers(): void
    {
        $product = $this->cashIn->product;
        $this->assertSame([50.0, 100.0, 500.0, 1000.0], array_column($product->quickAmounts(), 'amount'), 'defaults within min/max');

        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ProductList::class)
            ->call('open', $product->id)
            ->set('quickAmounts', "abc")->call('save')->assertHasErrors('quickAmounts')
            ->set('quickAmounts', "500\n৳1,000\n49 | 1GB · 7 দিন")->call('save')->assertHasNoErrors();

        $product->refresh();
        $this->assertSame([['amount' => 500.0, 'label' => null], ['amount' => 1000.0, 'label' => null], ['amount' => 49.0, 'label' => '1GB · 7 দিন']], $product->quickAmounts());
        $this->assertSame("500\n1000\n49 | 1GB · 7 দিন", $product->quickAmountsText());

        $customer = User::factory()->create();
        $customer->assignRole('customer');
        $customer->panels()->attach(4);
        Livewire::actingAs($customer)->test(Panel::class)
            ->call('choose', $this->cashIn->id)->set('number', '01811222333')->call('toAmount')
            ->assertSee('1GB · 7 দিন')->assertDontSee('৳50<');
    }

    public function test_ported_number_can_be_recharged_on_the_operator_tile(): void
    {
        // GP recharge tile; 01684… has an Airtel prefix but was ported to GP (MNP).
        $recharge = Product::where('code', 'mobile_recharge')->sole();
        $this->cashIn->update(['product_id' => $recharge->id, 'operators' => ['gp']]);

        $tx = $this->request(50, '01684285963');
        $this->assertSame('gp', $tx->operator, 'from the tile, not the prefix');

        $tx = $this->service()->send($tx, $this->admin, '1234', 'paid');
        $this->assertNotNull($tx->job_msg_id, 'dispatched to the GP SIM');
    }

    public function test_customer_request_appears_on_the_pos_and_admin_sends_it(): void
    {
        $customer = User::factory()->create();
        $customer->assignRole('customer');
        $customer->panels()->attach(4);

        Livewire::actingAs($customer)->test(Panel::class)
            ->call('submit')->assertHasErrors(['actionId', 'number', 'amount'])
            ->call('choose', $this->cashIn->id)->assertSet('step', 2)
            ->call('toAmount')->assertHasErrors('number')->assertSet('step', 2)
            ->set('number', '01811222333')->call('toAmount')->assertSet('step', 3)
            ->call('toConfirm')->assertHasErrors('amount')
            ->set('amount', '500')->call('toConfirm')->assertSet('step', 5)->assertSee('01811 222333')
            ->call('back')->assertSet('step', 3)->call('toConfirm')
            ->call('submit')->assertHasNoErrors()->assertSet('step', 1)->assertSet('actionId', null);

        $tx = Transaction::sole();
        $this->assertSame('customer', $tx->channel);
        $this->assertSame(Transaction::REQUESTED, $tx->status);

        Livewire::actingAs($this->admin)->test(Pos::class)->assertSee('01811222333')->assertSee('customer')
            ->call('openAction', $tx->id, 'send')->set('actPayment', 'paid')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame(Transaction::PENDING, $tx->fresh()->status);

        $this->actingAs($customer)->get(route('customer.home'))->assertOk()->assertSee($tx->reference);
        // Customer session is locked to the customer panel: admin URLs bounce back.
        $this->actingAs($customer)->get(route('admin.transactions.pos'))->assertRedirect(route('customer.home'));
    }

    public function test_history_filters_and_action_pin_setup(): void
    {
        $this->service()->send($this->request(500), $this->admin, '1234', 'due');
        $this->request(800, '01611222333');

        Livewire::actingAs($this->admin)->test(History::class, ['payment' => 'due'])->assertSee('01811222333')->assertDontSee('01611222333');
        $this->actingAs($this->admin)->get(route('admin.transactions.history'))->assertOk();

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->set('pinPassword', 'wrong')->set('pinNew', '5678')->set('pinConfirm', '5678')->call('savePin')->assertHasErrors('pinPassword')
            ->set('pinPassword', 'secret-pass')->call('savePin')->assertHasNoErrors();
        app(ActionPin::class)->verify($this->admin->fresh(), '5678');
        $this->assertTrue(true);
    }

    // ── What the customer pays (service charge) ─────────────────────────

    public function test_charge_rules_suggest_the_bill(): void
    {
        $p = new Product(['charge_rules' => Product::parseChargeRules("* | 0\n499 | 10")]);
        $this->assertSame(310.0, $p->chargeFor(300));
        $this->assertSame(509.0, $p->chargeFor(499));
        $this->assertSame(500.0, $p->chargeFor(500));

        $recharge = new Product(['charge_rules' => Product::parseChargeRules('round 5')]);
        $this->assertSame(200.0, $recharge->chargeFor(199));
        $this->assertSame(200.0, $recharge->chargeFor(200));

        $dpdc = new Product(['charge_rules' => Product::parseChargeRules("* | 1%\nround 1")]);
        $this->assertSame(1247.0, $dpdc->chargeFor(1234));

        $this->assertSame(250.0, (new Product())->chargeFor(250), 'no rules: the amount');
        $this->assertNull(Product::parseChargeRules(''));
        $this->assertSame("499 | 10\n* | 0", (new Product(['charge_rules' => Product::parseChargeRules("* | 0\n499 | 10")]))->chargeRulesText());

        $this->expectException(\InvalidArgumentException::class);
        Product::parseChargeRules('ten taka');
    }

    public function test_admin_sets_charge_rules_on_a_service(): void
    {
        $product = Product::where('code', 'cash_in')->sole();

        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ProductList::class)
            ->call('open', $product->id)
            ->set('chargeRules', 'abc')->call('save')->assertHasErrors('chargeRules')
            ->set('chargeRules', "499 | 10\n* | 0")->call('save')->assertHasNoErrors();

        $this->assertSame(310.0, $product->fresh()->chargeFor(300));
    }

    public function test_send_records_what_the_customer_paid_and_the_profit(): void
    {
        Product::where('code', 'cash_in')->update(['charge_rules' => Product::parseChargeRules("499 | 10\n* | 0")]);

        // Suggested in the send box; staff take ৳5 less.
        $tx = $this->request(300);
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSet('actCharged', '310')->assertSee('Customer pays')
            ->set('actCharged', '305')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame('305.00', $tx->fresh()->charged);
        $this->assertSame(5.0, $tx->fresh()->serviceCharge());

        // Not given (API / old screens): the rules decide.
        $tx2 = $this->service()->send($this->request(200, '01811222444'), $this->admin, '1234', 'due');
        $this->assertSame('210.00', $tx2->charged);

        // Profit = service charge + commission; due counts the bill.
        $tx2->update(['commission' => 0.82, 'status' => Transaction::SUCCESSFUL, 'completed_at' => now()]);
        $this->assertSame(10.82, $tx2->fresh()->profit());
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->assertViewHas('stats', fn ($s) => $s['due'] === 210.0 && $s['charges'] === 10.0)
            ->call('openDetail', $tx2->id)->assertSee('Customer paid')->assertSee('৳10.82');
    }

    // ── Fees, money to our personal number, no-SMS entries ──────────────

    public function test_balance_change_splits_into_commission_and_fee(): void
    {
        // Personal → agent cashout ৳1000, SMS says Fee Tk 18.50.
        $this->assertSame([null, 18.5], Transaction::splitChange(5000, 3981.5, 1000, '-', 18.5));
        // Cash in from our agent account: ৳2.05 commission, "Fee Tk 0.00".
        $this->assertSame([2.05, null], Transaction::splitChange(5000, 4502.05, 500, '-', 0.0));
        // Send money, SMS without a fee: the balance shows ৳5 more went.
        $this->assertSame([null, 5.0], Transaction::splitChange(5000, 3995, 1000, '-'));
        // No balance, no SMS (wallet app): the action's usual fee.
        $this->assertSame([null, 18.5], Transaction::splitChange(null, null, 1000, '-', null, null, 18.5));
        // Agent cash out received: commission in the balance.
        $this->assertSame([4.1, null], Transaction::splitChange(5000, 6004.1, 1000, '+', 0.0));
    }

    public function test_agent_cashout_fee_comes_off_the_profit(): void
    {
        // Customer: "cash out ৳1000 to this agent number", pays us ৳1020; bKash takes ৳18.50 from our personal.
        $this->bkash->update(['account_kind' => 'personal']);
        $action = $this->agentCashoutAction();
        $action->update(['account_kind' => 'personal']);
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openActions', $action->service_id)->call('editAction', $action->id)
            ->set('actionFeeRules', 'lots')->call('saveAction')->assertHasErrors('actionFeeRules')
            ->set('actionFeeRules', '* | 1.85%')->call('saveAction')->assertHasNoErrors();
        $this->assertSame(18.5, $action->fresh()->expectedFee(1000));

        $tx = $this->service()->createRequest(['service_action_id' => $action->id, 'number' => '01911000444', 'amount' => 1000, 'account_type' => 'agent'], $this->admin);
        $tx = $this->service()->send($tx, $this->admin, '1234', 'paid', 1020);

        // The phone did it and reported the balance: 5000 − 1000 − 18.50.
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'success', 'balance' => 3981.50]);
        $tx->refresh();
        $this->assertSame(Transaction::SUCCESSFUL, $tx->status);
        $this->assertSame('18.50', $tx->fee);
        $this->assertNull($tx->commission);
        $this->assertSame(1.5, $tx->profit(), '20 charge − 18.50 fee');

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->assertViewHas('stats', fn ($s) => $s['fees'] === 18.5 && $s['profit'] === 1.5)
            ->call('openDetail', $tx->id)->assertSee('Fee (wallet took)')->assertSee('৳1.50');
    }

    public function test_fee_can_be_zero_for_one_transaction(): void
    {
        // bKash offer (first ones free, priyo number): staff tap "Free" when sending.
        $action = $this->agentCashoutAction();
        $action->update(['fee_rules' => \App\Support\MoneyRules::parse('* | 1.85%')]);
        $tx = $this->service()->createRequest(['service_action_id' => $action->id, 'number' => '01911000444', 'amount' => 1000, 'account_type' => 'agent'], $this->admin);

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSet('actFee', '18.50')->assertSee('Fee we pay')
            ->set('actFee', '0')->set('actCharged', '1020')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame('0.00', $tx->fresh()->fee);

        // No balance / SMS: staff's 0 stands, not the rule's 18.50.
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'success']);
        $this->assertSame('0.00', $tx->fresh()->fee);
        $this->assertSame(20.0, $tx->fresh()->profit());

        // Another one: the balance shows the offer did NOT apply — the real fee wins over the guess.
        $tx2 = $this->service()->createRequest(['service_action_id' => $action->id, 'number' => '01911000445', 'amount' => 1000, 'account_type' => 'agent'], $this->admin);
        $tx2 = $this->service()->send($tx2, $this->admin, '1234', 'paid', 1020, 0.0);
        $this->service()->applyResult($this->phone, ['transaction' => $tx2->reference, 'status' => 'success', 'balance' => (float) $tx2->balance_before - 1018.50]);
        $this->assertSame('18.50', $tx2->fresh()->fee);

        // Staff correct it afterwards (offer after all): final.
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx2->id, 'fee')->assertSet('actFee', '18.50')
            ->set('actFee', '0')->set('actNote', 'priyo number')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors()
            ->call('openDetail', $tx2->id)->assertSee('Free · set by hand');
        $this->assertTrue($tx2->fresh()->fee_manual);
        $this->assertSame(20.0, $tx2->fresh()->profit());
        $this->assertStringContainsString('priyo number', $tx2->events()->reorder()->latest('id')->first()->note);
    }

    public function test_no_balance_and_no_sms_uses_the_usual_fee(): void
    {
        $action = $this->agentCashoutAction();
        $action->update(['fee_rules' => \App\Support\MoneyRules::parse('* | 1.85%')]);
        $tx = $this->service()->createRequest(['service_action_id' => $action->id, 'number' => '01911000444', 'amount' => 1000, 'account_type' => 'agent'], $this->admin);
        $tx = $this->service()->send($tx, $this->admin, '1234', 'paid', 1020);

        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'success']);
        $this->assertSame('18.50', $tx->fresh()->fee);
    }

    public function test_money_sent_to_our_personal_number_is_paid_out_minus_our_cost(): void
    {
        // No agent SIM: the customer sends ৳1000 to our personal bKash, we keep ৳15 per ৳1000.
        $this->bkash->update(['account_kind' => 'personal']);
        Product::where('code', 'send_money_received')->update(['charge_rules' => \App\Support\MoneyRules::parse('* | 1.5%')]);

        $sms = $this->bkashSms('bKash', 'You have received Tk 1,000.00 from 01911000333. Fee Tk 0.00. Balance Tk 6,000.00. TrxID SMR90001 at 09/12/2026 11:00');
        $tx = Transaction::cashOuts()->sole();
        $this->assertSame('bkpsr', $sms->smsRule->code);
        $this->assertSame('send_money_received', $tx->product->code);
        $this->assertNull($sms->flag);

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'settle')->assertSet('actCharged', '985')->assertSee('Cash to give the customer')
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();

        $tx->refresh();
        $this->assertSame(Transaction::SETTLED, $tx->status);
        $this->assertSame('985.00', $tx->charged);
        $this->assertSame(15.0, $tx->serviceCharge());
        $this->assertSame(15.0, $tx->profit());
    }

    public function test_money_in_without_sms_is_added_by_hand_and_the_late_sms_joins_it(): void
    {
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openMoneyIn')->assertSet('miAccountId', (string) $this->bkash->id)
            ->set('miAmount', '1,000')->set('miNumber', '01911000555')->set('miPin', '0000')->call('saveMoneyIn')->assertHasErrors('miPin')
            ->set('miPin', '1234')->call('saveMoneyIn')->assertHasNoErrors()->assertSet('miModal', false);

        $tx = Transaction::cashOuts()->sole();
        $this->assertTrue($tx->manual);
        $this->assertSame(Transaction::UNSETTLED, $tx->status);
        $this->assertSame('6000.00', $this->bkash->fresh()->balance, 'our balance moves with it');

        // The SMS comes after all: same entry, not a second one, and not doubtful.
        $sms = $this->bkashSms('bKash', 'Cash Out Tk 1,000.00 from 01911000555 successful. Fee Tk 0.00. Balance Tk 6,004.10. TrxID LATE0001 at 09/12/2026 11:05');
        $this->assertSame(1, Transaction::cashOuts()->count());
        $tx->refresh();
        $this->assertSame('LATE0001', $tx->trx_id);
        $this->assertSame($sms->id, $tx->phone_sms_id);
        $this->assertSame('4.10', $tx->commission);
        $this->assertFalse($tx->needsCheck());
        $this->assertSame('6004.10', $this->bkash->fresh()->balance);
    }

    public function test_done_on_the_wallet_app_by_hand(): void
    {
        $this->cashIn->update(['fee_rules' => \App\Support\MoneyRules::parse('* | 0')]);
        $tx = $this->request(500);

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->call('switchToDone')->assertSet('actType', 'done')
            ->set('actCharged', '510')->set('actAccountId', (string) $this->bkash->id)->set('actTrx', 'app12345')
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();

        $tx->refresh();
        $this->assertSame(Transaction::SUCCESSFUL, $tx->status);
        $this->assertTrue($tx->manual);
        $this->assertSame('APP12345', $tx->trx_id);
        $this->assertSame('510.00', $tx->charged);
        $this->assertSame('4500.00', $this->bkash->fresh()->balance);
        $this->assertNull($tx->job_msg_id, 'no phone job');
    }

    public function test_staff_set_the_balance_by_hand(): void
    {
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openDrawer', 'balance')->assertSeeHtml('wire:click="openBalance(' . $this->bkash->id . ')"')
            ->call('openBalance', $this->bkash->id)->assertSet('balValue', '5000')
            ->set('balValue', '7,777.50')->set('balPin', '1234')->call('saveBalance')->assertHasNoErrors();

        $this->assertSame('7777.50', $this->bkash->fresh()->balance);
        $this->assertSame('manual', $this->bkash->fresh()->balance_source);
    }

    // ── Edit a request ──────────────────────────────────────────────────

    protected function agentCashoutAction(): ServiceAction
    {
        $wallet = Service::where('code', 'bkash')->sole();

        return ServiceAction::create([
            'service_id' => $wallet->id, 'product_id' => Product::where('code', 'bkash_agent_cashout')->value('id'),
            'code' => 'agent_cashout', 'name' => 'Agent cashout', 'ussd_code' => '*247#',
            'steps' => [['action' => 'dial', 'value' => '*247#']], 'rules' => [], 'requires_pin' => true,
        ]);
    }

    public function test_staff_fix_a_wrong_service_number_and_amount_before_sending(): void
    {
        // Customer picked "bKash Agent Cashout" but gave a personal number: staff make it a Cash in.
        $agentCashout = $this->agentCashoutAction();
        $tx = $this->service()->createRequest(['service_action_id' => $agentCashout->id, 'number' => '01811222333', 'amount' => 1000, 'account_type' => 'agent'], null, 'customer');

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->assertSeeHtml('wire:click="openEdit(' . $tx->id . ')"')
            ->call('openEdit', $tx->id)->assertSet('editModal', true)->assertSet('editNumber', '01811222333')
            ->set('editActionId', (string) $this->cashIn->id)
            ->set('editNumber', '01811222444')->set('editAmount', '1200')->set('editCustomerName', 'Rahim')
            ->call('saveEdit')->assertHasNoErrors()->assertSet('editModal', false);

        $tx->refresh();
        $this->assertSame($this->cashIn->id, $tx->service_action_id);
        $this->assertSame(Product::where('code', 'cash_in')->value('id'), $tx->product_id);
        $this->assertSame('01811222444', $tx->customer_number);
        $this->assertSame('1200.00', $tx->amount);
        $this->assertSame('Rahim', $tx->customer_name);
        $this->assertSame(Transaction::REQUESTED, $tx->status);

        $note = $tx->events()->reorder()->latest('id')->first()->note;
        $this->assertStringContainsString('number 01811222333 → 01811222444', $note);
        $this->assertStringContainsString('amount ৳1,000.00 → ৳1,200.00', $note);
    }

    public function test_edit_checks_the_number_and_needs_the_pin_once_sent(): void
    {
        $tx = $this->request(500);

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openEdit', $tx->id)->set('editNumber', '0181')->call('saveEdit')->assertHasErrors('editPin');
        $this->assertSame('01811222333', $tx->fresh()->customer_number);

        // Sent, but no phone was ready yet: still editable, with the PIN.
        $this->live([]);
        $tx = $this->service()->send($tx, $this->admin, '1234', 'paid');
        $this->assertNull($tx->job_msg_id);

        try {
            $this->service()->updateRequest($tx, ['service_action_id' => $this->cashIn->id, 'number' => '01811222999', 'amount' => 500], $this->admin, null);
            $this->fail('edited a sent request without the PIN');
        } catch (\App\Services\Transactions\TransactionException) {
        }
        $this->service()->updateRequest($tx, ['service_action_id' => $this->cashIn->id, 'number' => '01811222999', 'amount' => 500], $this->admin, '1234');
        $this->assertSame('01811222999', $tx->fresh()->customer_number);
    }

    public function test_a_request_a_phone_already_has_cannot_be_edited(): void
    {
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $this->assertNotNull($tx->job_msg_id);
        $this->assertFalse(TransactionService::editable($tx));

        $this->expectException(\App\Services\Transactions\TransactionException::class);
        $this->service()->updateRequest($tx, ['service_action_id' => $this->cashIn->id, 'number' => '01811222999', 'amount' => 500], $this->admin, '1234');
    }

    public function test_staff_choose_which_sim_runs_it(): void
    {
        // A second bKash account on SIM 2 with less money: auto would pick SIM 1.
        $sim2 = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 2, 'msisdn' => '+8801711000002', 'reported_msisdn' => '+8801711000002',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);
        $second = AgentSimService::create(['agent_sim_id' => $sim2->id, 'service_id' => $this->bkash->service_id, 'pin' => '54321', 'is_active' => true, 'balance' => 2000]);

        $tx = $this->request(500);
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openEdit', $tx->id)
            ->assertSee('Auto — best ready SIM')->assertSee('Counter · SIM 2')
            ->set('editAccountId', (string) $second->id)->call('saveEdit')->assertHasNoErrors();
        $this->assertSame($second->id, $tx->fresh()->preferred_account_id);

        $sent = $this->service()->send($tx->fresh(), $this->admin, '1234', 'paid');
        $this->assertSame($second->id, $sent->agent_sim_service_id);
        $this->assertSame(2, $sent->slot);

        // A SIM of another wallet is refused.
        $nagadSim = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 3, 'msisdn' => '+8801711000003', 'is_active' => true]);
        $nagad = AgentSimService::create(['agent_sim_id' => $nagadSim->id, 'service_id' => Service::where('code', 'nagad')->value('id'), 'is_active' => true]);
        $this->expectException(\App\Services\Transactions\TransactionException::class);
        $this->service()->updateRequest($this->request(100), ['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 100, 'preferred_account_id' => $nagad->id], $this->admin);
    }

    // ── SMS guard (fake wallet SMS) ─────────────────────────────────────

    protected function bkashSms(string $from, string $body, array $extra = []): \App\Models\PhoneSms
    {
        return app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => $from, 'received_at' => now()->timestamp, 'body' => $body] + $extra)['sms']->fresh();
    }

    public function test_lookalike_senders_are_blocked_as_fake(): void
    {
        $body = 'Cash Out Tk 2,000.00 from 01911000777 successful. Balance Tk 7,008.20. TrxID FAKE%d at 09/12/2026 10:00';
        $senders = ['BKASH', 'bkash', 'bKash.', 'bKash-BD', "b\u{041A}ash", "bKa\u{200B}sh", '+8801812345678', '01812345678', '+16216'];

        foreach ($senders as $i => $from) {
            $sms = $this->bkashSms($from, sprintf($body, $i));
            $this->assertSame('spoof', $sms->outcome, "sender {$from}");
            $this->assertSame('spoof', $sms->flag);
            $this->assertNotEmpty($sms->flag_reason);
        }

        $this->assertSame(0, Transaction::count(), 'no cash out from a fake sender');
        $this->assertSame('5000.00', $this->bkash->fresh()->balance, 'fake balance never stored');
        $this->assertGreaterThan(0, $this->admin->notifications()->count(), 'staff are alerted');
    }

    public function test_ordinary_sms_from_people_is_not_flagged(): void
    {
        $this->assertNull($this->bkashSms('01812345678', 'bhai ami 10 minute e ashchi')->outcome);
        $this->assertNull($this->bkashSms('GP', 'Your internet pack expires today. Dial *121#')->outcome);
        $this->assertSame(0, \App\Models\PhoneSms::whereNotNull('flag')->count());
    }

    public function test_guard_folds_lookalike_letters(): void
    {
        $this->assertSame('bkash', \App\Services\Transactions\SmsGuard::fold("b\u{041A}\u{0430}sh"));
        $this->assertSame('bkash', \App\Services\Transactions\SmsGuard::fold("bKa\u{200B}sh "));
        $this->assertTrue(\App\Services\Transactions\SmsGuard::isPersonalNumber('+880 1812-345678'));
        $this->assertFalse(\App\Services\Transactions\SmsGuard::isPersonalNumber('16216'));
    }

    public function test_cash_out_whose_balance_does_not_add_up_waits_for_a_check(): void
    {
        // Perfect sender, but 5000 + 1000 is not 9000: a scammer can't know our balance.
        $sms = $this->bkashSms('bKash', 'Cash Out Tk 1,000.00 from 01911000222 successful. Fee Tk 0.00. Balance Tk 9,000.00. TrxID GUARD1 at 09/12/2026 10:05');
        $tx = Transaction::cashOuts()->sole();

        $this->assertSame('suspicious', $sms->flag);
        $this->assertStringContainsString("doesn't add up", $tx->flag_reason);
        $this->assertTrue($tx->needsCheck());
        $this->assertSame('5000.00', $this->bkash->fresh()->balance, 'our balance is kept');

        // Can't be settled until checked.
        try {
            $this->service()->settle($tx, $this->admin, '1234');
            $this->fail('settled a doubtful cash out');
        } catch (\App\Services\Transactions\TransactionException) {
        }

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->assertSee("Don't pay yet.", false)->assertSee('Genuine')
            ->call('openAction', $tx->id, 'verify')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();

        $tx->refresh();
        $this->assertFalse($tx->needsCheck());
        $this->assertSame($this->admin->id, $tx->verified_by);
        $this->assertSame('9000.00', $this->bkash->fresh()->balance, 'checked on *247#: the SMS balance is right after all');
        $this->service()->settle($tx, $this->admin, '1234');
        $this->assertSame(Transaction::SETTLED, $tx->fresh()->status);
    }

    public function test_money_between_our_own_sims_is_money_in_with_no_cash_given(): void
    {
        // Our SIM 01711000001 sends ৳100 to our other SIM 01711000099 (its stored balance is out of date).
        [$phone2, $account2] = $this->secondPhone(4000);
        $tx = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01711000099', 'amount' => 100,
            'preferred_account_id' => $this->bkash->id], $this->admin);
        $tx = $this->service()->send($tx, $this->admin, '1234', 'paid');
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'successful', 'response' => 'Send Money successful', 'trx_id' => 'OWNTRX1']);
        $drawer = \App\Models\CashEntry::count();

        $received = fn (string $trx, float $amount, string $balance, string $from = '01711000001') => app(IncomingSms::class)->record($phone2, ['slot' => 1, 'from' => 'bKash',
            'received_at' => now()->timestamp,
            'body' => "You have received Tk {$amount}.00 from {$from}. Fee Tk 0.00. Balance Tk {$balance}. TrxID {$trx} at 16/12/2026 00:18"])['sms']->fresh();

        $sms = $received('OWNTRX1', 100, '1,068.63');
        $this->assertSame('own_transfer', $sms->outcome);
        $this->assertNull($sms->flag, 'our own send money proves it');
        $in = Transaction::cashOuts()->sole();
        $this->assertSame(Transaction::SETTLED, $in->status, 'nothing to settle: nobody is paid');
        $this->assertSame('+', $in->direction);
        $this->assertSame('100.00', $in->amount);
        $this->assertSame($account2->id, $in->agent_sim_service_id);
        $this->assertSame('send_money_received', $in->product->code);
        $this->assertNull($in->charged);
        $this->assertNull($in->shop_id);
        $this->assertStringContainsString('From our own SIM', $in->status_reason);
        $this->assertSame($drawer, \App\Models\CashEntry::count(), 'the cash drawer does not move');
        $this->assertSame('1068.63', $account2->fresh()->balance, 'its balance is the real one');
        $this->assertStringContainsString('Received on our own SIM', $tx->fresh()->events->last()->note);

        // Seen again: nothing new.
        $received('OWNTRX1', 100, '1,068.63');
        $this->assertSame(1, Transaction::cashOuts()->count());
        $this->assertSame(1, $tx->fresh()->events->filter(fn ($e) => str_contains((string) $e->note, 'own SIM'))->count());

        // From our SIM but no send money of ours for it: recorded too, but its balance is not trusted.
        $sms = $received('OWNTRX2', 5, '9,999.00');
        $this->assertSame('own_transfer', $sms->outcome);
        $this->assertSame('suspicious', $sms->flag);
        $this->assertSame(Transaction::SETTLED, Transaction::where('trx_id', 'OWNTRX2')->value('status'));
        $this->assertSame('1068.63', $account2->fresh()->balance);
        $this->assertSame(0, Transaction::cashOuts()->where('status', Transaction::UNSETTLED)->count());

        // A customer's number is still a cash out to settle.
        $received('CUSTTRX1', 100, '1,168.63', '01911000555');
        $this->assertSame(1, Transaction::cashOuts()->where('status', Transaction::UNSETTLED)->count());
    }

    public function test_a_wallet_sim_we_no_longer_have_is_removed_keeping_its_history_and_can_come_back(): void
    {
        [$phone2, $account2] = $this->secondPhone(0);   // our other SIM: 01711000099
        $old = $this->service()->send($this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01711000099', 'amount' => 100,
            'preferred_account_id' => $this->bkash->id], $this->admin), $this->admin, '1234', 'paid');
        $this->assertSame(Transaction::PAY_TRANSFER, $old->payment_status, 'ours then: an own transfer');
        // It ran a job itself: it has history of its own.
        $ran = Transaction::forceCreate(['reference' => 'RAN2', 'kind' => 'request', 'direction' => '-', 'status' => Transaction::SUCCESSFUL,
            'product_id' => $this->cashIn->product_id, 'service_id' => $this->bkash->service_id, 'customer_number' => '01911000555', 'amount' => 50,
            'agent_sim_service_id' => $account2->id]);

        // Given away: removed, not deleted (it has history).
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Agents\AgentDetail::class, ['agent' => $phone2])
            ->call('removeAssignment', $account2->id)->assertHasNoErrors();
        $gone = AgentSimService::withRemoved()->find($account2->id);
        $this->assertNotNull($gone->removed_at);
        $this->assertNull($gone->pin, 'its PIN is dropped');
        $this->assertFalse($gone->is_active);
        $this->assertNull(AgentSimService::find($account2->id), 'not in any list, the router or balances');
        $this->assertNull(AgentSimService::ownByNumber($this->bkash->service_id, '01711000099'), 'no longer our own number');
        $this->assertSame(Transaction::PAY_TRANSFER, $old->fresh()->payment_status, 'old history stays as it was');
        $this->assertSame($account2->id, $ran->fresh()->agent_sim_service_id, 'its jobs still point at it');
        $this->assertSame($account2->id, $ran->fresh()->account?->id, 'and show it');

        // Now a customer's number: a normal sale.
        $sale = $this->service()->send($this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01711000099', 'amount' => 100,
            'preferred_account_id' => $this->bkash->id], $this->admin), $this->admin, '1234', 'paid', 110);
        $this->assertSame(Transaction::PAY_PAID, $sale->payment_status);

        // The SIM came back: Add back, then set the PIN and turn it on.
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Agents\AgentDetail::class, ['agent' => $phone2])
            ->call('addBackAssignment', $account2->id)->assertSet('assignmentId', $account2->id);
        $this->assertNull($account2->fresh()->removed_at);
        $this->assertNotNull(AgentSimService::ownByNumber($this->bkash->service_id, '01711000099'), 'ours again');

        // A wallet added by mistake (no history) is simply deleted.
        $spare = AgentSimService::create(['agent_sim_id' => $account2->agent_sim_id, 'service_id' => $this->nagadServiceId(), 'is_active' => true]);
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Agents\AgentDetail::class, ['agent' => $phone2])
            ->call('removeAssignment', $spare->id);
        $this->assertNull(AgentSimService::withRemoved()->find($spare->id));
    }

    protected function nagadServiceId(): int
    {
        return \App\Models\Service::firstOrCreate(['code' => 'nagad_test'], ['name' => 'Nagad test', 'is_active' => true])->id;
    }

    public function test_send_to_our_own_sim_is_an_own_transfer_not_a_sale(): void
    {
        [, $account2] = $this->secondPhone(9000);   // our other SIM: 01711000099, the richest
        $drawer = fn () => round((float) \App\Models\CashEntry::sum('amount'), 2);

        // POS: the dialog knows it is our own SIM and asks for no payment.
        $tx = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01711000099', 'amount' => 100,
            'preferred_account_id' => $this->bkash->id], $this->admin);
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSet('actPayment', 'transfer')
            ->assertSee('Own transfer')->assertDontSee('Customer pays')
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $tx->refresh();
        $this->assertSame(Transaction::PAY_TRANSFER, $tx->payment_status);
        $this->assertNull($tx->charged);
        $this->assertNull($tx->profile_id);
        $this->assertSame($this->bkash->id, $tx->agent_sim_service_id, 'never sent from the SIM it goes to');
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'successful', 'response' => 'Send Money successful', 'trx_id' => 'OWNSEND1']);
        $this->assertSame(0.0, $drawer(), 'not a sale: the drawer does not move');

        // "Paid" from anywhere else is turned into an own transfer too.
        $tx2 = $this->service()->send($this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '+8801711000099', 'amount' => 100,
            'preferred_account_id' => $this->bkash->id], $this->admin), $this->admin, '1234', 'paid', 110);
        $this->assertSame(Transaction::PAY_TRANSFER, $tx2->payment_status);
        $this->assertSame(0.0, $drawer());

        // Staff can't choose the SIM it goes to.
        $tx3 = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01711000099', 'amount' => 100], $this->admin);
        try {
            $this->service()->updateRequest($tx3, ['service_action_id' => $this->cashIn->id, 'number' => '01711000099', 'amount' => 100, 'preferred_account_id' => $account2->id], $this->admin);
            $this->fail('chose the receiving SIM');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('the number it goes to', $e->getMessage());
        }

        // A customer's number can't be called an own transfer.
        $this->expectException(TransactionException::class);
        $this->service()->send($this->request(100), $this->admin, '1234', 'transfer');
    }

    public function test_send_and_send_again_choose_auto_or_a_sim(): void
    {
        [, $account2] = $this->secondPhone(9000);   // Auto would pick this one (most room)
        $tx = $this->request(100);

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSet('actRunOn', '')
            ->assertSee('Run on')->assertSee('Auto — best ready SIM')
            ->set('actRunOn', (string) $this->bkash->id)->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $tx->refresh();
        $this->assertSame($this->bkash->id, $tx->preferred_account_id);
        $this->assertSame($this->bkash->id, $tx->agent_sim_service_id, 'the chosen SIM');

        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'failed', 'response' => 'Network busy']);

        // Send again: the last choice is shown, Auto can be picked now.
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'retry')->assertSet('actRunOn', (string) $this->bkash->id)->assertSee('Run on')
            ->set('actRunOn', '')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $tx->refresh();
        $this->assertNull($tx->preferred_account_id);
        $this->assertSame($account2->id, $tx->agent_sim_service_id, 'Auto: the best ready SIM');
        $this->assertTrue($tx->events->contains(fn ($e) => str_contains((string) $e->note, 'Run on:')));

        // To our own SIM: that SIM shows why it can't, and can't be chosen.
        $own = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01711000099', 'amount' => 100], $this->admin);
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $own->id, 'send')->assertSee('It is the number we send to')
            ->set('actRunOn', (string) $account2->id)->set('actPin', '1234')->call('confirmAction')
            ->assertHasErrors();
        $this->assertSame(Transaction::REQUESTED, $own->fresh()->status);
    }

    public function test_old_sends_to_our_own_sims_leave_the_cash_drawer(): void
    {
        $this->secondPhone();
        $drawer = fn () => round((float) \App\Models\CashEntry::sum('amount'), 2);
        $tx = $this->service()->send($this->request(100), $this->admin, '1234', 'paid', 100);
        $this->service()->applyResult($this->phone, ['transaction' => $tx->reference, 'status' => 'successful', 'response' => 'ok', 'trx_id' => 'OLDSEND1']);
        $other = $this->service()->send($this->request(200), $this->admin, '1234', 'paid', 200);
        $this->assertSame(300.0, $drawer());
        // It went to our own SIM (taken as a sale before this was known).
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $tx->id)->update(['customer_number' => '01711000099']);

        (require database_path('migrations/2026_12_16_000003_mark_sends_to_our_own_sims_as_transfers.php'))->up();

        $tx->refresh();
        $this->assertSame(Transaction::PAY_TRANSFER, $tx->payment_status);
        $this->assertNull($tx->charged);
        $this->assertSame(200.0, $drawer(), 'the ৳100 nobody paid goes back out');
        $this->assertStringContainsString('own transfer', \App\Models\CashEntry::latest('id')->value('note'));
        $this->assertSame(Transaction::PAY_PAID, $other->fresh()->payment_status, 'a customer\'s sale stays');
    }

    public function test_old_rows_from_our_own_sims_become_settled_money_in(): void
    {
        [, $account2] = $this->secondPhone(4000);
        $this->bkashSms('bKash', 'You have received Tk 100.00 from 01711000099. Fee Tk 0.00. Balance Tk 1,100.00. TrxID OLDTRX1 at 16/12/2026 00:18');
        $this->bkashSms('bKash', 'Cash Out Tk 500.00 from 01911000222 successful. Fee Tk 0.00. Balance Tk 1,602.00. TrxID OLDTRX2 at 16/12/2026 00:19');
        $late = $this->bkashSms('bKash', 'You have received Tk 50.00 from 01711000099. Fee Tk 0.00. Balance Tk 1,652.00. TrxID OLDTRX3 at 16/12/2026 00:58');
        // The state before: the first two caught as cash outs, the last one marked but with no row.
        Transaction::query()->delete();
        \App\Models\PhoneSms::query()->update(['outcome' => null]);
        foreach (\App\Models\PhoneSms::whereKeyNot($late->id)->orderBy('id')->get() as $sms) {
            $parsed = app(WalletSmsParser::class)->parse($sms->body) + ['balance_before' => 5000];
            $this->service()->createCashOut($parsed, $this->bkash, $this->bkash->service_id, $sms->id, $sms->body, null, 'Balance doesn\'t add up');
        }
        \App\Models\PhoneSms::whereKey($late->id)->update(['outcome' => 'own_transfer']);
        $this->bkash->update(['balance' => 5000, 'balance_updated_at' => now()->subHour()]);

        (require database_path('migrations/2026_12_16_000001_close_cash_outs_from_our_own_sims.php'))->up();
        $this->assertSame(Transaction::CANCELLED, Transaction::where('trx_id', 'OLDTRX1')->value('status'));
        $this->assertSame('1100.00', $this->bkash->fresh()->balance);
        (require database_path('migrations/2026_12_16_000002_record_money_in_from_our_own_sims.php'))->up();

        $own = Transaction::where('trx_id', 'OLDTRX1')->sole();
        $this->assertSame(Transaction::SETTLED, $own->status);
        $this->assertStringContainsString('no cash given', $own->status_reason);
        $this->assertSame('own_transfer', \App\Models\PhoneSms::find($own->phone_sms_id)->outcome);
        $this->assertSame(Transaction::UNSETTLED, Transaction::where('trx_id', 'OLDTRX2')->value('status'), 'a customer\'s stays');
        $backfilled = Transaction::where('trx_id', 'OLDTRX3')->sole();
        $this->assertSame(Transaction::SETTLED, $backfilled->status);
        $this->assertSame($late->id, $backfilled->phone_sms_id);
        $this->assertSame('1100.00', $this->bkash->fresh()->balance, 'balances are left alone');
        $this->assertSame('4000.00', $account2->fresh()->balance);
    }

    public function test_fake_cash_out_is_closed(): void
    {
        $sms = $this->bkashSms('bKash', 'Cash Out Tk 5,000.00 from 01911000999 successful. Fee Tk 0.00. Balance Tk 25,000.00. TrxID GUARD2 at 09/12/2026 10:06');
        $tx = Transaction::cashOuts()->sole();

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'fake')->set('actNote', 'customer ran')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();

        $this->assertSame(Transaction::CANCELLED, $tx->fresh()->status);
        $this->assertSame('fake', $sms->fresh()->flag);
        $this->assertSame(0, Transaction::cashOuts()->where('status', Transaction::UNSETTLED)->count());
    }

    public function test_real_cash_out_is_trusted_and_settles(): void
    {
        $sms = $this->bkashSms('bKash', 'Cash Out Tk 1,000.00 from 01911000222 successful. Fee Tk 0.00. Balance Tk 6,004.10. TrxID GUARD3 at 09/12/2026 10:07');
        $tx = Transaction::cashOuts()->sole();

        $this->assertNull($sms->flag);
        $this->assertFalse($tx->needsCheck());
        $this->assertSame('6004.10', $this->bkash->fresh()->balance);
        $this->service()->settle($tx, $this->admin, '1234');
        $this->assertSame(Transaction::SETTLED, $tx->fresh()->status);
    }

    public function test_confirm_sms_with_a_wrong_balance_confirms_nothing(): void
    {
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $sms = $this->bkashSms('bKash', 'Cash In Tk 500.00 to 01811222333 successful. Fee Tk 0.00. Balance Tk 12,000.00. TrxID GUARD4 at 09/12/2026 10:08');

        $this->assertSame('suspicious', $sms->outcome);
        $this->assertNotSame(Transaction::SUCCESSFUL, $tx->fresh()->status);
        $this->assertSame('5000.00', $this->bkash->fresh()->balance);
    }

    public function test_new_sms_centre_is_a_warning(): void
    {
        $this->bkashSms('bKash', 'Cash Out Tk 1,000.00 from 01911000222 successful. Balance Tk 6,004.10. TrxID GUARD5 at …', ['smsc' => '+8801700000600']);
        $this->assertSame(['+8801700000600'], $this->bkash->fresh()->settings['smsc'], 'learned from a genuine SMS');

        $this->bkashSms('bKash', 'Cash Out Tk 1,000.00 from 01911000333 successful. Balance Tk 7,008.20. TrxID GUARD6 at …', ['smsc' => '+447700900123']);
        $tx = Transaction::cashOuts()->where('trx_id', 'GUARD6')->sole();
        $this->assertTrue($tx->needsCheck());
        $this->assertStringContainsString('new SMS centre', $tx->flag_reason);
    }

    // ── Customer on settle ──────────────────────────────────────────────

    protected function cashOut(string $from = '01911223344'): Transaction
    {
        // A real one: the balance adds up (+ ৳6.15 commission).
        $balance = number_format((float) $this->bkash->fresh()->balance + 1500 + 6.15, 2);
        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => "Cash Out Tk 1,500.00 from {$from} successful. Balance Tk {$balance}. TrxID CT" . Str::random(6) . ' at …']);

        return Transaction::cashOuts()->latest('id')->first();
    }

    public function test_settle_picks_the_known_customer_by_number(): void
    {
        $type = \App\Models\ProfileType::where('slug', 'customer')->sole();
        $karim = app(\App\Services\ProfileService::class)->create(['first_name' => 'Karim', 'phone' => '01911-223344', 'country_code' => '+880'], [$type->id => []]);
        $tx = $this->cashOut();

        Livewire::actingAs($this->admin)->test(Pos::class, ['tab' => 'cashout'])
            ->call('openAction', $tx->id, 'settle')
            ->assertSet('actProfileId', $karim->id)->assertSee('Karim')
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();

        $tx->refresh();
        $this->assertSame(Transaction::SETTLED, $tx->status);
        $this->assertSame($karim->id, $tx->profile_id);
        $this->assertSame('Karim', $tx->customer_name);
    }

    public function test_settle_searches_or_adds_a_customer(): void
    {
        $type = \App\Models\ProfileType::where('slug', 'customer')->sole();
        $rahim = app(\App\Services\ProfileService::class)->create(['first_name' => 'Rahim Uddin', 'phone' => '01700000000'], [$type->id => []]);
        $tx = $this->cashOut('01811999888');

        // Search and pick.
        Livewire::actingAs($this->admin)->test(Pos::class, ['tab' => 'cashout'])
            ->call('openAction', $tx->id, 'settle')->assertSet('actProfileId', null)
            ->set('customerSearch', 'rahim')->assertSee('Rahim Uddin')
            ->call('pickCustomer', $rahim->id)->assertSet('actProfileId', $rahim->id);

        // "+" — add a new one (phone filled from the cash out), it gets selected.
        $page = Livewire::actingAs($this->admin)->test(Pos::class, ['tab' => 'cashout'])
            ->call('openAction', $tx->id, 'settle')
            ->assertSet('newCustomerPhone', '01811999888')
            ->set('customerAdding', true)->set('newCustomerName', 'Selim')
            ->call('saveCustomer')->assertHasNoErrors();

        $selim = \App\Models\Profile::where('display_name', 'Selim')->sole();
        $this->assertTrue(\App\Models\Profile::ofType('customer')->whereKey($selim->id)->exists());
        $this->assertSame('01811999888', $selim->phone);
        $page->assertSet('actProfileId', $selim->id)->assertSet('customerAdding', false)
            ->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $this->assertSame($selim->id, $tx->fresh()->profile_id);

        // Adding the same number again picks the existing customer instead.
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $this->cashOut('01811999888')->id, 'settle')
            ->set('actProfileId', null)->set('customerAdding', true)->set('newCustomerName', 'Selim 2')
            ->call('saveCustomer')->assertHasErrors('newCustomerPhone')->assertSet('actProfileId', $selim->id);
        $this->assertSame(1, \App\Models\Profile::where('phone', '01811999888')->count());
    }

    // ── Customers: numbers + khata ──────────────────────────────────────

    protected function customer(string $name, string $phone): \App\Models\Profile
    {
        $type = \App\Models\ProfileType::where('slug', 'customer')->sole();

        return app(\App\Services\ProfileService::class)->create(['first_name' => $name, 'display_name' => $name, 'phone' => $phone, 'country_code' => '+880'], [$type->id => []]);
    }

    protected function book(): \App\Services\Customers\CustomerBook
    {
        return app(\App\Services\Customers\CustomerBook::class);
    }

    public function test_a_saved_family_number_links_the_request_and_due_goes_to_the_khata(): void
    {
        $karim = $this->customer('Karim', '01911-223344');
        $karim->customerAccounts()->create(['kind' => 'wallet', 'service_id' => $this->cashIn->service_id, 'number' => '01811222333', 'relation' => 'mother', 'account_type' => 'personal']);

        $tx = $this->request(500, '01811222333');
        $this->assertSame($karim->id, $tx->profile_id, "mother's bKash → Karim");
        $this->assertSame('Karim', $tx->customer_name);
        $this->assertSame(0.0, $this->book()->balance($karim), 'nothing owed before it is sent');

        $tx = $this->service()->send($tx, $this->admin, '1234', 'due', 510);
        $this->assertSame(510.0, $this->book()->balance($karim));

        // Failed → the due is reversed; sent again and paid → paid in the khata.
        Transaction::whereKey($tx->id)->update(['status' => Transaction::REVIEW]);   // the phone gave no clear answer
        $tx = $this->service()->resolve($tx->fresh(), $this->admin, '1234', Transaction::FAILED);
        $this->assertSame(0.0, $this->book()->balance($karim));
        $this->assertSame(['due', 'reversal'], $karim->customerEntries()->orderBy('id')->pluck('type')->all());

        $tx2 = $this->service()->send($this->request(300, '01811222333'), $this->admin, '1234', 'due', 300);
        $this->assertSame(300.0, $this->book()->balance($karim));
        $this->service()->markPaid($tx2, $this->admin, '1234');
        $this->assertSame(0.0, $this->book()->balance($karim));
        $this->assertSame('paid', $karim->customerEntries()->latest('id')->value('type'));

        // Own phone (saved as "01911-223344") is theirs too.
        $this->assertSame($karim->id, $this->request(200, '01911223344')->profile_id);
    }

    public function test_a_number_two_customers_share_picks_no_one(): void
    {
        $a = $this->customer('Amin', '01700000001');
        $b = $this->customer('Babul', '01700000002');
        foreach ([$a, $b] as $p) {
            $p->customerAccounts()->create(['kind' => 'mobile', 'number' => '01811222333', 'relation' => 'mother']);
        }
        $this->assertNull($this->request(500, '01811222333')->profile_id);

        // Same kind wins over another kind: Babul's is the bKash one.
        $b->customerAccounts()->where('number', '01811222333')->update(['kind' => 'wallet', 'service_id' => $this->cashIn->service_id]);
        $this->assertSame($b->id, $this->request(500, '01811222333')->profile_id);
    }

    public function test_a_finished_transaction_teaches_the_customers_number(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $tx = $this->request(500, '01811222333');
        $this->assertNull($tx->profile_id);

        // Staff pick him on Send (and the due goes to his khata).
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSet('actProfileId', null)
            ->call('pickCustomer', $karim->id)
            ->set('actPayment', 'due')->set('actCharged', '510')->set('actPin', '1234')
            ->call('confirmAction')->assertHasNoErrors();
        $this->assertSame($karim->id, $tx->fresh()->profile_id);
        $this->assertSame(510.0, $this->book()->balance($karim));
        $this->assertSame(0, $karim->customerAccounts()->count(), 'learnt only when done');

        app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => now()->timestamp,
            'body' => 'Cash In Tk 500.00 to 01811222333 successful. Fee Tk 0.00. Balance Tk 4,500.00. TrxID CINK1 at 07/12/2026 10:06']);
        $this->assertSame(Transaction::SUCCESSFUL, $tx->fresh()->status);

        $acc = $karim->customerAccounts()->sole();
        $this->assertSame(['wallet', '01811222333', $this->cashIn->service_id, 'other', 1], [$acc->kind, $acc->number, $acc->service_id, $acc->relation, $acc->use_count]);

        // Next time it is picked by itself — on the POS too.
        $next = $this->request(700, '01811222333');
        $this->assertSame($karim->id, $next->profile_id);
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $next->id, 'send')->assertSet('actProfileId', $karim->id)->assertSee('Baki');
    }

    public function test_cash_out_from_a_known_wallet_is_linked_and_learnt_on_settle(): void
    {
        $karim = $this->customer('Karim', '01700000009');
        $karim->customerAccounts()->create(['kind' => 'wallet', 'service_id' => $this->bkash->service_id, 'number' => '01911223344', 'relation' => 'self']);

        $tx = $this->cashOut('01911223344');
        $this->assertSame($karim->id, $tx->profile_id);
        $this->service()->settle($tx, $this->admin, '1234');
        $this->assertSame(1, $karim->customerAccounts()->sole()->use_count);
        $this->assertSame(0.0, $this->book()->balance($karim), 'a cash out is no due');
    }

    public function test_a_payment_pays_the_oldest_dues_first_and_keeps_the_rest(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $dues = collect([300, 500, 200])->map(fn ($a) => $this->service()->send(
            $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => $a, 'profile_id' => $karim->id], $this->admin),
            $this->admin, '1234', 'due', (float) $a));
        $this->assertSame(1000.0, $this->book()->balance($karim));

        $r = $this->book()->takePayment($karim, 700, 'cash', null, $this->admin, '1234');
        $this->assertSame([$dues[0]->id], $r['paid']->pluck('id')->all(), '300 paid; 500 waits (only 400 left)');
        $this->assertSame(300.0, $this->book()->balance($karim));
        $this->assertSame(['paid', 'due', 'due'], $dues->map(fn ($t) => $t->fresh()->payment_status)->all());

        // 100 more + the 400 already given = the 500 one.
        $r = $this->book()->takePayment($karim, 100, 'bkash', null, $this->admin, '1234');
        $this->assertSame([$dues[1]->id], $r['paid']->pluck('id')->all());
        $this->assertSame(200.0, $this->book()->balance($karim));
        $this->assertSame('due', $dues[2]->fresh()->payment_status);

        // Paying more than owed leaves an advance.
        $this->book()->takePayment($karim, 250, 'cash', null, $this->admin, '1234');
        $this->assertSame('paid', $dues[2]->fresh()->payment_status);
        $this->assertSame(-50.0, $this->book()->balance($karim));

        $this->expectException(TransactionException::class);
        $this->book()->takePayment($karim, 100, 'cash', null, $this->admin, '0000');
    }

    public function test_editing_the_customer_moves_the_due_to_the_right_khata(): void
    {
        $a = $this->customer('Amin', '01700000001');
        $b = $this->customer('Babul', '01700000002');
        $tx = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 500, 'profile_id' => $a->id], $this->admin);
        $tx = $this->service()->send($tx, $this->admin, '1234', 'due', 500);
        Transaction::whereKey($tx->id)->update(['job_msg_id' => null, 'status' => Transaction::PENDING]);
        $this->assertSame(500.0, $this->book()->balance($a));

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openEdit', $tx->id)->assertSet('actProfileId', $a->id)
            ->call('pickCustomer', $b->id)->set('editPin', '1234')->call('saveEdit')->assertHasNoErrors();

        $this->assertSame($b->id, $tx->fresh()->profile_id);
        $this->assertSame(0.0, $this->book()->balance($a));
        $this->assertSame(500.0, $this->book()->balance($b));
    }

    public function test_customer_pages_find_by_any_number_and_keep_the_khata(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $this->customer('Rahim', '01700000002');
        $this->service()->send($this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 400, 'profile_id' => $karim->id], $this->admin),
            $this->admin, '1234', 'due', 400);

        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Customers\CustomerDetail::class, ['profile' => $karim])
            ->assertSee('They owe us (baki)')->assertSee('৳400.00')
            // DPDC meter, his mother's
            ->call('openAccount')->set('accKind', 'bill')->set('accNumber', '0123-4567-89')
            ->set('accProductId', (string) Product::where('category', 'bill_payment')->value('id'))
            ->set('accRelation', 'mother')->set('accHolder', 'Amena')->call('saveAccount')->assertHasNoErrors()
            ->call('openAccount')->set('accKind', 'mobile')->set('accNumber', '0181122')->call('saveAccount')->assertHasErrors('accNumber')
            // Pays 500: 400 due paid, 100 advance
            ->call('openPay')->assertSet('payAmount', '400')
            ->set('payAmount', '500')->set('payPin', '1234')->call('savePay')->assertHasNoErrors()
            ->assertSee('We owe them (advance)')
            ->call('openEntry', 'adjust')->set('entryAmount', '20')->set('entryPin', '1234')->call('saveEntry')->assertHasErrors('entryPin')
            ->set('entryNote', 'tea')->call('saveEntry')->assertHasNoErrors();

        $this->assertSame('0123456789', $karim->customerAccounts()->sole()->number);
        $this->assertSame(-80.0, $this->book()->balance($karim));

        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Customers\CustomerList::class)
            ->set('search', '456789')->assertSee('Karim')->assertDontSee('Rahim')
            ->set('search', '')->set('show', 'advance')->assertSee('Karim')->assertDontSee('Rahim');

        // The meter picks him on a DPDC request.
        $this->assertSame($karim->id, $this->book()->match('0123456789', Product::where('category', 'bill_payment')->first())?->id);
    }

    // ── Add request: find the number by number, name or nickname ─────────

    public function test_add_request_finds_a_saved_meter_by_nickname_or_owner(): void
    {
        $dpdc = Product::where('code', 'dpdc_prepaid')->sole();
        $action = ServiceAction::create(['service_id' => $this->bkash->service_id, 'product_id' => $dpdc->id, 'code' => 'dpdc', 'name' => 'DPDC',
            'ussd_code' => '*247#', 'steps' => [], 'rules' => [], 'requires_pin' => true]);
        $karim = $this->customer('Karim', '01911223344');
        $karim->customerAccounts()->create(['kind' => 'bill', 'product_id' => $dpdc->id, 'number' => '0123456789', 'relation' => 'brother', 'holder_name' => 'Rasel', 'label' => '1st meter']);
        $karim->customerAccounts()->create(['kind' => 'mobile', 'number' => '01811000000', 'relation' => 'mother']);

        $page = Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $action->id)
            ->set('addNumber', 'rasel')->assertSee('1st meter')->assertSee('0123456789')
            ->assertDontSee('01811000000');   // a phone number is no meter
        $page->set('addNumber', '1st met')->assertSee('0123456789')
            ->set('addNumber', 'karim')->assertSee('0123456789')
            // Enter: the best one is taken
            ->call('submitAdd')->assertHasNoErrors()
            ->assertSet('addStep', 3)->assertSet('addNumber', '0123456789')->assertSet('addProfileId', $karim->id)
            ->assertSet('addCustomerName', 'Karim')->assertSet('addSaveLabel', '1st meter');

        // Part of the number works too; and a click picks it.
        Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $action->id)
            ->set('addNumber', '4567')->call('pickSuggestion', 'a' . $karim->customerAccounts()->where('kind', 'bill')->value('id'))
            ->assertSet('addStep', 3)->assertSet('addProfileId', $karim->id);

        // Nothing like it.
        Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $action->id)
            ->set('addNumber', 'nobody')->call('submitAdd')->assertHasErrors('addNumber')->assertSet('addStep', 2);
    }

    public function test_add_request_shows_numbers_used_before_even_if_not_saved(): void
    {
        $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 750, 'customer_name' => 'Jamal'], $this->admin);
        $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 300], $this->admin);

        $page = Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $this->cashIn->id)
            ->assertSee('Recent')->assertSee('01811222333')               // nothing typed: recent of this service
            ->set('addNumber', 'jamal')->assertSee('01811222333')->assertSee('not saved')->assertSee('Used before · 2×')
            ->set('addNumber', '222333')->assertSee('Jamal');
        $page->call('pickRecent', '01811222333')->assertSet('addStep', 3)->assertSet('addProfileId', null)
            ->assertSee('৳300')->assertSee('৳750');                        // last amounts
    }

    public function test_add_request_saves_the_number_with_a_nickname_and_warns_on_a_twin(): void
    {
        $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811999000', 'amount' => 500], $this->admin);

        Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $this->cashIn->id)
            ->set('addNumber', '01811999000')->call('submitAdd')
            ->set('addAmount', '500')->set('addCustomerName', 'Selim')->call('submitAdd')
            ->assertSet('addStep', 4)->assertSee('Sending twice?')->assertSee('Save this number for')
            ->set('addSaveNumber', true)->set('addSaveLabel', 'Selim er bKash')->set('addSaveRelation', 'self')
            ->set('addSendNow', false)->call('submitAdd')->assertHasNoErrors()->assertSet('addModal', false);

        $selim = \App\Models\Profile::where('display_name', 'Selim')->sole();
        $this->assertSame('01811999000', $selim->phone, 'his own number → primary');
        $acc = $selim->customerAccounts()->sole();
        $this->assertSame(['wallet', '01811999000', 'Selim er bKash', 'self'], [$acc->kind, $acc->number, $acc->label, $acc->relation]);
        $this->assertSame($selim->id, Transaction::latest('id')->first()->profile_id);

        // Found by the nickname next time.
        Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $this->cashIn->id)
            ->set('addNumber', 'selim er')->assertSee('01811999000')
            ->call('submitAdd')->assertSet('addProfileId', $selim->id)->assertSet('addStep', 3);
    }

    // ── Recheck fixes ───────────────────────────────────────────────────

    public function test_a_due_missing_from_the_khata_is_not_paid_for_free(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'due', 500);
        Transaction::whereKey($tx->id)->update(['profile_id' => $karim->id]);   // linked without the hook (older data)
        $this->assertSame(0.0, $this->book()->balance($karim));

        $r = $this->book()->takePayment($karim, 100, 'cash', null, $this->admin, '1234');
        $this->assertTrue($r['paid']->isEmpty(), '100 does not pay a 500 due');
        $this->assertSame('due', $tx->fresh()->payment_status);
        $this->assertSame(400.0, $this->book()->balance($karim));
    }

    public function test_clearing_the_customer_on_send_takes_them_off(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $tx = $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 500, 'profile_id' => $karim->id], $this->admin);

        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSet('actProfileId', $karim->id)
            ->call('clearCustomer')->set('actPayment', 'due')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();

        $this->assertNull($tx->fresh()->profile_id);
        $this->assertSame(0.0, $this->book()->balance($karim));
    }

    public function test_saving_again_keeps_the_relation_and_a_failed_add_leaves_no_customer(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $karim->customerAccounts()->create(['kind' => 'wallet', 'service_id' => $this->cashIn->service_id, 'number' => '01811222333', 'relation' => 'mother']);
        $this->book()->remember($karim, $this->cashIn->product, $this->cashIn->service_id, '01811222333', 'personal', 'self', 'Ma er bKash');
        $acc = $karim->customerAccounts()->sole();
        $this->assertSame(['mother', 'Ma er bKash', 'personal'], [$acc->relation, $acc->label, $acc->account_type]);

        // Saved under Karim but an old request has no customer: shown as Karim's, not "not saved".
        Transaction::query()->delete();
        $this->service()->createRequest(['service_action_id' => $this->cashIn->id, 'number' => '01811222333', 'amount' => 200, 'profile_id' => null, 'customer_name' => 'Amena'], $this->admin);
        Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $this->cashIn->id)
            ->set('addNumber', 'amena')->assertSee('Ma er bKash')->assertDontSee('not saved');

        // New customer + request fail together: no customer left behind.
        $page = Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $this->cashIn->id)
            ->set('addNumber', '01811999000')->call('submitAdd')
            ->set('addAmount', '500')->set('addCustomerName', 'Selim')->call('submitAdd')->assertSet('addStep', 4)
            ->set('addSaveNumber', true)->assertSet('addSaveRelation', 'self')->set('addSendNow', false);
        $this->cashIn->product->update(['is_active' => false]);
        $page->call('submitAdd')->assertHasErrors('addNumber');
        $this->assertFalse(\App\Models\Profile::where('display_name', 'Selim')->exists());
    }

    public function test_typing_another_number_after_a_pick_forgets_that_customer(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $karim->customerAccounts()->create(['kind' => 'wallet', 'service_id' => $this->cashIn->service_id, 'number' => '01811222333', 'relation' => 'mother', 'label' => 'Ma']);

        Livewire::actingAs($this->admin)->test(Pos::class)->call('openAdd', $this->cashIn->id)
            ->set('addNumber', 'karim')->call('submitAdd')->assertHasErrors('addNumber')   // two of his fit: tap one
            ->call('pickSuggestion', 'a' . $karim->customerAccounts()->value('id'))->assertSet('addProfileId', $karim->id)->assertSet('addCustomerName', 'Karim')
            ->call('addBack')->set('addNumber', '01700000000')
            ->assertSet('addProfileId', null)->assertSet('addCustomerName', '')->assertSet('addSaveLabel', '');
    }

    // ── Wallet limits: auto picks the account with balance AND limit left ─

    protected function secondAccount(float $balance = 5000): AgentSimService
    {
        $sim = AgentSim::create(['agent_device_id' => $this->phone->id, 'slot' => 2, 'msisdn' => '+8801711000002', 'reported_msisdn' => '+8801711000002',
            'present_in_device' => true, 'reported_at' => now(), 'match_status' => AgentSim::MATCHED, 'is_active' => true]);

        return AgentSimService::create(['agent_sim_id' => $sim->id, 'service_id' => $this->bkash->service_id, 'pin' => '12345', 'is_active' => true, 'balance' => $balance]);
    }

    /** One finished send from an account (counts on its limits). */
    protected function sentFrom(AgentSimService $account, float $amount, ?\DateTimeInterface $at = null): Transaction
    {
        $tx = $this->request($amount);
        Transaction::whereKey($tx->id)->update(['status' => Transaction::SUCCESSFUL, 'agent_sim_service_id' => $account->id, 'job_msg_id' => (string) Str::uuid(),
            'completed_at' => $at ?? now(), 'sent_at' => $at ?? now()]);

        return $tx->fresh();
    }

    public function test_limit_text_is_read_and_written(): void
    {
        $this->assertSame(['day' => 50000.0, 'month' => 300000.0, 'day_count' => 50, 'month_count' => null],
            \App\Support\LimitRules::parseLine('50,000/day, 3 lakh/month, 50 tx/day'));
        $this->assertSame(['day' => 25000.0, 'month' => null, 'day_count' => null, 'month_count' => 100], \App\Support\LimitRules::parseLine('25k/day · 100 tx/month'));
        $this->assertSame('50000/day, 300000/month, 50 tx/day', \App\Support\LimitRules::line(\App\Support\LimitRules::parseLine('50000/day, 300000/month, 50 tx/day')));
        $this->assertSame(['send_money' => ['day' => 25000.0, 'month' => null, 'day_count' => null, 'month_count' => null], '*' => ['day' => null, 'month' => 300000.0, 'day_count' => null, 'month_count' => null]],
            \App\Support\LimitRules::parse("send_money: 25000/day\n*: 300000/month"));
        $this->assertNull(\App\Support\LimitRules::parseLine(''));
        $this->expectException(\InvalidArgumentException::class);
        \App\Support\LimitRules::parseLine('a lot');
    }

    public function test_auto_skips_an_account_whose_daily_limit_is_used_up(): void
    {
        $this->cashIn->update(['limit_group' => 'send_money', 'limits' => \App\Support\LimitRules::parseLine('2000/day, 10000/month')]);
        $second = $this->secondAccount(3000);
        $router = app(\App\Services\Routing\ServiceRouter::class);
        $product = $this->cashIn->product;

        // Richer SIM 1 first while both have limit.
        $this->assertSame($this->bkash->id, $router->pick($product, 500, null, $this->cashIn->id)['account']->id);

        // SIM 1 sent 1,800 today: 500 more is over 2,000 → SIM 2.
        $this->sentFrom($this->bkash, 1800);
        $c = $router->candidates($product, 500, null, $this->cashIn->id);
        $this->assertSame([$second->id], $c['ready']->pluck('account.id')->all());
        $this->assertStringContainsString('Send money daily limit: ৳200.00 left of ৳2,000.00', implode(' ', $c['blocked']->sole()['reasons']));

        // Yesterday's doesn't count for today, but does for the month.
        Transaction::query()->update(['completed_at' => now()->subDay(), 'sent_at' => now()->subDay()]);
        $this->assertCount(2, $router->candidates($product, 500, null, $this->cashIn->id)['ready']);
        if (now(site_timezone())->day > 1) {
            $this->sentFrom($this->bkash, 8000, now()->subDay());
            $this->assertSame([$second->id], $router->candidates($product, 500, null, $this->cashIn->id)['ready']->pluck('account.id')->all(), '9,800 of 10,000 this month');
        }

        // Failed ones don't count; a dispatch with no SIM left says why.
        Transaction::query()->update(['status' => Transaction::FAILED]);
        $this->assertCount(2, $router->candidates($product, 500, null, $this->cashIn->id)['ready']);
        $second->update(['limits' => ['send_money' => \App\Support\LimitRules::parseLine('100/day')]]);   // this SIM's own lower limit
        $this->bkash->update(['daily_limit' => 300]);                                                    // everything SIM 1 sends
        $tx = $this->service()->send($this->request(500), $this->admin, '1234', 'paid');
        $this->assertNull($tx->fresh()->job_msg_id);
        $this->assertStringContainsString('All daily limit', $tx->fresh()->status_reason);
        $this->assertStringContainsString('Send money daily limit: ৳100.00 left', $tx->fresh()->status_reason);
    }

    public function test_count_limit_and_money_of_running_jobs_and_fee_are_counted(): void
    {
        $this->cashIn->update(['limits' => \App\Support\LimitRules::parseLine('2 tx/day'), 'fee_rules' => \App\Support\MoneyRules::parse('* | 10')]);
        $router = app(\App\Services\Routing\ServiceRouter::class);
        $product = $this->cashIn->product;

        $this->sentFrom($this->bkash, 100);
        $this->assertNotNull($router->pick($product, 100, null, $this->cashIn->id));
        $this->sentFrom($this->bkash, 100);
        $this->assertNull($router->pick($product, 100, null, $this->cashIn->id));
        $this->assertStringContainsString('2 of 2 transactions today', $router->candidates($product, 100, null, $this->cashIn->id)['blocked']->sole()['reasons'][0]);

        // Balance: 5,000 − a running 4,000 job (not in the balance yet) − fee.
        $this->cashIn->update(['limits' => null]);
        $this->bkash->update(['balance_updated_at' => now()->subMinute()]);
        $running = $this->request(4000);
        Transaction::whereKey($running->id)->update(['status' => Transaction::PROCESSING, 'agent_sim_service_id' => $this->bkash->id, 'job_msg_id' => 'm1', 'processing_at' => now(), 'fee' => 10]);
        $this->assertNotNull($router->pick($product, 980, null, $this->cashIn->id), '5000 − 4010 = 990 ≥ 980 + 10');
        $this->assertNull($router->pick($product, 985, null, $this->cashIn->id));
        $this->assertStringContainsString('in jobs running', $router->candidates($product, 985, null, $this->cashIn->id)['blocked']->sole()['reasons'][0]);

        // The phone reported the balance after it ran: not taken twice.
        $this->bkash->update(['balance' => 990, 'balance_updated_at' => now()->addSecond()]);
        $this->assertNotNull($router->pick($product, 980, null, $this->cashIn->id));
    }

    public function test_limits_are_set_on_the_action_and_the_sim_and_shown(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openActions', $this->bkash->service_id)->call('editAction', $this->cashIn->id)
            ->set('actionLimitGroup', 'send_money')->set('actionLimits', 'nonsense')->call('saveAction')->assertHasErrors('actionLimits')
            ->set('actionLimits', '50000/day, 300000/month')->call('saveAction')->assertHasNoErrors();
        $this->assertSame(['send_money', 50000.0], [$this->cashIn->fresh()->limit_group, (float) $this->cashIn->fresh()->limits['day']]);

        $this->sentFrom($this->bkash, 1200);
        Livewire::test(\App\Livewire\Admin\Agents\AgentDetail::class, ['agent' => $this->phone])
            ->call('openServices', $this->bkash->agent_sim_id)->call('editAssignment', $this->bkash->id)
            ->set('assignLimits', 'send_money: 30000/day')->call('saveAssignment')->assertHasNoErrors()
            ->assertSee('today ৳1,200.00 / 30,000.00');
        $this->assertSame(30000.0, (float) $this->bkash->fresh()->limits['send_money']['day']);

        Livewire::test(Pos::class)->call('openDrawer', 'balance')->assertSee('৳28,800.00 left today');
    }

    // ── Seeded wallet limits ────────────────────────────────────────────

    public function test_wallet_limits_are_seeded_and_found_by_kind_of_account(): void
    {
        $bkash = Service::where('code', 'bkash')->sole();
        $this->assertSame(50000, (int) $bkash->settings['limits']['personal']['send_money']['day']);
        $this->assertSame(100, $bkash->settings['limits']['personal']['send_money']['day_count']);
        $this->assertSame(15, Service::where('code', 'nagad')->sole()->settings['limits']['personal']['cash_out']['day_count']);
        $this->assertSame(300000, (int) Service::where('code', 'rocket')->sole()->settings['limits']['personal']['send_money']['month']);
        $this->assertNull(Service::where('code', 'gp_recharge')->sole()->settings['limits'] ?? null, 'not a mobile wallet');

        // Running again never overwrites what an admin changed.
        $bkash->update(['settings' => ['limits' => ['personal' => ['send_money' => ['day' => 1000]]]] + $bkash->settings]);
        $this->seed(\Database\Seeders\WalletLimitSeeder::class);
        $this->assertSame(1000, (int) $bkash->fresh()->settings['limits']['personal']['send_money']['day']);
        $this->seed(\Database\Seeders\WalletLimitSeeder::class);
        $bkash->update(['settings' => array_merge($bkash->fresh()->settings, ['limits' => null])]);
        $this->seed(\Database\Seeders\WalletLimitSeeder::class);

        // Money to a customer: "send money" from a personal SIM, "cash in" from an agent SIM.
        $this->assertSame('send_money', $this->cashIn->fresh()->limitGroupFor('personal'));
        $this->assertSame('cash_in', $this->cashIn->fresh()->limitGroupFor('agent'));
        $this->assertSame('cash_out', (new ServiceAction(['product_id' => Product::where('code', 'bkash_agent_cashout')->value('id')]))->limitGroupFor('personal'));
        $this->assertSame('payment', (new ServiceAction(['product_id' => Product::where('code', 'dpdc_prepaid')->value('id')]))->limitGroupFor());

        // A personal SIM that sent 49,800 today can't send 500 more; an agent SIM has no such cap.
        $this->bkash->update(['account_kind' => 'personal', 'balance' => 100000]);
        $this->sentFrom($this->bkash, 24900);
        $this->sentFrom($this->bkash, 24900);
        $router = app(\App\Services\Routing\ServiceRouter::class);
        $this->assertNull($router->pick($this->cashIn->product, 500, null, $this->cashIn->id));
        $this->assertStringContainsString('Send money daily limit: ৳200.00 left of ৳50,000.00',
            $router->candidates($this->cashIn->product, 500, null, $this->cashIn->id)['blocked']->sole()['reasons'][0]);
        $this->bkash->update(['account_kind' => 'agent']);
        $this->assertNotNull($router->pick($this->cashIn->product, 500, null, $this->cashIn->id));

        // Over the limit shows as reached on the POS.
        $this->bkash->update(['account_kind' => 'personal']);
        $this->sentFrom($this->bkash, 1000);
        Livewire::actingAs($this->admin)->test(Pos::class)->call('openDrawer', 'balance')->assertSeeInOrder(['Send money:', 'limit reached']);
    }

    public function test_a_customer_numbers_cash_in_limit_is_warned(): void
    {
        $this->cashIn->update(['account_kind' => 'agent']);
        $this->bkash->update(['account_kind' => 'agent', 'balance' => 100000]);
        $this->sentFrom($this->bkash, 24900);   // to 01811222333
        $this->sentFrom($this->bkash, 24900);

        $tx = $this->request(500);
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $tx->id, 'send')->assertSee('This number already got ৳49,800.00 Cash in (agent) from us today');
        Livewire::actingAs($this->admin)->test(Pos::class)
            ->call('openAction', $this->request(100, '01811999000')->id, 'send')->assertDontSee('This number already got');
    }

    public function test_wallet_limits_are_edited_on_the_wallet(): void
    {
        $bkash = Service::where('code', 'bkash')->sole();
        $page = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Services\ServiceList::class)
            ->call('openService', $bkash->id)
            ->assertSet('walletLimits.personal', "send_money: 50000/day, 300000/month, 100 tx/day\ncash_out: 30000/day, 200000/month\nrecharge: 10000/day, 50 tx/day")
            ->set('walletLimits.agent', 'cash_in: lots')->call('saveService')->assertHasErrors('walletLimits.agent')
            ->set('walletLimits.agent', 'cash_in: 500000/day')->call('saveService')->assertHasNoErrors();
        $this->assertSame(500000, (int) $bkash->fresh()->settings['limits']['agent']['cash_in']['day']);
        $this->assertSame('bKash', $bkash->fresh()->settings['sms_sender'], 'other settings stay');
    }
}
