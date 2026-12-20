<x-filament-panels::page>
    <div class="space-y-6">
        @if (empty($this->flags))
            <x-filament::section>
                <x-slot name="heading">No feature flags registered</x-slot>
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    Add feature flag definitions to <code class="font-mono text-xs">config/features.php</code> to gate work-in-progress features.
                    Flags registered there can be toggled globally or per-user here or via
                    <code class="font-mono text-xs">php artisan features:manage</code>.
                </p>
            </x-filament::section>
        @else
            @foreach ($this->flags as $flag)
                <x-filament::section>
                    <x-slot name="heading">
                        <div class="flex flex-wrap items-center gap-2">
                            <span>{{ $flag['label'] }}</span>
                            <code class="rounded bg-gray-100 px-2 py-0.5 text-xs font-mono text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                                {{ $flag['name'] }}
                            </code>
                            <x-filament::badge :color="$flag['global_active'] ? 'success' : 'gray'">
                                Global: {{ $flag['global_active'] ? 'Enabled' : 'Disabled' }}
                            </x-filament::badge>
                            <x-filament::badge :color="$flag['viewer_active'] ? 'info' : 'gray'">
                                You: {{ $flag['viewer_active'] ? 'Enabled' : 'Disabled' }}
                            </x-filament::badge>
                        </div>
                    </x-slot>

                    @if ($flag['description'] !== '')
                        <p class="mb-4 text-sm text-gray-600 dark:text-gray-400">{{ $flag['description'] }}</p>
                    @endif

                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::button
                            size="sm"
                            :color="$flag['global_active'] ? 'danger' : 'success'"
                            wire:click="toggleGlobal('{{ $flag['name'] }}')"
                        >
                            {{ $flag['global_active'] ? 'Disable globally' : 'Enable globally' }}
                        </x-filament::button>

                        <x-filament::button
                            size="sm"
                            color="info"
                            outlined
                            wire:click="toggleForSelf('{{ $flag['name'] }}')"
                        >
                            {{ $flag['viewer_active'] ? 'Disable for me' : 'Enable for me' }}
                        </x-filament::button>

                        <x-filament::button
                            size="sm"
                            color="gray"
                            outlined
                            wire:click="purgeFlag('{{ $flag['name'] }}')"
                        >
                            Reset all overrides
                        </x-filament::button>
                    </div>

                    <div class="mt-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                type="text"
                                wire:model="userInputs.{{ $flag['name'] }}"
                                placeholder="User ID or email"
                                class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                            />
                            <x-filament::button
                                size="sm"
                                color="success"
                                outlined
                                wire:click="setUserOverride('{{ $flag['name'] }}', true)"
                            >
                                Enable for user
                            </x-filament::button>
                            <x-filament::button
                                size="sm"
                                color="danger"
                                outlined
                                wire:click="setUserOverride('{{ $flag['name'] }}', false)"
                            >
                                Disable for user
                            </x-filament::button>
                        </div>

                        @if (! empty($flag['overrides']))
                            <div class="mt-3 space-y-1.5">
                                <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    Per-user overrides
                                </div>
                                @foreach ($flag['overrides'] as $override)
                                    <div class="flex items-center justify-between rounded-lg border border-gray-200 px-3 py-2 text-sm dark:border-gray-700">
                                        <div>
                                            <span class="font-medium text-gray-900 dark:text-white">{{ $override['name'] }}</span>
                                            <span class="text-gray-500 dark:text-gray-400">
                                                (#{{ $override['user_id'] }}{{ $override['email'] ? ' · ' . $override['email'] : '' }})
                                            </span>
                                            <x-filament::badge :color="$override['active'] ? 'success' : 'danger'" class="ml-2">
                                                {{ $override['active'] ? 'Enabled' : 'Disabled' }}
                                            </x-filament::badge>
                                        </div>
                                        <x-filament::button
                                            size="xs"
                                            color="gray"
                                            outlined
                                            wire:click="forgetUserOverride('{{ $flag['name'] }}', {{ $override['user_id'] }})"
                                        >
                                            Remove
                                        </x-filament::button>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </x-filament::section>
            @endforeach
        @endif
    </div>
</x-filament-panels::page>
