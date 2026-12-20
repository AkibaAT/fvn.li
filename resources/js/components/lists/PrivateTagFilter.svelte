<script lang="ts">
    interface TagOption {
        id: number;
        name: string;
        count: number;
    }

    let {
        options,
        selected,
        onToggle,
        onClear,
        class: className = '',
    }: {
        options: TagOption[];
        selected: number[];
        onToggle: (id: number) => void;
        onClear: () => void;
        class?: string;
    } = $props();
</script>

<div class={`flex flex-wrap items-center gap-2 ${className}`.trim()} role="group" aria-label="Filter by private tag">
    <span class="text-sm font-medium text-gray-600 dark:text-gray-400">Private tags:</span>
    {#each options as option (option.id)}
        {@const isSelected = selected.includes(option.id)}
        <button
            type="button"
            aria-pressed={isSelected}
            onclick={() => onToggle(option.id)}
            class={`inline-flex cursor-pointer items-center gap-1.5 rounded-md border px-2 py-0.5 text-xs font-medium transition-colors ${
                isSelected
                    ? 'border-blue-600 bg-blue-600 text-white'
                    : 'border-dashed border-gray-400 text-gray-700 hover:border-gray-600 dark:border-gray-500 dark:text-gray-300 dark:hover:border-gray-300'
            }`}
        >
            {option.name}
            <span class={isSelected ? 'text-blue-100' : 'text-gray-500 dark:text-gray-400'}>{option.count}</span>
        </button>
    {/each}
    {#if selected.length > 0}
        <button
            type="button"
            onclick={onClear}
            class="cursor-pointer text-xs text-gray-600 underline underline-offset-2 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
        >
            Clear
        </button>
    {/if}
</div>
