@props(['project'])

{{-- Setup entries for managers; Status and Tags open as modals (see x-project-header), Fields, Automations and Members are pages.
     In an archived project the set-up the tasks are built on is read-only (ProjectPolicy::configure): those entries stay, greyed out
     (as buttons: a link would still lead there). --}}
@php($configurable = auth()->user()->can('configure', $project))
<flux:dropdown align="end">
    <flux:button icon="cog-6-tooth" aria-label="{{ __('Set up project') }}" tooltip="{{ __('Set up project') }}" />

    <flux:menu>
        <flux:menu.item icon="pencil-square" x-on:click="$flux.modal('project-settings').show()">{{ __('Settings') }}</flux:menu.item>
        <flux:menu.separator />
        <flux:menu.item icon="queue-list" :disabled="! $configurable" x-on:click="$flux.modal('project-statuses').show()">{{ __('Status') }}</flux:menu.item>
        <flux:menu.item icon="tag" :disabled="! $configurable" x-on:click="$flux.modal('project-tags').show()">{{ __('Tags') }}</flux:menu.item>
        <flux:menu.separator />
        <flux:menu.item icon="adjustments-horizontal" :disabled="! $configurable" :href="$configurable ? route('projects.fields', $project) : null" wire:navigate>{{ __('Fields') }}</flux:menu.item>
        <flux:menu.item icon="bolt" :disabled="! $configurable" :href="$configurable ? route('projects.automations', $project) : null" wire:navigate>{{ __('Automations') }}</flux:menu.item>
        <flux:menu.item icon="users" href="{{ route('projects.members', $project) }}" wire:navigate>{{ __('Members') }}</flux:menu.item>
    </flux:menu>
</flux:dropdown>
