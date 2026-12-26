import { afterEach, describe, expect, test, vi } from 'vitest';
import type { RouteEdge } from '@/types/route-graph';
import { usePathfinderWorker } from './usePathfinderWorker.svelte';

const edges: RouteEdge[] = [
    { id: 'e1', source: 'start', target: 'mid', edge_type: 'flow' },
    { id: 'e2', source: 'mid', target: 'end', edge_type: 'flow' },
];

describe('usePathfinderWorker', () => {
    afterEach(() => {
        usePathfinderWorker().terminate();
        vi.unstubAllGlobals();
    });

    test('clearCache does not spawn a worker before one has been initialized', () => {
        const workerConstructor = vi.fn();
        vi.stubGlobal('Worker', workerConstructor);

        usePathfinderWorker().clearCache();

        expect(workerConstructor).not.toHaveBeenCalled();
    });

    test('uses the web worker lazily in browser environments and forwards clearCache to it', async () => {
        const postMessage = vi.fn();
        const terminate = vi.fn();
        const workerInstance: {
            onmessage: ((event: MessageEvent) => void) | null;
            onerror: ((event: ErrorEvent) => void) | null;
            postMessage: typeof postMessage;
            terminate: typeof terminate;
        } = {
            onmessage: null,
            onerror: null,
            postMessage,
            terminate,
        };

        const WorkerStub = vi.fn(function () {
            return workerInstance;
        });

        vi.stubGlobal('Worker', WorkerStub);

        const pathfinder = usePathfinderWorker();
        const resultPromise = pathfinder.findPath('start', 'end', edges);

        expect(WorkerStub).toHaveBeenCalledTimes(1);
        expect(postMessage).toHaveBeenCalledWith(
            expect.objectContaining({
                type: 'findPath',
                startNodeId: 'start',
                targetNodeId: 'end',
                edges,
            }),
        );

        const { requestId } = postMessage.mock.calls[0][0] as { requestId: string };
        const expectedPath = [
            { nodeId: 'start', edge: null },
            { nodeId: 'mid', edge: edges[0] },
            { nodeId: 'end', edge: edges[1] },
        ];
        workerInstance.onmessage?.({ data: { type: 'pathResult', requestId, path: expectedPath } } as MessageEvent);

        await expect(resultPromise).resolves.toEqual(expectedPath);

        pathfinder.clearCache();
        expect(postMessage).toHaveBeenLastCalledWith({ type: 'clearCache' });

        pathfinder.terminate();
        expect(terminate).toHaveBeenCalledTimes(1);
    });

    test('falls back to synchronous pathfinding when Worker is unavailable', async () => {
        vi.stubGlobal('Worker', undefined);

        const path = await usePathfinderWorker().findPath('start', 'end', edges);

        expect(path).toEqual([
            { nodeId: 'start', edge: null },
            { nodeId: 'mid', edge: edges[0] },
            { nodeId: 'end', edge: edges[1] },
        ]);
    });
});
