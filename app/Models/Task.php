<?php

namespace App\Models;

use App\Concerns\HasPosition;
use App\Concerns\HasReactions;
use App\Enums\ActivityType;
use App\Enums\CustomFieldType;
use App\Enums\RepeatMode;
use App\Enums\RepeatUnit;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskCompletionChanged;
use App\Notifications\TasksAssigned;
use App\Notifications\TasksCompletionChanged;
use App\Notifications\TasksStatusChanged;
use App\Notifications\TaskStatusChanged;
use App\Notifications\UserMentioned;
use App\Services\AutomationService;
use App\Services\CelebrationService;
use App\Services\MarkdownService;
use App\Services\RealtimeService;
use App\Services\TaskSearchService;
use Carbon\CarbonInterface;
use Closure;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

#[Fillable(['project_id', 'parent_id', 'is_section', 'assignee_id', 'creator_id', 'title', 'description', 'status_id', 'position', 'start_date', 'due_date', 'completed_at', 'repeat_unit', 'repeat_interval', 'repeat_mode', 'repeat_until', 'repeat_day'])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    use HasPosition;
    use HasReactions;

    /** How far a task can be moved or stretched in one go (calendar and timeline), about ten years. */
    public const int MAX_SHIFT_DAYS = 3650;

    /**
     * The longest description, counted in characters as Laravel counts them (Unicode code points, so an emoji made of
     * several parts, like a family or a flag, counts for each part). The column is MEDIUMTEXT on MySQL (16 MB, see the
     * migration use_medium_text_for_long_texts), so 65,000 characters of up to four bytes fit; SQLite and PostgreSQL have no
     * limit in bytes. Long texts from other tools, e.g. an import from Asana, fit in.
     */
    public const int MAX_DESCRIPTION_LENGTH = 65000;

    /** "Due this week": today and the six days after it (projects page, list filter). */
    public const int DUE_SOON_DAYS = 7;

    /** How many intervals an overdue repeating task may skip to reach today; a guard against endless loops. */
    private const int MAX_CATCH_UP_STEPS = 1000;

    /**
     * While tasks are changed in bulk: status changes and tasks finished or opened again per recipient, to be sent as one
     * message each.
     *
     * @var array<int, array{user: User, changes?: list<array{task: Task, from: string, to: string}>, completions?: list<array{task: Task, completed: bool}>}>|null
     */
    private static ?array $bundledStatusChanges = null;

    /**
     * While tasks are changed in bulk: the tasks handed to each person, to be announced in one message.
     *
     * @var array<int, array{user: User, tasks: list<Task>}>|null
     */
    private static ?array $bundledAssignments = null;

    /** The assignee who was just told that the task is theirs; a mention or a status change in the same save adds nothing. */
    private ?int $announcedAssigneeId = null;

    /** Above zero while tasks are created or copied without telling their assignees (imports, copies). */
    private static int $silencedAssignments = 0;

    /**
     * Change many tasks without one mail per task: everybody who would have got several messages about
     * status changes gets a single one that lists them; a single change is sent as usual.
     */
    public static function bundlingStatusNotifications(Closure $changes): void
    {
        self::$bundledStatusChanges = [];
        self::$bundledAssignments = [];

        try {
            app(RealtimeService::class)->bundling($changes);

            /** @var array<int, array{user: User, changes?: list<array{task: self, from: string, to: string}>, completions?: list<array{task: self, completed: bool}>}> $bundled */
            $bundled = self::$bundledStatusChanges;
            $assigned = self::$bundledAssignments;
        } finally {
            self::$bundledStatusChanges = null;
            self::$bundledAssignments = null;
        }

        $actorName = auth()->user()?->name;

        foreach ($assigned as $entry) {
            Notification::send($entry['user'], count($entry['tasks']) === 1
                ? new TaskAssigned($entry['tasks'][0], $actorName)
                : new TasksAssigned(array_map(fn (self $task) => ['id' => $task->id, 'title' => $task->title, 'project' => $task->project->name], $entry['tasks']), $actorName));
        }

        foreach ($bundled as $entry) {
            $changes = $entry['changes'] ?? [];

            if (count($changes) === 1) {
                ['task' => $task, 'from' => $from, 'to' => $to] = $changes[0];

                Notification::send($entry['user'], new TaskStatusChanged($task, $from, $to, $actorName));
            } elseif ($changes !== []) {
                Notification::send($entry['user'], new TasksStatusChanged(
                    array_map(fn (array $change) => ['id' => $change['task']->id, 'title' => $change['task']->title, 'project' => $change['task']->project->name, 'from' => $change['from'], 'to' => $change['to']], $changes),
                    $actorName,
                ));
            }

            // Those finished and those opened again are two messages, each one for all its tasks
            foreach ([true, false] as $completed) {
                $tasks = array_column(array_filter($entry['completions'] ?? [], fn (array $completion) => $completion['completed'] === $completed), 'task');

                if (count($tasks) === 1) {
                    Notification::send($entry['user'], new TaskCompletionChanged($tasks[0], $completed, $actorName));
                } elseif ($tasks !== []) {
                    Notification::send($entry['user'], new TasksCompletionChanged(
                        array_map(fn (self $task) => ['id' => $task->id, 'title' => $task->title, 'project' => $task->project->name], $tasks),
                        $completed,
                        $actorName,
                    ));
                }
            }
        }
    }

    /**
     * Run something that creates or hands out tasks without telling the people they are assigned to, and without making the
     * creator a collaborator of each new task (addCreatorAsCollaborator): imports and copies, where nobody asked for a message
     * per task.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function withoutAssignmentNotices(Closure $work): mixed
    {
        self::$silencedAssignments++;

        try {
            return $work();
        } finally {
            self::$silencedAssignments--;
        }
    }

    protected static function booted(): void
    {
        static::created(fn (self $task) => $task->announceAssignee());
        static::created(fn (self $task) => $task->addCreatorAsCollaborator());

        static::creating(function (self $task) {
            $task->status_id ??= $task->project->defaultStatus()->id;
        });

        static::saving(function (self $task) {
            if ($task->exists && $task->isDirty('due_date') && $task->due_date === null) {
                $task->repeat_unit = null;
                $task->repeat_until = null;
            }

            $task->keepRepeatDayInSync();
        });

        static::created(function (self $task) {
            if (! $task->is_section) {
                $task->logActivity(ActivityType::Created);
            }
        });

        static::saved(function (self $task) {
            if ($task->wasRecentlyCreated || $task->wasChanged(['title', 'description'])) {
                app(TaskSearchService::class)->index($task);
            }
        });

        static::saved(fn (self $task) => app(RealtimeService::class)->taskChanged($task->project_id, $task->id, 'task'));

        static::deleted(fn (self $task) => app(RealtimeService::class)->taskChanged($task->project_id, $task->id, 'task'));

        static::deleting(function (self $task): void {
            $ids = [$task->getKey(), ...$task->descendantIds()];
            app(TaskSearchService::class)->forgetMany($ids);
            $task->deleteAttachmentFiles($ids);
            Reaction::deleteForTasks($ids);
        });

        static::updated(function (self $task) {
            if ($task->is_section) {
                return;
            }

            $task->announcedAssigneeId = null;

            $actor = auth()->user();
            $automation = app(AutomationService::class)->running();
            $actorName = $automation?->label() ?? $actor?->name;

            // Looked up once: the history, the celebration and the notifications all need the old status
            $old = null;

            if ($task->wasChanged('status_id')) {
                $task->setRelation('status', $task->statusById($task->status_id));
                $old = $task->statusById($task->getOriginal('status_id'));
            }

            $task->logChanges($old);

            if ($task->wasJustCompleted()) {
                app(CelebrationService::class)->taskCompleted();
            }

            if ($task->wasChanged('assignee_id')) {
                $task->announceAssignee();
            }

            // A move to another status and finishing or reopening are two kinds of news, told on their own
            $statusChange = $task->wasChanged('status_id') ? ['from' => $old?->name ?? '–', 'to' => $task->status->name] : null;
            $completionChanged = $task->wasChanged('completed_at');

            if ($statusChange !== null || $completionChanged) {
                foreach ($task->usersToNotify($actor) as $recipient) {
                    // Told about the assignment already
                    if ($recipient->id === $task->announcedAssigneeId) {
                        continue;
                    }

                    $bundled = self::$bundledStatusChanges !== null && $automation === null;

                    if ($bundled) {
                        self::$bundledStatusChanges[$recipient->id]['user'] = $recipient;
                    }

                    if ($statusChange !== null) {
                        if ($bundled) {
                            self::$bundledStatusChanges[$recipient->id]['changes'][] = $statusChange + ['task' => $task];
                        } else {
                            Notification::send($recipient, new TaskStatusChanged($task, $statusChange['from'], $statusChange['to'], $actorName));
                        }
                    }

                    if ($completionChanged) {
                        if ($bundled) {
                            self::$bundledStatusChanges[$recipient->id]['completions'][] = ['task' => $task, 'completed' => $task->wasJustCompleted()];
                        } else {
                            Notification::send($recipient, new TaskCompletionChanged($task, $task->wasJustCompleted(), $actorName));
                        }
                    }
                }
            }

            if ($task->wasJustCompleted() && $task->repeat_unit !== null) {
                $task->spawnNextOccurrence();
            }

            if ($task->wasChanged('description')) {
                $added = array_diff(
                    MarkdownService::mentionedUserIds($task->description),
                    MarkdownService::mentionedUserIds($task->getOriginal('description')),
                );

                $task->notifyMentionedInDescription($added, $actor);
            }

            app(AutomationService::class)->flush();
        });
    }

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'start_date' => 'date',
            'completed_at' => 'datetime',
            'repeat_unit' => RepeatUnit::class,
            'repeat_mode' => RepeatMode::class,
            'repeat_until' => 'date',
            'repeat_day' => 'integer',
            'is_section' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<TaskStatus, $this>
     */
    public function status(): BelongsTo
    {
        return $this->belongsTo(TaskStatus::class, 'status_id');
    }

    /**
     * Whether the task is finished. That is a flag of the task itself (the time it was completed), not a status: a finished
     * task stays in its status.
     */
    public function isDone(): bool
    {
        return $this->completed_at !== null;
    }

    /**
     * Whether the last save finished the task (it was open before).
     */
    public function wasJustCompleted(): bool
    {
        return $this->wasChanged('completed_at') && $this->completed_at !== null && $this->getOriginal('completed_at') === null;
    }

    /**
     * Finish the task, or open it again when it is finished. The status stays as it is.
     */
    public function toggleDone(): void
    {
        $this->update(['completed_at' => $this->isDone() ? null : now()]);
    }

    /**
     * Open the task again (nothing happens when it is open already).
     */
    public function reopen(): void
    {
        if ($this->isDone()) {
            $this->update(['completed_at' => null]);
        }
    }

    /**
     * Finish the task (nothing happens when it is finished already).
     */
    public function markDone(): void
    {
        if (! $this->isDone()) {
            $this->update(['completed_at' => now()]);
        }
    }

    /**
     * The wanted day of the month of a repeat rule follows the due date whenever the rule or the due date is set or
     * changed, so a date entered by hand (31 January) is the day the series keeps coming back to. It is gone with the
     * rule. A value assigned together with the change is kept: that is how the next task of a series inherits the day
     * of the series instead of the shortened day of its own due date (28 February).
     */
    private function keepRepeatDayInSync(): void
    {
        if ($this->repeat_unit === null || $this->due_date === null) {
            $this->repeat_day = null;

            return;
        }

        if ($this->repeat_day === null || (! $this->isDirty('repeat_day') && (! $this->exists || $this->isDirty(['due_date', 'repeat_unit', 'repeat_mode'])))) {
            $this->repeat_day = $this->due_date->day;
        }
    }

    public function isRecurring(): bool
    {
        return $this->repeat_unit !== null;
    }

    /**
     * The repeat rule in words, e.g. "every 2 weeks (after completion) until 2026-12-31".
     */
    public function recurrenceLabel(): ?string
    {
        if ($this->repeat_unit === null) {
            return null;
        }

        $interval = max(1, (int) $this->repeat_interval);

        $every = $interval === 1
            ? match ($this->repeat_unit) {
                RepeatUnit::Day => __('daily'),
                RepeatUnit::Week => __('weekly'),
                RepeatUnit::Month => __('monthly'),
                RepeatUnit::Year => __('yearly'),
            }
        : match ($this->repeat_unit) {
            RepeatUnit::Day => __('every :interval days', ['interval' => $interval]),
            RepeatUnit::Week => __('every :interval weeks', ['interval' => $interval]),
            RepeatUnit::Month => __('every :interval months', ['interval' => $interval]),
            RepeatUnit::Year => __('every :interval years', ['interval' => $interval]),
        };

        return $every
            .($this->repeat_mode === RepeatMode::Completion ? ' ('.__('after completion').')' : '')
            .($this->repeat_until ? ' '.__('until :date', ['date' => $this->repeat_until->isoFormat('L')]) : '');
    }

    /**
     * Create the next task of a repeating series once this one is finished. The rule moves on to the new
     * task, so finishing, reopening and finishing this one again does not create a second copy.
     */
    public function spawnNextOccurrence(): ?self
    {
        $unit = $this->repeat_unit;
        $due = $this->due_date;

        if ($unit === null || $due === null || $this->is_section) {
            return null;
        }

        $interval = max(1, (int) $this->repeat_interval);
        $day = $this->repeat_day;
        $today = today();
        $next = $this->repeat_mode === RepeatMode::Completion
            ? $unit->addTo($today, $interval)
            : $unit->addTo($due->copy()->startOfDay(), $interval, $day);

        for ($guard = 0; $this->repeat_mode === RepeatMode::Schedule && $next < $today && $guard < self::MAX_CATCH_UP_STEPS; $guard++) {
            $next = $unit->addTo($next, $interval, $day);
        }

        $this->updateQuietly(['repeat_unit' => null, 'repeat_day' => null]);

        if ($this->repeat_until !== null && $next->startOfDay() > $this->repeat_until->copy()->startOfDay()) {
            $this->logActivity(ActivityType::RecurrenceEnded);

            return null;
        }

        $offset = (int) $due->copy()->startOfDay()->diffInDays($next, false);

        $copy = $this->makeCopy([
            'due_date' => $next,
            'start_date' => $this->start_date?->copy()->addDays($offset),
            'repeat_unit' => $unit,
            'repeat_interval' => $this->repeat_interval,
            'repeat_mode' => $this->repeat_mode,
            'repeat_until' => $this->repeat_until,
            // After completion the due date follows the day of finishing, so the series has no day of its own to keep
            'repeat_day' => $this->repeat_mode === RepeatMode::Completion ? $next->day : $day,
        ], $offset);

        $this->logActivity(ActivityType::RecurrenceCreated, ['to' => $next->toDateString()]);

        return $copy;
    }

    /**
     * Copy this task with its subtasks, tags, collaborators and field values, open again and without the
     * recurrence rule. Comments, attachments and dependencies stay with the original.
     */
    public function duplicate(): self
    {
        // The copy is marked in the language of the person duplicating it; the title stays within 255 characters.
        $room = 255 - mb_strlen(__(':title (copy)', ['title' => '']));
        $copy = $this->makeCopy([
            'title' => __(':title (copy)', ['title' => Str::limit($this->title, $room, '')]),
        ]);

        $this->logActivity(ActivityType::Duplicated);

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $attributes  What differs from the original.
     * @param  int  $offset  Days by which the dates of the subtasks move.
     */
    private function makeCopy(array $attributes, int $offset = 0): self
    {
        return self::withoutAssignmentNotices(fn () => DB::transaction(function () use ($attributes, $offset) {
            $copy = self::create($attributes + [
                'project_id' => $this->project_id,
                'parent_id' => $this->parent_id,
                'assignee_id' => $this->assignee_id,
                'creator_id' => auth()->id() ?? $this->creator_id,
                'title' => $this->title,
                'description' => $this->description,
                'status_id' => $this->project->defaultStatus()->id,
                'position' => $this->position ?? 0,
                'due_date' => $this->due_date,
                'start_date' => $this->start_date,
            ]);

            $copy->tags()->sync($this->tags()->pluck('tags.id')->all());
            $copy->collaborators()->sync($this->collaborators()->pluck('users.id')->all());

            foreach ($this->fieldValues()->get() as $value) {
                $copy->fieldValues()->create($value->only(['custom_field_id', 'option_id', 'value']));
            }

            $this->copyChildrenTo($copy, $offset);

            return $copy;
        }));
    }

    /**
     * Copy the subtasks and headings below this task (open again, dates moved along) below the new task.
     */
    private function copyChildrenTo(self $copy, int $offset): void
    {
        foreach ($this->children()->get() as $child) {
            $new = self::create([
                'project_id' => $child->project_id,
                'parent_id' => $copy->id,
                'is_section' => $child->is_section,
                'assignee_id' => $child->assignee_id,
                'creator_id' => $copy->creator_id,
                'title' => $child->title,
                'description' => $child->description,
                'position' => $child->position ?? 0,
                'due_date' => $child->due_date?->copy()->addDays($offset),
                'start_date' => $child->start_date?->copy()->addDays($offset),
            ]);

            $child->copyChildrenTo($new, $offset);
        }
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function collaborators(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_collaborators');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * Remove the stored files of this task and all its subtasks once the deletion is committed; the rows go with the task itself.
     *
     * @param  list<int>  $taskIds  This task and all its subtasks.
     */
    private function deleteAttachmentFiles(array $taskIds): void
    {
        foreach (array_chunk($taskIds, 500) as $chunk) {
            Attachment::deleteFilesAfterCommit(Attachment::whereIn('task_id', $chunk)->pluck('path')->all());
        }
    }

    /**
     * Ids of all subtasks at every depth, one query per level.
     *
     * @return list<int>
     */
    public function descendantIds(): array
    {
        $ids = [];
        $frontier = [$this->getKey()];

        while ($frontier !== []) {
            $frontier = self::whereIn('parent_id', $frontier)->pluck('id')->all();
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }

    /**
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * Store an uploaded file on the default disk and attach it, recording who uploaded it.
     */
    public function attachUpload(UploadedFile $file): Attachment
    {
        $path = $file->store("attachments/{$this->project_id}/{$this->getKey()}");

        try {
            return $this->attachments()->create([
                'user_id' => auth()->id(),
                // What the browser says is the name: no folders or control characters, at most 255 characters (as over MCP)
                'name' => Attachment::cleanName($file->getClientOriginalName()),
                'path' => $path,
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);
        } catch (Throwable $exception) {
            // The file would be left without a row that knows it
            Storage::delete($path);

            throw $exception;
        }
    }

    /**
     * Store bytes or a stream that did not come from a browser upload (an agent through the MCP server) on the default disk and attach
     * them, see Attachment::put.
     *
     * @param  string|resource  $contents
     */
    public function attachContents(string $name, mixed $contents, ?User $by = null): Attachment
    {
        $stored = Attachment::put($this, $contents);

        try {
            return $this->attachments()->create([
                'user_id' => ($by ?? auth()->user())?->getKey(),
                'name' => $name,
                ...$stored,
            ]);
        } catch (Throwable $exception) {
            Storage::delete($stored['path']);

            throw $exception;
        }
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * Tasks that must be finished before this one.
     *
     * @return BelongsToMany<Task, $this, Pivot>
     */
    public function blockers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'task_dependencies', 'blocked_id', 'blocker_id');
    }

    /**
     * Tasks that are waiting for this one.
     *
     * @return BelongsToMany<Task, $this, Pivot>
     */
    public function blocking(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'task_dependencies', 'blocker_id', 'blocked_id');
    }

    /**
     * Put the given task at the position among this task's children and make it one of them.
     */
    public function placeChild(self $child, int $position): void
    {
        DB::transaction(function () use ($child, $position) {
            $child->update(['parent_id' => $this->getKey()]);
            $child->moveTo($position);
        });
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function notificationMutes(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_notification_mutes');
    }

    /**
     * A status of this task's project, taken from the loaded statuses where possible (bulk changes load them once).
     */
    private function statusById(mixed $id): ?TaskStatus
    {
        if ($id === null) {
            return null;
        }

        if ($this->relationLoaded('project') && $this->project->relationLoaded('statuses')) {
            return $this->project->statuses->firstWhere('id', (int) $id) ?? TaskStatus::find($id);
        }

        return TaskStatus::find($id);
    }

    /**
     * A person, taken from the loaded assignee or collaborators where possible.
     */
    private function userById(int $id): ?User
    {
        $loaded = collect([
            $this->relationLoaded('assignee') ? $this->assignee : null,
            ...($this->relationLoaded('collaborators') ? $this->collaborators : []),
        ])->filter()->firstWhere('id', $id);

        return $loaded ?? User::find($id);
    }

    public function reactionOwner(): ?User
    {
        return User::find($this->creator_id);
    }

    public function reactionTask(): self
    {
        return $this;
    }

    public function isMutedBy(User $user): bool
    {
        return $this->notificationMutes()->whereKey($user->getKey())->exists();
    }

    public function setMutedBy(User $user, bool $muted): void
    {
        if ($muted) {
            $this->notificationMutes()->syncWithoutDetaching([$user->getKey()]);
        } else {
            $this->notificationMutes()->detach($user->getKey());
        }
    }

    /**
     * Whether the person who created the task is to hear how it goes on (their setting "Join tasks I create"): not for sections,
     * not for a task they have taken themselves (as the assignee they hear anyway), not for somebody who may not see the project,
     * and not for imports and copies (see withoutAssignmentNotices), where nobody asked for a task each.
     */
    public function followedByCreator(): bool
    {
        if ($this->is_section || $this->creator_id === null || (int) $this->creator_id === (int) $this->assignee_id || self::$silencedAssignments > 0) {
            return false;
        }

        $actor = auth()->user();
        $creator = $actor?->getKey() === (int) $this->creator_id ? $actor : $this->userById((int) $this->creator_id);

        return $creator instanceof User && $creator->join_own_tasks && $creator->isActive() && $this->project->viewerIds(collect([$creator])) !== [];
    }

    /**
     * The creator becomes a collaborator of the new task, so that comments and status changes reach them like the others
     * (they can mute the task). Not logged in the history: nobody did it.
     */
    private function addCreatorAsCollaborator(): void
    {
        if ($this->followedByCreator()) {
            $this->collaborators()->attach($this->creator_id);
            $this->unsetRelation('collaborators');
        }
    }

    /**
     * People who want to hear about this task: the assignee and all collaborators, without
     * those who muted it and without the person who caused the event.
     *
     * @return Collection<int, User>
     */
    public function usersToNotify(?User $except = null): Collection
    {
        $muted = $this->relationLoaded('notificationMutes') ? $this->notificationMutes->pluck('id') : $this->notificationMutes()->pluck('users.id');
        $collaborators = $this->relationLoaded('collaborators') ? $this->collaborators : $this->collaborators()->get();
        $assignee = $this->assignee_id === null ? null : $this->userById($this->assignee_id);

        $candidates = collect([$assignee, ...$collaborators])
            ->filter()
            ->unique('id')
            ->reject(fn (User $user) => $muted->contains($user->id) || $user->id === $except?->id)
            ->filter(fn (User $user) => $user->isActive());
        $viewers = $this->project->viewerIds($candidates);

        return $candidates->filter(fn (User $user) => in_array($user->id, $viewers, true))->values();
    }

    /**
     * The assignee, if they are to hear that the task is theirs: active, able to see the project, not the person who did it and
     * not somebody who muted the task. Uses what the task has loaded (bulk changes load the people and mutes once for all tasks).
     *
     * @return Collection<int, User>
     */
    private function usersToTellAboutAssignment(?User $except): Collection
    {
        $assignee = $this->assignee_id === null ? null : $this->userById($this->assignee_id);

        if (! $assignee instanceof User || $assignee->id === $except?->id || ! $assignee->isActive()) {
            return new Collection;
        }

        $muted = $this->relationLoaded('notificationMutes') ? $this->notificationMutes->pluck('id') : $this->notificationMutes()->pluck('users.id');

        if ($muted->contains($assignee->id) || ! in_array($assignee->id, $this->project->viewerIds(collect([$assignee])), true)) {
            return new Collection;
        }

        return new Collection([$assignee]);
    }

    /**
     * Tells the assignee that the task is theirs now (when it was created for them or handed to them): not when they did
     * it themselves, not for a muted task, and one message for many tasks while changing in bulk (see bundlingStatusNotifications).
     */
    private function announceAssignee(): void
    {
        if ($this->is_section || $this->assignee_id === null || self::$silencedAssignments > 0) {
            return;
        }

        $actor = auth()->user();
        $automation = app(AutomationService::class)->running();
        $actorName = $automation?->label() ?? $actor?->name;

        // Without a person or a rule behind it (console, queue, tests) nobody handed the task over
        if ($actorName === null) {
            return;
        }

        foreach ($this->usersToTellAboutAssignment($automation === null ? $actor : null) as $recipient) {
            $this->announcedAssigneeId = $recipient->id;

            if (self::$bundledAssignments === null || $automation !== null) {
                Notification::send($recipient, new TaskAssigned($this, $actorName));
            } else {
                self::$bundledAssignments[$recipient->id]['user'] = $recipient;
                self::$bundledAssignments[$recipient->id]['tasks'][] = $this;
            }
        }
    }

    /**
     * Mentioned people who should get an email: not the person who wrote the mention and not
     * those who muted this task. Mentioned people do not need to be assignee or collaborator.
     *
     * @param  iterable<int>  $userIds
     * @return Collection<int, User>
     */
    public function usersToMention(iterable $userIds, ?User $except = null): Collection
    {
        $muted = $this->notificationMutes()->pluck('users.id');

        $candidates = User::whereKey(collect($userIds)->all())->active()->get()
            ->reject(fn (User $user) => $muted->contains($user->id) || $user->id === $except?->id);
        $viewers = $this->project->viewerIds($candidates);

        return $candidates->filter(fn (User $user) => in_array($user->id, $viewers, true))->values();
    }

    /**
     * Tells the given people (those who may be told, see usersToMention) that the description mentions them.
     *
     * @param  iterable<int>  $userIds
     */
    public function notifyMentionedInDescription(iterable $userIds, ?User $actor): void
    {
        // The assignee who was just told about the task does not get a second message for being mentioned in it (once)
        $announced = $this->announcedAssigneeId;
        $this->announcedAssigneeId = null;
        $userIds = collect($userIds)->reject(fn ($id) => (int) $id === $announced);

        if ($userIds->isEmpty()) {
            return;
        }

        Notification::send(
            $this->usersToMention($userIds, $actor),
            new UserMentioned($this, 'description', (string) $this->description, $actor?->name),
        );
    }

    /**
     * @return HasMany<CustomFieldValue, $this>
     */
    public function fieldValues(): HasMany
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    /**
     * @return HasMany<TaskActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(TaskActivity::class);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function logActivity(ActivityType $type, array $data = []): void
    {
        $automation = app(AutomationService::class)->running();

        if ($automation !== null) {
            $data += ['automation' => $automation->name, 'by' => auth()->user()?->name];
        }

        $this->activities()->create([
            'user_id' => $automation === null ? auth()->id() : null,
            'automation_id' => $automation?->id,
            'type' => $type,
            'data' => $data === [] ? null : $data,
        ]);

        app(AutomationService::class)->record($this, $type, $data);
    }

    /**
     * Hand the task to a person, or to nobody. Whoever becomes the assignee stops being a collaborator (the history shows the
     * change of the assignee, which says it), and the person who had the task becomes one (see keepPreviousAssigneeAsCollaborator).
     * Both happen before the change is saved, so that what a rule or a notification does about it reaches the right people.
     *
     * @param  array<string, mixed>  $attributes  Further columns saved together with the assignee.
     */
    public function assignTo(?User $user, array $attributes = []): void
    {
        DB::transaction(function () use ($user, $attributes): void {
            $this->keepPreviousAssigneeAsCollaborator($this->assignee_id === null ? null : (int) $this->assignee_id, $user?->getKey());

            if ($user instanceof User) {
                $this->collaborators()->detach($user->getKey());
                $this->unsetRelation('collaborators');
            }

            $this->update(['assignee_id' => $user?->getKey()] + $attributes);
        });
    }

    /**
     * Whoever hands a task to somebody else stays informed: the person who had it becomes a collaborator (silently, as the
     * assignment itself is in the history).
     */
    public function keepPreviousAssigneeAsCollaborator(?int $previousAssigneeId, ?int $newAssigneeId): void
    {
        $previous = $this->previousAssigneeToKeep($previousAssigneeId, $newAssigneeId);

        if ($previous instanceof User) {
            $this->collaborators()->syncWithoutDetaching([$previous->getKey()]);
            $this->unsetRelation('collaborators');
        }
    }

    /**
     * The person who had the task, if they are to stay informed now that it goes to somebody else: not when it is only
     * unassigned, not for sections, imports and copies (see withoutAssignmentNotices), and not for somebody who is deactivated or
     * may no longer see the project.
     */
    public function previousAssigneeToKeep(?int $previousAssigneeId, ?int $newAssigneeId): ?User
    {
        if ($previousAssigneeId === null || $newAssigneeId === null || $previousAssigneeId === $newAssigneeId || $this->is_section || self::$silencedAssignments > 0) {
            return null;
        }

        $previous = $this->userById($previousAssigneeId);

        return $previous instanceof User && $previous->isActive() && $this->project->viewerIds(collect([$previous])) !== [] ? $previous : null;
    }

    /**
     * Save columns; when they hand the task to somebody, the assignee stops being a collaborator (see assignTo).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateAssigning(array $attributes): void
    {
        if (! array_key_exists('assignee_id', $attributes)) {
            $this->update($attributes);

            return;
        }

        $assigneeId = $attributes['assignee_id'];
        unset($attributes['assignee_id']);

        $this->assignTo($assigneeId === null ? null : User::find($assigneeId), $attributes);
    }

    /**
     * Record what a sync of tags, collaborators or dependencies added and removed, with the names.
     *
     * @param  array{attached?: array<int, int|string>, detached?: array<int, int|string>}  $changes
     * @param  Closure(list<int>): list<string>  $names  The names for the given ids, sorted.
     */
    public function logSyncChanges(ActivityType $added, ActivityType $removed, array $changes, Closure $names): void
    {
        foreach ([[$added, 'attached'], [$removed, 'detached']] as [$type, $key]) {
            if (($changes[$key] ?? []) !== []) {
                $ids = collect($changes[$key])->map(fn ($id) => (int) $id)->values()->all();

                // Somebody who joined without an entry (the creator, or whoever handed the task over) and now has the task is not
                // "removed": the change of the assignee says it, and nobody read of the joining
                if ($type === ActivityType::CollaboratorsRemoved && $this->assignee_id !== null) {
                    $ids = collect($ids)->diff([(int) $this->assignee_id])->values()->all();
                }

                if ($ids === []) {
                    continue;
                }

                $this->logActivity($type, ['names' => $names($ids), 'ids' => $ids]);
            }
        }

        app(AutomationService::class)->flush();
    }

    /**
     * Store, change or (with null) remove the value of a custom field and record the change. The entry also keeps the
     * field and the stored value, which is what an automation on that field looks for.
     *
     * @param  array{option_id: ?int, value: ?string}|null  $attributes
     */
    public function setFieldValue(CustomField $field, ?array $attributes): void
    {
        $current = $this->fieldValues()->where('custom_field_id', $field->id)->first();
        $old = $current?->stored();
        $new = $attributes === null ? null : ($attributes['option_id'] ?? $attributes['value']);

        if ((string) $old === (string) $new) {
            return;
        }

        if ($attributes === null) {
            $current?->delete();
        } else {
            $this->fieldValues()->updateOrCreate(['custom_field_id' => $field->id], $attributes);
        }

        $this->logActivity(ActivityType::FieldChanged, [
            'name' => $field->name,
            'from' => $field->text($old) ?? '–',
            'to' => $field->text($new) ?? '–',
            'is_date' => $field->type === CustomFieldType::Date,
            'field_id' => $field->id,
            'value' => $new === null ? null : (string) $new,
        ]);

        app(AutomationService::class)->flush();
    }

    /**
     * Done and total counts of all descendants for those of the given tasks that have subtasks.
     * Reads only their subtrees, one query per level (subtasks are in the parent's project, whatever project the tasks are in).
     *
     * @param  list<int>  $taskIds
     * @return array<int, array{done: int, total: int}>
     */
    public static function subtaskProgress(array $taskIds): array
    {
        $childrenByParent = collect();
        $frontier = $taskIds;

        while ($frontier !== []) {
            $level = collect();

            foreach (array_chunk($frontier, 500) as $parentIds) {
                $level = $level->concat(self::whereIn('parent_id', $parentIds)
                    ->withoutSections()
                    ->get(['id', 'parent_id', 'completed_at']));
            }

            $childrenByParent = $childrenByParent->union($level->groupBy('parent_id'));
            $frontier = $level->pluck('id')->all();
        }

        $progress = [];

        $count = function (int $id) use (&$count, $childrenByParent): array {
            $done = 0;
            $total = 0;

            foreach ($childrenByParent->get($id, []) as $child) {
                [$childDone, $childTotal] = $count($child->id);
                $total += 1 + $childTotal;
                $done += ($child->isDone() ? 1 : 0) + $childDone;
            }

            return [$done, $total];
        };

        foreach ($taskIds as $id) {
            [$done, $total] = $count($id);

            if ($total > 0) {
                $progress[$id] = ['done' => $done, 'total' => $total];
            }
        }

        return $progress;
    }

    /**
     * Record what the last save changed on the task itself.
     */
    private function logChanges(?TaskStatus $oldStatus): void
    {
        $date = fn (mixed $value) => $value === null ? '–' : Carbon::parse($value)->toDateString();
        $userName = fn (mixed $id) => $id === null ? '–' : ($this->userById((int) $id)?->name ?? '–');

        if ($this->wasChanged('status_id')) {
            $this->logActivity(ActivityType::StatusChanged, [
                'from' => $oldStatus?->name ?? '–',
                'to' => $this->loadMissing('status')->status->name,
            ]);
        }

        if ($this->wasChanged('completed_at')) {
            $this->logActivity($this->wasJustCompleted() ? ActivityType::Completed : ActivityType::Reopened);
        }

        if ($this->wasChanged('assignee_id')) {
            $this->logActivity(ActivityType::AssigneeChanged, [
                'from' => $userName($this->getOriginal('assignee_id')),
                'to' => $userName($this->assignee_id),
            ]);
        }

        if ($this->wasChanged('due_date')) {
            $this->logActivity(ActivityType::DueDateChanged, [
                'from' => $date($this->getOriginal('due_date')),
                'to' => $date($this->due_date),
            ]);
        }

        if ($this->wasChanged('start_date')) {
            $this->logActivity(ActivityType::StartDateChanged, [
                'from' => $date($this->getOriginal('start_date')),
                'to' => $date($this->start_date),
            ]);
        }

        if ($this->wasChanged(['repeat_unit', 'repeat_interval', 'repeat_mode', 'repeat_until'])) {
            $this->logActivity(ActivityType::RecurrenceChanged, ['to' => $this->recurrenceLabel() ?? '–']);
        }

        if ($this->wasChanged('title')) {
            $this->logActivity(ActivityType::TitleChanged, ['from' => $this->getOriginal('title'), 'to' => $this->title]);
        }

        if ($this->wasChanged('description')) {
            $this->logActivity(ActivityType::DescriptionChanged);
        }

        if ($this->wasChanged('parent_id')) {
            $this->logActivity(ActivityType::ParentChanged, [
                'from' => self::find($this->getOriginal('parent_id'))?->title,
                'to' => $this->parent?->title,
            ]);
        }
    }

    public function isBlocked(): bool
    {
        if ($this->relationLoaded('blockers')) {
            return $this->blockers->contains(fn (self $blocker) => ! $blocker->isDone());
        }

        return $this->blockers()->open()->exists();
    }

    /**
     * Whether following the "blocking" edges leads back to this task.
     */
    public function hasDependencyCycle(): bool
    {
        $visited = [];
        $frontier = $this->blocking()->pluck('tasks.id')->all();

        while ($frontier !== []) {
            if (in_array($this->getKey(), $frontier, true)) {
                return true;
            }

            $visited = [...$visited, ...$frontier];

            $frontier = DB::table('task_dependencies')
                ->whereIn('blocker_id', $frontier)
                ->pluck('blocked_id')
                ->unique()
                ->diff($visited)
                ->values()
                ->all();
        }

        return false;
    }

    /**
     * Move the whole task in time: start and due date shift by the same number of days.
     */
    public function shiftDates(int $days): void
    {
        $this->update([
            'start_date' => $this->start_date?->copy()->addDays($days),
            'due_date' => $this->due_date?->copy()->addDays($days),
        ]);
    }

    /**
     * Stretch or shrink the task by dragging one edge; the edges never cross.
     *
     * @param  'start'|'end'  $edge
     */
    public function resizeSpan(string $edge, int $days): void
    {
        $start = $this->spanStart()?->copy();
        $end = $this->spanEnd()?->copy();

        if ($start === null || $end === null) {
            return;
        }

        if ($edge === 'start') {
            $start = $start->addDays($days);
            $start = $start->gt($end) ? $end->copy() : $start;
        } else {
            $end = $end->addDays($days);
            $end = $end->lt($start) ? $start->copy() : $end;
        }

        $this->update(['start_date' => $start, 'due_date' => $end]);
    }

    /**
     * First day of the task's time span; tasks with only a due date last a single day.
     */
    public function spanStart(): ?CarbonInterface
    {
        return $this->start_date ?? $this->due_date;
    }

    /**
     * Last day of the task's time span.
     */
    public function spanEnd(): ?CarbonInterface
    {
        return $this->due_date ?? $this->start_date;
    }

    /**
     * Tasks whose time span touches the given days.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeOverlapping(Builder $query, Carbon $from, Carbon $to): void
    {
        $query->whereRaw('coalesce(tasks.start_date, tasks.due_date) <= ?', [$to->copy()->endOfDay()->toDateTimeString()])
            ->whereRaw('coalesce(tasks.due_date, tasks.start_date) >= ?', [$from->copy()->startOfDay()->toDateTimeString()]);
    }

    /**
     * Tasks in projects the person may open. The projects are found once by a plain subquery
     * instead of a check per task.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->is_admin) {
            $query->whereIn('tasks.project_id', Project::visibleTo($user)->select('projects.id'));
        }
    }

    /**
     * Tasks that are not subtasks.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeTopLevel(Builder $query): void
    {
        $query->whereNull('tasks.parent_id');
    }

    /**
     * Tasks without the section headings that structure a list.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeWithoutSections(Builder $query): void
    {
        $query->where('tasks.is_section', false);
    }

    /**
     * Tasks that are not finished.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeOpen(Builder $query): void
    {
        $query->whereNull('tasks.completed_at');
    }

    /**
     * Tasks that are finished.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeDone(Builder $query): void
    {
        $query->whereNotNull('tasks.completed_at');
    }

    /**
     * Open tasks whose due date has passed (before today; today is the app's day unless the day of a person is given).
     *
     * @param  Builder<static>  $query
     */
    protected function scopeOverdue(Builder $query, ?CarbonInterface $today = null): void
    {
        $query->open()->where('tasks.due_date', '<', ($today ?? today())->toDateString());
    }

    /**
     * Open tasks due from today on within the next DUE_SOON_DAYS days ("due this week"; see scopeOverdue for today).
     *
     * @param  Builder<static>  $query
     */
    protected function scopeDueSoon(Builder $query, ?CarbonInterface $today = null): void
    {
        $today ??= today();

        $query->open()
            ->where('tasks.due_date', '>=', $today->toDateString())
            ->where('tasks.due_date', '<', $today->copy()->addDays(self::DUE_SOON_DAYS)->toDateString());
    }

    /**
     * Tasks the person is assigned to (not those they only collaborate on).
     *
     * @param  Builder<static>  $query
     */
    protected function scopeAssignedTo(Builder $query, User $user): void
    {
        $query->where('tasks.assignee_id', $user->getKey());
    }

    /**
     * Tasks the person is assigned to or collaborates on.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeAssignedToOrCollaboratingOn(Builder $query, User $user): void
    {
        $query->where(fn (Builder $tasks) => $tasks
            ->where('tasks.assignee_id', $user->getKey())
            ->orWhereIn('tasks.id', DB::table('task_collaborators')->where('user_id', $user->getKey())->select('task_id'))
        );
    }

    /**
     * Open and due before today. Pass the day of the person looking ($user->today()) where they live in another time
     * zone than the application; without it, today is the application's.
     */
    public function isOverdue(?CarbonInterface $today = null): bool
    {
        return $this->due_date !== null
            && ! $this->isDone()
            && $this->due_date->toDateString() < ($today ?? today())->toDateString();
    }

    /**
     * Subtasks share one order per parent, top-level tasks one per project.
     *
     * @return Builder<static>
     */
    protected function positionSiblings(): Builder
    {
        // query(), not a static call: it keeps the builder typed to this very class (Builder<static>)
        return static::query()->where('project_id', $this->project_id)->where('parent_id', $this->parent_id);
    }
}
