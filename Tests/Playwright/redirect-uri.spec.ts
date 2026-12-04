import { test, expect, Page } from '@playwright/test';
import { startBackendOAuth2Login } from './helpers/backend';
import { mockLoginAndCatchCallback } from './helpers/mockLogin';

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
});
