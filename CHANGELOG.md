# Changelog

All notable changes to `scramble-extras` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.10.0] - 2027-01-01

### Added
- **Polymorphic `Data`** (an abstract class with `#[PropertyForMorph]` and
  `morph()`) is documented as any of its classes: with a discriminator in
  responses (Scramble versions that support it), and with the value that leads
  to each class in requests. The classes are found by calling `morph()` with the
  cases of the enum, or the strings written in it.
- The values a `with()` method adds to a `Data` are part of its responses.
- **`->only()`, `->except()`** (and their `Permanently` and `When` forms) on a
  returned `Data` or collection are documented: the response has a schema with
  the properties that are left, nested ones (`only('artist.name')`) included.
- `->additional([...])` is part of the response, next to the wrap key if there
  is one.
- `non-empty-string`, `non-empty-list<...>` and `non-empty-array<...>` in PHPDoc
  are documented with `minLength` or `minItems`.
- `allowedFilters()` and the other lists are read from `array_map()`,
  `array_filter()`, `array_values()`, `array_unique()`, `array_reverse()`,
  `array_keys()` and `foreach` loops, with `$filters[] =`, `array_push()`,
  `array_merge()` or a spread.
- Returning `$data->toArray()` documents the schema of the Data class.
- **`#[Rule('min:3|max:9')]`**: plain Laravel rules in this attribute were
  ignored; request schemas now have their constraints and required-ness.
- `@deprecated` on a `Data` property marks the field or query parameter as
  deprecated, with its text in the description (the flag on a schema needs a
  Scramble version that supports it).
- Query builder lists that depend on a condition (`$admin ? [...] : [...]`,
  `match`) are read, with the entries of every branch.
- `AllowedFilter::...->default([...])` with several values is documented.
- **Query builder lists returned by a method** (`$this->filters()`,
  `self::filters()`, `OtherClass::filters()`) or declared in a property
  (`$this->sorts`) are read.
- A `@property` tag on a `Data` class gives a property its type and
  description, as it does for laravel-data.
- The field `#[Confirmed]` (or a `confirmed` rule) compares with, such as
  `password_confirmation`, is part of the request: without it the request is
  rejected.
- `#[Min]`, `#[Max]` and `#[Size]` on a map are described as its number of
  entries.
- The rules() of `Data` nested in a request are documented, not only those of
  the outermost class.
- Required lists have `minItems: 1`: to Laravel's `required`, an empty list is
  a missing one. Collections of `Data` and `#[Present]` lists can be empty.
- Query builder lists changed in a `switch` or with `array_push()` are read.

### Changed
- The large internal classes are split into smaller ones. Protected methods of
  `LaravelDataReflector`, `SchemaAttributeApplier`, `QueryBuilderUsageVisitor`
  and `QueryBuilderOperationExtension` moved, which matters only to code that
  extends them, and `SchemaAttributeApplier::applyExamplesFromPhpDoc()` is now
  `PhpDocValues::apply()`.
- PHPDoc comments are parsed once per schema instead of once per property.
- `#[Alpha]`, `#[AlphaDash]` and `#[AlphaNumeric]` patterns accept letters of
  any alphabet (`\p{L}`), like Laravel's rules do. The documented pattern
  rejected valid values such as `Łódź`.

### Fixed
- An `array` that doesn't say what it holds is a list of anything; it was
  documented as a list of strings.
- Two returned `Data` of the same class with another `->wrap()` are both
  documented, not only the last one (with Scramble versions that compare more
  than the class).
- Query parameters made of an object's fields keep their part of its default.
- Query parameters holding a list of enums end with `[]`, without which PHP
  reads a single value.
- A name extended with `.=` is no longer documented as it was before.
- **Dates typed as an interface or a plain PHP class** (`DateTimeInterface`,
  `CarbonInterface`, `DateTimeImmutable`) are documented as dates, in the format
  laravel-data reads or writes them in.
- `mixed` and untyped properties accept any value; they were documented as
  strings. `iterable` is a list and `object` an object.
- The field of `confirmed:other_field` in rules() is part of the request.
- Descriptions of rules end with a full stop, so several on one property no
  longer run together.
- **Attributes replaced by rules()**: laravel-data ignores the validation
  attributes of a property that rules() has a key for (unless the class has
  `#[MergeValidationRules]`), but they were documented. The same goes for
  `#[WithoutValidation]`.
