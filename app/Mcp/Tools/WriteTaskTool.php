<?php

namespace App\Mcp\Tools;

use App\Enums\ActivityType;
use App\Enums\CustomFieldType;
use App\Mcp\ToolFailure;
use App\Models\CustomField;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * What creating and changing a task have in common: the same fields, resolved by name like a person would type them.
 */
abstract class WriteTaskTool extends SprintTool
{
    /**
     * @return array<string, mixed>
     */
    protected function taskSchema(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->description('Markdown text. Mention people with @[Name](user:ID). Empty string clears it.'),
            'status' => $schema->string()->description('Name of a status of the project (the column on the board), e.g. "In progress". Finishing a task does not change it.'),
            'done' => $schema->boolean()->description('true finishes the task, false opens it again. It stays in its status.'),
            'assignee' => $schema->string()->description('E-mail address of a project member. Empty string unassigns.'),
            'due_date' => $schema->string()->description('Date as YYYY-MM-DD. Empty string clears it.'),
            'start_date' => $schema->string()->description('Date as YYYY-MM-DD. Must not be after the due date. Empty string clears it.'),
            'tags' => $schema->array()->items($schema->string())->description('Names of existing tags of the project. Replaces the current tags.'),
            'collaborators' => $schema->array()->items($schema->string())->description('E-mail addresses of project members who follow the task. Replaces the current ones.'),
            'fields' => $schema->object()->description('Custom field values by field name, e.g. {"Priority": "High"}. Select fields take the option name. Empty string clears a value.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function taskRules(): array
    {
        return [
            'description' => ['nullable', 'string', 'max:'.Task::MAX_DESCRIPTION_LENGTH],
            'status' => ['nullable', 'string', 'max:255'],
            'done' => ['nullable', 'boolean'],
            'assignee' => ['nullable', 'string', 'max:255'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'tags' => ['nullable', 'array', 'max:50'],
            'tags.*' => ['string', 'max:255'],
            'collaborators' => ['nullable', 'array', 'max:50'],
            'collaborators.*' => ['string', 'max:255'],
            'fields' => ['nullable', 'array', 'max:50'],
        ];
    }

    /**
     * The columns the caller asked to set; what is not mentioned stays as it is.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    protected function columns(Project $project, array $given, ?Task $task = null): array
    {
        $columns = [];

        if (array_key_exists('title', $given)) {
            $columns['title'] = trim($given['title']);
        }

        if (array_key_exists('description', $given)) {
            $columns['description'] = ($given['description'] ?? '') === '' ? null : $given['description'];
        }

        if (! empty($given['status'])) {
            $columns['status_id'] = $project->statuses->first(fn ($status) => mb_strtolower($status->name) === mb_strtolower($given['status']))?->id
                ?? throw new ToolFailure("Unknown status \"{$given['status']}\". Available: ".$project->statuses->pluck('name')->implode(', ').'.');
        }

        if (array_key_exists('done', $given) && $given['done'] !== null) {
            $columns['completed_at'] = $given['done'] ? ($task->completed_at ?? now()) : null;
        }

        if (array_key_exists('assignee', $given)) {
            $columns['assignee_id'] = ($given['assignee'] ?? '') === '' ? null : $this->member($project, $given['assignee'])->id;
        }

        foreach (['due_date', 'start_date'] as $date) {
            if (array_key_exists($date, $given)) {
                $columns[$date] = ($given[$date] ?? '') === '' ? null : $given[$date];
            }
        }

        $start = array_key_exists('start_date', $columns) ? $columns['start_date'] : $task?->start_date?->toDateString();
        $due = array_key_exists('due_date', $columns) ? $columns['due_date'] : $task?->due_date?->toDateString();

        throw_if($start !== null && $due !== null && $start > $due, ToolFailure::class, 'The start date must not be after the due date.');

        return $columns;
    }

    protected function member(Project $project, string $email): User
    {
        return $project->eligibleUsers()->where('email', $email)->first()
            ?? throw new ToolFailure("\"{$email}\" is not an active member of this project. Use an e-mail address from list-projects.");
    }

    /**
     * Tags, collaborators and field values, after the task itself was saved.
     *
     * @param  array<string, mixed>  $given
     * @param  ?int  $previousAssigneeId  Who had the task before this call: handing it over keeps them as a collaborator, also when the call names the collaborators
     */
    protected function relations(Task $task, array $given, ?int $previousAssigneeId = null): void
    {
        if (array_key_exists('tags', $given)) {
            $ids = collect($given['tags'] ?? [])->map(fn (string $name) => $task->project->tags->first(fn ($tag) => mb_strtolower($tag->name) === mb_strtolower($name))?->id
                ?? throw new ToolFailure("Unknown tag \"{$name}\". Available: ".$task->project->tags->pluck('name')->implode(', ').'.'))->unique()->all();

            $task->logSyncChanges(ActivityType::TagsAdded, ActivityType::TagsRemoved, $task->tags()->sync($ids), fn (array $ids) => Tag::whereKey($ids)->orderBy('name')->pluck('name')->all());
        }

        if (array_key_exists('collaborators', $given)) {
            $ids = collect($given['collaborators'] ?? [])->map(fn (string $email) => $this->member($task->project, $email)->id)
                ->when($task->wasRecentlyCreated && $task->followedByCreator(), fn ($people) => $people->push($task->creator_id))
                ->when($task->previousAssigneeToKeep($previousAssigneeId, $task->assignee_id === null ? null : (int) $task->assignee_id), fn ($people, $previous) => $people->push($previous->id))
                ->reject(fn (int $id) => $id === $task->assignee_id)->unique()->all();

            $task->logSyncChanges(ActivityType::CollaboratorsAdded, ActivityType::CollaboratorsRemoved, $task->collaborators()->sync($ids), fn (array $ids) => User::whereKey($ids)->orderBy('name')->pluck('name')->all());
        }

        if (array_key_exists('fields', $given)) {
            $this->fieldValues($task, $given['fields'] ?? []);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function fieldValues(Task $task, array $values): void
    {
        $fields = $task->project->customFields()->with('options')->get();

        foreach ($values as $name => $value) {
            /** @var CustomField|null $field */
            $field = $fields->first(fn (CustomField $field) => mb_strtolower($field->name) === mb_strtolower((string) $name))
                ?? throw new ToolFailure("Unknown field \"{$name}\". Available: ".$fields->pluck('name')->implode(', ').'.');

            if (! is_scalar($value) && $value !== null) {
                throw new ToolFailure("\"{$field->name}\" takes a single value, not a list or an object.");
            }

            $value = trim((string) ($value ?? ''));

            $task->setFieldValue($field, $value === '' ? null : ($field->parse($value) ?? throw new ToolFailure(match ($field->type) {
                CustomFieldType::Select => "Unknown option \"{$value}\" for \"{$field->name}\". Available: ".$field->options->pluck('name')->implode(', ').'.',
                CustomFieldType::Number => "\"{$field->name}\" needs a number.",
                CustomFieldType::Date => "\"{$field->name}\" needs a date as YYYY-MM-DD.",
                CustomFieldType::Text => "\"{$field->name}\" is limited to 500 characters.",
            })));
        }
    }
}
