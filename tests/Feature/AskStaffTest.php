<?php

namespace Tests\Feature;

use App\Livewire\Admin\Transactions\AskStaff;
use App\Livewire\Admin\Transactions\Pos;
use App\Models\AgentDevice;
use App\Models\AgentMessage;
use App\Models\Device;
use App\Models\SmsRule;
use App\Models\Transaction;
use App\Models\UssdRuleSet;
use App\Models\User;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use App\Support\UssdMenu;
use Database\Seeders\LibrarySeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

/** The phone stops at an offer list and asks staff which option to press. */
class AskStaffTest extends JobPhoneCase
{
    protected const LIST = "1. TK49: 70MIN, 2Days\n2. TK49: 1GB, 3Days";

    protected function ask(string $id = 'q1'): Transaction
    {
        return $this->fromPhone('app-need-input', ['input_id' => $id, 'screen' => self::LIST, 'seconds' => 90]);
    }

    protected function inputs()
    {
        return AgentMessage::where('type', 'job.input')->get();
    }

    public function test_the_popup_sends_the_chosen_option_once(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(AskStaff::class)->assertDontSee('Choose an option for the phone');

        $this->ask();
        $this->ask();   // the phone repeats it
        $this->assertSame(1, $this->tx->events()->where('note', 'like', '%asks staff%')->count());

        Livewire::test(AskStaff::class)->assertSee('Choose an option for the phone')->assertSee('TK49: 1GB, 3Days')->assertSee('01811222333')
            ->call('answer', $this->tx->id, 'q1', '2')
            ->assertDontSee('Choose an option for the phone');

        $this->assertSame(['job_msg_id' => $this->tx->job_msg_id, 'input_id' => 'q1', 'value' => '2'], $this->inputs()->sole()->payload);
        $this->assertNotNull($this->tx->events()->where('note', 'Chose option 2: TK49: 1GB, 3Days')->where('user_id', $this->admin->id)->first());

        // A second person is too late.
        Livewire::test(AskStaff::class)->call('answer', $this->tx->id, 'q1', '1');
        $this->assertCount(1, $this->inputs());

        $this->fromPhone('app-job-result', ['status' => 'successful', 'response' => 'Recharge successful']);
        $this->assertSame(Transaction::SUCCESSFUL, $this->tx->status);
    }

    public function test_a_typed_number_or_nothing_can_be_sent(): void
    {
        $this->actingAs($this->admin);
        $this->ask();
        Livewire::test(AskStaff::class)->set("typed.{$this->tx->id}", 'abc')->call('answerTyped', $this->tx->id, 'q1');
        $this->assertCount(0, $this->inputs());
        Livewire::test(AskStaff::class)->set("typed.{$this->tx->id}", '12')->call('answerTyped', $this->tx->id, 'q1');
        $this->assertSame('12', $this->inputs()->sole()->payload['value']);

        // A next list in the same job asks again; choosing nothing closes the USSD.
        $this->ask('q2');
        Livewire::test(AskStaff::class)->call('cancel', $this->tx->id, 'q2');
        $this->assertNull($this->inputs()->last()->payload['value']);
    }

    public function test_who_gets_the_popup(): void
    {
        $this->ask();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('transaction.view');
        Livewire::actingAs($viewer)->test(AskStaff::class)->assertDontSee('Choose an option')->call('answer', $this->tx->id, 'q1', '1')->assertForbidden();

        $other = \App\Models\Shop::create(['name' => 'Other', 'code' => 'other', 'is_active' => true]);
        $staff = User::factory()->create();
        $staff->givePermissionTo(['transaction.view', 'transaction.manage']);
        $other->users()->attach($staff->id);
        \App\Services\Shops\Shops::flush();
        Livewire::actingAs($staff)->test(AskStaff::class)->assertDontSee('Choose an option');

        $this->tx->update(['shop_id' => $other->id]);
        Livewire::actingAs($staff)->test(AskStaff::class)->assertSee('Choose an option')->call('answer', $this->tx->id, 'q1', '1');
        $this->assertCount(1, $this->inputs());
    }

