<script lang="ts">
    import { cn } from '@/utils/cn';
    import type { HTMLSelectAttributes } from 'svelte/elements';
    import type { Snippet } from 'svelte';
    import Field from './Field.svelte';

    interface Props extends HTMLSelectAttributes {
        label?: string;
        error?: string;
        help?: string;
        children?: Snippet;
        class?: string;
        fieldClass?: string;
    }

    let { label, error, help, children, class: className = '', fieldClass = '', id, required, value = $bindable(), ...restProps }: Props = $props();
    const fieldId = $derived(id ?? undefined);
    const isRequired = $derived(required ?? undefined);

    const selectClass = $derived(
        cn('block w-full cursor-pointer rounded-md border-2 border-border-input bg-surface-alt px-3 py-2 text-sm text-fg transition-colors focus:border-accent-secondary focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-60',
                error && 'border-red-500 focus:border-red-500',
                className),
    );
</script>

<Field id={fieldId} {label} {error} {help} required={isRequired} class={fieldClass}>
    <select id={fieldId} required={isRequired} bind:value class={selectClass} aria-invalid={error ? 'true' : undefined} {...restProps}>
        {@render children?.()}
    </select>
</Field>
