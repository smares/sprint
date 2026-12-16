<?php

namespace Tests\Feature;

use App\Mcp\Servers\SprintServer;
use App\Mcp\Tools\ListTasks;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * An address is one person however it is written: stored in lower case, looked up in lower case.
 */
final class EmailCaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_addresses_are_stored_in_lower_case(): void
    {
        $user = User::factory()->create(['email' => '  Max@Firma.DE ']);

        $this->assertSame('max@firma.de', $user->fresh()->email);

        $user->forceFill(['pending_email' => 'Neu@Firma.DE'])->save();
        $this->assertSame('neu@firma.de', $user->fresh()->pending_email);
    }

    public function test_signing_in_does_not_depend_on_the_case(): void
    {
        User::factory()->create(['email' => 'max@firma.de', 'password' => 'geheim123']);

        Livewire::test('pages::login')->set('email', 'Max@Firma.de')->set('password', 'geheim123')->call('login')
            ->assertRedirect(route('projects.index'));
    }

    public function test_an_address_in_another_case_counts_as_taken(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['email' => 'max@firma.de']);
        $this->actingAs($admin);

        Livewire::test('pages::admin.users')->set('name', 'Max')->set('email', 'MAX@firma.de')->call('create')
            ->assertHasErrors(['email' => 'unique']);

        $this->assertSame(1, User::withEmail('max@firma.de')->count());
    }

    public function test_mcp_finds_people_by_their_address_in_any_case(): void
    {
        $user = User::factory()->admin()->create(['email' => 'anna@firma.de']);
        $project = Project::factory()->create();
        Task::factory()->for($project)->create(['title' => 'Ihre', 'assignee_id' => $user->id]);

        SprintServer::actingAs($user)->tool(ListTasks::class, ['assignee' => 'Anna@Firma.de'])->assertSee('Ihre');
    }

    public function test_the_migration_writes_the_stored_addresses_in_lower_case(): void
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['email' => 'Max@Firma.de', 'pending_email' => 'Neu@Firma.de']);

        $this->migration()->up();

        $row = DB::table('users')->where('id', $user->id)->first(['email', 'pending_email']);
        $this->assertSame(['max@firma.de', 'neu@firma.de'], [$row->email, $row->pending_email]);
    }

    public function test_the_migration_stops_where_two_accounts_would_share_an_address(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        DB::table('users')->where('id', $first->id)->update(['email' => 'max@firma.de']);
        DB::table('users')->where('id', $second->id)->update(['email' => 'Max@Firma.de']);

        try {
            $this->migration()->up();
            $this->fail('The migration went through.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('max@firma.de', $exception->getMessage());
        }

        $this->assertSame('Max@Firma.de', DB::table('users')->where('id', $second->id)->value('email'));
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_16_235947_store_user_emails_in_lower_case.php');
    }
}
