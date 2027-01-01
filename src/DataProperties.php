<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use ReflectionClass;
use ReflectionProperty;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;

/**
 * Describes the properties of a Data class, as one side of the API sees them.
 */
abstract class DataProperties
{
    public readonly TypeSchemas $schemas;

    protected PropertyTypeResolver $types;

    protected PropertyPhpDoc $phpDoc;

    protected SchemaAttributeApplier $applier;

    protected PropertyDateFormat $dates;

    public function __construct(TypeTransformer $openApiTransformer)
    {
        $this->phpDoc = new PropertyPhpDoc;
        $this->schemas = new TypeSchemas($openApiTransformer);
        $this->types = new PropertyTypeResolver($this->schemas, $this->phpDoc);
        $this->applier = new SchemaAttributeApplier;
        $this->dates = new PropertyDateFormat;
    }

    /**
     * @return list<array{name: string, type: OpenApiType, required: bool}>
     */
    abstract public function describe(string $dataClass): array;

    abstract protected function isDocumented(ReflectionProperty $property): bool;

    /**
     * The name laravel-data maps the property to on this side, if it does.
     */
    abstract protected function mappedName(DataProperty $property): ?string;

    /**
     * The documented properties by name. Names are taken from laravel-data's
     * own metadata, so every mapping source is honoured: MapName(input,
     * output), MapInputName, MapOutputName on the property or the class, and
     * config('data.name_mapping_strategy').
     *
     * @return array<string, ReflectionProperty>
     */
    protected function documentedProperties(string $dataClass): array
    {
        $definitions = app(DataConfig::class)->getDataClass($dataClass)->properties;
        $properties = [];

        foreach ((new ReflectionClass($dataClass))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && $this->isDocumented($property)) {
                $definition = $definitions->get($property->getName());
                $name = $definition === null ? null : $this->mappedName($definition);
                $properties[$name ?? $property->getName()] = $property;
            }
        }

        return $properties;
    }

    /**
     * The analyzed type with the texts and values of the property's PHPDoc.
     */
    protected function documented(ReflectionProperty $property, AttributeAnalysis $analysis): OpenApiType
    {
        $this->applyDeprecation($property, $analysis);
        $this->applier->applyExamplesFromPhpDoc($property, $analysis->type);

        $description = trim(implode(' ', [$this->phpDoc->description($property), ...$analysis->notes]));
        if ($description !== '') {
            $analysis->type->setDescription($description);
        }

        return $this->isAnything($analysis->type)
            ? (new AnyType)->addProperties($analysis->type)
            : $analysis->type;
    }

    /**
     * Whether neither the type nor an attribute says what the value is.
     * Scramble's unknown type is a string to the reader.
     */
    protected function isAnything(OpenApiType $type): bool
    {
        return $type instanceof UnknownType && $type->format === '' && $type->min === null && $type->max === null;
    }

    protected function applyDeprecation(ReflectionProperty $property, AttributeAnalysis $analysis): void
    {
        $deprecation = $this->phpDoc->deprecation($property);

        if ($deprecation === null) {
            return;
        }

        // Older Scramble versions have no `deprecated` on a schema.
        if (method_exists($analysis->type, 'deprecated')) {
            $analysis->type->deprecated(true);
        }

        $analysis->addNote($deprecation === '' ? '' : "Deprecated: {$deprecation}");
    }

    protected function hasAttribute(ReflectionProperty $property, string $attributeClass): bool
    {
        return $property->getAttributes($attributeClass) !== [];
    }
}
