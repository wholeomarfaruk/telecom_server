<?php

namespace Tests\Feature;

use App\Livewire\Admin\Transactions\FromScreenshot;
use App\Livewire\Admin\Transactions\Pos;
use App\Models\BalanceCheck;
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
}
