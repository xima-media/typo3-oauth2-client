# Changelog


## 5.0.0 (unreleased)

### Breaking

* Drop TYPO3 v12 support, require PHP 8.2 [Maik Schneider]

* Remove the upgrade wizard that renamed the 1.x table `tx_oauth2_client_configs`: update 1.x installations to 4.x and run its wizard first [Maik Schneider]

* Suggest `typo3/cms-setup` instead of requiring it: Composer installations on TYPO3 13.4 need it to manage providers in the user settings [Maik Schneider]

* Send fixed redirect URIs without query string, the same for every provider: `/typo3/login`, `/typo3/oauth2/callback/handle` and `<language base>/<callback slug>` for frontend login and linking. Register them at every provider before updating, see "Redirect URIs" in the upgrade guide [Maik Schneider]

* Keep the core request token check for password logins (security fix, also in 4.0.7). Only OAuth2 login callbacks that match the pending authorization of the session and frontend OAuth2 login starts without credentials skip it. Custom password login forms must send the core `__RequestToken`, as the core login forms do [Maik Schneider]

### Features

* Add the `IdentityService` API to find, link and unlink identities of backend and frontend users; the logins and the linking flows use it [Maik Schneider]

* Log a warning with provider and remote user ID for every failed login [Maik Schneider]

* Configure OpenID Connect providers by their issuer: endpoints and defaults come from the discovery document, which is cached [Maik Schneider]

* Use PKCE (`S256` by default for issuer providers, `options.pkceMethod` for others); the code verifier is kept in the OAuth2 session [Maik Schneider]

* Send requests to the provider with the TYPO3 HTTP client, so the TYPO3 proxy and TLS settings apply [Maik Schneider]

* Add the read-only command `oauth2:provider:check` that checks the discovery document and prints the redirect URIs of a provider [Maik Schneider]

### Bugfixes

* Log in users whose identity is linked several times to the same account instead of rejecting them as ambiguous [Maik Schneider]

* Refuse to link a provider account that another user already uses, which used to block the login of both users [Maik Schneider]

* Register the "manage providers" user setting under its own name, so saving user settings on TYPO3 v14 cannot move another user's identity [Maik Schneider]

* Keep frontend logins started by a link working on TYPO3 v14 [Maik Schneider]

* Allow installations without Composer on TYPO3 v14.3, where EXT:setup is part of EXT:backend [Maik Schneider]

* Resolve provider callbacks against the OAuth2 session only: provider, purpose and redirect URI come from the pending authorization, the state is used once, and a callback without OAuth2 session writes nothing [Maik Schneider]

* Send the user back to the start page after a rejected frontend callback or a provider error instead of rendering the callback slug, without repeating a form submission [Maik Schneider]

### Tasks

* TYPO3 v14 compatibility (13.4 and 14.3) [Maik Schneider]

* Replace the functional test harness with unit, functional and Playwright end-to-end tests on TYPO3 13.4 and 14.3 [Maik Schneider]

* Run tests and static code analysis on GitHub Actions; remove the outdated CI and TER publish workflows [Maik Schneider]

* Bundle `league/oauth2-client` in the TER package with `eliashaeussler/typo3-vendor-bundler`; CI checks that the bundle matches `composer.json` [Maik Schneider]

* Ship the GPL-2.0 text that matches the declared `GPL-2.0-or-later` licence; credits go to XIMA Media GmbH & contributors [Maik Schneider]


## 4.0.0 (2025-02-12)

### Tasks

* TYPO3 v13 compatibility [Sebastian Fischer, Oliver Eglseder]


## 3.0.0 (2025-02-12)

### Tasks

* TYPO3 v12 compatibility [Ralf Zimmermann, Maik Schneider]


## 2.1.1 (2023-03-04)

### Tasks

* Remove unused code. [Ralf Zimmermann]

* Make psalm happy. [Ralf Zimmermann]

### Other

* Merge tag '2.1.0' into develop. [Ralf Zimmermann]

  2.1.0


## 2.1.0 (2023-03-04)

### Features

* Overwritable login provider templates #12. [Ralf Zimmermann]

### Tasks

* Update 2.1.0. [Ralf Zimmermann]

### Other

* Merge branch 'release/2.1.0' into main. [Ralf Zimmermann]

