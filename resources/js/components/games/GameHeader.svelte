<script lang="ts">
    import ArrowUpTrayIcon from '@/components/icons/ArrowUpTray.svelte';
    import AndroidIcon from '@/components/icons/Android.svelte';
    import AppleIcon from '@/components/icons/Apple.svelte';
    import LinuxIcon from '@/components/icons/Linux.svelte';
    import WebIcon from '@/components/icons/Web.svelte';
    import WindowsIcon from '@/components/icons/Windows.svelte';
    import { Link } from '@inertiajs/svelte';
    import LoadingSpinner from '@/components/LoadingSpinner.svelte';
    import EditableGameContent from '@/components/editor/EditableGameContent.svelte';
    import EditableGameName from '@/components/editor/EditableGameName.svelte';
    import GameCardUserSection from '@/components/GameCardUserSection.svelte';
    import PlatformLink from '@/components/game-card/PlatformLink.svelte';
    import { Alert, Badge, Card } from '@/components/ui';
    import { formatDelisted } from '@/utils/delisted';
    import { gameCoverAltText } from '@/utils/imageAltText';

    interface GameHeaderProps {
        game: any;
        isAuthenticated: boolean;
        currentThumbnail: string | null;
        activePlatforms: Record<string, boolean>;
        editPermissions: { canEdit: boolean; hasCustomPage: boolean; isOwner: boolean; isAdmin: boolean };
        previewingVisitorView: boolean;
        visitorName: string;
        visitorDescription: string;
        isUploadingThumbnail: boolean;
        onThumbnailUpload: (file: File) => void;
        onPreviewingVisitorViewChange: (previewing: boolean) => void;
        onViewModeUpdate: (data: {
            view_mode?: 'custom' | 'original';
            effective_name?: string | null;
            effective_description?: string | null;
            effective_screenshots?: unknown[];
        }) => void;
        onNameUpdate: (name: string) => void;
        onContentUpdate: (content: string) => void;
    }

    let {
        game,
        isAuthenticated,
        currentThumbnail,
        activePlatforms,
        editPermissions,
        previewingVisitorView,
        visitorName,
        visitorDescription,
        isUploadingThumbnail,
        onThumbnailUpload,
        onPreviewingVisitorViewChange,
        onViewModeUpdate,
        onNameUpdate,
        onContentUpdate,
    }: GameHeaderProps = $props();

    let editControlsContainer = $state<HTMLElement | undefined>(undefined);

    const storeLinks = $derived.by(() => {
        if (Array.isArray(game.store_links) && game.store_links.length > 0) {
            return game.store_links as Array<{ platform: 'itch_io' | 'steam' | 'other'; url: string }>;
        }
        if (game.primary_url) {
            return [{ platform: (game.platform ?? 'other') as 'itch_io' | 'steam' | 'other', url: game.primary_url as string }];
        }
        return [];
    });

    const hasMultipleStores = $derived((Array.isArray(game.store_platforms) ? game.store_platforms.length : storeLinks.length) > 1);

    const bestPriceStoreLabel = $derived.by(() => {
        if (!hasMultipleStores) return null;
        switch (game.best_price_platform) {
            case 'steam':
                return 'Steam';
            case 'itch_io':
                return 'itch.io';
            default:
                return null;
        }
    });
</script>

