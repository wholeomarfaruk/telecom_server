<?php

namespace Tests\Feature;

use App\Livewire\Admin\Customers\CustomerDetail;
use App\Livewire\Admin\Customers\FaceApprovals;
use App\Livewire\Customer\Panel;
use App\Models\CustomerAccount;
use App\Models\CustomerFace;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Customers\FaceBook;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The customer panel knows a customer by face only to bring up their numbers
 * (quick requests). New faces wait for staff; staff can capture one too.
 */
class CustomerFaceTest extends TestCase
{
    use RefreshDatabase;

    protected ServiceAction $sendMoney;

    protected User $kiosk;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ServiceSeeder::class, ProductSeeder::class, \Database\Seeders\ProfileTypeSeeder::class]);
        Storage::fake('local');

        $wallet = Service::where('code', 'bkash')->sole();
        $this->sendMoney = ServiceAction::create([
            'service_id' => $wallet->id, 'product_id' => Product::where('code', 'cash_in')->value('id'),
            'code' => 'cash_in', 'name' => 'Cash in', 'ussd_code' => '*247#',
            'steps' => [['action' => 'dial', 'value' => '*247#'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]],
            'rules' => [], 'requires_pin' => true,
        ]);

        $this->kiosk = User::factory()->create(['name' => 'Counter tablet']);
        $this->kiosk->assignRole('customer');
        $this->kiosk->panels()->attach(4);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('superadmin');
        $this->admin->panels()->attach(1);
    }

    /** A face code like the browser's: 1024 numbers; the same person = the same base with a little noise. */
    protected function face(int $seed, float $noise = 0.0): array
    {
        mt_srand($seed);
        $base = array_map(fn () => mt_rand(-1000, 1000) / 1000, range(1, 1024));
        mt_srand();

        return array_map(fn ($v) => $v + ($noise ? mt_rand(-1000, 1000) / 1000 * $noise : 0), $base);
    }

    protected function customer(string $name, string $phone): Profile
    {
        $type = \App\Models\ProfileType::where('slug', 'customer')->sole();

        return app(\App\Services\ProfileService::class)->create(['first_name' => $name, 'display_name' => $name, 'phone' => $phone, 'country_code' => '+880'], [$type->id => []]);
    }

    protected function photo(): string
    {
        $img = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($img);

        return 'data:image/jpeg;base64,' . base64_encode(ob_get_clean());
    }

    public function test_face_codes_are_checked_and_matched_like_human(): void
    {
        $this->assertNull(FaceBook::code([1, 2, 3]));
        $this->assertNull(FaceBook::code(array_fill(0, 1024, 'x')));
        $code = FaceBook::code($this->face(1));
        $this->assertCount(1024, FaceBook::unpack($code));

        $this->assertSame(1.0, FaceBook::similarity($this->face(1), $this->face(1)));
        $this->assertGreaterThan(0.9, FaceBook::similarity($this->face(1), $this->face(1, 0.02)));
        $this->assertLessThan(0.3, FaceBook::similarity($this->face(1), $this->face(2)));

        $karim = $this->customer('Karim', '01911223344');
        $rahim = $this->customer('Rahim', '01700000000');
        $book = app(FaceBook::class);
        $book->addCode($karim, $code, 'admin', null, $this->admin);
        $book->addCode($rahim, FaceBook::code($this->face(2)), 'admin', null, $this->admin);

        $this->assertSame($karim->id, $book->match(FaceBook::code($this->face(1, 0.02)))['profile_id']);
        $this->assertSame($rahim->id, $book->match(FaceBook::code($this->face(2, 0.02)))['profile_id']);
        $this->assertNull($book->match(FaceBook::code($this->face(3))), 'a stranger is nobody');
    }

    public function test_a_known_face_brings_up_their_numbers_this_service_first_and_the_request_is_theirs(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        app(FaceBook::class)->addCode($karim, FaceBook::code($this->face(1)), 'admin', null, $this->admin);
        $productId = $this->sendMoney->product_id;
        // Used with this service: 01811222333 three times at ৳500, 01822000111 once. Another number saved (mother's).
        foreach ([['01811222333', 500], ['01822000111', 300], ['01811222333', 500], ['01811222333', 1000]] as [$n, $a]) {
            Transaction::forceCreate(['reference' => 'R' . $n . $a . mt_rand(), 'kind' => 'request', 'direction' => '-', 'status' => Transaction::SUCCESSFUL,
                'product_id' => $productId, 'service_action_id' => $this->sendMoney->id, 'customer_number' => $n, 'amount' => $a, 'profile_id' => $karim->id]);
        }
        CustomerAccount::create(['profile_id' => $karim->id, 'kind' => 'mobile', 'number' => '01633000999', 'relation' => 'mother', 'last_used_at' => now()->subYear()]);

        $page = Livewire::actingAs($this->kiosk)->test(Panel::class)
            ->call('faceSeen', $this->face(1, 0.02), $this->photo())
            ->assertSet('faceProfileId', $karim->id)->assertSee('Karim')
            ->call('choose', $this->sendMoney->id);

        $quick = $page->instance()->quickNumbers();
        $this->assertSame(['01811222333', '01822000111', '01633000999'], array_column($quick, 'number'), 'this service first, then their other numbers');
        $this->assertSame(500.0, $quick[0]['amount'], 'the amount they send again and again');
        $this->assertNull($quick[1]['amount'], 'once is not regular');
        $this->assertSame('Mother', $quick[2]['label']);
        $page->assertSee('018••••2333');

        // Number with its usual amount: straight to the check screen, then send.
        $page->call('pickNumber', 0, true)->assertSet('number', '01811222333')->assertSet('amount', '500')->assertSet('step', 5)
            ->call('submit')->assertHasNoErrors()->assertSet('step', 1)->assertSet('faceProfileId', null);

        $tx = Transaction::where('channel', 'customer')->latest('id')->first();
        $this->assertSame($karim->id, $tx->profile_id);
        $this->assertNotNull($tx->face_score);
        $this->assertSame(0, CustomerFace::where('status', CustomerFace::PENDING)->count(), 'a known face asks nobody');
        $this->assertSame([], Storage::disk('local')->files('faces/tmp'), 'its photo is not kept');

        // The check command (live has no tinker) shows the same chips.
        $this->artisan('faces:check', ['name' => 'Karim'])->expectsOutputToContain('01811222333')->assertSuccessful();
    }

    public function test_a_new_face_waits_for_staff_once_and_staff_link_it(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        CustomerAccount::create(['profile_id' => $karim->id, 'kind' => 'mobile', 'number' => '01811222333', 'relation' => 'self']);

        foreach ([0.02, 0.03] as $noise) {   // the same new face on two requests
            Livewire::actingAs($this->kiosk)->test(Panel::class)
                ->call('faceSeen', $this->face(5, $noise), $this->photo())->assertSet('faceProfileId', null)
                ->call('choose', $this->sendMoney->id)->set('number', '01811222333')->call('toAmount')
                ->set('amount', '200')->call('toConfirm')->call('submit')->assertHasNoErrors();
        }

        $face = CustomerFace::where('status', CustomerFace::PENDING)->sole();
        $this->assertSame(2, $face->seen);
        $this->assertSame($karim->id, $face->suggested_profile_id, "the request's customer");
        Storage::disk('local')->assertExists($face->photo_path);

        $this->actingAs($this->admin)->get(route('admin.customers.faces'))->assertOk()->assertSee('This is Karim');
        $this->get(route('admin.customers.faces.photo', $face))->assertOk();

        Livewire::actingAs($this->admin)->test(FaceApprovals::class)->call('link', $face->id);
        $this->assertSame(CustomerFace::APPROVED, $face->fresh()->status);
        $this->assertSame($karim->id, app(FaceBook::class)->match(FaceBook::code($this->face(5, 0.01)))['profile_id']);

        // Removed: the photo goes too.
        $other = CustomerFace::create(['status' => CustomerFace::PENDING, 'embedding' => FaceBook::code($this->face(9))]);
        Livewire::actingAs($this->admin)->test(FaceApprovals::class)->call('reject', $other->id);
        $this->assertNull($other->fresh());
        $this->actingAs($this->kiosk)->get(route('admin.customers.faces.photo', $face))->assertForbidden();
    }

    public function test_staff_capture_a_face_here_or_on_the_tablet(): void
    {
        $karim = $this->customer('Karim', '01911223344');

        Livewire::actingAs($this->admin)->test(CustomerDetail::class, ['profile' => $karim])
            ->call('openFace')->assertSee('Counter tablet')
            ->call('saveFace', [$this->face(1), $this->face(1, 0.01), $this->face(1, 0.02)], $this->photo())
            ->assertSet('faceModal', false);
        $this->assertSame(3, CustomerFace::where('profile_id', $karim->id)->count());
        $this->assertSame(1, CustomerFace::where('profile_id', $karim->id)->whereNotNull('photo_path')->count(), 'one photo per customer');

        // On the tablet: staff ask, the tablet shows it on its next refresh and saves.
        $page = Livewire::actingAs($this->admin)->test(CustomerDetail::class, ['profile' => $karim])
            ->call('openFace')->call('askTablet', $this->kiosk->id)->assertSet('faceTablet', $this->kiosk->id);
        $ask = FaceBook::tabletAsk($this->kiosk->id);

        // Its camera, live on the staff's screen: frames go through the cache only.
        $live = route('admin.customers.faces.live', $this->kiosk->id);
        // Tablet and staff are different browsers (each session is locked to its panel).
        $as = function (User $u) { $this->flushSession(); return $this->actingAs($u); };
        $as($this->admin)->getJson($live)->assertJson(['frame' => null, 'shooting' => false]);
        $as($this->kiosk)->postJson(route('customer.face.frame'), ['token' => 'wrong', 'frame' => 'data:image/jpeg;base64,AAAA'])->assertJson(['stop' => true]);
        $as($this->kiosk)->postJson(route('customer.face.frame'), ['token' => $ask['token'], 'frame' => 'data:image/jpeg;base64,AAAA'])->assertJson(['shoot' => false]);
        $as($this->admin)->getJson($live)->assertJson(['frame' => 'data:image/jpeg;base64,AAAA']);
        $other = User::factory()->create();
        $other->assignRole('superadmin');
        $other->panels()->attach(1);
        $as($other)->getJson($live)->assertJson(['gone' => true]);   // only who asked sees it
        $page->call('shootTablet');
        $as($this->kiosk)->postJson(route('customer.face.frame'), ['token' => $ask['token'], 'frame' => 'data:image/jpeg;base64,AAAA', 'state' => 'far'])->assertJson(['shoot' => true]);
        $as($this->admin)->getJson($live)->assertJson(['state' => 'far', 'shooting' => true]);

        Livewire::actingAs($this->kiosk)->test(Panel::class)->assertSee('Camera on')->assertSee('স্টাফ চেহারা সেভ করছেন')
            ->call('enrollFace', 'wrong-token', [$this->face(1)], null)
            ->call('enrollFace', $ask['token'], [$this->face(1, 0.03)], $this->photo());
        $this->assertNull(FaceBook::tabletAsk($this->kiosk->id));
        $this->assertSame(4, CustomerFace::where('profile_id', $karim->id)->count());
        $as($this->kiosk)->postJson(route('customer.face.frame'), ['token' => $ask['token'], 'frame' => 'data:image/jpeg;base64,AAAA'])->assertJson(['stop' => true]);
        $this->assertNull(FaceBook::frame($this->kiosk->id), 'no frame kept after');
        $page->call('checkTablet')->assertSet('faceTablet', null)->assertDispatched('toast', fn ($n, $p) => str_contains($p[0]['message'] ?? '', 'Face saved'));

        Livewire::actingAs($this->admin)->test(CustomerDetail::class, ['profile' => $karim])->call('forgetFaces');
        $this->assertSame(0, CustomerFace::where('profile_id', $karim->id)->count());
    }

    public function test_staff_save_a_requests_number_to_its_customer_from_the_pos(): void
    {
        $karim = $this->customer('Karim', '01911223344');
        $tx = Transaction::forceCreate(['reference' => 'TXSAVE1', 'kind' => 'request', 'direction' => '-', 'status' => Transaction::REQUESTED,
            'product_id' => $this->sendMoney->product_id, 'service_id' => $this->sendMoney->service_id, 'service_action_id' => $this->sendMoney->id,
            'customer_number' => '01811222333', 'amount' => 100, 'profile_id' => $karim->id, 'channel' => 'customer']);

        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Transactions\Pos::class)
            ->assertSee('+ Save to Karim')
            ->call('saveNumberToCustomer', $tx->id)
            ->assertDontSee('+ Save to Karim');
        $this->assertTrue(CustomerAccount::where('profile_id', $karim->id)->where('number', '01811222333')->exists());
    }

    public function test_the_panel_works_as_before_when_the_camera_is_off(): void
    {
        \App\Models\Setting::set('enabled', false, FaceBook::GROUP);
        $karim = $this->customer('Karim', '01911223344');
        app(FaceBook::class)->addCode($karim, FaceBook::code($this->face(1)), 'admin', null, $this->admin);

        Livewire::actingAs($this->kiosk)->test(Panel::class)
            ->call('faceSeen', $this->face(1), null)->assertSet('faceProfileId', null)
            ->assertDontSee('face-models');
    }
}
