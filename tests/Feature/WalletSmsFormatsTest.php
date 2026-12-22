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
use App\Models\UssdRuleSet;
use App\Models\User;
use App\Services\Agents\IncomingSms;
use App\Services\Agents\PhoneConnections;
use App\Services\Transactions\ActionPin;
use App\Services\Transactions\SmsTransactions;
use App\Services\Transactions\TransactionService;
use App\Services\Transactions\WalletSmsParser;
use App\Support\UssdScriptCheck;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\LibrarySeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Real SMS and USSD screens from the shop's phones (2025-03 → 2026-12):
 * every one must be read right and land on the right rule.
 */
class WalletSmsFormatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, LibrarySeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);
    }

    /** [wallet, SMS, rule code it must hit, amount, number or hint, trx id, balance] */
    public static function samples(): array
    {
        return [
            'bKash cash in' => ['bkash', "Cash In Tk 2,000.00 to 0173XXXX903 successful. Fee Tk 0.00. Balance Tk 138,404.16. TrxID DLM18F2GWD at 22/12/2026 20:06", 'bkash_confirm', 2000, '0173****903', 'DLM18F2GWD', 138404.16],
            'bKash cash out' => ['bkash', "Cash Out Tk 4,750.00 from 0163XXXX901 successful. Fee Tk 0.00. Balance Tk 144,990.28. TrxID DLM18JLSFF at 22/12/2026 21:19", 'bkacr', 4750, '0163****901', 'DLM18JLSFF', 144990.28],
            'bKash cashback' => ['bkash', "Congratulations! You have received Cashback Tk 2.00. Balance Tk 144,992.28. TrxID DLM78JLHSJ at 22/12/2026 21:19", 'bk_cashback', 2, null, 'DLM78JLHSJ', 144992.28],
            'bKash DM commission' => ['bkash', "You have received Tk 2.00 as Commission from DM343. Fee Tk 0.00. Balance Tk 14,531.35. TrxID DJ138LBZKN at 01/10/2026 17:04. Priyo CO Agent Incentive_29 SEP26", 'bk_commission', 2, null, 'DJ138LBZKN', 14531.35],
            'bKash registration commission' => ['bkash', "You have received Tk 18 as net (after tax) commission for customer registration. Balance Tk 126,986.48", 'bk_commission', 18, null, null, 126986.48],
            'bKash bank deposit' => ['bkash', "You have received deposit of Tk 50,000.00 from MTBL A/C 1301000106158. Fee Tk 0.00. Balance Tk 59,813.61. TrxID DKQ21SVIB8 at 26/11/2026 19:39", 'bk_bank_in', 50000, null, 'DKQ21SVIB8', 59813.61],
            'bKash to bank' => ['bkash', "You have transferred Tk 20,000.00 to MTBL A/C 1301000106158. Fee Tk 0.00. Balance Tk 30,745.81. TrxID DL98L6NV5M at 09/12/2026 12:27", 'bk_bank_out', 20000, null, 'DL98L6NV5M', 30745.81],
            'bKash send money in' => ['bkash', "You have received Tk 500.00 from Digivate IT_01575489688 01575489688. Fee Tk 0.00. Balance Tk 10,648.15. TrxID DHK4MW6M6G at 20/08/2026 18:18", 'bkpsr', 500, '01575489688', 'DHK4MW6M6G', 10648.15],
            'bKash bill request' => ['bkash', "Received Pay Bill request of Tk 1,985.00 at 29/03/2025 14:03 \nFee: Tk 0.00\nTrxID: CCT019VEH8\nOrg: DPDCprepaid \nA/C: 30114981 \nWait for confirmation.", 'bk_bill_request', 1985, null, 'CCT019VEH8', null],
            'bKash bill paid' => ['bkash', "Bill successfully paid.\nBiller: DPDCprepaid \nMMYYYY/Contact: 01722699751\nA/C: 30114981\nAmount: Tk 1,985.00 \nFee: Tk 0.00 \nTrxID: CCT019VEH8 at 29/03/2025 14:03", 'bkash_confirm', 1985, '30114981', 'CCT019VEH8', null],
            'bKash OTP' => ['bkash', "<#> Your registration reference number is 747960. Expires in 2 minutes. xNwWXPqBZRz", 'no_money_notice', null, null, null, null],
            'Nagad cash in' => ['nagad', "Cash In Successful.\nAmount: Tk 200.00\nCustomer: 016****2495\nTxnID: 76IXMUH0\nComm: Tk 0.78\nBalance: Tk 139389.17\n22/12/2026 21:19", 'nagad_confirm', 200, '016****2495', '76IXMUH0', 139389.17],
            'Nagad cash out' => ['nagad', "Cash Out Received.\nAmount: Tk 1000.00\nCustomer: 0188***0859\nTxnID: 76IJRQ1O\nComm: Tk 4.10\nBalance: Tk 52465.78\n20/12/2026 21:30", 'ngacr', 1000, '0188***0859', '76IJRQ1O', 52465.78],
            'Nagad B2B in' => ['nagad', "B2B Received. \nAmount: Tk 5000.00\nSender: 014****6120\nTrxID: 76IV1EV9\nBal: Tk 117773.85\n22/12/2026 16:10", 'ng_b2b', 5000, '014****6120', '76IV1EV9', 117773.85],
            'Nagad B2B out' => ['nagad', "B2B Transfer Successful.\nAmount: Tk 10000.00\nReceiver: 014****6120\nTrxID: 755U3BBD\nBal: Tk 31508.71\n02/04/2026 10:48", 'ng_b2b', 10000, '014****6120', '755U3BBD', 31508.71],
            'Rocket cash in' => ['rocket', "B2C: Cash-In to A/C: ***983 Tk220.00 Comm:Tk.93;, Your A/C Balance: Tk3,160.60 TxnId: 6791884161 Date:31-JUL-26 10:39:30 pm.", 'rocket_confirm', 220, null, '6791884161', 3160.60],
            'Rocket cash out' => ['rocket', "B2C: Cash-Out from A/C: ***634 Tk1,250.00 Comm:Tk5.25; A/C Balance: Tk18,308.44.TxnId: 6791142798 Date:31-JUL-26 06:38:02 pm. Download https://bit.ly/nexuspay", 'rkacr', 1250, null, '6791142798', 18308.44],
            'Rocket B2B in' => ['rocket', "B2B: Cash-In from A/C: ***022 Tk25,000.00, Your A/C Balance: Tk29,688.58.TxnId: 7105713119 Date:31-OCT-26 11:07:44 am.", 'rk_b2b', 25000, null, '7105713119', 29688.58],
            'Rocket opening commission' => ['rocket', "Your A/C has been credited by Comm:Tk15.65 for A/C opening of 018622746463. Dial 16216 for any help.", 'rk_commission', null, null, null, null],
            'GP recharge' => ['gp_recharge', "210: Recharge of 34.00 BDT to 8801354435150 is successful. Your new balance is 2,761.46 BDT. Transaction ID BD221226210637096887.", 'gp_recharge_confirm', 34, '01354435150', 'BD221226210637096887', 2761.46],
            'GP promo recharge' => ['gp_recharge', "210:Promo recharge 219.00 BDT to 8801315852643 is successful. You have received bonus of 3.00 BDT Your new balance is  3,733.40 BDT. Transaction ID BD201226122513130491.", 'gp_recharge_confirm', 219, '01315852643', 'BD201226122513130491', 3733.40],
            'GP postpaid bill' => ['gp_recharge', "210:Postpaid bill payment of 20.00 BDT to 8801724912631 is successful.Your new balance is 2,430.90 BDT.Transaction ID BD211226211411028022.", 'gp_recharge_confirm', 20, '01724912631', 'BD211226211411028022', 2430.90],
            'GP stock in' => ['gp_recharge', "You have successfully received 514.00 BDT. You have received uplifting commission of 14.14 BDT, Net Payable:499.86. Your Main Sale balance is 2,844.90 BDT. Transaction ID is CT221226110902099576", 'gp_stock_in', 514, null, 'CT221226110902099576', 2844.90],
            'GP SIM replacement' => ['gp_recharge', "You have received 4.5 Tk as SIM Replacement for Mob No: 1327368417 dated 24Aug26", 'gp_commission', 4.5, '01327368417', null, null],
            'GP withdrawn' => ['gp_recharge', "Operator has withdrawn amount of 115 BDT. Your new balance  is 7,469.40 BDT.Transaction ID is OW301126221301050133", 'gp_withdrawn', 115, null, 'OW301126221301050133', 7469.40],
            'GP FOC' => ['gp_recharge', "FOC transfer request of 20.56 BDT is successful. Your current product balance is: 2,865.460-20.56 Transaction ID OT221226144455167471", 'gp_foc', 20.56, null, 'OT221226144455167471', null],
            'GP duplicate' => ['gp_recharge', "Failed due to 115:Duplicate transaction detected. Ref no : BD231126202315138604", 'gp_duplicate', null, null, null, null],
            'GP failed' => ['gp_recharge', "Failed due to 4596:You do not have sufficient credit for this transaction. Ref no : BD081226111609148863", 'gp_recharge_confirm', null, null, null, null],
            'Robi recharge (English)' => ['robi_recharge', "Recharge 140 Tk to 1622431722 is successful. Transaction number is R261222.2013.340238.Your new balance is 2685.59 TAKA. Thank You.Minimum recharge for Robi/Airtel is 20TK.", 'robi_recharge_confirm', 140, '01622431722', 'R261222.2013.340238', 2685.59],
            'Robi recharge (Bangla)' => ['robi_recharge', "ট্রানজ্যাকশন নম্বর R261222.2113.340147 1861092048 নম্বরে  198 টাকা রিচার্জ  সফল হয়েছে৷ আপনার নতুন ব্যালেন্স হল 2891.05 টাকা।", 'robi_recharge_confirm', 198, '01861092048', 'R261222.2113.340147', 2891.05],
            'Robi stock in (Bangla)' => ['robi_recharge', "পণ্য (গুলি) স্থানান্তর EasyLoad: 30 টাকা 1848580049 দ্বারা সম্পন্ন হয়েছে৷ আপনার পণ্যের নতুন ব্যালেন্স EasyLoad: 3292.05 টাকা। লেনদেন আইডি হল CT261221.1812.390021", 'ra_stock_in', 30, '01848580049', 'CT261221.1812.390021', 3292.05],
            'Airtel stock in' => ['airtel_recharge', "Transfer of product(s) EasyLoad:1027.0 TAKA has been done by 1671285270. Your new balance of product(s) EasyLoad:3192.59 TAKA. Transaction ID is CT261217.1236.380073", 'ra_stock_in', 1027, '01671285270', 'CT261217.1236.380073', 3192.59],
            'Robi transfer details' => ['robi_recharge', "Transfer details.", 'no_money_notice', null, null, null, null],
            'BL recharge' => ['banglalink_recharge', "Recharge Request of TK 30 for mobile no 1923408213, transaction ID R261222.2058.210008 is successful. your account balance is TK 3430.20.", 'banglalink_recharge_confirm', 30, '01923408213', 'R261222.2058.210008', 3430.20],
            'BL stock in' => ['banglalink_recharge', "Transfer of product(s) eTopUP:205 has been done by 1908448925, net payable amount is 199.36. Your new balance of product(s) eTopUP:3766.20. Transaction ID is CT261222.1245.230014", 'bl_stock_in', 205, '01908448925', 'CT261222.1245.230014', 3766.20],
            'BL FOC' => ['banglalink_recharge', "6166:FOC transfer has been done for product(s) eTopUP:72.90, your new balance of product(s) eTopUP:4755.40 Transfer ID is OT260105.1511.280043.", 'bl_foc', 72.90, null, 'OT260105.1511.280043', 4755.40],
            'BL commission' => ['banglalink_recharge', "3031013:Amar offer commission of 2 TK for transfer ID R251202.1949.240157 has been credited. Your new balance is 10525.50 TK and adjustment ID is R251202.1949.240157UBM", 'bl_commission', null, null, 'R251202.1949.240157', 10525.50],
            'BL refund' => ['banglalink_recharge', "221:Your account has been credited back for failed transaction number R250328.1120.25008f to transfer 30 TK to 1302264607. Your current balance is 53062.80 TK.", 'bl_refund', 30, '01302264607', 'R250328.1120.25008f', 53062.80],
            'Robi refund' => ['robi_recharge', "Your account has been credited back for failed transaction number R250412.2237.5100ee to transfer 50 TAKA to 1627900459. Your current balance is 13462.02 TAKA. Minimum recharge for Robi/Airtel is 20TK.", 'ra_refund', 50, '01627900459', 'R250412.2237.5100ee', 13462.02],
        ];
    }

    #[DataProvider('samples')]
    public function test_real_sms_is_read_and_hits_its_rule(string $wallet, string $body, string $rule, ?float $amount, ?string $number, ?string $trx, ?float $balance): void
    {
        $result = app(SmsTransactions::class)->preview(Service::where('code', $wallet)->sole(), $body);
        $parsed = $result['parsed'];

        $this->assertSame($rule, $result['rule']?->code);
        $this->assertEqualsWithDelta($amount, $parsed['amount'] ?? null, 0.001);
        $this->assertSame($number, $parsed['number'] ?? $parsed['number_hint'] ?? null);
        $this->assertSame($trx !== null ? strtoupper($trx) : null, $parsed['trx_id'] ?? null);
        $this->assertEqualsWithDelta($balance, $parsed['balance'] ?? null, 0.001);
    }

    public function test_hidden_number_fits_only_its_own_number(): void
    {
        $parsed = ['number' => null, 'number_hint' => '016****2495'];
        $this->assertTrue(WalletSmsParser::numberFits($parsed, '01632402495'));
        $this->assertTrue(WalletSmsParser::numberFits($parsed, '+8801632402495'));
        $this->assertFalse(WalletSmsParser::numberFits($parsed, '01632402496'));
        $this->assertFalse(WalletSmsParser::numberFits($parsed, '01732402495'));
        $this->assertNull(WalletSmsParser::numberFits(['number' => null, 'number_hint' => null], '01632402495'));
    }

    public function test_nagad_cash_in_with_a_hidden_number_confirms_the_right_request(): void
    {
        [$phone, $account, $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $other = $service->createRequest(['service_action_id' => $action->id, 'number' => '01811222333', 'amount' => 200], $admin);
        $mine = $service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin);
        foreach ([$other, $mine] as $tx) {
            $service->send($tx, $admin, '1234', 'paid');
            $service->applyResult($phone, ['transaction' => $tx->reference, 'status' => 'waiting', 'response' => 'processing']);
        }

        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp,
            'body' => "Cash In Successful.\nAmount: Tk 200.00\nCustomer: 016****2495\nTxnID: 76IXMUH0\nComm: Tk 0.78\nBalance: Tk 4800.78\n22/12/2026 21:19"]);

        $this->assertSame(Transaction::SUCCESSFUL, $mine->fresh()->status);
        $this->assertSame('76IXMUH0', $mine->fresh()->trx_id);
        $this->assertSame(Transaction::WAITING, $other->fresh()->status);
    }

    public function test_refund_sms_sends_the_request_to_check_and_never_confirms_it(): void
    {
        [$phone, $account, $action, $admin] = $this->nagadSetup();
        $wallet = Service::where('code', 'banglalink_recharge')->sole();
        $account->update(['service_id' => $wallet->id, 'balance' => 1000]);
        $action->update(['service_id' => $wallet->id, 'product_id' => Product::where('code', 'mobile_recharge')->value('id'), 'code' => 'bl_recharge']);
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01902264607', 'amount' => 30], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $tx->reference, 'status' => 'waiting', 'response' => 'processing']);

        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'iTopUP', 'received_at' => now()->timestamp,
            'body' => '221:Your account has been credited back for failed transaction number R250328.1120.25008f to transfer 30 TK to 1902264607. Your current balance is 1000.00 TK.']);

        $tx->refresh();
        $this->assertSame(Transaction::REVIEW, $tx->status);
        $this->assertStringContainsString('Operator refunded', $tx->status_reason);
        $this->assertSame('refunded', \App\Models\PhoneSms::latest('id')->value('outcome'));

        // Already successful: kept, but flagged.
        $done = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01902264608', 'amount' => 40], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $done->reference, 'status' => 'successful', 'response' => 'ok']);
        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'iTopUP', 'received_at' => now()->timestamp + 9,
            'body' => '221:Your account has been credited back for failed transaction number R250328.1121.240149 to transfer 40 TK to 1902264608. Your current balance is 1040.00 TK.']);
        $this->assertSame(Transaction::SUCCESSFUL, $done->fresh()->status);
        $this->assertStringContainsString('Operator refunded', $done->fresh()->flag_reason);
    }

    public function test_duplicate_notice_waits_and_the_sms_goes_to_the_one_that_went(): void
    {
        [$phone, , $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $sms = fn (string $trx, string $balance, int $at) => app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp + $at,
            'body' => "Cash In Successful.\nAmount: Tk 200.00\nCustomer: 016****2495\nTxnID: {$trx}\nComm: Tk 0.78\nBalance: Tk {$balance}\n22/12/2026 21:19"]);
        $duplicate = 'Possible duplicate request, call 16247 for details.';

        // Same request sent again: the wallet says "duplicate" — its SMS confirms it.
        $again = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $again->reference, 'status' => 'waiting', 'response' => $duplicate]);
        $this->assertTrue($again->fresh()->isDuplicateNotice());
        $sms('76IXAAA1', '4800.78', 1);
        $this->assertSame(Transaction::SUCCESSFUL, $again->fresh()->status);

        // Two requests, same number + amount: the first went (no SMS yet), the second is refused as a repeat.
        $first = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $first->reference, 'status' => 'successful', 'response' => 'Cash In Tk 200.00 to 01632402495 is successful.']);
        $second = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $service->applyResult($phone, ['transaction' => $second->reference, 'status' => 'waiting', 'response' => $duplicate]);

        $sms('76IXBBB2', '4601.56', 2);
        $this->assertSame('76IXBBB2', $first->fresh()->trx_id, 'the SMS belongs to the one that went');
        $this->assertSame(Transaction::WAITING, $second->fresh()->status, 'the repeat is not counted twice');
    }

    public function test_job_put_back_in_the_phones_line_keeps_waiting_with_its_reason(): void
    {
        [$phone, , $action, $admin] = $this->nagadSetup();
        $service = app(TransactionService::class);
        $tx = $service->send($service->createRequest(['service_action_id' => $action->id, 'number' => '01632402495', 'amount' => 200], $admin), $admin, '1234', 'paid');
        $msgId = $tx->fresh()->job_msg_id;
        app(\App\Services\Agents\AgentMessenger::class)->receive($phone, 'app-received', ['msg_id' => $msgId]);

        $service->applyJobStatus($phone, ['msg_id' => $msgId, 'state' => 'queued', 'position' => 2,
            'note' => 'Connection problem or invalid MMI code. — trying again in 5 s (1/2)']);

        $tx->refresh();
        $this->assertSame(Transaction::PROCESSING, $tx->status);
        $this->assertSame("Waiting in the phone's line (#2) — Connection problem or invalid MMI code. — trying again in 5 s (1/2)", $tx->status_reason);
    }

    public function test_balance_only_sms_updates_the_balance_and_makes_no_entry(): void
    {
        [$phone, $account] = $this->nagadSetup();

        app(IncomingSms::class)->record($phone, ['slot' => 1, 'from' => 'NAGAD', 'received_at' => now()->timestamp,
            'body' => "B2B Received. \nAmount: Tk 5000.00\nSender: 014****6120\nTrxID: 76IV1EV9\nBal: Tk 10000.00\n22/12/2026 16:10"]);

        $this->assertSame('10000.00', $account->fresh()->balance);
        $this->assertSame(0, Transaction::count());
    }

    public function test_seeded_ussd_rules_are_valid_and_stop_on_real_screens(): void
    {
        $sets = UssdRuleSet::all()->keyBy('name');
        foreach ($sets as $set) {
            $this->assertNull(UssdScriptCheck::rulesError($set->rules), $set->name);
        }

        $screens = [
            ['bKash errors', 'Connection problem or invalid MMI code.', 'retry'],
            ['GP recharge (FlexiLoad)', 'Connection problem or invalid MMI code.', 'retry'],
            ['bKash errors', 'Invalid bKash Account No.', 'abort'],
            ['bKash errors', 'The feature is not supported for this product.', 'abort'],
            ['bKash errors', 'Payee limit exceeded.', 'abort'],
            ['bKash errors', 'Possible duplicate request, call 16247 for details.', 'wait'],
            ['Robi/Airtel recharge (EasyLoad)', 'Recharge failed. Reason: The mobile number 1832681643 cannot use the same recharge service within 2.00 minutes of last successful transaction as last', 'wait'],
            ['bKash errors', 'Amount too low to transact.', 'abort'],
            ['bKash errors', 'The destination account is in a state which prohibits the execution of the transaction.', 'abort'],
            ['bKash errors', 'Enter Reference:', 'reply'],
            ['Nagad errors', 'You do not have a registered Nagad account. Please visit nearest Nagad uddokta or call 16167.', 'abort'],
            ['Nagad errors', 'The customer is currently restricted and needs to update KYC.', 'abort'],
            ['Nagad errors', 'Maximum monthly transaction amount exceeded. Call 16167 for more information.', 'abort'],
            ['Nagad errors', 'Something went wrong. Please wait for while and try again.', 'wait'],
            ['Rocket errors', "Mobile account does not exist.\n1.Main menu\n0.LogOut\nSelect Your option", 'abort'],
            ['Rocket errors', "Monthly total amount limit exceed.\n1.Main menu\n0.LogOut", 'abort'],
            ['GP recharge (FlexiLoad)', 'Recharge request of TK 34 for mobile no. 01354435150, transaction ID BD06 is underprocess, you will get confirmation message shortly.', 'wait'],
            ['GP recharge (FlexiLoad)', 'Subscriber Number not found.', 'abort'],
            ['Robi/Airtel recharge (EasyLoad)', 'Recharge failed. Reason: Recharge attempted from restricted number', 'abort'],
            ['Robi/Airtel recharge (EasyLoad)', 'Your request is sent for processing and will notified by SMS. Thanks', 'wait'],
            ['Robi/Airtel recharge (EasyLoad)', "1. _M_TK49: 70MIN, 2Days (C:0)\n2. _M_TK49: 65MIN, 2Days (C:0)", 'ask_user'],
            ['Banglalink recharge (iTopUP)', 'The mobile number 1916856938 cannot use the any recharge service within 3.00 minutes of last successful transaction as last transfer amount is same as current requested amount.', 'wait'],
            ['Banglalink recharge (iTopUP)', '17017:Your request cannot be processed at this time, please try again later.', 'abort'],
        ];
        foreach ($screens as [$set, $screen, $action]) {
            $rule = collect($sets[$set]->rules)->first(fn ($r) => preg_match(\App\Models\SmsRule::toPcre($r['match']), $screen) === 1);
            $this->assertSame($action, $rule['action'] ?? null, "{$set}: {$screen}");
        }

        // Success screens stop nothing.
        foreach (['Cash In Tk 200.00 to 01632402495 is successful.', 'Recharge Successful'] as $screen) {
            foreach ($sets as $set) {
                $this->assertNull(collect($set->rules)->first(fn ($r) => $r['action'] !== 'reply' && preg_match(\App\Models\SmsRule::toPcre($r['match']), $screen) === 1), "{$set->name}: {$screen}");
            }
        }
    }

    public function test_seeding_twice_keeps_one_link_per_wallet(): void
    {
        $this->seed(ServiceSeeder::class);
        $rule = \App\Models\SmsRule::where('code', 'ra_stock_in')->sole();
        $this->assertEqualsCanonicalizing(['robi_recharge', 'airtel_recharge'], $rule->wallets()->pluck('code')->all());
        $this->assertSame(1, \App\Models\SmsRule::where('code', 'no_money_notice')->count());
    }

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
