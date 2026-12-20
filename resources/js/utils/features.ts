import { page } from '@inertiajs/svelte';

/**
 * Check whether a Laravel Pennant feature flag shared via Inertia is active
 * for the current viewer (global scope for guests, user scope when signed in).
 */
export function isFeatureEnabled(name: string): boolean {
    const features = (page.props as { features?: Record<string, boolean> }).features;

    return features?.[name] === true;
}
