.. include:: ../Includes.txt

.. _developer-identity-service:

================
Identity service
================

An identity links a remote user (provider ID + resource owner ID) to a TYPO3
backend or frontend user. The extension stores identities in
``tx_oauth2_beuser_provider_configuration`` and
``tx_oauth2_feuser_provider_configuration``. Do not read or write these tables
yourself: use ``Waldhacker\Oauth2Client\Identity\IdentityService``. It is the
only part of this extension (besides the PSR-14 events) that is public API.

Use it in a :ref:`lookup event listener <developer-events>` that creates users
on the fly, or in a command that synchronises users from a directory.

.. contents::
   :local:
   :depth: 1

Scopes and storage folders
==========================

Every method takes a ``Waldhacker\Oauth2Client\Identity\UserScope``:
``UserScope::Backend`` or ``UserScope::Frontend``.

Frontend identities belong to the storage folder of the frontend user. The
same remote user can be linked to one ``fe_users`` record per storage folder,
for example once per site. Lookups in the frontend scope therefore need the
storage folder (``$storagePid``, the ``oauth2_storage_pid`` of the site);
backend lookups must not pass one. A wrong combination throws an
``\InvalidArgumentException``.

Methods
=======

``findUser(UserScope $scope, string $provider, string $identifier, ?int $storagePid = null): ?array``
   Returns the enabled user (not deleted, not disabled, within start and end
   time) linked to the identity, as a full database row. Returns ``null`` if
   no user or more than one user holds the identity; the second case is
   logged as a warning. Several identity rows of the same user count as one
   match. The login uses this method.

``isLinked(UserScope $scope, string $provider, string $identifier, ?int $storagePid = null): bool``
   ``true`` if any user that is not deleted holds the identity, also a
   disabled or expired one. Use it to tell "linked, but not allowed to log in"
   from "unknown remote user" before you create a new user.

``link(UserScope $scope, string $provider, string $identifier, int $userUid): void``
   Links the identity to the user and updates the ``tx_oauth2_client_configs``
   counter of the user. Calling it again for the same user changes nothing.
   Throws ``Waldhacker\Oauth2Client\Identity\IdentityAlreadyLinkedException``
   if another user (frontend: in the same storage folder) holds the identity,
   and ``\InvalidArgumentException`` for an empty provider or identifier or an
   unknown or deleted user. It needs no logged-in backend user, so it works
   during login and on the command line.

``unlink(UserScope $scope, string $provider, string $identifier, int $userUid): void``
   Removes the identity from the user and updates the counter. Unlinking an
   identity the user does not hold changes nothing.

``listIdentities(UserScope $scope, string $provider, ?int $storagePid = null): array``
   All identities of one provider that belong to users that are not deleted,
   as a list of ``['identifier' => string, 'userUid' => int]`` pairs.

Example
=======

A listener that creates a frontend user for an unknown remote user and links
it:

.. code-block:: php
   :caption: EXT:site_package/Classes/EventListener/CreateFrontendUser.php

   namespace MyVendor\SitePackage\EventListener;

   use TYPO3\CMS\Core\Attribute\AsEventListener;
   use TYPO3\CMS\Core\Site\Entity\Site;
   use Waldhacker\Oauth2Client\Events\FrontendUserLookupEvent;
   use Waldhacker\Oauth2Client\Identity\IdentityService;
   use Waldhacker\Oauth2Client\Identity\UserScope;

   #[AsEventListener]
   final readonly class CreateFrontendUser
   {
       public function __construct(private IdentityService $identityService) {}

       public function __invoke(FrontendUserLookupEvent $event): void
       {
           if ($event->getTypo3User() !== null) {
               return;
           }
           $provider = $event->getProviderId();
           $remoteId = (string)$event->getRemoteUser()->getId();
           // Same storage folder as the login: the language setting wins over the site setting
           $site = $event->getSite();
           $storagePid = (int)($event->getLanguage()?->toArray()['oauth2_storage_pid'] ?? 0)
               ?: ($site instanceof Site ? (int)($site->getConfiguration()['oauth2_storage_pid'] ?? 0) : 0);
           if ($storagePid === 0) {
               return;
           }

           // A disabled or expired user holds this identity: do not create a second one
           if ($this->identityService->isLinked(UserScope::Frontend, $provider, $remoteId, $storagePid)) {
               return;
           }

           $userUid = $this->createUser($event, $storagePid);
           $this->identityService->link(UserScope::Frontend, $provider, $remoteId, $userUid);
           $user = $this->identityService->findUser(UserScope::Frontend, $provider, $remoteId, $storagePid);
           if ($user !== null) {
               $event->setTypo3User($user);
           }
       }

       private function createUser(FrontendUserLookupEvent $event, int $storagePid): int
       {
           // insert an fe_users row in $storagePid from $event->getRemoteUser()->toArray()
           // and return its uid
       }
   }

Logging
=======

A failed login writes one warning with the provider ID, the reason and, once
known, the remote user ID, for example ``OAuth2 backend login failed: the state
does not match the session``. An identity held by several users adds a
warning with their user IDs. Tokens and claims are never logged. TYPO3 writes
warnings to :file:`var/log/` by default; to route them elsewhere, configure
``$GLOBALS['TYPO3_CONF_VARS']['LOG']['Waldhacker']['Oauth2Client']['writerConfiguration']``.
