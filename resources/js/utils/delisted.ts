import { formatLocalDate } from '@/utils/date-formatting';

export type DelistedReason = 'page_removed' | 'password_protected' | 'no_downloads' | 'blocked';

const DELISTED_LABELS: Record<DelistedReason, string> = {
    page_removed: 'Removed from',
    password_protected: 'Password-protected on',
    no_downloads: 'No downloads on',
    blocked: 'Blocked on',
};

export function canReceiveUpdates(game: { is_paid?: boolean; delisted_at?: string | null }): boolean {
    return !game.is_paid && !game.delisted_at;
}

export function formatDelisted(reason: DelistedReason, delistedAt?: string | null): string {
    const since = formatLocalDate(delistedAt ?? null, { day: undefined });

    return `${DELISTED_LABELS[reason]} itch.io${since ? ` since ${since}` : ''}`;
}
