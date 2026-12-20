import { describe, expect, it, vi } from 'vitest';

const pageMock = {
    props: {} as { features?: Record<string, boolean> },
};

vi.mock('@inertiajs/svelte', () => ({
    page: pageMock,
}));

const { isFeatureEnabled } = await import('./features');

describe('isFeatureEnabled', () => {
    it('returns true when the named feature flag is active', () => {
        pageMock.props = { features: { 'new-redesign': true, 'beta-search': false } };

        expect(isFeatureEnabled('new-redesign')).toBe(true);
        expect(isFeatureEnabled('beta-search')).toBe(false);
        expect(isFeatureEnabled('unknown-flag')).toBe(false);
    });

    it('returns false when no features prop is present', () => {
        pageMock.props = {};

        expect(isFeatureEnabled('new-redesign')).toBe(false);
    });
});
