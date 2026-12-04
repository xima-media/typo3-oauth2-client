.. include:: ../Includes.txt

.. _configuration-authentik:

=========
authentik
=========

authentik is an OpenID Connect provider: configure it by its issuer.

At authentik
============

#. :guilabel:`Applications` > :guilabel:`Applications` > :guilabel:`New Application`.
   Name the application, choose :guilabel:`OAuth2/OIDC` as provider type.
#. Configure the provider:

   *  :guilabel:`Client type`: ``Confidential``
   *  :guilabel:`Redirect URIs`: add the three
      :ref:`redirect URIs <configuration-redirect-uris>` as ``Strict`` entries,
      the frontend ones per site language. Once TYPO3 is configured,
      :ref:`oauth2:provider:check <configuration-check>` prints them. A
      ``Regex`` entry can cover several sites; escape the dots (``\.``) and
      anchor it (``^…$``).
   *  Keep the scope mappings ``openid``, ``email`` and ``profile``.
   *  Keep the :guilabel:`Issuer mode` ``Each provider has a different issuer``.
      With ``Same identifier is used for all providers``, the issuer is not
      the base of the discovery document URL.

#. Copy :guilabel:`Client ID` and :guilabel:`Client Secret` of the provider,
   and the :guilabel:`OpenID Configuration Issuer` of the application
   (``https://auth.example.com/application/o/<application slug>/``).

In TYPO3
========

.. code-block:: php
   :caption: config/system/additional.php

   $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2_client']['providers']['authentik'] = [
       'label' => 'authentik',
       'issuer' => getenv('OAUTH2_AUTHENTIK_ISSUER'),
       'options' => [
           'clientId' => getenv('OAUTH2_AUTHENTIK_CLIENT_ID'),
           'clientSecret' => getenv('OAUTH2_AUTHENTIK_CLIENT_SECRET'),
       ],
   ];

Endpoints, OpenID Connect scopes and PKCE come from the discovery document
(:ref:`configuration-oidc`). Check the configuration:

.. code-block:: bash

   vendor/bin/typo3 oauth2:provider:check authentik --base-url=https://www.example.com

Several environments
--------------------

Each environment (local, staging, production) gets its own authentik
application with its own redirect URIs. The configuration above stays the
same; only the environment variables differ:

.. code-block:: bash

   OAUTH2_AUTHENTIK_ISSUER=https://auth.example.com/application/o/project-staging/
   OAUTH2_AUTHENTIK_CLIENT_ID=…
   OAUTH2_AUTHENTIK_CLIENT_SECRET=…

Keep the client secret out of Git and the database. Do not enter it in the
extension configuration module either: that writes it to
:file:`config/system/settings.php`.

Identities
----------

TYPO3 stores ``sub`` as the identity. Its value depends on the
:guilabel:`Subject mode` of the provider: changing the mode later breaks
existing links.

Providers configured with endpoints
(``https://auth.example.com/application/o/authorize/`` etc.) keep working.
Switching them to ``issuer`` keeps the links, as the identity stays ``sub``.

See the `authentik OAuth2 provider documentation
<https://docs.goauthentik.io/add-secure-apps/providers/oauth2/>`__.
