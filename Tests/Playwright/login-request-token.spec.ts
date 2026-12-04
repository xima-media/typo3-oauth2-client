import { test, expect, APIResponse, Page } from '@playwright/test';
import { loginToBackend, OAUTH2_LOGIN_PROVIDER, startBackendOAuth2Login } from './helpers/backend';
import { expectFrontendLoggedIn, expectFrontendNotLoggedIn, startFrontendOAuth2Login } from './helpers/frontend';
import { mockLogin, mockLoginAndCatchCallback } from './helpers/mockLogin';

const PASSWORD_LOGIN_PROVIDER = '1433416747';
const BE_ADMIN = { username: 'admin', userident: 'Passw0rd!' };
// Without a signed felogin pid, core looks up frontend users at pid 0
const FE_USER = { user: 'fe-password-root', pass: 'Passw0rd!' };
const FE_FORM_USER = { user: 'fe-password', pass: 'Passw0rd!' };

async function expectNoBackendSession(page: Page): Promise<void> {
    await page.goto('/typo3/main');
    await expect(page).toHaveURL(/\/typo3\/login/);
    await expect(page.locator('.scaffold-header')).toHaveCount(0);
}

function expectNoIdpRedirect(response: APIResponse): void {
    expect(response.headers()['location'] ?? '').not.toMatch(/\/\/oidc\./);
}

test.describe('Login request token: logins without a token are rejected', () => {
    test('a BE password POST without __RequestToken does not log in', async ({ page }) => {
        await page.request.post(`/typo3/login?loginProvider=${PASSWORD_LOGIN_PROVIDER}`, {
            form: { login_status: 'login', ...BE_ADMIN },
            maxRedirects: 0,
        });
        await expectNoBackendSession(page);
    });

    test('a FE felogin POST without __RequestToken does not log in', async ({ page }) => {
        await page.request.post('/login', { form: { logintype: 'login', ...FE_USER }, maxRedirects: 0 });
        await expectFrontendNotLoggedIn(page, '/login');
    });

    test('a BE POST with an unknown provider and credentials does not log in', async ({ page }) => {
        const response = await page.request.post(`/typo3/login?loginProvider=${OAUTH2_LOGIN_PROVIDER}`, {
            form: { login_status: 'login', 'oauth2-provider': 'unknown', ...BE_ADMIN },
            maxRedirects: 0,
        });
        expectNoIdpRedirect(response);
        await expectNoBackendSession(page);
    });

    test('a FE POST with an unknown provider and credentials does not log in', async ({ page }) => {
        const response = await page.request.post('/login', {
            form: { logintype: 'login', 'oauth2-provider': 'unknown', ...FE_USER },
            maxRedirects: 0,
        });
        expectNoIdpRedirect(response);
        await expectFrontendNotLoggedIn(page, '/login');
    });

    test('a FE POST with a configured provider and credentials neither logs in nor redirects to the IdP', async ({ page }) => {
        const response = await page.request.post('/login', {
            form: { logintype: 'login', 'oauth2-provider': 'mock', ...FE_USER },
            maxRedirects: 0,
        });
        expectNoIdpRedirect(response);
        await expectFrontendNotLoggedIn(page, '/login');
    });

    test('a BE POST with a configured provider without __RequestToken does not redirect to the IdP', async ({ page }) => {
        const response = await page.request.post(`/typo3/login?loginProvider=${OAUTH2_LOGIN_PROVIDER}`, {
            form: { login_status: 'login', 'oauth2-provider': 'mock' },
            maxRedirects: 0,
        });
        expectNoIdpRedirect(response);
        await expectNoBackendSession(page);
    });

    test('a BE callback opened in another browser does not log in', async ({ page, browser }) => {
        await startBackendOAuth2Login(page, 'mock');
        const callback = await mockLoginAndCatchCallback(page, 'be-linked');

        const victim = await (await browser.newContext()).newPage();
        await victim.goto(callback.href);
        await expectNoBackendSession(victim);
    });

    test('a FE callback opened in another browser does not log in', async ({ page, browser }) => {
        await startFrontendOAuth2Login(page, '/login', 'mock');
        const callback = await mockLoginAndCatchCallback(page, 'fe-linked');

        const victim = await (await browser.newContext()).newPage();
        await victim.goto(callback.href);
        await expectFrontendNotLoggedIn(victim, '/login');
    });
});

test.describe('Login request token: regular logins still work', () => {
    test('BE password login through the core form', async ({ page }) => {
        await page.goto(`/typo3/login?loginProvider=${PASSWORD_LOGIN_PROVIDER}`);
        await page.fill('#t3-username', BE_ADMIN.username);
        await page.fill('#t3-password', BE_ADMIN.userident);
        await page.click('#t3-login-submit');
        await expect(page.locator('.scaffold-header')).toBeVisible();
    });

    test('FE password login through the core felogin form', async ({ page }) => {
        await page.goto('/login-password');
        await page.fill('input[name="user"]', FE_FORM_USER.user);
        await page.fill('input[name="pass"]', FE_FORM_USER.pass);
        await page.locator('input[type="submit"], button[type="submit"]').first().click();
        await page.goto('/login-password');
        await expectFrontendLoggedIn(page, FE_FORM_USER.user);
    });

    test('BE OAuth2 login', async ({ page }) => {
        await loginToBackend(page, 'mock', 'be-linked', 'BE linked');
    });

    test('FE OAuth2 login with the felogin form button', async ({ page }) => {
        await startFrontendOAuth2Login(page, '/login', 'mock');
        await mockLogin(page, 'fe-linked');
        await expectFrontendLoggedIn(page, 'fe-linked');
    });

    test('FE OAuth2 login with a GET start link', async ({ page }) => {
        await page.goto('/login?logintype=login&oauth2-provider=mock');
        await mockLogin(page, 'fe-linked');
        await expectFrontendLoggedIn(page, 'fe-linked');
    });
});
