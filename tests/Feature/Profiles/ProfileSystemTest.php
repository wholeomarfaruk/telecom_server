<?php

namespace Tests\Feature\Profiles;

use App\Enums\User\Status as UserStatus;
use App\Livewire\Admin\Profiles\ProfileForm;
use App\Livewire\Admin\Profiles\ProfileTypes;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Models\User;
use App\Services\ProfileService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProfileTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileSystemTest extends TestCase
{
    use RefreshDatabase;

    protected ProfileService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class, ProfileTypeSeeder::class]);
        $this->service = app(ProfileService::class);
    }

    protected function superadmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('superadmin');
        $user->panels()->attach(1);

        return $user;
    }

    protected function typeId(string $slug): int
    {
        return ProfileType::where('slug', $slug)->value('id');
    }

    /* ─────────────── Service ─────────────── */

    public function test_codes_are_sequential_per_type(): void
    {
        $a = $this->service->create(['first_name' => 'Ann'], [$this->typeId('customer') => []]);
        $b = $this->service->create(['first_name' => 'Bob'], [$this->typeId('customer') => []]);
        $v = $this->service->create(['kind' => 'organization', 'company_name' => 'Acme'], [$this->typeId('vendor') => []]);

        $this->assertSame('CUS-00001', $a->codeFor('customer'));
        $this->assertSame('CUS-00002', $b->codeFor('customer'));
        $this->assertSame('VEN-00001', $v->codeFor('vendor'));
        $this->assertSame('Acme', $v->display_name);
        $this->assertSame('Ann', $a->display_name);
    }

    public function test_one_profile_can_hold_multiple_types_and_keeps_codes_on_resync(): void
    {
        $customer = $this->typeId('customer');
        $vendor = $this->typeId('vendor');

        $p = $this->service->create(['first_name' => 'Multi'], [$customer => ['credit_limit' => '500']]);
        $this->service->update($p, [], [$customer => ['credit_limit' => '900'], $vendor => []]);
        $p = $p->fresh('types');

        $this->assertTrue($p->hasType('customer'));
        $this->assertTrue($p->hasType('vendor'));
        $this->assertSame('CUS-00001', $p->codeFor('customer'));
        $this->assertSame(900, $p->metaFor('customer', 'credit_limit'));

        // Removing a type drops its assignment; the other stays intact.
        $this->service->update($p, [], [$vendor => []]);
        $p = $p->fresh('types');
        $this->assertFalse($p->hasType('customer'));
        $this->assertSame('VEN-00001', $p->codeFor('vendor'));
    }

    public function test_of_type_scope(): void
    {
        $this->service->create(['first_name' => 'C'], [$this->typeId('customer') => []]);
        $this->service->create(['first_name' => 'E'], [$this->typeId('employee') => []]);

        $this->assertSame(['C'], Profile::ofType('customer')->pluck('display_name')->all());
        $this->assertSame(2, Profile::ofType(['customer', 'employee'])->count());
    }

    public function test_unknown_meta_keys_are_dropped(): void
    {
        $p = $this->service->create(['first_name' => 'X'], [$this->typeId('customer') => ['credit_limit' => 10, 'hacker' => 'x']]);

        $this->assertSame(['customer_group' => null, 'credit_limit' => 10], $p->assignmentFor('customer')->meta);
    }

    /* ─────────────── Login ─────────────── */

    public function test_enable_login_creates_user_with_type_defaults(): void
    {
        $p = $this->service->create(['first_name' => 'Emp', 'email' => 'emp@example.com'], [$this->typeId('employee') => []]);

        $user = $this->service->enableLogin($p, ['password' => 'secret-pass']);

        $this->assertSame($user->id, $p->fresh()->user_id);
        $this->assertTrue($user->hasRole('admin'));
        $this->assertTrue($user->hasPanel('admin'));
        $this->assertSame('emp@example.com', $user->email);
    }

    public function test_enable_login_is_refused_for_types_without_login(): void
    {
        $p = $this->service->create(['kind' => 'organization', 'company_name' => 'V', 'email' => 'v@example.com'], [$this->typeId('vendor') => []]);

        $this->expectException(\InvalidArgumentException::class);
        $this->service->enableLogin($p, ['password' => 'secret-pass']);
    }

    public function test_disabled_login_cannot_sign_in(): void
    {
        $p = $this->service->create(['first_name' => 'Cus', 'email' => 'cus@example.com'], [$this->typeId('customer') => []]);
        $this->service->enableLogin($p, ['password' => 'secret-pass']);
        $this->service->disableLogin($p->fresh('user'));

        $this->assertSame(UserStatus::INACTIVE, $p->fresh()->user->status);

        $this->post('/login', ['email' => 'cus@example.com', 'password' => 'secret-pass'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        // Re-enable → can sign in again.
        $this->service->enableLogin($p->fresh(['types', 'user']));
        $p->fresh()->user->panels()->syncWithoutDetaching([4]); // customer panel
        $this->post('/login', ['email' => 'cus@example.com', 'password' => 'secret-pass']);
        $this->assertAuthenticated();
    }

    public function test_deleting_profile_disables_its_login(): void
    {
        $p = $this->service->create(['first_name' => 'D', 'email' => 'd@example.com'], [$this->typeId('customer') => []]);
        $user = $this->service->enableLogin($p, ['password' => 'secret-pass']);

        $this->service->delete($p->fresh('user'));

        $this->assertSoftDeleted($p);
        $this->assertSame(UserStatus::INACTIVE, $user->fresh()->status);
    }

    public function test_public_registration_creates_customer_profile(): void
    {
        if (! Features::enabled(Features::registration())) {
            $this->markTestSkipped('Registration support is not enabled.');
        }

        $this->post('/register', [
            'name' => 'New Person',
            'email' => 'new@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terms' => Jetstream::hasTermsAndPrivacyPolicyFeature(),
        ]);

        $profile = User::where('email', 'new@example.com')->first()->profile;
        $this->assertNotNull($profile);
        $this->assertTrue($profile->hasType('customer'));
    }

    /* ─────────────── Admin UI ─────────────── */

    public function test_admin_pages_render(): void
    {
        $this->actingAs($this->superadmin());

        $this->get(route('admin.profiles.index'))->assertOk()->assertSee('Customers');
        $this->get(route('admin.profiles.index', ['type' => 'employee']))->assertOk();
        $this->get(route('admin.profiles.types'))->assertOk()->assertSee('Employee');
        $this->get(route('admin.profiles.create', ['type' => 'customer']))->assertOk()->assertSee('Customer details');

        $p = $this->service->create(['first_name' => 'Edit Me'], [$this->typeId('customer') => []]);
        $this->get(route('admin.profiles.edit', $p))->assertOk()->assertSee('CUS-00001');
    }

    public function test_pages_require_permission(): void
    {
        $user = User::factory()->create();
        $user->panels()->attach(1); // admin panel, but no profile permissions

        $this->actingAs($user)->get(route('admin.profiles.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.profiles.types'))->assertForbidden();
    }

    public function test_form_creates_profile_with_login_and_custom_fields(): void
    {
        Notification::fake();
        $this->actingAs($this->superadmin());
        $employee = $this->typeId('employee');

        Livewire::test(ProfileForm::class)
            ->call('toggleType', $employee)
            ->set('first_name', 'Rahim')
            ->set('last_name', 'Uddin')
            ->set('email', 'rahim@example.com')
            ->set("meta.$employee.department", 'Sales')
            ->set("meta.$employee.employment_type", 'Full-time')
            ->set('loginEnabled', true)
            ->set('loginSendInvite', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $profile = Profile::where('display_name', 'Rahim Uddin')->firstOrFail();
        $this->assertSame('Sales', $profile->metaFor('employee', 'department'));
        $this->assertNotNull($profile->user);
        $this->assertSame('rahim@example.com', $profile->user->email);
        $this->assertTrue($profile->user->hasRole('admin'));
    }

    public function test_form_validates_type_selection_and_custom_select_options(): void
    {
        $this->actingAs($this->superadmin());
        $employee = $this->typeId('employee');

        Livewire::test(ProfileForm::class)
            ->set('first_name', 'No Type')
            ->call('save')
            ->assertHasErrors(['selectedTypes']);

        Livewire::test(ProfileForm::class)
            ->call('toggleType', $employee)
            ->set('first_name', 'Bad Option')
            ->set("meta.$employee.employment_type", 'Astronaut')
            ->call('save')
            ->assertHasErrors(["meta.$employee.employment_type"]);
    }

    public function test_admin_can_create_new_profile_type_with_fields(): void
    {
        $this->actingAs($this->superadmin());

        Livewire::test(ProfileTypes::class)
            ->call('create')
            ->set('name', 'Patient')
            ->assertSet('slug', 'patient')
            ->assertSet('code_prefix', 'PAT')
            ->call('addField')
            ->set('fields.0.label', 'Blood Group')
            ->assertSet('fields.0.key', 'blood_group')
            ->set('fields.0.type', 'select')
            ->set('fields.0.options_text', 'A+, B+, O+')
            ->call('save')
            ->assertHasNoErrors();

        $type = ProfileType::where('slug', 'patient')->firstOrFail();
        $this->assertSame(['A+', 'B+', 'O+'], $type->normalizedFields()[0]['options']);
        $this->assertSame('PAT-00001', $this->service->create(['first_name' => 'P'], [$type->id => ['blood_group' => 'O+']])->codeFor('patient'));
    }

    public function test_type_in_use_cannot_be_deleted(): void
    {
        $this->actingAs($this->superadmin());
        $this->service->create(['first_name' => 'C'], [$this->typeId('customer') => []]);

        Livewire::test(ProfileTypes::class)->call('delete', $this->typeId('customer'));

        $this->assertNotNull(ProfileType::where('slug', 'customer')->first());
    }
}
