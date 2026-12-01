<script lang="ts">
    import GamesGrid from '@/components/games/GamesGrid.svelte';
    import GameUpdateRow from '@/components/games/GameUpdateRow.svelte';
    import ListGroup from '@/components/lists/ListGroup.svelte';
    import { ViewToggle } from '@/components/ui';
    import { VIEW_MODE_COOKIES, parseViewMode, writeViewModeCookie, type ViewMode } from '@/utils/view-mode';
    import SeoHead from '@/components/seo/SeoHead.svelte';
    import type { MetaTags } from '@/types/meta-tags';
    import type { Game } from '@/types/game';
    import { Link } from '@inertiajs/svelte';

    interface HomeGame extends Game {
        latest_version_number?: string | null;
        user_progress?: Array<{ id: number; game_id: number; user_id: number; is_receiving_updates: boolean }>;
    }

    interface Props {
        teasers?: {
            recentlyAdded: HomeGame[];
            recentlyUpdated: HomeGame[];
            mostPopular: HomeGame[];
        };
        metaTags?: MetaTags;
        ignoredGameIds?: number[];
        /** Persisted catalogue layout, resolved from the `home_view` cookie. */
        homeView?: string;
    }

    let { teasers, metaTags, ignoredGameIds = [], homeView = 'grid' }: Props = $props();

    // The cookie decides the server-rendered layout; the override keeps the toggle instant.
    let viewOverride = $state<ViewMode | null>(null);
    const viewMode = $derived<ViewMode>(viewOverride ?? parseViewMode(homeView));

    function setViewMode(next: ViewMode) {
        viewOverride = next;
        writeViewModeCookie(VIEW_MODE_COOKIES.home, next);
    }

    const sections = $derived([
        {
            title: 'Recently added',
            tone: 'bg-pop-pink',
            linkLabel: 'All new titles',
            games: teasers?.recentlyAdded ?? [],
            href: route('games.index', { sort: 'first_visible_at', direction: 'desc' }),
        },
        {
            title: 'Recently updated',
            tone: 'bg-pop-blue',
            linkLabel: 'All updates',
            games: teasers?.recentlyUpdated ?? [],
            href: route('games.index', { sort: 'latest_version_published_at', direction: 'desc' }),
        },
        {
            title: 'Most popular',
            tone: 'bg-pop-mint',
            linkLabel: 'Trending',
            games: teasers?.mostPopular ?? [],
            href: route('games.index', { sort: 'trending', direction: 'desc' }),
        },
    ]);

    const firstSection = $derived(sections.find((section) => section.games.length > 0));
</script>

<SeoHead {metaTags} />

<div class="home-page">
    <h1 class="sr-only">Furry Visual Novel Database</h1>

    <div class="space-y-10 max-sm:space-y-8">
        {#each sections as section (section.title)}
            {#if section.games.length}
                <section>
                    <div class="mb-5 flex items-end justify-between gap-4 border-b-2 border-zine-border">
                        <h2
                            class="rounded-t-lg border-2 border-b-0 border-ink px-4 pt-2.5 pb-2 font-display text-title leading-none font-extrabold text-on-pop {section.tone}"
                        >
                            {section.title}
                        </h2>
                        <div class="flex items-center gap-4 pb-2">
                            {#if section === firstSection}
                                <ViewToggle value={viewMode} onchange={setViewMode} label="Home layout" />
                            {/if}
                            <Link href={section.href} class="font-mono text-xs font-bold text-accent-fg transition-colors hover:underline">
                                {section.linkLabel} →
                            </Link>
                        </div>
                    </div>

                    {#if viewMode === 'list'}
                        <ListGroup class="px-3.5 max-sm:px-2.5">
                            {#each section.games as game (game.id)}
                                <GameUpdateRow {game} />
                            {/each}
                        </ListGroup>
                    {:else}
                        <GamesGrid games={section.games} {ignoredGameIds} />
                    {/if}
                </section>
            {/if}
        {/each}
    </div>
</div>
