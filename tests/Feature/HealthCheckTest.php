<?php

namespace Tests\Feature;

use App\Services\HealthCheckService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class HealthCheckTest extends TestCase
{
    use RefreshDatabase;

    private function heartbeat(?int $minutesAgo): void
    {
        $minutesAgo === null
            ? Cache::forget(HealthCheckService::SCHEDULER_HEARTBEAT)
            : Cache::put(HealthCheckService::SCHEDULER_HEARTBEAT, now()->subMinutes($minutesAgo)->timestamp, 3600);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
    }

    private function job(int $availableMinutesAgo, ?int $reservedAt = null): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => $reservedAt,
            'available_at' => now()->subMinutes($availableMinutesAgo)->timestamp, 'created_at' => now()->timestamp,
        ]);
    }

    public function test_a_healthy_installation_answers_ok_without_logging_in(): void
    {
        $this->heartbeat(0);

        $this->getJson(route('health'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'storage' => 'ok', 'cache' => 'ok', 'scheduler' => 'ok', 'queue' => 'ok', 'backup' => 'ok']]);
    }

    public function test_a_missing_scheduler_is_only_a_warning(): void
    {
        $this->heartbeat(null);

        $this->getJson(route('health'))->assertOk()->assertJsonPath('status', 'degraded')->assertJsonPath('checks.scheduler', 'warn');

        $this->heartbeat(HealthCheckService::STALE_MINUTES + 1);
        $this->getJson(route('health'))->assertOk()->assertJsonPath('checks.scheduler', 'warn');

        $this->heartbeat(HealthCheckService::STALE_MINUTES - 1);
        $this->getJson(route('health'))->assertJsonPath('checks.scheduler', 'ok');
    }

    public function test_jobs_that_wait_for_a_long_time_point_to_a_missing_worker(): void
    {
        $this->heartbeat(0);
        $this->job(1);
        $this->getJson(route('health'))->assertJsonPath('checks.queue', 'ok');

        $this->job(HealthCheckService::STALE_MINUTES + 1);
        $this->getJson(route('health'))->assertOk()->assertJsonPath('status', 'degraded')->assertJsonPath('checks.queue', 'warn');
    }

    public function test_jobs_that_are_being_worked_on_do_not_count_as_waiting(): void
    {
        $this->heartbeat(0);
        $this->job(30, now()->timestamp);

        $this->getJson(route('health'))->assertJsonPath('checks.queue', 'ok');
    }

    public function test_failed_jobs_are_a_warning(): void
    {
        $this->heartbeat(0);
        DB::table('failed_jobs')->insert(['uuid' => 'abc', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $this->getJson(route('health'))->assertOk()->assertJsonPath('checks.queue', 'warn');
        $this->artisan('sprint:health')->expectsOutputToContain('One failed job in the last 24 hours, see `php artisan queue:failed`.');
    }

    public function test_a_job_that_failed_just_inside_the_window_is_still_a_warning(): void
    {
        $this->heartbeat(0);
        DB::table('failed_jobs')->insert(['uuid' => 'recent', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subHours(HealthCheckService::FAILED_HOURS - 1)]);

        $this->getJson(route('health'))->assertOk()->assertJsonPath('checks.queue', 'warn');
    }

    public function test_an_old_failed_job_is_no_longer_a_warning(): void
    {
        $this->heartbeat(0);
        DB::table('failed_jobs')->insert(['uuid' => 'old', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subHours(HealthCheckService::FAILED_HOURS + 1)]);

        $this->getJson(route('health'))->assertOk()->assertJsonPath('checks.queue', 'ok');
    }

    public function test_a_broken_essential_part_makes_the_installation_count_as_down(): void
    {
        $this->partialMock(HealthCheckService::class, fn ($mock) => $mock->shouldAllowMockingProtectedMethods()
            ->shouldReceive('database')->andReturn(['status' => HealthCheckService::FAIL, 'detail' => 'weg']));

        $this->getJson(route('health'))
            ->assertServiceUnavailable()->assertJsonPath('status', 'down')->assertJsonPath('checks.database', 'fail');
        $this->artisan('sprint:health')->expectsOutputToContain('Overall: down')->assertFailed();
    }

    public function test_a_failing_storage_or_cache_is_down_too(): void
    {
        foreach (['storage', 'cache'] as $part) {
            $this->partialMock(HealthCheckService::class, fn ($mock) => $mock->shouldAllowMockingProtectedMethods()
                ->shouldReceive($part)->andReturn(['status' => HealthCheckService::FAIL, 'detail' => 'weg']));

            $this->getJson(route('health'))
                ->assertServiceUnavailable()->assertJsonPath("checks.{$part}", 'fail');
        }
    }

    public function test_the_details_never_appear_in_the_public_answer(): void
    {
        $this->heartbeat(0);

        $response = $this->getJson(route('health'))->assertOk();

        $this->assertStringNotContainsString('storage/app', $response->getContent());
        $this->assertStringNotContainsString('sqlite', $response->getContent());
    }

    public function test_the_command_prints_every_check_and_fails_only_when_down(): void
    {
        $this->heartbeat(0);

        $this->artisan('sprint:health')->expectsOutputToContain('database')->expectsOutputToContain('scheduler')->expectsOutputToContain('Overall: ok')->assertSuccessful();

        $this->heartbeat(null);
        $this->artisan('sprint:health')->expectsOutputToContain('Overall: degraded')->assertSuccessful();
    }

    public function test_the_scheduler_stamps_the_heartbeat_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'scheduler-heartbeat');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);

        Cache::forget(HealthCheckService::SCHEDULER_HEARTBEAT);
        $this->artisan('schedule:run');
        $this->assertNotNull(Cache::get(HealthCheckService::SCHEDULER_HEARTBEAT));
    }
}