- A property `required` in rules() no longer allows `null` or shows a default.
- `#[Nullable]` on a type that doesn't allow null documented `null`, which is
  rejected.
- `#[Enum]` with an int-backed enum on a `string` property lists strings.
- A variable assigned inside a closure no longer replaces the query builder
  list of the same name outside it.
- **A digit count too big for an integer** (`#[MaxDigits(19)]`,
  `#[Digits(26)]` on an `int`) removed the whole request body from the
  document.
- `allowedFields('posts.comments.id')` is documented as
  `fields[posts.comments]`, the name the query builder reads, not
  `fields[posts]`.
- With `query-builder.parameters.filter` set to `null`, filters are documented
  at the top level (`?name=`), where the query builder reads them.
- Virtual properties (PHP 8.4 hooks) are left out of requests, like
  `#[Computed]` ones.
- **Dotted input names**: `#[MapInputName('address.city')]` is documented as
  a nested object (`address[city]` in a query string), where laravel-data
  reads it, not as a field called `address.city`.
- `#[ArrayType]` on a nested `Data` or an `array<string, ...>` no longer turns
  it into a list of strings, and `#[StringType]` / `#[IntegerType]` on an enum
  no longer drop the enum.
- `#[Date]` on a date object no longer documents a plain `date` in requests:
  the cast only reads its own format (`date-time` by default).
- A variable changed inside an `if` has the query builder entries of every
  branch, not only of the last one, and the model is found through a query
  that is refined first (`$query = $query->where(...)`).
- A property with a default value is never required in a request, not even with
  `#[Required]` or `#[Present]`: laravel-data doesn't validate it when it is
  left out.
- `#[Required]` on a nullable property no longer documents `null` as accepted.
- A `date` rule no longer adds `format: date-time` to a date the cast reads in
  another format.
- `@example` and `@default` are only read as tags, not at the end of a word
  (`me@example com`).
- `config('data.date_format')` is no longer documented for a date with a
  custom `#[WithCastAndTransformer]`.

## [0.9.0] - 2026-12-30

### Added
- **Default values** of `Data` properties (`public int $perPage = 15`, enum
  cases and lists included) are the `default` of request fields and query
  parameters. A `@default` tag still wins.
- **`?include=`, `?exclude=`, `?only=` and `?except=`** are documented for
  routes returning `Data` or its collections, with the values the class
  allows in `allowedRequestIncludes()` and its siblings, nested ones
  (`artist.songs`) included.

## [0.8.0] - 2026-12-30

### Changed
- **Properties laravel-data fills itself are left out of the request**:
  `#[FromRouteParameter]`, `#[FromAuthenticatedUser]`, `#[FromContainer]` and
  their `...Property` variants were documented as required fields. With
  `replaceWhenPresentInPayload: false` they are optional.
- `#[Present]` marks the property as required, since its key has to be sent.

### Added
- **`QueryBuilder` subclasses injected into the action**
  (`index(UserQuery $query)`) document their filters, sorts and includes.
- `AllowedFilter::...->default(...)` becomes the parameter's `default`.
- Descriptions from `@var string Text` and the constructor's
  `@param string $name Text`.
- `UserData::factory()->from(...)` / `->collect(...)` are documented as what
  they return (they were a plain string).
- `#[Password]` documents its minimum length and required characters, and
  `#[GreaterThan]` / `#[LessThan]` bound the length of strings and arrays.

### Fixed
- **`/** @var Lazy|Collection<int, SongData> */`** (and `Optional|...`)
  documented a meaningless `object` alternative next to the real type.
- **`#[In]` on an array** put the values on the array itself, which no
  request could satisfy; they are now on its items. Values also follow the
  property's type (`#[In(1, 2)] string` is `"1"`, `"2"`).
- **Patterns with needless escapes** (`\-`, `\@`, `\#`), which
  `#[StartsWith('ORD-')]` produced as well, are rejected by JSON Schema
  validators; they are now written without them.
- **A second pattern attribute** silently replaced the first one; it is now
  described in a note.
- **`422` was missing** for actions that take a laravel-data `Dto`.
- The schema cache didn't notice a changed enum used as `#[In(Status::A)]`.

## [0.7.0] - 2026-12-30

### Changed
- **`Data` returned from a POST route is documented as `201`**, the status
  laravel-data really answers with (it was `200`). A class that overrides
  `calculateResponseStatus()` gets its own status; `->setStatusCode()` and
  `#[Response(...)]` on the route still win.
