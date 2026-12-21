<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import { onMount } from 'svelte';
    import PageHeader from '@/components/layout/PageHeader.svelte';
    import SeoHead from '@/components/seo/SeoHead.svelte';
    import { Alert, Button } from '@/components/ui';
    import type { MetaTags } from '@/types/meta-tags';
    import 'swagger-ui-dist/swagger-ui.css';

    let { metaTags }: { metaTags?: MetaTags | null } = $props();
    let loadError = $state(false);

    onMount(() => {
        let active = true;
        import('swagger-ui-dist/swagger-ui-bundle.js')
            .then(({ default: SwaggerUIBundle }) => {
                if (!active) return;
                SwaggerUIBundle({
                    url: route('developers.openapi'),
                    dom_id: '#swagger-ui',
                    deepLinking: true,
                    docExpansion: 'list',
                    filter: true,
                    persistAuthorization: false,
                    validatorUrl: null,
                });
            })
            .catch(() => {
                if (active) loadError = true;
            });

        return () => {
            active = false;
        };
    });
</script>

<SeoHead {metaTags} />

<PageHeader title="API Explorer" description="Browse endpoints and try requests with a token from your dashboard." class="mb-6">
    {#snippet actions()}
        <Link href={route('developers')} class="text-sm text-blue-600 hover:underline dark:text-blue-400">API guide</Link>
        <Button href={route('dashboard')} variant="outline">Manage tokens</Button>
    {/snippet}
</PageHeader>

<p class="mb-5 text-sm text-gray-600 dark:text-gray-400">
    Paste a valid user API token into <strong>Authorize</strong> below. Tokens are shown once when created in your dashboard; expired or revoked tokens
    must be replaced.
</p>

{#if loadError}
    <Alert tone="danger" class="mb-5">
        The API explorer could not load. Refresh the page or use the <a href={route('developers.openapi')} class="underline">
            OpenAPI specification
        </a>.
    </Alert>
{/if}

<section
    class="api-explorer overflow-hidden rounded-lg border border-gray-200 bg-white text-gray-900 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100"
    aria-label="Interactive API reference"
>
    <div id="swagger-ui"></div>
</section>

<style>
    :global(.api-explorer .swagger-ui .topbar),
    :global(.api-explorer .swagger-ui .info) {
        display: none;
    }

    :global(.api-explorer .swagger-ui .wrapper) {
        max-width: none;
    }

    :global(.api-explorer .swagger-ui .scheme-container) {
        box-shadow: none;
    }

    /* Dark mode theme for Swagger UI matching Tailwind gray-800 / gray-900 palette */
    :global(.dark .api-explorer .swagger-ui) {
        color: #f3f4f6;
    }

    :global(.dark .api-explorer .swagger-ui .scheme-container),
    :global(.dark .api-explorer .swagger-ui .opblock-section-header),
    :global(.dark .api-explorer .swagger-ui .model-box),
    :global(.dark .api-explorer .swagger-ui section.models .model-container),
    :global(.dark .api-explorer .swagger-ui .responses-inner) {
        background: #1f2937;
    }

    :global(.dark .api-explorer .swagger-ui .scheme-container) {
        border-bottom: 1px solid #374151;
    }

    :global(.dark .api-explorer .swagger-ui .opblock-tag),
    :global(.dark .api-explorer .swagger-ui .opblock-tag small),
    :global(.dark .api-explorer .swagger-ui .opblock .opblock-summary-path),
    :global(.dark .api-explorer .swagger-ui .opblock .opblock-summary-description),
    :global(.dark .api-explorer .swagger-ui .opblock .opblock-section-header h4),
    :global(.dark .api-explorer .swagger-ui .opblock .opblock-section-header label),
    :global(.dark .api-explorer .swagger-ui .opblock-description-wrapper),
    :global(.dark .api-explorer .swagger-ui .opblock-description-wrapper p),
    :global(.dark .api-explorer .swagger-ui .opblock-external-docs-wrapper p),
    :global(.dark .api-explorer .swagger-ui .opblock-title_normal p),
    :global(.dark .api-explorer .swagger-ui .responses-inner h4),
    :global(.dark .api-explorer .swagger-ui .responses-inner h5),
    :global(.dark .api-explorer .swagger-ui .response-col_status),
    :global(.dark .api-explorer .swagger-ui .response-col_description),
    :global(.dark .api-explorer .swagger-ui .response-col_links),
    :global(.dark .api-explorer .swagger-ui .parameter__name),
    :global(.dark .api-explorer .swagger-ui .parameter__type),
    :global(.dark .api-explorer .swagger-ui .parameter__in),
    :global(.dark .api-explorer .swagger-ui table thead tr th),
    :global(.dark .api-explorer .swagger-ui table thead tr td),
    :global(.dark .api-explorer .swagger-ui .tab li),
    :global(.dark .api-explorer .swagger-ui .tab li button.tablinks),
    :global(.dark .api-explorer .swagger-ui section.models h4),
    :global(.dark .api-explorer .swagger-ui .model),
    :global(.dark .api-explorer .swagger-ui .model-title),
    :global(.dark .api-explorer .swagger-ui .prop-name),
    :global(.dark .api-explorer .swagger-ui .renderedMarkdown p),
    :global(.dark .api-explorer .swagger-ui .renderedMarkdown li) {
        color: #f3f4f6;
    }

    :global(.dark .api-explorer .swagger-ui .opblock-tag small),
    :global(.dark .api-explorer .swagger-ui .opblock .opblock-summary-description),
    :global(.dark .api-explorer .swagger-ui .parameter__type),
    :global(.dark .api-explorer .swagger-ui .parameter__in),
    :global(.dark .api-explorer .swagger-ui .response-col_links),
    :global(.dark .api-explorer .swagger-ui .prop-format) {
        color: #9ca3af;
    }

    :global(.dark .api-explorer .swagger-ui .prop-type) {
        color: #93c5fd;
    }

    :global(.dark .api-explorer .swagger-ui a),
    :global(.dark .api-explorer .swagger-ui .opblock-tag a) {
        color: #60a5fa;
    }

    :global(.dark .api-explorer .swagger-ui .opblock-tag),
    :global(.dark .api-explorer .swagger-ui table thead tr th),
    :global(.dark .api-explorer .swagger-ui table thead tr td),
    :global(.dark .api-explorer .swagger-ui section.models),
    :global(.dark .api-explorer .swagger-ui section.models.is-open h4),
    :global(.dark .api-explorer .swagger-ui .opblock-section-header) {
        border-color: #374151;
    }

    :global(.dark .api-explorer .swagger-ui .opblock-tag:hover) {
        background: rgb(255 255 255 / 0.04);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-get) {
        background: rgb(59 130 246 / 0.12);
        border-color: rgb(59 130 246 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-get .opblock-summary) {
        border-color: rgb(59 130 246 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-post) {
        background: rgb(34 197 94 / 0.12);
        border-color: rgb(34 197 94 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-post .opblock-summary) {
        border-color: rgb(34 197 94 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-put) {
        background: rgb(245 158 11 / 0.12);
        border-color: rgb(245 158 11 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-put .opblock-summary) {
        border-color: rgb(245 158 11 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-patch) {
        background: rgb(20 184 166 / 0.12);
        border-color: rgb(20 184 166 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-patch .opblock-summary) {
        border-color: rgb(20 184 166 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-delete) {
        background: rgb(239 68 68 / 0.12);
        border-color: rgb(239 68 68 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock.opblock-delete .opblock-summary) {
        border-color: rgb(239 68 68 / 0.45);
    }

    :global(.dark .api-explorer .swagger-ui .opblock-body pre.microlight),
    :global(.dark .api-explorer .swagger-ui .highlight-code > .microlight),
    :global(.dark .api-explorer .swagger-ui pre),
    :global(.dark .api-explorer .swagger-ui code) {
        background: #111827 !important;
        color: #e5e7eb !important;
        border-color: #374151;
    }

    :global(.dark .api-explorer .swagger-ui input[type='text']),
    :global(.dark .api-explorer .swagger-ui input[type='password']),
    :global(.dark .api-explorer .swagger-ui input[type='search']),
    :global(.dark .api-explorer .swagger-ui input[type='email']),
    :global(.dark .api-explorer .swagger-ui textarea) {
        background: #111827;
        color: #f3f4f6;
        border-color: #4b5563;
    }

    :global(.dark .api-explorer .swagger-ui select) {
        background-color: #111827;
        color: #f3f4f6;
        border-color: #4b5563;
        background-image: url("data:image/svg+xml;charset=utf-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Cpath fill='%23d1d5db' d='M13.418 7.859a.695.695 0 0 1 .978 0 .68.68 0 0 1 0 .969l-3.908 3.83a.697.697 0 0 1-.979 0l-3.908-3.83a.68.68 0 0 1 0-.969.695.695 0 0 1 .978 0L10 11l3.418-3.141z'/%3E%3C/svg%3E");
        background-repeat: no-repeat;
        background-position: right 10px center;
        background-size: 20px;
    }

    :global(.dark .api-explorer .swagger-ui input::placeholder),
    :global(.dark .api-explorer .swagger-ui textarea::placeholder) {
        color: #9ca3af;
    }

    :global(.dark .api-explorer .swagger-ui .filter .operation-filter-input) {
        background: #111827;
        color: #f3f4f6;
        border-color: #4b5563;
    }

    :global(.dark .api-explorer .swagger-ui .btn) {
        background: #111827;
        color: #f3f4f6;
        border-color: #4b5563;
        box-shadow: none;
    }

    :global(.dark .api-explorer .swagger-ui .btn:hover) {
        background: #374151;
    }

    :global(.dark .api-explorer .swagger-ui .btn.authorize) {
        color: #4ade80;
        border-color: #22c55e;
        background: rgb(34 197 94 / 0.1);
    }

    :global(.dark .api-explorer .swagger-ui .btn.authorize svg) {
        fill: #4ade80;
    }

    :global(.dark .api-explorer .swagger-ui .btn.execute) {
        background: #2563eb;
        border-color: #2563eb;
        color: #ffffff;
    }

    :global(.dark .api-explorer .swagger-ui .btn.execute:hover) {
        background: #1d4ed8;
    }

    :global(.dark .api-explorer .swagger-ui .btn.cancel) {
        color: #f87171;
        border-color: #ef4444;
    }

    :global(.dark .api-explorer .swagger-ui .arrow),
    :global(.dark .api-explorer .swagger-ui .expand-operation svg),
    :global(.dark .api-explorer .swagger-ui .opblock-tag svg),
    :global(.dark .api-explorer .swagger-ui .opblock-control-arrow svg),
    :global(.dark .api-explorer .swagger-ui .authorization__btn svg),
    :global(.dark .api-explorer .swagger-ui section.models h4 svg) {
        fill: #d1d5db !important;
        color: #d1d5db !important;
    }

    :global(.dark .api-explorer .swagger-ui .authorization__btn.unlocked svg) {
        fill: #9ca3af !important;
    }

    :global(.dark .api-explorer .swagger-ui .authorization__btn.locked svg) {
        fill: #4ade80 !important;
    }

    :global(.dark .api-explorer .swagger-ui .copy-to-clipboard) {
        background: #374151;
    }

    :global(.dark .api-explorer .swagger-ui .model-toggle::after) {
        filter: invert(0.85);
    }

    :global(.dark .api-explorer .swagger-ui .dialog-ux .backdrop-ux) {
        background: rgb(0 0 0 / 0.75);
    }

    :global(.dark .api-explorer .swagger-ui .dialog-ux .modal-ux) {
        background: #1f2937;
        border-color: #374151;
        color: #f3f4f6;
    }

    :global(.dark .api-explorer .swagger-ui .dialog-ux .modal-ux-header) {
        border-bottom-color: #374151;
    }

    :global(.dark .api-explorer .swagger-ui .dialog-ux .modal-ux-header h3),
    :global(.dark .api-explorer .swagger-ui .dialog-ux .modal-ux-content h4),
    :global(.dark .api-explorer .swagger-ui .dialog-ux .modal-ux-content p),
    :global(.dark .api-explorer .swagger-ui .dialog-ux .modal-ux-content label) {
        color: #f3f4f6;
    }

    :global(.dark .api-explorer .swagger-ui .dialog-ux .modal-ux-header .close-modal svg) {
        fill: #d1d5db;
    }

    :global(.dark .api-explorer .swagger-ui .loading-container .loading::after) {
        color: #d1d5db;
    }
</style>
