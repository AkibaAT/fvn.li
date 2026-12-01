<script lang="ts">
    import type { RatingDistribution } from './types';

    type Props = {
        distribution: RatingDistribution;
        total: number;
    };

    let { distribution, total }: Props = $props();
</script>

<div class="space-y-2">
    {#each Object.entries(distribution).sort(([left], [right]) => Number(right) - Number(left)) as [ratingKey, count] (ratingKey)}
        {@const percentage = total > 0 ? (Number(count) / total) * 100 : 0}
        <div class="flex items-center">
            <span class="w-20 text-sm font-medium text-fg-muted">{Number(ratingKey)} {Number(ratingKey) === 1 ? 'Star' : 'Stars'}</span>
            <div class="mx-2 flex-1">
                <div class="h-4 overflow-hidden rounded-full border border-zine-border bg-surface-alt">
                    <div class="h-full rounded-full border-r border-ink bg-accent-secondary" style="width: {percentage}%"></div>
                </div>
            </div>
            <div class="flex w-44 items-center justify-end gap-1 text-sm text-fg-faint">
                <span class="w-26 text-right whitespace-nowrap tabular-nums">{Number(count).toLocaleString()}</span>
                <span class="w-18 text-right whitespace-nowrap tabular-nums">({percentage.toFixed(1)}%)</span>
            </div>
        </div>
    {/each}
</div>