* Merge tag '2.0.2' into develop. [Ralf Zimmermann]

  2.0.2


## 2.0.2 (2023-03-04)

### Bugfixes

* Load dependencies in non composer mode #6 #14 (#16) [waldhacker-joerg]

  * [BUGFIX] The missing classes are now included via the ext_emconf.php
  autoloader configuration. #6  #14

  * [TASK] TYPO3 v10 non composer compatibility

  ---------

### Tasks

* Update changelog. [Ralf Zimmermann]

* Version 2.0.2. [Ralf Zimmermann]

* Fix license. [Ralf Zimmermann]

### Other

* Merge branch 'release/2.0.2' into main. [Ralf Zimmermann]

* Merge tag '2.0.1' into develop. [Ralf Zimmermann]

  2.0.1


## 2.0.1 (2022-09-20)

### Bugfixes

* Fix missing fe_login flexform data within functional tests. [Ralf Zimmermann]

* Fix query restriction errors in cli mode #8. [Ralf Zimmermann]

* PHP 8 compatibility in authentication services #10. [Ralf Zimmermann]

### Tasks

* Prepare release 2.0.1. [Ralf Zimmermann]

### Other

* Merge branch 'release/2.0.1' into main. [Ralf Zimmermann]

* Merge tag '2.0.0' into develop. [waldhacker1]

  2.0.0


## 2.0.0 (2022-04-02)

### Features

* Frontend integration (#5) [Ralf Zimmermann]

  * [FEATURE] Frontend integration

  * [TASK] TYPO3 v10 compat

  * [FEATURE] Add redirect from query

  * [DOCS] Add frontend integration docs

### Tasks

* Prepare release 2.0.0. [waldhacker1]

### Other

* Merge branch 'release/2.0.0' into main. [waldhacker1]

* [DOCS] Add more frontend integration docs. [waldhacker1]

* Merge tag '1.0.1' into develop. [waldhacker1]

  1.0.1


## 1.0.1 (2022-03-11)

### Bugfixes

* PasteUpdate not always string. move ce in backend. [Fabian Auer]

### Tasks

* Prepare release 1.0.1. [waldhacker1]

* Change phpstan baseline. [waldhacker1]

* Remove deprecated psalm config. [Ralf Zimmermann]

* Check if SESSION exists. [Fabian Auer]

### Other

* Merge branch 'release/1.0.1' into main. [waldhacker1]

* Merge pull request #4 from huersch/main. [Ralf Zimmermann]

  [BUGFIX] Avoid PHP warnings and enable moving CEs in backend

* Merge pull request #2 from huersch/patch-1. [Ralf Zimmermann]

  typo in event FQCN. remove leading backslash

* Typo in event FQCN. remove leading backslash. [Fabian Auer]


## 1.0.0 (2021-07-11)

### Features

* Add local dev env. [Susanne Moog]

* Add Documentation. [Susanne Moog]

* Initial version. [Susanne Moog]

### Bugfixes

* Harden config handling. [Susanne Moog]

### Security

* [SECURITY] Restrict read/write access to tx_oauth2_client_configs. [Ralf Zimmermann]

### Tasks

* Fix ext_emconf. [Susanne Moog]

* Prepare Release. [Susanne Moog]

* Add TER release capabilities. [Susanne Moog]

* Add Readme. [Susanne Moog]

* Add Readme. [Susanne Moog]

* Fix ci errors. [Ralf Zimmermann]

* Fix ci errors. [Ralf Zimmermann]

* Use correct host. [Susanne Moog]

* Use correct image name. [Susanne Moog]

* Try docker runner. [Susanne Moog]

* Add runner tags. [Susanne Moog]

* Remove superfluous typoscript linting. [Susanne Moog]

* Fix tag. [Susanne Moog]

* Switch base image. [Susanne Moog]

* Add platform. [Susanne Moog]

* Switch composer image. [Susanne Moog]

* Add .gitlab internal pipeline. [Susanne Moog]

* Update changelog paths. [Susanne Moog]

* Add Changelog. [Susanne Moog]

### Other

* Merge branch 'security/restrict-config-edit' into 'main' [Susanne Moog]

  [SECURITY] Restrict read/write access to tx_oauth2_client_configs

  See merge request waldhacker/typo3/oauth2-client!1
