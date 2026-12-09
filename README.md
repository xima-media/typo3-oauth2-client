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
> If `4.0.7` or `5.0.0-rc.1` is not listed under [tags](https://github.com/xima-media/typo3-oauth2-client/tags) yet, require the branch from the last column instead, e.g. `composer require "co-stack/typo3-oauth2-client:4.x-dev"`. `dev-feature/v14` is aliased to `5.0.x-dev`, so packages requiring `^5.0` (e.g. `xima/xima-oauth2-extended`) accept it without an inline alias. You don't need to change `minimum-stability`: `@RC` and the branch names allow the pre-release for this package only.
>
> Classic mode (TER) installations can't update until the handover is done. This notice will be removed then.

[![Tests](https://github.com/xima-media/typo3-oauth2-client/actions/workflows/tests.yml/badge.svg)](https://github.com/xima-media/typo3-oauth2-client/actions/workflows/tests.yml)
[![Static Code Analysis](https://github.com/xima-media/typo3-oauth2-client/actions/workflows/sca.yml/badge.svg)](https://github.com/xima-media/typo3-oauth2-client/actions/workflows/sca.yml)

Backend and frontend users log in to TYPO3 with an OAuth2 / OpenID Connect provider such as authentik, Microsoft Entra ID, Keycloak, GitLab, GitHub or Google. Each user links the provider account to their existing TYPO3 account once (backend: user settings, frontend: plugin) and can then log in with it.

| Backend login | Frontend login |
|---|---|
| ![TYPO3 backend login screen with configured OAuth2 providers](Documentation/Images/Backend/loginScreen.png) | ![TYPO3 frontend login screen with configured OAuth2 providers](Documentation/Images/Frontend/loginScreen.png) |

| Backend: manage providers | Frontend: manage providers plugin |
|---|---|
| ![Backend module "OAuth2 providers" with an active and an inactive provider](Documentation/Images/Backend/configuredProviders.png) | ![Frontend plugin "Manage OAuth2 providers" with an active and an inactive provider](Documentation/Images/Frontend/configuredProviders.png) |

The extension does not create users. For user provisioning and group mapping, see the add-on [xima/xima-oauth2-extended](https://github.com/xima-media/xima-oauth2-extended).

## Supported versions

| Version | TYPO3      | PHP  | Support               |
|---------|------------|------|-----------------------|
| 5.x     | 13.4, 14.3 | 8.2+ | Features and bugfixes |
| 4.x     | 12.4, 13.4 | 8.1+ | Security fixes only   |

## Installation

```bash
composer require co-stack/typo3-oauth2-client
vendor/bin/typo3 extension:setup -e oauth2_client
```

On TYPO3 13.4, also `composer require typo3/cms-setup` if your project does not have it: backend users link their providers in its user settings.

Without Composer, install `oauth2_client` from the [TER](https://extensions.typo3.org/extension/oauth2_client). The TER package bundles `league/oauth2-client` with its `GenericProvider`.

## Minimal configuration

In `config/system/additional.php`, here for an OpenID Connect provider configured by its issuer (endpoints come from its discovery document, PKCE is on):

```php
$GLOBALS['TYPO3_CONF_VARS']['BE']['cookieSameSite'] = 'lax';

$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2_client']['providers']['authentik'] = [
    'label' => 'Company SSO',
    'issuer' => getenv('OAUTH2_AUTHENTIK_ISSUER'),
    'options' => [
        'clientId' => getenv('OAUTH2_AUTHENTIK_CLIENT_ID'),
        'clientSecret' => getenv('OAUTH2_AUTHENTIK_CLIENT_SECRET'),
    ],
];
```

Then register the redirect URIs at the provider (`vendor/bin/typo3 oauth2:provider:check` prints them) and, for the frontend, enable the provider and a user storage folder in the site configuration.

## Documentation

- [Introduction](Documentation/Introduction/Index.rst)
- [Installation](Documentation/Installation/Index.rst)
- [Configuration](Documentation/Configuration/Index.rst): all options, redirect URIs, site configuration, felogin template, provider examples ([authentik](Documentation/Configuration/Authentik.rst), [Microsoft Entra ID](Documentation/Configuration/EntraId.rst), [Keycloak](Documentation/Configuration/Keycloak.rst), [GitLab](Documentation/Configuration/Gitlab.rst), [GitHub](Documentation/Configuration/Github.rst), [Google](Documentation/Configuration/Google.rst), [Ory Hydra](Documentation/Configuration/Hydra.rst))
- [User guide](Documentation/UserGuide/Index.rst)
- [Upgrading to 5.0](Documentation/Upgrade/Index.rst)
- [Developer information](Documentation/Developers/Index.rst): events, local development, release
- [Changelog](CHANGELOG.md)

## Contributing

Requirements: DDEV and Docker.

```bash
ddev start
ddev init-typo3                 # fresh TYPO3 14.3 with mock OAuth2 providers and fixtures
ddev composer test:unit
ddev composer test:functional
ddev playwright test            # end-to-end tests against the mock OAuth2 server
ddev composer ci:sca
```

Backend: http://oauth2-client.ddev.site/typo3/ (`admin` / `Passw0rd!`). Details in the [developer information](Documentation/Developers/Index.rst#local-development).

## Credits

Developed and maintained by [XIMA Media GmbH](https://www.xima.de) & contributors. Originally developed by waldhacker and co-stack.

## License

[GPL-2.0-or-later](LICENSE)

## Issues & Contributions

Find the code at https://github.com/xima-media/typo3-oauth2-client

Report issues at https://github.com/xima-media/typo3-oauth2-client/issues

### Security

If you learn about a potential security issue, please **do not** create a public visible issue.
Contact the TYPO3 Security Team via security@typo3.org instead.
Please always include the version number where you've discovered the issue.
For more details see [TYPO3 Security Team](https://typo3.org/community/teams/security/).