    public function test_time_out_goes_to_check_and_send_again_carries_the_option(): void
    {
        $this->actingAs($this->admin);
        $this->ask();
        $this->travel(91)->seconds();
        Livewire::test(AskStaff::class)->assertDontSee('Choose an option')->call('answer', $this->tx->id, 'q1', '1');
        $this->assertCount(0, $this->inputs());

        $this->fromPhone('app-job-result', ['status' => 'waiting', 'asked' => true, 'response' => self::LIST, 'reason' => 'No answer from staff in time']);
        $this->assertSame(Transaction::REVIEW, $this->tx->status);
        $this->assertNull($this->tx->completed_at);
        $this->assertSame('no_option', $this->tx->guide()['key'] ?? null);

        Livewire::test(Pos::class)->call('openAction', $this->tx->id, 'retry')->assertSee('Which option should it press?')->assertSee('TK49: 1GB, 3Days')
            ->set('actOption', '2')->set('actPin', '1234')->call('confirmAction')->assertHasNoErrors();
        $job = AgentMessage::where('msg_id', $this->tx->refresh()->job_msg_id)->sole();
        $this->assertSame(['value' => '2', 'label' => 'TK49: 1GB, 3Days'], $job->payload['ask_reply']);
        $this->assertSame(90, $job->payload['ask_seconds']);

        // The next time without an option: nothing is left of the old choice.
        $this->fromPhone('app-received');
        $this->fromPhone('app-job-result', ['status' => 'waiting', 'reason' => 'Needs staff input: 1. TK49', 'response' => self::LIST]);   // an older app
        $this->assertSame(Transaction::REVIEW, $this->tx->status);
        $again = app(TransactionService::class)->retry($this->tx, $this->admin, '1234');
        $this->assertNull(AgentMessage::where('msg_id', $again->job_msg_id)->sole()->payload['ask_reply']);
    }

    public function test_a_wrong_option_is_refused_before_sending_again(): void
    {
        $this->fromPhone('app-job-result', ['status' => 'failed', 'reason' => 'x']);
        $this->expectException(TransactionException::class);
        app(TransactionService::class)->retry($this->tx, $this->admin, '1234', null, '{{PIN}}');
    }

    public function test_lost_connection_while_asking_comes_back(): void
    {
        $this->ask();
        app(TransactionService::class)->phoneLost($this->phone);
        $this->assertSame(Transaction::REVIEW, $this->tx->refresh()->status);
        $this->ask();
        $this->assertSame(Transaction::PROCESSING, $this->tx->status);
        $this->assertSame(1, Transaction::askingStaff()->count());
    }

    public function test_over_http_only_its_own_job(): void
    {
        $body = ['msg_id' => $this->tx->job_msg_id, 'input_id' => 'q1', 'screen' => self::LIST, 'seconds' => 60];
        $this->postJson('/api/phone/job-input', $body)->assertUnauthorized();
        $this->assertNull(app(TransactionService::class)->askStaff($this->phone, ['msg_id' => (string) Str::uuid()] + $body));
        $other = AgentDevice::create(['device_id' => Device::create(['fingerprint' => (string) Str::uuid(), 'source' => 'app', 'device_type' => 'smartphone', 'platform' => 'Android'])->id, 'nickname' => 'B', 'status' => AgentDevice::APPROVED]);
        $this->assertNull(app(TransactionService::class)->askStaff($other, $body));
        $this->assertNull($this->tx->refresh()->ask_id);
    }

    public function test_offer_list_rule_and_menu_lines(): void
    {
        $this->seed(LibrarySeeder::class);
        $gp = collect(UssdRuleSet::where('name', 'GP recharge (FlexiLoad)')->sole()->rules);
        $act = fn (string $screen) => $gp->first(fn ($r) => preg_match(SmsRule::toPcre($r['match']), $screen) === 1)['action'] ?? null;
        $this->assertSame('ask_user', $act(self::LIST));
        $this->assertSame('ask_user', $act("Select offer:\n1) 1GB 3 days\n2) 40 min\n0. Regular recharge"));
        $this->assertNull($act("Recharge successful\n1. More\n2. Exit"));
        $this->assertSame('wait', $act('Recharge request of TK 34 is underprocess, you will get confirmation message shortly.'));

        $this->assertSame(['1' => 'A', '2' => 'TK49-70MIN', '0' => 'Back'], array_map('strval', UssdMenu::options("Offers\n1. A\r\n2) TK49-70MIN\n0-Back")));
        $this->assertNull(UssdMenu::clean('{{PIN}}'));
    }
}
