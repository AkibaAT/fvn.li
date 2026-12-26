// @vitest-environment node
import { afterEach, describe, expect, test, vi } from 'vitest';
import type { RouteEdge } from '@/types/route-graph';
import { usePathfinderWorker } from './usePathfinderWorker.svelte';

const edges: RouteEdge[] = [
    { id: 'e1', source: 'start', target: 'mid', edge_type: 'flow' },
    { id: 'e2', source: 'mid', target: 'end', edge_type: 'flow' },
];

describe('usePathfinderWorker (SSR)', () => {
    afterEach(() => {
        usePathfinderWorker().terminate();
        vi.unstubAllGlobals();
    });

    test('never spawns a Worker during SSR even when globalThis.Worker exists (as in Bun)', async () => {
        const workerConstructor = vi.fn();
        vi.stubGlobal('Worker', workerConstructor);

        expect(typeof window).toBe('undefined');
        expect(typeof Worker).toBe('function');

        const pathfinder = usePathfinderWorker();
        pathfinder.clearCache();

        const path = await pathfinder.findPath('start', 'end', edges);

        expect(workerConstructor).not.toHaveBeenCalled();
        expect(path).toEqual([
            { nodeId: 'start', edge: null },
            { nodeId: 'mid', edge: edges[0] },
            { nodeId: 'end', edge: edges[1] },
        ]);
    });
});
