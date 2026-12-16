<?php

use App\Models\Task;
use App\Services\RealtimeService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    /**
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        return app(RealtimeService::class)->enabled()
            ? ['echo-private:user.'.auth()->id().',.InboxUpdated' => '$refresh']
            : [];
    }

    /**
     * Opening a task elsewhere (the flyout, a link) marks what the inbox reported about it as read: this list follows.
     */
    #[On('inbox-changed')]
    public function entriesChanged(): void
    {
        unset($this->notifications, $this->hasUnread, $this->tasks);
    }

    #[Computed]
    public function hasUnread(): bool
    {
        return auth()->user()->unreadNotifications()->exists();
    }

    #[Computed]
    public function notifications(): LengthAwarePaginator
    {
        // Newest first (the relation's order), and the id after it: entries of the same second keep one order across pages
        return auth()->user()->notifications()->orderByDesc('id')->paginate(30);
    }

    /**
     * Tasks the person may still open, keyed by id.
     */
    #[Computed]
    public function tasks(): Collection
    {
        $ids = $this->notifications->getCollection()->pluck('data.task_id')->filter()->unique();

        return Task::whereIn('id', $ids)
            ->whereHas('project', fn ($projects) => $projects->visibleTo(auth()->user()))
            ->with('project')
            ->get()
            ->keyBy('id');
    }

    private function ownNotification(string $id): DatabaseNotification
    {
        return auth()->user()->notifications()->findOrFail($id);
    }

    public function open(string $id): void
    {
        $notification = $this->ownNotification($id);
        $notification->markAsRead();
        $this->dispatch('inbox-changed');

        $task = $this->tasks->get($notification->data['task_id'] ?? null);

        if ($task === null) {
            unset($this->notifications, $this->hasUnread);

            return;
        }

        $this->redirectRoute('tasks.show', $task, navigate: true);
    }

    public function toggleRead(string $id): void
    {
        $notification = $this->ownNotification($id);
        $notification->read_at === null ? $notification->markAsRead() : $notification->markAsUnread();

        unset($this->notifications, $this->hasUnread);
        $this->dispatch('inbox-changed');
    }

    public function markAllRead(): void
    {
        auth()->user()->unreadNotifications()->update(['read_at' => now()]);

        unset($this->notifications, $this->hasUnread);
        $this->dispatch('inbox-changed');
    }

    public function remove(string $id): void
    {
        $this->ownNotification($id)->delete();

        unset($this->notifications, $this->hasUnread);
        $this->dispatch('inbox-changed');
    }

    public function rendering(View $view): void
    {
        $view->title(__('Inbox'));
    }
};
?>

<div class="max-w-4xl">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <flux:heading level="1" size="xl">{{ __('Inbox') }}</flux:heading>
        @if ($this->hasUnread)
            <flux:button size="sm" icon="check" wire:click="markAllRead">{{ __('Mark all as read') }}</flux:button>
        @endif
    </div>

    @if ($this->notifications->isEmpty())
        <x-empty-state emoji="📭" :heading="__('Nothing new')" :text="__('Comments, status changes and mentions on tasks you are responsible for or involved in appear here.')" />
    @else
        <ul class="surface divide-y divide-zinc-200 px-4 dark:divide-zinc-700">
            @foreach ($this->notifications as $notification)
                @php($task = $this->tasks->get($notification->data['task_id'] ?? null))
                <li wire:key="notification-{{ $notification->id }}" class="flex items-start gap-3 py-3">
                    <span class="mt-2 size-2 shrink-0 rounded-full {{ $notification->read_at === null ? 'bg-accent' : 'bg-transparent' }}" aria-label="{{ $notification->read_at === null ? __('unread') : __('read') }}"></span>
                    <div class="min-w-0 flex-1">
                        @if ($task)
                            <button type="button" wire:click="open('{{ $notification->id }}')" class="line-clamp-2 w-full text-start font-medium hover:underline">{{ $task->title }}</button>
                            <flux:text size="sm" class="flex flex-wrap items-center gap-x-1.5">
                                {{-- The dots belong to the part they lead in, so a wrapped line never ends in one --}}
                                <span>{{ \App\Services\InboxTextService::sentence($notification) }}</span>
                                <span class="inline-flex items-center gap-1"><span aria-hidden="true">·</span><x-project-icon :project="$task->project" size="sm" />{{ $task->project->name }}</span>
                                <span class="whitespace-nowrap"><span aria-hidden="true">·</span> {{ $notification->created_at->diffForHumans() }}</span>
                            </flux:text>
                        @else
                            <flux:text class="italic">{{ __('Task no longer available') }}</flux:text>
                            <flux:text size="sm">{{ $notification->created_at->diffForHumans() }}</flux:text>
                        @endif
                    </div>
                    <flux:button size="xs" variant="ghost" :icon="$notification->read_at === null ? 'envelope-open' : 'envelope'" wire:click="toggleRead('{{ $notification->id }}')" :aria-label="$notification->read_at === null ? __('Mark as read') : __('Mark as unread')" :tooltip="$notification->read_at === null ? __('Mark as read') : __('Mark as unread')" />
                    <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="remove('{{ $notification->id }}')" :aria-label="__('Remove')" :tooltip="__('Remove')" />
                </li>
            @endforeach
        </ul>

        @if ($this->notifications->hasPages())
            <flux:pagination :paginator="$this->notifications" class="mt-4" />
        @endif
    @endif
</div>
