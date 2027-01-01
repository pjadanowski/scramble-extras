<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\DateFormat;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;

/**
 * The properties of a Data class as laravel-data writes them in a response.
 */
class OutputProperties extends DataProperties
{
    /**
     * @return list<array{name: string, property: string, type: OpenApiType, required: bool}>
     */
    public function describe(string $dataClass): array
    {
        $wrapKeys = $this->collectionWrapKeys($dataClass);
        $described = [];

        foreach ($this->documentedProperties($dataClass) as $name => $property) {
            $described[] = [
                'name' => (string) $name,
                'property' => $property->getName(),
                'type' => $this->describeType($property, $wrapKeys[$property->getName()] ?? null),
                // laravel-data writes every property except Optional and Lazy ones
                // (null for a nullable one, the default for a defaulted one).
                // Validation attributes like #[Sometimes] only affect input.
                'required' => ! $this->types->accepts($property, Optional::class) && ! $this->types->accepts($property, Lazy::class),
            ];
        }

        return $described;
    }

    protected function isDocumented(ReflectionProperty $property): bool
    {
        return ! $this->hasAttribute($property, Hidden::class);
    }

    protected function mappedName(DataProperty $property): ?string
    {
        return $property->outputMappedName;
    }

    protected function describeType(ReflectionProperty $property, ?string $wrapKey): OpenApiType
    {
        $type = $this->types->resolve($property);

        // How a date is validated says nothing about how it is written.
        $analysis = $this->applier->analyze($property, $type, except: PropertyDateFormat::isDate($type) ? [Date::class, DateFormat::class] : []);
        $this->dates->apply($property, $analysis, input: false);

        $type = $this->documented($property, $analysis);

        return $wrapKey !== null && $type instanceof OpenApiArrayType
            ? ResponseWrapping::wrap($wrapKey, $type->nullable(false))->nullable($this->types->isNullable($property))
            : $type;
    }

    /**
     * laravel-data wraps a collection of Data inside a response in
     * config('data.wrap'), like a top-level one.
     *
     * @return array<string, string> property name => wrap key
     */
    protected function collectionWrapKeys(string $dataClass): array
    {
        $wrapKey = ResponseWrapping::globalKey();
        $keys = [];

        if ($wrapKey !== null) {
            foreach (app(DataConfig::class)->getDataClass($dataClass)->properties as $property) {
                if ($property->type->kind->isDataCollectable()) {
                    $keys[$property->name] = $wrapKey;
                }
            }
        }

        return $keys;
    }
}
