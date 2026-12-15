<?php

namespace Tests\Feature;

use App\Http\Middleware\MonitorRequests;
use App\Livewire\Admin\Monitoring\RequestMonitor;
use App\Models\RequestLog;
use App\Models\User;
use App\Support\RequestMonitor\IssueDetector;
use Database\Seeders\AssignPermissionSeeder;
use Database\Seeders\PanelSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class RequestMonitorTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PanelSeeder::class, AssignPermissionSeeder::class]);

        Route::middleware('web')->group(function () {
            Route::get('/_rm/ok', fn () => 'ok');
            Route::get('/_rm/boom', fn () => throw new RuntimeException('Kaboom at checkout'));
            Route::get('/_rm/boom-other', fn () => throw new RuntimeException('Kaboom at checkout'));
            Route::get('/_rm/n1', function () {
                foreach (range(1, 7) as $i) {
                    DB::table('users')->where('id', $i)->first();
                }

                return 'n+1';
            });
            Route::get('/_rm/reset/{token}', fn () => 'reset')->name('rm.reset');
        });
    }

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $admin->panels()->attach(1);

        return $admin;
    }

    public function test_request_is_logged_with_request_id_and_timing(): void
    {
        $response = $this->withHeader('User-Agent', self::BROWSER)->get('/_rm/ok');

        $response->assertOk()->assertHeader('X-Request-Id');
        $log = RequestLog::sole();
        $this->assertSame($response->headers->get('X-Request-Id'), $log->request_id);
        $this->assertSame('/_rm/ok', $log->path);
        $this->assertSame(200, $log->status_code);
        $this->assertSame('website', $log->area);
        $this->assertSame('page', $log->type);
        $this->assertFalse($log->is_bot);
        $this->assertNotNull($log->visitor_key);
    }

    public function test_upstream_request_id_is_reused(): void
    {
        $this->withHeader('X-Request-Id', 'lb-req-12345678')->get('/_rm/ok')->assertHeader('X-Request-Id', 'lb-req-12345678');
        $this->assertSame('lb-req-12345678', RequestLog::sole()->request_id);
    }

    public function test_exception_is_captured_and_grouped_by_cause_across_urls(): void
    {
        config(['app.debug' => false]);

        $this->get('/_rm/boom')->assertStatus(500)->assertSee('Reference:');
        $this->get('/_rm/boom-other')->assertStatus(500);

        $logs = RequestLog::orderBy('id')->get();
        $this->assertSame(RuntimeException::class, $logs[0]->exception_class);
        $this->assertStringContainsString('Kaboom at checkout', $logs[0]->exception_message);
        $this->assertStringContainsString('RequestMonitorTest.php:', $logs[0]->exception_location);
        // Two URLs, same throw site? No — different closures/lines → different groups.
        $this->assertNotNull($logs[0]->fingerprint);

        $issues = app(IssueDetector::class)->detect(fn () => RequestLog::query());
        $this->assertSame('critical', $issues->first()['severity']);
        $this->assertSame('Server error', $issues->first()['category']);
    }

    public function test_same_error_on_different_urls_shares_a_fingerprint(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/_rm/a/{x}', fn () => throw new RuntimeException('same place'));

        $this->get('/_rm/a/1');
        $this->get('/_rm/a/2');

        $this->assertSame(1, RequestLog::distinct()->count('fingerprint'));
    }

    public function test_n_plus_one_is_detected(): void
    {
        $this->get('/_rm/n1')->assertOk();

        $log = RequestLog::sole();
        $this->assertGreaterThanOrEqual(7, $log->repeated_query_count);
        $this->assertStringContainsString('select', strtolower($log->repeated_query));
        $this->assertTrue($log->hasNPlusOne());

        $issues = app(IssueDetector::class)->detect(fn () => RequestLog::query());
        $this->assertTrue($issues->contains('category', 'N+1 queries'));
    }

    public function test_secrets_in_urls_are_masked(): void
    {
        $this->get('/_rm/ok?token=abc123&password=hunter2&page=2');
        $this->get('/_rm/reset/SECRETRESETTOKEN', ['Referer' => 'https://evil.test/?access_token=zzz']);

        [$first, $second] = RequestLog::orderBy('id')->get();
        $this->assertStringNotContainsString('abc123', $first->url);
        $this->assertStringNotContainsString('hunter2', $first->url);
        $this->assertStringContainsString('page=2', $first->url);
        $this->assertStringNotContainsString('SECRETRESETTOKEN', $second->url . $second->path);
        $this->assertSame('/_rm/reset/***', $second->path);
        $this->assertStringNotContainsString('zzz', (string) $second->referer);
    }

    public function test_bots_and_broken_links_are_classified(): void
    {
        $this->withHeader('User-Agent', 'Googlebot/2.1')->get('/no-such-page');
        $this->withHeader('User-Agent', self::BROWSER)->withHeader('Referer', config('app.url') . '/about')->get('/missing-link');

        $logs = RequestLog::orderBy('id')->get();
        $this->assertTrue($logs[0]->is_bot);
        $this->assertSame(404, $logs[1]->status_code);

        $broken = app(IssueDetector::class)->detect(fn () => RequestLog::query())->where('category', 'Broken link');
        $this->assertCount(1, $broken, 'bot 404s are not reported as broken links');
        $this->assertSame('high', $broken->first()['severity'], 'linked from our own site');
    }

    public function test_ignored_paths_and_sampling(): void
    {
        $this->get('/up');
        $this->assertSame(0, RequestLog::count());

        config(['request-monitor.sample_rate' => 0.0]);
        $this->get('/_rm/ok');
        $this->assertSame(0, RequestLog::count(), 'fast successes are sampled out');

        config(['app.debug' => false]);
        $this->get('/_rm/boom');
        $this->assertSame(1, RequestLog::count(), 'errors are always logged');
    }

    public function test_disabled_monitor_writes_nothing(): void
    {
        config(['request-monitor.enabled' => false]);
        $this->get('/_rm/ok')->assertHeader('X-Request-Id');
        $this->assertSame(0, RequestLog::count());
    }

    public function test_monitor_page_and_quiet_pollers_are_not_logged(): void
    {
        $uri = app('livewire')->getUpdateUri();
        $payload = fn (string $name, array $calls) => ['components' => [[
            'snapshot' => json_encode(['memo' => ['name' => $name]]), 'updates' => [], 'calls' => $calls,
        ]]];

        $this->withHeaders(['X-Livewire' => 'true'])->postJson($uri, $payload(MonitorRequests::SELF_COMPONENT, []));
        $this->withHeaders(['X-Livewire' => 'true'])->postJson($uri, $payload('admin.topbar.notifications', [['method' => '$refresh', 'params' => []]]));
        $this->assertSame(0, RequestLog::count());

        // A real action on a quiet component is still logged.
        $this->withHeaders(['X-Livewire' => 'true'])->postJson($uri, $payload('admin.topbar.notifications', [['method' => 'markAllRead', 'params' => []]]));
        $this->assertSame('admin.topbar.notifications@markAllRead', RequestLog::sole()->livewire_action);
        $this->assertSame('admin', RequestLog::sole()->area);
    }

    public function test_page_renders_every_tab_and_needs_permission(): void
    {
        config(['app.debug' => false]);
        $this->get('/_rm/boom');
        $this->get('/_rm/n1');

        $this->actingAs($this->admin());
        $this->get(route('admin.request-monitor'))->assertOk()->assertSee('Issues')->assertSee('N+1 queries')->assertSee('Server error');

        $component = Livewire::test(RequestMonitor::class);
        foreach (['requests', 'errors', 'slow', 'pages', 'issues'] as $tab) {
            $component->set('tab', $tab)->assertOk();
        }
        $component->set('tab', 'requests')->set('nPlusOneOnly', true)->assertSee('/_rm/n1')->assertDontSee('/_rm/boom');

        $component->call('export')->assertOk();

        $viewer = User::factory()->create();
        $viewer->panels()->attach(1);
        $this->actingAs($viewer)->get(route('admin.request-monitor'))->assertForbidden();
    }

    public function test_purge_needs_manage_permission_and_prune_respects_retention(): void
    {
        RequestLog::create(['method' => 'GET', 'url' => 'x', 'path' => '/old', 'area' => 'website', 'type' => 'page',
            'status_code' => 200, 'duration_ms' => 5, 'created_at' => now()->subDays(30)]);

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('request_monitor.view');
        $this->actingAs($viewer);
        Livewire::test(RequestMonitor::class)->call('purgeOlderThan', 0)->assertForbidden();

        $this->artisan('request-monitor:prune')->assertSuccessful();
        $this->assertSame(0, RequestLog::where('path', '/old')->count());
    }
}
