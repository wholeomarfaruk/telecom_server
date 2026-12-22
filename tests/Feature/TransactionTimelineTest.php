<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\TransactionEvent;
use App\Services\Agents\IncomingSms;
use App\Services\Transactions\ResponseGuide;
use App\Services\Transactions\TransactionService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\LibrarySeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every answer of a request is kept on its timeline, and errors are explained in
 * Bangla (what happened / what to do) — the old system's idea, on real answers.
 */
class TransactionTimelineTest extends TestCase
{
    use Concerns\NagadPhone;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, LibrarySeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);
    }

    /** Real USSD answers from the old system → the guide entry they must get. */
    public static function answers(): array
    {
        return [
            'bKash no account' => ['[Banglalink Message, Invalid bKash Account No., OK]', 'no_account'],
            'Nagad no account' => ['[Banglalink Message, You do not have a registered Nagad account. Please visit nearest Nagad uddokta or call 16167., OK]', 'no_account'],
            'Rocket no account' => ['[Mobile account does not exist. 1.Main menu 0.LogOut Select Your option, CANCEL, SEND]', 'no_account'],
            'not personal' => ['[Grameenphone Message, The feature is not supported for this product., OK]', 'not_personal'],
            'Nagad not personal' => ['[Banglalink Message, Invalid account type for cash in., OK]', 'not_personal'],
            'our balance' => ['[Banglalink Message, Insufficient funds., OK]', 'our_balance'],
            'BL no credit' => ['[Banglalink Message, Your current request to transfer 50 TK cannot be processed as you do not have enough credit., OK]', 'our_balance'],
            'payee limit' => ['[Banglalink Message, Payee limit exceeded., OK]', 'customer_limit'],
            'Rocket monthly' => ['[Monthly total amount limit exceed. 1.Main menu 0.LogOut Select Your option, CANCEL, SEND]', 'customer_limit'],
            'per transaction' => ['[Per transaction maximum amount exceed. 1.Main menu 0.LogOut Select Your option, CANCEL, SEND]', 'per_tx_limit'],
            'KYC' => ['[Banglalink Message, The customer is currently restricted and needs to update KYC., OK]', 'closed'],
            'closed' => ['[Banglalink Message, The destination account is in a state which prohibits the execution of the transaction., OK]', 'closed'],
            'wrong operator' => ['[Grameenphone Message, Subscriber Number not found., OK]', 'wrong_operator'],
            'restricted' => ['[Recharge failed. Reason: Recharge attempted from restricted number, Cancel, Send]', 'restricted'],
            'too low' => ['[Banglalink Message, Amount too low to transact., OK]', 'low_amount'],
            'network' => ['[Banglalink Message, Connection problem or invalid MMI code., OK]', 'network'],
            'service down' => ['[Banglalink Message, Your request cannot be processed at this time, please try again later., OK]', 'service_down'],
            'Robi error' => ['[Request not processed. Error = 2071 Please try again., OK]', 'service_down'],
            'duplicate' => ['[Grameenphone Message, Possible duplicate request, call 16247 for details., OK]', 'duplicate'],
            'Robi repeat' => ['[Recharge failed. Reason: The mobile number 1849493040 cannot use the same recharge service within 2.00 minutes of last successful transaction, Cancel, Send]', 'duplicate'],
            'GP underprocess' => ['[Grameenphone Message, Recharge request of TK 48 for mobile no. 01711113086, transaction ID BD270325122816036055 is underprocess, you will get confirmation message shortly., OK]', 'underprocess'],
            // Two dialogs at once: it went, then a network notice — it went, never "send again".
            'went, then network' => ["[Grameenphone Message, Recharge request of TK 30 for mobile no. 01327408812, transaction ID BD290825200029110442 is underprocess, you will get confirmation message shortly.\n----------\nConnection problem or invalid MMI code., OK]", 'underprocess'],
            'menu' => ['[Banglalink Message, The entered menu number is incorrect., OK]', 'menu'],
            'ad' => ['[Grameenphone Message, Grameenphone er special offer jante dial korun *121#., OK]', 'ad_screen'],
            'PIN' => ['[Grameenphone Message, Incorrect PIN., OK]', 'pin'],
            'recharge failed' => ['[ Recharge Failed, Cancel, Send]', 'recharge_failed'],
            // The phone's own words: after the PIN the money may have gone.
            'after the PIN' => ['Unexpected USSD screen: Enter PIN — after the PIN: check the wallet SMS', 'after_pin'],
            'retrying' => ["Waiting in the phone's line (#2) — Connection problem or invalid MMI code. — trying again in 5 s (1/1)", 'retrying'],
            'lost connection' => ['The phone lost connection while running this.', 'phone_lost'],
        ];
    }

    #[DataProvider('answers')]
    public function test_real_answers_get_their_bangla_explanation(string $answer, string $key): void
    {
        $hit = ResponseGuide::match($answer);

        $this->assertSame($key, $hit['key'] ?? null);
        $this->assertMatchesRegularExpression('/\p{Bengali}/u', $hit['what']);
        $this->assertMatchesRegularExpression('/\p{Bengali}/u', $hit['todo']);
    }

    public function test_unknown_failure_and_check_still_say_what_to_do(): void
    {
        $this->assertSame('failed', ResponseGuide::explain(Transaction::FAILED, '[Banglalink Message, 1919, OK]')['key']);
        $this->assertSame('review', ResponseGuide::explain(Transaction::REVIEW, null)['key']);
        $this->assertNull(ResponseGuide::explain(Transaction::SUCCESSFUL, 'Cash In Tk 200.00 successful'));
    }

    public function test_failed_result_keeps_every_screen_on_the_timeline_with_bangla(): void
    {
        [$phone, , $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');

        $screens = ['Dial *167#', '1. Cash In 2. …', '→ 1', 'Enter number', '→ 01632402495', 'You do not have a registered Nagad account.'];
        $service->applyResult($phone, ['transaction' => $tx->reference, 'status' => 'failed', 'screens' => $screens,
            'response' => 'You do not have a registered Nagad account. Please visit nearest Nagad uddokta.', 'reason' => 'You do not have a registered Nagad account.']);

        $tx->refresh();
        $this->assertSame(Transaction::FAILED, $tx->status);
        $this->assertSame('no_account', $tx->guide()['key']);

        $event = $tx->events()->where('to_status', Transaction::FAILED)->sole();
        $this->assertSame($screens, $event->data['screens']);
        $this->assertStringContainsString('registered Nagad account', $event->data['response']);
        $this->assertSame('failed', $event->data['phone_status']);
        $this->assertSame(ResponseGuide::match('Invalid bKash Account No')['what'], $event->data['bn']['what']);

        // Customer panel: the reason is about their number, so they see it.
        $this->assertSame(ResponseGuide::match('Invalid bKash Account No')['what'], ResponseGuide::forCustomer($tx));

        // Sent again: the row is cleared, the old answer stays on the timeline.
        $service->retry($tx, $admin, '1234');
        $again = $tx->events()->where('note', 'Sent again')->sole();
        $this->assertStringContainsString('registered Nagad account', $again->data['previous_response']);
        $this->assertNull($tx->fresh()->response);
    }

    public function test_a_late_or_unknown_result_is_still_kept(): void
    {
        [$phone, , $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $tx->reference, 'status' => 'successful', 'response' => 'Cash In Successful.']);

        $service->applyResult($phone, ['transaction' => $tx->reference, 'status' => 'failed', 'response' => 'Connection problem or invalid MMI code.']);

        $this->assertSame(Transaction::SUCCESSFUL, $tx->fresh()->status);
        $late = TransactionEvent::where('transaction_id', $tx->id)->latest('id')->first();
        $this->assertStringContainsString('not used', $late->note);
        $this->assertSame('Connection problem or invalid MMI code.', $late->data['response']);
    }

    public function test_sms_text_and_duplicate_notice_go_on_the_timeline(): void
    {
        [$phone, , $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $tx->reference, 'status' => 'waiting', 'response' => 'Possible duplicate request, call 16247 for details.']);

        $tx->refresh();
        $this->assertSame('duplicate', $tx->guide()['key']);
        $this->assertSame('duplicate', ResponseGuide::match($tx->events()->get()->last()->data['response'])['key']);
        $this->assertArrayHasKey('bn', $tx->events()->get()->last()->data);

        $body = "Cash In Successful.\nAmount: Tk 200.00\nCustomer: 016****2495\nTxnID: 76IXAAA1\nComm: Tk 0.78\nBalance: Tk 4800.78\n22/12/2026 21:19";
        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp + 1, 'body' => $body]);

        $tx->refresh();
        $this->assertSame(Transaction::SUCCESSFUL, $tx->status);
        $this->assertNull($tx->guide(), 'done: nothing to explain');
        $confirmed = $tx->events()->where('note', 'Confirmed by SMS')->sole();
        $this->assertSame($body, $confirmed->data['sms']);
        $this->assertArrayNotHasKey('bn', $confirmed->data);
    }

    public function test_retry_screens_from_the_phones_line_are_kept(): void
    {
        [$phone, , $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $msgId = $tx->fresh()->job_msg_id;
        app(\App\Services\Agents\AgentMessenger::class)->receive($phone, 'app-received', ['msg_id' => $msgId]);

        $service->applyJobStatus($phone, ['msg_id' => $msgId, 'state' => 'queued', 'position' => 1,
            'note' => 'Connection problem or invalid MMI code. — trying again in 5 s (1/1)', 'screens' => ['Dial *167#', 'Connection problem or invalid MMI code.']]);

        $event = $tx->events()->get()->last();
        $this->assertSame(['Dial *167#', 'Connection problem or invalid MMI code.'], $event->data['screens']);
        $this->assertSame('retrying', ResponseGuide::match($event->note)['key']);
        $this->assertSame('retrying', $tx->fresh()->guide()['key'], 'POS: it will try again by itself');
    }

    public function test_waiting_for_a_sim_is_noted_once_not_every_tick(): void
    {
        [$phone, $account, $action, $admin] = $this->nagadSetup();
        $account->update(['is_active' => false]);
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $service->tick();
        $service->tick();

        $tx->refresh();
        $this->assertSame(Transaction::PENDING, $tx->status);
        $this->assertSame('no_ready_sim', $tx->guide()['key']);
        $this->assertSame(1, $tx->events()->where('note', 'like', 'Waiting for%')->count());
    }

    public function test_details_drawer_shows_bangla_and_the_phones_answer(): void
    {
        [$phone, , $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $tx->reference, 'status' => 'failed', 'response' => 'Insufficient balance. Please check and try again later.',
            'screens' => ['Dial *167#', 'Insufficient balance. Please check and try again later.']]);

        $html = view('livewire.admin.transactions.partials.detail', ['detail' => $tx->fresh()->load('events.user')])->render();

        $this->assertStringContainsString('কী হয়েছে', $html);
        $this->assertStringContainsString(e(ResponseGuide::match('insufficient')['what']), $html);
        $this->assertStringContainsString('USSD screens', $html);
        $this->assertStringContainsString('Dial *167#', $html);
    }
}
