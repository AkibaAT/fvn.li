<script lang="ts">
    import { formatLocalDate, formatCalendarDate } from '@/utils/date-formatting';
    import ChevronRightIcon from '@/components/icons/ChevronRight.svelte';
    import StarIcon from '@/components/icons/Star.svelte';
    import type { Attachment } from 'svelte/attachments';
    import { Link } from '@inertiajs/svelte';
    import DragHandle from '@/components/drag-drop/DragHandle.svelte';
    import PrivateGameTags from '@/components/PrivateGameTags.svelte';
    import PrivateTagChips from '@/components/PrivateTagChips.svelte';
    import { Badge, Button, Card, Switch } from '@/components/ui';
    import { canReceiveUpdates, formatDelisted, type DelistedReason } from '@/utils/delisted';
    import type { PrivateTagRef } from '@/types';

    interface GameVersion {
        id: number;
        version: string;
        published_at: string;
    }
    interface GameRating {
        id: number;
        game_id: number;
        user_id: number;
        rating: number;
        is_reviewed: boolean;
    }
    interface Game {
        id: number;
        name: string;
        effective_name: string;
        slug: string;
        thumb_url?: string;
        optimized_thumbnails?: { default?: { path: string } } | null;
        is_nsfw: boolean;
        is_paid: boolean;
        has_demo: boolean;
        is_on_sale: boolean;
        min_price?: number;
        latest_version?: GameVersion;
        game_versions?: GameVersion[];
        user_progress?: UserGameProgress[];
        ratings?: GameRating[];
        platform?: 'itch_io' | 'steam' | 'other';
        delisted_at?: string | null;
        delisted_reason?: DelistedReason | null;
        user_private_tags?: PrivateTagRef[];
    }
    interface UserGameProgress {
        id: number;
        user_id: number;
        game_id: number;
        game_version_id?: number;
        personal_notes?: string;
        started_at?: string;
        completed_at?: string;
        game_version?: GameVersion;
        is_receiving_updates?: boolean;
    }
    interface VnListEntry {
        id: number;
        game: Game;
        sort_order: number;
        notes?: string;
        private_notes?: string;
        started_at?: string;
        completed_at?: string;
        user_progress?: UserGameProgress;
        personal_notes?: string;
        game_version_id?: number;
        game_version?: GameVersion;
    }
    interface AvailableList {
        id: number;
        name: string;
        type: string;
    }
    interface EntryFormData {
        game_version_id: string;
        personal_notes: string;
        private_notes: string;
        started_at: string;
        completed_at: string;
        target_list_id: string;
    }
    interface ListEntryCardProps {
        entry: VnListEntry;
        handleAttachment?: Attachment<HTMLElement> | null;
        isOwner: boolean;
        canReorder?: boolean;
        privateTags?: PrivateTagRef[];
        onPrivateTagsChange?: (gameId: number, tags: PrivateTagRef[]) => void;
        isDesktopViewport: boolean;
        vnListType: string;
        availableListsForMove: AvailableList[];
        versionHasCharacterStats: Record<number, boolean>;
        editingEntryId: number | null;
        movingEntryId: number | null;
        entryFormData: EntryFormData;
        entryFormLoading: boolean;
        getOptimizedThumbnail: (game: Game) => string;
        onCompareVersions: (gameId: number, fromVersionId: number, toVersionId: number) => void;
        onRemove: (entryId: number) => void;
        onStartEditing: (entry: VnListEntry) => void;
        onCancelEditing: () => void;
        onSaveEntry: (entryId: number) => void;
        onStartMoving: (entry: VnListEntry) => void;
        onCancelMoving: () => void;
        onMoveEntry: (entryId: number) => void;
        onToggleNotification: (game: Game, newStatus: boolean) => void;
    }

    let {
        entry,
        handleAttachment = null,
        isOwner,
        canReorder = true,
        privateTags = [],
        onPrivateTagsChange,
        isDesktopViewport,
        vnListType,
        availableListsForMove,
        versionHasCharacterStats,
        editingEntryId,
        movingEntryId,
        entryFormData,
        entryFormLoading,
        getOptimizedThumbnail,
        onCompareVersions,
        onRemove,
        onStartEditing,
        onCancelEditing,
        onSaveEntry,
        onStartMoving,
        onCancelMoving,
        onMoveEntry,
        onToggleNotification,
    }: ListEntryCardProps = $props();

    const game = $derived(entry.game);
    const userProgress = $derived(game.user_progress?.[0] || entry.user_progress);
    const currentVersion = $derived(userProgress?.game_version || entry.game_version || null);
    const hasUpdate = $derived(game.latest_version && currentVersion && game.latest_version.id !== currentVersion.id);
    const isEditing = $derived(editingEntryId === entry.id);
    const isMoving = $derived(movingEntryId === entry.id);
    const moveLists = $derived(availableListsForMove);
