<script lang="ts">
    import { formatLocalDate } from '@/utils/date-formatting';
    import { Card } from '@/components/ui';
    import RatingDistributionBars from './RatingDistributionBars.svelte';
    import type { GlobalStats, StatsBlock } from './types';

    type Props = {
        stats: GlobalStats;
        scope?: 'all_games' | 'visible_games';
        heading: string;
    };

    let { stats, scope, heading }: Props = $props();

    const primary = $derived(scope ? stats[scope] : stats.all_games);
    const secondary = $derived(scope ? null : stats.visible_games);

    const tiles = $derived([
        {
            label: scope === 'visible_games' ? 'Total Listed Games Rated' : 'Total Games Rated',
            value: primary.unique_games.toLocaleString(),
            detail: secondary ? `${secondary.unique_games.toLocaleString()} listed` : null,
        },
        {
            label: scope === 'visible_games' ? 'Average Rating (Listed)' : 'Average Rating',
            value: Number(primary.average_rating ?? 0).toFixed(1),
            detail: secondary ? `${Number(secondary.average_rating ?? 0).toFixed(1)} for listed games` : null,
        },
        {
            label: scope === 'visible_games' ? 'Review Rate (Listed)' : 'Review Rate',
            value: `${Math.round(primary.review_percentage)}%`,
            detail: secondary ? `${Math.round(secondary.review_percentage)}% for listed games` : null,
        },
        {
            label: scope === 'visible_games' ? 'Ratings Count (Listed)' : 'Ratings Count',
            value: primary.total_ratings.toLocaleString(),
            detail: secondary ? `${secondary.total_ratings.toLocaleString()} for listed games` : null,
        },
    ]);

    const tileTones = ['bg-pop-yellow', 'bg-pop-pink', 'bg-pop-blue', 'bg-pop-mint'];

    const distributions = $derived(
        scope
            ? [{ title: scope === 'visible_games' ? 'Listed Games' : 'All Games', block: stats[scope] }]
            : [
                  { title: 'All Games', block: stats.all_games },
                  { title: 'Listed Games', block: stats.visible_games },
              ],
    );
</script>

<Card variant="flat" padding="lg">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <h2 class="font-display text-title font-extrabold text-fg">{heading}</h2>
        <div class="text-sm text-fg-faint">
            {formatLocalDate(stats.first_rating) ?? '—'} - {formatLocalDate(stats.latest_rating) ?? '—'}
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
        {#each tiles as tile, index (tile.label)}
            <div class="rounded-lg border-2 border-ink px-4 py-3 text-on-pop zine-shadow-xs {tileTones[index]}">
                <div class="text-sm font-semibold">{tile.label}</div>
                <div class="mt-1 font-display text-3xl font-extrabold">{tile.value}</div>
                {#if tile.detail}<div class="text-sm font-medium">{tile.detail}</div>{/if}
            </div>
        {/each}
    </div>

    <div class="mt-6 grid grid-cols-1 gap-6 {distributions.length > 1 ? 'md:grid-cols-2' : ''}">
        {#each distributions as distribution (distribution.title)}
            {@const block = distribution.block as StatsBlock}
            <div>
                <h3 class="mb-4 font-display text-md font-bold text-fg">{distribution.title} Rating Distribution</h3>
                <RatingDistributionBars distribution={block.rating_distribution} total={block.total_ratings} />
            </div>
        {/each}
    </div>
</Card>
