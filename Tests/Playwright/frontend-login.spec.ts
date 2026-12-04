import { test, expect, Page, Response } from '@playwright/test';
import {
    expectFrontendLoggedIn,
    expectFrontendNotLoggedIn,
    startFrontendOAuth2Login,
    startFrontendOAuth2LoginWithTamperedProvider,
} from './helpers/frontend';
import { mockLogin, mockLoginAndCatchCallback, withQueryParameter } from './helpers/mockLogin';

test.describe('Frontend login', () => {
    test('a linked user logs in with the felogin button and returns to the login page', async ({ page }) => {
        await startFrontendOAuth2Login(page, '/login', 'mock');
        await mockLogin(page, 'fe-linked');

        await expect(page).toHaveURL(/^http:\/\/[^/]+\/login\?tx_felogin_login/);
        await expectFrontendLoggedIn(page, 'fe-linked');
    });

    test('a linked user logs in with a login link and returns to the login page', async ({ page }) => {
        await page.goto('/login?logintype=login&oauth2-provider=mock');
        await mockLogin(page, 'fe-linked');

        await expect(page).toHaveURL(/^http:\/\/[^/]+\/login$/);
        await expectFrontendLoggedIn(page, 'fe-linked');
    });

    test('felogin only offers the providers enabled for the site language', async ({ page }) => {
        await page.goto('/login');
        await expect(page.locator('button[name="oauth2-provider"]')).toHaveText(['Mock', 'Mock FE']);

        await page.goto('/de/login');
        await expect(page.locator('button[name="oauth2-provider"]')).toHaveText(['Mock']);
    });

    for (const [loginPath, providerId, reason] of [
        ['/login', 'mock-be', 'a provider without frontend scope'],
        ['/de/login', 'mock-fe', 'a provider not enabled for the site language'],
    ] as const) {
        test(`${reason} cannot start a login`, async ({ page }) => {
            await startFrontendOAuth2LoginWithTamperedProvider(page, loginPath, providerId);

            await expect(page).not.toHaveURL(/\/\/oidc\./);
            await expectFrontendNotLoggedIn(page, loginPath);
        });
    }

    test('a linked user outside the storage folder of the site does not log in', async ({ page }) => {
        await startFrontendOAuth2Login(page, '/login', 'mock');
        await mockLogin(page, 'fe-otherpid');

        await expect(page).toHaveURL(/^http:\/\/[^/]+\/login\?tx_felogin_login/);
        await expectFrontendNotLoggedIn(page, '/login');
    });

    test('a site without frontend user storage fails with an exception', async ({ page }) => {
        await startFrontendOAuth2Login(page, '/second/login', 'mock');
        const callbackResponse = page.waitForResponse((response) => response.url().includes('/second/_oauth2?code='));
        await mockLogin(page, 'fe-linked');

        expect((await callbackResponse).status()).toBe(500);
        await expect(page.locator('body')).toContainText('1646040939');
    });

    test('a login from a translated page returns to the translated login page', async ({ page }) => {
        await startFrontendOAuth2Login(page, '/de/login', 'mock');
        await mockLogin(page, 'fe-linked');

        await expect(page).toHaveURL(/^http:\/\/[^/]+\/de\/login\?tx_felogin_login/);
        await expectFrontendLoggedIn(page, 'fe-linked');
    });

    test('a callback in the format of earlier versions logs in', async ({ page }) => {
        await page.goto('/login?logintype=login&oauth2-provider=mock');
        const callback = await mockLoginAndCatchCallback(page, 'fe-linked');
        const legacyCallback = new URL(callback.href);
        legacyCallback.searchParams.set('oauth2-provider', 'mock');
        legacyCallback.searchParams.set('logintype', 'login');

        await page.goto(legacyCallback.href);

        await expect(page).toHaveURL(/^http:\/\/[^/]+\/login$/);
        await expectFrontendLoggedIn(page, 'fe-linked');
    });

    for (const [target, expectedPath] of [
        ['/account', '/account'],
        ['https://other.example.org/account', '/login'],
    ] as const) {
        test(`after-oauth2-redirect-uri ${target} ends the login on ${expectedPath}`, async ({ page, baseURL }) => {
            const redirectTarget = target.startsWith('/') ? `${baseURL}${target}` : target;
            await page.goto(`/login?logintype=login&oauth2-provider=mock&after-oauth2-redirect-uri=${encodeURIComponent(redirectTarget)}`);
            await mockLogin(page, 'fe-linked');

            await expect(page).toHaveURL(`${baseURL}${expectedPath}`);
            await page.goto('/login');
            await expectFrontendLoggedIn(page, 'fe-linked');
        });
    }

    // /de uses the felogin page as callback slug (oauth2_callback_slug: login)
    for (const loginPath of ['/login', '/de/login']) {
        for (const [name, tamper] of [
            ['a tampered state', (callback: URL) => withQueryParameter(callback, 'state', 'tampered')],
            ['a missing state', (callback: URL) => withQueryParameter(callback, 'state', null)],
            ['an error from the provider', (callback: URL) => {
                const errorCallback = new URL(`${callback.origin}${callback.pathname}`);
                errorCallback.searchParams.set('error', 'access_denied');
                errorCallback.searchParams.set('state', callback.searchParams.get('state')!);
                return errorCallback.href;
            }],
        ] as const) {
            test(`a callback with ${name} returns to ${loginPath} without login`, async ({ page, baseURL }) => {
                await page.goto(`${loginPath}?logintype=login&oauth2-provider=mock`);
                const callback = await mockLoginAndCatchCallback(page, 'fe-linked');

                const statuses = await followCallback(page, tamper(callback));

                expect(statuses).toEqual([302]);
                await expect(page).toHaveURL(`${baseURL}${loginPath}`);
                await expectOAuth2CookieRemoved(page);
                await expectFrontendNotLoggedIn(page, loginPath);
            });
        }
    }

    test('a rejected callback returns to the after-oauth2-redirect-uri target', async ({ page, baseURL }) => {
        await page.goto(`/login?logintype=login&oauth2-provider=mock&after-oauth2-redirect-uri=${encodeURIComponent(`${baseURL}/account`)}`);
        const callback = await mockLoginAndCatchCallback(page, 'fe-linked');

        const statuses = await followCallback(page, withQueryParameter(callback, 'state', 'tampered'));

        expect(statuses).toEqual([302]);
        await expect(page).toHaveURL(`${baseURL}/account`);
        await expectFrontendNotLoggedIn(page, '/login');
    });
});

/**
 * Open a callback and return the status codes it was answered with (a 404 or a rendered page would show here).
 */
async function followCallback(page: Page, url: string): Promise<number[]> {
    const statuses: number[] = [];
    const listener = (response: Response) => {
        if (response.url() === new URL(url).href) {
            statuses.push(response.status());
        }
    };
    page.on('response', listener);
    await page.goto(url);
    page.off('response', listener);
    return statuses;
}

async function expectOAuth2CookieRemoved(page: Page): Promise<void> {
    const cookies = await page.context().cookies();
    expect(cookies.filter((cookie) => cookie.name === 'fe_typo_user_oauth2')).toEqual([]);
}
