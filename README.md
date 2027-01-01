# scramble-extras

[![Latest version](https://img.shields.io/packagist/v/pjadanowski/scramble-extras?style=flat-square&logo=packagist&logoColor=white&label=packagist)](https://packagist.org/packages/pjadanowski/scramble-extras)
[![Tests](https://img.shields.io/github/actions/workflow/status/pjadanowski/scramble-extras/tests.yml?branch=main&style=flat-square&logo=githubactions&logoColor=white&label=tests)](https://github.com/pjadanowski/scramble-extras/actions/workflows/tests.yml)
[![License](https://img.shields.io/packagist/l/pjadanowski/scramble-extras?style=flat-square)](LICENSE)

[![Total downloads](https://img.shields.io/packagist/dt/pjadanowski/scramble-extras?style=flat-square&color=brightgreen&label=total%20downloads)](https://packagist.org/packages/pjadanowski/scramble-extras/stats)
[![Monthly downloads](https://img.shields.io/packagist/dm/pjadanowski/scramble-extras?style=flat-square&color=brightgreen&label=monthly)](https://packagist.org/packages/pjadanowski/scramble-extras/stats)
[![Daily downloads](https://img.shields.io/packagist/dd/pjadanowski/scramble-extras?style=flat-square&color=brightgreen&label=daily)](https://packagist.org/packages/pjadanowski/scramble-extras/stats)

[![PHP version](https://img.shields.io/packagist/dependency-v/pjadanowski/scramble-extras/php?style=flat-square&logo=php&logoColor=white&label=php&color=777BB4)](composer.json)
[![Laravel 12 and 13](https://img.shields.io/badge/laravel-12%20%7C%2013-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![Scramble version](https://img.shields.io/packagist/dependency-v/pjadanowski/scramble-extras/dedoc%2Fscramble?style=flat-square&label=scramble)](https://github.com/dedoc/scramble)
[![Laravel Data version](https://img.shields.io/packagist/dependency-v/pjadanowski/scramble-extras/spatie%2Flaravel-data?style=flat-square&label=laravel-data)](https://github.com/spatie/laravel-data)
[![OpenAPI 3.1](https://img.shields.io/badge/OpenAPI-3.1-6BA539?style=flat-square&logo=openapiinitiative&logoColor=white)](https://spec.openapis.org/oas/v3.1.0)

[![GitHub stars](https://img.shields.io/github/stars/pjadanowski/scramble-extras?style=flat-square&logo=github)](https://github.com/pjadanowski/scramble-extras/stargazers)
[![Last commit](https://img.shields.io/github/last-commit/pjadanowski/scramble-extras/main?style=flat-square)](https://github.com/pjadanowski/scramble-extras/commits/main)
[![Open issues](https://img.shields.io/github/issues/pjadanowski/scramble-extras?style=flat-square)](https://github.com/pjadanowski/scramble-extras/issues)

A free, open Laravel package that adds full **Spatie ecosystem** support to [dedoc/scramble](https://github.com/dedoc/scramble) — covering everything `scramble-pro` does for the integrations most projects actually need.

## Features

- **Spatie Laravel Data** — output and input (request body) schemas auto-generated from your `Data` classes. Honors `MapName`/`MapInputName`/`MapOutputName` and `data.name_mapping_strategy` (names come from laravel-data's own metadata), `Optional`, `Lazy`, `#[Computed]`, `#[Hidden]`, `#[DataCollectionOf]`, reads `@example`/`@default`/`@deprecated` from property phpdoc, documents property defaults in requests, and adds the constraints of a static `rules()` method to request schemas.
- **All ~80 Spatie validation attributes → OpenAPI fields** — `#[Email]` → `format: email`, `#[Min(3)]` → `minLength` (`minItems` on arrays), `#[GreaterThan(0)]` → `exclusiveMinimum`, `#[In(...)]` / `#[Enum(SomeEnum::class)]` → `enum`, `#[Regex]` → `pattern`, `#[Image]` → `contentMediaType: image/*`, plain rules in `#[Rule('min:3|max:9')]` on requests, plus description notes for `#[Same]`, `#[Confirmed]`, `#[Exists]`, `#[RequiredIf]`, etc.
- **`PaginatedDataCollection<T>`, `CursorPaginatedDataCollection<T>`, `DataCollection<T>`** — the response envelopes laravel-data actually returns (`data` + `links` + `meta`, for length-aware and cursor pagination) / plain array, plus the `page` / `cursor` query parameter they read. `UserData::collect(User::paginate())` keeps Laravel's paginator envelope.
- **The real response status and wrapping** — a `Data` object returned from a `POST` route is documented as `201` (or whatever `calculateResponseStatus()` says), and `data.wrap`, `defaultWrap()`, `->wrap()` and `->withoutWrapping()` are followed.
- **The shape you return** — `->only()`, `->except()`, `->additional()`, `->toArray()` and the values of a `with()` method: the response has the properties that are really in it.
- **Polymorphic `Data`** — an abstract class with `#[PropertyForMorph]` is documented as any of the classes its `morph()` returns, with a discriminator where Scramble supports it.
- **Partials in the query string** — `?include=`, `?exclude=`, `?only=` and `?except=` with the values allowed by `allowedRequestIncludes()` and its siblings, nested `Data` included.
- **Spatie Laravel Query Builder** — `allowedFilters` / `allowedSorts` / `allowedIncludes` / `allowedFields` / `defaultSort` / `jsonPaginate()` parsed via AST — in the route method, the methods it calls and `QueryBuilder` subclasses it creates or takes as an argument, with lists from local variables, class constants, properties, methods that return them (`$this->filters()`), conditions (`if`, `$admin ? [...] : [...]`, `match`), `foreach` loops, spreads, `array_merge()` and `array_map()`, and parameter names from `config/query-builder.php` / `config/json-api-paginate.php` — including `AllowedFilter::*` / `AllowedSort::*` / `AllowedInclude::*` builders with chained modifiers and the implicit `{relation}Count` / `{relation}Exists` includes. `AllowedFilter::exact($column)` on an enum-cast Eloquent column (`$casts` or `casts()`) emits `enum: [...]` automatically.
- **Persistent schema cache** — file-based, invalidated per class when its source (or a parent class, trait or attribute-referenced class) changes. `php artisan scramble-extras:cache:clear` to wipe.
- **422 for `Data`-typed actions** — a controller action type-hinted with a `Data` class is validated the same way a `FormRequest` would be, so it now documents a `422` response the same way core Scramble already does for `FormRequest`.
- **`whereIn` route constraints** — `Route::whereIn('kind', ['a', 'b'])` (including backed enum cases) documents the path parameter as `enum: [a, b]`, keeping its type and default.
- **`PATCH` documented alongside `PUT`** — Scramble's default route-methods resolver only documents the first HTTP method a route responds to, so `Route::apiResource()`'s update action (registered for both `PUT` and `PATCH`) only ever got a `put` operation. Opt out with `SCRAMBLE_EXTRAS_EXPAND_ROUTE_METHODS=false`. Requires a `dedoc/scramble` version with `GeneratorConfig::resolveOperationMethodsUsing()` (added after this package's 0.13.0 floor); on older installs this feature is a no-op rather than an error.

## Requirements

- PHP 8.2+
- Laravel 12 or 13
- `dedoc/scramble` ^0.13.0
- `spatie/laravel-data` ^4.0
- optionally `spatie/laravel-query-builder` (tested with 6.x and 7.x)

## Install

```bash
composer require pjadanowski/scramble-extras
```

The service provider auto-registers all extensions via Laravel's package discovery — no config touching needed. Install [`dedoc/scramble`](https://github.com/dedoc/scramble) itself if you haven't already, and you're done: your `Data` classes start showing up in the generated docs.

To document `allowedFilters/Sorts/Includes/Fields` you also need `spatie/laravel-query-builder` (the query-builder extension self-registers only when that package is present):

```bash
composer require spatie/laravel-query-builder
```

## Pairs well with Atlas

[**Atlas**](https://github.com/pjadanowski/atlas) is a drop-in renderer for Scramble: fast, fully static, three-column API docs with search, a try-it console and code samples in 12 clients. scramble-extras makes the generated OpenAPI document complete (Data schemas, validation constraints, query-builder parameters), and Atlas renders it.

```bash
composer require pjadanowski/atlas
```

Then set `'renderer' => 'atlas'` in `config/scramble.php`. See the [Atlas README](https://github.com/pjadanowski/atlas#laravel--scramble) for details.

![Atlas endpoint page](https://raw.githubusercontent.com/pjadanowski/atlas/main/docs/screenshots/endpoint-light.png)

## Configuration

There's nothing to configure to get started. If you want to tune the cache, publish the config:

```bash
php artisan vendor:publish --tag=scramble-extras-config
```

```php
// config/scramble-extras.php
return [
    'cache' => [
        'enabled' => env('SCRAMBLE_EXTRAS_CACHE', true),
        'path' => env('SCRAMBLE_EXTRAS_CACHE_PATH'), // null = storage/framework/cache/scramble-extras/schemas.php
    ],
];
```

Or just set the env vars — e.g. disable the cache while iterating on `Data` classes locally:

```dotenv
SCRAMBLE_EXTRAS_CACHE=false
```

## How it plugs in

The package boots in two ways:

1. Calls `Scramble::registerExtensions(...)` in its service provider, contributing TypeToSchema, OperationExtension, and InferExtension classes that Scramble picks up automatically.
2. Calls `Scramble::configure()->withParametersExtractors(...)` to prepend a Data-aware parameter extractor for request bodies typed with `Data` subclasses.

You don't have to add anything to `config/scramble.php`.

## Cache

The package transparently caches the response (output) schemas it builds from `Data` classes in `storage/framework/cache/scramble-extras/schemas.php`. An entry is rebuilt when the `Data` class's file changes, or the file of a parent class, a trait, or a class named in one of its attributes (e.g. `#[Enum(StatusEnum::class)]`). The cache file also carries a signature derived from the installed versions of Scramble, spatie/laravel-data and this package, so it self-invalidates after an upgrade — no manual clear required. Request body schemas are always built fresh.

Writes are deferred: a full export builds every schema in memory and persists the cache **once** on shutdown, rather than rewriting the file per class.

To wipe manually:

```bash
php artisan scramble-extras:cache:clear
```

## Request bodies vs responses

A `Data` class is often used as both a response and a request body, and the two projections differ — `#[Computed]` is output-only, `#[Hidden]` is input-only, and `Optional` / `#[MapInputName]` change required-ness and field names. To keep both faithful, **request body schemas are inlined** (rendered directly on the operation) instead of `$ref`-ing the shared output component, and so are `Data` classes nested inside them, each with its own input projection. Response schemas remain reusable `$ref` components. (A `Data` class that contains itself, directly or indirectly, references its component at the point where it recurses.)

A `Data` class with `UploadedFile` properties is documented as a `multipart/form-data` body: files are binary fields, and nested values use the bracket keys PHP parses back into arrays (`address[city]`, `tags[]`).

On `GET`, `DELETE` and `HEAD` routes, where laravel-data reads the query string, a `Data` argument is documented as one query parameter per property, with nested `Data` as `address[city]`.

Properties laravel-data fills itself (`#[FromRouteParameter]`, `#[FromAuthenticatedUser]`, `#[FromContainer]`, ...) are left out of the request, unless the client has to send them: on a route without that parameter, or in nested `Data`.

## What's NOT covered (yet)

Long-tail features still on the roadmap:

- Sparse fieldsets rendered as proper enum array params (currently emitted as `string` with allowed values in the description)

## Testing

```bash
composer install
composer test
```

The suite covers the attribute → OpenAPI translation, the query-builder AST extraction, the schema cache, the return-type inference, and a full end-to-end Scramble generation pass (request bodies, response `$ref`s, paginated envelopes, and query parameters) booted with `orchestra/testbench`.

## License

MIT
