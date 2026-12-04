# TYPO3 OAuth2 login client (backend and frontend)

> [!IMPORTANT]
> **New versions are not on Packagist or TER yet.** The Packagist package `co-stack/typo3-oauth2-client` and the TER key `oauth2_client` are still being handed over from the previous maintainer. Until then, Packagist and TER only serve the old releases (4.0.6 and older).
>
> New versions are developed in this repository. To install one, add this repository to your project's `composer.json` first:
>
> ```bash
> composer config repositories.oauth2-client vcs https://github.com/xima-media/typo3-oauth2-client.git
> ```
>
> Then require the version you need:
>
> | Version | TYPO3 | Command | Before the tag exists |
> |---|---|---|---|
> | 4.0.7 (security fix) | 12.4, 13.4 | `composer require "co-stack/typo3-oauth2-client:^4.0.7"` | `4.x-dev` |
> | 5.0 release candidate | 13.4, 14.3 | `composer require "co-stack/typo3-oauth2-client:^5.0@RC"` | `dev-feature/v14` |
>
> If `4.0.7` or `5.0.0-rc.1` is not listed under [tags](https://github.com/xima-media/typo3-oauth2-client/tags) yet, require the branch from the last column instead, e.g. `composer require "co-stack/typo3-oauth2-client:4.x-dev"`. You don't need to change `minimum-stability`: `@RC` and the branch names allow the pre-release for this package only.
>
> Classic mode (TER) installations can't update until the handover is done. This notice will be removed then.

Allow your frontend and backend users to add login possibilities via any OAuth2 provider. Popular examples are Github or Gitlab, Google, Facebook or LinkedIn or classically self-hosted solutions like Keycloak.

The extension allows administrators/integrators to configure various providers and offers any frontend and/or backend user an interface to add their OAuth2 based login.

This extension is especially powerful in combination with the Multi-Factor Capabilities of TYPO3 as you can provide backend users with a single-sign-on login of their choice and add additional security of MFA
to TYPO3.

For more info, please refer to the documentation.

## Backend login

![Image of Dashboards](Documentation/Images/Backend/loginScreen.png)&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;![Image of Dashboards](Documentation/Images/Backend/configuredProviders.png)

## Frontend login

![Image of Dashboards](Documentation/Images/Frontend/loginScreen.png)&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;![Image of Dashboards](Documentation/Images/Frontend/configuredProviders.png)

## Quick Install

`composer req co-stack/typo3-oauth2-client`

## Issues & Contributions

Find the code at https://gitlab.com/co-stack.com/co-stack.com/typo3-extensions/typo3-oauth2-client

Report issues at https://gitlab.com/co-stack.com/co-stack.com/typo3-extensions/typo3-oauth2-client/-/issues

### Security

If you learn about a potential security issue, please **always** contact us via security@co-stack.com and please **do not** create a public visible issue.
Please always include the version number where you've discovered the issue.

Alternatively you can contact the TYPO3 Security Team via security@typo3.org.
Please always include the version number where you've discovered the issue.
For more details see [TYPO3 Security Team](https://typo3.org/community/teams/security/).
