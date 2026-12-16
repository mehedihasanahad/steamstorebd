{{-- See the note in two-factor-setup.blade.php about which classes exist here. --}}
<x-filament-panels::page.simple>
    <x-filament-panels::form wire:submit="submit">
        {{ $this->form }}

        <x-filament-panels::form.actions
            :actions="[
                \Filament\Actions\Action::make('submit')
                    ->label($this->usingRecoveryCode ? 'Use this code' : 'Continue')
                    ->submit('submit'),
            ]"
            :full-width="true"
        />
    </x-filament-panels::form>

    <div class="grid justify-items-center gap-3 border-t border-gray-200 pt-6 text-sm dark:border-white/10">
        {{-- The way through when the phone is lost, and the way out when nothing works. --}}
        <button
            type="button"
            wire:click="toggleRecoveryCode"
            class="font-semibold text-primary-600 underline dark:text-primary-400"
        >
            {{ $this->usingRecoveryCode ? 'Use the app instead' : 'I do not have my phone' }}
        </button>

        <form method="POST" action="{{ filament()->getLogoutUrl() }}">
            @csrf
            <button type="submit" class="text-gray-500 underline dark:text-gray-400">
                Sign out
            </button>
        </form>
    </div>
</x-filament-panels::page.simple>
