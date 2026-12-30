<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\BaseDataCollectable;
use Spatie\LaravelData\CursorPaginatedDataCollection;
use Spatie\LaravelData\PaginatedDataCollection;

/**
 * A route returning a PaginatedDataCollection (or a Laravel paginator of
 * Data) reads the page to show from
 * the `page` query parameter (Laravel's paginator default), and one
 * returning a CursorPaginatedDataCollection reads `cursor`. A parameter the
 * operation already has (#[QueryParameter], jsonPaginate()'s page[number])
 * is left as it is.
 *
 * Idea from HishamM1/scramble-extras.
 */
class PaginationParametersOperationExtension extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        if (strtolower($operation->method) !== 'get') {
            return;
        }

        $returnType = $routeInfo->getReturnType();

        if (! $returnType instanceof Type) {
            return;
        }

        if ($this->returns($returnType, [PaginatedDataCollection::class, Paginator::class])) {
            $this->addParameter($operation, 'page', (new OpenApiIntegerType)->setMin(1));
        } elseif ($this->returns($returnType, [CursorPaginatedDataCollection::class, CursorPaginator::class])) {
            $this->addParameter($operation, 'cursor', new OpenApiStringType);
        }
    }

    /**
     * Whether the route returns one of $classes: directly, as one member of
     * a union, or as the body of a JsonResponse (->toResponse($request)).
     *
     * @param  list<class-string>  $classes
     */
    protected function returns(Type $type, array $classes): bool
    {
        if ($type instanceof Union) {
            return array_filter($type->types, fn (Type $member) => $this->returns($member, $classes)) !== [];
        }

        if (! $type instanceof ObjectType) {
            return false;
        }

        foreach ($classes as $class) {
            if ($type->isInstanceOf($class)) {
                return $type->isInstanceOf(BaseDataCollectable::class) || $this->holdsData($type);
            }
        }

        return $type instanceof Generic
            && $type->isInstanceOf(JsonResponse::class)
            && isset($type->templateTypes[0])
            && $this->returns($type->templateTypes[0], $classes);
    }

    /**
     * Laravel's own paginators are only handled when they hold Data
     * (`UserData::collect(User::paginate())`); others aren't this package's.
     */
    protected function holdsData(Type $type): bool
    {
        $item = $type instanceof Generic && $type->templateTypes !== [] ? last($type->templateTypes) : null;

        return $item instanceof ObjectType && $item->isInstanceOf(BaseData::class);
    }

    protected function addParameter(Operation $operation, string $name, OpenApiType $schema): void
    {
        // jsonPaginate()'s page[number] is under a configurable name.
        $jsonPaginate = config('json-api-paginate.pagination_parameter') ?? 'page';

        foreach ($operation->parameters as $existing) {
            if ($existing instanceof Parameter && $existing->in === 'query'
                && ($existing->name === $name || Str::startsWith($existing->name, [$name.'[', $jsonPaginate.'[']))) {
                return;
            }
        }

        $operation->addParameters([
            (new Parameter($name, 'query'))->setSchema(Schema::fromType($schema)),
        ]);
    }
}
