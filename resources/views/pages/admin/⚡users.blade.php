<?php

use App\Concerns\ConfirmsAutosave;
use App\Concerns\ConfirmsPassword;
use App\Models\User;
use App\Notifications\AccountCreated;
use App\Services\LocaleService;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    use ConfirmsAutosave;

    /** Making administrators, new passwords and second factors, deactivating: each could take over an account */
    use ConfirmsPassword;

    public string $name = '';

    public string $email = '';

    /** The password of the person to create ($password is the one that confirms this administrator's own). */
    public string $newPassword = '';

    public bool $makeAdmin = false;

    public string $locale = '';

    /** @var array<int|string, bool> */
    public array $admins = [];

    /** A password that was just generated; shown once. */
    public ?string $shownPassword = null;

    public ?string $shownFor = null;

    public function mount(): void
    {
        Gate::authorize('administer');

        $this->locale = app()->getLocale();

        $this->fillAdmins();
    }

    public function hydrate(): void
    {
        Gate::authorize('administer');
    }

    #[Computed]
    public function users(): Collection
    {
        return User::withCount('passkeys')->orderBy('name')->get();
    }

    private function fillAdmins(): void
    {
        $this->admins = $this->users->pluck('is_admin', 'id')->all();
    }

    public function create(): void
    {
        // Stored in lower case: checked against the others in lower case too
        $this->email = User::normalizeEmail($this->email);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'newPassword' => ['nullable', 'string', 'min:8', 'max:255'],
            'locale' => ['required', Rule::in(LocaleService::codes())],
        ], attributes: ['name' => __('Name'), 'email' => __('Email'), 'newPassword' => __('Password'), 'locale' => __('Language')]);

        if ($this->makeAdmin) {
            $this->requireConfirmed();
        }

        $password = $validated['newPassword'] ?: Str::password(16, symbols: false);

        $user = User::create([
            'name' => trim($validated['name']),
            'email' => $validated['email'],
            'password' => $password,
            'is_admin' => $this->makeAdmin,
            'locale' => $validated['locale'],
        ]);
        $user->notify(new AccountCreated(auth()->user()->name));

        $this->shownPassword = $password;
        $this->shownFor = $validated['email'];
        $this->reset('name', 'email', 'newPassword', 'makeAdmin');
        $this->locale = app()->getLocale();
        unset($this->users);
        $this->fillAdmins();
    }

    public function updatedAdmins(bool $value, string $userId): void
    {
        $this->requireConfirmed();

        $user = User::findOrFail($userId);

        if ($user->is($this->me())) {
            $this->admins[$userId] = $user->is_admin;
            Flux::toast(variant: 'danger', text: __('You cannot remove your own administrator rights.'));

            return;
        }

        $user->update(['is_admin' => $value]);
        unset($this->users);
        $this->confirmSaved();
    }

    public function resetPassword(int $userId): void
    {
        $this->requireConfirmed();

        $user = User::findOrFail($userId);
        $password = Str::password(16, symbols: false);

        $user->update(['password' => $password]);
        $user->signOutEverywhere($user->is(auth()->user()) ? session()->getId() : null, withPasskeys: true);

        $this->shownPassword = $password;
        $this->shownFor = $user->email;
    }

    public function resetSecondFactors(int $userId): void
    {
        $this->requireConfirmed();

        User::findOrFail($userId)->resetSecondFactors();

        unset($this->users);
        Flux::toast(variant: 'success', text: __('Two-factor authentication and passkeys reset.'));
    }

    public function removeAvatar(int $userId): void
    {
        User::findOrFail($userId)->removeAvatar();

        unset($this->users);
        Flux::toast(variant: 'success', text: __('Profile picture removed.'));
    }

    public function deactivate(int $userId): void
    {
        $this->requireConfirmed();

        $user = User::findOrFail($userId);

        if ($user->is($this->me())) {
            Flux::toast(variant: 'danger', text: __('You cannot deactivate yourself.'));

            return;
        }

        if ($user->isLastActiveAdmin()) {
            Flux::toast(variant: 'danger', text: __('That is the last active administrator.'));

            return;
        }

        $user->deactivate();
        unset($this->users);
    }

    public function reactivate(int $userId): void
    {
        User::findOrFail($userId)->reactivate();
        unset($this->users);
    }

    public function dismissPassword(): void
    {
        $this->reset('shownPassword', 'shownFor');
    }

    private function me(): User
    {
        return auth()->user();
    }

    public function rendering(View $view): void
    {
        $view->title(__('Users'));
    }
};
?>

