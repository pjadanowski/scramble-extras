<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Illuminate\Http\JsonResponse;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\ResponsableData;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Partials\PartialType;

/**
 * laravel-data lets a client pick the properties of a returned Data with
 * `?include=`, `?exclude=`, `?only=` and `?except=`, as far as the class
 * allows it (allowedRequestIncludes() and its siblings; nothing by default).
 * Each of them with something to pick is documented with its values.
 */
class LaravelDataPartialsParametersExtension extends OperationExtension
{
    use FindsQueryParameters;

    /**
     * Attribute on a type turned into a response with ->toResponse(). Other
     * JSON responses holding Data (response()->json($data)) don't read these
     * parameters.
     */
    public const RESPONDED_ATTRIBUTE = 'scramble-extras:responded';

    private const DESCRIPTIONS = [
        'include' => 'Include properties that are left out by default.',
        'exclude' => 'Leave out properties that are included by default.',
        'only' => 'Return only these properties.',
        'except' => 'Return everything except these properties.',
    ];

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $returnType = $routeInfo->getReturnType();

        if (! $returnType instanceof Type) {
            return;
        }

        $dataClasses = array_unique($this->respondedDataClasses($returnType));

        foreach (PartialType::cases() as $partial) {
            $names = [];
            foreach ($dataClasses as $dataClass) {
                array_push($names, ...$this->allowedNames($partial, $dataClass));
            }

            $this->addParameter($operation, $partial->getRequestParameterName(), array_values(array_unique($names)));
        }
    }

    /**
     * @return list<class-string>
     */
    protected function respondedDataClasses(Type $type): array
    {
        if ($type instanceof Union) {
            return array_merge(...array_map($this->respondedDataClasses(...), array_values($type->types)));
        }

        if (! $type instanceof ObjectType) {
            return [];
        }

        if ($type->isInstanceOf(JsonResponse::class)) {
            $body = $type instanceof Generic ? ($type->templateTypes[0] ?? null) : null;

            // ->toResponse() of a wrapped Data: ['data' => Data], and what
            // ->additional() puts next to it.
            if ($body instanceof KeyedArrayType && $body->items !== []) {
                $body = $body->items[0]->value;
            }

            return $body instanceof ObjectType && $body->getAttribute(self::RESPONDED_ATTRIBUTE) === true
                ? $this->respondedDataClasses($body)
                : [];
        }

        if (! $type->isInstanceOf(ResponsableData::class)
            || $type->getAttribute(LaravelDataResponseMethodReturnTypeExtension::ARRAY_ATTRIBUTE) === true) {
            return [];
        }

        // A collection reads what its items allow.
        $data = $type->isInstanceOf(BaseData::class)
            ? $type
            : ($type instanceof Generic && $type->templateTypes !== [] ? last($type->templateTypes) : null);

        return $data instanceof ObjectType && $data->isInstanceOf(BaseData::class) && $data->isInstanceOf(ResponsableData::class)
            ? [$data->name]
            : [];
    }

    /**
     * The values the parameter accepts, nested ones as `artist.songs`. Like
     * in laravel-data's own check, a nested property needs its parent to be
     * allowed, and its own class to allow it.
     *
     * @param  list<class-string>  $parents  classes on the way here, so that Data containing itself ends
     * @return list<string>
     */
    protected function allowedNames(PartialType $partial, string $dataClass, array $parents = []): array
    {
        $definition = app(DataConfig::class)->getDataClass($dataClass);
        $allowed = $partial->getAllowedPartials($definition);
        $allowsAll = $allowed === null || $allowed === ['*'];
        $parents[] = $dataClass;
        $names = [];

        foreach ($definition->properties as $property) {
            if ($property->hidden || (! $allowsAll && ! in_array($property->name, $allowed, true))) {
                continue;
            }

            $name = $property->outputMappedName ?? $property->name;

            if (! $allowsAll || $this->isWorthListing($partial, $property)) {
                $names[] = $name;
            }

            $nested = $property->type->dataClass;
            if ($nested !== null && ! in_array($nested, $parents, true) && is_a($nested, ResponsableData::class, true)) {
                foreach ($this->allowedNames($partial, $nested, $parents) as $nestedName) {
                    $names[] = "{$name}.{$nestedName}";
                }
            }
        }

        return $names;
    }

    /**
     * When everything is allowed: only a lazy property can be included or
     * excluded, any property can be picked with only and except.
     */
    protected function isWorthListing(PartialType $partial, DataProperty $property): bool
    {
        return match ($partial) {
            PartialType::Include, PartialType::Exclude => $property->type->lazyType !== null,
            default => true,
        };
    }

    /**
     * @param  list<string>  $names
     */
    protected function addParameter(Operation $operation, string $name, array $names): void
    {
        // #[QueryParameter], or the query builder's own `include`, wins.
        if ($names === [] || $this->hasQueryParameter($operation, $name)) {
            return;
        }

        $operation->addParameters([
            (new Parameter($name, 'query'))
                ->description(self::DESCRIPTIONS[$name].' Multiple values can be passed, separated via `,`. Allowed: `'.implode('`, `', $names).'`')
                ->setSchema(Schema::fromType(new OpenApiStringType)),
        ]);
    }
}
