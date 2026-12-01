<script lang="ts" module>
    export type CardVariant = 'panel' | 'glass' | 'flat' | 'soft' | 'outline';
    export type CardTone = 'neutral' | 'primary' | 'success' | 'warning' | 'danger' | 'info';
    export type CardPadding = 'none' | 'xs' | 'sm' | 'md' | 'lg';

    export interface CardProps {
        children?: import('svelte').Snippet;
        class?: string;
        hover?: boolean;
        padding?: CardPadding;
        variant?: CardVariant;
        tone?: CardTone;
        id?: string;
    }
</script>

<script lang="ts">
    import { cn } from '@/utils/cn';
    import type { Snippet } from 'svelte';
    import type { HTMLAttributes } from 'svelte/elements';

    interface Props extends HTMLAttributes<HTMLDivElement> {
        children?: Snippet;
        class?: string;
        hover?: boolean;
        padding?: CardPadding;
        variant?: CardVariant;
        tone?: CardTone;
    }

    let { children, class: className = '', hover = false, padding = 'md', variant = 'panel', tone = 'neutral', ...restProps }: Props = $props();

    const variantClasses: Record<CardVariant, string> = {
        panel: 'zine-shadow rounded-[10px] border-2 border-zine-border bg-surface',
        glass: 'zine-shadow rounded-[10px] border-2 border-zine-border bg-surface',
        flat: 'zine-shadow rounded-[10px] border-2 border-zine-border bg-surface',
        soft: 'rounded-[10px] border-2 border-border bg-surface-alt',
        outline: 'rounded-[10px] border-2 border-border bg-transparent',
    };

    const toneClasses: Record<CardTone, string> = {
        neutral: '',
        primary: 'border-accent-fg',
        success: 'border-green-600/60',
        warning: 'border-amber-600/60',
        danger: 'border-red-600/60',
        info: 'border-border-strong',
    };

    const paddingClasses: Record<CardPadding, string> = {
        none: '',
        xs: 'p-2',
        sm: 'p-3',
        md: 'p-4 md:p-6',
        lg: 'p-6',
    };

    let hoverClasses = $derived(hover ? 'zine-card-hover' : '');
    let classes = $derived(cn(variantClasses[variant], toneClasses[tone], paddingClasses[padding], hoverClasses, className));
</script>

<div class={classes} {...restProps}>
    {@render children?.()}
</div>
