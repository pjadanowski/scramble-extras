<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer\Extensions\Event\StaticMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\StaticMethodReturnTypeExtension;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\GenericClassStringType;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Contracts\Pagination\CursorPaginator as CursorPaginatorContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Contracts\Pagination\Paginator as PaginatorContract;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\CursorPaginatedDataCollection;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\PaginatedDataCollection;
use Spatie\LaravelData\Support\Creation\CreationContextFactory;

/**
 * Tells Scramble's type inferencer that `Data::from(...)` returns the static
 * Data subclass and `Data::collect(..., PaginatedDataCollection::class)`
 * returns a generic `PaginatedDataCollection<TheData>`, while
 * `Data::collect(User::paginate())` stays a `LengthAwarePaginator<TheData>`.
 *
 * Why: without these hints, controllers like `return CompanyData::from($x)`
 * resolve to an `unknown`/`string` schema in the OpenAPI output.
 */
class LaravelDataReturnTypeExtension implements StaticMethodReturnTypeExtension
{
    private const DATA_COLLECTIONS = [
        PaginatedDataCollection::class,
        CursorPaginatedDataCollection::class,
        DataCollection::class,
    ];

    /**
     * Contract => the paginator Scramble documents for it. A length-aware
     * paginator is a Paginator too, so it comes first.
     */
    private const PAGINATORS = [
        LengthAwarePaginatorContract::class => LengthAwarePaginator::class,
        CursorPaginatorContract::class => CursorPaginator::class,
        PaginatorContract::class => Paginator::class,
    ];

    public function shouldHandle(string $name): bool
    {
        return class_exists($name) && is_a($name, BaseData::class, true);
    }

    public function getStaticMethodReturnType(StaticMethodCallEvent $event): ?Type
    {
        return self::resolveReturnType($event->callee, $event->name, $event->getArg('into', 1), $event->getArg('items', 0));
    }

    public static function resolveReturnType(string $dataClass, string $method, ?Type $intoArg, ?Type $itemsArg = null): ?Type
    {
        return match ($method) {
            'from' => new ObjectType($dataClass),
            'factory' => new Generic(CreationContextFactory::class, [new ObjectType($dataClass)]),
            'collect' => self::collectReturnType($dataClass, $intoArg, $itemsArg),
            default => null,
        };
    }

    /**
     * laravel-data returns the class asked for with $into, or else keeps the
     * kind of what it was given: collecting a paginator returns a paginator.
     */
    public static function collectReturnType(string $dataClass, ?Type $intoArg, ?Type $itemsArg = null): Type
    {
        // The type of a type-hinted parameter.
        if ($itemsArg instanceof TemplateType) {
            $itemsArg = $itemsArg->is;
        }

        $target = self::resolveClassString($intoArg)
            ?? ($itemsArg instanceof ObjectType ? $itemsArg->name : null);
        $itemType = new ObjectType($dataClass);

        if ($target !== null) {
            foreach (self::DATA_COLLECTIONS as $collection) {
                if (is_a($target, $collection, true)) {
                    return new Generic($collection, [$itemType]);
                }
            }

            foreach (self::PAGINATORS as $contract => $paginator) {
                if (is_a($target, $contract, true)) {
                    return new Generic($paginator, [new IntegerType, $itemType]);
                }
            }
        }

        return new ArrayType(value: $itemType);
    }

    protected static function resolveClassString(?Type $type): ?string
    {
        if ($type instanceof LiteralStringType) {
            return $type->value;
        }

        if ($type instanceof GenericClassStringType) {
            return $type->getValue();
        }

        return null;
    }
}
