<?php

namespace PawelJadanowski\ScrambleExtras;

use DateTimeInterface;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType as OpenApiBooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\NullType as OpenApiNullType;
use Dedoc\Scramble\Support\Generator\Types\NumberType as OpenApiNumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType as OpenApiUnknownType;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\FloatType;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType as ScrambleObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\Type as ScrambleType;
use Dedoc\Scramble\Support\Type\Union;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;

/**
 * Turns the type of a Data property, native or from its PHPDoc, into a schema.
 */
class PropertyTypeResolver
{
    public function __construct(
        protected TypeSchemas $schemas,
        protected PropertyPhpDoc $phpDoc,
    ) {}

    /**
     * The schema of the property's type, without what its attributes say.
     */
    public function resolve(ReflectionProperty $property): OpenApiType
    {
        $collectionOf = $this->extractDataCollectionOf($property);

        $type = $collectionOf !== null
            ? (new OpenApiArrayType)->setItems($this->resolveClassType($collectionOf))
            : $this->resolveType(
                array_values(array_filter($this->namedTypes($property), fn (ReflectionNamedType $type) => ! $this->isMarker($type->getName()))),
                $this->phpDoc->type($property),
            );

        if ($this->isNullable($property)) {
            $type instanceof AnyOf ? $this->addNull($type) : $type->nullable(true);
        }

        return $type;
    }

    /**
     * Scramble's anyOf ignores nullable().
     */
    protected function addNull(AnyOf $type): void
    {
        if (array_filter($type->items, fn (OpenApiType $item) => $item instanceof OpenApiNullType) === []) {
            $type->setItems([...$type->items, new OpenApiNullType]);
        }
    }

    public function isNullable(ReflectionProperty $property): bool
    {
        return $property->getType()?->allowsNull() ?? true;
    }

    /**
     * Whether the property's type has Optional or Lazy in it.
     *
     * @param  class-string  $marker
     */
    public function accepts(ReflectionProperty $property, string $marker): bool
    {
        foreach ($this->namedTypes($property) as $type) {
            if (is_a($type->getName(), $marker, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ReflectionNamedType>
     */
    protected function namedTypes(ReflectionProperty $property): array
    {
        $type = $property->getType();

        return array_values(array_filter(
            $type instanceof ReflectionUnionType ? $type->getTypes() : [$type],
            fn (?ReflectionType $type) => $type instanceof ReflectionNamedType,
        ));
    }

    protected function isMarker(string $class): bool
    {
        return is_a($class, Lazy::class, true) || is_a($class, Optional::class, true);
    }

    protected function extractDataCollectionOf(ReflectionProperty $property): ?string
    {
        $attrs = $property->getAttributes(DataCollectionOf::class);
        if ($attrs === []) {
            return null;
        }

        $args = $attrs[0]->getArguments();
        $class = $args[0] ?? ($args['class'] ?? null);

        return is_string($class) && class_exists($class) ? $class : null;
    }

    /**
     * @param  ReflectionNamedType[]  $types
     */
    protected function resolveType(array $types, ?TypeNode $docType): OpenApiType
    {
        if ($docType !== null) {
            $resolved = $this->resolveDocType($docType);
            if (! $resolved instanceof OpenApiUnknownType) {
                return $resolved;
            }
        }

        if (count($types) === 0) {
            return new OpenApiUnknownType;
        }

        if (count($types) > 1) {
            return $this->resolveUnionType($types);
        }

        $name = $types[0]->getName();

        return match ($name) {
            'int' => new OpenApiIntegerType,
            'string' => new OpenApiStringType,
            'bool', 'true', 'false' => new OpenApiBooleanType,
            'float' => new OpenApiNumberType,
            'array', 'iterable' => new OpenApiArrayType,
            'object' => new OpenApiObjectType,
            'mixed' => new OpenApiUnknownType,
            default => $this->resolveClassType($name),
        };
    }

    /**
     * A native union (`int|string`, `int|FooData|null`) documents every
     * member, null included.
     *
     * @param  ReflectionNamedType[]  $types
     */
    protected function resolveUnionType(array $types): OpenApiType
    {
        $members = [];

        foreach ($types as $type) {
            $member = match ($type->getName()) {
                'int' => new IntegerType,
                'string' => new StringType,
                'bool', 'true', 'false' => new BooleanType,
                'float' => new FloatType,
                'array', 'iterable' => new ArrayType,
                // Kept as a member: Scramble's anyOf ignores nullable().
                'null' => new NullType,
                'mixed' => null,
                default => $this->isKnown($type->getName())
                    ? new ScrambleObjectType($type->getName())
                    : null,
            };

            if ($member !== null) {
                $members[] = $member;
            }
        }

        if ($members === []) {
            return new OpenApiUnknownType;
        }

        $union = count($members) === 1 ? $members[0] : new Union($members);

        return $this->schemas->transform($union);
    }

    protected function resolveDocType(TypeNode $docType): OpenApiType
    {
        $scrambleType = $this->withoutMarkers(PhpDocTypeHelper::toType(NonEmptyTypes::plain($docType)));
        $type = $scrambleType === null ? new OpenApiUnknownType : $this->schemas->transform($scrambleType);

        if (NonEmptyTypes::includes($docType) && ($type instanceof OpenApiStringType || $type instanceof OpenApiArrayType)) {
            $type->setMin(1);
        }

        return $type;
    }

    /**
     * Lazy and Optional in `Lazy|Collection<int, SongData>` say when the
     * value is there, not what it is. Null when nothing else is left.
     */
    protected function withoutMarkers(ScrambleType $type): ?ScrambleType
    {
        $members = $type instanceof Union ? $type->types : [$type];

        $values = array_values(array_filter($members, fn (ScrambleType $member) => ! $member instanceof ScrambleObjectType || ! $this->isMarker($member->name)));

        return match (true) {
            count($values) === count($members) => $type,
            $values === [] => null,
            count($values) === 1 => $values[0],
            default => new Union($values),
        };
    }

    protected function resolveClassType(string $className): OpenApiType
    {
        return $this->isKnown($className)
            ? $this->schemas->transform(new ScrambleObjectType($className))
            : new OpenApiUnknownType;
    }

    /**
     * Of the interfaces, only those of dates say what the value looks like.
     */
    protected function isKnown(string $class): bool
    {
        return class_exists($class) || enum_exists($class) || is_a($class, DateTimeInterface::class, true);
    }
}