- **Response wrapping is documented**: `config('data.wrap')`,
  `defaultWrap()`, `->wrap('key')` and `->withoutWrapping()`, including
  collections nested in a `Data` object and the envelope key of paginated
  collections.

### Added
- **Query builder lists from class constants** (`self::FILTERS`,
  `ListOptions::SORTS`, `Column::Name->value`), spreads inside arrays,
  `array_merge()` and `$filters[] = ...`.
- **Renamed query parameters**: `config('query-builder.parameters')` and
  `config('json-api-paginate')` (names, default and maximum page size,
  cursor pagination) are followed.
- `defaultSorts()`, several default sorts, and `AllowedSort` default sorts
  with a direction.
- `only` / `except` of `#[Enum]` narrow the documented values.
- `#[GreaterThan('field')]` and its siblings describe the field they compare
  with.

### Fixed
- **Generation crashed** on a `FieldReference` in `#[RequiredWith]` and the
  other list attributes, and on `->allowedFilters(...)` used as a
  first-class callable.
- **`Data::collect(User::paginate())`** was documented as a plain array; it
  is now the paginator it returns (also `simplePaginate()` and
  `cursorPaginate()`), with its `page` / `cursor` parameter.
- **Named attribute arguments** (`#[Min(value: 3)]`) were ignored.
- **The order of validation attributes mattered**: `#[Max(10), IntegerType]`
  after `#[GreaterThan(0)]` lost the bounds.
- **`AllowedFilter::trashed()`** without a name was missing; it is now
  `filter[trashed]` with `with` / `only`.
- **Duplicate query parameters** when two branches allow the same filter,
  and a leading `-` in the names of allowed sorts.
- **Nested `Data` in a query string** was one object parameter PHP can't
  parse; it is now `owner[name]`.
- **`#[Date]` / `#[DateFormat]`** changed the date format of responses,
  which only the transformer decides.
- `@example` / `@default` values were cut at the first `*`, `true` became a
  boolean on string properties, and JSON lists stayed text on arrays.

## [0.6.0] - 2026-11-23

### Added
- **File uploads.** `UploadedFile` properties are binary fields (they were
  `type: object`), and a `Data` body containing one is
  `multipart/form-data` with bracket keys for nested values
  (`address[city]`, `tags[]`). Files narrowed by `#[Image]` count too.
  Idea from HishamM1/scramble-extras.
- **`page` / `cursor` query parameters** for GET routes returning a
  `PaginatedDataCollection` / `CursorPaginatedDataCollection` (also through
  `->toResponse($request)`), unless the operation already documents one.
  Idea from HishamM1/scramble-extras.
- **Query builder configuration outside the route method** is documented:
  lists held in local variables (`->allowedFilters($filters)`, including
  `...$sorts`), query builders set up in methods the route calls
  (`$this->query()`, `self::` / `static::`), and `QueryBuilder` subclasses
  that configure themselves (`new UserListQuery`, `UserListQuery::make()`),
  including their model from `parent::__construct(User::query())` for enum
  casts. Idea from HishamM1/scramble-extras.
