<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Discriminator;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Type\ObjectType;

/**
 * Documents a PolymorphicData as any of its classes.
 */
class PolymorphicSchemas
{
    public function __construct(protected TypeTransformer $openApiTransformer) {}

    /**
     * References to the components of the classes, or inlined schemas when the
     * Data is returned in a shape of its own.
     */
    public function output(string $dataClass, ResponseShape $shape): OpenApiType
    {
        $variants = PolymorphicData::variants($dataClass);

        $schemas = array_map(function (string $variant) use ($shape) {
            $type = new ObjectType($variant);

            return $this->openApiTransformer->transform($shape->isEmpty() ? $type : $shape->on($type));
        }, array_keys($variants));

        return $this->discriminate((new AnyOf)->setItems($schemas), $dataClass, array_values($variants));
    }

    /**
     * The classes as the client sends them, each with its own values of the
     * properties that decide.
     */
    public function input(string $dataClass): AnyOf
    {
        $schemas = [];

        foreach (PolymorphicData::variants($dataClass) as $variant => $values) {
            $schema = (new LaravelDataReflector($this->openApiTransformer))->buildSchema($variant, input: true);

            foreach (PolymorphicData::discriminators($dataClass) as $name => $property) {
                $name = $property->inputMappedName ?? $name;

                if (isset($values[$property->name]) && $schema->hasProperty($name)) {
                    $schema->addProperty($name, $this->oneOf($values[$property->name], $schema->getProperty($name)));
                }
            }

            $schemas[] = $schema;
        }

        return (new AnyOf)->setItems($schemas);
    }

    /**
     * The properties of every class in one object, for parameters and form
     * fields, which have no alternatives. Only what all of them require is
     * required.
     */
    public static function merge(AnyOf $schemas): OpenApiObjectType
    {
        $merged = new OpenApiObjectType;
        $objects = array_values(array_filter($schemas->items, fn (OpenApiType $item) => $item instanceof OpenApiObjectType));

        foreach ($objects as $object) {
            foreach ($object->properties as $name => $type) {
                $known = $merged->hasProperty($name) ? $merged->getProperty($name) : null;

                if ($known === null) {
                    $merged->addProperty($name, $type);
                } elseif ($known->enum !== [] && $type->enum !== []) {
                    $known->enum(array_values(array_unique([...$known->enum, ...$type->enum])));
                } else {
                    $known->enum([]);
                }
            }
        }

        $required = array_map(fn (OpenApiObjectType $object) => $object->required, $objects);

        return $merged->setRequired($required === [] ? [] : array_values(array_intersect(...$required)));
    }

    /**
     * Tells the reader which value means which component, where one property
     * decides and Scramble can say so.
     *
     * @param  list<array<string, list<int|string>>>  $values  of each schema
     */
    protected function discriminate(AnyOf $schemas, string $dataClass, array $values): AnyOf
    {
        $properties = array_values(PolymorphicData::discriminators($dataClass));

        if (! class_exists(Discriminator::class) || count($properties) !== 1) {
            return $schemas;
        }

        $discriminator = new Discriminator($properties[0]->outputMappedName ?? $properties[0]->name);

        foreach ($schemas->items as $index => $schema) {
            if (! $schema instanceof Reference) {
                return $schemas;
            }

            foreach ($values[$index][$properties[0]->name] ?? [] as $value) {
                $discriminator->addMapping((string) $value, $schema->getUri());
            }
        }

        $schemas->setDiscriminator($discriminator);

        return $schemas;
    }

    /**
     * @param  list<int|string>  $values
     */
    protected function oneOf(array $values, OpenApiType $property): OpenApiType
    {
        $type = array_filter($values, is_string(...)) === [] ? new OpenApiIntegerType : new OpenApiStringType;

        return $type->enum($values)->setDescription($property->description);
    }
}
