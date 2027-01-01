<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionNamedType;
use Spatie\QueryBuilder\AllowedInclude;

/**
 * The query parameters of a query builder, as its usage in the code allows them.
 *
 * They are named after config('query-builder.parameters') and
 * config('json-api-paginate'), which can rename all of them.
 */
class QueryBuilderParameters
{
    /**
     * @return list<Parameter>
     */
    public function build(QueryBuilderUsageVisitor $usage): array
    {
        $enumCasts = ModelEnumCasts::of($usage->modelClass);

        return [
            ...array_map(fn (array $filter) => $this->buildFilterParameter($filter, $enumCasts), $usage->filters),
            ...$this->sortParameters($usage->sorts, $usage->defaultSort),
            ...$this->includeParameters($usage->includeEntries),
            ...$this->fieldParameters($usage->fields),
            ...($usage->jsonPaginate ? $this->jsonPaginateParameters() : []),
        ];
    }

    /**
     * @param  array<int, string>  $sorts
     * @return list<Parameter>
     */
    protected function sortParameters(array $sorts, ?string $default): array
    {
        if ($sorts === []) {
            return [];
        }

        $type = new OpenApiStringType;
        if ($default !== null) {
            $type->default($default);
        }

        return [$this->queryParameter(
            $this->parameterName('sort'),
            'Sort the result. Prefix with `-` for descending order. '.$this->listDescription($sorts),
            $type,
        )];
    }

    /**
     * @param  array<int, array{name: string, kind: string}>  $entries
     * @return list<Parameter>
     */
    protected function includeParameters(array $entries): array
    {
        $includes = $this->expandIncludes($entries);

        return $includes === [] ? [] : [$this->queryParameter(
            $this->parameterName('include'),
            'Include related resources. '.$this->listDescription($includes),
        )];
    }

    /**
     * @param  array<int, string>  $fields
     * @return list<Parameter>
     */
    protected function fieldParameters(array $fields): array
    {
        $name = $this->parameterName('fields');
        $parameters = [];

        foreach ($this->groupFieldsByResource($fields) as $resource => $names) {
            $parameters[] = $this->queryParameter(
                $resource === '_root' ? $name : "{$name}[{$resource}]",
                'Sparse fieldset. Comma separated. '.$this->allowedDescription($names),
            );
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
