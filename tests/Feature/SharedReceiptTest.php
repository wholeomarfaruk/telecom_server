<?php

namespace Tests\Feature;

use App\Livewire\Admin\Transactions\FromScreenshot;
use App\Livewire\Admin\Transactions\Pos;
use App\Models\BalanceCheck;
use App\Models\PhoneSms as PhoneSmsModel;
use App\Models\SharedProof;
use App\Models\Transaction;
use App\Services\Agents\SharedProofs;
use App\Services\Transactions\ScreenshotReader;
use App\Services\Transactions\TransactionException;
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
 * bKash app receipts: the success screen's screenshot and the "Share" picture,
 * read as Tesseract really reads them; and receipts shared from the agent phone
 * to the Telecom app, waiting in POS until staff add them.
 */
class SharedReceiptTest extends TestCase
{
    use Concerns\NagadPhone;
    use RefreshDatabase;

    /** Tesseract 'eng+ben' on the bKash success screen (৳ read as "$", the eye icon as "৪"). */
    private const SCREEN_BOTH = "আপনার সেন্ড মানি সফল হয়েছে ©\nWife N\n(w} 01812565862 কল\nসময় ট্রানজেকশন আইডি\n12:48am 23/12/26 DLN28QORS4 07\nসর্বমোট নতুন ব্যালেন্স\n\$10.00 666.13 ৪\n+ BIST প্রযোজ্য নয়\nরেফারেন্স\n(8) অটো পে চালু করুন A শেয়ার";

    /** Tesseract 'eng' on the same screen: the TrxID right, "৳666.13" as "5666.13", no Bangla. */
    private const SCREEN_ENG = "NT COTS WIN THe TCC\" (c)\nWife N\n(w} 01812565862\nSTE Grete wafs\n12:48am 23/12/26 DLN28QORS4 I[\nSTIS TH IETS\n\$10.00 5666.13 2>\n+ BIST TTS 7";

    /** Tesseract 'eng+ben' on bKash's "Share" picture: the TrxID turned into digits. */
    private const SHARE_BOTH = "©\nসেন্ড মানি\nWife\n01812565862\nপ্রেরক সময়\n016*****963 12:48am 23/12/26\nট্রানজেকশন আইডি সর্বমোট\n01142800154 \$10.00\nরেফারেন্স\nar";

