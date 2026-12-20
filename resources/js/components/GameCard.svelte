<script lang="ts">
    import { refreshPage } from '@/utils/refreshPage';
    import NoSymbolIcon from '@/components/icons/NoSymbol.svelte';
    import NoSymbolSolidIcon from '@/components/icons/NoSymbolSolid.svelte';
    import { untrack } from 'svelte';
    import GameCardUserSection from './GameCardUserSection.svelte';
    import GameImage from './game-card/GameImage.svelte';
    import GameTitle from './game-card/GameTitle.svelte';
    import GameMetadata from './game-card/GameMetadata.svelte';
    import GamePlatformPill from './game-card/GamePlatformPill.svelte';
    import { toggleIgnoredGame } from '@/api';
    import GameLanguageSection from './game-card/GameLanguageSection.svelte';
    import GameTagSection from './game-card/GameTagSection.svelte';
    import GameStatusBadge from './game-card/GameStatusBadge.svelte';
    import GameContentBadge from './game-card/GameContentBadge.svelte';
    import StorePlatformBadge from './game-card/StorePlatformBadge.svelte';
    import { Badge, Button, Card } from '@/components/ui';
    import { useGameCard, type GameCardProps } from '@/hooks/useGameCard.svelte';
    import { usePlatformIcons } from '@/hooks/usePlatformIcons';
    import { useStorePlatformIcons } from '@/hooks/useStorePlatformIcons';
    import type { Game } from '@/types';
    import { page } from '@inertiajs/svelte';
    import { toast } from '@/utils/toast';

    let props: GameCardProps = $props();

    const {
        thumbnailUrl,
        authorsInlineHtml,
        handleTag,
        handlePlatform,
        handleLanguage,
        handleStatus,
        handleStorePlatform,
        handleNsfwToggle,
        handlePaidToggle,
        handleDemoToggle,
        handleSaleToggle,
        orderedTags,
    } = untrack(() => useGameCard(props));

    const {
        game,
        selectedTags,
        selectedPlatforms,
        selectedLanguages,
        selectedStatuses,
        nsfw,
        showPaid,
        showDemo,
        showSale,
        ignoredGameIds,
        fixedHeight = false,
    } = $derived(props);
    const { getSupportedPlatforms, getPlatformIcon } = usePlatformIcons();
    const { getStorePlatformIcon, getStorePlatformFromString } = useStorePlatformIcons();
    const auth = $derived((page as any).props?.auth);

    const isIgnored = $derived(ignoredGameIds?.includes(game.id) || false);
    let tagsExpanded = $state(false);
    let languagesExpanded = $state(false);
    let isTogglingIgnore = $state(false);

    const supportedPlatforms = $derived(getSupportedPlatforms(game));
    const storePlatforms = $derived.by(() => {
        const raw =
            Array.isArray(game.store_platforms) && game.store_platforms.length > 0
                ? game.store_platforms
                : [game.platform ? game.platform : 'itch_io'];
        const resolved = raw.map((platform) => getStorePlatformFromString(platform)).filter((p): p is NonNullable<typeof p> => Boolean(p));

        return Array.from(new Set(resolved));
    });

    const handleIgnoreToggle = async (e: MouseEvent) => {
        e.preventDefault();
        e.stopPropagation();

        if (!auth?.user || isTogglingIgnore) return;

        isTogglingIgnore = true;
        try {
            await toggleIgnoredGame(game.id);
            if (!(await refreshPage())) return;
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'Failed to update ignore list');
        } finally {
            isTogglingIgnore = false;
        }
    };

    const showFooterBadges = $derived(
        game.is_nsfw || Boolean((game as Game).is_on_sale) || game.is_paid || game.has_demo || Boolean(game.status) || Boolean(game.delisted_at),
    );
</script>

