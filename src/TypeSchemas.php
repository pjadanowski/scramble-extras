<?php

namespace PawelJadanowski\ScrambleExtras;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\ObjectType as ScrambleObjectType;
use Dedoc\Scramble\Support\Type\Type as ScrambleType;
use Dedoc\Scramble\Support\Type\Union;

/**
 * Hands the types of Data properties to Scramble, prepared for the schema being
 * built.
 */
class TypeSchemas
{
    /**
     * Classes handed to the transformer: the cache dependencies of a schema
     * built with them.
     *
     * @var array<int, string>
     */
    public array $referencedClasses = [];

    public function __construct(protected TypeTransformer $openApiTransformer) {}

    public function transform(ScrambleType $type): OpenApiType
    {
        $type = $this->withCarbonDates($type);
        $this->collectClasses($type);

        return $this->openApiTransformer->transform($this->bypassTransformCacheForInput($type));
    }

    /**
     * Scramble's TypeTransformer caches results by type name, so the input
     * schema of a nested Data and its output reference would be served for
     * each other. While building an input schema, every object type is
     * tagged with an attribute, which makes the transformer skip its cache.
     */
    protected function bypassTransformCacheForInput(ScrambleType $type): ScrambleType
    {
        if (InputBuild::isActive()) {
            foreach ($this->objectTypesIn($type) as $objectType) {
                $objectType->setAttribute(InputBuild::ATTRIBUTE, true);
            }
        }

        return $type;
    }

    /**
     * Records the classes inside a type (`array<int, FooData>`,
     * `Collection<int, StatusEnum>`, ...) as cache dependencies.
     */
    protected function collectClasses(ScrambleType $type): void
    {
        foreach ($this->objectTypesIn($type) as $objectType) {
            if (class_exists($objectType->name) || enum_exists($objectType->name)) {
                $this->referencedClasses[] = $objectType->name;
            }
        }
    }

    /**
     * Every object type in $type: itself, and those inside generics, arrays,
     * array shapes and unions.
     *
     * @return iterable<ScrambleObjectType>
     */
    protected function objectTypesIn(ScrambleType $type): iterable
    {
        if ($type instanceof ScrambleObjectType) {
            yield $type;
        }

        $inner = match (true) {
            $type instanceof Generic => $type->templateTypes,
            $type instanceof ArrayType => [$type->value],
            $type instanceof Union => $type->types,
            $type instanceof KeyedArrayType => array_map(fn (ArrayItemType_ $item) => $item->value, $type->items),
            default => [],
        };

        foreach ($inner as $innerType) {
            yield from $this->objectTypesIn($innerType);
        }
    }

    /**
     * laravel-data reads and writes every kind of date the same way, but
     * Scramble only knows Carbon.
     */
    protected function withCarbonDates(ScrambleType $type): ScrambleType
    {
        if ($type instanceof Union) {
            return new Union(array_map($this->withCarbonDates(...), $type->types));
        }

        return $type instanceof ScrambleObjectType && $type->isInstanceOf(DateTimeInterface::class)
            ? new ScrambleObjectType(CarbonInterface::class)
            : $type;
    }
}
