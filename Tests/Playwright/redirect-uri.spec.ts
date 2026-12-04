import { test, expect, Page } from '@playwright/test';
import { loginToBackend, startBackendOAuth2Login } from './helpers/backend';
import { startFrontendOAuth2Login } from './helpers/frontend';
import { mockLogin, mockLoginAndCatchCallback } from './helpers/mockLogin';

/**
 * Providers that match redirect URIs exactly (e.g. AD FS) need a fixed URI without query.
 */
async function catchAuthorizationRequest(page: Page, start: () => Promise<void>): Promise<URL> {
    const authorizationRequest = page.waitForRequest((request) => /\/default\/authorize\?/.test(request.url()));
    await start();
    return new URL((await authorizationRequest).url());
}

function expectCallbackOf(callback: URL, redirectUri: string): void {
    expect(`${callback.origin}${callback.pathname}`).toBe(redirectUri);
    expect([...callback.searchParams.keys()].sort()).toEqual(['code', 'state']);
}

test.describe('Redirect URIs', () => {
    test('the backend login sends the backend login URI without query', async ({ page, baseURL }) => {
        const authorization = await catchAuthorizationRequest(page, () => startBackendOAuth2Login(page, 'mock'));

        const redirectUri = authorization.searchParams.get('redirect_uri');
        expect(redirectUri).toBe(`${baseURL}/typo3/login`);
        expectCallbackOf(await mockLoginAndCatchCallback(page, 'be-linked'), redirectUri!);
    });

    test('the backend linking sends the backend linking URI without query', async ({ page, baseURL }) => {
        await loginToBackend(page, 'mock', 'be-linker', 'BE linker');
        const setupModuleHref = await page.locator('a[href*="/module/user/setup"]').first().getAttribute('href');
        await page.goto(setupModuleHref!);
        await page.goto((await page.locator('a[href*="/oauth2/manage/providers"]').getAttribute('href'))!);

        const popupPromise = page.waitForEvent('popup');
        await page.locator('#mock-be-provider button[data-oauth2-provider]').click();
        const popup = await popupPromise;
        await popup.waitForURL(/\/default\/authorize\?/);

        const redirectUri = new URL(popup.url()).searchParams.get('redirect_uri');
        expect(redirectUri).toBe(`${baseURL}/typo3/oauth2/callback/handle`);
        expectCallbackOf(await mockLoginAndCatchCallback(popup, 'be-linker-second-identity'), redirectUri!);
    });

    // The German site language uses its felogin page as callback slug
    for (const [loginPath, callbackPath] of [['/login', '/_oauth2'], ['/de/login', '/de/login']] as const) {
        test(`the frontend login on ${loginPath} sends ${callbackPath} without query`, async ({ page, baseURL }) => {
            const authorization = await catchAuthorizationRequest(page, () => startFrontendOAuth2Login(page, loginPath, 'mock'));

            const redirectUri = authorization.searchParams.get('redirect_uri');
            expect(redirectUri).toBe(`${baseURL}${callbackPath}`);
            expectCallbackOf(await mockLoginAndCatchCallback(page, 'fe-linked'), redirectUri!);
        });
    }

    test('the frontend linking sends the frontend login URI without query', async ({ page, baseURL }) => {
        await startFrontendOAuth2Login(page, '/login', 'mock');
        await mockLogin(page, 'fe-linked');
        await page.goto('/account');

        const authorization = await catchAuthorizationRequest(page, () => page.locator('#mock-fe-provider a.btn-success').click());

        const redirectUri = authorization.searchParams.get('redirect_uri');
        expect(redirectUri).toBe(`${baseURL}/_oauth2`);
        expectCallbackOf(await mockLoginAndCatchCallback(page, 'fe-linked-second-identity'), redirectUri!);
    });
});
