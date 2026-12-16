<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\AutomationAction;
use App\Enums\AutomationTrigger;
use App\Enums\CustomFieldType;
use App\Enums\ProjectRole;
use App\Models\Automation;
use App\Models\CustomField;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AutomationNotice;
use App\Notifications\TaskCommented;
use App\Notifications\TaskCompletionChanged;
use App\Notifications\TasksCompletionChanged;
use App\Notifications\TaskStatusChanged;
use App\Services\InboxTextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

final class AutomationTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private User $owner;

    private User $bernd;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-08 10:00:00');
        $this->project = Project::factory()->create();
        $this->owner = User::factory()->create(['name' => 'Olaf']);
        $this->bernd = User::factory()->create(['name' => 'Bernd']);
        $this->anna = User::factory()->create(['name' => 'Anna']);
        $this->project->setRole($this->owner, ProjectRole::Admin);
        $this->project->setRole($this->bernd, ProjectRole::Editor);
        $this->project->setRole($this->anna, ProjectRole::Editor);
    }

    /**
     * @param  list<array{type: AutomationAction, value: mixed}>  $actions
     * @param  array<string, mixed>  $attributes
     */
    private function rule(AutomationTrigger $trigger, ?int $value, array $actions, array $attributes = []): Automation
    {
        return Automation::factory()->create([
            'project_id' => $this->project->id,
            'created_by' => $this->owner->id,
            'name' => 'Regel',
            'trigger' => $trigger,
            'trigger_value' => $value,
            'actions' => array_map(fn (array $action) => ['type' => $action['type']->value, 'value' => $action['value']], $actions),
            ...$attributes,
        ]);
    }

    private function task(array $attributes = []): Task
    {
        return Task::factory()->for($this->project)->create($attributes);
    }

    public function test_a_status_trigger_sets_the_assignee_and_records_it_under_the_rule_name(): void
    {
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]], ['name' => 'Fertig an Anna']);
        $task = $this->task(['assignee_id' => null]);

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertSame($this->anna->id, $task->fresh()->assignee_id);

        $entry = $task->activities()->where('type', ActivityType::AssigneeChanged)->sole();
        $this->assertNull($entry->user_id);
        $this->assertNotNull($entry->automation_id);
        $this->assertSame('Automatisierung „Fertig an Anna“', $entry->actorName());
        $this->assertSame('Bernd', $entry->triggeredBy());

        $this->assertSame($this->bernd->id, $task->activities()->where('type', ActivityType::StatusChanged)->sole()->user_id);
    }

    public function test_the_task_that_triggered_the_rule_is_brought_up_to_date(): void
    {
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id], ['type' => AutomationAction::ShiftDueDate, 'value' => 3]]);
        $task = $this->task(['assignee_id' => null, 'due_date' => null]);

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertSame($this->anna->id, $task->assignee_id);
        $this->assertSame('2026-10-11', $task->due_date->toDateString());
        $this->assertSame([], $task->getDirty());
    }

    public function test_an_assignee_trigger_without_a_person_reacts_to_every_assignment(): void
    {
        $this->rule(AutomationTrigger::AssigneeChanged, null, [['type' => AutomationAction::AddTag, 'value' => $tag = Tag::factory()->for($this->project)->create(['name' => 'zugewiesen'])->id]]);
        $task = $this->task(['assignee_id' => null]);

        $this->actingAs($this->bernd);
        $task->update(['assignee_id' => $this->anna->id]);

        $this->assertSame([$tag], $task->tags()->pluck('tags.id')->all());
        $this->assertSame(['zugewiesen'], $task->activities()->where('type', ActivityType::TagsAdded)->sole()->data['names']);
    }

    public function test_a_tag_trigger_reacts_when_the_tag_is_added_and_to_no_other_tag(): void
    {
        $bug = Tag::factory()->for($this->project)->create(['name' => 'Bug']);
        $other = Tag::factory()->for($this->project)->create(['name' => 'Idee']);
        $this->rule(AutomationTrigger::TagAdded, $bug->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]]);
        $first = $this->task();
        $second = $this->task();

        $this->actingAs($this->bernd);
        $first->logSyncChanges(ActivityType::TagsAdded, ActivityType::TagsRemoved, $first->tags()->sync([$other->id]), fn () => ['Idee']);
        $second->logSyncChanges(ActivityType::TagsAdded, ActivityType::TagsRemoved, $second->tags()->sync([$bug->id]), fn () => ['Bug']);

        $this->assertNotSame($this->anna->id, $first->fresh()->assignee_id);
        $this->assertSame($this->anna->id, $second->fresh()->assignee_id);
    }

    public function test_a_field_trigger_reacts_when_the_select_field_gets_the_value(): void
    {
        $priority = $this->project->customFields()->where('name', 'Priorität')->firstOrFail();
        $urgent = $priority->options->firstWhere('name', 'Dringend');
        $high = $priority->options->firstWhere('name', 'Hoch');
        $this->rule(AutomationTrigger::FieldSet, $priority->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]], ['name' => 'Eilt', 'trigger_field_value' => (string) $urgent->id]);
        $other = $this->task();
        $task = $this->task();

        $this->actingAs($this->bernd);
        $other->setFieldValue($priority, ['option_id' => $high->id, 'value' => null]);
        $task->setFieldValue($priority, ['option_id' => $urgent->id, 'value' => null]);

        $this->assertNotSame($this->anna->id, $other->fresh()->assignee_id);
        $this->assertSame($this->anna->id, $task->assignee_id);
        $entry = $task->activities()->where('type', ActivityType::AssigneeChanged)->sole();
        $this->assertNull($entry->user_id);
        $this->assertSame('Eilt', $entry->data['automation']);

        // Setting it again, to another value or clearing it does not fire once more
        $task->update(['assignee_id' => $this->bernd->id]);
        $task->setFieldValue($priority, ['option_id' => $urgent->id, 'value' => null]);
        $task->setFieldValue($priority, ['option_id' => $high->id, 'value' => null]);
        $task->setFieldValue($priority, null);
        $this->assertSame($this->bernd->id, $task->fresh()->assignee_id);
    }

    public function test_a_field_trigger_compares_text_number_and_date_by_their_kind(): void
    {
        $customer = CustomField::factory()->for($this->project)->create(['name' => 'Kundenname', 'type' => CustomFieldType::Text]);
        $effort = CustomField::factory()->for($this->project)->create(['name' => 'Aufwand', 'type' => CustomFieldType::Number]);
        $review = CustomField::factory()->for($this->project)->create(['name' => 'Review am', 'type' => CustomFieldType::Date]);
        $comment = fn (string $text) => [['type' => AutomationAction::Comment, 'value' => $text]];
        $this->rule(AutomationTrigger::FieldSet, $customer->id, $comment('Kunde'), ['trigger_field_value' => 'Müller AG']);
        $this->rule(AutomationTrigger::FieldSet, $effort->id, $comment('Aufwand'), ['trigger_field_value' => '8']);
        $this->rule(AutomationTrigger::FieldSet, $review->id, $comment('Review'), ['trigger_field_value' => '2026-12-24']);
        $this->rule(AutomationTrigger::FieldSet, $customer->id, $comment('Irgendein Kunde'));
        $task = $this->task();
        $set = fn (CustomField $field, string $value) => $task->setFieldValue($field, ['option_id' => null, 'value' => $value]);

        $this->actingAs($this->bernd);
        $set($customer, 'Meier GmbH');
        $set($effort, '8.5');
        $set($review, '2026-12-23');
        $this->assertSame(['Irgendein Kunde'], $task->comments()->pluck('body')->all());

        $set($customer, '  müller ag ');
        $set($effort, '8.0');
        $set($review, '2026-12-24');
        $task->setFieldValue($customer, null);

        $this->assertSame(['Irgendein Kunde', 'Kunde', 'Irgendein Kunde', 'Aufwand', 'Review'], $task->comments()->orderBy('id')->pluck('body')->all());
    }

    public function test_a_rule_sets_and_clears_fields_under_its_name(): void
    {
        $priority = $this->project->customFields()->where('name', 'Priorität')->firstOrFail();
        $high = $priority->options->firstWhere('name', 'Hoch');
        $effort = CustomField::factory()->for($this->project)->create(['name' => 'Aufwand', 'type' => CustomFieldType::Number]);
        $task = $this->task();
        $task->setFieldValue($effort, ['option_id' => null, 'value' => '5']);
        $this->rule(AutomationTrigger::Completed, null, [
            ['type' => AutomationAction::SetField, 'value' => ['field' => $priority->id, 'value' => (string) $high->id]],
            ['type' => AutomationAction::SetField, 'value' => ['field' => $effort->id, 'value' => null]],
        ], ['name' => 'Abschluss']);

        $this->actingAs($this->bernd);
        $task->markDone();

        $this->assertSame($high->id, $task->fieldValues()->where('custom_field_id', $priority->id)->value('option_id'));
        $this->assertFalse($task->fieldValues()->where('custom_field_id', $effort->id)->exists());
        $entries = $task->activities()->where('type', ActivityType::FieldChanged)->whereNotNull('automation_id')->get();
        $this->assertSame(['Abschluss', 'Abschluss'], $entries->pluck('data.automation')->all());
    }

    public function test_a_rule_never_sets_the_field_it_reacts_to_and_skips_values_that_no_longer_fit(): void
    {
        $priority = $this->project->customFields()->where('name', 'Priorität')->firstOrFail();
        $urgent = $priority->options->firstWhere('name', 'Dringend');
        $low = $priority->options->firstWhere('name', 'Niedrig');
        $effort = CustomField::factory()->for($this->project)->create(['name' => 'Aufwand', 'type' => CustomFieldType::Number]);
        $this->rule(AutomationTrigger::FieldSet, $priority->id, [
            ['type' => AutomationAction::SetField, 'value' => ['field' => $priority->id, 'value' => (string) $low->id]],
            ['type' => AutomationAction::SetField, 'value' => ['field' => $effort->id, 'value' => 'viel']],
            ['type' => AutomationAction::Comment, 'value' => 'Gelaufen'],
        ], ['trigger_field_value' => (string) $urgent->id]);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->setFieldValue($priority, ['option_id' => $urgent->id, 'value' => null]);

        $this->assertSame($urgent->id, $task->fieldValues()->where('custom_field_id', $priority->id)->value('option_id'));
        $this->assertFalse($task->fieldValues()->where('custom_field_id', $effort->id)->exists());
        $this->assertSame(['Gelaufen'], $task->comments()->pluck('body')->all());
    }

    public function test_a_field_trigger_on_the_task_page_shows_what_the_rule_changed_and_a_second_save_keeps_it(): void
    {
        $priority = $this->project->customFields()->where('name', 'Priorität')->firstOrFail();
        $urgent = $priority->options->firstWhere('name', 'Dringend');
        $review = $this->project->statuses()->create(['name' => 'Review', 'color' => 'amber', 'position' => 5]);
        $effort = CustomField::factory()->for($this->project)->create(['name' => 'Aufwand', 'type' => CustomFieldType::Number]);
        $this->rule(AutomationTrigger::FieldSet, $priority->id, [
            ['type' => AutomationAction::SetStatus, 'value' => $review->id],
            ['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id],
            ['type' => AutomationAction::SetField, 'value' => ['field' => $effort->id, 'value' => '3']],
        ], ['trigger_field_value' => (string) $urgent->id]);
        $task = $this->task(['assignee_id' => null]);

        $page = Livewire::actingAs($this->bernd)->test('pages::tasks.show', ['task' => $task])
            ->set("fieldValues.{$priority->id}", (string) $urgent->id)
            ->call('save')->assertHasNoErrors()
            ->assertSet('statusId', (string) $review->id)
            ->assertSet('assigneeId', (string) $this->anna->id)
            ->assertSet("fieldValues.{$effort->id}", '3');

        $page->set('title', 'Neuer Titel')->call('save')->assertHasNoErrors();

        $task->refresh();
        $this->assertSame($review->id, $task->status_id);
        $this->assertSame($this->anna->id, $task->assignee_id);
        $this->assertSame('3', $task->fieldValues()->where('custom_field_id', $effort->id)->value('value'));
    }

    public function test_a_tag_a_rule_adds_while_the_task_page_saves_is_not_undone_by_the_form(): void
    {
        $checked = Tag::factory()->for($this->project)->create(['name' => 'geprüft']);
        $mine = Tag::factory()->for($this->project)->create(['name' => 'Kunde']);
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::AddTag, 'value' => $checked->id]]);
        $task = $this->task();

        Livewire::actingAs($this->bernd)->test('pages::tasks.show', ['task' => $task])
            ->set('statusId', (string) $this->project->statuses()->skip(1)->firstOrFail()->id)
            ->set('tagIds', [(string) $mine->id])
            ->call('save')->assertHasNoErrors()
            ->assertSet('tagIds', [(string) $checked->id, (string) $mine->id]);

        $this->assertEqualsCanonicalizing([$checked->id, $mine->id], $task->tags()->pluck('tags.id')->all());
    }

    public function test_conditions_must_hold_after_the_change(): void
    {
        $bug = Tag::factory()->for($this->project)->create();
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]], ['conditions' => ['tag_id' => $bug->id]]);
        $plain = $this->task();
        $tagged = $this->task();
        $tagged->tags()->attach($bug);

        $this->actingAs($this->bernd);
        $plain->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);
        $tagged->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertNull($plain->fresh()->assignee_id);
        $this->assertSame($this->anna->id, $tagged->fresh()->assignee_id);
    }

    public function test_rules_do_not_trigger_each_other(): void
    {
        $tag = Tag::factory()->for($this->project)->create();
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::AddTag, 'value' => $tag->id]]);
        $this->rule(AutomationTrigger::TagAdded, $tag->id, [['type' => AutomationAction::Comment, 'value' => 'Kette']]);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertSame(1, $task->tags()->count());
        $this->assertSame(0, $task->comments()->count());
    }

    public function test_the_other_actions_set_status_tag_due_date_and_write_a_comment_in_the_rules_name(): void
    {
        Notification::fake();
        $review = $this->project->statuses()->get()->last();
        $tag = Tag::factory()->for($this->project)->create(['name' => 'geprüft']);
        $this->rule(AutomationTrigger::AssigneeChanged, $this->anna->id, [
            ['type' => AutomationAction::SetStatus, 'value' => $review->id],
            ['type' => AutomationAction::AddTag, 'value' => $tag->id],
            ['type' => AutomationAction::ShiftDueDate, 'value' => 7],
            ['type' => AutomationAction::Comment, 'value' => 'Bitte prüfen'],
        ], ['name' => 'Übergabe']);
        $task = $this->task(['assignee_id' => $this->bernd->id, 'due_date' => '2026-10-10']);
        $task->collaborators()->attach($this->bernd);

        $this->actingAs($this->owner);
        $task->update(['assignee_id' => $this->anna->id]);

        $task->refresh();
        $this->assertSame($review->id, $task->status_id);
        $this->assertSame('2026-10-17', $task->due_date->toDateString());
        $this->assertTrue($task->tags->contains($tag));

        $comment = $task->comments()->sole();
        $this->assertNull($comment->user_id);
        $this->assertSame('Automatisierung „Übergabe“', $comment->authorName());
        Notification::assertSentTo($this->bernd, TaskCommented::class, fn (TaskCommented $notification) => $notification->comment->is($comment));
    }

    public function test_status_notifications_name_the_rule_and_skip_the_person_who_triggered_it(): void
    {
        Notification::fake();
        $review = $this->project->statuses()->get()->last();
        $this->rule(AutomationTrigger::AssigneeChanged, $this->anna->id, [['type' => AutomationAction::SetStatus, 'value' => $review->id]], ['name' => 'Übergabe']);
        $task = $this->task(['assignee_id' => $this->bernd->id]);
        $task->collaborators()->attach($this->bernd);

        $this->actingAs($this->anna);
        $task->update(['assignee_id' => $this->anna->id]);

        Notification::assertSentTo($this->bernd, TaskStatusChanged::class, fn (TaskStatusChanged $notification) => $notification->changedBy === 'Automatisierung „Übergabe“' && $notification->newStatus === $review->name);
        Notification::assertNotSentTo($this->anna, TaskStatusChanged::class);
    }

    public function test_notify_puts_an_entry_in_the_inbox_of_another_person_only(): void
    {
        $this->rule(AutomationTrigger::Completed, null, [
            ['type' => AutomationAction::Notify, 'value' => $this->anna->id],
            ['type' => AutomationAction::Notify, 'value' => $this->bernd->id],
        ], ['name' => 'Bescheid']);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->markDone();

        $this->assertSame(0, $this->bernd->notifications()->where('type', AutomationNotice::class)->count());
        $notice = $this->anna->notifications()->where('type', AutomationNotice::class)->sole();
        $this->assertSame($task->id, $notice->data['task_id']);
        $this->assertSame('Automatisierung „Bescheid“ hat diese Aufgabe für dich markiert', InboxTextService::sentence($notice));
    }

    public function test_people_without_access_to_the_project_are_not_assigned_or_notified(): void
    {
        $outsider = User::factory()->create();
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [
            ['type' => AutomationAction::SetAssignee, 'value' => $outsider->id],
            ['type' => AutomationAction::Notify, 'value' => $outsider->id],
        ]);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertNull($task->fresh()->assignee_id);
        $this->assertSame(0, $outsider->notifications()->count());
    }

    public function test_values_from_another_project_are_ignored(): void
    {
        $foreign = Project::factory()->create();
        $foreignTag = Tag::factory()->for($foreign)->create();
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [
            ['type' => AutomationAction::AddTag, 'value' => $foreignTag->id],
            ['type' => AutomationAction::SetStatus, 'value' => $foreign->defaultStatus()->id],
        ]);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertSame(0, $task->tags()->count());
        $this->assertSame($this->project->statuses()->skip(1)->firstOrFail()->id, $task->fresh()->status_id);
    }

    public function test_a_rule_switches_itself_off_when_its_creator_may_no_longer_edit(): void
    {
        $rule = $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]]);
        $this->project->setRole($this->owner, ProjectRole::Viewer);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertNull($task->fresh()->assignee_id);
        $this->assertFalse($rule->fresh()->enabled);
    }

    public function test_disabled_rules_and_rules_of_other_projects_do_not_run(): void
    {
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]], ['enabled' => false]);
        $other = Project::factory()->create();
        $other->setRole($this->owner, ProjectRole::Admin);
        Automation::factory()->create([
            'project_id' => $other->id,
            'created_by' => $this->owner->id,
            'trigger' => AutomationTrigger::StatusChanged,
            'trigger_value' => $this->project->statuses()->skip(1)->firstOrFail()->id,
            'actions' => [['type' => AutomationAction::SetAssignee->value, 'value' => $this->anna->id]],
        ]);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertNull($task->fresh()->assignee_id);
    }

    public function test_a_broken_action_does_not_stop_the_save_or_the_next_actions(): void
    {
        $this->rule(AutomationTrigger::Completed, null, [
            ['type' => AutomationAction::ShiftDueDate, 'value' => 'abc'],
            ['type' => AutomationAction::Comment, 'value' => 'Weiter'],
        ]);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->markDone();

        $this->assertTrue($task->fresh()->isDone());
        $this->assertSame(1, $task->comments()->count());
    }

    public function test_the_task_page_shows_the_rule_as_author_with_the_person_who_triggered_it(): void
    {
        $this->rule(AutomationTrigger::Completed, null, [
            ['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id],
            ['type' => AutomationAction::Comment, 'value' => 'Danke fürs Erledigen'],
        ], ['name' => 'Fertig an Anna']);
        $task = $this->task(['assignee_id' => null]);

        $this->actingAs($this->bernd);
        $task->markDone();

        $this->get(route('tasks.show', $task))->assertOk()
            ->assertSee('Automatisierung „Fertig an Anna“', false)
            ->assertSee('Danke fürs Erledigen')
            ->assertSee('ausgelöst durch Bernd');

        Livewire::test('pages::tasks.show', ['task' => $task])->assertOk();
    }

    public function test_the_entry_keeps_the_name_when_the_rule_is_deleted(): void
    {
        $rule = $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]], ['name' => 'Alte Regel']);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);
        $rule->delete();

        $entry = $task->activities()->where('type', ActivityType::AssigneeChanged)->sole();
        $this->assertNull($entry->automation_id);
        $this->assertSame('Automatisierung „Alte Regel“', $entry->actorName());
    }

    public function test_moving_the_due_date_back_keeps_the_start_before_it(): void
    {
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::ShiftDueDate, 'value' => -5]]);
        $task = $this->task(['start_date' => '2026-10-12', 'due_date' => '2026-10-15']);

        $this->actingAs($this->owner);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $task->refresh();
        $this->assertSame('2026-10-10', $task->due_date->toDateString());
        $this->assertSame('2026-10-10', $task->start_date->toDateString());
    }

    public function test_a_task_without_due_date_is_due_the_given_days_from_today(): void
    {
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::ShiftDueDate, 'value' => 3]]);
        $task = $this->task(['start_date' => null, 'due_date' => null]);

        $this->actingAs($this->owner);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertSame('2026-10-11', $task->fresh()->due_date->toDateString());
    }

    public function test_rules_for_other_changes_cost_a_single_query(): void
    {
        $this->rule(AutomationTrigger::TagAdded, Tag::factory()->for($this->project)->create()->id, [['type' => AutomationAction::Comment, 'value' => 'x']]);
        $task = $this->task();
        $this->actingAs($this->owner);

        DB::enableQueryLog();
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);
        $automationQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], '"automations"'));

        $this->assertCount(1, $automationQueries);
        $this->assertStringContainsString('"trigger" = ?', $automationQueries->first()['query']);
    }

    public function test_an_automation_that_assigns_a_collaborator_takes_them_off_the_collaborators(): void
    {
        $this->rule(AutomationTrigger::StatusChanged, $this->project->statuses()->skip(1)->firstOrFail()->id, [['type' => AutomationAction::SetAssignee, 'value' => $this->anna->id]]);
        $task = $this->task(['assignee_id' => null]);
        $task->collaborators()->attach($this->anna);

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->assertSame($this->anna->id, $task->fresh()->assignee_id);
        $this->assertSame(0, $task->collaborators()->count());
    }

    public function test_a_completed_trigger_fires_when_the_task_is_finished_and_not_when_it_is_reopened(): void
    {
        $this->rule(AutomationTrigger::Completed, null, [['type' => AutomationAction::Comment, 'value' => 'Geschafft']], ['name' => 'Abschluss']);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->update(['status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);
        $this->assertSame(0, $task->comments()->count());

        $task->toggleDone();
        $this->assertSame(['Geschafft'], $task->comments()->pluck('body')->all());

        $task->toggleDone();
        $this->assertFalse($task->fresh()->isDone());
        $this->assertSame(1, $task->comments()->count());

        $task->toggleDone();
        $this->assertSame(2, $task->comments()->count());
    }

    public function test_a_task_that_is_created_finished_or_finished_again_does_not_fire_the_completed_trigger_twice(): void
    {
        $this->rule(AutomationTrigger::Completed, null, [['type' => AutomationAction::Comment, 'value' => 'Geschafft']]);
        $task = $this->task();

        $this->actingAs($this->bernd);
        $task->markDone();
        $task->markDone();

        $this->assertSame(1, $task->comments()->count());
    }

    public function test_the_complete_action_finishes_the_task_without_moving_it(): void
    {
        $this->rule(AutomationTrigger::AssigneeChanged, $this->anna->id, [['type' => AutomationAction::Complete, 'value' => null]], ['name' => 'Gleich erledigt']);
        $task = $this->task(['assignee_id' => null, 'status_id' => $this->project->statuses()->skip(1)->firstOrFail()->id]);

        $this->actingAs($this->bernd);
        $task->update(['assignee_id' => $this->anna->id]);

        $task->refresh();
        $this->assertTrue($task->isDone());
        $this->assertSame($this->project->statuses()->skip(1)->firstOrFail()->id, $task->status_id);

        $entry = $task->activities()->where('type', ActivityType::Completed)->sole();
        $this->assertNull($entry->user_id);
        $this->assertSame('Automatisierung „Gleich erledigt“', $entry->actorName());
    }

    public function test_the_task_that_triggered_a_complete_rule_says_it_is_done_without_loading_it_again(): void
    {
        $this->rule(AutomationTrigger::AssigneeChanged, $this->anna->id, [['type' => AutomationAction::Complete, 'value' => null]]);
        $task = $this->task(['assignee_id' => null]);

        $this->actingAs($this->bernd);
        $task->assignTo($this->anna);

        $this->assertTrue($task->isDone());
        $this->assertSame([], $task->getDirty());
        $this->assertTrue($task->fresh()->completed_at->equalTo($task->completed_at));
    }

    public function test_a_rule_completing_a_task_tells_the_people_in_its_own_name_and_is_never_bundled(): void
    {
        $this->rule(AutomationTrigger::AssigneeChanged, $this->anna->id, [['type' => AutomationAction::Complete, 'value' => null]], ['name' => 'Gleich erledigt']);
        $first = $this->task(['assignee_id' => $this->bernd->id]);
        $second = $this->task(['assignee_id' => $this->bernd->id]);
        foreach ([$first, $second] as $task) {
            $task->collaborators()->attach($this->bernd);
        }
        Notification::fake();

        $this->actingAs($this->owner);
        Task::bundlingStatusNotifications(function () use ($first, $second) {
            $first->assignTo($this->anna);
            $second->assignTo($this->anna);
        });

        Notification::assertSentToTimes($this->bernd, TaskCompletionChanged::class, 2);
        Notification::assertSentTo($this->bernd, TaskCompletionChanged::class, fn (TaskCompletionChanged $notification) => $notification->completed && $notification->changedBy === 'Automatisierung „Gleich erledigt“');
        Notification::assertNotSentTo($this->bernd, TasksCompletionChanged::class);
    }

    public function test_the_complete_action_keeps_the_time_of_a_task_that_is_finished_already(): void
    {
        $this->rule(AutomationTrigger::AssigneeChanged, null, [['type' => AutomationAction::Complete, 'value' => null]]);
        $task = $this->task(['assignee_id' => null]);
        $task->markDone();
        $completedAt = $task->fresh()->completed_at;

        $this->travel(2)->hours();
        $this->actingAs($this->bernd);
        $task->update(['assignee_id' => $this->anna->id]);

        $this->assertTrue($task->fresh()->completed_at->equalTo($completedAt));
        $this->assertSame(1, $task->activities()->where('type', ActivityType::Completed)->count());
    }

    public function test_the_completed_trigger_takes_no_value(): void
    {
        $this->assertFalse(AutomationTrigger::Completed->takesValue());
        $this->assertTrue(AutomationTrigger::StatusChanged->takesValue());
        $this->assertTrue(AutomationTrigger::TagAdded->takesValue());
        $this->assertSame(ActivityType::Completed, AutomationTrigger::Completed->activityType());
    }
}
