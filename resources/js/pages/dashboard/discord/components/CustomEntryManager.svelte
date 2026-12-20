<script lang="ts">
    import {
        announceCustomEntry,
        createCustomEntry,
        deleteCustomEntry,
        fetchCustomEntries,
        updateCustomEntry,
        type CustomEntry,
        type DiscordChannel,
    } from '@/api/discord';
    import { Badge, Button, Card, Switch } from '@/components/ui';
    import { toast } from '@/utils/toast';
    import ChannelPicker from './ChannelPicker.svelte';

    interface Props {
        serverId: number;
        channels: DiscordChannel[];
        defaultAnnouncementChannelId?: string | null;
    }

    let { serverId, channels, defaultAnnouncementChannelId = null }: Props = $props();

    let entries = $state<CustomEntry[]>([]);
    let loading = $state(true);
    let saving = $state(false);
    let editingId = $state<number | null>(null);
    let announcingId = $state<number | null>(null);
    let announceChannelId = $state<string | null>(null);
    let announceTitle = $state('');
    let announceDescription = $state('');

    let name = $state('');
    let url = $state('');
    let authorName = $state('');
    let description = $state('');
    let thumbnailUrl = $state('');
    let status = $state('In development');
    let contentType = $state<'visual_novel' | 'adjacent' | 'other'>('visual_novel');
    let androidSupport = $state(false);
    let channelId = $state<string | null>(null);
    let abbreviationsText = $state('');
    let tagsText = $state('');

    $effect(() => {
        let active = true;
        (async () => {
            loading = true;
            try {
                const list = await fetchCustomEntries(serverId);
                if (active) entries = list;
            } catch (e) {
                if (active) toast.error(e instanceof Error ? e.message : 'Failed to load custom entries');
            } finally {
                if (active) loading = false;
            }
        })();
        return () => {
            active = false;
        };
    });

    function parseList(raw: string): string[] {
        return raw
            .split(',')
            .map((s) => s.trim())
            .filter(Boolean);
    }

    function resetForm() {
        editingId = null;
        name = '';
        url = '';
        authorName = '';
        description = '';
        thumbnailUrl = '';
        status = 'In development';
        contentType = 'visual_novel';
        androidSupport = false;
        channelId = null;
        abbreviationsText = '';
        tagsText = '';
    }

    function startEdit(entry: CustomEntry) {
        editingId = entry.id;
        name = entry.name;
        url = entry.url;
        authorName = entry.author_name ?? '';
        description = entry.description ?? '';
        thumbnailUrl = entry.thumbnail_url ?? '';
        status = entry.status;
        contentType = entry.content_type;
        androidSupport = entry.has_android_support;
        channelId = entry.channel_id;
        abbreviationsText = (entry.abbreviations ?? []).join(', ');
        tagsText = (entry.discord_tags ?? []).join(', ');
    }

    async function handleSubmit(event: SubmitEvent) {
        event.preventDefault();
        if (!name.trim() || !url.trim()) {
            toast.error('Name and URL are required.');
            return;
        }

        saving = true;
        try {
            const payload = {
                name: name.trim(),
                url: url.trim(),
                author_name: authorName.trim() || null,
                description: description.trim() || null,
                thumbnail_url: thumbnailUrl.trim() || null,
                status,
                content_type: contentType,
                has_android_support: androidSupport,
                channel_id: channelId,
                abbreviations: parseList(abbreviationsText),
                discord_tags: parseList(tagsText),
            };

            if (editingId !== null) {
                const updated = await updateCustomEntry(serverId, editingId, payload);
                entries = entries.map((item) => (item.id === updated.id ? updated : item)).sort((a, b) => a.name.localeCompare(b.name));
                toast.success('Custom entry updated');
            } else {
                const created = await createCustomEntry(serverId, payload);
                entries = [...entries, created].sort((a, b) => a.name.localeCompare(b.name));
                toast.success('Custom entry created');
            }
            resetForm();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : 'Failed to save custom entry');
        } finally {
            saving = false;
        }
    }

    async function handleDelete(entry: CustomEntry) {
        if (!window.confirm(`Delete custom entry "${entry.name}" and remove its Discord catalog message?`)) {
            return;
        }
        try {
            await deleteCustomEntry(serverId, entry.id);
            entries = entries.filter((item) => item.id !== entry.id);
            if (editingId === entry.id) resetForm();
            toast.success('Custom entry deleted');
        } catch (e) {
            toast.error(e instanceof Error ? e.message : 'Failed to delete custom entry');
        }
    }

    function openAnnounce(entry: CustomEntry) {
        announcingId = entry.id;
        announceChannelId = defaultAnnouncementChannelId ?? entry.channel_id ?? channels[0]?.id ?? null;
        announceTitle = `${entry.name} : New Update`;
        announceDescription = '';
    }

    async function submitAnnounce(entry: CustomEntry) {
        if (!announceChannelId) {
            toast.error('Select a channel for the announcement.');
            return;
        }
        saving = true;
        try {
            const message = await announceCustomEntry(serverId, entry.id, {
                channel_id: announceChannelId,
                title: announceTitle.trim() || undefined,
                description: announceDescription.trim() || undefined,
            });
            toast.success(message);
            announcingId = null;
        } catch (e) {
            toast.error(e instanceof Error ? e.message : 'Failed to queue announcement');
        } finally {
            saving = false;
        }
    }

    function channelLabel(id: string | null): string {
        if (!id) return 'Unassigned';
        const match = channels.find((c) => c.id === id);
        return match ? `#${match.name}` : id;
    }
