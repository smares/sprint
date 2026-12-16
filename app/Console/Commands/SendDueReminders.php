<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskDueTomorrow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

#[Signature("reminders:send {--force : Send again even if today's reminders have already gone out}")]
#[Description('Puts an inbox entry for every open task due tomorrow in the inbox of its assignee and collaborators')]
class SendDueReminders extends Command
{
    public function handle(): int
    {
        $tomorrow = now()->addDay()->startOfDay();

        // One run per day, even if the command is started again by hand or by a second scheduler. The day counts as done
        // only once every reminder went out: a run that broke off can be started again and sends what was missing.
        $done = 'sprint:reminders-sent:'.now()->toDateString();

        if (Cache::has($done) && ! $this->option('force')) {
            $this->components->info('Reminders for today have already been sent.');

            return self::SUCCESS;
        }

        // Two runs at once would send everything twice
        $lock = Cache::lock('sprint:reminders-sending', 3600);

        if (! $lock->get()) {
            $this->components->info('Reminders are being sent by another run.');

            return self::SUCCESS;
        }

        try {
            $sent = $this->send($tomorrow);
            Cache::put($done, true, now()->addDays(2));
        } finally {
            $lock->release();
        }

        $this->components->info("{$sent} reminder(s) for tasks due on {$tomorrow->toDateString()}.");

        return self::SUCCESS;
    }

    private function send(Carbon $tomorrow): int
    {
        $sent = 0;

        Task::withoutSections()
            ->open()
            // A range instead of whereDate(), which wraps the column in a function and cannot use its index
            ->where('due_date', '>=', $tomorrow->toDateString())
            ->where('due_date', '<', $tomorrow->copy()->addDay()->toDateString())
            ->whereIn('project_id', Project::whereNull('archived_at')->select('id'))
            ->with(['project', 'assignee', 'collaborators', 'notificationMutes'])
            ->chunkById(200, function ($tasks) use (&$sent): void {
                foreach ($tasks as $task) {
                    foreach ($task->usersToNotify()->filter(fn (User $user) => $user->reminders_enabled) as $user) {
                        $user->notify(new TaskDueTomorrow($task));
                        $sent++;
                    }
                }
            });

        return $sent;
    }
}
