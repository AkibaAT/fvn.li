<script lang="ts" module>
    export type ButtonVariant = 'solid' | 'soft' | 'outline' | 'ghost' | 'link';
    export type ButtonTone = 'primary' | 'neutral' | 'danger' | 'success' | 'warning' | 'info';
    export type ButtonSize = 'xs' | 'sm' | 'md' | 'lg' | 'icon-sm' | 'icon-md' | 'icon-lg';
</script>

<script lang="ts">
    import { cn } from '@/utils/cn';
    import { Link } from '@inertiajs/svelte';
    import LoadingSpinner from '@/components/LoadingSpinner.svelte';
    import type { Snippet } from 'svelte';
    import type { Attachment } from 'svelte/attachments';
    import type { HTMLAnchorAttributes, HTMLButtonAttributes } from 'svelte/elements';

    type ButtonLikeProps = HTMLButtonAttributes & HTMLAnchorAttributes;

    interface Props extends ButtonLikeProps {
        variant?: ButtonVariant;
        tone?: ButtonTone;
        size?: ButtonSize;
        loading?: boolean;
        icon?: Snippet;
        iconPosition?: 'left' | 'right';
        children?: Snippet;
        class?: string;
        href?: string;
        external?: boolean;
        inertia?: boolean;
        ariaLabel?: string;
        ref?: HTMLElement | null;
        attachment?: Attachment<HTMLElement>;
    }

    let {
        variant = 'solid',
        tone = 'primary',
        size = 'md',
        loading = false,
        icon,
        iconPosition = 'left',
        children,
        class: className = '',
        disabled,
        href,
        external = false,
        inertia = true,
        ariaLabel,
        ref = $bindable(null),
        attachment,
        ...restProps
    }: Props = $props();

    const baseClasses =
        'inline-flex shrink-0 items-center justify-center gap-2 rounded-md font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:cursor-not-allowed aria-disabled:opacity-50';

    const accentSolid = 'zine-press border-2 border-ink bg-accent font-display font-bold text-on-accent';
    const accentSoft = 'bg-accent/12 font-display font-semibold text-accent-fg hover:bg-accent/20 dark:bg-accent/18 dark:hover:bg-accent/26';
    const accentOutline = 'zine-press border-2 border-accent-fg bg-surface font-display font-bold text-accent-fg hover:bg-accent/10';
    const neutralSolid = 'zine-press border-2 border-ink bg-fg font-display font-bold text-surface';
    const quietSoft = 'bg-surface-alt text-fg-muted hover:text-fg';
    const quietOutline = 'zine-press border-2 border-border-strong bg-surface font-display font-semibold text-fg hover:border-zine-border';
    const quietGhost = 'text-fg-muted hover:bg-surface-alt hover:text-fg';
    const quietLink = 'rounded-none p-0 text-fg-muted hover:text-fg hover:underline';

    const toneClasses: Record<ButtonTone, Record<ButtonVariant, string>> = {
        primary: {
            solid: accentSolid,
            soft: accentSoft,
            outline: accentOutline,
            ghost: quietGhost,
            link: quietLink,
        },
        neutral: {
            solid: neutralSolid,
            soft: quietSoft,
            outline: quietOutline,
            ghost: quietGhost,
            link: quietLink,
        },
        danger: {
            solid: 'zine-press border-2 border-ink bg-red-700 font-display font-bold text-white hover:bg-red-800 dark:hover:bg-red-600',
            soft: 'bg-red-50 text-red-700 hover:bg-red-100 dark:bg-red-950/40 dark:text-red-300 dark:hover:bg-red-900/50',
            outline: 'border border-red-300 bg-surface text-red-700 hover:bg-red-50 dark:border-red-800 dark:text-red-300 dark:hover:bg-red-950/40',
            ghost: 'text-red-700 hover:bg-red-50 dark:text-red-300 dark:hover:bg-red-950/40',
            link: 'rounded-none p-0 text-red-700 hover:text-red-800 hover:underline dark:text-red-300 dark:hover:text-red-200',
        },
        success: { solid: neutralSolid, soft: quietSoft, outline: quietOutline, ghost: quietGhost, link: quietLink },
        warning: { solid: neutralSolid, soft: quietSoft, outline: quietOutline, ghost: quietGhost, link: quietLink },
        info: { solid: neutralSolid, soft: quietSoft, outline: quietOutline, ghost: quietGhost, link: quietLink },
    };

    const sizeClasses: Record<ButtonSize, string> = {
        xs: 'min-h-7 px-2.5 py-1 text-xs',
        sm: 'px-3 py-1.5 text-ui',
        md: 'px-4 py-2 text-sm leading-5',
        lg: 'px-5 py-2.5 text-base',
        'icon-sm': 'h-8 w-8 p-0',
        'icon-md': 'h-10 w-10 p-0',
        'icon-lg': 'h-12 w-12 p-0',
    };

    let isDisabled = $derived(disabled || loading);
    let classes = $derived(cn(baseClasses, toneClasses[tone][variant], sizeClasses[size], className));
    let linkProps = $derived(restProps as any);
</script>

{#snippet content()}
    {#if loading}
        <LoadingSpinner size="sm" currentColor isBusy={false} />
    {/if}
    {#if !loading && icon && iconPosition === 'left'}
        <span aria-hidden="true">{@render icon()}</span>
    {/if}
    {@render children?.()}
    {#if !loading && icon && iconPosition === 'right'}
        <span aria-hidden="true">{@render icon()}</span>
    {/if}
{/snippet}

{#if href && !external && inertia}
    <Link href={href} class={classes} aria-disabled={isDisabled} aria-label={ariaLabel} {...linkProps}>
        {@render content()}
    </Link>
{:else if href}
    <a
        {@attach attachment}
        bind:this={ref}
        href={href}
        class={classes}
        aria-disabled={isDisabled}
        aria-label={ariaLabel}
        target={external ? '_blank' : undefined}
        rel={external ? 'noopener' : undefined}
        {...restProps}
    >
        {@render content()}
    </a>
{:else}
    <button {@attach attachment} bind:this={ref} class={classes} disabled={isDisabled} aria-disabled={isDisabled} aria-label={ariaLabel} {...restProps}>
        {@render content()}
    </button>
{/if}
