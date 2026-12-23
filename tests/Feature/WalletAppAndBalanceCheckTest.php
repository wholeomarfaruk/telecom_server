<?php

namespace Tests\Feature;

use App\Livewire\Admin\Transactions\FromScreenshot;
use App\Models\AgentMessage;
use App\Models\BalanceCheck;
use App\Models\PhoneSms;
use App\Models\Product;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Services\Agents\IncomingSms;
use App\Services\Transactions\BalanceChecks;
use App\Services\Transactions\ScreenshotReader;
use App\Services\Transactions\TransactionService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\LibrarySeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Things done on the wallet app send no SMS: the app's notifications count like
 * SMS, a balance that doesn't add up makes the phone check the real balance, and
 * staff can add an entry from the app's screenshot.
 */
class WalletAppAndBalanceCheckTest extends TestCase
{
    use Concerns\NagadPhone;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, LibrarySeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);
    }

    protected function cashOutSms(string $balance, string $trx = '76IJRQ1O'): string
    {
        return "Cash Out Received.\nAmount: Tk 1000.00\nCustomer: 0188***0859\nTxnID: {$trx}\nComm: Tk 4.10\nBalance: Tk {$balance}\n20/12/2026 21:30";
    }

    protected function checkAction(ServiceAction $like): ServiceAction
    {
        return ServiceAction::create([
            'service_id' => $like->service_id, 'code' => BalanceChecks::ACTION, 'name' => 'Check balance', 'ussd_code' => '*167#',
            'steps' => [['action' => 'dial', 'value' => '*167#', 'expect' => '(?i)pin'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]],
            'rules' => [], 'requires_pin' => true, 'is_active' => true, 'show_in_pos' => false,
        ]);
    }

    public function test_wallet_app_notice_is_kept_as_the_wallets_sms_and_moves_the_balance(): void
    {
        [$phone, $account] = $this->nagadSetup();

        $result = app(IncomingSms::class)->record($phone, ['source' => 'app', 'package' => 'com.konasl.nagad', 'from' => 'com.konasl.nagad', 'id' => 'app-1',
            'received_at' => now()->timestamp, 'body' => "B2B Transfer Successful.\nAmount: Tk 1000.00\nReceiver: 014****6120\nTrxID: 755U3BBD\nBal: Tk 4000.00\n22/12/2026 10:48"]);

        $sms = $result['sms'];
        $this->assertSame('stored', $result['status']);
        $this->assertSame('NAGAD', $sms->sender, 'kept as the wallet\'s own SMS');
        $this->assertSame('app', $sms->source);
        $this->assertSame(1, $sms->slot);
        $this->assertNull($sms->fresh()->flag);
        $this->assertSame('4000.00', $account->fresh()->balance);
    }

    public function test_unknown_app_notices_are_dropped(): void
    {
        [$phone] = $this->nagadSetup();

        $result = app(IncomingSms::class)->record($phone, ['source' => 'app', 'package' => 'com.fake.nagad', 'from' => 'com.fake.nagad',
            'body' => $this->cashOutSms('6004.10')]);

        $this->assertSame('invalid', $result['status']);
        $this->assertSame(0, PhoneSms::count());
        $this->assertSame(0, Transaction::count());
    }

    public function test_app_notice_without_a_balance_is_not_doubted(): void
    {
        [$phone] = $this->nagadSetup();

        app(IncomingSms::class)->record($phone, ['source' => 'app', 'package' => 'com.konasl.nagad', 'from' => 'com.konasl.nagad',
            'body' => "Cash Out Received.\nAmount: Tk 1000.00\nCustomer: 0188***0859\nTxnID: 76APPNO1"]);

        $tx = Transaction::where('trx_id', '76APPNO1')->sole();
        $this->assertFalse($tx->needsCheck());
    }

    public function test_balance_gap_makes_the_phone_check_and_a_genuine_sms_is_cleared(): void
    {
        [$phone, $account, $action] = $this->nagadSetup();
        $this->checkAction($action);

        // We have ৳5000; ৳300 went out on the app (no SMS); then a cash out of ৳1000 (+4.10): 5704.10.
        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp, 'body' => $this->cashOutSms('5704.10')]);

        $cashOut = Transaction::where('trx_id', '76IJRQ1O')->sole();
        $this->assertTrue($cashOut->needsCheck(), 'doubtful until the wallet says');
        $check = BalanceCheck::sole();
        $this->assertSame(BalanceCheck::PENDING, $check->status);
        $this->assertSame('-300.00', $check->gap);
        $job = AgentMessage::where('msg_id', $check->msg_id)->sole();
        $this->assertSame('balance', $job->payload['purpose'] ?? null);
        $this->assertSame('1919', BalanceChecks::pinFor($check->msg_id), 'its PIN goes with the broadcast only');

        // The phone: the wallet says 5704.10 — the SMS is genuine.
        $this->assertNull(app(TransactionService::class)->applyResult($phone, ['msg_id' => $check->msg_id, 'status' => 'waiting', 'response' => 'Your balance is Tk 5,704.10', 'balance' => 5704.10]));

        $check->refresh();
        $this->assertSame(BalanceCheck::GAP, $check->status);
        $this->assertSame('-300.00', $check->gap);
        $this->assertFalse($cashOut->fresh()->needsCheck());
        $this->assertNull(PhoneSms::sole()->flag);
        $this->assertSame('5704.10', $account->fresh()->balance);
    }

    public function test_wallet_balance_that_is_not_the_sms_balance_keeps_it_doubted(): void
    {
        [$phone, $account, $action] = $this->nagadSetup();
        $this->checkAction($action);
        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp, 'body' => $this->cashOutSms('9999.00')]);
        $check = BalanceCheck::sole();

        app(TransactionService::class)->applyResult($phone, ['msg_id' => $check->msg_id, 'status' => 'waiting', 'response' => 'Balance Tk 5000.00', 'balance' => 5000]);

        $this->assertSame(BalanceCheck::MISMATCH, $check->fresh()->status);
        $this->assertTrue(Transaction::where('trx_id', '76IJRQ1O')->sole()->needsCheck(), 'maybe a fake SMS: still not paid');
    }

    public function test_without_a_check_action_the_gap_still_shows(): void
    {
        [$phone] = $this->nagadSetup();
        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp, 'body' => $this->cashOutSms('5704.10')]);

        $this->assertSame(BalanceCheck::NO_ACTION, BalanceCheck::sole()->status);
    }

    public function test_two_sms_after_one_gap_count_it_once(): void
    {
        [$phone, , $action] = $this->nagadSetup();
        $this->checkAction($action);
        $record = fn (string $bal, string $trx, int $at) => app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp + $at, 'body' => $this->cashOutSms($bal, $trx)]);
        $record('5704.10', '76GAPAA1', 1);
        $record('6708.20', '76GAPAA2', 2);   // fits the first SMS, not our (old) balance

        $first = BalanceCheck::orderBy('id')->first();
        app(TransactionService::class)->applyResult($phone, ['msg_id' => $first->msg_id, 'status' => 'waiting', 'balance' => 6708.20]);

        $this->assertSame(['-300.00'], BalanceCheck::where('status', BalanceCheck::GAP)->pluck('gap')->all());
        $this->assertSame(0, Transaction::whereNotNull('flag_reason')->whereNull('verified_at')->count());
    }

    public function test_screenshot_text_is_read(): void
    {
        $read = app(ScreenshotReader::class)->read("Send Money\nSuccessful\n01812565862\nTk 500.00\nCharge\n+Tk 0.00\nTotal\nTk 500.00\nTransaction ID\nDLK552RQNH\n03:30pm 20/12/26");

        $this->assertSame(['-', 'send_money', 500.0, '01812565862', 'DLK552RQNH', 0.0], [$read['direction'], $read['kind'], $read['amount'], $read['number'], $read['trx_id'], $read['fee']]);
        $this->assertSame(['+', 'cash_out'], ScreenshotReader::kindOf('Cash Out Tk 500', 'agent'));
        $this->assertSame(['-', 'cash_out'], ScreenshotReader::kindOf('Cash Out Tk 500', 'personal'));
    }

    /** Every kind of wallet app receipt: [text, direction, kind, amount, number paid to]. */
    public static function receipts(): array
    {
        return [
            'meter' => ["DPDC Prepaid\nMeter No: 0123456789012\nTk 1,000.00\nToken 1234-5678-9012\nTransaction ID DLA1B2C3D4", '-', 'meter', 1000.0, '0123456789012'],
            'gas bill' => ["Pay Bill\nTitas Gas\nCustomer No 556677\nTk 975.00\nTrxID DLB2C3D4E5", '-', 'pay_bill', 975.0, '556677'],
            'education fee' => ["Education Fee\nDhaka University\nStudent ID 20211234\nTk 3,500\nTransaction ID DLC3D4E5F6", '-', 'education', 3500.0, '20211234'],
            'merchant' => ["Payment\nMerchant: Shwapno 01799000111\nTk 640.50\nTrxID DLD4E5F6G7", '-', 'merchant', 640.5, '01799000111'],
            'recharge' => ["Mobile Recharge\nGrameenphone Prepaid\n01711223344\nTk 50.00\nTransaction ID DLE5F6G7H8", '-', 'mobile_recharge', 50.0, '01711223344'],
            'recharge, Bangla' => ["মোবাইল রিচার্জ\n০১৭১১২২৩৩৪৪\n৳৫০.০০\nTransaction ID DLE5F6G7H9", '-', 'mobile_recharge', 50.0, '01711223344'],
            'add money' => ["Add Money\nfrom City Bank\nTk 2,000.00\nTrxID DLF6G7H8I9", '+', 'add_money', 2000.0, null],
            'to bank' => ["bKash to Bank\nBank Account No 1234567890\nTk 10,000.00\nTrxID DLG7H8I9J0", '-', 'to_bank', 10000.0, null],
            'send money' => ["Send Money\n01812565862\nTk 500.00\nTransaction ID DLK552RQNH", '-', 'send_money', 500.0, '01812565862'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('receipts')]
    public function test_every_kind_of_receipt_is_read(string $text, string $direction, string $kind, float $amount, ?string $number): void
    {
        $read = app(ScreenshotReader::class)->read($text);

        $this->assertSame([$direction, $kind, $amount], [$read['direction'], $read['kind'], $read['amount']]);
        if ($number !== null) {
            $this->assertSame($number, $read['number']);
        }
        $this->assertTrue(ScreenshotReader::actionFits('meter', 'dpdc_prepaid_bkash DPDC Prepaid bill_payment'));
        $this->assertTrue(ScreenshotReader::actionFits('mobile_recharge', 'gpmr Grameenphone mobile_recharge'));
    }

    public function test_entry_from_a_screenshot_books_once_with_its_proof(): void
    {
        Storage::fake('public');
        [, $account, $action, $admin] = $this->nagadSetup();
        $action->update(['show_in_pos' => true]);
        $this->actingAs($admin);

        Livewire::test(FromScreenshot::class)
            ->call('start', $account->id)
            ->set('text', "Cash In\n01632402495\nTk 300.00\nTxnID: 76SHOT001")
            ->call('readText')
            ->assertSet('direction', '+')   // a personal / unset account: "Cash In" came in
            ->set('direction', '-')
            ->set('actionId', (string) $action->id)
            ->set('shot', UploadedFile::fake()->image('receipt.png'))
            ->set('pin', '1234')
            ->call('save')
            ->assertHasNoErrors();

        $tx = Transaction::where('trx_id', '76SHOT001')->sole();
        $this->assertSame(Transaction::SUCCESSFUL, $tx->status);
        $this->assertSame('300.00', $tx->amount);
        $this->assertNotNull($tx->proof_path);
        Storage::disk('public')->assertExists($tx->proof_path);
        $this->assertSame('4700.00', $account->fresh()->balance);

        // The same TrxID again: refused.
        Livewire::test(FromScreenshot::class)->call('start', $account->id)
            ->set('amount', '300')->set('trx', '76shot001')->set('direction', '+')->set('pin', '1234')
            ->call('save')->assertHasErrors('pin');
        $this->assertSame(1, Transaction::where('trx_id', '76SHOT001')->count());
    }

    public function test_bkash_check_balance_is_seeded_on_with_the_users_steps(): void
    {
        $check = ServiceAction::where('code', BalanceChecks::ACTION)->whereHas('service', fn ($q) => $q->where('code', 'bkash'))->sole();

        $this->assertTrue($check->is_active);
        $this->assertSame(['*247#', '9', '1'], array_column($check->steps, 'value'));   // My bKash → Check Balance
        $pin = '~' . $check->rules[0]['match'] . '~';
        $this->assertSame(1, preg_match($pin, 'Enter Menu PIN'));
        $this->assertSame(1, preg_match($pin, 'Enter PIN to check balance'));
        $this->assertSame(0, preg_match($pin, "1. Check Balance\n2. Reset PIN"));        // never into a menu
        $this->assertSame(666.13, app(\App\Services\Transactions\WalletSmsParser::class)->parse('Your current balance is Tk 666.13')['balance']);
    }
}

