<?php

namespace Tests\Feature;

use App\Color;
use App\Enums\ProjectRole;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class ProjectSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake();
        $this->actingAs(User::factory()->admin()->create());
        $this->project = Project::factory()->create(['name' => 'Website', 'description' => 'Alt']);
    }

    private function settings()
    {
        return Livewire::test('project-settings', ['project' => $this->project]);
    }

    public function test_what_was_changed_but_not_saved_is_gone_when_the_dialog_is_closed(): void
    {
        $this->settings()->assertSeeHtml('x-on:close="$wire.discard()"');

        $this->settings()
            ->set('name', 'Halb getippt')->set('description', 'Auch')->set('color', 'red')->set('icon', '🚀')->set('confirmName', 'Web')
            ->call('discard')
            ->assertSet('name', 'Website')->assertSet('description', 'Alt')->assertSet('color', '')->assertSet('icon', '')->assertSet('confirmName', '');
    }

    public function test_name_and_description_can_be_changed(): void
    {
        $this->settings()->set('name', '  Relaunch ')->set('description', 'Neu')->call('save')->assertHasNoErrors()->assertDispatched('project-updated');

        $this->assertSame('Relaunch', $this->project->fresh()->name);
        $this->assertSame('Neu', $this->project->fresh()->description);

        $this->settings()->set('description', '')->call('save');
        $this->assertNull($this->project->fresh()->description);
    }

    public function test_a_project_gets_its_own_color_and_icon_and_keeps_one_without(): void
    {
        $this->assertContains($this->project->displayColor(), array_column(Color::SWATCHES, 0));
        $this->assertNotSame(Color::FALLBACK, $this->project->displayColor());
        $this->assertSame('W', $this->project->displayIcon());

        $this->settings()->set('color', '#EF4444')->set('icon', ' 🚀 ')->call('save')->assertHasNoErrors();

        $this->project->refresh();
        $this->assertSame('#ef4444', $this->project->color);
        $this->assertSame('#ef4444', $this->project->displayColor());
        $this->assertSame('🚀', $this->project->displayIcon());
        $this->get(route('projects.show', $this->project))->assertSee('🚀')->assertSee('--badge: #ef4444', false);

        $this->settings()->set('color', '')->set('icon', '')->call('save')->assertHasNoErrors();
        $this->assertNull($this->project->fresh()->color);
        $this->assertNull($this->project->fresh()->icon);
    }

    public function test_the_icon_is_a_single_emoji_or_character_and_the_color_a_hex_value(): void
    {
        // An emoji made of several code points counts as one
        $this->settings()->set('icon', '👩‍💻')->call('save')->assertHasNoErrors();
        $this->assertSame('👩‍💻', $this->project->fresh()->icon);

        $this->settings()->set('icon', 'AB')->call('save')->assertHasErrors('icon');
        $this->settings()->set('color', 'red')->call('save')->assertHasErrors('color');
        $this->assertSame('👩‍💻', $this->project->fresh()->icon);
    }

    public function test_the_name_is_required(): void
    {
        $this->settings()->set('name', '')->call('save')->assertHasErrors('name');
        $this->assertSame('Website', $this->project->fresh()->name);
    }

    public function test_archiving_hides_the_project_and_makes_it_read_only(): void
    {
        $task = Task::factory()->for($this->project)->create(['title' => 'Aufgabe']);

        $this->settings()->call('archive')->assertDispatched('project-updated');
        $this->assertNotNull($this->project->fresh()->archived_at);

        $this->get(route('projects.index'))->assertSee('Archivierte Projekte (1)');
        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('archiviert und nur noch lesbar');
        $this->get(route('tasks.show', $task))->assertOk()->assertSee('archiviert und nur noch lesbar');

        $page = Livewire::test('pages::tasks.show', ['task' => $task->fresh()])->set('title', 'Geändert')->call('save');
        $page->assertForbidden();
        $this->assertSame('Aufgabe', $task->fresh()->title);

        Livewire::test('pages::projects.show', ['project' => $this->project->fresh()])->call('toggleDone', $task->id)->assertForbidden();
    }

    public function test_the_set_up_the_tasks_are_built_on_is_read_only_in_an_archived_project(): void
    {
        $this->project->update(['archived_at' => now()]);
        $project = $this->project->fresh();

        Livewire::test('project-statuses', ['project' => $project])->assertForbidden();
        Livewire::test('project-tags', ['project' => $project])->assertForbidden();
        $this->get(route('projects.fields', $project))->assertForbidden();
        $this->get(route('projects.automations', $project))->assertForbidden();

        // The project itself stays in the managers' hands: its settings, members, restoring and deleting
        $this->settings()->assertOk();
        $this->get(route('projects.members', $project))->assertOk();
        $this->get(route('projects.show', $project))->assertOk();
    }

    public function test_an_archived_project_can_be_restored(): void
    {
        $this->project->update(['archived_at' => now()]);

        $this->settings()->call('restore');

        $this->assertNull($this->project->fresh()->archived_at);
        $this->assertTrue(auth()->user()->can('edit', $this->project->fresh()));
    }

    public function test_the_name_in_the_delete_dialog_is_text_not_markup(): void
    {
        $this->project->update(['name' => "O'Reilly <script>alert(1)</script>"]);

        $this->settings()
            ->assertSeeHtml('<strong>O&#039;Reilly &lt;script&gt;alert(1)&lt;/script&gt;</strong>')
            ->assertDontSeeHtml('<script>alert(1)</script>');
    }

    public function test_deleting_needs_the_exact_name(): void
    {
        $this->settings()->set('confirmName', 'webseite')->call('delete')->assertHasErrors('confirmName');
        $this->settings()->call('delete')->assertHasErrors('confirmName');
        $this->assertModelExists($this->project);

        $this->settings()->set('confirmName', 'Website')->call('delete')->assertRedirect(route('projects.index'));
        $this->assertModelMissing($this->project);
    }

    public function test_deleting_removes_tasks_attachments_files_and_search_entries(): void
    {
        $task = Task::factory()->for($this->project)->create(['title' => 'Suchbegriff Zebra']);
        $path = 'attachments/'.$this->project->id.'/datei.pdf';
        Storage::disk()->put($path, 'x');
        Attachment::factory()->for($task)->create(['path' => $path]);
        $other = Task::factory()->for(Project::factory()->create())->create(['title' => 'Zebra bleibt']);

        $this->assertSame(2, app(TaskSearchService::class)->search(auth()->user(), 'zebra')->count());

        $this->settings()->set('confirmName', 'Website')->call('delete');

        Storage::disk()->assertMissing($path);
        $this->assertSame(0, Attachment::count());
        $this->assertSame(0, Task::where('project_id', $this->project->id)->count());
        $this->assertSame(1, DB::table(TaskSearchService::TABLE)->count());
        $this->assertModelExists($other);
    }

    public function test_only_project_admins_may_open_the_settings(): void
    {
        $editor = User::factory()->create();
        $this->project->setRole($editor, ProjectRole::Editor);
        $this->actingAs($editor);

        Livewire::test('project-settings', ['project' => $this->project])->assertForbidden();
        $this->get(route('projects.show', $this->project))->assertOk()->assertDontSee('project-settings', false);
    }

    public function test_the_settings_are_in_the_gear_menu_for_admins(): void
    {
        // The dialog itself loads right after the page (deferred); the page carries the menu entry and the component.
        $this->get(route('projects.show', $this->project))->assertSee('Einstellungen')
            ->assertSee("\$flux.modal('project-settings').show()", false)
            ->assertSee('wire:name="project-settings"', false);
        $this->get(route('projects.board', $this->project))->assertSee('wire:name="project-settings"', false);
        Livewire::test('project-settings', ['project' => $this->project])->assertSee('data-modal="project-settings"', false);
    }

    public function test_actions_stay_protected_after_losing_the_right(): void
    {
        $manager = User::factory()->create();
        $this->project->setRole($manager, ProjectRole::Admin);
        $component = Livewire::actingAs($manager)->test('project-settings', ['project' => $this->project]);

        $this->project->setRole($manager, ProjectRole::Viewer);

        $component->set('name', 'Gekapert')->assertForbidden();
        $this->assertSame('Website', $this->project->fresh()->name);
    }
}
