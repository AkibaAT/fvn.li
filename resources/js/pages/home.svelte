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
    import { getGameThumbnail } from '@/utils/game-card-display';

    interface HomeGame extends Game {
        latest_version_number?: string | null;
        user_progress?: Array<{ id: number; game_id: number; user_id: number; is_receiving_updates: boolean }>;
    }

    interface Props {
        stats?: {
            totalGames: number;
            totalRatings: number;
            totalUsers: number;
        };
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

    let { stats, teasers, metaTags, ignoredGameIds = [], homeView = 'grid' }: Props = $props();

    // The cookie decides the server-rendered layout; the override keeps the toggle instant.
    let viewOverride = $state<ViewMode | null>(null);
    const viewMode = $derived<ViewMode>(viewOverride ?? parseViewMode(homeView));

    function setViewMode(next: ViewMode) {
        viewOverride = next;
        writeViewModeCookie(VIEW_MODE_COOKIES.home, next);
    }

    const heroCovers = $derived(
        (teasers?.mostPopular ?? [])
            .map((game) => getGameThumbnail(game))
            .filter(Boolean)
            .slice(0, 3),
    );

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
    <header class="relative mb-12 overflow-hidden rounded-[14px] border-2 border-ink bg-pop-yellow text-on-pop zine-shadow max-sm:mb-8">
        <div class="relative z-10 px-5 py-8 sm:px-10 sm:py-10 lg:max-w-[58%] lg:py-12">
            <h1 class="font-display text-[clamp(2rem,4.2vw,3.5rem)] leading-[1.02] font-extrabold tracking-tight text-balance">
                A catalogue of
                {#if stats}
                    <span class="inline-block -rotate-2 rounded-lg border-2 border-ink bg-white px-2.5 zine-shadow-xs">
                        {stats.totalGames.toLocaleString()}
                    </span>
                {/if}
                furry visual novels.
            </h1>
            <p class="mt-5 max-w-120 text-md leading-normal font-medium max-sm:text-sm">
                Indexed from itch.io and Steam. Follow a title to get notified when it updates.
            </p>
            <div class="mt-7 flex flex-wrap gap-3">
                <Link
                    href={route('games.index')}
                    class="inline-flex zine-press items-center rounded-md border-2 border-ink bg-ink px-5 py-2.5 font-display text-base font-bold text-white"
                >
                    Browse the catalogue
                </Link>
                <Link
                    href={route('lists.public')}
                    class="inline-flex zine-press items-center rounded-md border-2 border-ink bg-white px-5 py-2.5 font-display text-base font-bold text-on-pop"
                >
                    Public lists
                </Link>
            </div>
        </div>

        {#if heroCovers.length === 3}
            <div class="hero-covers pointer-events-none absolute inset-y-0 right-0 w-[44%] max-lg:hidden" aria-hidden="true">
                {#each heroCovers as cover, index (cover)}
                    <img src={cover} alt="" decoding="async" class="hero-cover hero-cover-{index + 1}" />
                {/each}
            </div>
        {/if}
    </header>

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

<style>
    .hero-cover {
        position: absolute;
        width: 46%;
        aspect-ratio: 315 / 250;
        object-fit: cover;
        border: 2px solid var(--ink);
        border-radius: 8px;
        box-shadow: 5px 5px 0 var(--ink);
        background-color: var(--surface-alt);
    }

    .hero-cover-1 {
        top: 9%;
        left: 2%;
        rotate: -7deg;
    }

    .hero-cover-2 {
        top: 34%;
        left: 44%;
        rotate: 5deg;
    }

    .hero-cover-3 {
        top: 52%;
        left: 8%;
        rotate: 3deg;
    }
</style>
