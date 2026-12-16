<?php

namespace Tests\Feature;

use App\Enums\CustomFieldType;
use App\Enums\ProjectRole;
use App\Enums\RepeatMode;
use App\Enums\RepeatUnit;
use App\Models\CustomField;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

final class BulkTaskActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->project = Project::factory()->create();
        $this->project->setRole($this->user, ProjectRole::Editor);
        $this->actingAs($this->user);
    }

    private function task(string $title, array $attributes = []): Task
    {
        return Task::factory()->for($this->project)->create(['title' => $title] + $attributes);
    }

    private function list(array $selected = [])
    {
        $page = Livewire::test('pages::projects.show', ['project' => $this->project])->set('selecting', true);

        return $selected === [] ? $page : $page->set('selected', array_map(fn (Task $task) => (string) $task->id, $selected));
    }

    public function test_completing_many_tasks_costs_a_fixed_number_of_queries_per_task(): void
    {
        $collaborator = User::factory()->create();
        $this->project->setRole($collaborator, ProjectRole::Editor);
        $queriesFor = function (int $count) use ($collaborator): int {
            $tasks = Collection::range(1, $count)->map(function (int $number) use ($collaborator): Task {
                $task = $this->task("Aufgabe $number", ['assignee_id' => $collaborator->id]);
                $task->collaborators()->attach($collaborator);

                return $task;
            });
            $page = $this->list($tasks->all());

            DB::flushQueryLog();
            DB::enableQueryLog();
            $page->call('bulkComplete');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $forFive = $queriesFor(5);
        $forFifteen = $queriesFor(15);

        $this->assertLessThanOrEqual(3, ($forFifteen - $forFive) / 10, "{$forFive} queries for 5 tasks, {$forFifteen} for 15");
    }

    public function test_the_list_offers_selecting_to_editors_only(): void
    {
        $this->task('Eins');

        Livewire::test('pages::projects.show', ['project' => $this->project])->assertSee('Aufgabe auswählen')->assertSet('selecting', false);

        $viewer = User::factory()->create();
        $this->project->setRole($viewer, ProjectRole::Viewer);
        Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $this->project])->assertDontSee('Aufgabe auswählen')->call('startSelecting')->assertForbidden();
    }

    public function test_the_checkbox_is_for_selecting_and_a_button_of_its_own_completes(): void
    {
        $task = $this->task('Eins');

        $page = Livewire::test('pages::projects.show', ['project' => $this->project])
            ->assertSee('Als erledigt markieren')
            ->call('startSelecting')
            ->set('selected', [(string) $task->id])
            ->assertSet('selecting', true)
            ->assertSet('selected', [(string) $task->id]);

        $this->assertFalse($task->fresh()->isDone());

        $page->call('toggleDone', $task->id);
        $this->assertTrue($task->fresh()->isDone());
    }

    public function test_the_checkbox_of_a_viewer_cannot_start_a_selection(): void
    {
        $this->task('Eins');
        $viewer = User::factory()->create();
        $this->project->setRole($viewer, ProjectRole::Viewer);

        Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $this->project])->call('startSelecting')->assertForbidden();
    }

    public function test_selecting_shows_checkboxes_and_the_action_bar_with_a_count(): void
    {
        $a = $this->task('Eins');
        $b = $this->task('Zwei');

        $this->list([$a])->assertSee('Auswahl beenden')->assertSee('Als erledigt markieren')->assertSee('Ändern')->assertSee('Löschen')->assertSeeHtml('$wire.selected');
        $this->list([$a, $b])->assertSee('Auswahl beenden');
        $this->list()->call('stopSelecting')->assertSet('selecting', false)->assertSeeHtml('x-show="$wire.selecting"');
    }

    public function test_the_page_can_be_selected_and_deselected_at_once(): void
    {
        $this->task('Eins');
        $this->task('Zwei');

        $page = $this->list()->call('togglePage');
        $this->assertCount(2, $page->instance()->selectedIds);

        $page->call('togglePage');
        $this->assertSame([], $page->instance()->selectedIds);
    }

    public function test_everything_matching_the_filters_can_be_selected_beyond_the_loaded_page(): void
    {
        Task::factory()->for($this->project)->count(60)->create();

        $page = $this->list();
        $this->assertCount(50, $page->instance()->tasks);

        $page->call('selectAllMatching');
        $this->assertCount(60, $page->instance()->selectedIds);
        $page->assertSet('selected', fn ($ids) => count($ids) === 60);
    }

    public function test_the_offer_to_select_everything_goes_when_everything_is_selected_and_the_boxes_stand_in_one_line(): void
    {
        Task::factory()->for($this->project)->count(60)->create();

        $html = $this->list()->call('startSelecting')->set('selected', [(string) $this->project->tasks()->first()->id])->html();

        // The button counts the browser's selection, so it disappears without a request once all 60 are ticked
        $this->assertMatchesRegularExpression('/x-show="\$wire\.selected\.length (<|&lt;) 60"/', $html);
        $this->assertStringContainsString('Alle 60 auswählen', $html);

        // The box of the header stands in a 24px box, like the boxes of the rows (which share a cell with the done button)
        $this->assertMatchesRegularExpression('/size-6 items-center justify-center"[^>]*x-show="\$wire\.selecting"[^>]*>\s*<ui-checkbox[^>]*aria-label="Alle sichtbaren Aufgaben auswählen"/', $html);
        $this->assertStringContainsString('grid shrink-0 place-items-center size-6 max-sm:size-10', $html);
    }

    public function test_changing_the_filters_forgets_the_selection(): void
    {
        $a = $this->task('Eins');

        $this->list([$a])->set('doneFilter', 'all')->assertSet('selected', []);
        $this->list([$a])->call('resetFilters')->assertSet('selected', []);
        $this->list([$a])->call('clearFilter', 'assignee')->assertSet('selected', []);
    }

    public function test_only_tasks_that_are_still_shown_by_the_filters_count(): void
    {
        $open = $this->task('Offen');
        $done = Task::factory()->for($this->project)->done()->create(['title' => 'Fertig']);

        $page = $this->list([$open, $done]);
        $this->assertSame([$open->id], $page->instance()->selectedIds);

        $page->set('doneFilter', 'all')->set('selected', [(string) $open->id, (string) $done->id]);
        $this->assertEqualsCanonicalizing([$open->id, $done->id], $page->instance()->selectedIds);
    }

    public function test_foreign_subtasks_and_headings_cannot_be_selected(): void
    {
        $mine = $this->task('Mein');
        $foreign = Task::factory()->for(Project::factory()->create())->create();
        $child = $this->task('Kind', ['parent_id' => $mine->id]);
        $heading = $this->task('Abschnitt', ['is_section' => true]);

        $page = $this->list([$mine, $foreign, $child, $heading]);

        $this->assertSame([$mine->id], $page->instance()->selectedIds);

        $page->call('bulkDelete');
        $this->assertNotNull(Task::find($foreign->id));
        $this->assertNull(Task::find($mine->id));
        $this->assertNotNull(Task::find($heading->id));
    }

    public function test_selected_tasks_can_be_completed(): void
    {
        $a = $this->task('Eins');
        $b = $this->task('Zwei');
        $c = $this->task('Drei');

        $this->list([$a, $b])->call('bulkComplete')->assertSet('selecting', false)->assertSet('selected', []);

        $this->assertTrue($a->fresh()->isDone());
        $this->assertTrue($b->fresh()->isDone());
        $this->assertFalse($c->fresh()->isDone());
        $this->assertContains('hat die Aufgabe erledigt', $a->activities()->get()->map->sentence()->all());
    }

    public function test_completing_leaves_the_status_alone_and_skips_tasks_that_are_done_already(): void
    {
        $inWork = $this->project->statuses()->where('name', 'In Arbeit')->firstOrFail();
        $a = $this->task('Eins');
        $b = $this->task('Zwei', ['status_id' => $inWork->id]);
        $finished = Task::factory()->for($this->project)->done()->create(['title' => 'Fertig', 'completed_at' => '2026-10-01 12:00:00']);
        $statusOfA = $a->status_id;

        $this->list([$a, $b, $finished])->set('doneFilter', 'all')->set('selected', [(string) $a->id, (string) $b->id, (string) $finished->id])->call('bulkComplete');

        $this->assertSame($statusOfA, $a->fresh()->status_id);
        $this->assertSame($inWork->id, $b->fresh()->status_id);
        $this->assertTrue($a->fresh()->isDone());
        $this->assertTrue($b->fresh()->isDone());
        $this->assertSame('2026-10-01 12:00:00', $finished->fresh()->completed_at->toDateTimeString());
        $this->assertNotContains('hat die Aufgabe erledigt', $finished->activities()->get()->map->sentence()->all());
    }

    public function test_selected_tasks_can_be_reopened_and_keep_their_status(): void
    {
        $inWork = $this->project->statuses()->where('name', 'In Arbeit')->firstOrFail();
        $a = $this->task('Eins', ['completed_at' => '2026-10-01 12:00:00', 'status_id' => $inWork->id]);
        $b = $this->task('Zwei', ['completed_at' => '2026-10-02 12:00:00']);
        $c = $this->task('Drei', ['completed_at' => '2026-10-03 12:00:00']);

        $this->list([$a, $b])->set('doneFilter', 'all')->set('selected', [(string) $a->id, (string) $b->id])->call('bulkReopen')
            ->assertSet('selecting', false)->assertSet('selected', [])
            ->assertDispatched('toast-show', fn (string $event, array $params) => ($params['slots']['text'] ?? null) === '2 Aufgaben wieder geöffnet.');

        $this->assertFalse($a->fresh()->isDone());
        $this->assertFalse($b->fresh()->isDone());
        $this->assertTrue($c->fresh()->isDone());
        $this->assertSame($inWork->id, $a->fresh()->status_id);
        $this->assertContains('hat die Aufgabe wieder geöffnet', $a->activities()->get()->map->sentence()->all());
    }

    public function test_reopening_skips_open_tasks_without_a_log_entry_and_names_one_task_in_the_toast(): void
    {
        $open = $this->task('Offen');
        $done = $this->task('Fertig', ['completed_at' => '2026-10-01 12:00:00']);

        $this->list()->set('doneFilter', 'all')->set('selected', [(string) $open->id])->call('bulkReopen')
            ->assertDispatched('toast-show', fn (string $event, array $params) => ($params['slots']['text'] ?? null) === 'Eine Aufgabe wieder geöffnet.');
        $this->assertNotContains('hat die Aufgabe wieder geöffnet', $open->activities()->get()->map->sentence()->all());

        $this->list()->set('doneFilter', 'all')->set('selected', [(string) $open->id, (string) $done->id])->call('bulkReopen');
        $this->assertNotContains('hat die Aufgabe wieder geöffnet', $open->activities()->get()->map->sentence()->all());
        $this->assertContains('hat die Aufgabe wieder geöffnet', $done->activities()->get()->map->sentence()->all());
    }

    public function test_reopening_needs_a_selection_and_the_right_to_change_the_tasks(): void
    {
        $task = $this->task('Fertig', ['completed_at' => '2026-10-01 12:00:00']);

        $this->list()->set('doneFilter', 'all')->call('bulkReopen')->assertHasErrors('selected');
        $this->assertTrue($task->fresh()->isDone());

        $viewer = User::factory()->create();
        $this->project->setRole($viewer, ProjectRole::Viewer);
        Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $this->project])->set('doneFilter', 'all')->set('selecting', true)->set('selected', [(string) $task->id])->call('bulkReopen')->assertForbidden();
        $this->assertTrue($task->fresh()->isDone());
        $this->actingAs($this->user);

        $page = $this->list([$task])->set('doneFilter', 'all');
        $this->project->update(['archived_at' => now()]);
        $page->call('bulkReopen')->assertForbidden();
        $this->assertTrue($task->fresh()->isDone());
    }

    public function test_the_selection_bar_offers_to_reopen(): void
    {
        $task = $this->task('Eins');

        $this->list([$task])->assertSee('Wieder öffnen')->assertSeeHtml('wire:click="bulkReopen"');
    }

    public function test_status_assignee_and_due_date_are_changed_together_and_the_rest_stays(): void
    {
        $anna = User::factory()->create();
        $this->project->setRole($anna, ProjectRole::Editor);
        $inWork = $this->project->statuses()->where('name', 'In Arbeit')->firstOrFail();
        $a = $this->task('Eins', ['description' => 'Bleibt', 'due_date' => '2026-12-01']);
        $b = $this->task('Zwei');

        $this->list([$a, $b])
            ->set('bulkStatus', (string) $inWork->id)->set('bulkAssignee', (string) $anna->id)->set('bulkDueDate', '2026-12-24')
            ->call('applyBulkChanges')->assertHasNoErrors()->assertSet('selecting', false);

        foreach ([$a, $b] as $task) {
            $task->refresh();
            $this->assertSame($inWork->id, $task->status_id);
            $this->assertSame($anna->id, $task->assignee_id);
            $this->assertSame('2026-12-24', $task->due_date->toDateString());
        }
        $this->assertSame('Bleibt', $a->fresh()->description);
    }

    public function test_untouched_fields_stay_as_they_are(): void
    {
        $anna = User::factory()->create();
        $this->project->setRole($anna, ProjectRole::Editor);
        $task = $this->task('Eins', ['assignee_id' => $anna->id, 'due_date' => '2026-12-01']);

        $this->list([$task])->set('bulkStatus', (string) $this->project->statuses()->skip(1)->firstOrFail()->id)->call('applyBulkChanges');

        $task->refresh();
        $this->assertSame($anna->id, $task->assignee_id);
        $this->assertSame('2026-12-01', $task->due_date->toDateString());
    }

    public function test_assignee_and_due_date_can_be_cleared(): void
    {
        $task = $this->task('Eins', ['assignee_id' => $this->user->id, 'due_date' => '2026-12-01']);

        $this->list([$task])->set('bulkAssignee', 'none')->set('bulkClearDueDate', true)->call('applyBulkChanges')->assertHasNoErrors();

        $task->refresh();
        $this->assertNull($task->assignee_id);
        $this->assertNull($task->due_date);
    }

    public function test_a_new_due_date_before_the_start_moves_the_start(): void
    {
        $task = $this->task('Eins', ['start_date' => '2026-12-10', 'due_date' => '2026-12-20']);

        $this->list([$task])->set('bulkDueDate', '2026-12-05')->call('applyBulkChanges')->assertHasNoErrors();

        $this->assertSame('2026-12-05', $task->fresh()->start_date->toDateString());
        $this->assertSame('2026-12-05', $task->fresh()->due_date->toDateString());
    }

    public function test_tags_are_added_and_removed_with_history(): void
    {
        $bug = Tag::factory()->for($this->project)->create(['name' => 'Bug']);
        $idea = Tag::factory()->for($this->project)->create(['name' => 'Idee']);
        $a = $this->task('Eins');
        $b = $this->task('Zwei');
        $b->tags()->attach($bug);

        $this->list([$a, $b])->set('bulkAddTags', [(string) $idea->id])->set('bulkRemoveTags', [(string) $bug->id])->call('applyBulkChanges')->assertHasNoErrors();

        $this->assertSame([$idea->id], $a->tags()->pluck('tags.id')->all());
        $this->assertSame([$idea->id], $b->tags()->pluck('tags.id')->all());
        $this->assertContains('hat die Tags Idee hinzugefügt', $a->activities()->get()->map->sentence()->all());
        $this->assertContains('hat die Tags Bug entfernt', $b->activities()->get()->map->sentence()->all());
        $this->assertNotContains('hat die Tags Bug entfernt', $a->activities()->get()->map->sentence()->all());
    }

    public function test_custom_fields_are_set_and_removed_with_history(): void
    {
        $priority = $this->project->customFields()->where('type', CustomFieldType::Select)->firstOrFail();
        $high = $priority->options()->skip(2)->firstOrFail();
        $low = $priority->options()->firstOrFail();
        $points = CustomField::factory()->for($this->project)->create(['name' => 'Punkte', 'type' => CustomFieldType::Number]);
        $note = CustomField::factory()->for($this->project)->create(['name' => 'Notiz', 'type' => CustomFieldType::Text]);
        $deadline = CustomField::factory()->for($this->project)->create(['name' => 'Abgabe', 'type' => CustomFieldType::Date]);
        $a = $this->task('Eins');
        $b = $this->task('Zwei');
        $b->setFieldValue($priority, ['option_id' => $low->id, 'value' => null]);
        $b->setFieldValue($note, ['option_id' => null, 'value' => 'Alt']);

        $this->list([$a, $b])
            ->set("bulkFields.{$priority->id}", (string) $high->id)
            ->set("bulkFields.{$points->id}", '5')
            ->set("bulkFields.{$deadline->id}", '2026-12-24')
            ->set("bulkClearFields.{$note->id}", true)
            ->call('applyBulkChanges')->assertHasNoErrors()->assertSet('selecting', false);

        foreach ([$a, $b] as $task) {
            $values = $task->fieldValues()->get()->keyBy('custom_field_id');
            $this->assertSame($high->id, $values[$priority->id]->option_id);
            $this->assertSame('5', $values[$points->id]->value);
            $this->assertSame('2026-12-24', $values[$deadline->id]->value);
            $this->assertArrayNotHasKey($note->id, $values->all());
        }

        $this->assertContains('hat Notiz von „Alt“ auf „–“ geändert', $b->activities()->get()->map->sentence()->all());
    }

    public function test_a_selection_field_can_be_emptied_and_untouched_fields_stay(): void
    {
        $priority = $this->project->customFields()->where('type', CustomFieldType::Select)->firstOrFail();
        $low = $priority->options()->firstOrFail();
        $note = CustomField::factory()->for($this->project)->create(['type' => CustomFieldType::Text]);
        $task = $this->task('Eins');
        $task->setFieldValue($priority, ['option_id' => $low->id, 'value' => null]);
        $task->setFieldValue($note, ['option_id' => null, 'value' => 'Bleibt']);

        $this->list([$task])->set("bulkFields.{$priority->id}", 'none')->call('applyBulkChanges')->assertHasNoErrors();

        $this->assertSame(['Bleibt'], $task->fieldValues()->pluck('value')->all());
    }

    public function test_values_that_do_not_fit_a_field_are_refused(): void
    {
        $task = $this->task('Eins');
        $priority = $this->project->customFields()->where('type', CustomFieldType::Select)->firstOrFail();
        $foreignOption = Project::factory()->create()->customFields()->firstOrFail()->options()->firstOrFail();
        $points = CustomField::factory()->for($this->project)->create(['type' => CustomFieldType::Number]);
        $deadline = CustomField::factory()->for($this->project)->create(['type' => CustomFieldType::Date]);

        $page = $this->list([$task]);

        $page->set("bulkFields.{$priority->id}", (string) $foreignOption->id)->call('applyBulkChanges')->assertHasErrors("bulkFields.{$priority->id}");
        $page->set("bulkFields.{$priority->id}", '')->set("bulkFields.{$points->id}", 'viel')->call('applyBulkChanges')->assertHasErrors("bulkFields.{$points->id}");
        $page->set("bulkFields.{$points->id}", '')->set("bulkFields.{$deadline->id}", 'morgen')->call('applyBulkChanges')->assertHasErrors("bulkFields.{$deadline->id}");

        $this->assertSame(0, $task->fieldValues()->count());
    }

    public function test_removing_wins_over_a_value_and_fields_of_other_projects_are_ignored(): void
    {
        $note = CustomField::factory()->for($this->project)->create(['type' => CustomFieldType::Text]);
        $foreign = CustomField::factory()->for(Project::factory()->create())->create(['type' => CustomFieldType::Text]);
        $task = $this->task('Eins');
        $task->setFieldValue($note, ['option_id' => null, 'value' => 'Alt']);

        $this->list([$task])
            ->set("bulkFields.{$note->id}", 'Neu')->set("bulkClearFields.{$note->id}", true)
            ->set("bulkFields.{$foreign->id}", 'Fremd')
            ->call('applyBulkChanges')->assertHasNoErrors();

        $this->assertSame(0, $task->fieldValues()->count());
    }

    public function test_the_dialog_opens_with_every_field_unchanged_and_folded(): void
    {
        $priority = $this->project->customFields()->firstOrFail();
        $hidden = CustomField::factory()->for($this->project)->create(['show_in_list' => false]);

        $this->list([$this->task('Eins')])
            ->set('bulkMoreFields', true)->set("bulkFields.{$hidden->id}", 'Alt')
            ->call('openBulkEdit')
            ->assertSet('bulkFields', [$priority->id => '', $hidden->id => ''])
            ->assertSet('bulkMoreFields', false);
    }

    public function test_an_error_in_a_folded_field_unfolds_them(): void
    {
        $shown = CustomField::factory()->for($this->project)->create(['type' => CustomFieldType::Number]);
        $hidden = CustomField::factory()->for($this->project)->create(['type' => CustomFieldType::Number, 'show_in_list' => false]);
        $page = $this->list([$this->task('Eins')])->call('openBulkEdit');

        $page->set("bulkFields.{$shown->id}", 'viel')->call('applyBulkChanges')->assertHasErrors("bulkFields.{$shown->id}")->assertSet('bulkMoreFields', false);
        $page->set("bulkFields.{$shown->id}", '')->set("bulkFields.{$hidden->id}", 'viel')->call('applyBulkChanges')->assertHasErrors("bulkFields.{$hidden->id}")->assertSet('bulkMoreFields', true);
    }

    public function test_the_dialog_shows_the_fields_of_the_list_and_folds_the_others_away(): void
    {
        CustomField::factory()->for($this->project)->create(['name' => 'Sichtbar', 'show_in_list' => true]);
        CustomField::factory()->for($this->project)->create(['name' => 'Versteckt', 'show_in_list' => false]);
        $task = $this->task('Eins');

        $html = $this->list([$task])->call('openBulkEdit')->html();
        $dialog = substr($html, strpos($html, 'data-flux-modal'));

        $this->assertStringContainsString('Weitere Felder (1)', $dialog);
        $this->assertLessThan(strpos($dialog, 'Weitere Felder (1)'), strpos($dialog, 'Sichtbar'));
        $this->assertGreaterThan(strpos($dialog, 'Weitere Felder (1)'), strpos($dialog, 'Versteckt'));
    }

    public function test_foreign_ids_in_the_form_are_refused(): void
    {
        $task = $this->task('Eins');
        $foreignStatus = Project::factory()->create()->defaultStatus();
        $foreignTag = Tag::factory()->for(Project::factory()->create())->create();
        $outsider = User::factory()->create();

        $page = $this->list([$task]);

        $page->set('bulkStatus', (string) $foreignStatus->id)->call('applyBulkChanges')->assertHasErrors('bulkStatus');
        $page->set('bulkStatus', '')->set('bulkAssignee', (string) $outsider->id)->call('applyBulkChanges')->assertHasErrors('bulkAssignee');
        $page->set('bulkAssignee', '')->set('bulkAddTags', [(string) $foreignTag->id])->call('applyBulkChanges')->assertHasErrors('bulkAddTags.0');

        $task->refresh();
        $this->assertSame([$this->project->defaultStatus()->id, null, 0], [$task->status_id, $task->assignee_id, $task->tags()->count()]);
    }

    public function test_an_empty_form_or_selection_changes_nothing(): void
    {
        $task = $this->task('Eins');

        $this->list([$task])->call('applyBulkChanges')->assertHasErrors('bulkStatus');
        $this->list()->set('bulkStatus', (string) $this->project->statuses()->skip(1)->firstOrFail()->id)->call('applyBulkChanges')->assertHasErrors('selected');
        $this->list()->call('bulkComplete')->assertHasErrors('selected');

        $this->assertFalse($task->fresh()->isDone());
    }

    public function test_selected_tasks_are_deleted_with_their_subtasks_and_the_flyout_is_told(): void
    {
        $a = $this->task('Eins');
        $b = $this->task('Zwei');
        $keep = $this->task('Behalten');
        $child = $this->task('Kind', ['parent_id' => $a->id]);

        $page = Livewire::test('pages::projects.show', ['project' => $this->project])->set('selecting', true)
            ->set('selected', [(string) $a->id, (string) $b->id])->call('bulkDelete')->assertDispatched('tasks-deleted');

        $this->assertNull(Task::find($a->id));
        $this->assertNull(Task::find($b->id));
        $this->assertNull(Task::find($child->id));
        $this->assertNotNull(Task::find($keep->id));
        $page->assertSet('selecting', false);
    }

    public function test_viewers_and_archived_projects_cannot_change_anything_in_bulk(): void
    {
        $task = $this->task('Eins');
        $viewer = User::factory()->create();
        $this->project->setRole($viewer, ProjectRole::Viewer);

        Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $this->project])->set('selecting', true)->set('selected', [(string) $task->id])->call('bulkDelete')->assertForbidden();
        $this->assertNotNull(Task::find($task->id));
        $this->actingAs($this->user);

        $page = $this->list([$task]);
        $this->project->update(['archived_at' => now()]);
        $page->call('bulkDelete')->assertForbidden();
        $this->assertNotNull(Task::find($task->id));
    }

    public function test_the_done_button_comes_before_the_checkbox_in_one_cell(): void
    {
        $this->task('Eins');

        $html = Livewire::test('pages::projects.show', ['project' => $this->project])->html();

        $done = strpos($html, 'aria-label="Als erledigt markieren: ');
        $select = strpos($html, 'aria-label="Aufgabe auswählen: Eins"');
        $this->assertNotFalse($done);
        $this->assertNotFalse($select);
        $this->assertLessThan($select, $done);
        $this->assertStringContainsString('max-sm:size-10!', $html);
    }

    public function test_the_boxes_of_the_list_are_there_before_the_selection_and_start_it_in_the_browser(): void
    {
        $task = $this->task('Eins');

        // One box for the whole time: it follows `selected` (x-effect), so nothing set by hand outlives the selection
        $page = Livewire::test('pages::projects.show', ['project' => $this->project])
            ->assertSeeHtml('wire:key="select-'.$task->id.'-on"')
            ->assertSeeHtml('$wire.selecting = true; $wire.selected = []; $nextTick(')
            ->assertSeeHtml('wire:key="select-page"');

        $page->call('startSelecting')->assertSeeHtml('wire:key="select-page"');

        $page->call('stopSelecting')->assertSeeHtml('wire:key="select-page"')->assertSet('selected', []);
    }

    public function test_unticking_everything_does_not_end_the_selection_but_the_bar_does(): void
    {
        $one = $this->task('Eins');
        $this->task('Zwei');

        $page = Livewire::test('pages::projects.show', ['project' => $this->project])
            ->call('togglePage')->assertSet('selecting', true)->assertCount('selected', 2)
            ->set('selected', [(string) $one->id])
            ->set('selected', [])->assertSet('selecting', true);

        $this->assertStringNotContainsString('{ $wire.selecting = false; $wire.stopSelecting() }', $page->html());

        $page->set('selected', [(string) $one->id])->call('stopSelecting')->assertSet('selecting', false)->assertSet('selected', []);
    }

    public function test_assigning_in_bulk_takes_the_new_assignee_off_the_collaborators(): void
    {
        $anna = User::factory()->create();
        $this->project->setRole($anna, ProjectRole::Editor);
        $task = $this->task('Eins');
        $task->collaborators()->attach($anna);

        $this->list([$task])->set('bulkAssignee', (string) $anna->id)->call('applyBulkChanges')->assertHasNoErrors();

        $this->assertSame($anna->id, $task->fresh()->assignee_id);
        $this->assertSame(0, $task->collaborators()->count());
    }

    public function test_clearing_the_due_date_in_bulk_ends_the_repetition_and_says_so(): void
    {
        $task = $this->task('Wöchentlich', ['due_date' => '2026-12-01', 'repeat_unit' => RepeatUnit::Week, 'repeat_interval' => 1, 'repeat_mode' => RepeatMode::Schedule]);

        $this->list([$task])->set('bulkClearDueDate', true)->call('applyBulkChanges')->assertHasNoErrors();

        $task->refresh();
        $this->assertNull($task->due_date);
        $this->assertNull($task->repeat_unit);
        $this->assertNull($task->repeat_day);
        $this->assertContains('hat die Wiederholung entfernt', $task->activities()->get()->map->sentence()->all());
    }

    public function test_a_new_due_date_in_bulk_sets_the_wanted_day_of_the_repetition_again(): void
    {
        $task = $this->task('Monatlich', ['due_date' => '2026-12-31', 'repeat_unit' => RepeatUnit::Month, 'repeat_interval' => 1, 'repeat_mode' => RepeatMode::Schedule]);
        $this->assertSame(31, $task->repeat_day);

        $this->list([$task])->set('bulkDueDate', '2026-12-15')->call('applyBulkChanges')->assertHasNoErrors();

        $this->assertSame(15, $task->fresh()->repeat_day);
    }

    public function test_the_dialog_opens_empty_after_an_earlier_try_that_was_not_finished(): void
    {
        $task = $this->task('Eine');

        $page = $this->list([$task])
            ->set('selecting', true)
            ->set('selected', [(string) $task->id])
            ->set('bulkStatus', (string) $this->project->statuses()->skip(1)->firstOrFail()->id)
            ->set('bulkClearDueDate', true)
            ->call('openBulkEdit');

        $page->assertSet('bulkStatus', '')->assertSet('bulkClearDueDate', false)->assertSet('bulkAddTags', [])->assertHasNoErrors();
    }

    public function test_only_someone_who_may_edit_the_project_can_open_the_dialog(): void
    {
        $viewer = User::factory()->create();
        $this->project->setRole($viewer, ProjectRole::Viewer);

        Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $this->project])->call('openBulkEdit')->assertForbidden();
    }
}