<Card
    variant="glass"
    padding="none"
    hover
    class="group relative flex {fixedHeight && !tagsExpanded && !languagesExpanded
        ? 'h-[43rem]'
        : 'h-full'} flex-col overflow-hidden transition-all duration-300 hover:scale-[1.02] hover:shadow-2xl"
>
    {#if auth?.user}
        <Button
            onclick={handleIgnoreToggle}
            disabled={isTogglingIgnore}
            variant="ghost"
            tone={isIgnored ? 'danger' : 'neutral'}
            size="icon-md"
            class="absolute top-2 right-2 z-10 rounded-full bg-white/90 p-2 shadow-lg backdrop-blur-sm transition-all duration-200 hover:scale-110 hover:bg-white dark:bg-gray-800/90 dark:hover:bg-gray-800"
            title={isIgnored ? 'Remove from ignore list' : 'Add to ignore list'}
            aria-label={isIgnored ? 'Remove from ignore list' : 'Add to ignore list'}
        >
            {#if isIgnored}
                <NoSymbolSolidIcon class="h-5 w-5 text-red-600 dark:text-red-400" />
            {:else}
                <NoSymbolIcon class="h-5 w-5 text-gray-600 dark:text-gray-400" />
            {/if}
        </Button>
    {/if}

    <GameImage {game} {thumbnailUrl} aspectClass="aspect-[315/250]" />

    <div class="flex flex-1 flex-col p-4">
        <div class="grid flex-1 auto-rows-min gap-y-3">
            <GameTitle {game} {authorsInlineHtml} />

            <GameMetadata {game} />

            {#if storePlatforms.length > 0}
                <div class="flex flex-wrap items-center gap-2">
                    {#each storePlatforms as storePlatform (storePlatform)}
                        <StorePlatformBadge
                            platform={storePlatform}
                            iconMeta={getStorePlatformIcon(storePlatform)}
                            isActive={props.selectedStorePlatforms?.includes(storePlatform)}
                            onclick={handleStorePlatform}
                        />
                    {/each}
                </div>
            {/if}

            <div class="h-8 border-t border-gray-100 pt-2 dark:border-gray-700/50">
                <div class="flex h-6 flex-nowrap items-center gap-1 overflow-hidden">
                    {#each supportedPlatforms as platform (platform)}
                        {@const isActive = selectedPlatforms?.includes(platform)}
                        <GamePlatformPill {platform} {isActive} iconMeta={getPlatformIcon(platform)} onclick={handlePlatform} />
                    {/each}
                </div>
            </div>

            <GameLanguageSection
                languages={game.supported_languages}
                {selectedLanguages}
                {languagesExpanded}
                setLanguagesExpanded={(value) => (languagesExpanded = value)}
                {handleLanguage}
            />

            <GameTagSection {orderedTags} {selectedTags} {tagsExpanded} setTagsExpanded={(value) => (tagsExpanded = value)} {handleTag} />

            {#if showFooterBadges}
                <div class="flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3 dark:border-gray-700/50">
                    {#if game.delisted_at}
                        <Badge tone="warning" size="sm">Lost media</Badge>
                    {/if}
                    <GameStatusBadge {game} isActive={selectedStatuses?.includes(String(game.status))} onclick={handleStatus} />
                    <GameContentBadge
                        {game}
                        {nsfw}
                        {showPaid}
                        {showDemo}
                        {showSale}
                        onNsfwToggle={handleNsfwToggle}
                        onPaidToggle={handlePaidToggle}
                        onDemoToggle={handleDemoToggle}
                        onSaleToggle={handleSaleToggle}
                    />
                </div>
            {/if}

            {#if !fixedHeight}
                <GameCardUserSection
                    gameId={game.id}
                    gameName={game.name}
                    isPaid={game.is_paid || Boolean(game.delisted_at)}
                    userProgress={game.user_progress?.[0] ?? null}
                    listMemberships={game.user_list_memberships ?? []}
                    privateTags={game.user_private_tags ?? []}
                />
            {/if}
        </div>
    </div>
</Card>
