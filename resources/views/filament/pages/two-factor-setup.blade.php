{{--
    Only utilities that exist in Filament's prebuilt panel CSS are used here.
    This panel has no custom theme (no ->viteTheme()), so its stylesheet is the
    one shipped in vendor/filament/filament/dist -- built from Filament's own
    views. A class Filament never uses, amber-500 or sm:grid-cols-2 among them,
    is simply absent, and silently does nothing. Anything that needs colour of
    its own goes through a Filament component instead, which carries its own.
--}}
<x-dynamic-component :component="$chromeless ? 'filament-panels::page.simple' : 'filament-panels::page'">
    @if ($step === \App\Filament\Pages\TwoFactorSetup::STEP_ENROL)
        <div class="grid gap-6">
            <div class="grid justify-items-center gap-4">
                <div class="rounded-xl bg-white p-4 ring-1 ring-gray-200">
                    {{-- Rendered on this server: the secret never reaches an image service. --}}
                    {!! $qrCode !!}
                </div>

                <div class="w-full text-center">
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Cannot scan it? Type this key into the app instead:
                    </p>
                    <p class="mt-1 select-all font-mono text-sm font-semibold text-gray-950 dark:text-white">
                        {{ $manualKey }}
                    </p>
                </div>
            </div>

            <x-filament-panels::form wire:submit="confirm">
                {{ $this->form }}

                <x-filament-panels::form.actions
                    :actions="[
                        \Filament\Actions\Action::make('confirm')
                            ->label('Confirm and turn on')
                            ->submit('confirm'),
                    ]"
                    :full-width="$chromeless"
                />
            </x-filament-panels::form>
        </div>
    @elseif ($step === \App\Filament\Pages\TwoFactorSetup::STEP_RECOVERY)
        <div class="grid gap-6" x-data="{ codes: @js($recoveryCodes), copied: false }">
            <div class="rounded-xl bg-gray-50 p-4 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-400">
                <p class="font-semibold text-danger-600">
                    These are shown once.
                </p>
                <p class="mt-1">
                    Each one signs you in a single time if you lose your phone. Store them
                    somewhere that is not that phone. If both are lost, an administrator has
                    to clear your authenticator from the server before you can get back in.
                </p>
            </div>

            <div class="grid gap-2 rounded-xl bg-gray-50 p-4 font-mono text-sm dark:bg-white/5">
                @foreach ($recoveryCodes as $code)
                    <span class="select-all text-gray-950 dark:text-white">{{ $code }}</span>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <x-filament::button
                    color="gray"
                    icon="heroicon-m-clipboard-document"
                    x-on:click="navigator.clipboard.writeText(codes.join('\n')); copied = true; setTimeout(() => copied = false, 2000)"
                >
                    <span x-text="copied ? 'Copied' : 'Copy codes'">Copy codes</span>
                </x-filament::button>

                <x-filament::button tag="a" href="{{ $panelUrl }}" icon="heroicon-m-arrow-right-circle">
                    I have saved them, continue
                </x-filament::button>
            </div>
        </div>
    @else
        <x-filament::section>
            <x-slot name="heading">
                Your authenticator
            </x-slot>

            <div class="grid gap-3 text-sm">
                <div class="flex flex-wrap items-center gap-3">
                    <x-filament::badge color="success" icon="heroicon-m-shield-check">
                        On
                    </x-filament::badge>

                    <span class="text-gray-500 dark:text-gray-400">
                        Paired {{ $confirmedAt?->diffForHumans() }}.
                    </span>
                </div>

                <p class="text-gray-500 dark:text-gray-400">
                    You are asked for a code once per sign-in, on every device.
                </p>

                <p class="text-gray-500 dark:text-gray-400">
                    {{ $remainingCodes }} unused recovery
                    {{ \Illuminate\Support\Str::plural('code', $remainingCodes) }} left.
                    @if ($remainingCodes <= 2)
                        <span class="font-semibold text-danger-600">
                            Issue a new set before you run out.
                        </span>
                    @endif
                </p>
            </div>
        </x-filament::section>
    @endif
</x-dynamic-component>