- **`whereIn` route constraints** become an enum on the matching path
  parameter, keeping its type (string or integer) and default.
  `Route::whereIn('kind', ['a', 'b'])` and backed enum cases are handled;
  other `where()` patterns are left alone. Ported from
  [HishamM1/scramble-extras](https://github.com/HishamM1/scramble-extras).

### Fixed
- **Date formats from transformers and casts.** A `Carbon` property was
  always documented as `date-time`. It now follows the format laravel-data
  really uses: `#[WithTransformer(DateTimeInterfaceTransformer::class,
  format: ...)]` for responses, `#[WithCast(DateTimeInterfaceCast::class,
  format: ...)]` for requests, otherwise `config('data.date_format')`
  (`Y-m-d` → `date`; formats without an OpenAPI equivalent become a note).
  Idea from HishamM1/scramble-extras.
- **Data classes with `rules()`** got a second request body: Scramble takes
  any class with `rules()` for a form request, so the body became an
  `allOf` of the Data schema and a stray FQCN-named component. The
  constraints from `rules()` (as Scramble maps them) are now folded into
  the Data schema, for request bodies and query parameters alike. Needs a
  Scramble version with `FormRequestParametersExtractor::ignoreInstanceOf()`;
  older versions keep the `allOf`.
- **`$data->toResponse($request)`** (also on collections) was documented as
  a string response. It now documents the Data or collection schema and
  keeps a changed status code. Ported from HishamM1/scramble-extras.
- **Query parameters listed twice.** A query-builder parameter the route
  already documents (a `#[QueryParameter]` attribute, a `Data` property) is
  no longer added a second time; the existing one wins. Ported from
  HishamM1/scramble-extras.
- **Operation ids of PUT/PATCH routes.** Documenting both methods gave them
  clashing ids, which Scramble replaced with long class-based ones
  (`…user.update_0` / `…user.update_1`). The first method keeps the plain
  id, the others get a method suffix (`user.update.patch`). Ported from
  HishamM1/scramble-extras.
- **Schema cache served broken and stale schemas.** With the cache on (the
  default), a warm cache stripped all properties from components and
  request bodies, and its entries were effectively never reused. Only
  response schemas are cached now; an entry is invalidated when the Data
  class, a parent class, a trait or a class named in its attributes
  changes, or when Scramble, laravel-data or this package is upgraded.
- **`#[GreaterThan]`, `#[LessThan]`, `#[MultipleOf]`** never reached the
  generated document (`exclusiveMinimum` / `exclusiveMaximum` / `multipleOf`).
- **Property names** now follow laravel-data's own mapping: `MapName(input,
  output)`, `MapInputName`, `MapOutputName` (property or class) and
  `data.name_mapping_strategy`. Several of these were wrong or ignored.
- **Paginated envelopes** now match what laravel-data returns:
  `PaginatedDataCollection` has `links` as a list and the page URLs in
  `meta`; `CursorPaginatedDataCollection` nests the cursors under `meta`.
- **`Data` arguments on GET/DELETE/HEAD** are documented as query
  parameters instead of an invalid `in: body` parameter.
- **PHPDoc types with spaces** in constructor `@param` tags (e.g.
  `array<string, mixed>`) and multi-line `@var` array shapes are read
  correctly.
- **`#[MinDigits]`/`#[MaxDigits]`/`#[Digits]`/`#[DigitsBetween]` on `int`**
  bound the value instead of emitting the digit count as `minimum`/`maximum`.
- **`#[Min]`/`#[Max]`/`#[Size]` on arrays** set `minItems`/`maxItems`; on
  uploaded files they are described in kilobytes instead of emitted as
  string lengths.
- **Query builder:** filters with chained modifiers
  (`AllowedFilter::exact('x')->default(...)`), `AllowedSort::*` and
  `AllowedInclude::*` entries are documented; implicit `{relation}Count` /
  `{relation}Exists` includes are listed; exact-filter enums are detected
  from `casts()` and from the internal column of an aliased filter.
- **Nested `Data` in request bodies** use their own input projection
  instead of referencing the output component.
- **Response schemas** mark nullable and defaulted properties as required
  (laravel-data always writes them).
- **Native union types** (`int|string|null`) document every member.
- **`#[Regex]` with modifiers** and **`#[DateFormat]`** are no longer
  documented with a different meaning.

### Removed
- **Laravel 11 support.** Every 11.x release has unpatched security
  advisories, so it can no longer be installed or tested.
- `DataClassNameRegistry` (internal; no longer used by the cache).

## [0.5.0] - 2026-11-22

