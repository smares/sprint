<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolFailure;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Shared rules of all tools: they act as the token's owner and respect the same permissions as the app.
 */
abstract class SprintTool extends Tool
{
    public function handle(Request $request): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return Response::error('Not authenticated.');
        }

        try {
            return $this->perform($request, $user);
        } catch (ToolFailure $failure) {
            return Response::error($failure->getMessage());
        }
    }

    abstract protected function perform(Request $request, User $user): Response;

    /**
     * Whether whoever calls may write: a token needs the "write" ability (a session in the app, as in the tests, may).
     */
    protected function mayWrite(?Authenticatable $user): bool
    {
        return ! $user instanceof User || $user->currentAccessToken() === null || $user->tokenCan('write');
    }

    protected function visibleProject(User $user, int $projectId): Project
    {
        return Project::visibleTo($user)->find($projectId)
            ?? throw new ToolFailure("Project {$projectId} not found.");
    }

    /**
     * A task of a visible project; headings are no tasks.
     */
    protected function visibleTask(User $user, int $taskId): Task
    {
        return Task::withoutSections()
            ->whereHas('project', fn (Builder $projects) => $projects->visibleTo($user))
            ->find($taskId) ?? throw new ToolFailure("Task {$taskId} not found.");
    }

    /**
     * Tokens may be read-only, and archived projects or viewers cannot be changed.
     */
    protected function requireEdit(User $user, Project $project): void
    {
        throw_unless($this->mayWrite($user), ToolFailure::class, 'This token is read-only.');

        if (! Gate::forUser($user)->allows('edit', $project)) {
            throw new ToolFailure($project->archived_at !== null
                ? 'This project is archived and cannot be changed.'
                : 'You may not change tasks in this project.');
        }
    }
}
