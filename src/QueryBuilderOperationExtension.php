<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Infer\Reflector\MethodReflector;
use Dedoc\Scramble\Infer\Services\FileNameResolver;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Spatie\QueryBuilder\AllowedInclude;
use Throwable;

/**
 * Walks a controller method's AST for spatie/laravel-query-builder usage and
 * adds matching query parameters to the OpenAPI operation.
 *
 * Extracts:
 *  - allowedFilters (string literals + AllowedFilter::exact/partial/scope/...)
 *  - allowedSorts, allowedIncludes, allowedFields
 *  - defaultSort(s) (-> sort param default)
 *  - jsonPaginate (-> page[number]/page[size], or page[cursor]/page[size])
 *  - the model class from QueryBuilder::for(Model::class) (used to detect
 *    enum-cast columns and emit `enum` on exact filters).
 *
 * Parameters are named after config('query-builder.parameters') and
 * config('json-api-paginate'), which can rename all of them.
 */
class QueryBuilderOperationExtension extends OperationExtension
{
    use FindsQueryParameters;

    /**
     * Upper bound on the methods walked per route, so a large call graph
     * can't make generation crawl.
     */
    private const MAX_METHODS = 25;

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $methodNode = $routeInfo->methodNode();
        if ($methodNode === null || $methodNode->stmts === null) {
            return;
        }

        $finder = new QueryBuilderUsageVisitor(null);