### Fixed
- **Query-builder parameters missing from the spec.** `filter[...]`, `sort`,
  `include` and `fields[...]` were never documented: Scramble collects
  operation extensions from its global extension list once, while its own
  service provider boots (before this package's), so
  `QueryBuilderOperationExtension` registered via `registerExtensions()`
  never reached the operation pipeline. It is now appended to the pipeline
  directly. The `config/scramble.php` workaround is no longer needed, but
  keeping it is harmless (the extension is not run twice).

## [0.4.0] - 2026-07-23

### Added
- **422 for `Data`-typed actions.** A controller action type-hinted with a
  `Data` class is resolved and validated by Laravel exactly like a
  `FormRequest` would be, but core Scramble only checked for `FormRequest`
  when deciding whether to document a `422` response. Mirrors core's own
  `ErrorResponsesExtension` handling.
- **`PATCH` documented alongside `PUT`.** Scramble's default route-methods
  resolver only documents the first HTTP method a route responds to, so
  `Route::apiResource()`'s update action (registered for both `PUT` and
  `PATCH` on one Route) only ever produced a `put` operation. Opt out with
  `SCRAMBLE_EXTRAS_EXPAND_ROUTE_METHODS=false` /
  `scramble-extras.expand_route_methods`. Requires a `dedoc/scramble` version
  with `GeneratorConfig::resolveOperationMethodsUsing()` (added after this
  package's 0.13.0 floor); on older installs this feature is a no-op rather
  than an error.

### Fixed
- **`PaginatedDataCollection`/`CursorPaginatedDataCollection`/`DataCollection`
  response envelopes were empty when the item type came from a spec-correct,
  two-argument generic docblock** (`PaginatedDataCollection<int, ProductData>`,
  matching spatie/laravel-data's own `<TKey of array-key, TValue>` template
  declaration, mirroring `Illuminate\Support\Collection`). The three
  `*TypeToSchemaExtension` classes always read the item type off
  `templateTypes[0]`, which only holds it in the single-template shape
  Scramble's flow inference produces from a bare `Data::collect()` call with
  no docblock; `TValue` is the *last* template parameter, not the first.
- Stale test assertion against a `dedoc/scramble` `Type::toArray()` shape
  that changed between patch releases within this package's `^0.13.0` range
  (scalar `example` key on 0.13.0, folded into the plural `examples` list on
  later 0.13.x) — the underlying `SchemaAttributeApplier` behavior was never
  wrong, only the test's expectation of a fixed output shape.

## [0.3.0] - 2026-06-12

### Changed
- **Require `dedoc/scramble ^0.13`** (previously `^0.12.20`). The full test
  suite (60 tests) passes unchanged against Scramble 0.13.27, so no extension
  code needed to change. The 0.12 line is dropped to avoid maintaining
  compatibility shims across two diverging internal-API versions; projects
  still on Scramble 0.12 should stay on scramble-extras 0.2.x.

## [0.2.0] - 2026-05-30

### Added
- Publishable `config/scramble-extras.php` with `cache.enabled` and `cache.path`
  options (also settable via `SCRAMBLE_EXTRAS_CACHE` / `SCRAMBLE_EXTRAS_CACHE_PATH`).
- Full test suite: unit tests for the attribute → OpenAPI applier, query-builder
  AST extraction, schema cache, support types, and return-type inference, plus an
  end-to-end Scramble generation test booted with `orchestra/testbench`.
- GitHub Actions CI matrix across PHP 8.2 / 8.3 / 8.4 and lowest/stable dependencies,
  plus a CI status badge in the README.

### Changed
- Test suite uses `#[Test]` attributes instead of the `test` method-name prefix.
  Dev tooling allows `phpunit/phpunit ^11.5 || ^12.0`: PHP 8.3+ runs on PHPUnit 12,
  while PHP 8.2 (still a supported runtime) runs on PHPUnit 11, which is the last
  line that supports PHP 8.2.

### Changed
- **Request bodies are now inlined** instead of `$ref`-ing a shared component.
  When a `Data` class is used as both a response and a request body, the input
  and output projections differ (`#[Computed]`, `#[Hidden]`, `Optional`,
  `#[MapInputName]`); sharing a component name made the request body describe the
  output shape. Response schemas remain reusable `$ref` components.
- `SchemaCache` writes are deferred and flushed once on shutdown rather than
  rewritten on every schema build, and the cache file now carries a signature
  derived from the installed Scramble version so it self-invalidates after an
  upgrade.

### Fixed
- Use `Response::description()` instead of `Response::setDescription()` on
  paginated/cursor responses; `setDescription()` does not exist on Scramble
  0.12.20 (the declared minimum), so generation crashed on older-but-supported
  Scramble versions. The `^0.12.20` floor is now actually honored.
- Extracted `QueryBuilderUsageVisitor` into its own file for PSR-4 compliance.
- Removed unused imports.

## [0.1.0] - 2026-05-04

### Added
- Initial release: Spatie Laravel Data (input/output schemas), all Spatie
  validation attributes, paginated/cursor/plain Data collections, Spatie Laravel
  Query Builder parameter extraction, and a persistent schema cache.

[Unreleased]: https://github.com/pjadanowski/scramble-extras/compare/v0.10.0...HEAD
[0.10.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/pjadanowski/scramble-extras/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/pjadanowski/scramble-extras/releases/tag/v0.1.0