</script>

<div class="space-y-6">
    <Card variant="glass" padding="lg">
        <div class="mb-4 flex items-center justify-between">
            <div>
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">
                    {editingId !== null ? 'Edit Custom Entry' : 'Add Custom Entry'}
                </h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    Manage server-only catalog entries not hosted on FVN.li (e.g. Patreon exclusives, adjacent games, or external novels).
                </p>
            </div>
            {#if editingId !== null}
                <Button type="button" variant="outline" size="sm" onclick={resetForm}>Cancel Edit</Button>
            {/if}
        </div>

        <form onsubmit={handleSubmit} class="space-y-4">
            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label for="ce-name" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Name</label>
                    <input
                        id="ce-name"
                        type="text"
                        required
                        bind:value={name}
                        class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    />
                </div>
                <div>
                    <label for="ce-url" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Primary URL</label>
                    <input
                        id="ce-url"
                        type="url"
                        required
                        bind:value={url}
                        placeholder="https://..."
                        class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    />
                </div>
            </div>

            <div class="grid gap-4 md:grid-cols-3">
                <div>
                    <label for="ce-author" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Author</label>
                    <input
                        id="ce-author"
                        type="text"
                        bind:value={authorName}
                        class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    />
                </div>
                <div>
                    <label for="ce-status" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Status</label>
                    <select
                        id="ce-status"
                        bind:value={status}
                        class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    >
                        <option value="In development">In development</option>
                        <option value="Completed">Completed</option>
                        <option value="On hold">On hold</option>
                        <option value="Canceled">Canceled</option>
                        <option value="Undetermined">Undetermined</option>
                    </select>
                </div>
                <div>
                    <label for="ce-type" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Category</label>
                    <select
                        id="ce-type"
                        bind:value={contentType}
                        class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    >
                        <option value="visual_novel">Visual Novel</option>
                        <option value="adjacent">Adjacent Game</option>
                        <option value="other">Other Novel</option>
                    </select>
                </div>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label for="ce-channel" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Catalog Channel</label>
                    <div class="mt-1">
                        <ChannelPicker
                            id="ce-channel"
                            items={channels}
                            value={channelId}
                            placeholder="Select a catalog channel..."
                            searchPlaceholder="Type to filter channels..."
                            emptyLabel="No channels found"
                            allowNone
                            noneLabel="Unassigned"
                            onselect={(id) => (channelId = id)}
                        />
                    </div>
                </div>
                <div>
                    <label for="ce-thumb" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Thumbnail URL</label>
                    <input
                        id="ce-thumb"
                        type="url"
                        bind:value={thumbnailUrl}
                        placeholder="https://..."
                        class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    />
                </div>
            </div>

            <div>
                <label for="ce-desc" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Description</label>
                <textarea
                    id="ce-desc"
                    rows="2"
                    bind:value={description}
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                ></textarea>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label for="ce-abbr" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Abbreviations (comma-separated)</label>
                    <input
                        id="ce-abbr"
                        type="text"
                        bind:value={abbreviationsText}
                        placeholder="KC, Kemo"
                        class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    />
                </div>
                <div>
                    <label for="ce-tags" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Discord Tags (comma-separated)</label>
                    <input
                        id="ce-tags"
                        type="text"
                        bind:value={tagsText}
                        placeholder="RPG, Fantasy"
                        class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    />
                </div>
            </div>

            <div class="flex items-center justify-between pt-2">
                <div class="flex items-center gap-3">
                    <Switch checked={androidSupport} ariaLabel="Android support" onchange={() => (androidSupport = !androidSupport)} />
                    <span class="text-sm text-gray-700 dark:text-gray-300">Android Support</span>
                </div>
                <Button type="submit" disabled={saving}>
                    {saving ? 'Saving...' : editingId !== null ? 'Save Changes' : 'Add Custom Entry'}
                </Button>
            </div>
        </form>
    </Card>

    <Card variant="glass" padding="lg">
        <h2 class="mb-4 text-lg font-semibold text-gray-900 dark:text-white">Custom Entries ({entries.length})</h2>
        {#if loading}
            <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">Loading custom entries...</p>
        {:else if entries.length === 0}
            <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">No custom entries configured for this server yet.</p>
        {:else}
            <div class="divide-y divide-gray-200 dark:divide-gray-700">
                {#each entries as entry (entry.id)}
                    <div class="py-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <a
                                        href={entry.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="font-medium text-indigo-600 hover:underline dark:text-indigo-400"
                                    >
                                        {entry.name}
                                    </a>
                                    <Badge tone="neutral" size="sm">{entry.content_type.replace('_', ' ')}</Badge>
                                    <Badge tone="neutral" size="sm">{entry.status}</Badge>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{channelLabel(entry.channel_id)}</span>
                                </div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    {#if entry.author_name}by {entry.author_name} •
                                    {/if}
                                    👍 {entry.likes ?? 0} / 👎 {entry.dislikes ?? 0}
                                    {#if entry.abbreviations?.length}
                                        • Aliases: {entry.abbreviations.join(', ')}{/if}
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <Button type="button" variant="outline" size="sm" onclick={() => openAnnounce(entry)}>Announce Update</Button>
                                <Button type="button" variant="outline" size="sm" onclick={() => startEdit(entry)}>Edit</Button>
                                <Button type="button" tone="danger" variant="outline" size="sm" onclick={() => handleDelete(entry)}>Delete</Button>
                            </div>
                        </div>

                        {#if announcingId === entry.id}
                            <div
                                class="mt-3 space-y-3 rounded-lg border border-indigo-200 bg-indigo-50/40 p-3 dark:border-indigo-800 dark:bg-indigo-950/30"
                            >
                                <div class="text-sm font-medium text-gray-900 dark:text-white">Queue Manual Update Announcement</div>
                                <div class="grid gap-3 md:grid-cols-2">
                                    <div>
                                        <label for={`ann-ch-${entry.id}`} class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                            Channel
                                        </label>
                                        <div class="mt-1">
                                            <ChannelPicker
                                                id={`ann-ch-${entry.id}`}
                                                items={channels}
                                                value={announceChannelId}
                                                placeholder="Select channel..."
                                                searchPlaceholder="Filter channels..."
                                                emptyLabel="No channels"
                                                onselect={(id) => (announceChannelId = id)}
                                            />
                                        </div>
                                    </div>
                                    <div>
                                        <label for={`ann-title-${entry.id}`} class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                            Title
                                        </label>
                                        <input
                                            id={`ann-title-${entry.id}`}
                                            type="text"
                                            bind:value={announceTitle}
                                            class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                        />
                                    </div>
                                </div>
                                <div>
                                    <label for={`ann-desc-${entry.id}`} class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                        Announcement Description
                                    </label>
                                    <textarea
                                        id={`ann-desc-${entry.id}`}
                                        rows="2"
                                        bind:value={announceDescription}
                                        placeholder="Summary of the new update..."
                                        class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                    ></textarea>
                                </div>
                                <div class="flex justify-end gap-2">
                                    <Button type="button" variant="outline" size="sm" onclick={() => (announcingId = null)}>Cancel</Button>
                                    <Button type="button" size="sm" disabled={saving} onclick={() => submitAnnounce(entry)}>
                                        Queue Announcement
                                    </Button>
                                </div>
                            </div>
                        {/if}
                    </div>
                {/each}
            </div>
        {/if}
    </Card>
</div>