        // index(UserQuery $query): the container runs its constructor.
        foreach ($routeInfo->reflectionMethod()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                $finder->followQueryBuilder($type->getName(), '__construct');
            }
        }

        $this->walk($finder, $methodNode, $this->nameResolverFor($routeInfo->reflectionMethod()?->getDeclaringClass()->getName()), $routeInfo->className(), $routeInfo->methodName());

        if (! $finder->found) {
            return;
        }

        // A parameter the route already documents (a #[QueryParameter]
        // attribute, a Data property) is more specific than the generic one
        // derived here, so it wins instead of being listed twice.
        $params = array_values(array_filter(
            $this->buildParameters($finder),
            fn (Parameter $new) => ! $this->hasQueryParameter($operation, $new->name),
        ));

        if ($params !== []) {
            $operation->addParameters($params);
        }
    }

    /**
     * Walks the route method, then every method it leads to: methods of the
     * same class it calls, and the code of QueryBuilder subclasses it
     * instantiates. Framework and query-builder internals aren't walked.
     */
    protected function walk(
        QueryBuilderUsageVisitor $finder,
        ClassMethod $routeMethod,
        ?FileNameResolver $routeResolver,
        ?string $class,
        ?string $method,
    ): void {
        $traverser = new NodeTraverser;
        $traverser->addVisitor($finder);

        $finder->enterClass($class, $routeResolver);
        $traverser->traverse($routeMethod->stmts ?? []);

        $visited = $class !== null && $method !== null ? [strtolower($class.'::'.$method) => true] : [];

        while (($next = array_shift($finder->pendingMethods)) !== null && count($visited) < self::MAX_METHODS) {
            [$nextClass, $nextMethod] = $next;
            $key = strtolower($nextClass.'::'.$nextMethod);

            if (isset($visited[$key]) || ! method_exists($nextClass, $nextMethod)) {
                continue;
            }
            $visited[$key] = true;

            $declaring = (new ReflectionMethod($nextClass, $nextMethod))->getDeclaringClass()->getName();
            if (str_starts_with($declaring, 'Spatie\\QueryBuilder\\') || str_starts_with($declaring, 'Illuminate\\')) {
                continue;
            }

            try {
                $node = MethodReflector::make($declaring, $nextMethod)->getAstNode();
            } catch (Throwable) {
                continue;
            }

            if ($node?->stmts === null) {
                continue;
            }

            // $this / self / static inside it still mean the class it was
            // reached through (a subclass may override what it calls).
            $finder->enterClass($nextClass, $this->nameResolverFor($declaring));
            $traverser->traverse($node->stmts);
        }
    }

    protected function nameResolverFor(?string $class): ?FileNameResolver
    {
        $file = $class !== null && class_exists($class) ? (new ReflectionClass($class))->getFileName() : false;

        return $file ? FileNameResolver::createForFile($file) : null;
    }

    /**
     * @return Parameter[]
     */
    protected function buildParameters(QueryBuilderUsageVisitor $finder): array
    {
        $parameters = [];
        $modelEnumCasts = $finder->modelClass ? $this->resolveEnumCasts($finder->modelClass) : [];

        foreach ($finder->filters as $filter) {
            $parameters[] = $this->buildFilterParameter($filter, $modelEnumCasts);
        }

        if ($finder->sorts !== []) {
            $sort = new OpenApiStringType;
            if ($finder->defaultSort !== null) {
                $sort->default($finder->defaultSort);
            }

            $parameters[] = $this->queryParameter(
                $this->parameterName('sort'),
                'Sort the result. Prefix with `-` for descending order. '.$this->listDescription($finder->sorts),
                $sort,
            );
        }

        $includes = $this->expandIncludes($finder->includeEntries);
        if ($includes !== []) {
            $parameters[] = $this->queryParameter(
                $this->parameterName('include'),
                'Include related resources. '.$this->listDescription($includes),
            );
        }

        $fieldsName = $this->parameterName('fields');
        foreach ($this->groupFieldsByResource($finder->fields) as $resource => $fields) {
            $parameters[] = $this->queryParameter(
                $resource === '_root' ? $fieldsName : "{$fieldsName}[{$resource}]",
                'Sparse fieldset. Comma separated. '.$this->allowedDescription($fields),
            );
        }

        if ($finder->jsonPaginate) {
            array_push($parameters, ...$this->jsonPaginateParameters());
        }

        return $parameters;
    }

    protected function queryParameter(string $name, string $description, ?OpenApiType $type = null): Parameter
    {
        return (new Parameter($name, 'query'))
            ->description($description)
            ->setSchema(Schema::fromType($type ?? new OpenApiStringType));
    }

    protected function parameterName(string $parameter): string
    {
        return config("query-builder.parameters.{$parameter}") ?? $parameter;
    }

    /**
     * With the filter parameter set to null, the query builder reads filters
     * from the top level: `?name=` instead of `?filter[name]=`.
     */
    protected function filterName(string $filter): string
    {
        $isTopLevel = config()->has('query-builder.parameters.filter') && config('query-builder.parameters.filter') === null;

        return $isTopLevel ? $filter : $this->parameterName('filter')."[{$filter}]";
    }

    /**
     * @param  array<int, string>  $values
     */
    protected function listDescription(array $values): string
    {
        return 'Multiple values can be passed, separated via `,`. '.$this->allowedDescription($values);
    }

    /**
     * @param  array<int, string>  $values
     */
    protected function allowedDescription(array $values): string
    {
        return 'Allowed: `'.implode('`, `', $values).'`';
    }

    /**
     * The parameters spatie/laravel-json-api-paginate reads, with its
     * defaults for what isn't configured.
     *
     * @return Parameter[]
     */
    protected function jsonPaginateParameters(): array
    {
        $config = (array) config('json-api-paginate');
        $page = $config['pagination_parameter'] ?? 'page';

        $size = new OpenApiIntegerType;
        if (isset($config['default_size'])) {
            $size->default((int) $config['default_size']);
        }
        if (isset($config['max_results'])) {
            $size->setMax((int) $config['max_results']);
        }

        $position = ($config['use_cursor_pagination'] ?? false)
            ? $this->queryParameter($page.'['.($config['cursor_parameter'] ?? 'cursor').']', 'Cursor of the page to show.')
            : $this->queryParameter(
                $page.'['.($config['number_parameter'] ?? 'number').']',
                'Page number (starts at 1).',
                (new OpenApiIntegerType)->default(1),
            );

        return [
            $position,
            $this->queryParameter($page.'['.($config['size_parameter'] ?? 'size').']', 'Number of items per page.', $size),
        ];
    }

    /**
     * @param  array{name: string, kind: string, column?: string, default?: string, description?: string, example?: mixed, format?: string}  $filter
     * @param  array<string, array<int, scalar>>  $modelEnumCasts
     */
    protected function buildFilterParameter(array $filter, array $modelEnumCasts): Parameter
    {
        $type = new OpenApiStringType;

        if (isset($filter['format'])) {
            $type->format($filter['format']);
        }

        // exact filter on an enum-cast column → emit enum schema. An aliased
        // filter (`exact('state', 'status')`) is cast by its internal column.
        $column = $filter['column'] ?? $filter['name'];
        if ($filter['kind'] === 'exact' && isset($modelEnumCasts[$column])) {
            $type->enum($modelEnumCasts[$column]);
        }

        if ($filter['kind'] === 'trashed') {
            $type->enum(['with', 'only']);
        }

        if (isset($filter['default'])) {
            $type->default($filter['default']);
        }

        $parameter = $this->queryParameter(
            $this->filterName($filter['name']),
            $this->describeFilter($filter),
            $type,
        );

        if (isset($filter['example'])) {
            $parameter->example($filter['example']);
        }

        return $parameter;
    }

    /**
     * @param  array{name: string, kind: string, description?: string}  $filter
     */
    protected function describeFilter(array $filter): string
    {
        $base = trim($filter['description'] ?? '');

        $kindNote = match ($filter['kind']) {
            'exact' => 'Exact match.',
            'partial' => 'Partial (LIKE %value%) match.',
            'beginsWith', 'beginsWithStrict' => 'Begins-with match.',
            'endsWith', 'endsWithStrict' => 'Ends-with match.',
            'belongsTo' => 'Filters related belongsTo records.',
            'scope' => 'Applies a model scope.',
            'callback' => 'Applies a custom callback filter.',
            'trashed' => 'Filters soft-deleted records.',
            'operator' => 'Operator filter.',
            'custom' => 'Custom filter class.',
            'groupOr' => 'Matches any of the grouped filters.',
            'groupAnd' => 'Matches all of the grouped filters.',
            default => '',
        };

        return trim($base.($base !== '' && $kindNote !== '' ? ' ' : '').$kindNote);
    }

    /**
     * @return array<string, array<int, scalar>>
     */
    protected function resolveEnumCasts(string $modelClass): array
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return [];
        }

        try {
            $instance = (new ReflectionClass($modelClass))->newInstanceWithoutConstructor();
            if (! $instance instanceof Model) {
                return [];
            }
            $casts = $instance->getCasts();

            // Laravel 11+ declares casts in a casts() method, merged into
            // $casts by the model constructor - which isn't run here.
            if (method_exists($instance, 'casts')) {
                $castsMethod = new ReflectionMethod($instance, 'casts');
                $casts = array_merge($casts, (array) $castsMethod->invoke($instance));
            }
        } catch (Throwable) {
            return [];
        }

        $result = [];
        foreach ($casts as $column => $castTarget) {
            if (! is_string($castTarget) || ! is_a($castTarget, \BackedEnum::class, true)) {
                continue;
            }

            $result[$column] = array_map(
                fn (\BackedEnum $case) => $case->value,
                $castTarget::cases(),
            );
        }

        return $result;
    }

    /**
     * The include names the query builder actually allows for the declared
     * includes (same rules in spatie/laravel-query-builder 6 and 7):
     *  - a string ending in the count/exists suffix allows only itself;
     *  - any other string allows every segment of its path (`a.b` allows `a`
     *    and `a.b`) plus `{segment}Count` / `{segment}Exists` for the
     *    top-level segment;
     *  - AllowedInclude::relationship() expands the same way in v6, and
     *    allows only its own name in v7;
     *  - other builders (count, exists, callback, custom) allow their name.
     *
     * @param  array<int, array{name: string, kind: string}>  $entries
     * @return array<int, string>
     */
    protected function expandIncludes(array $entries): array
    {
        $countSuffix = config('query-builder.suffixes.count') ?? config('query-builder.count_suffix') ?? 'Count';
        $existsSuffix = config('query-builder.suffixes.exists') ?? config('query-builder.exists_suffix') ?? 'Exists';

        $includes = [];

        foreach ($entries as ['name' => $name, 'kind' => $kind]) {
            $expands = match ($kind) {
                'string' => ! str_ends_with($name, $countSuffix) && ! str_ends_with($name, $existsSuffix),
                'relationship' => $this->relationshipBuilderExpands(),
                default => false,
            };

            if (! $expands) {
                $includes[] = $name;

                continue;
            }

            $path = [];
            foreach (explode('.', $name) as $segment) {
                $path[] = $segment;
                $includes[] = implode('.', $path);

                if (count($path) === 1) {
                    $includes[] = $segment.$countSuffix;
                    $includes[] = $segment.$existsSuffix;
                }
            }
        }

        return array_values(array_unique($includes));
    }

    /**
     * In v6, AllowedInclude::relationship() returns a collection of the
     * relationship plus its count/exists includes; in v7 a single include.
     */
    protected function relationshipBuilderExpands(): bool
    {
        if (! class_exists(AllowedInclude::class)) {
            return false;
        }

        $returnType = (new ReflectionMethod(AllowedInclude::class, 'relationship'))->getReturnType();

        return $returnType instanceof ReflectionNamedType && is_a($returnType->getName(), Collection::class, true);
    }

    /**
     * The last part is the field, the rest its resource: `posts.comments.id`
     * is asked for with `fields[posts.comments]=id`.
     *
     * @param  array<int, string>  $fields
     * @return array<string, array<int, string>>
     */
    protected function groupFieldsByResource(array $fields): array
    {
        $groups = [];
        foreach ($fields as $field) {
            $resource = str_contains($field, '.') ? Str::beforeLast($field, '.') : '_root';
            $groups[$resource][] = Str::afterLast($field, '.');
        }

        return $groups;
    }
}