</script>

<Card padding="none" class="md:rounded-lg lg:rounded-none">
    <div class="hidden items-center p-3 pr-5 lg:flex">
        {#if isOwner && canReorder}
            <div class="mr-3 flex w-8 shrink-0">
                <DragHandle size="md" class="drag-handle" attachment={isDesktopViewport ? (handleAttachment ?? undefined) : undefined} />
            </div>
        {:else}
            <div class="w-8 shrink-0"></div>
        {/if}

        <div class="mr-3 w-20 shrink-0">
            <Link href={route('games.show', game.slug)}>
                <img src={getOptimizedThumbnail(game)} alt={game.effective_name} class="h-16 w-16 rounded object-cover" loading="lazy" />
            </Link>
        </div>

        <div class="flex-grow">
            <div class="flex flex-wrap items-center gap-2">
                <Link href={route('games.show', game.slug)} class="font-medium break-words text-blue-600 hover:underline dark:text-blue-400">
                    {game.effective_name}
                </Link>
                {#if game.delisted_reason}
                    <span class="inline-flex" title={formatDelisted(game.delisted_reason, game.delisted_at)}>
                        <Badge tone="neutral" size="sm">Lost</Badge>
                    </span>
                {/if}
                {#if game.ratings && game.ratings.length > 0}
                    <Link
                        href={route('reviews.show', game.ratings[0].id)}
                        class="inline-flex items-center gap-0.5 rounded bg-yellow-100 px-1.5 py-0.5 text-xs font-medium text-yellow-800 hover:bg-yellow-200 dark:bg-yellow-900 dark:text-yellow-200 dark:hover:bg-yellow-800"
                        title={game.ratings[0].is_reviewed ? 'View review' : 'View rating'}
                    >
                        <StarIcon class="h-3 w-3 fill-current" />
                        {game.ratings[0].rating}
                    </Link>
                {/if}
            </div>
            {#if isOwner}
                <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
                    <PrivateTagChips tags={privateTags} />
                    <span class="text-xs">
                        <PrivateGameTags gameId={game.id} assigned={privateTags} onChange={(next) => onPrivateTagsChange?.(game.id, next)} />
                    </span>
                </div>
            {/if}
            {#if userProgress?.personal_notes || entry.personal_notes || entry.notes}
                <div class="max-w-md truncate text-xs italic">
                    <span class="text-gray-500 dark:text-gray-400">Public:</span> "{userProgress?.personal_notes ||
                        entry.personal_notes ||
                        entry.notes}"
                </div>
            {/if}
            {#if isOwner && entry.private_notes}
                <div class="mt-1 max-w-md truncate text-xs italic">
                    <span class="text-blue-500 dark:text-blue-400">Private:</span> "{entry.private_notes}"
                </div>
            {/if}
        </div>

        <div class="w-52">
            {#if currentVersion}
                <div class="border-l-4 pl-3 {hasUpdate ? 'border-yellow-500' : 'border-transparent'}">
                    v{currentVersion.version}
                    <span class="text-gray-400">({formatLocalDate(currentVersion.published_at)})</span>
                    {#if hasUpdate}
                        <div class="mt-1 text-xs text-yellow-600 dark:text-yellow-400">
                            Latest: v{game.latest_version?.version}
                            <span class="text-gray-400">({formatLocalDate(game.latest_version?.published_at)})</span>
                        </div>
                        {#if game.latest_version && currentVersion && versionHasCharacterStats[currentVersion.id]}
                            <Button
                                type="button"
                                variant="link"
                                tone="primary"
                                size="xs"
                                class="mt-1"
                                onclick={() => onCompareVersions(game.id, currentVersion.id, game.latest_version!.id)}
                            >
                                <ChevronRightIcon class="mr-1 h-3 w-3" />
                                Compare changes
                            </Button>
                        {/if}
                    {/if}
                </div>
            {:else}
                <span class="text-xs text-gray-500 dark:text-gray-400">Not started</span>
            {/if}
        </div>

        <div class="w-30 text-sm">
            {userProgress?.started_at || entry.started_at ? formatCalendarDate(userProgress?.started_at || entry.started_at!) : '-'}
        </div>

        {#if vnListType === 'custom' || vnListType === 'completed'}
            <div class="w-28 text-sm">
                {userProgress?.completed_at || entry.completed_at ? formatCalendarDate(userProgress?.completed_at || entry.completed_at!) : '-'}
            </div>
        {/if}

        {#if isOwner}
            <div class="w-20 space-y-2 text-sm">
                <Button
                    type="button"
                    variant="link"
                    tone="primary"
                    onclick={() => {
                        if (isEditing) {
                            onCancelEditing();
                        } else {
                            onStartEditing(entry);
                        }
                    }}
                    class="block w-full cursor-pointer text-left text-blue-600 hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
                >
                    {isEditing ? 'Cancel' : 'Edit'}
                </Button>
                {#if moveLists.length > 0}
                    <Button
                        type="button"
                        variant="link"
                        tone="warning"
                        onclick={() => {
                            if (isMoving) {
                                onCancelMoving();
                            } else {
                                onStartMoving(entry);
                            }
                        }}
                        class="block w-full cursor-pointer text-left text-yellow-600 hover:text-yellow-800 dark:text-yellow-400 dark:hover:text-yellow-300"
                    >
                        {isMoving ? 'Cancel' : 'Move'}
                    </Button>
                {/if}
                <Button
                    type="button"
                    variant="link"
                    tone="danger"
                    onclick={() => onRemove(entry.id)}
                    class="block w-full cursor-pointer text-left text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300"
                >
                    Remove
                </Button>
            </div>

            {#if canReceiveUpdates(game)}
                <div class="w-30 pr-1">
                    <Switch
                        checked={userProgress?.is_receiving_updates || false}
                        onchange={() => onToggleNotification(game, !(userProgress?.is_receiving_updates || false))}
                        ariaLabel={userProgress?.is_receiving_updates ? 'Turn off notifications' : 'Turn on notifications'}
                    />
                </div>
            {:else}
                <div class="w-30 pr-1"></div>
            {/if}
        {/if}
    </div>

    <div class="relative flex p-4 lg:hidden">
        {#if isOwner && canReorder}
            <div class="absolute top-1/2 -left-1 flex -translate-y-1/2 items-center">
                <DragHandle
                    size="sm"
                    class="drag-handle rounded-r-md bg-gray-100 hover:bg-gray-200 dark:bg-gray-700 dark:hover:bg-gray-600"
                    attachment={!isDesktopViewport ? (handleAttachment ?? undefined) : undefined}
                />
            </div>
        {/if}

        <div class="{isOwner && canReorder ? 'pl-5' : ''} flex gap-4">
            <Link href={route('games.show', game.slug)}>
                <img
                    src={getOptimizedThumbnail(game)}
                    alt={game.effective_name}
                    class="{game.platform === 'steam' ? 'object-contain' : 'object-cover'} h-32 w-32 rounded"
                    loading="lazy"
                />
            </Link>

            <div class="flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    <Link href={route('games.show', game.slug)} class="text-lg font-medium text-blue-600 hover:underline dark:text-blue-400">
                        {game.effective_name}
                    </Link>
                    {#if game.delisted_reason}
                        <span class="inline-flex" title={formatDelisted(game.delisted_reason, game.delisted_at)}>
                            <Badge tone="neutral" size="sm">Lost</Badge>
                        </span>
                    {/if}
                    {#if game.ratings && game.ratings.length > 0}
                        <Link
                            href={route('reviews.show', game.ratings[0].id)}
                            class="inline-flex items-center gap-0.5 rounded bg-yellow-100 px-1.5 py-0.5 text-xs font-medium text-yellow-800 hover:bg-yellow-200 dark:bg-yellow-900 dark:text-yellow-200 dark:hover:bg-yellow-800"
                            title={game.ratings[0].is_reviewed ? 'View review' : 'View rating'}
                        >
                            <StarIcon class="h-3 w-3 fill-current" />
                            {game.ratings[0].rating}
                        </Link>
                    {/if}
                </div>

                {#if isOwner}
                    <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1">
                        <PrivateTagChips tags={privateTags} />
                        <span class="text-xs">
                            <PrivateGameTags gameId={game.id} assigned={privateTags} onChange={(next) => onPrivateTagsChange?.(game.id, next)} />
                        </span>
                    </div>
                {/if}

                <div class="mt-2 flex items-center gap-2">
                    {#if currentVersion}
                        <span
                            class="mb-1 rounded-full px-2 py-1 text-xs {hasUpdate
                                ? 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/50 dark:text-yellow-300'
                                : 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300'}"
                        >
                            v{currentVersion.version}
                        </span>
                    {/if}
                </div>

                <div class="text-sm">
                    <div>
                        <span>Started:</span>
                        <span class="ml-1">
                            {userProgress?.started_at || entry.started_at
                                ? formatCalendarDate(userProgress?.started_at || entry.started_at!)
                                : 'Not started'}
                        </span>
                    </div>
                    {#if vnListType === 'custom' || vnListType === 'completed'}
                        <div>
                            <span>Completed:</span>
                            <span class="ml-1">
                                {userProgress?.completed_at || entry.completed_at
                                    ? formatCalendarDate(userProgress?.completed_at || entry.completed_at!)
                                    : '-'}
                            </span>
                        </div>
                    {/if}
                    {#if hasUpdate}
                        <div class="mt-1 text-xs text-yellow-600 dark:text-yellow-400">
                            Latest: v{game.latest_version?.version}
                            <span class="ml-1 text-gray-400">({formatLocalDate(game.latest_version?.published_at)})</span>
                            {#if game.latest_version && currentVersion && versionHasCharacterStats[currentVersion.id]}
                                <Button
                                    type="button"
                                    variant="link"
                                    tone="primary"
                                    size="xs"
                                    class="ml-2"
                                    onclick={() => onCompareVersions(game.id, currentVersion.id, game.latest_version!.id)}
                                >
                                    <ChevronRightIcon class="mr-1 h-3 w-3" />
                                    Compare changes
                                </Button>
                            {/if}
                        </div>
                    {/if}

                    {#if userProgress?.personal_notes || entry.personal_notes || entry.notes}
                        <div class="mt-1 truncate text-xs italic">
                            <span class="text-gray-500 dark:text-gray-400">Public:</span> "{userProgress?.personal_notes ||
                                entry.personal_notes ||
                                entry.notes}"
                        </div>
                    {/if}
                    {#if isOwner && entry.private_notes}
                        <div class="mt-1 truncate text-xs italic">
                            <span class="text-blue-500 dark:text-blue-400">Private:</span> "{entry.private_notes}"
                        </div>
                    {/if}
                </div>

                {#if isOwner}
                    <div class="mt-3 flex flex-col gap-3">
                        <div class="flex space-x-2 text-sm">
                            <Button
                                type="button"
                                variant="link"
                                tone="primary"
                                onclick={() => {
                                    if (isEditing) {
                                        onCancelEditing();
                                    } else {
                                        onStartEditing(entry);
                                    }
                                }}
                                class="cursor-pointer text-blue-600 hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
                            >
                                {isEditing ? 'Cancel' : 'Edit'}
                            </Button>
                            {#if moveLists.length > 0}
                                <Button
                                    type="button"
                                    variant="link"
                                    tone="warning"
                                    onclick={() => {
                                        if (isMoving) {
                                            onCancelMoving();
                                        } else {
                                            onStartMoving(entry);
                                        }
                                    }}
                                    class="cursor-pointer text-yellow-600 hover:text-yellow-800 dark:text-yellow-400 dark:hover:text-yellow-300"
                                >
                                    {isMoving ? 'Cancel' : 'Move'}
                                </Button>
                            {/if}
                            <Button
                                type="button"
                                variant="link"
                                tone="danger"
                                onclick={() => onRemove(entry.id)}
                                class="cursor-pointer text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300"
                            >
                                Remove
                            </Button>
                        </div>

                        <div class="h-px bg-gray-200 dark:bg-gray-700"></div>

                        {#if canReceiveUpdates(game)}
                            <div class="flex items-center justify-start gap-3">
                                <span class="text-sm font-medium text-gray-700 dark:text-gray-300">Notifications</span>
                                <Switch
                                    checked={userProgress?.is_receiving_updates || false}
                                    onchange={() => onToggleNotification(game, !(userProgress?.is_receiving_updates || false))}
                                    ariaLabel={userProgress?.is_receiving_updates ? 'Turn off notifications' : 'Turn on notifications'}
                                />
                            </div>
                        {/if}
                    </div>
                {/if}
            </div>
        </div>
    </div>

    {#if isEditing && isOwner}
        <div class="border-t border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-700">
            <div class="space-y-4">
                <div
                    class="grid grid-cols-1 gap-4 {vnListType === 'custom' || vnListType === 'completed'
                        ? 'md:grid-cols-2 lg:grid-cols-3'
                        : 'md:grid-cols-2 lg:grid-cols-2'}"
                >
                    <div>
                        <label for="entry-version" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Last Read Version</label>
                        <select
                            id="entry-version"
                            bind:value={entryFormData.game_version_id}
                            class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                        >
                            <option value="">Not started</option>
                            {#each game.game_versions || [] as version (version.id)}
                                <option value={String(version.id)}>{version.version} ({formatLocalDate(version.published_at)})</option>
                            {/each}
                        </select>
                    </div>
                    <div>
                        <label for="entry-started-at" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Started At</label>
                        <input
                            id="entry-started-at"
                            type="date"
                            bind:value={entryFormData.started_at}
                            class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                        />
                    </div>
                    {#if vnListType === 'custom' || vnListType === 'completed'}
                        <div>
                            <label for="entry-completed-at" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Completed At</label>
                            <input
                                id="entry-completed-at"
                                type="date"
                                bind:value={entryFormData.completed_at}
                                class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                            />
                        </div>
                    {/if}
                </div>

                <div>
                    <label for="entry-public-notes" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Public Notes</label>
                    <textarea
                        id="entry-public-notes"
                        bind:value={entryFormData.personal_notes}
                        rows={4}
                        class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                    ></textarea>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">These notes will be visible to anyone who can see this list.</p>
                </div>

                <div>
                    <label for="entry-private-notes" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Private Notes</label>
                    <textarea
                        id="entry-private-notes"
                        bind:value={entryFormData.private_notes}
                        rows={4}
                        class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                    ></textarea>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">These notes will only be visible to you, even if the list is public.</p>
                </div>

                <div class="flex justify-end space-x-2">
                    <Button
                        type="button"
                        variant="outline"
                        tone="neutral"
                        size="sm"
                        onclick={() => {
                            onCancelEditing();
                        }}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        variant="solid"
                        tone="primary"
                        size="sm"
                        onclick={() => onSaveEntry(entry.id)}
                        disabled={entryFormLoading}
                        loading={entryFormLoading}
                    >
                        Save Changes
                    </Button>
                </div>
            </div>
        </div>
    {/if}

    {#if isMoving && isOwner && moveLists.length > 0}
        <div class="border-t border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-700">
            <div class="space-y-4">
                <div>
                    <label for="entry-target-list" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Target List</label>
                    <select
                        id="entry-target-list"
                        bind:value={entryFormData.target_list_id}
                        class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                    >
                        <option value="">Select a list...</option>
                        {#each moveLists as list (list.id)}
                            <option value={list.id}>{list.name} ({list.type.replace(/_/g, ' ').replace(/\b\w/g, (l) => l.toUpperCase())})</option>
                        {/each}
                    </select>
                </div>

                <div class="flex justify-end space-x-2">
                    <Button
                        type="button"
                        variant="outline"
                        tone="neutral"
                        size="sm"
                        onclick={() => {
                            onCancelMoving();
                        }}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        variant="solid"
                        tone="warning"
                        size="sm"
                        onclick={() => onMoveEntry(entry.id)}
                        disabled={entryFormLoading || !entryFormData.target_list_id}
                        loading={entryFormLoading}
                    >
                        Move to List
                    </Button>
                </div>
            </div>
        </div>
    {/if}
</Card>
