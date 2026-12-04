import { test, expect, Page } from '@playwright/test';
import { expectFrontendLoggedIn, expectFrontendNotLoggedIn, startFrontendOAuth2Login } from './helpers/frontend';
import { mockLogin, mockLoginAndCatchCallback, withQueryParameter } from './helpers/mockLogin';

async function loginToFrontend(page: Page, providerId: string, persona: string): Promise<void> {
    await startFrontendOAuth2Login(page, '/login', providerId);
    await mockLogin(page, persona);
}

test.describe('Frontend manage providers plugin', () => {
    test('a user links a provider, logs in with it and deactivates it', async ({ page, browser }) => {
        await loginToFrontend(page, 'mock', 'fe-linked');
        await expectFrontendLoggedIn(page, 'fe-linked');

        await page.goto('/account');
        await expect(page.locator('#mock-provider a.btn-danger')).toBeVisible();
        await page.locator('#mock-fe-provider a.btn-success').click();
        await mockLogin(page, 'fe-linked-second-identity');

        await expect(page).toHaveURL(/\/account/);
        await expect(page.locator('#mock-fe-provider a.btn-danger')).toBeVisible();

        const otherContext = await browser.newContext();
        const otherPage = await otherContext.newPage();
        await loginToFrontend(otherPage, 'mock-fe', 'fe-linked-second-identity');
        await expectFrontendLoggedIn(otherPage, 'fe-linked');
        await otherContext.close();

        await page.locator('#mock-fe-provider a.btn-danger').click();
        await expect(page.locator('#mock-fe-provider a.btn-success')).toBeVisible();

        const thirdContext = await browser.newContext();
        const thirdPage = await thirdContext.newPage();
        await loginToFrontend(thirdPage, 'mock-fe', 'fe-linked-second-identity');
        await expectFrontendNotLoggedIn(thirdPage, '/login');
        await thirdContext.close();
    });

    test('the plugin lists no providers for a guest', async ({ page }) => {
        await page.goto('/account');

        await expect(page.locator('#mock-provider')).toHaveCount(0);
    });

    for (const [name, tamper] of [
        ['an invalid state', (callback: URL) => withQueryParameter(callback, 'state', 'tampered')],
        ['an error from the provider', (callback: URL) => {
            const errorCallback = new URL(`${callback.origin}${callback.pathname}`);
            errorCallback.searchParams.set('error', 'access_denied');
            errorCallback.searchParams.set('state', callback.searchParams.get('state')!);
            return errorCallback.href;
        }],
    ] as const) {
        test(`a linking callback with ${name} returns to the plugin page without linking`, async ({ page, baseURL }) => {
            await loginToFrontend(page, 'mock', 'fe-linked');
            await expectFrontendLoggedIn(page, 'fe-linked');
            await page.goto('/account');
            await page.locator('#mock-fe-provider a.btn-success').click();
            const callback = await mockLoginAndCatchCallback(page, 'fe-linked-second-identity');

            const callbackResponse = page.waitForResponse((response) => response.url() === new URL(tamper(callback)).href);
            await page.goto(tamper(callback));

            const response = await callbackResponse;
            expect(response.status()).toBe(302);
            // The plugin page starts a new OAuth2 session right away, so check the callback response itself
            expect(await response.headerValue('set-cookie')).toMatch(/fe_typo_user_oauth2=deleted;/);
            await expect(page).toHaveURL(`${baseURL}/account`);
            // The plugin lists providers for logged-in users only
            await expect(page.locator('#mock-fe-provider a.btn-success')).toBeVisible();
        });
    }
});
