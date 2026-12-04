.. include:: ../Includes.txt

.. _configuration:

=============
Configuration
=============

The providers are configured in PHP, in
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2_client']`. Put the
configuration in :file:`config/system/additional.php` (Composer) or
:file:`typo3conf/system/additional.php` (classic mode), so secrets can come
from environment variables.

.. contents::
   :local:
   :depth: 1

.. _configuration-example:

Complete example
================

One provider for backend and frontend, an OpenID Connect provider (here:
authentik) configured by its issuer:

.. code-block:: php
   :caption: config/system/additional.php

   use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;

   // Third-party providers redirect back to TYPO3 cross-site: the OAuth2
   // session cookie must be sent on that redirect (TYPO3 default for BE is "strict")
   $GLOBALS['TYPO3_CONF_VARS']['BE']['cookieSameSite'] = 'lax';

   $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2_client']['providers'] = [
       'authentik' => [
           'label' => 'Company SSO',
           'description' => 'Log in with your company account',
           'iconIdentifier' => 'actions-key',
           'scopes' => [
               Oauth2ProviderManager::SCOPE_BACKEND,
               Oauth2ProviderManager::SCOPE_FRONTEND,
           ],
           'issuer' => getenv('OAUTH2_AUTHENTIK_ISSUER'),
           'options' => [
               'clientId' => getenv('OAUTH2_AUTHENTIK_CLIENT_ID'),
               'clientSecret' => getenv('OAUTH2_AUTHENTIK_CLIENT_SECRET'),
           ],
       ],
   ];

The array key (``authentik``) is the *provider identifier*. It is part of the
redirect URIs and of every stored identity: do not change it once users have
linked their accounts.

.. _configuration-oidc:

OpenID Connect discovery
========================

With :confval:`issuer <provider-issuer>`, TYPO3 reads the endpoints from the
discovery document of the provider
(``<issuer>/.well-known/openid-configuration``) and sets the OpenID Connect
defaults:

.. list-table::
   :header-rows: 1

   *  -  Option
      -  Value
   *  -  ``urlAuthorize``, ``urlAccessToken``, ``urlResourceOwnerDetails``
      -  ``authorization_endpoint``, ``token_endpoint``, ``userinfo_endpoint``
         of the discovery document
   *  -  ``responseResourceOwnerId``
      -  ``'sub'``
   *  -  ``scopes``
      -  ``['openid', 'email', 'profile']``
   *  -  ``scopeSeparator``
      -  ``' '``
   *  -  ``pkceMethod``
      -  ``'S256'``

Every key set in :confval:`options <provider-options>` wins over these values.

The document is cached for a day in the cache ``oauth2_client`` (group
``system``). Its ``issuer`` must match the configured one; a missing or
additional trailing slash is accepted. Its endpoints must be absolute
``http(s)`` URLs. Without a ``userinfo_endpoint`` in the document, set
:confval:`options.urlResourceOwnerDetails <provider-options-urlresourceownerdetails>`.
If the document cannot be loaded or fails these checks, the login is stopped
and an error is logged. Check a provider with the
:ref:`CLI command <configuration-check>`.

Providers configured with endpoints, without ``issuer``, work as before.

.. _configuration-pkce:

PKCE
====

`PKCE <https://www.rfc-editor.org/rfc/rfc7636>`__ protects the authorization
code. Providers configured by :confval:`issuer <provider-issuer>` use it with
the method ``S256``. For providers with endpoints, set
:confval:`options.pkceMethod <provider-options-pkcemethod>` to ``'S256'``. To
turn it off for an issuer provider, set it to ``null``.

.. _configuration-http-client:

HTTP requests
=============

Requests to the provider (discovery, token, user info) use the TYPO3 HTTP
client, so the settings in :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']` apply,
for example ``proxy`` and ``verify``. Discovery always uses this client. For
token and user info requests, a provider that sets
:confval:`options.proxy <provider-options-proxy>`, ``options.timeout`` or the
``httpClient`` :confval:`collaborator <provider-collaborators>` keeps the
client of league/oauth2-client instead.

.. _configuration-provider-options:

Provider options
================

:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2_client']['providers'][<identifier>]`

.. confval:: label
   :name: provider-label
   :type: string
   :required: true

   Button label on the login screens and in the "Manage providers" views.
   An ``LLL:`` reference is translated.

