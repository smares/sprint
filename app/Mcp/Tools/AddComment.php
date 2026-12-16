<?php

namespace App\Mcp\Tools;

use App\Models\Comment;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add-comment')]
#[Description("Adds a comment to a task as the token owner. Mention people with @[Name](user:ID); mentioned people and the task's followers are notified.")]
#[IsDestructive(false)]
class AddComment extends SprintTool
{
    /**
     * Not offered to a read-only token at all, rather than refused when called.
     */
    public function shouldRegister(Request $request): bool
    {
        return $this->mayWrite($request->user());
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->description('Id of the task.')->required(),
            'body' => $schema->string()->description('Markdown text, up to '.Comment::MAX_BODY_LENGTH.' characters.')->required(),
        ];
    }

    protected function perform(Request $request, User $user): Response
    {
        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'body' => ['required', 'string', 'max:'.Comment::MAX_BODY_LENGTH],
        ]);

        $task = $this->visibleTask($user, $validated['task_id']);
        $this->requireEdit($user, $task->project);

        $comment = $task->comments()->create(['user_id' => $user->id, 'body' => $validated['body']]);

        return Response::json(['id' => $comment->id, 'task_id' => $task->id, 'created_at' => $comment->created_at->toIso8601String()]);
    }
}
