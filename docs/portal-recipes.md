# Portal recipes

How to build the frontend that a [portal](portal.md)'s people use: an application where your
customers (or employees, or students) sign in with their portal access and see their own data,
read and written through the [REST API](api.md). Three recipes: a server-side Symfony
application, a single-page application in the browser, and a mobile app.

The examples use a workspace at `https://acme.example.com`, a portal object `customer`, and a
frontend at `https://shop.example`. Put your own in their place.

## Before you start

1. **Make the object a portal object**: its [Portal page](portal.md#making-an-object-a-portal-object--adminobjectsobjectportal),
   `/admin/objects/customer/portal`. Give some records access, or open the
   [sign-up](portal.md#signing-up--portalobjectregister).
2. **Give the portal role what the frontend reads**: a [portal role](portal.md#portal-roles) that
   reads `order` where `customer` is `$MY_RECORD.customer`, say. The frontend can never do more
   than its user's portal roles allow.
3. **Turn the applications on and register one**: **Applications**, under **API** in the admin's
   sidebar (`/admin/api-apps`). **For**: `customer`. **Redirect URIs**: where the person comes back
   after signing in, and where they land after signing out, each one exactly:

   ```
   https://shop.example/callback
   https://shop.example/
   ```

   Tick **Confidential** for a server-side application (it keeps a secret), never for a SPA or a
   mobile app. Tick **The workspace's own** (a super admin's choice) for your own frontend: its
   people sign in and aren't asked to allow it.

What every recipe relies on:

| | |
|---|---|
| Discovery | `https://acme.example.com/.well-known/openid-configuration`: the issuer is the workspace's address |
| Flow | The authorization code with PKCE S256, always (a confidential application too) |
| Scopes | `openid profile email` to know who signed in, plus `records:read` (or `records:write`) to call the API. OpenID Connect's scopes alone call no API |
| Access token | `mdo_…`, opaque, good for 60 minutes. Send it as `Authorization: Bearer` |
| Refresh token | Good for 30 days, and **once**: each refresh returns a new one, and the old one stops working. Refresh one request at a time, and keep the new token |
| ID token | RS256, good for 5 minutes, only with the first access token. `sub` is the portal user's stable id |
| Who they are | `GET /api/v1/me`: `portal.record.href` is their own record, to read next |
| Browsers | The API and the token endpoint accept the origins of the portal applications' redirect URIs ([CORS](api.md#cors)) |

The full reference is [Portal applications](api.md#portal-applications) and
[OpenID Connect](api.md#openid-connect).

## A Symfony application

The shop runs on the server and keeps the tokens in its session: the browser never sees them.
It uses `league/oauth2-client` for the code flow and `symfony/http-client` for the API.

```bash
composer require league/oauth2-client symfony/http-client
```

Register it **confidential**. Keep its secret in the shop's secrets
(`bin/console secrets:set ACME_CLIENT_SECRET`), and its client id in `.env`:

```dotenv
ACME_URL=https://acme.example.com
ACME_CLIENT_ID=0193f1d6-…
```

### The provider

```php
// src/Acme/AcmeProvider.php
namespace App\Acme;

use League\OAuth2\Client\Provider\GenericProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class AcmeProvider extends GenericProvider
{
    public function __construct(
        #[Autowire('%env(ACME_URL)%')] string $url,
        #[Autowire('%env(ACME_CLIENT_ID)%')] string $clientId,
        #[Autowire('%env(ACME_CLIENT_SECRET)%')] string $clientSecret,
    ) {
        parent::__construct([
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'redirectUri' => 'https://shop.example/callback',
            'urlAuthorize' => $url.'/oauth/authorize',
            'urlAccessToken' => $url.'/oauth/token',
            'urlResourceOwnerDetails' => $url.'/oauth/userinfo',
            'scopes' => ['openid', 'profile', 'email', 'records:read'],
            'scopeSeparator' => ' ',
            'responseResourceOwnerId' => 'sub',
            'pkceMethod' => self::PKCE_METHOD_S256,
        ]);
    }
}
```

### Signing in

The shop's user is whoever the workspace says signed in. It has no password and no table of its
own: it lives in the session.

```php
// src/Acme/ShopUser.php
namespace App\Acme;

use Symfony\Component\Security\Core\User\UserInterface;

final class ShopUser implements UserInterface
{
    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly ?string $name,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->id;
    }

    public function getRoles(): array
    {
        return ['ROLE_CUSTOMER'];
    }

    public function eraseCredentials(): void
    {
    }
}
```

```php
// src/Acme/ShopUserProvider.php: the user is the one in the session.
namespace App\Acme;

use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

final class ShopUserProvider implements UserProviderInterface
{
    public function refreshUser(UserInterface $user): UserInterface
    {
        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return ShopUser::class === $class;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        throw new UserNotFoundException('Shop users sign in through Acme.');
    }
}
```

The way there is a controller; the way back, an authenticator of the shop's firewall: it checks
the answer is the one to its own request, exchanges the code and asks who signed in.

```php
// src/Controller/AcmeLoginController.php
namespace App\Controller;

use App\Acme\AcmeProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AcmeLoginController extends AbstractController
{
    #[Route('/login', name: 'app_login')]
    public function login(AcmeProvider $acme, Request $request): Response
    {
        $url = $acme->getAuthorizationUrl();
        $session = $request->getSession();
        $session->set('acme_state', $acme->getState());
        $session->set('acme_pkce', $acme->getPkceCode());

        return $this->redirect($url);
    }

    #[Route('/callback', name: 'app_callback')]
    public function callback(): never
    {
        throw new \LogicException('AcmeAuthenticator answers this route.');
    }
}
```

```php
// src/Acme/AcmeAuthenticator.php
namespace App\Acme;

use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class AcmeAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly AcmeProvider $acme,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function supports(Request $request): bool
    {
        return 'app_callback' === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): Passport
    {
        $session = $request->getSession();
        $state = $session->remove('acme_state');
        if (null === $state || $request->query->get('state') !== $state || !$request->query->has('code')) {
            // Denied, or not the answer to the shop's own request.
            throw new CustomUserMessageAuthenticationException('The sign-in was not completed.');
        }
        $this->acme->setPkceCode($session->remove('acme_pkce'));
        try {
            $token = $this->acme->getAccessToken('authorization_code', ['code' => $request->query->getString('code')]);
            // Who signed in, from the user info endpoint, over TLS.
            $claims = $this->acme->getResourceOwner($token)->toArray();
        } catch (IdentityProviderException $e) {
            throw new CustomUserMessageAuthenticationException('The sign-in was refused.', [], 0, $e);
        }
        $session->set('acme_token', $token->jsonSerialize());

        return new SelfValidatingPassport(new UserBadge(
            $claims['sub'],
            static fn (): ShopUser => new ShopUser($claims['sub'], $claims['email'], $claims['name'] ?? null),
        ));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return new RedirectResponse($this->urls->generate('app_account'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new RedirectResponse($this->urls->generate('app_home'));
    }
}
```

```yaml
# config/packages/security.yaml
security:
    providers:
        acme:
            id: App\Acme\ShopUserProvider
    firewalls:
        main:
            lazy: true
            provider: acme
            custom_authenticators:
                - App\Acme\AcmeAuthenticator
            entry_point: App\Acme\AcmeEntryPoint
            logout:
                path: app_logout
    access_control:
        - { path: ^/(login|callback)$, roles: PUBLIC_ACCESS }
        - { path: ^/account, roles: ROLE_CUSTOMER }
```

```php
// src/Acme/AcmeEntryPoint.php: a page that needs a signed-in customer sends them to /login.
namespace App\Acme;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class AcmeEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('app_login'));
    }
}
```

The shop reads who signed in from `/oauth/userinfo` rather than checking the ID token's
signature: the code was exchanged by the server itself, over TLS, so its answer can be trusted
(OpenID Connect Core, 3.1.3.7). Keep the ID token for signing out.

### Calling the API

One service holds the token: it refreshes it a minute before it expires, keeps the new refresh
token, and calls the API with it.

```php
// src/Acme/AcmeApi.php
namespace App\Acme;

use League\OAuth2\Client\Token\AccessToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AcmeApi
{
    public function __construct(
        private readonly AcmeProvider $acme,
        private readonly RequestStack $requests,
        private readonly HttpClientInterface $http,
        #[Autowire('%env(ACME_URL)%')] private readonly string $url,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(string $path, array $query = []): array
    {
        return $this->http->request('GET', $this->url.$path, [
            'auth_bearer' => $this->accessToken(),
            'query' => $query,
        ])->toArray();
    }

    private function accessToken(): string
    {
        $session = $this->requests->getSession();
        $token = new AccessToken($session->get('acme_token'));
        if ($token->getExpires() - 60 < time()) {
            // Once only: the refresh token used is gone, the new one comes with the new token.
            $token = $this->acme->getAccessToken('refresh_token', ['refresh_token' => $token->getRefreshToken()]);
            $session->set('acme_token', $token->jsonSerialize());
        }

        return $token->getToken();
    }
}
```

```php
// The customer's own record, then their orders (their portal role filters them).
$me = $api->get('/api/v1/me');
$customer = $api->get($me['portal']['record']['href']);
$orders = $api->get('/api/v1/objects/order/records', ['limit' => 20]);
```

When a refresh fails (an `invalid_grant`: the person's access was deactivated, their password
changed, the application revoked), sign them out of the shop and send them to `/login`.

### Signing out

Signing out of the shop doesn't sign the person out of their portal: the next `/login` goes
through at once. To sign them out of both, send them on to the workspace with their ID token.

```php
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Http\Event\LogoutEvent;

#[AsEventListener]
final class AcmeLogout
{
    public function __construct(#[Autowire('%env(ACME_URL)%')] private readonly string $url)
    {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $token = $event->getRequest()->getSession()->get('acme_token');
        if (!isset($token['id_token'])) {
            return;
        }
        $event->setResponse(new RedirectResponse($this->url.'/oauth/logout?'.http_build_query([
            'id_token_hint' => $token['id_token'],
            'post_logout_redirect_uri' => 'https://shop.example/',
        ])));
    }
}
```

## A single-page application

The shop is JavaScript in the browser (React, Vue, Svelte, plain): a **public** application,
with no secret, which calls the API directly. `oidc-client-ts` does the code flow with PKCE,
reads the discovery document and refreshes the token.

```bash
npm install oidc-client-ts
```

```js
// auth.js
import { UserManager, WebStorageStateStore, InMemoryWebStorage } from 'oidc-client-ts';

export const auth = new UserManager({
    authority: 'https://acme.example.com',
    client_id: '0193f1d6-…',
    redirect_uri: 'https://shop.example/callback',
    post_logout_redirect_uri: 'https://shop.example/',
    response_type: 'code',
    scope: 'openid profile email records:read',
    // The tokens in memory only: nothing a script injected into the page later finds in storage.
    userStore: new WebStorageStateStore({ store: new InMemoryWebStorage() }),
    automaticSilentRenew: true,
});
```

```js
// Signing in, and the page /callback comes back to.
await auth.signinRedirect();

const user = await auth.signinRedirectCallback();
console.log(user.profile.sub, user.profile.email, user.profile.name);
```

```js
// Calling the API.
async function api(path) {
    const user = await auth.getUser();
    const response = await fetch(`https://acme.example.com${path}`, {
        headers: { Authorization: `Bearer ${user.access_token}` },
    });
    if (response.status === 401) {
        await auth.signinRedirect();
    }

    return response.json();
}

const orders = await api('/api/v1/objects/order/records');
```

```js
// Signing out of the shop and the portal.
await auth.signoutRedirect();
```

- **The tokens are in memory**, so reloading the page signs the shop out. The portal's session is
  still there: `signinRedirect()` comes back at once, with no form (and no consent page for the
  workspace's own application). If that's too often, keep them in `sessionStorage` instead, and
  make sure the page loads no script you don't control.
- **One tab refreshes at a time.** A refresh token works once: two tabs refreshing together, the
  second is refused and must sign in again. `automaticSilentRenew` refreshes before the token
  expires; keep it to one tab, or sign in again on a 401.
- **CORS** is automatic: the shop's origin is its redirect URIs' (`https://shop.example`). An
  origin that isn't one of a portal application's is refused by the browser.

## A mobile app

Sign in through the system browser, never a web view: the person types their password on the
portal's own page, and the app never sees it (RFC 8252). Use **AppAuth**
([AppAuth-iOS](https://github.com/openid/AppAuth-iOS), [AppAuth-Android](https://github.com/openid/AppAuth-Android)):
it reads the discovery document, does the code flow with PKCE and refreshes the token.

- Register a **public** application. Its redirect URI is an **https** address of yours that opens
  the app: a Universal Link (iOS) or a verified App Link (Android), such as
  `https://shop.example/app/callback`. A custom scheme (`com.example.shop:/callback`) isn't
  accepted: anyone's app can claim one.
- Configure AppAuth with the issuer `https://acme.example.com`, the client id, the redirect URI
  and the scopes `openid profile email records:read`.
- Keep the tokens in the Keychain (iOS) or encrypted with the Keystore (Android). Refresh one
  request at a time, and keep the new refresh token each time.
- Sign out with AppAuth's end-session request (the ID token as `id_token_hint`), back to another
  of the application's redirect URIs.

A desktop app can use a loopback address instead, `http://127.0.0.1/callback` (its port isn't
compared), with the system browser.
