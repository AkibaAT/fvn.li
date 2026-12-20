import { render, screen } from '@testing-library/svelte';
import { beforeEach, describe, expect, test, vi } from 'vitest';

vi.mock('@inertiajs/svelte', () => ({
    Link: vi.fn(),
}));

import GameHeader from './GameHeader.svelte';

describe('GameHeader', () => {
    beforeEach(() => {
        vi.stubGlobal(
            'route',
            vi.fn((name: string, params?: Record<string, unknown>) => {
                if (name === 'track.external-project' && params) {
                    return `/track?game_id=${params.game_id}&url=${encodeURIComponent(String(params.url ?? ''))}`;
                }
                return `/${name}`;
            }),
        );
    });

    test('renders both Steam and itch.io links and best-price store label for dual-platform games', () => {
        render(GameHeader, {
            props: {
                game: {
                    id: 77,
                    name: 'Dual Store VN',
                    effective_name: 'Dual Store VN',
                    platform: 'steam',
                    primary_url: 'https://store.steampowered.com/app/123456/Dual_Store_VN/',
                    store_platforms: ['steam', 'itch_io'],
                    store_links: [
                        { platform: 'steam', url: 'https://store.steampowered.com/app/123456/Dual_Store_VN/' },
                        { platform: 'itch_io', url: 'https://creator.itch.io/dual-store-vn' },
                    ],
                    is_visible: true,
                    is_paid: true,
                    is_on_sale: true,
                    discount_percentage: 25,
                    formatted_original_price: '$14.99',
                    formatted_current_price: '$11.24',
                    best_price_platform: 'itch_io',
                },
                isAuthenticated: false,
                currentThumbnail: null,
                activePlatforms: { windows: true, linux: false, mac: false, android: false, web: false },
                supportedLanguages: [],
                facts: [],
                editPermissions: { canEdit: false, hasCustomPage: false, isOwner: false, isAdmin: false },
                previewingVisitorView: false,
                visitorName: 'Dual Store VN',
                visitorDescription: '',
                isUploadingThumbnail: false,
                onThumbnailUpload: vi.fn(),
                onPreviewingVisitorViewChange: vi.fn(),
                onViewModeUpdate: vi.fn(),
                onNameUpdate: vi.fn(),
                onContentUpdate: vi.fn(),
            },
        });

        const steamLink = screen.getByRole('link', { name: /Visit on Steam/i });
        const itchLink = screen.getByRole('link', { name: /Visit on itch\.io/i });

        expect(steamLink.getAttribute('href')).toContain(encodeURIComponent('https://store.steampowered.com/app/123456/Dual_Store_VN/'));
        expect(itchLink.getAttribute('href')).toContain(encodeURIComponent('https://creator.itch.io/dual-store-vn'));
        expect(screen.getByText('(-25%)')).toBeTruthy();
        expect(screen.getByText('on itch.io')).toBeTruthy();
        expect(screen.getByText('$11.24')).toBeTruthy();
    });
});