.. confval:: description
   :name: provider-description
   :type: string
   :Default: ``''``

   Shown in the "Manage providers" views. An ``LLL:`` reference is translated.

.. confval:: iconIdentifier
   :name: provider-iconidentifier
   :type: string
   :Default: ``'actions-key'``

   A registered icon identifier. Register own icons in
   :file:`Configuration/Icons.php` of your site package.

.. confval:: implementationClassName
   :name: provider-implementationclassname
   :type: class-string
   :Default: ``\League\OAuth2\Client\Provider\GenericProvider::class``

   Provider class of league/oauth2-client. Composer installations can use a
   provider package, for example ``\League\OAuth2\Client\Provider\Github::class``
   from ``league/oauth2-github``. Classic mode ships the ``GenericProvider``
   only.

.. confval:: scopes
   :name: provider-scopes
   :type: array
   :Default: backend and frontend

   Where the provider is offered:
   :php:`Oauth2ProviderManager::SCOPE_BACKEND` (``'backend'``) and/or
   :php:`Oauth2ProviderManager::SCOPE_FRONTEND` (``'frontend'``). Not to be
   confused with the OAuth2 scopes in :confval:`options.scopes <provider-options-scopes>`.

.. confval:: issuer
   :name: provider-issuer
   :type: string
   :Default: ``''``

   Issuer URL of an OpenID Connect provider, for example
   ``https://auth.example.com/application/o/typo3/``. Endpoints and defaults
   come from its discovery document, see :ref:`configuration-oidc`.

.. confval:: options
   :name: provider-options
   :type: array
   :required: true

   Passed to the constructor of the provider class. The extension sets
   ``redirectUri`` itself. The keys below are the ones of the
   ``GenericProvider``; provider packages document their own.

.. confval:: options.clientId
   :name: provider-options-clientid
   :type: string
   :required: true

   Client ID of the application registered at the provider.

.. confval:: options.clientSecret
   :name: provider-options-clientsecret
   :type: string
   :required: true

   Client secret of the application registered at the provider.

.. confval:: options.urlAuthorize
   :name: provider-options-urlauthorize
   :type: string
   :required: true

   Authorization endpoint. Not needed with :confval:`issuer <provider-issuer>`.

.. confval:: options.urlAccessToken
   :name: provider-options-urlaccesstoken
   :type: string
   :required: true

   Token endpoint. Not needed with :confval:`issuer <provider-issuer>`.

.. confval:: options.urlResourceOwnerDetails
   :name: provider-options-urlresourceownerdetails
   :type: string
   :required: true

   Endpoint that returns the user (OpenID Connect: the user info endpoint).
   Not needed with :confval:`issuer <provider-issuer>`.

.. confval:: options.responseResourceOwnerId
   :name: provider-options-responseresourceownerid
   :type: string
   :Default: ``'id'``

   Field of the user info response that identifies the user. OpenID Connect
   providers return ``sub``.

.. confval:: options.scopes
   :name: provider-options-scopes
   :type: array
   :Default: none

   OAuth2 scopes to request, for OpenID Connect ``['openid', 'email', 'profile']``.

.. confval:: options.scopeSeparator
   :name: provider-options-scopeseparator
   :type: string
   :Default: ``','``

   Separator for the requested scopes. OpenID Connect providers expect ``' '``.

.. confval:: options.pkceMethod
   :name: provider-options-pkcemethod
   :type: string
   :Default: ``'S256'`` with :confval:`issuer <provider-issuer>`, else none

   PKCE method, ``'S256'`` or ``'plain'``. ``null`` turns PKCE off. See
   :ref:`configuration-pkce`.

.. confval:: options.proxy
   :name: provider-options-proxy
   :type: string

   Proxy for the HTTP requests to this provider, for example
   ``'127.0.0.1:8080'``. Without it, the proxy of the TYPO3 HTTP settings
   applies (:ref:`configuration-http-client`). With a proxy,
   ``options.verify => false`` turns off TLS verification (debugging only).
   See the `league/oauth2-client documentation
   <https://oauth2-client.thephpleague.com/usage/#using-a-proxy>`__.

