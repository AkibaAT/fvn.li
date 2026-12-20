<script lang="ts">
    import { formatLocalDateTime } from '@/utils/date-formatting';
    import SeoHead from '@/components/seo/SeoHead.svelte';
    import CheckIcon from '@/components/icons/Check.svelte';
    import {
        fetchDiscordServer,
        fetchDiscordServerChannels,
        fetchDiscordServerRoles,
        fetchRuleMetadata,
        rebuildDiscordCatalog,
        sendTestNotification as sendTestNotificationRequest,
        updateDiscordServerConfig,
        type DiscordChannel,
        type DiscordRole,
        type DiscordServer,
        type GameOverride,
        type RoutingRule,
        type RuleFieldMetadata,
        type ServerConfig,
    } from '@/api/discord';
    import LoadingSpinner from '@/components/LoadingSpinner.svelte';
    import { toast } from '@/utils/toast';
    import RuleBuilder from './components/RuleBuilder.svelte';
    import EmbedEditor from './components/EmbedEditor.svelte';
    import VnOverrideManager from './components/VnOverrideManager.svelte';
    import CustomEntryManager from './components/CustomEntryManager.svelte';
    import PageHeader from '@/components/layout/PageHeader.svelte';
    import { Alert, Badge, Button, Card, Switch } from '@/components/ui';
    import type { BadgeTone } from '@/components/ui/Badge.svelte';
    import ChannelPicker from './components/ChannelPicker.svelte';
    import { page, router } from '@inertiajs/svelte';
    import { SvelteURL } from 'svelte/reactivity';

    interface Props {
        server: number;
    }

    let { server: serverId }: Props = $props();

    type Tab = 'general' | 'routing' | 'ignored' | 'overrides' | 'custom' | 'embeds' | 'history';
    const activeTab = $derived.by(() => {
        const tab = new SvelteURL(page.url, 'http://localhost').searchParams.get('tab');
        return tabs.find((item) => item.id === tab)?.id ?? 'general';
    });

    function setTab(tab: Tab) {
        if (tab === activeTab) return;
        const url = new SvelteURL(window.location.href);
        if (tab === 'general') url.searchParams.delete('tab');
        else url.searchParams.set('tab', tab);
        router.push({ url: `${url.pathname}${url.search}${url.hash}`, preserveState: true, preserveScroll: true });
    }

    let server = $state<DiscordServer | null>(null);
    let channels = $state<DiscordChannel[]>([]);
    let roles = $state<DiscordRole[]>([]);
    let loading = $state(true);
    let error = $state<string | null>(null);
    let pendingSaves = $state(0);
    let embedJsonValid = $state({ new_game: true, update: true });
    let savedConfig: ServerConfig;
    const pendingConfigSaves: Partial<ServerConfig>[] = [];
    const saving = $derived(pendingSaves > 0);
    let sendingTest = $state(false);
    let rebuildingCatalog = $state(false);
    let ruleFieldMetadata = $state<Record<string, RuleFieldMetadata>>({});

    let config = $state<ServerConfig>({
        notification_channel_id: null,
        notification_format: 'compact',
        custom_template: null,
        include_game_description: false,
        include_thumbnail: true,
        include_ratings: false,
        ping_role_id: null,
        routing_rules: [],
        new_game_embed: null,
        update_embed: null,
        subscription_mode: 'subscribed',
        approval_channel_id: null,
        is_update_approval_required: false,
        is_stats_wait_required: true,
        is_no_text_update_auto_dismissed: false,
        update_cooldown_days: 0,
        is_update_crosspost_enabled: false,
        has_catalog_buttons: false,
        edit_request_channel_id: null,
        add_request_channel_id: null,
        moderator_role_id: null,
    });

    let overrides = $state<GameOverride[]>([]);

    $effect(() => {
        let active = true;
        (async () => {
            loading = true;
            error = null;
            try {
                const data = await fetchDiscordServer(serverId);
                if (!active) return;
                server = data;
                if (data.config) {
                    config = { ...config, ...data.config };
                }
                savedConfig = $state.snapshot(config);
                overrides = data.game_overrides || [];
            } catch (e) {
                if (active) error = e instanceof Error ? e.message : 'Failed to load server configuration';
            } finally {
                if (active) loading = false;
            }
        })();
        return () => {
            active = false;
        };
    });

    $effect(() => {
        if (!server) return;
        (async () => {
            try {
                channels = await fetchDiscordServerChannels(serverId);
            } catch {
                channels = server?.available_channels || [];
            }
        })();
    });

    $effect(() => {
        if (!server) return;
        (async () => {
            try {
                roles = await fetchDiscordServerRoles(serverId);
            } catch {
                roles = [];
            }
        })();
    });

    $effect(() => {
        (async () => {
            try {
                ruleFieldMetadata = await fetchRuleMetadata();
            } catch {
                ruleFieldMetadata = {};
            }
        })();
    });

    async function saveConfig(partial?: Partial<ServerConfig>) {
        if (!server) return;
        if (!partial && (!embedJsonValid.new_game || !embedJsonValid.update)) {
            toast.error('Fix the embed JSON before saving.');
            return;
        }
        const payload = $state.snapshot(partial ?? config);
        pendingConfigSaves.push(payload);
        pendingSaves += 1;
        config = { ...config, ...payload };
        try {
            await updateDiscordServerConfig(serverId, payload);
            savedConfig = { ...savedConfig, ...payload };
            toast.success('Configuration saved');
            return true;
        } catch (e) {
            toast.error(e instanceof Error ? e.message : 'Failed to save configuration');
            return false;
        } finally {
            pendingConfigSaves.splice(pendingConfigSaves.indexOf(payload), 1);
            config = Object.assign({}, savedConfig, ...pendingConfigSaves);
            pendingSaves -= 1;
        }
    }

    const hasNotificationTarget = $derived(
        Boolean(config.notification_channel_id) ||
            config.routing_rules.some((rule) => rule.enabled && rule.action.type === 'route' && Boolean(rule.action.channel_id)),
    );

    async function sendTestNotification() {
        if (!server || !hasNotificationTarget) return;

        sendingTest = true;
        try {
            const message = await sendTestNotificationRequest(serverId);
            toast.success(message);
        } catch (e) {
            toast.error(e instanceof Error ? e.message : 'Failed to queue test notification');
        } finally {
            sendingTest = false;
        }
    }

    async function triggerCatalogRebuild() {
        if (!server) return;
        if (!window.confirm('Queue catalog posts for all routable games and custom entries on this server?')) {
            return;
        }

        rebuildingCatalog = true;
        try {
            const result = await rebuildDiscordCatalog(serverId);
            toast.success(result.message);
        } catch (e) {
            toast.error(e instanceof Error ? e.message : 'Failed to queue catalog rebuild');
        } finally {
            rebuildingCatalog = false;
        }
    }

    function handleRulesChange(rules: RoutingRule[]) {
        saveConfig({ routing_rules: rules } as Partial<ServerConfig>);
    }

    function handleOverridesChange(newOverrides: GameOverride[]) {
        overrides = newOverrides;
    }

    function handleNewGameEmbedChange(template: Record<string, unknown>) {
        return saveConfig({ new_game_embed: template } as Partial<ServerConfig>);
    }

    function handleUpdateEmbedChange(template: Record<string, unknown>) {
        return saveConfig({ update_embed: template } as Partial<ServerConfig>);
    }

    function selectNotificationChannel(channelId: string | null) {
        saveConfig({ notification_channel_id: channelId } as Partial<ServerConfig>);
    }

    function selectPingRole(roleId: string | null) {
        saveConfig({ ping_role_id: roleId } as Partial<ServerConfig>);
    }

    function getStatusTone(status: string): BadgeTone {
        switch (status) {
            case 'sent':
                return 'success';
            case 'failed':
                return 'danger';
            case 'pending':
            case 'awaiting_approval':
                return 'warning';
            default:
                return 'neutral';
        }
    }

    const tabs: { id: Tab; label: string }[] = [
        { id: 'general', label: 'General' },
        { id: 'routing', label: 'Routing Rules' },
        { id: 'ignored', label: 'Ignored VNs' },
        { id: 'overrides', label: 'VN Overrides' },
        { id: 'custom', label: 'Custom Entries' },
        { id: 'embeds', label: 'Embeds' },
        { id: 'history', label: 'History' },
    ];
