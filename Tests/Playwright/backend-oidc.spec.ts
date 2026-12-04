import { test, expect, Page, Request } from '@playwright/test';
import { expectBackendLoggedIn, startBackendOAuth2Login } from './helpers/backend';
import { mockLogin } from './helpers/mockLogin';

function waitForAuthorizeRequest(page: Page): Promise<Request> {
    return page.waitForRequest((request) => request.method() === 'GET' && /\/default\/authorize$/.test(new URL(request.url()).pathname));
}

test.describe('Backend login with OpenID Connect discovery', () => {
    test('a provider configured by its issuer logs in with PKCE', async ({ page }) => {
        const authorizeRequest = waitForAuthorizeRequest(page);
        await startBackendOAuth2Login(page, 'mock-oidc');

        const authorizeUrl = new URL((await authorizeRequest).url());
        expect(authorizeUrl.searchParams.get('code_challenge_method')).toBe('S256');
        expect(authorizeUrl.searchParams.get('code_challenge')).not.toBeNull();
        expect(authorizeUrl.searchParams.get('scope')).toBe('openid email profile');

        // The mock rejects the token request unless it carries the matching code_verifier
        await mockLogin(page, 'be-linked');
        await expectBackendLoggedIn(page, 'BE linked');
    });

    test('a provider with manual endpoints logs in without PKCE', async ({ page }) => {
        const authorizeRequest = waitForAuthorizeRequest(page);
        await startBackendOAuth2Login(page, 'mock');

        const authorizeUrl = new URL((await authorizeRequest).url());
        expect(authorizeUrl.searchParams.has('code_challenge')).toBe(false);

        await mockLogin(page, 'be-linked');
        await expectBackendLoggedIn(page, 'BE linked');
    });
});
