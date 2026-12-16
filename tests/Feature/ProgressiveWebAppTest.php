<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AppBuild;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ProgressiveWebAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_manifest_makes_sprint_installable_with_its_icons(): void
    {
        $response = $this->get(route('pwa.manifest'))->assertOk()->assertHeader('Content-Type', 'application/manifest+json');

        $response->assertJson(['name' => config('app.name'), 'start_url' => '/', 'scope' => '/', 'display' => 'standalone']);

        foreach ($response->json('icons') as $icon) {
            $this->assertFileExists(public_path($icon['src']));
            $this->assertSame($icon['sizes'], implode('x', array_slice((array) getimagesize(public_path($icon['src'])), 0, 2)));
        }

        $this->assertContains('maskable', array_column($response->json('icons'), 'purpose'));
    }

    public function test_every_page_links_the_manifest(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false);

        $this->actingAs(User::factory()->create())
            ->get(route('projects.index'))->assertOk()
            ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
            ->assertSee('Keine Verbindung. Änderungen können gerade nicht gespeichert werden.');
    }

    public function test_the_service_worker_is_served_from_the_root_with_the_files_of_this_build(): void
    {
        $response = $this->get('/sw.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');

        $script = $response->getContent();
        // Only a hash of version and build: the exact version is not given away without a login
        $this->assertMatchesRegularExpression('/const VERSION = "[0-9a-f]{12}";/', $script);
        $this->assertStringNotContainsString((string) config('sprint.version'), $script);
        $this->assertStringContainsString('"/offline"', $script);
        $this->assertStringContainsString('"/icon-192.png"', $script);
        $this->assertStringContainsString("addEventListener('fetch'", $script);
        // the header of the app tells its own answers from those of a proxy in front of it (404 from Traefik, 502 to 504)
        $this->assertStringContainsString('const APP_HEADER = "X-Sprint-App";', $script);
        $this->assertStringContainsString('const UNREACHABLE_STATUSES = [404, 502, 503, 504]', $script);
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_offline_page_needs_no_login_and_carries_every_language(): void
    {
        $this->get(route('offline'))->assertOk()
            ->assertSee('data-locale="de"', false)->assertSee('data-locale="en"', false)
            ->assertSee('Sprint ist nicht erreichbar')->assertSee('Sprint is not reachable')
            ->assertSee('startet der Server wahrscheinlich gerade neu')
            // it asks /up and loads the page again once the app answers (with its header)
            ->assertSee("fetch('/up'", false)->assertSee('const RETRY_EVERY = 15000', false)->assertSee('const GIVE_UP_AFTER = 5 * 60 * 1000', false)
            ->assertSee('Sprint prüft nicht mehr von selbst.')->assertSee("response.headers.has('X-Sprint-App')", false);
    }

    public function test_the_manifest_and_the_service_worker_start_no_session(): void
    {
        foreach (['/manifest.webmanifest', '/sw.js'] as $path) {
            $response = $this->get($path)->assertOk();

            $this->assertSame([], $response->headers->getCookies(), $path);
        }

        $this->get('/manifest.webmanifest')->assertHeader('Cache-Control', 'max-age=86400, public');
    }

    public function test_every_answer_of_the_app_carries_its_header(): void
    {
        $this->get('/up')->assertOk()->assertHeader('X-Sprint-App', '1');
        $this->get('/login')->assertOk()->assertHeader('X-Sprint-App', '1');
        $this->get('/offline')->assertHeader('X-Sprint-App', '1');
        $this->get('/sw.js')->assertHeader('X-Sprint-App', '1');
        // also the app's own "not found", which the service worker must show as it is
        $this->get('/there-is-no-such-page')->assertNotFound()->assertHeader('X-Sprint-App', '1');
        $this->actingAs(User::factory()->create())->get('/tasks/999999')->assertNotFound()->assertHeader('X-Sprint-App', '1');
    }

    public function test_every_answer_names_the_build_and_the_page_knows_its_own(): void
    {
        $build = app(AppBuild::class)->id();

        $this->get('/up')->assertHeader('X-Sprint-Build', $build);
        $this->get('/sw.js')->assertHeader('X-Sprint-Build', $build);
        $this->get(route('login'))->assertSee('<meta name="sprint-build" content="'.$build.'"', false)
            ->assertSee('Es gibt eine neue Version von Sprint.');
    }

    public function test_the_build_changes_with_the_release(): void
    {
        $before = app(AppBuild::class)->id();

        config(['sprint.version' => '9.9.9']);
        app()->forgetInstance(AppBuild::class);

        $this->assertNotSame($before, app(AppBuild::class)->id());
    }
}
