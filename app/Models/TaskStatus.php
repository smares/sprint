<?php

namespace App\Models;

use App\Casts\ColorCast;
use App\Concerns\HasPosition;
use Database\Factories\TaskStatusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['project_id', 'name', 'color', 'position'])]
class TaskStatus extends Model
{
    /** The longest name (in characters). */
    public const int MAX_NAME_LENGTH = 50;

    /** @use HasFactory<TaskStatusFactory> */
    use HasFactory;

    use HasPosition;

    protected function casts(): array
    {
        return ['color' => ColorCast::class];
    }

    /**
     * The statuses every new project starts with.
     *
     * @return list<array{name: string, color: string, position: int}>
     */
    public static function defaults(): array
    {
        return [
            ['name' => __('Open'), 'color' => '#71717a', 'position' => 0],
            ['name' => __('In progress'), 'color' => '#3b82f6', 'position' => 1],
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
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'status_id');
    }

    /**
     * @return Builder<static>
     */
    protected function positionSiblings(): Builder
    {
        // query(), not a static call: it keeps the builder typed to this very class (Builder<static>)
        return static::query()->where('project_id', $this->project_id);
    }
}
