<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Models\Comment;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use Tests\TestCase;

final class TaskActivityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->admin()->create(['name' => 'Anna Autorin']);
        $this->actingAs($this->user);
    }

    /**
     * @return list<string>
     */
    private function types(Task $task): array
    {
        return $task->activities()->orderBy('id')->pluck('type')->all();
    }

    public function test_creating_a_task_is_recorded_with_the_person(): void
    {
        $task = Task::factory()->create();

        $activity = $task->activities()->firstOrFail();
        $this->assertSame(ActivityType::Created, $activity->type);
        $this->assertSame($this->user->id, $activity->user_id);
        $this->assertSame('hat die Aufgabe angelegt', $activity->sentence());
    }

    public function test_section_headings_are_not_recorded(): void
    {
        $section = Task::factory()->create(['is_section' => true]);
        $section->update(['title' => 'Neu']);

        $this->assertSame([], $this->types($section));
    }

    public function test_status_change_names_old_and_new_status(): void
    {
        $task = Task::factory()->create();
        $task->update(['status_id' => $task->project->statuses[1]->id]);

        $activity = $task->activities()->where('type', 'status_changed')->firstOrFail();
        $this->assertSame('hat den Status von „Offen“ auf „In Arbeit“ geändert', $activity->sentence());
    }

    public function test_assignee_due_date_title_and_description_changes_are_recorded(): void
    {
        $task = Task::factory()->create(['title' => 'Alt', 'due_date' => '2026-12-01']);
        $other = User::factory()->admin()->create(['name' => 'Ben Muster']);

        $task->update(['assignee_id' => $other->id, 'due_date' => '2026-12-24', 'title' => 'Neu', 'description' => 'Text']);

        $sentences = $task->activities()->orderBy('id')->get()->map->sentence()->all();

        $this->assertContains('hat die Zuständigkeit von – auf Ben Muster geändert', $sentences);
        $this->assertContains('hat die Fälligkeit von 01.12.2026 auf 24.12.2026 geändert', $sentences);
        $this->assertContains('hat den Titel von „Alt“ in „Neu“ geändert', $sentences);
        $this->assertContains('hat die Beschreibung geändert', $sentences);
    }

    public function test_dates_read_in_the_format_of_the_language_also_in_older_entries(): void
    {
        $task = Task::factory()->create();
        $old = TaskActivity::factory()->for($task)->create(['type' => 'due_date_changed', 'data' => ['from' => '01.12.2026', 'to' => '12/24/2026']]);

        app()->setLocale('en');
        $this->assertSame('changed the due date from 2026-12-01 to 2026-12-24', $old->sentence());

        $task->update(['due_date' => '2027-01-05']);
        $latest = $task->activities()->latest('id')->first();
        $this->assertStringContainsString('to 2027-01-05', $latest->sentence());

        app()->setLocale('de');
        $this->assertSame('hat die Fälligkeit von 01.12.2026 auf 24.12.2026 geändert', $old->sentence());
        $this->assertStringContainsString('auf 05.01.2027', $latest->sentence());
    }

    public function test_unchanged_saves_record_nothing(): void
    {
        $task = Task::factory()->create();
        $before = $task->activities()->count();

        $task->update(['title' => $task->title]);

        $this->assertSame($before, $task->activities()->count());
    }

    public function test_task_page_records_tag_collaborator_and_dependency_changes(): void
    {
        $task = Task::factory()->create();
        $tag = Tag::factory()->for($task->project)->create(['name' => 'Bug']);
        $helper = User::factory()->admin()->create(['name' => 'Clara Test']);
        $blocker = Task::factory()->for($task->project)->create(['title' => 'Vorarbeit']);
        $waiting = Task::factory()->for($task->project)->create(['title' => 'Folgearbeit']);

        Livewire::test('pages::tasks.show', ['task' => $task])
            ->set('tagIds', [(string) $tag->id])
            ->set('collaboratorIds', [(string) $helper->id])
            ->set('blockerIds', [(string) $blocker->id])
            ->set('blockingIds', [(string) $waiting->id])
            ->call('save')
            ->assertHasNoErrors();

        $sentences = $task->activities()->orderBy('id')->get()->map->sentence()->all();

        $this->assertContains('hat die Tags Bug hinzugefügt', $sentences);
        $this->assertContains('hat Clara Test als Beteiligte hinzugefügt', $sentences);
        $this->assertContains('hat Vorarbeit als Blocker hinzugefügt', $sentences);
        $this->assertContains('blockiert jetzt Folgearbeit', $sentences);

        Livewire::test('pages::tasks.show', ['task' => $task->fresh()])
            ->set('tagIds', [])
            ->set('collaboratorIds', [])
            ->set('blockerIds', [])
            ->set('blockingIds', [])
            ->call('save');

        $sentences = $task->activities()->orderBy('id')->get()->map->sentence()->all();

        $this->assertContains('hat die Tags Bug entfernt', $sentences);
        $this->assertContains('hat Clara Test als Beteiligte entfernt', $sentences);
        $this->assertContains('hat Vorarbeit als Blocker entfernt', $sentences);
        $this->assertContains('blockiert Folgearbeit nicht mehr', $sentences);
    }

    public function test_saving_without_changes_adds_no_activity(): void
    {
        $task = Task::factory()->create();
        $before = $task->activities()->count();

        Livewire::test('pages::tasks.show', ['task' => $task])->call('save')->assertHasNoErrors();

        $this->assertSame($before, $task->activities()->count());
    }

    public function test_rejected_cyclic_dependencies_leave_no_trace(): void
    {
        $task = Task::factory()->create();
        $other = Task::factory()->for($task->project)->create();
        $other->blockers()->attach($task);
        $before = $task->activities()->count();

        Livewire::test('pages::tasks.show', ['task' => $task])
            ->set('blockerIds', [(string) $other->id])
            ->call('save')
            ->assertHasErrors('blockingIds');

        $this->assertSame($before, $task->activities()->count());
    }

    public function test_moving_under_another_task_is_recorded(): void
    {
        $task = Task::factory()->create();
        $parent = Task::factory()->for($task->project)->create(['title' => 'Oben']);

        Livewire::test('pages::tasks.show', ['task' => $task])->set('parentId', (string) $parent->id)->call('save');

        $this->assertContains('hat die Aufgabe unter „Oben“ verschoben', $task->activities()->get()->map->sentence()->all());
    }

    public function test_comments_come_first_and_the_activity_below_says_who_commented(): void
    {
        $task = Task::factory()->create();
        $this->travelTo(now()->addMinute());
        $comment = Comment::factory()->for($task)->create(['user_id' => $this->user->id, 'body' => 'Mein Kommentar']);
        $this->travelTo(now()->addMinute());
        $task->update(['title' => 'Anderer Titel']);

        $this->get(route('tasks.show', $task))
            ->assertOk()
            ->assertSeeInOrder(['Kommentare</', 'Mein Kommentar', 'Kommentar schreiben', 'Aktivität</', 'hat die Aufgabe angelegt', 'Anna Autorin', 'hat kommentiert', 'Zum Kommentar', 'hat den Titel von'], false)
            ->assertSee('id="comment-'.$comment->id.'"', false)
            ->assertSee('href="#comment-'.$comment->id.'"', false);
    }

    public function test_long_lists_show_the_latest_entries_and_load_earlier_ones_on_request(): void
    {
        $task = Task::factory()->create();

        foreach (range(1, 55) as $number) {
            $this->travelTo(now()->addMinute());
            Comment::factory()->for($task)->create(['user_id' => $this->user->id, 'body' => sprintf('Kommentar %03d', $number)]);
        }

        $page = Livewire::test('pages::tasks.show', ['task' => $task])
            ->assertSee('Kommentar 055')
            ->assertSee('Kommentar 006')
            ->assertDontSee('Kommentar 005')
            ->assertSee('Frühere Kommentare anzeigen')
            ->assertDontSee('hat die Aufgabe angelegt')
            ->assertSee('Frühere Einträge anzeigen');

        $page->call('showEarlierComments')
            ->assertSeeInOrder(['Kommentar 001', 'Kommentar 055'])
            ->assertDontSee('Frühere Kommentare anzeigen')
            ->assertDontSee('hat die Aufgabe angelegt');

        $page->call('showEarlierFeed')
            ->assertSee('hat die Aufgabe angelegt')
            ->assertDontSee('Frühere Einträge anzeigen');
    }

    public function test_going_to_an_older_comment_loads_it_first_and_scrolls_to_it(): void
    {
        $task = Task::factory()->create();
        $comments = Collection::range(1, 55)->map(function (int $number) use ($task) {
            $this->travelTo(now()->addMinute());

            return Comment::factory()->for($task)->create(['user_id' => $this->user->id, 'body' => sprintf('Kommentar %03d', $number)]);
        });

        Livewire::test('pages::tasks.show', ['task' => $task])
            ->assertDontSee('Kommentar 003')
            ->call('showComment', $comments[2]->id)
            ->assertSet('commentLimit', 100)
            ->assertSee('Kommentar 003')
            ->call('showComment', $comments[54]->id)
            ->assertSet('commentLimit', 100);

        Livewire::test('pages::tasks.show', ['task' => $task])
            ->call('showComment', $comments[54]->id)
            ->assertSet('commentLimit', 50);
    }

    public function test_only_comments_of_this_task_can_be_gone_to(): void
    {
        $other = Comment::factory()->for(Task::factory())->create(['user_id' => $this->user->id]);

        Livewire::test('pages::tasks.show', ['task' => Task::factory()->create()])
            ->call('showComment', $other->id)
            ->assertNotFound();
    }

    public function test_comments_and_activity_say_so_when_there_is_nothing_yet(): void
    {
        $task = Task::factory()->create();
        $task->activities()->delete();

        Livewire::test('pages::tasks.show', ['task' => $task])
            ->assertSee('Noch keine Kommentare.')
            ->assertSee('Noch keine Aktivität.');
    }

    public function test_deleted_people_show_as_someone(): void
    {
        $task = Task::factory()->create();
        $this->user->delete();
        auth()->logout();
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('tasks.show', $task))->assertOk()->assertSee('Jemand');
    }

    public function test_activities_are_deleted_with_the_task(): void
    {
        $task = Task::factory()->create();
        TaskActivity::factory()->for($task)->create();

        $task->delete();

        $this->assertDatabaseEmpty('task_activities');
    }
}
