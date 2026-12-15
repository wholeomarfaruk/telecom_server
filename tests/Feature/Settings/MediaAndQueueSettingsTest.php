<?php

namespace Tests\Feature\Settings;

use App\Livewire\Admin\File\Uploads;
use App\Livewire\Admin\Advance\MediaSettings;
use App\Livewire\Admin\Advance\QueueMonitor;
use App\Livewire\Admin\Advance\QueueSetup;
use App\Models\File;
use App\Models\FileItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\Media\ThumbnailService;
use App\Services\QueueHealthService;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class MediaAndQueueSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);
        $this->actingAs($admin);

        Storage::fake('public');
    }

    /** A real 800×400 PNG stored as an uploaded "original". */
    protected function imageFile(): File
    {
        $img = imagecreatetruecolor(800, 400);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagepng($img);
        Storage::disk('public')->put('uploads/photo.png', ob_get_clean());

        $file = File::create(['name' => 'photo.png', 'type' => 'image', 'extension' => 'png']);
        FileItem::create(['file_id' => $file->id, 'type' => 'original', 'size' => 1, 'path' => 'uploads/photo.png']);

        return $file;
    }

    public function test_thumbnail_is_generated_with_configured_width_keeping_aspect_ratio(): void
    {
        Setting::set('thumbnail_width', 200, 'media');
        $file = $this->imageFile();

        app(ThumbnailService::class)->generate($file);

        $thumb = $file->items()->where('type', 'thumbnail')->sole();
        $this->assertStringEndsWith('.avif', $thumb->path);
        Storage::disk('public')->assertExists($thumb->path);

        [$w, $h] = getimagesizefromstring(Storage::disk('public')->get($thumb->path)) ?: [null, null];
        if ($w !== null) { // some GD builds can't read AVIF back
            $this->assertSame(200, $w);
            $this->assertSame(100, $h);
        }

        $this->assertSame(asset('storage/' . $thumb->path), file_path($file->id, 'thumbnail'));
    }

    public function test_regenerate_replaces_the_old_thumbnail(): void
    {
        $file = $this->imageFile();
        app(ThumbnailService::class)->generate($file);
        $old = $file->items()->where('type', 'thumbnail')->sole()->path;

        Livewire::test(Uploads::class)->call('regenerateThumbnail', $file->id);

        $new = $file->items()->where('type', 'thumbnail')->sole()->path;
        $this->assertNotSame($old, $new);
        Storage::disk('public')->assertMissing($old);
    }

    public function test_disabled_thumbnails_fall_back_to_original(): void
    {
        Setting::set('thumbnail_enabled', '0', 'media');
        $file = $this->imageFile();

        app(ThumbnailService::class)->generate($file);

        $this->assertSame(0, $file->items()->where('type', 'thumbnail')->count());
        $this->assertSame(file_path($file->id), file_path($file->id, 'thumbnail'));
    }

    public function test_media_and_queue_settings_save(): void
    {
        Livewire::test(MediaSettings::class)
            ->assertSee('Thumbnail Settings')
            ->set('thumbnail_width', 320)
            ->set('thumbnail_quality', 70)
            ->set('thumbnail_enabled', false)
            ->call('save')
            ->assertHasNoErrors()
            ->set('thumbnail_width', 10)
            ->call('save')
            ->assertHasErrors('thumbnail_width');

        $settings = app(ThumbnailService::class)->settings();
        $this->assertSame(320, $settings['width']);
        $this->assertSame(70, $settings['quality']);
        $this->assertFalse($settings['enabled']);

        Livewire::test(QueueSetup::class)
            ->assertSee('Queue Setup')
            ->assertSee('queue:work')
            ->set('queue_notes', 'Restart workers after deploy')
            ->set('queue_cron_supervisor_path', '/etc/supervisor/conf.d/worker.conf')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Restart workers after deploy', Setting::get('notes', '', 'queue'));
    }

    public function test_queue_monitor_test_job_round_trip(): void
    {
        // phpunit uses the sync driver: the job runs inside dispatch().
        Livewire::test(QueueMonitor::class)
            ->assertSee('Sync mode')
            ->call('sendTestJob')
            ->assertSee('Processed in');

        $this->assertNotNull(QueueHealthService::snapshot()['test']['processed_at']);
    }

    public function test_pages_live_under_the_advance_menu(): void
    {
        $this->get(route('admin.settings.advance.media'))->assertOk()->assertSee('Thumbnail Settings');
        $this->get(route('admin.settings.advance.queue-setup'))->assertOk()->assertSee('Live Monitor')->assertDontSee('Meta');

        // Sidebar → Advance submenu links; no longer tabs in Site Settings.
        $this->get(route('admin.dashboard'))->assertSee(route('admin.settings.advance.media'))->assertSee(route('admin.settings.advance.queue-setup'));
        $this->get(route('admin.site-settings'))->assertOk()
            ->assertDontSee('Thumbnail Settings')
            ->assertDontSee("setGroup('queue')", false)
            ->assertDontSee("setGroup('media')", false);
    }

    public function test_pages_require_permission(): void
    {
        $user = User::factory()->create();
        $user->panels()->attach(1);
        $this->actingAs($user);

        $this->get(route('admin.settings.advance.media'))->assertForbidden();
        $this->get(route('admin.settings.advance.queue-setup'))->assertForbidden();
    }
}