</script>

<SeoHead title={`${server?.discord_server_name || 'Server'} - Discord Configuration`} />

<div class="space-y-6">
    <PageHeader
        title={server?.discord_server_name || 'Loading...'}
        description="Discord server configuration"
        backHref={route('dashboard.discord.index')}
        backLabel="Back to Discord Servers"
    >
        {#snippet actions()}
            <button
                onclick={sendTestNotification}
                disabled={sendingTest || !hasNotificationTarget}
                class="inline-flex items-center gap-2 rounded-lg border border-indigo-300 px-4 py-2 text-sm font-medium text-indigo-700 transition-colors hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-indigo-700 dark:text-indigo-300 dark:hover:bg-indigo-900/30"
            >
                {sendingTest ? 'Sending test...' : 'Send Test Notification'}
            </button>
            <button
                onclick={() => saveConfig()}
                disabled={saving}
                class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-indigo-700 disabled:opacity-50"
            >
                {#if saving}
                    <LoadingSpinner size="sm" currentColor isBusy={false} />
                    Saving...
                {:else}
                    <CheckIcon class="h-4 w-4" />
                    Save All
                {/if}
            </button>
        {/snippet}
    </PageHeader>

    {#if loading}
        <div class="flex items-center justify-center py-20">
            <LoadingSpinner size="lg" class="text-indigo-600 dark:text-indigo-400" currentColor label="Loading Discord server settings" />
        </div>
    {:else if error}
        <Alert title="Failed to load server" tone="danger">
            <p>{error}</p>
            {#snippet actions()}
                <Button type="button" tone="danger" size="sm" onclick={() => window.location.reload()}>Retry</Button>
            {/snippet}
        </Alert>
    {:else}
        <div class="mb-6 border-b border-gray-200 dark:border-gray-700">
            <div class="-mb-px flex flex-wrap gap-x-6" aria-label="Server config tabs" role="tablist">
                {#each tabs as tab (tab.id)}
                    <button
                        onclick={() => setTab(tab.id)}
                        role="tab"
                        aria-selected={activeTab === tab.id}
                        class="border-b-2 px-1 py-3 text-sm font-medium transition-colors {activeTab === tab.id
                            ? 'border-indigo-500 text-indigo-600 dark:border-indigo-400 dark:text-indigo-400'
                            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 dark:text-gray-400 dark:hover:border-gray-600 dark:hover:text-gray-300'}"
                    >
                        {tab.label}
                    </button>
                {/each}
            </div>
        </div>

        {#if activeTab === 'general'}
            <Card variant="glass" padding="lg">
                <h2 class="mb-6 text-lg font-semibold text-gray-900 dark:text-white">General Settings</h2>
                <div class="space-y-6">
                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Server Active</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">Enable or disable notifications for this server</div>
                        </div>
                        <Switch
                            checked={Boolean(server?.is_active)}
                            ariaLabel="Enable server notifications"
                            onchange={async () => {
                                if (!server) return;
                                server = { ...server, is_active: !server.is_active };
                                try {
                                    await updateDiscordServerConfig(serverId, { is_active: server.is_active });
                                    toast.success(server.is_active ? 'Server activated' : 'Server deactivated');
                                } catch {
                                    server = { ...server, is_active: !server.is_active };
                                    toast.error('Failed to toggle server status');
                                }
                            }}
                        />
                    </div>

                    <div>
                        <label for="notification-channel" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                            Default Notification Channel
                        </label>
                        <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">Select the channel where notifications will be sent by default</p>
                        {#if channels.length > 0}
                            <ChannelPicker
                                id="notification-channel"
                                items={channels}
                                value={config.notification_channel_id}
                                placeholder="Select a channel..."
                                searchPlaceholder="Type to filter channels..."
                                emptyLabel="No channels found"
                                allowNone
                                noneLabel="Default / none"
                                onselect={selectNotificationChannel}
                            />
                        {:else}
                            <input
                                id="notification-channel"
                                type="text"
                                value={config.notification_channel_id || ''}
                                placeholder="Enter Discord channel ID"
                                onchange={(e) => {
                                    const val = (e.target as HTMLInputElement).value.trim();
                                    saveConfig({ notification_channel_id: val || null } as Partial<ServerConfig>);
                                }}
                                class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                            />
                            <p class="mt-2 text-xs text-amber-600 dark:text-amber-400">
                                Channel sync has not run yet. Paste a channel ID manually for now.
                            </p>
                        {/if}
                    </div>

                    <div>
                        <label for="ping-role" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Ping Role ID</label>
                        <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">Role to ping when notifications are sent (optional)</p>
                        {#if roles.length > 0}
                            <ChannelPicker
                                id="ping-role"
                                items={roles}
                                value={config.ping_role_id}
                                placeholder="Select a role..."
                                searchPlaceholder="Type to filter roles..."
                                emptyLabel="No roles found"
                                prefix="@"
                                allowNone
                                noneLabel="No ping role"
                                onselect={selectPingRole}
                            />
                        {:else}
                            <input
                                id="ping-role"
                                type="text"
                                value={config.ping_role_id || ''}
                                placeholder="Enter Discord role ID"
                                onchange={(e) => {
                                    const val = (e.target as HTMLInputElement).value.trim();
                                    saveConfig({ ping_role_id: val || null } as Partial<ServerConfig>);
                                }}
                                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                            />
                            <p class="mt-2 text-xs text-amber-600 dark:text-amber-400">
                                Role sync is not available. Paste a role ID manually for now.
                            </p>
                        {/if}
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Include Game Description</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">
                                Add the description to generated embeds. Custom embeds control their own layout.
                            </div>
                        </div>
                        <Switch
                            checked={config.include_game_description}
                            ariaLabel="Include game description"
                            onchange={() => {
                                saveConfig({ include_game_description: !config.include_game_description } as Partial<ServerConfig>);
                            }}
                        />
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Include Thumbnail</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">
                                Add the thumbnail to generated embeds. Custom embeds control their own layout.
                            </div>
                        </div>
                        <Switch
                            checked={config.include_thumbnail}
                            ariaLabel="Include thumbnail"
                            onchange={() => {
                                saveConfig({ include_thumbnail: !config.include_thumbnail } as Partial<ServerConfig>);
                            }}
                        />
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Include Ratings</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">
                                Add ratings to generated embeds. Custom embeds control their own layout.
                            </div>
                        </div>
                        <Switch
                            checked={config.include_ratings}
                            ariaLabel="Include ratings"
                            onchange={() => {
                                saveConfig({ include_ratings: !config.include_ratings } as Partial<ServerConfig>);
                            }}
                        />
                    </div>

                    <hr class="border-gray-200 dark:border-gray-700" />

                    <h3 class="text-base font-semibold text-gray-900 dark:text-white">Catalog &amp; Update Workflow</h3>

                    <div>
                        <label for="subscription-mode" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                            Catalog Subscription Mode
                        </label>
                        <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">
                            Choose whether this server tracks explicitly subscribed games/tags or automatically evaluates the full FVN.li catalog via
                            routing rules
                        </p>
                        <select
                            id="subscription-mode"
                            value={config.subscription_mode}
                            onchange={(e) => {
                                const val = (e.target as HTMLSelectElement).value as 'subscribed' | 'all';
                                saveConfig({ subscription_mode: val });
                            }}
                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                        >
                            <option value="subscribed">Subscribed games &amp; tags only</option>
                            <option value="all">Full catalog (filtered by routing rules)</option>
                        </select>
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Interactive Catalog Buttons</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">Attach 👍 / 👎 / ❌ / ✏ action buttons to catalog embeds</div>
                        </div>
                        <Switch
                            checked={config.has_catalog_buttons}
                            ariaLabel="Enable interactive catalog buttons"
                            onchange={() => saveConfig({ has_catalog_buttons: !config.has_catalog_buttons })}
                        />
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Crosspost Update Announcements</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">
                                Automatically publish/crosspost updates sent to Discord Announcement channels
                            </div>
                        </div>
                        <Switch
                            checked={config.is_update_crosspost_enabled}
                            ariaLabel="Crosspost update announcements"
                            onchange={() => saveConfig({ is_update_crosspost_enabled: !config.is_update_crosspost_enabled })}
                        />
                    </div>

                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Require Staff Approval for Updates</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">
                                Post update candidates with word-count diffs to a review channel before publishing
                            </div>
                        </div>
                        <Switch
                            checked={config.is_update_approval_required}
                            ariaLabel="Require staff approval for updates"
                            onchange={() => saveConfig({ is_update_approval_required: !config.is_update_approval_required })}
                        />
                    </div>

                    {#if config.is_update_approval_required}
                        <div class="space-y-4 rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                            <div>
                                <label for="approval-channel" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                    Update Review Channel
                                </label>
                                <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">
                                    Channel where staff review update candidates (e.g. #news-request)
                                </p>
                                {#if channels.length > 0}
                                    <ChannelPicker
                                        id="approval-channel"
                                        items={channels}
                                        value={config.approval_channel_id}
                                        placeholder="Select a review channel..."
                                        searchPlaceholder="Type to filter channels..."
                                        emptyLabel="No channels found"
                                        allowNone
                                        noneLabel="None"
                                        onselect={(channelId) => saveConfig({ approval_channel_id: channelId })}
                                    />
                                {/if}
                            </div>

                            <div class="flex items-center justify-between">
                                <div>
                                    <div class="font-medium text-gray-700 dark:text-gray-300">Wait for Word-Count Stats</div>
                                    <div class="text-sm text-gray-500 dark:text-gray-400">
                                        Hold review cards briefly (up to 60m) so text-content diffs are included
                                    </div>
                                </div>
                                <Switch
                                    checked={config.is_stats_wait_required}
                                    ariaLabel="Wait for word-count stats"
                                    onchange={() => saveConfig({ is_stats_wait_required: !config.is_stats_wait_required })}
                                />
                            </div>

                            <div class="flex items-center justify-between">
                                <div>
                                    <div class="font-medium text-gray-700 dark:text-gray-300">Auto-Dismiss Zero-Text Updates</div>
                                    <div class="text-sm text-gray-500 dark:text-gray-400">
                                        Automatically dismiss builds with 0 net new words and 0 new dialogue blocks once stats complete
                                    </div>
                                </div>
                                <Switch
                                    checked={config.is_no_text_update_auto_dismissed}
                                    ariaLabel="Auto-dismiss zero-text updates"
                                    onchange={() => saveConfig({ is_no_text_update_auto_dismissed: !config.is_no_text_update_auto_dismissed })}
                                />
                            </div>
                        </div>
                    {/if}

                    <div>
                        <label for="update-cooldown-days" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                            Update Cooldown (Days)
                        </label>
                        <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">
                            Warns staff on review cards (or suppresses direct posts) when a game was announced within this many days (0 = disabled)
                        </p>
                        <input
                            id="update-cooldown-days"
                            type="number"
                            min="0"
                            max="365"
                            value={config.update_cooldown_days}
                            onchange={(e) => {
                                const val = Math.max(0, Math.min(365, Number.parseInt((e.target as HTMLInputElement).value || '0', 10) || 0));
                                saveConfig({ update_cooldown_days: val });
                            }}
                            class="w-32 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                        />
                    </div>

                    {#if channels.length > 0}
                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <label for="edit-request-channel" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                    Edit Request Channel
                                </label>
                                <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">Where member ✏ edit requests are posted</p>
                                <ChannelPicker
                                    id="edit-request-channel"
                                    items={channels}
                                    value={config.edit_request_channel_id}
                                    placeholder="Select a channel..."
                                    searchPlaceholder="Type to filter channels..."
                                    emptyLabel="No channels found"
                                    allowNone
                                    noneLabel="None"
                                    onselect={(channelId) => saveConfig({ edit_request_channel_id: channelId })}
                                />
                            </div>

                            <div>
                                <label for="add-request-channel" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                    VN Add Request Channel
                                </label>
                                <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">Where /vn_add submissions are reviewed</p>
                                <ChannelPicker
                                    id="add-request-channel"
                                    items={channels}
                                    value={config.add_request_channel_id}
                                    placeholder="Select a channel..."
                                    searchPlaceholder="Type to filter channels..."
                                    emptyLabel="No channels found"
                                    allowNone
                                    noneLabel="None"
                                    onselect={(channelId) => saveConfig({ add_request_channel_id: channelId })}
                                />
                            </div>
                        </div>
                    {/if}

                    {#if roles.length > 0}
                        <div>
                            <label for="moderator-role" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                Moderator Role (Staff Buttons)
                            </label>
                            <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">
                                Role allowed to approve/dismiss updates and edit catalog items (falls back to Manage Messages / Manage Server)
                            </p>
                            <ChannelPicker
                                id="moderator-role"
                                items={roles}
                                value={config.moderator_role_id}
                                placeholder="Select a role..."
                                searchPlaceholder="Type to filter roles..."
                                emptyLabel="No roles found"
                                prefix="@"
                                allowNone
                                noneLabel="Use Discord permissions only"
                                onselect={(roleId) => saveConfig({ moderator_role_id: roleId })}
                            />
                        </div>
                    {/if}

                    <div class="flex items-center justify-between rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                        <div>
                            <div class="font-medium text-gray-700 dark:text-gray-300">Rebuild Catalog Channels</div>
                            <div class="text-sm text-gray-500 dark:text-gray-400">
                                Queue fresh catalog embeds for all routable games and custom entries
                            </div>
                        </div>
                        <Button type="button" variant="outline" size="sm" disabled={rebuildingCatalog} onclick={triggerCatalogRebuild}>
                            {rebuildingCatalog ? 'Queuing...' : 'Rebuild Catalog'}
                        </Button>
                    </div>
                </div>
            </Card>
        {/if}

        {#if activeTab === 'routing'}
            <RuleBuilder rules={config.routing_rules || []} {channels} fieldMetadata={ruleFieldMetadata} onchange={handleRulesChange} />
        {/if}

        {#if activeTab === 'ignored'}
            <VnOverrideManager {overrides} {serverId} {channels} onchange={handleOverridesChange} filter="ignored" />
        {/if}

        {#if activeTab === 'overrides'}
            <VnOverrideManager {overrides} {serverId} {channels} onchange={handleOverridesChange} />
        {/if}

        {#if activeTab === 'custom'}
            <CustomEntryManager {serverId} {channels} defaultAnnouncementChannelId={config.notification_channel_id} />
        {/if}

        {#if activeTab === 'embeds'}
            <div class="space-y-6">
                <Card variant="glass" padding="lg">
                    <h2 class="mb-4 text-lg font-semibold text-gray-900 dark:text-white">New Game Embed</h2>
                    <EmbedEditor
                        template={config.new_game_embed || {}}
                        notificationType="new_game"
                        {serverId}
                        onvaliditychange={(valid) => (embedJsonValid.new_game = valid)}
                        onchange={handleNewGameEmbedChange}
                    />
                </Card>
                <Card variant="glass" padding="lg">
                    <h2 class="mb-4 text-lg font-semibold text-gray-900 dark:text-white">Update Embed</h2>
                    <EmbedEditor
                        template={config.update_embed || {}}
                        notificationType="update"
                        {serverId}
                        onvaliditychange={(valid) => (embedJsonValid.update = valid)}
                        onchange={handleUpdateEmbedChange}
                    />
                </Card>
            </div>
        {/if}

        {#if activeTab === 'history'}
            <Card variant="glass" padding="lg">
                <h2 class="mb-4 text-lg font-semibold text-gray-900 dark:text-white">Notification History</h2>
                {#if server?.notification_history && server.notification_history.length > 0}
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                            <thead>
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-500 uppercase dark:text-gray-400">
                                        Game
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-500 uppercase dark:text-gray-400">
                                        Type
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-500 uppercase dark:text-gray-400">
                                        Status
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-500 uppercase dark:text-gray-400">
                                        Channel
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-500 uppercase dark:text-gray-400">
                                        Sent At
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                                {#each server.notification_history as entry (entry.id)}
                                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-white">
                                            {entry.game?.name ||
                                                entry.custom_entry?.name ||
                                                (entry.game_id ? `Game #${entry.game_id}` : `Entry #${entry.custom_entry_id}`)}
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-600 capitalize dark:text-gray-400">
                                            {entry.notification_type?.replace('_', ' ')}
                                        </td>
                                        <td class="px-4 py-3 text-sm">
                                            <Badge tone={getStatusTone(entry.delivery_status)} size="sm">
                                                {entry.delivery_status}
                                            </Badge>
                                            {#if entry.error_message}
                                                <div class="mt-1 text-xs text-red-500">{entry.error_message}</div>
                                            {/if}
                                        </td>
                                        <td class="px-4 py-3 font-mono text-sm text-gray-600 dark:text-gray-400">
                                            {entry.channel_id}
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-400">
                                            {formatLocalDateTime(entry.sent_at)}
                                        </td>
                                    </tr>
                                {/each}
                            </tbody>
                        </table>
                    </div>
                {:else}
                    <div class="py-8 text-center text-sm text-gray-500 dark:text-gray-400">No notification history yet</div>
                {/if}
            </Card>
        {/if}
    {/if}
</div>