    private const SHARE_ENG = "oS qiIf9\n\nWife\n\n01812565862\n[CEE ANT\n016*****963 12:48am 23/12/26\nGraces Wize SEIS\nDLN28QORS4 \$10.00\nJIEA";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, LibrarySeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);
    }

    public function test_bkash_success_screen_is_read(): void
    {
        $read = app(ScreenshotReader::class)->read(self::SCREEN_BOTH, null, self::SCREEN_ENG);

        $this->assertSame(['-', 'send_money'], [$read['direction'], $read['kind']]);
        $this->assertSame(10.0, $read['amount']);
        $this->assertSame(0.0, $read['fee']);            // "চার্জ প্রযোজ্য নয়"
        $this->assertSame(666.13, $read['balance']);     // "নতুন ব্যালেন্স", not the English pass's 5666.13
        $this->assertSame('01812565862', $read['number']);
        $this->assertSame('DLN28QORS4', $read['trx_id']);
        $this->assertSame('2026-12-23 00:48', $read['at']);
    }

    public function test_bkash_share_picture_is_read(): void
    {
        $read = app(ScreenshotReader::class)->read(self::SHARE_BOTH, null, self::SHARE_ENG);

        $this->assertSame('send_money', $read['kind']);
        $this->assertSame(10.0, $read['amount']);
        $this->assertSame('01812565862', $read['number']);  // not our own masked 016*****963
        $this->assertSame('DLN28QORS4', $read['trx_id']);   // from the English pass, not "01142800154"
        $this->assertNull($read['balance']);
    }

    public function test_english_receipt_columns_are_read(): void
    {
        $receipt = ScreenshotReader::receipt(ScreenshotReader::clean("Time Transaction ID\n9:05pm 01/01/27 AB12CD34EF\nTotal New Balance\n৳1,500.00 ৳2,250.50\n+ Charge ৳7.50"));

        $this->assertSame(1500.0, $receipt['amount']);
        $this->assertSame(2250.5, $receipt['balance']);
        $this->assertSame(7.5, $receipt['fee']);
        $this->assertSame('2027-01-01 21:05', $receipt['at']);
    }

    public function test_shared_receipt_waits_once_for_staff(): void
    {
        Storage::fake('public');
        [$phone, $account] = $this->nagadSetup();
        $picture = UploadedFile::fake()->image('receipt.png', 300, 600);

        $first = app(SharedProofs::class)->record($phone, ['id' => 'share-1', 'package' => 'com.konasl.nagad', 'ocr' => "Wife\n01812565862\nDLN28QORS4 10.00"], $picture);
        $this->assertSame('stored', $first['status']);
        $proof = $first['proof'];
        $this->assertSame(SharedProof::NEW, $proof->status);
        $this->assertSame($account->id, $proof->agent_sim_service_id);   // the Nagad app → the Nagad account on this phone
        $this->assertSame('DLN28QORS4', $proof->trx_id);
        Storage::disk('public')->assertExists($proof->path);

        // Sent again (same id), or the same picture shared twice: one receipt.
        $this->assertSame('duplicate', app(SharedProofs::class)->record($phone, ['id' => 'share-1'], $picture)['status']);
        $this->assertSame('duplicate', app(SharedProofs::class)->record($phone, ['id' => 'share-2'], $picture)['status']);
        $this->assertSame(1, SharedProof::count());
    }

    public function test_shared_receipt_already_in_the_list_needs_nothing(): void
    {
        Storage::fake('public');
        [$phone, $account, $action, $admin] = $this->nagadSetup();
        $this->actingAs($admin);
        Livewire::test(FromScreenshot::class)->call('start', $account->id)
            ->set('direction', '+')->set('amount', '10')->set('trx', 'DLN28QORS4')->set('pin', '1234')
            ->call('save')->assertHasNoErrors();
        $tx = Transaction::where('trx_id', 'DLN28QORS4')->sole();

        $proof = app(SharedProofs::class)->record($phone, ['id' => 'share-9', 'ocr' => "Wife DLN28QORS4"], UploadedFile::fake()->image('r.png'))['proof'];

        $this->assertSame(SharedProof::USED, $proof->status);
        $this->assertSame($tx->id, $proof->transaction_id);
        $this->assertSame($proof->path, $tx->fresh()->proof_path);
    }

    public function test_staff_add_a_shared_receipt_and_it_sorts_out_the_gap(): void
    {
        Storage::fake('public');
        [$phone, $account, $action, $admin] = $this->nagadSetup();
        $action->update(['show_in_pos' => true]);
        $action->product->update(['min_amount' => 50]);   // the receipt is ৳10: the minimum is for the customer panel only
        $this->actingAs($admin);
        $gap = BalanceCheck::create(['agent_sim_service_id' => $account->id, 'status' => BalanceCheck::GAP, 'our_balance' => 5000, 'sms_before' => 4990, 'gap' => -10]);
        $proof = app(SharedProofs::class)->record($phone, ['id' => 'share-3', 'package' => 'com.konasl.nagad'], UploadedFile::fake()->image('r.png'))['proof'];

        Livewire::test(Pos::class)->assertSee('Shared receipts');

        Livewire::test(FromScreenshot::class)
            ->call('start', null, null, null, null, null, $proof->id)
            ->assertSet('proofId', $proof->id)
            ->assertSet('accountId', (string) $account->id)
            ->assertDispatched('screenshot-proof')
            // What the browser read from the picture:
            ->set('latin', self::SCREEN_ENG)
            ->set('text', self::SCREEN_BOTH)
            ->call('readText')
            ->assertSet('trx', 'DLN28QORS4')
            ->assertSet('amount', '10')
            ->assertSet('readBalance', '666.13')
            ->assertSet('checkId', $gap->id)               // ৳10 out without an SMS = this receipt
            ->set('actionId', (string) $action->id)
            ->set('pin', '1234')
            ->call('save')
            ->assertHasNoErrors();

        $tx = Transaction::where('trx_id', 'DLN28QORS4')->sole();
        $this->assertSame($proof->path, $tx->proof_path);
        $proof->refresh();
        $this->assertSame(SharedProof::USED, $proof->status);
        $this->assertSame($tx->id, $proof->transaction_id);
        $this->assertSame(BalanceCheck::EXPLAINED, $gap->fresh()->status);
    }

    public function test_ignored_receipt_leaves_pos(): void
    {
        [$phone, , , $admin] = $this->nagadSetup();
        $this->actingAs($admin);
        $proof = app(SharedProofs::class)->record($phone, ['id' => 'share-4', 'text' => 'Send Money Tk 50 TrxID ZZ12AB34CD'], null)['proof'];

        Livewire::test(Pos::class)->assertSee('ZZ12AB34CD')->call('ignoreProof', $proof->id)->assertDontSee('ZZ12AB34CD');
        $this->assertSame(SharedProof::IGNORED, $proof->fresh()->status);
    }

    public function test_minimum_amount_is_for_the_customer_panel_only(): void
    {
        [, , $action, $admin] = $this->nagadSetup();
        $action->update(['show_in_pos' => true, 'show_in_customer' => true]);
        $action->product->update(['min_amount' => 50]);
        $request = ['service_action_id' => $action->id, 'number' => '01812565862', 'amount' => 10];

        try {
            app(TransactionService::class)->createRequest($request, $admin, 'customer');
            $this->fail('The customer panel keeps the minimum.');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('Minimum amount', $e->getMessage());
        }

        $tx = app(TransactionService::class)->createRequest($request, $admin, 'admin');   // POS: staff may send less
        $this->assertSame('10.00', $tx->amount);
    }

    protected function nagadCheckAction(\App\Models\ServiceAction $like): \App\Models\ServiceAction
    {
        return \App\Models\ServiceAction::create([
            'service_id' => $like->service_id, 'code' => \App\Services\Transactions\BalanceChecks::ACTION, 'name' => 'Check balance', 'ussd_code' => '*167#',
            'steps' => [['action' => 'dial', 'value' => '*167#'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]],
            'rules' => [], 'requires_pin' => true, 'is_active' => true, 'show_in_pos' => false,
        ]);
    }

    public function test_shared_receipt_checks_the_balance_and_is_not_counted_twice(): void
    {
        Storage::fake('public');
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-23 00:50', site_timezone()));   // just after the receipt (00:48)
        [$phone, $account, $action, $admin] = $this->nagadSetup();   // our balance 5000
        $action->update(['show_in_pos' => true]);
        $action->product->update(['min_amount' => null]);
        $this->nagadCheckAction($action);
        $this->actingAs($admin);

        // Shared: the phone is asked for the real balance, once for receipts shared together.
        $proof = app(SharedProofs::class)->record($phone, ['id' => 'share-5', 'package' => 'com.konasl.nagad'], UploadedFile::fake()->image('a.png'))['proof'];
        $check = $proof->balanceCheck;
        $this->assertSame(BalanceCheck::PENDING, $check->status);
        $this->assertNotNull($check->msg_id);
        $again = app(SharedProofs::class)->record($phone, ['id' => 'share-6', 'package' => 'com.konasl.nagad'], UploadedFile::fake()->image('b.png', 20, 20))['proof'];
        $this->assertSame($check->id, $again->balance_check_id);

        // The wallet says 4990: ৳10 went out on the app.
        app(\App\Services\Transactions\BalanceChecks::class)->applyResult(['msg_id' => $check->msg_id, 'status' => 'success', 'response' => 'Your current balance is Tk 4990.00']);
        $this->assertSame('4990.00', $account->fresh()->balance);
        $this->assertSame(BalanceCheck::GAP, $check->fresh()->status);

        Livewire::test(FromScreenshot::class)
            ->call('start', null, null, null, null, null, $proof->id)
            ->set('latin', self::SHARE_ENG)->set('text', self::SHARE_BOTH)->call('readText')
            ->assertSet('checkId', $check->id)      // the ৳10 the check found
            ->assertSet('counted', true)            // the wallet's 4990 already counts it
            ->assertSee('ওয়ালেটের ব্যালেন্স')
            ->set('actionId', (string) $action->id)->set('pin', '1234')
            ->call('save')->assertHasNoErrors();

        $tx = Transaction::where('trx_id', 'DLN28QORS4')->sole();
        $this->assertSame('4990.00', $account->fresh()->balance);   // not 4980: not counted twice
        $this->assertSame('5000.00', $tx->balance_before);
        $this->assertSame('4990.00', $tx->balance_after);
        $this->assertSame(BalanceCheck::EXPLAINED, $check->fresh()->status);
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_receipt_older_than_the_balance_moves_it(): void
    {
        [, $account, $action, $admin] = $this->nagadSetup();
        $account->setBalance(5000, 'ussd');          // checked before the receipt …
        $this->travel(1)->days();                    // … the receipt is from later
        $this->actingAs($admin);

        Livewire::test(FromScreenshot::class)->call('start', $account->id)
            ->set('text', "সেন্ড মানি\n01812565862\nসময় ট্রানজেকশন আইডি\n".now(site_timezone())->format('h:ia d/m/y')." AB12CD34EF\nসর্বমোট\n৳100.00")
            ->call('readText')
            ->assertSet('amount', '100')
            ->assertSet('counted', false);
    }

    public function test_gap_card_entry_keeps_the_checked_balance(): void
    {
        [, $account, $action, $admin] = $this->nagadSetup();
        $action->update(['show_in_pos' => true]);
        $action->product->update(['min_amount' => null]);
        $account->setBalance(4990, 'ussd');   // the check found ৳10 gone
        $gap = BalanceCheck::create(['agent_sim_service_id' => $account->id, 'status' => BalanceCheck::GAP, 'our_balance' => 5000, 'real_balance' => 4990, 'gap' => -10]);
        $this->actingAs($admin);

        Livewire::test(FromScreenshot::class)->call('start', $account->id, '-', '10', $gap->id)
            ->assertSet('counted', true)
            ->set('number', '01812565862')->set('actionId', (string) $action->id)->set('pin', '1234')
            ->call('save')->assertHasNoErrors();

        $this->assertSame('4990.00', $account->fresh()->balance);
    }

    protected function nagadSms(string $amount, string $trx, string $balance, string $time): string
    {
        return "Cash Out Received.\nAmount: Tk {$amount}\nCustomer: 0188***0859\nTxnID: {$trx}\nComm: Tk 0.00\nBalance: Tk {$balance}\n23/12/2026 {$time}";
    }

    public function test_a_gap_of_two_app_sends_is_found_receipt_by_receipt(): void
    {
        $tz = site_timezone();
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-23 09:00', $tz));
        [$phone, $account, $action, $admin] = $this->nagadSetup();
        $action->update(['show_in_pos' => true]);
        $action->product->update(['min_amount' => null]);
        $this->nagadCheckAction($action);
        $account->setBalance(1000, 'sms');
        $this->actingAs($admin);

        // 09:10 and 09:20: ৳200 + ৳200 sent on the app (no SMS). 09:30: a ৳100 cash out with its SMS says ৳700, not ৳1100.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-23 09:30', $tz));
        app(\App\Services\Agents\IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp, 'body' => $this->nagadSms('100.00', '76GAP0001', '700.00', '09:30')]);
        $check = BalanceCheck::sole();
        $this->assertSame('-400.00', $check->gap);
        app(\App\Services\Transactions\BalanceChecks::class)->applyResult(['msg_id' => $check->msg_id, 'status' => 'success', 'response' => 'Your balance is Tk 700.00']);
        $this->assertSame(BalanceCheck::GAP, $check->fresh()->status);
        $this->assertSame('700.00', $account->fresh()->balance);

        // Receipt 1 (09:10, ৳200): half of the gap; our balance stays the wallet's ৳700.
        Livewire::test(FromScreenshot::class)->call('start', $account->id)
            ->set('text', "সেন্ড মানি\n01812565862\nসময় ট্রানজেকশন আইডি\n09:10am 23/12/26 AA11BB22CC\nসর্বমোট\n৳200.00")
            ->call('readText')
            ->assertSet('checkId', $check->id)->assertSet('counted', true)
            ->set('actionId', (string) $action->id)->set('pin', '1234')
            ->call('save')->assertHasNoErrors();
        $check->refresh();
        $this->assertSame('200.00', $check->covered);
        $this->assertSame(BalanceCheck::GAP, $check->status);   // ৳200 still missing
        $this->assertSame(200.0, \App\Services\Transactions\BalanceChecks::remaining($check));

        // Receipt 2 — a wallet notice / text with no time: the rest of the gap.
        Livewire::test(FromScreenshot::class)->call('start', $account->id, null, null, null, "Send Money Tk 200.00 to 01812565862 successful. TrxID BB22CC33DD")
            ->assertSet('checkId', $check->id)->assertSet('counted', true)
            ->set('direction', '-')->set('actionId', (string) $action->id)->set('pin', '1234')
            ->call('save')->assertHasNoErrors();

        $check->refresh();
        $this->assertSame('400.00', $check->covered);
        $this->assertSame(BalanceCheck::EXPLAINED, $check->status);
        $this->assertSame('700.00', $account->fresh()->balance);   // never counted twice
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_a_late_sms_goes_into_the_gap_and_never_takes_the_balance_back(): void
    {
        $tz = site_timezone();
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-23 09:00', $tz));
        [$phone, $account, $action] = $this->nagadSetup();
        $this->nagadCheckAction($action);
        $account->setBalance(1000, 'sms');

        // 09:30: a ৳100 cash out says ৳1300 — ৳200 came in at 09:10 whose SMS hasn't come.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-23 09:30', $tz));
        app(\App\Services\Agents\IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp, 'body' => $this->nagadSms('100.00', '76GAP0002', '1300.00', '09:30')]);
        $check = BalanceCheck::sole();
        app(\App\Services\Transactions\BalanceChecks::class)->applyResult(['msg_id' => $check->msg_id, 'status' => 'success', 'response' => 'Your balance is Tk 1300.00']);
        $this->assertSame('200.00', $check->fresh()->gap);

        // 09:45: the 09:10 SMS arrives late (phone was offline).
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-23 09:45', $tz));
        app(\App\Services\Agents\IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD',
            'received_at' => \Illuminate\Support\Carbon::parse('2026-12-23 09:10', $tz)->timestamp, 'body' => $this->nagadSms('200.00', '76LATE001', '1200.00', '09:10')]);

        $late = PhoneSmsModel::latest('id')->first();
        $this->assertSame('money_in', $late->outcome);
        $this->assertNull($late->flag, 'a late SMS is not doubted for its old balance');
        $this->assertSame(1, Transaction::where('trx_id', '76LATE001')->count());
        $this->assertSame('1300.00', $account->fresh()->balance, 'its old ৳1200 never takes the balance back');
        $this->assertSame(1, BalanceCheck::count(), 'no new balance check for it');
        $check->refresh();
        $this->assertSame('200.00', $check->covered);
        $this->assertSame(BalanceCheck::EXPLAINED, $check->status);
        \Illuminate\Support\Carbon::setTestNow();
    }
}