<Card padding="lg" class="mb-6">
    <div class="flex flex-col gap-6 md:flex-row">
        {#if game.is_visible && (currentThumbnail || editPermissions.canEdit)}
            <div class="group relative shrink-0">
                {#if currentThumbnail}
                    <img
                        src={currentThumbnail}
                        alt={gameCoverAltText(game.name)}
                        class="max-h-52 max-w-64 rounded-lg {game.platform === 'steam' ? 'object-contain' : 'object-cover'}"
                    />
                {:else}
                    <div
                        class="flex h-36 w-64 items-center justify-center rounded-lg bg-gray-100 text-sm text-gray-600 dark:bg-gray-900 dark:text-gray-400"
                    >
                        No thumbnail
                    </div>
                {/if}
                {#if editPermissions.canEdit}
                    <label
                        class="absolute top-2 right-2 cursor-pointer rounded-full bg-blue-600 p-2 text-white shadow-lg transition-colors focus-within:ring-2 focus-within:ring-blue-500 hover:bg-blue-700"
                    >
                        {#if isUploadingThumbnail}
                            <LoadingSpinner size="sm" currentColor isBusy={false} />
                        {:else}
                            <ArrowUpTrayIcon class="h-4 w-4" />
                        {/if}
                        <input
                            type="file"
                            accept="image/*"
                            class="sr-only"
                            aria-label="Upload thumbnail"
                            disabled={isUploadingThumbnail}
                            onchange={(e) => {
                                const file = (e.target as HTMLInputElement).files?.[0];
                                if (file) {
                                    onThumbnailUpload(file);
                                }
                            }}
                        />
                    </label>
                {/if}
            </div>
        {/if}

        <div class="min-w-0 flex-1">
            <div class="mb-4 flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                <div class="group min-w-0 flex-1">
                    {#if editPermissions.canEdit}
                        <EditableGameName {game} {previewingVisitorView} previewName={visitorName} {onNameUpdate} />
                    {:else}
                        <h1 class="text-3xl font-bold tracking-tight text-gray-900 dark:text-white">{game.effective_name}</h1>
                    {/if}
                </div>
                {#if storeLinks.length > 0 && game.delisted_reason !== 'page_removed'}
                    <div class="flex flex-wrap items-center gap-3">
                        {#each storeLinks as link (link.platform + ':' + link.url)}
                            <PlatformLink url={link.url} platform={link.platform} gameId={game.id} />
                        {/each}
                    </div>
                {/if}
            </div>

            {#if game.delisted_reason}
                <Alert tone="warning" class="mb-3" role="status">
                    {formatDelisted(game.delisted_reason, game.delisted_at)}
                </Alert>
            {/if}

            <div class="mb-3 flex flex-wrap items-center justify-between gap-4">
                <div class="flex flex-wrap items-center gap-3">
                    {#if Object.values(activePlatforms).some(Boolean)}
                        <div class="flex items-center gap-2 text-lg">
                            {#if activePlatforms.windows}<WindowsIcon
                                    class="text-platform-windows h-5 w-5"
                                    aria-hidden={false}
                                    aria-label="Windows"
                                />{/if}
                            {#if activePlatforms.linux}<LinuxIcon class="text-platform-linux h-5 w-5" aria-hidden={false} aria-label="Linux" />{/if}
                            {#if activePlatforms.mac}<AppleIcon class="text-platform-mac h-5 w-5" aria-hidden={false} aria-label="Mac" />{/if}
                            {#if activePlatforms.android}<AndroidIcon
                                    class="text-platform-android h-5 w-5"
                                    aria-hidden={false}
                                    aria-label="Android"
                                />{/if}
                            {#if activePlatforms.web}<WebIcon class="text-platform-web h-5 w-5" aria-hidden={false} aria-label="Web" />{/if}
                        </div>
                    {/if}

                    {#if game.is_nsfw}
                        <Badge tone="danger" size="sm">NSFW</Badge>
                    {/if}
                    {#if game.is_on_sale}
                        <Badge tone="primary" size="sm">
                            Sale{typeof game.discount_percentage === 'number' ? ` -${game.discount_percentage}%` : ''}{bestPriceStoreLabel
                                ? ` on ${bestPriceStoreLabel}`
                                : ''}
                        </Badge>
                    {/if}
                    {#if game.is_paid}
                        <Badge tone="primary" size="sm">
                            {#if game.is_on_sale && game.formatted_current_price && game.formatted_original_price}
                                <span class="mr-1 text-blue-500 line-through dark:text-blue-400">{game.formatted_original_price}</span>
                                {game.formatted_current_price}
                            {:else}
                                {game.formatted_current_price || 'Paid'}
                            {/if}
                            {#if bestPriceStoreLabel && !game.is_on_sale}
                                <span class="ml-1 opacity-80">({bestPriceStoreLabel})</span>
                            {/if}
                        </Badge>
                    {/if}
                    {#if game.has_demo}
                        <Badge tone="success" size="sm">Demo</Badge>
                    {/if}
                </div>
                <div id="edit-controls-container" bind:this={editControlsContainer}></div>
            </div>

            {#if game.authors}
                <div class="mb-3 text-gray-600 dark:text-gray-300">
                    <!-- eslint-disable-next-line svelte/no-at-html-tags -->
                    <div>{@html game.authors}</div>
                </div>
            {/if}

            <div class="group">
                {#if editPermissions.canEdit}
                    <EditableGameContent
                        {game}
                        controlsTarget={editControlsContainer}
                        {previewingVisitorView}
                        previewContent={visitorDescription}
                        onPreviewingVisitorViewChange={(previewing) => {
                            onPreviewingVisitorViewChange(previewing);
                        }}
                        {onViewModeUpdate}
                        {onContentUpdate}
                    />
                {:else if game.is_visible && (game.effective_description || game.full_description || game.description)}
                    <div class="game_description prose max-w-none dark:prose-invert">
                        <!-- eslint-disable-next-line svelte/no-at-html-tags -->
                        {@html game.effective_description || game.full_description || game.description || ''}
                    </div>
                {/if}
            </div>
        </div>
    </div>
    {#if isAuthenticated}
        <div class="mt-4">
            <GameCardUserSection
                gameId={game.id}
                gameName={game.effective_name}
                isPaid={game.is_paid || Boolean(game.delisted_at)}
                userProgress={(game as any).user_progress?.[0] ?? null}
                listMemberships={(game as any).user_list_memberships ?? []}
                privateTags={(game as any).user_private_tags ?? []}
            />
        </div>
    {:else}
        <div class="mt-4 border-t border-gray-200 pt-4 dark:border-gray-700">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="text-sm text-gray-600 dark:text-gray-400">
                    <Link href={route('login')} class="text-blue-600 underline underline-offset-2 dark:text-blue-400">Log in</Link>
                    to track your reading progress
                </div>
            </div>
        </div>
    {/if}
</Card>
