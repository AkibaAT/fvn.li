<script lang="ts">
    import { cn } from '@/utils/cn';
    import type { Snippet } from 'svelte';

    interface Props {
        children: Snippet;
        class?: string;
    }

    let { children, class: className = '' }: Props = $props();
</script>

<div class={cn('rounded-[10px] border-2 border-zine-border bg-surface zine-shadow', className)}>
    {@render children()}
</div>
