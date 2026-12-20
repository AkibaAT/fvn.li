<script lang="ts">
    import { Badge } from '@/components/ui';

    export interface PrivateTagRef {
        id: number;
        name: string;
    }

    let { tags, class: className = '' }: { tags: PrivateTagRef[]; class?: string } = $props();
</script>

{#if tags.length > 0}
    <ul class={`flex flex-wrap gap-1.5 ${className}`.trim()} aria-label="Private tags">
        {#each tags as tag (tag.id)}
            <li>
                <Badge tone="neutral" size="sm" class="border border-dashed border-gray-400 font-medium dark:border-gray-500">{tag.name}</Badge>
            </li>
        {/each}
    </ul>
{/if}