.. confval:: collaborators
   :name: provider-collaborators
   :type: array

   Replaces collaborators of the provider, for example ``'httpClient'``. A
   string value is instantiated with :php:`GeneralUtility::makeInstance()`.

The ``GenericProvider`` also accepts ``accessTokenMethod``,
``accessTokenResourceOwnerId``, ``responseError`` and ``responseCode``.

.. _configuration-redirect-uris:

Redirect URIs
=============

The provider only redirects back to URIs you registered for the client.
TYPO3 uses three of them, the same for every provider, and none has a query
string. Providers that compare redirect URIs exactly (for example AD FS) accept
them.

Backend login
   ``https://example.com/typo3/login``

Backend linking (user settings)
   ``https://example.com/typo3/oauth2/callback/handle``

Frontend login and linking (plugin)
   ``https://example.com/_oauth2``

Where the URIs differ per installation:

*  The backend URIs use the host the backend is called with and its entry
   point (``/typo3``).
*  The frontend URI uses the base of the current **site language** and its
   :ref:`callback slug <configuration-frontend>` (default ``_oauth2``). A site
   with ``/de/`` as German base needs ``https://example.com/de/_oauth2`` as
   well. Register the frontend URI for every site and language that offers
   the provider.
*  Register only the URIs you use: the backend linking URI is needed only if
   backend users link providers in their user settings.

TYPO3 keeps provider, purpose and state of a pending login in the OAuth2
session, not in the URI. A callback that does not match the session of the
browser is rejected and logged.

The :ref:`CLI command <configuration-check>` prints the redirect URIs to
register, with the providers that use them.

.. _configuration-check:

Checking a provider
===================

