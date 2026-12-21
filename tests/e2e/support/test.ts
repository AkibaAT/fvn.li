import { expect, test as base } from '@playwright/test';

export * from '@playwright/test';

export const test = base.extend({
    page: async ({ page }, use) => {
        // Server-rendered controls ignore input until hydration.
        const hydrated = () => expect(page.locator('html[data-hydrated], html:not(:has(#app))')).toBeAttached();
        const goto = page.goto.bind(page);
        const reload = page.reload.bind(page);

        page.goto = async (...args) => {
            const response = await goto(...args);
            await hydrated();
            return response;
        };
        page.reload = async (...args) => {
            const response = await reload(...args);
            await hydrated();
            return response;
        };

        await use(page);
    },
});
