<script lang="ts">
    import { createApiToken, extendApiToken, listApiTokens, revokeApiToken, type ApiToken } from '@/api/api-tokens';
    import { useAsyncAction } from '@/utils/async-action.svelte';
    import { formatLocalDate } from '@/utils/date-formatting';
    import { Button, Card, Checkbox, TextInput } from '@/components/ui';
    import { Link } from '@inertiajs/svelte';
    import { onMount } from 'svelte';

    const DAY_MS = 86400000;

    let tokens = $state<ApiToken[]>([]);
    let scopes = $state<string[]>([]);
    let name = $state('');
    let abilities = $state<string[]>(['catalog:read', 'tags:read', 'lists:read']);
    let secret = $state('');

    const loadAction = useAsyncAction();
    const tokenAction = useAsyncAction();

    onMount(async () => {
        const loaded = await loadAction.run(listApiTokens, { fallbackError: 'Could not load API tokens' });
        if (!loaded) return;
        tokens = loaded.tokens;
        scopes = loaded.abilities;
    });

    function toggle(scope: string) {
        abilities = abilities.includes(scope) ? abilities.filter((item) => item !== scope) : [...abilities, scope];
    }

    async function create() {
        if (!name.trim() || abilities.length === 0 || tokenAction.isLoading) return;
        const created = await tokenAction.run(() => createApiToken(name.trim(), abilities), { fallbackError: 'Could not create API token' });
        if (!created) return;
        tokens = [created.token, ...tokens];
        secret = created.secret;
        name = '';
    }

    async function extend(token: ApiToken) {
        if (tokenAction.isLoading) return;
        const extended = await tokenAction.run(() => extendApiToken(token.id), {
            success: 'Token extended',
            fallbackError: 'Could not extend token',
        });
        if (!extended) return;
        tokens = tokens.map((item) => (item.id === token.id ? extended : item));
    }

    async function revoke(token: ApiToken) {
        if (tokenAction.isLoading || !confirm(`Revoke “${token.name}”? Scripts using it will stop working.`)) return;
        const revoked = await tokenAction.run(
            async () => {
                await revokeApiToken(token.id);
                return true;
            },
            { success: 'Token revoked', fallbackError: 'Could not revoke token' },
        );
        if (!revoked) return;
        tokens = tokens.filter((item) => item.id !== token.id);
    }

    const daysLeft = (token: ApiToken) => Math.ceil((new Date(token.expires_at).getTime() - Date.now()) / DAY_MS);
</script>

<Card padding="lg">
    <h2 class="mb-2 text-lg font-semibold text-gray-900 dark:text-white">API Access</h2>
    <p class="mb-4 text-sm text-gray-600 dark:text-gray-400">
        Create a token for your scripts. Tokens last 90 days, and an active token can be extended here up to one year from creation.
        <Link href={route('developers')} class="text-blue-600 underline dark:text-blue-400">Read the API guide</Link> or
        <Link href={route('developers.swagger')} class="text-blue-600 underline dark:text-blue-400">try Swagger UI</Link>.
    </p>

    {#if secret}
        <div class="mb-4 rounded-lg border border-blue-200 bg-blue-50 p-3 dark:border-blue-800 dark:bg-blue-950/40">
            <p class="mb-2 text-sm font-medium text-gray-900 dark:text-white">Copy this token now. It will not be shown again.</p>
            <code class="block text-sm break-all text-gray-900 dark:text-gray-100">{secret}</code>
            <Button type="button" size="sm" class="mt-2" onclick={() => (secret = '')}>I copied it</Button>
        </div>
    {/if}

    <form
        class="space-y-3"
        onsubmit={(event) => {
            event.preventDefault();
            void create();
        }}
    >
        <TextInput id="api-token-name" label="Token name" bind:value={name} maxlength={100} required />
        <fieldset>
            <legend class="mb-2 text-sm font-medium text-gray-900 dark:text-white">Permissions</legend>
            <div class="grid grid-cols-2 gap-2">
                {#each scopes as scope (scope)}
                    <Checkbox label={scope} checked={abilities.includes(scope)} onchange={() => toggle(scope)} />
                {/each}
            </div>
        </fieldset>
        <Button type="submit" disabled={tokenAction.isLoading || !name.trim() || abilities.length === 0}>Create token</Button>
    </form>

    <h3 class="mt-6 mb-2 font-semibold text-gray-900 dark:text-white">Your tokens</h3>
    {#if loadAction.isLoading}<p class="text-sm text-gray-600 dark:text-gray-400">Loading…</p>{/if}
    <ul class="space-y-3">
        {#each tokens as token (token.id)}
            <li class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <strong class="text-sm text-gray-900 dark:text-white">{token.name}</strong>
                    <div class="flex gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={tokenAction.isLoading || !token.is_extendable}
                            onclick={() => extend(token)}
                        >
                            Extend
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            tone="danger"
                            disabled={tokenAction.isLoading}
                            onclick={() => revoke(token)}
                        >
                            Revoke
                        </Button>
                    </div>
                </div>
                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                    Scopes: {token.abilities.join(', ')}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    Expires {formatLocalDate(token.expires_at)} ({daysLeft(token)} days left)
                    {#if token.last_used_at}· Last used {formatLocalDate(token.last_used_at)}{/if}
                </p>
            </li>
        {:else}
            {#if !loadAction.isLoading}
                <li class="text-sm text-gray-600 dark:text-gray-400">No API tokens yet.</li>
            {/if}
        {/each}
    </ul>
</Card>
