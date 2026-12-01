<script lang="ts" module>
    export interface RatingProps {
        score?: number | null;
        count?: number | null;
        class?: string;
    }
</script>

<script lang="ts">
    import { cn } from '@/utils/cn';
    import StarIcon from '@/components/icons/Star.svelte';

    let { score, count, class: className = '' }: RatingProps = $props();

    const hasScore = $derived(typeof score === 'number' && Number.isFinite(score) && score > 0);
    const hasCount = $derived(typeof count === 'number' && Number.isFinite(count) && count > 0);

    const ariaLabel = $derived(`Rated ${score?.toFixed(1)} out of 5${hasCount ? ` from ${count?.toLocaleString()} reviews` : ''}`);
</script>

{#if hasScore}
    <span
        class={cn('inline-flex items-center gap-1 rounded-sm border-2 border-ink bg-pop-yellow px-1.5 py-0.5 font-mono text-on-pop', className)}
        role="img"
        aria-label={ariaLabel}
        title={ariaLabel}
    >
        <StarIcon class="rating-star h-2.75 w-2.75 fill-on-pop! text-on-pop!" />
        <span class="text-2xs leading-none font-bold text-on-pop" aria-hidden="true">{score?.toFixed(1)}</span>
        {#if hasCount}
            <span class="text-2xs leading-none text-on-pop/75" aria-hidden="true">({count?.toLocaleString()})</span>
        {/if}
    </span>
{/if}