.. code-block:: bash

   vendor/bin/typo3 oauth2:provider:check [<identifier>] [--base-url=https://www.example.com]

The command is read-only. For each provider (or the given one) it prints the
endpoints and the PKCE method, loads the discovery document of an
:confval:`issuer <provider-issuer>` provider (uncached) and checks its issuer.
Then it lists each redirect URI to register once, with the providers that use
it: backend login and linking, and the frontend URI of every site language
that enables a provider. The CLI does
not know the backend host: pass ``--base-url`` (scheme, host and the path of
the installation) for absolute backend URIs; the backend entry point
(``$GLOBALS['TYPO3_CONF_VARS']['BE']['entryPoint']``) is applied. The
exit code is ``1`` if a discovery document is unusable or the provider is not
configured.

.. _configuration-backend:

Backend
=======

Cookies
   TYPO3 stores the OAuth2 state in a session cookie that follows
   ``cookieSameSite`` of the backend. With the default ``strict``, the browser
   does not send it on the redirect from a provider on another site and the
   login fails. Set it to ``lax``:
   :php:`$GLOBALS['TYPO3_CONF_VARS']['BE']['cookieSameSite'] = 'lax';`
   (the frontend default is ``lax`` already).

Access rights
   Non-admin users need access to the module :guilabel:`User Settings`
   (``user_setup``) to link providers.

Hiding the setting
   User TSconfig can hide the "Manage OAuth2 providers" button:

   .. code-block:: typoscript

      # TYPO3 14.3
      setup.fields.oauth2_providers.disabled = 1
      # TYPO3 13.4
      setup.fields.tx_oauth2_client_configs.disabled = 1

Revoking links
   Administrators see the linked providers of a user in the backend user and
   frontend user records (field :guilabel:`OAuth2 Client Configuration`) and
   can deactivate them there. Non-admins need modify rights on
   ``tx_oauth2_feuser_provider_configuration`` to do this for frontend users.

.. _configuration-frontend:

Frontend
========

Site configuration
------------------

Each site enables its providers in the site configuration
(:guilabel:`Sites` > :guilabel:`Setup` on 14.3, :guilabel:`Site Management` >
:guilabel:`Sites` on 13.4), tab :guilabel:`Manage OAuth2 providers`. Each
site language has the same fields to override the site values.

.. figure:: ../Images/Frontend/siteConfiguration.png
   :class: with-shadow
   :alt: Site configuration tab "Manage OAuth2 providers" with enabled providers, callback slug and storage folder
   :width: 600px

   Frontend settings of a site

Enabled OAuth2 providers (``enabled_oauth2_providers``)
   Providers with the ``frontend`` scope that this site offers, in this order.

The OAuth2 callback slug (``oauth2_callback_slug``)
   Path of the frontend redirect URI, default ``_oauth2``. It may be the slug
   of the felogin page: a callback is recognised by its ``code``, ``state`` or
   ``error`` parameter, other requests render the page.

Storage Folder for Frontend Users (``oauth2_storage_pid``)
   **Required.** Only frontend users in this folder (not in subfolders) can
   log in or link a provider. Without it, a frontend OAuth2 login throws an
   exception. The list shows folders with :guilabel:`Contains Plugin` set to
   :guilabel:`Website Users`.

The same settings in :file:`config/sites/<site>/config.yaml`:

.. code-block:: yaml

   enabled_oauth2_providers: 'authentik,google'
   oauth2_callback_slug: '_oauth2'
   oauth2_storage_pid: 12
   languages:
     -
       languageId: 1
       base: /de/
       enabled_oauth2_providers: authentik

Login form
----------

felogin gets the variable ``{oauth2Providers}`` with the providers enabled for
the current site language. Add a second form to your felogin template
(:file:`Login/Login.fluid.html` on 14.3, :file:`Login/Login.html` on 13.4),
next to the username/password form. A separate form avoids the ``required``
attributes of the username and password fields:

.. code-block:: html

   <html xmlns:f="http://typo3.org/ns/TYPO3/CMS/Fluid/ViewHelpers"
         xmlns:core="http://typo3.org/ns/TYPO3/CMS/Core/ViewHelpers"
         data-namespace-typo3-fluid="true">

   <f:if condition="{oauth2Providers}">
       <f:form target="_top" fieldNamePrefix="" action="login">
           <f:form.hidden name="logintype" value="login"/>
           <f:for each="{oauth2Providers}" as="provider">
               <button type="submit" name="oauth2-provider" value="{provider.identifier}">
                   <core:icon identifier="{provider.iconIdentifier}"/> {provider.label}
               </button>
           </f:for>
       </f:form>
   </f:if>

felogin is not required. A link to any page that allows logins starts a login
as well: ``https://example.com/login?logintype=login&oauth2-provider=<identifier>``.
After the login, TYPO3 returns to that page.

Redirect after login
--------------------

To return to another page of the same site, add
``after-oauth2-redirect-uri=<absolute URL>`` to the login or linking link. This
is off by default, enable it with a feature flag:

.. code-block:: php

   $GLOBALS['TYPO3_CONF_VARS']['SYS']['features']['oauth2.frontend.login.afterOauth2RedirectUriFromQuery'] = true;

The URL must use the scheme and host of the current site language. Do not add
the parameter to the registered redirect URIs.

"Manage OAuth2 providers" plugin
--------------------------------

Add the content element :guilabel:`Manage OAuth2 providers`
(``oauth2client_manageproviders``) to a page for logged-in users, for example
the profile page. It lists the providers enabled for the site; users activate
and deactivate them there.

.. _configuration-templates:

Templates
=========

Frontend plugin
   Override the templates with TypoScript and copy
   :file:`Resources/Private/Templates/Frontend/ManageProviders/List.html` and
   :file:`Resources/Private/Partials/Frontend/ManageProviders/ProviderItem.html`:

   .. code-block:: typoscript

      plugin.tx_oauth2client.view {
          templateRootPaths.100 = EXT:site_package/Resources/Private/Templates/
          partialRootPaths.100 = EXT:site_package/Resources/Private/Partials/
      }

Backend login
   Add template paths for :file:`Resources/Private/Templates/Backend/Oauth2LoginProvider.html`:

   .. code-block:: php

      $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2_client']['view'] = [
          'templateRootPaths' => ['EXT:site_package/Resources/Private/Templates/Backend/'],
          'partialRootPaths' => ['EXT:site_package/Resources/Private/Partials/Backend/'],
          'layoutRootPaths' => ['EXT:site_package/Resources/Private/Layouts/Backend/'],
          // optional, default "Oauth2LoginProvider"
          'template' => 'Oauth2LoginProvider',
      ];

.. _configuration-providers:

Provider examples
=================

.. toctree::
   :maxdepth: 1
   :titlesonly:

   Authentik
   EntraId
   Keycloak
   Gitlab
   Github
   Google
   Hydra
