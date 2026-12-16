<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

final class TaskStatusesTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create());
        $this->project = Project::factory()->create();
    }

    public function test_new_projects_start_with_two_default_statuses_and_no_done_status(): void
    {
        $this->assertSame(['Offen', 'In Arbeit'], $this->project->statuses->pluck('name')->all());
        $this->assertSame('Offen', $this->project->defaultStatus()->name);
        $this->assertFalse(Schema::hasColumn('task_statuses', 'is_done'));
    }

    public function test_statuses_are_separate_per_project(): void
    {
        $other = Project::factory()->create();

        Livewire::test('project-statuses', ['project' => $this->project])
            ->set('newName', 'Im Test')
            ->call('add');

        $this->assertContains('Im Test', $this->project->statuses()->pluck('name')->all());
        $this->assertNotContains('Im Test', $other->statuses()->pluck('name')->all());
    }

    public function test_the_status_modal_is_part_of_list_and_board_and_lists_the_statuses(): void
    {
        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('project-statuses', false);
        $this->get(route('projects.board', $this->project))->assertOk()->assertSee('project-statuses', false);

        Livewire::test('project-statuses', ['project' => $this->project])->assertSet('names', $this->project->statuses->pluck('name', 'id')->all());
    }

    public function test_status_can_be_added_with_a_name(): void
    {
        $component = Livewire::test('project-statuses', ['project' => $this->project])
            ->call('add')
            ->assertHasErrors('newName');

        $component->set('newName', 'Im Test')->call('add')->assertHasNoErrors();

        $status = $this->project->statuses()->where('name', 'Im Test')->firstOrFail();
        $this->assertSame(2, $status->position);
    }

    public function test_status_can_be_renamed_and_recolored(): void
    {
        $status = $this->project->statuses[1];

        Livewire::test('project-statuses', ['project' => $this->project])
            ->set("names.{$status->id}", 'Aktiv')
            ->set("colors.{$status->id}", '#ec4899')
            ->set("colors.{$status->id}", 'nonsense')
            ->assertSet("colors.{$status->id}", '#ec4899');

        $status->refresh();
        $this->assertSame('Aktiv', $status->name);
        $this->assertSame('#ec4899', $status->color);
    }

    public function test_status_cannot_be_renamed_to_empty(): void
    {
        $status = $this->project->statuses[0];

        Livewire::test('project-statuses', ['project' => $this->project])
            ->set("names.{$status->id}", '  ')
            ->assertSet("names.{$status->id}", 'Offen');

        $this->assertSame('Offen', $status->fresh()->name);
    }

    public function test_statuses_can_be_reordered_and_change_the_default(): void
    {
        [$open, $inProgress] = [$this->project->statuses[0], $this->project->statuses[1]];

        Livewire::test('project-statuses', ['project' => $this->project])
            ->call('move', $inProgress->id, 0);

        $this->assertSame($inProgress->id, $this->project->defaultStatus()->id);
        $this->assertSame([$inProgress->id, $open->id], $this->project->statuses()->limit(2)->pluck('id')->all());
    }

    public function test_status_of_another_project_cannot_be_changed(): void
    {
        $foreign = Project::factory()->create()->statuses[0];

        $position = $foreign->position;

        Livewire::test('project-statuses', ['project' => $this->project])
            ->call('move', $foreign->id, 0)
            ->assertNotFound();

        $this->assertSame($position, $foreign->fresh()->position);
    }

    public function test_the_status_settings_have_no_done_option_any_more(): void
    {
        $page = Livewire::test('project-statuses', ['project' => $this->project]);

        // Neither a checkbox for it nor a form property that could carry it
        $page->assertDontSeeHtml('type="checkbox"')->assertDontSeeHtml('done.')->assertSet('names', $this->project->statuses->pluck('name', 'id')->all());
        $this->assertArrayNotHasKey('done', $page->instance()->all());
    }

    public function test_finishing_a_task_leaves_it_in_its_status_whatever_the_statuses_are_called(): void
    {
        $custom = TaskStatus::factory()->for($this->project)->create(['name' => 'Erledigt', 'position' => 5]);
        $task = Task::factory()->for($this->project)->create(['status_id' => $custom->id]);

        $task->markDone();

        $this->assertTrue($task->fresh()->isDone());
        $this->assertSame($custom->id, $task->fresh()->status_id);
    }

    public function test_deleting_a_status_moves_its_tasks_to_the_replacement(): void
    {
        $inProgress = $this->project->statuses[1];
        $open = $this->project->statuses[0];
        $task = Task::factory()->for($this->project)->inProgress()->create();

        Livewire::test('project-statuses', ['project' => $this->project])
            ->call('confirmDelete', $inProgress->id)
            ->call('delete')
            ->assertHasErrors('replacementId')
            ->set('replacementId', (string) $open->id)
            ->call('delete')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('task_statuses', ['id' => $inProgress->id]);
        $this->assertSame($open->id, $task->fresh()->status_id);
    }

    public function test_the_status_count_matches_board_and_list_and_names_subtasks_separately(): void
    {
        $open = $this->project->statuses[0];
        $parent = Task::factory()->for($this->project)->inProgress()->create();
        Task::factory()->for($this->project)->count(2)->create(['parent_id' => $parent->id, 'status_id' => $open->id]);

        $statuses = Livewire::test('project-statuses', ['project' => $this->project])->assertSee('Dazu 2 Unteraufgaben')->instance()->statuses;

        // Board and list only show the top level: "Offen" has no tasks there, only the two subtasks
        $this->assertSame(0, $statuses->firstWhere('id', $open->id)->top_level_count);
        $this->assertSame(2, $statuses->firstWhere('id', $open->id)->subtasks_count);
        $this->assertSame(1, $statuses->firstWhere('id', $parent->status_id)->tasks_count);
    }

    public function test_headings_are_neither_counted_as_tasks_nor_as_subtasks_and_one_subtask_reads_in_the_singular(): void
    {
        $open = $this->project->statuses[0];
        $parent = Task::factory()->for($this->project)->create(['status_id' => $open->id]);
        Task::factory()->for($this->project)->create(['parent_id' => $parent->id, 'status_id' => $open->id]);
        Task::factory()->for($this->project)->create(['parent_id' => $parent->id, 'status_id' => $open->id, 'is_section' => true, 'title' => 'Überschrift']);
        Task::factory()->for($this->project)->create(['status_id' => $open->id, 'is_section' => true, 'title' => 'Oberste Überschrift']);

        $statuses = Livewire::test('project-statuses', ['project' => $this->project])->assertSee('Dazu eine Unteraufgabe')->assertDontSee('Dazu 2 Unteraufgaben')->instance()->statuses;

        $this->assertSame(1, $statuses->firstWhere('id', $open->id)->top_level_count);
        $this->assertSame(1, $statuses->firstWhere('id', $open->id)->subtasks_count);
    }

    public function test_status_without_tasks_can_be_deleted_without_replacement(): void
    {
        $inProgress = $this->project->statuses[1];

        Livewire::test('project-statuses', ['project' => $this->project])
            ->call('confirmDelete', $inProgress->id)
            ->call('delete')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('task_statuses', ['id' => $inProgress->id]);
    }

    public function test_replacement_must_belong_to_the_same_project(): void
    {
        $inProgress = $this->project->statuses[1];
        $foreign = Project::factory()->create()->statuses[0];
        Task::factory()->for($this->project)->inProgress()->create();

        Livewire::test('project-statuses', ['project' => $this->project])
            ->call('confirmDelete', $inProgress->id)
            ->set('replacementId', (string) $foreign->id)
            ->call('delete')
            ->assertHasErrors('replacementId');

        $this->assertDatabaseHas('task_statuses', ['id' => $inProgress->id]);
    }

    public function test_the_last_status_cannot_be_deleted(): void
    {
        $this->project->statuses()->skip(1)->firstOrFail()->delete();
        $last = $this->project->statuses()->sole();

        Livewire::test('project-statuses', ['project' => $this->project])
            ->call('confirmDelete', $last->id)
            ->assertSet('deletingId', '');

        $this->assertDatabaseHas('task_statuses', ['id' => $last->id]);
    }

    public function test_board_and_task_page_use_the_custom_statuses(): void
    {
        $custom = TaskStatus::factory()->for($this->project)->create(['name' => 'Im Test', 'position' => 5]);
        $task = Task::factory()->for($this->project)->create(['status_id' => $custom->id]);

        $this->get(route('projects.board', $this->project))->assertOk()->assertSee('Im Test');
        $this->get(route('tasks.show', $task))->assertOk()->assertSee('Im Test');
    }

    public function test_task_can_be_set_to_a_custom_status_and_toggle_done_leaves_it_there(): void
    {
        $custom = TaskStatus::factory()->for($this->project)->create(['name' => 'Im Test', 'position' => 5]);
        $task = Task::factory()->for($this->project)->create();

        Livewire::test('pages::tasks.show', ['task' => $task])
            ->set('statusId', (string) $custom->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($custom->id, $task->fresh()->status_id);

        $task->fresh()->toggleDone();
        $this->assertTrue($task->fresh()->isDone());
        $this->assertSame($custom->id, $task->fresh()->status_id);

        $task->fresh()->toggleDone();
        $this->assertFalse($task->fresh()->isDone());
        $this->assertSame($custom->id, $task->fresh()->status_id);
    }

    public function test_changes_are_announced_once_the_modal_closes_and_the_board_picks_them_up(): void
    {
        $board = Livewire::test('pages::projects.board', ['project' => $this->project])->assertDontSee('Wartet auf Kunde');

        Livewire::test('project-statuses', ['project' => $this->project])
            ->set('newName', 'Wartet auf Kunde')->call('add')
            ->assertNotDispatched('statuses-changed')
            ->call('closed')
            ->assertDispatched('statuses-changed')
            ->call('closed')
            ->assertNotDispatched('statuses-changed');

        $board->dispatch('statuses-changed')->assertSee('Wartet auf Kunde');
    }

    public function test_deleting_asks_inline_and_can_be_cancelled(): void
    {
        $status = $this->project->statuses()->where('name', 'In Arbeit')->firstOrFail();
        Task::factory()->for($this->project)->create(['status_id' => $status->id]);

        Livewire::test('project-statuses', ['project' => $this->project])
            ->assertDontSee('Ersatz-Status.')
            ->call('confirmDelete', $status->id)
            ->assertSee('Die Aufgabe mit diesem Status wechselt in den Ersatz-Status.')
            ->call('cancelDelete')
            ->assertSet('deletingId', '')
            ->assertDontSee('wechselt in den Ersatz-Status');

        Task::factory()->for($this->project)->create(['status_id' => $status->id]);

        Livewire::test('project-statuses', ['project' => $this->project])
            ->call('confirmDelete', $status->id)
            ->assertSee('Die 2 Aufgaben mit diesem Status wechseln in den Ersatz-Status.');

        $this->assertModelExists($status);
    }
}
