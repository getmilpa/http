<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa HTTP

> **PSR-15-native routing contracts** for the Milpa PHP framework, built on **`milpa/core`**. One immutable `Route` that is both the `#[Route]` attribute and the matched value; a router that turns a PSR-7 request into a typed `RouteResult` (matched / not-found / method-not-allowed) and never throws for a miss; and typed seams onto PSR-15 handlers and middleware.

[![CI](https://github.com/getmilpa/http/actions/workflows/ci.yml/badge.svg)](https://github.com/getmilpa/http/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/milpa/http.svg)](https://packagist.org/packages/milpa/http)
[![PHP](https://img.shields.io/badge/php-%E2%89%A5%208.3-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![Docs](https://img.shields.io/badge/docs-API%20reference-blue.svg)](https://getmilpa.github.io/http/)

`milpa/http` provides a route matcher, a URL generator and an immutable route declaration.
It uses PSR-7 messages, PSR-15 middleware and a PSR-17 factory for JSON responses.
Use `MicroApp` for direct PSR-15 dispatch or embed the router in a host runtime.

## Install

```bash
composer require milpa/http
```

## Incoming requests

Install `nyholm/psr7` and `nyholm/psr7-server` to read PHP globals using the optional Nyholm adapter.

```php
use Milpa\Http\Server\IncomingRequestFactory;
use Nyholm\Psr7\Factory\Psr17Factory;

$psr17 = new Psr17Factory();
$creator = IncomingRequestFactory::creator($psr17);
$request = $creator->fromGlobals();
```

Use `$creator->fromArrays($server, $headers, cookie: $cookies, get: $query, body: $body)`
to exercise the same path with explicit input. The adapter removes the initial Host
derived from the URI before appending the server headers. Duplicate Host values
remain visible on the incoming request. Routing returns 404 even when a path
rewrite replaces a duplicated or inconsistent Host with the URI host.

## Small PSR-15 applications

Create the application once. Register global middleware in the order it should
receive the request. For example, with the optional `middlewares/trailing-slash`
package and the request factory above, the following application accepts
`GET /books/42`.

```php
use Middlewares\TrailingSlash;
use Milpa\Http\JsonResponse;
use Milpa\Http\MicroApp;
use Milpa\Http\Routing\RouteResult;
use Psr\Http\Message\ServerRequestInterface;

$app = new MicroApp($psr17);
$app->use(new TrailingSlash());
$app->get('/books/{id}', static fn (ServerRequestInterface $request, RouteResult $match) =>
    JsonResponse::of($psr17, ['id' => $match->parameter('id')]));
$response = $app->handle($request);
```

Global middleware can change the URI before matching or return a response
immediately. Pass one middleware instance or a list as the third argument to
`get`, `post`, `put`, `patch` or `delete` to wrap a single route. A PSR-15
request handler can replace the callback. Both the handler and route middleware
can read the match with `$request->getAttribute(RouteResult::ATTRIBUTE)`.

Use `$app->route(['PUT', 'PATCH'], '/books/{id}', $handler, name: 'books.save')`
for multiple verbs. The app returns 404 for a missing route and 405 with `Allow`
for a method mismatch. `$app->router()` returns the current immutable router.
A router supplied at construction retains priority. Its controller references
can name static actions or classes with a zero-argument constructor.

A `HEAD` request runs the route that `GET` would reach. The handler still reads
`HEAD` from the request, and the app sends its status and headers with an empty
body. Declare `HEAD` on a route of its own when a cheaper answer exists: that
route wins, whatever the order. `Allow` lists only the verbs routes declare.

## What it is

- **`HttpMethod`** — a typed verb enum (`isSafe()`, `isIdempotent()`). No `'GET|POST'` strings.
- **`Route`** — one immutable value that is *also* the `#[Route]` attribute you put on a
  handler. The declaration and the match share the host, path, verbs, name and per-route middleware.
- **`RouterInterface`** — `match(ServerRequestInterface): RouteResult`. A pure function: it
  never throws for a miss and never builds a response. A 404 or 405 is an expected result.
- **`RouteResult`** — the typed, never-null outcome (`MATCHED` / `NOT_FOUND` /
  `METHOD_NOT_ALLOWED`), built through named constructors so illegal states can't exist.
- **`HandlerResolverInterface`** & **`MiddlewareResolverInterface`** — the two seams onto
  PSR-15: turn a matched route's `HandlerReference` into a live `RequestHandlerInterface`, and
  its per-route middleware `class-string`s into live `MiddlewareInterface`s.
- **`UrlGeneratorInterface`** — reverse routing (name → URL) with a typed `UrlReferenceType`.
- **`JsonResponse::of()`** creates a JSON response using the PSR-17 factory supplied by the caller.

## The shape

Declare a route with the `#[Route]` attribute — it *is* a `Route`, repeatable on one method:

```php
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\Route;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ShowUser
{
    #[Route('/users/{id}', HttpMethod::GET, name: 'users.show')]
    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        // ...
    }
}
```

A provider can use the verb factories to build the same immutable values.
Here, both workspace routes use the middleware in `$gate`.

```php
use Milpa\Http\Routing\Route;

return [
    ...Route::behind($gate,
        Route::get('/workspace/hub', [HubController::class, 'connect'], 'desktop.hub'),
        Route::post('/workspace/settings', [MutationController::class, 'saveSettings'], 'desktop.settings.save'),
    ),
    Route::get('/assets/{file}', [AssetsController::class, 'component'], 'desktop.assets.component'),
];
```

`Route::get()`, `post()`, `put()`, `patch()` and `delete()` all take a path, a
`[Controller::class, 'method']` pair and an optional name. `HandlerReference::of()`
checks the pair before dispatch. Use `withMiddleware()` to replace the entries
on one route or `behind()` to prepend middleware to several routes.

Each entry can be a PSR-15 instance or a non-empty class name. The container
resolves names at dispatch. Use `milpa/runtime >=0.19` for instance middleware
on individual routes. Existing class-name declarations and repeatable
`#[Route]` attributes keep working.

## Groups and REST routes

`Route::group()` prepends middleware, joins path segments with one slash and
prefixes existing names. A child at `/` matches the group base. Both `api` and
`api.` produce names such as `api.users.show`. Unnamed routes stay unnamed.

```php
use Milpa\Http\Routing\Route;

return Route::group('/api/', [
    ...Route::crud('/users', UserController::class, namePrefix: 'users', only: ['index', 'show']),
    Route::patch('/profile', [ProfileController::class, 'patch'], 'profile.patch'),
], middleware: [$session, AuditMiddleware::class], namePrefix: 'api');
```

The example exposes `GET /api/users`, `GET /api/users/{id}` and `PATCH /api/profile`.
Omitting `only` declares all six actions in the order below. An empty selection
declares none. Unknown actions and blank prefixes or controllers throw
`InvalidArgumentException`. The root path `/` is a valid prefix.

| Controller method | Verb | Path for prefix `/users` |
| --- | --- | --- |
| `index` | GET | `/users` |
| `store` | POST | `/users` |
| `show` | GET | `/users/{id}` |
| `update` | PUT | `/users/{id}` |
| `patch` | PATCH | `/users/{id}` |
| `destroy` | DELETE | `/users/{id}` |

## Sites sharing a path

Give each publication its own name prefix. Register literal panel routes before the
wildcard. Keep `admin` reserved in the site catalogue and reject unknown tenants
before reading content. Editor permissions are a separate check.

```php
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\Router;
use Milpa\Http\Routing\UrlGenerator;
use Milpa\Http\Routing\UrlReferenceType;

$posts = [
    Route::get('/', [Blog::class, 'home'], 'home'),
    Route::get('/posts/{slug}', [Blog::class, 'show'], 'post'),
    Route::get('/feed.xml', [Blog::class, 'feed'], 'feed'),
];
$router = new Router(
    ...Route::forHost('admin.blogs.example',
        Route::get('/', [Panel::class, 'home'], 'panel.home'),
        Route::post('/admin/posts', [Panel::class, 'save'], 'panel.save'),
    ),
    ...Route::group('/', $posts, namePrefix: 'client', host: 'editorial.cliente.test'),
    ...Route::group('/', $posts, namePrefix: 'blog', host: '{site}.blogs.example'),
);
$urls = new UrlGenerator($router);
$values = ['site' => 'TECH', 'slug' => 'one', 'page' => 2];

$urls->generate('blog.post', ['slug' => 'one']);                // /posts/one
$urls->generate('blog.post', $values);                         // /posts/one?page=2
$urls->generate('blog.post', $values, UrlReferenceType::NETWORK_PATH);
// //tech.blogs.example/posts/one?page=2
```

The constructor (also `#[Route]`), `group()` and `crud()` accept `host:` as the
last optional argument. `forHost()` keeps paths verbatim. Both grouping forms
reject a conflicting child host. Use `withHost()` for an explicit replacement
or `withHost(null)` for a global copy. Other copies keep their scope.

Use ASCII DNS labels of 1–63 letters, digits or internal hyphens. A whole label
can be a field like `{site}`. Its case-sensitive name starts with an ASCII letter
or underscore, followed by letters, digits or underscores. Repeated host fields
and collisions with path fields are declaration errors. Host literals and captured
values are lowercase. In the example the article handler receives `site` and `slug`
together in `RouteResult::$parameters`.

The router checks a single `Host` against the URI host when both are present.
It removes valid decimal ports (1–65535). A malformed, repeated or conflicting
authority returns 404 even on global routes. Relative requests without a host
and valid bracketed IPv6 addresses can reach global routes. The adapter must
preserve duplicate values. Proxy trust belongs in explicit middleware. The
router ignores `Forwarded` and `X-Forwarded-Host`. Only entries matching both
host and path contribute verbs to a 405.

`ABSOLUTE_PATH` reserves host keys, even a partial set, without requiring,
validating or copying them into the query. `NETWORK_PATH` needs a declared
host and one valid DNS label per host field. A missing host or invalid label
raises `InvalidArgumentException`. Missing fields are reported together in
`MissingRouteParametersException`. Keep control of every allowed destination
in the application. Neither reference type reads the current request.

## Matching requests

Use the match status to select a handler or an error response.

```php
use Milpa\Http\Routing\MatchStatus;
use Milpa\Http\Routing\RouteResult;
use Milpa\Http\Routing\RouterInterface;

/** @var RouterInterface $router */
$result = $router->match($request);

$response = match ($result->status) {
    MatchStatus::MATCHED => $handlerResolver
        ->resolve($result->route->handler)
        ->handle($request->withAttribute(RouteResult::ATTRIBUTE, $result)),
    MatchStatus::NOT_FOUND         => $responseFactory->createResponse(404),
    MatchStatus::METHOD_NOT_ALLOWED => $responseFactory->createResponse(405),
};
```

## JSON responses

Pass your application's `ResponseFactoryInterface` to `JsonResponse::of()`.
The default status is 200 and the default media type is `application/json; charset=utf-8`.
Header names are case-insensitive. Encoding preserves Unicode and slashes and throws
`JsonException` on invalid data.

```php
use Milpa\Http\JsonResponse;

return JsonResponse::of($factory, ['path' => '/café/42'], 201, [
    'Location' => '/items/42',
]);
```

## What's inside

| Namespace | What it provides |
|-----------|------------------|
| `Milpa\Http` | `HttpMethod`, `JsonResponse`, `MicroApp` |
| `Milpa\Http\Server` | `IncomingRequestFactory` |
| `Milpa\Http\Routing` | `Route` (+ `#[Route]` attribute), `RouteResult`, `MatchStatus`, `HandlerReference`, `RouterInterface`, `Router`, `HandlerResolverInterface`, `MiddlewareResolverInterface`, `UrlGeneratorInterface`, `UrlGenerator`, `UrlReferenceType` |
| `Milpa\Http\Exceptions` | `RoutingExceptionInterface` (marker) + `RouteNotFoundException`, `MissingRouteParametersException` (reverse-routing only) |

Every public symbol carries a DocBlock. A route miss returns `RouteResult::notFound()`.
URL generation raises an exception for an unknown name or a missing parameter.

## Requirements

- PHP **≥ 8.3**
- [`milpa/core`](https://packagist.org/packages/milpa/core) **>=0.6.2 <1.0**
- [`psr/http-factory`](https://packagist.org/packages/psr/http-factory) **^1.0**
- [`psr/http-message`](https://packagist.org/packages/psr/http-message) **^2.0**,
  [`psr/http-server-handler`](https://packagist.org/packages/psr/http-server-handler) **^1.0**,
  [`psr/http-server-middleware`](https://packagist.org/packages/psr/http-server-middleware) **^1.0**

## Documentation

**Full API reference: [getmilpa.github.io/http](https://getmilpa.github.io/http/)** — generated
straight from the source DocBlocks and dressed with the Milpa design system.

## Contributing

Contributions are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security
issues via [SECURITY.md](SECURITY.md), and note that this project follows a
[Code of Conduct](CODE_OF_CONDUCT.md).

## License

[Apache-2.0](LICENSE) © Rodrigo Vicente - TeamX Agency.

---

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=http)**.
