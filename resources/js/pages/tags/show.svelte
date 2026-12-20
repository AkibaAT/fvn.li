<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import GameCard from '@/components/GameCard.svelte';
    import PageHeader from '@/components/layout/PageHeader.svelte';
    import Pagination from '@/components/Pagination.svelte';
    import SeoHead from '@/components/seo/SeoHead.svelte';
    import { Button } from '@/components/ui';
    import type { GameCardGame } from '@/hooks/useGameCard.svelte';
    import type { MetaTags } from '@/types/meta-tags';

    interface TagSummary {
        slug: string;
        name: string;
        games_count: number;
    }

    interface Props {
        tag: TagSummary & { id: number };
        games: {
            data: GameCardGame[];
            current_page: number;
            last_page: number;
            per_page: number;
            total: number;
            from: number | null;
            to: number | null;
        };
        relatedTags: TagSummary[];
        catalogueUrl: string;
        ignoredGameIds?: number[];
        metaTags: MetaTags;
    }

    let { tag, games, relatedTags, catalogueUrl, ignoredGameIds = [], metaTags }: Props = $props();

    const pageUrl = (page: number) => {
        const base = route('tags.show', tag.slug);
        return page > 1 ? `${base}?page=${page}` : base;
    };

    const meta = $derived({
        current_page: games.current_page,
        last_page: games.last_page,
        per_page: games.per_page,
        total: games.total,
        from: games.from ?? 0,
        to: games.to ?? 0,
    });
</script>

<SeoHead {metaTags} />

<div class="space-y-6">
    <PageHeader
        title={`${tag.name} visual novels`}
        description={`${tag.games_count.toLocaleString()} furry visual novels tagged ${tag.name}, most popular first.`}
        class="mb-6"
    >
        {#snippet actions()}
            <Button href={route('tags.index')} variant="outline" tone="neutral" size="sm">All tags</Button>
            <Button href={catalogueUrl} variant="outline" tone="primary" size="sm">Refine in catalogue</Button>
        {/snippet}
    </PageHeader>

    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        {#each games.data as game (game.id)}
            <GameCard {game} {ignoredGameIds} />
        {/each}
    </div>

    <Pagination {meta} label="games" onChange={(page) => router.visit(pageUrl(page))} buildPageUrl={pageUrl} />

    {#if relatedTags.length > 0}
        <section aria-labelledby="related-tags-heading" class="border-t border-gray-200 pt-6 dark:border-gray-700">
            <h2 id="related-tags-heading" class="mb-3 text-lg font-semibold text-gray-900 dark:text-white">Related tags</h2>
            <ul class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                {#each relatedTags as related (related.slug)}
                    <li>
                        <Link href={route('tags.show', related.slug)} class="text-gray-900 hover:underline dark:text-white">{related.name}</Link>
                        <span class="text-gray-500 dark:text-gray-400">{related.games_count}</span>
                    </li>
                {/each}
            </ul>
        </section>
    {/if}
</div>