<div class="max-w-4xl" x-data>
    <div class="mb-6 flex items-start justify-between gap-3">
        <div>
            <flux:heading level="1" size="xl" class="mb-1">{{ __('Users') }}</flux:heading>
            <flux:text>{!! __('Create people here and decide who the administrators are. Who has access to which projects is set in the project under <em>Members</em>.') !!}</flux:text>
        </div>
        {{-- The form is below all the people: this jumps there --}}
        <flux:button size="sm" icon="plus" class="shrink-0" x-on:click="$refs.newPerson.scrollIntoView({ behavior: 'smooth', block: 'start' }); $refs.newPerson.querySelector('input')?.focus({ preventScroll: true })">{{ __('Create a new person') }}</flux:button>
    </div>

    {{-- As in the profile under Security: one confirmation unlocks every action here that could take over an account --}}
    @if ($this->confirmed)
        <x-unlocked-note :until="$this->confirmedUntil" class="mb-6" />
    @else
        <form wire:submit="confirmPassword" class="mb-6 space-y-3 rounded-xl border border-zinc-200 bg-zinc-50 p-5 dark:border-zinc-700 dark:bg-zinc-800/50">
            <div class="flex items-start gap-3">
                <flux:icon.lock-closed variant="mini" class="mt-0.5 shrink-0 text-zinc-500" />
                <div>
                    <flux:heading>{{ __('Locked – confirm password') }}</flux:heading>
                    <flux:text size="sm" class="mt-1">{{ __('Unlocks administrator rights, new passwords, resetting second factors and deactivating for :hours hours.', ['hours' => round(config('auth.password_timeout', 10800) / 3600)]) }}</flux:text>
                </div>
            </div>
            <div class="flex items-start gap-2">
                <div class="min-w-0 flex-1">
                    <flux:input wire:model="password" type="password" placeholder="{{ __('Current password') }}" aria-label="{{ __('Current password') }}" autocomplete="current-password" />
                </div>
                <flux:button type="submit" variant="primary">{{ __('Unlock') }}</flux:button>
            </div>
            <flux:error name="password" />
        </form>
    @endif

    @if ($shownPassword)
        <flux:callout variant="warning" icon="key" class="mb-6" :heading="__('Password for :email', ['email' => $shownFor])">
            <flux:text>{{ __('This password is only shown now:') }} <code class="font-mono font-semibold">{{ $shownPassword }}</code></flux:text>
            <x-slot name="actions">
                <flux:button size="sm" wire:click="dismissPassword">{{ __('Understood') }}</flux:button>
            </x-slot>
        </flux:callout>
    @endif

    <ul class="space-y-2">
        @foreach ($this->users as $user)
            <li wire:key="user-{{ $user->id }}" @class(['surface flex flex-wrap items-center gap-3 p-3', 'opacity-60' => ! $user->isActive()])>
                <x-user-avatar size="sm" :user="$user" />
                <div class="min-w-0 flex-1">
                    <flux:heading class="truncate">{{ $user->name }} @if ($user->is(auth()->user())) <flux:badge size="sm">{{ __('You') }}</flux:badge> @endif @unless ($user->isActive()) <flux:badge size="sm" color="zinc">{{ __('Deactivated') }}</flux:badge> @endunless @if ($user->isAbsent()) <flux:badge size="sm" color="amber">{{ \Illuminate\Support\Str::ucfirst($user->absenceNote()) }}</flux:badge> @endif</flux:heading>
                    <flux:text size="sm" class="truncate">{{ $user->email }}</flux:text>
                </div>
                {{-- On phones the actions get their own line under the name; the buttons keep their places in every row. --}}
                <div class="flex items-center gap-1 max-sm:w-full max-sm:ps-11">
                    {{-- The margin is on a wrapper: on the checkbox itself it would sit between the box and its label --}}
                    <div class="me-2"><flux:checkbox wire:model.live="admins.{{ $user->id }}" :label="__('Administrator')" :disabled="! $this->confirmed" /></div>
                    <flux:button size="xs" variant="ghost" icon="key" :disabled="! $this->confirmed" wire:click="resetPassword({{ $user->id }})" wire:confirm="{{ __('Generate a new password for :name? The old one will no longer work, and all sessions and API tokens are signed out.', ['name' => $user->name]) }}" :aria-label="__('Generate new password')" :tooltip="__('Generate new password')" />
                    @if ($user->two_factor_secret || $user->passkeys_count)
                        <flux:button size="xs" variant="ghost" icon="shield-exclamation" :disabled="! $this->confirmed" wire:click="resetSecondFactors({{ $user->id }})" wire:confirm="{{ __('Reset two-factor authentication and passkeys for :name? Afterwards the password alone is enough again.', ['name' => $user->name]) }}" :aria-label="__('Reset two-factor and passkeys')" :tooltip="__('Reset two-factor and passkeys')" />
                    @else
                        <span class="inline-block size-6" aria-hidden="true"></span>
                    @endif
                    @if ($user->avatar_updated_at)
                        <flux:button size="xs" variant="ghost" icon="photo" wire:click="removeAvatar({{ $user->id }})" wire:confirm="{{ __('Remove the profile picture of :name?', ['name' => $user->name]) }}" :aria-label="__('Remove profile picture')" :tooltip="__('Remove profile picture')" />
                    @else
                        <span class="inline-block size-6" aria-hidden="true"></span>
                    @endif
                    @if ($user->isActive())
                        @if ($user->is(auth()->user()))
                            <span class="inline-block size-6" aria-hidden="true"></span>
                        @else
                            <flux:button size="xs" variant="ghost" icon="no-symbol" :disabled="! $this->confirmed" wire:click="deactivate({{ $user->id }})" wire:confirm="{{ __('Deactivate :name? They will no longer be able to sign in or receive assignments or emails; tasks, comments and history are kept.', ['name' => $user->name]) }}" :aria-label="__('Deactivate')" :tooltip="__('Deactivate')" />
                        @endif
                    @else
                        <flux:button size="xs" variant="ghost" icon="arrow-uturn-left" wire:click="reactivate({{ $user->id }})" :aria-label="__('Reactivate')" :tooltip="__('Reactivate')" />
                    @endif
                </div>
            </li>
        @endforeach
    </ul>

    <flux:heading level="2" size="lg" class="mb-3 mt-10">{{ __('Add a new person') }}</flux:heading>
    <form wire:submit="create" x-ref="newPerson" class="surface space-y-4 scroll-mt-6 p-4 sm:p-6">
        <div class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="name" :label="__('Name')" />
            <flux:input wire:model="email" type="email" :label="__('Email')" />
        </div>
        <flux:input wire:model="newPassword" type="password" :label="__('Password')" :description="__('Leave empty to generate one and show it once.')" autocomplete="new-password" />
        <flux:select variant="listbox" wire:model="locale" :label="__('Language')">
            @foreach (\App\Services\LocaleService::available() as $code => $name)
                <flux:select.option value="{{ $code }}">{{ $name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:checkbox wire:model="makeAdmin" :label="__('Administrator of the whole application')" :disabled="! $this->confirmed" />
        <flux:button type="submit" variant="primary" icon="plus">{{ __('Create person') }}</flux:button>
    </form>
</div>
